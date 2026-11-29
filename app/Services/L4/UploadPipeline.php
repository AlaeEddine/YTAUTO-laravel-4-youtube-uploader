<?php

namespace App\Services\L4;

use App\Exceptions\L4OAuthException;
use App\Models\Channel;
use App\Models\Playlist;
use App\Models\Upload;
use App\Models\UploadEvent;
use App\Services\L4\Google\YoutubeGatewayFactory;
use App\Services\L4\Social\SocialPublishingService;
use App\Services\L4\Support\CommentComposer;
use App\Services\L4\Support\SecretScrubber;
use Google\Service\Exception as GoogleServiceException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pipeline d'upload d'une vidéo (appelé par ProcessUploadJob) :
 *
 *  1. contrôles préalables : OAuth configuré, hard-stop quota, fichiers
 *     L3 existants et non vides ;
 *  2. upload resumable (snippet : titre/description/tags/catégorie 27/
 *     langues ; status : confidentialité, publishAt éventuel,
 *     selfDeclaredMadeForKids=false, license=standard) ;
 *  3. youtube_video_id enregistré DÈS réception (jamais de re-upload) ;
 *  4. enrichissement NON bloquant : miniature (JPG < 2 Mo), sous-titres
 *     SRT (fr/ar, nom Français/العربية), playlist par défaut, commentaire
 *     auteur (offer_url + don) ;
 *  5. finalisation : scheduled (si publishAt) ou published ;
 *  6. diffusion sociale (Facebook/TikTok/Instagram/LinkedIn — FR et AR,
 *     non bloquant) dès que la vidéo est RÉELLEMENT publique.
 *
 * Statuts : pending -> uploading -> processing -> scheduled|published|failed.
 */
class UploadPipeline
{
    public function __construct(
        private YoutubeGatewayFactory $gateways,
        private QuotaService $quota,
        private L3Storage $storage,
        private SeoService $seo,
        private PublishingScheduler $scheduler,
        private CommentComposer $comments,
        private CrossLinkService $crossLinks,
        private SocialPublishingService $social,
    ) {}

    public function process(Upload $upload): void
    {
        $upload->refresh();

        // 0) Arrêt d'urgence : aucun appel YouTube (upload ET enrichissement)
        // tant que l'opérateur n'a pas explicitement levé le drapeau.
        // Le statut de l'upload n'est pas modifié : rien n'est perdu.
        if ((bool) config('youtube.paused', false)) {
            $this->event($upload, 'upload', code: 'pipeline_paused',
                error: 'Publication suspendue (YT_PIPELINE_PAUSED=1) — aucun appel YouTube effectué.');

            return;
        }

        // Vidéo déjà sur YouTube : JAMAIS de re-upload — reprise de
        // l'enrichissement éventuel puis sortie.
        if ($upload->youtube_video_id) {
            $this->enrich($upload);

            return;
        }

        if ($upload->status === Upload::STATUS_PUBLISHED) {
            return;
        }

        $channel = $upload->channel;

        // 1) OAuth configuré ?
        if (! $channel->refresh_token) {
            $this->fail(
                $upload,
                "OAuth non configuré pour la chaîne {$channel->code} — connectez-la avec : php artisan l4:auth {$channel->code}"
            );

            return;
        }

        // 2) Garde cadence interne AVANT tout appel YouTube.
        $cadence = app(PublishingScheduler::class)->guardUploadAtomic($upload);
        if (! ($cadence['ok'] ?? false)) {
            $upload->status = Upload::STATUS_SKIPPED;
            $upload->last_error = (string) ($cadence['reason'] ?? 'Cadence interne refusée.');
            $upload->save();
            $this->event($upload, 'upload', code: 'cadence_guard', error: $upload->last_error);

            return;
        }

        // 3) Hard-stop quota API YouTube AVANT tout upload (jamais de dépassement).
        [$quotaOk, $quotaReason] = $this->quota->canUpload($channel->google_project);

        if (! $quotaOk) {
            $slotAt = $upload->publish_at;
            $nextReset = QuotaService::nextResetAtUtc();
            $beforeReset = $slotAt !== null && QuotaService::isBeforeNextPtReset($slotAt);

            $upload->last_error = $quotaReason;

            if ($beforeReset) {
                // Créneau planifié avant reset PT (ex: 08:00 Casa hiver = 23:00 PT veille):
                // ne pas perdre l'upload; le garder pending pour re-dispatch après reset.
                $upload->status = Upload::STATUS_PENDING;
                $upload->meta = array_merge((array) $upload->meta, [
                    'quota_blocked' => [
                        'at' => Carbon::now()->toIso8601String(),
                        'reason' => $quotaReason,
                        'quota_date_at_slot' => QuotaService::quotaDate($slotAt),
                        'next_reset_utc' => $nextReset->toIso8601String(),
                        'publish_at_utc' => $slotAt->copy()->utc()->toIso8601String(),
                    ],
                ]);
                $upload->save();
                $this->event($upload, 'upload', code: 'quota_wait_reset', error: $quotaReason.' Prochain reset PT: '.$nextReset->toIso8601String().'.');

                return;
            }

            $upload->status = Upload::STATUS_SKIPPED;
            $upload->save();
            $this->event($upload, 'upload', code: 'quota_hard_stop', error: $quotaReason);

            return;
        }

        // 3) Artefact vidéo L3 : présence, taille > 0 ET intégrité MP4.
        // Un MP4 tronqué/corrompu est refusé LOCALEMENT : aucun appel
        // YouTube, aucun quota consommé, erreur remontée vers L3 via un
        // événement traçable (source_ref + narration_job_id).
        $video = $this->storage->checkVideo($upload->video_path_l3);

        if (! $video['ok']) {
            $this->fail($upload, $video['error'], (string) ($video['code'] ?? 'invalid_video_artifact'));

            return;
        }

        // 4) TOCTOU : l'artefact peut avoir été remplacé entre la validation
        // structurelle/FFprobe et la consommation. Son identité est
        // revérifiée au dernier moment, avant transition de statut et avant
        // tout appel YouTube. Aucune copie volumineuse n'est introduite :
        // les médias L3 sont horodatés et traités comme immuables.
        $fresh = $this->storage->assertUnchanged(
            (string) $upload->video_path_l3,
            (string) ($video['identity'] ?? '')
        );

        if (! $fresh['ok']) {
            $this->fail($upload, (string) $fresh['error'], 'invalid_video_artifact');

            return;
        }

        // 5) Programmation éventuelle (créneaux l4_upload_slots). Décidée à
        // l'ingestion (SyncService) : on ne recalcule que pour les lignes
        // historiques sans publish_at.
        $publishAt = $upload->publish_at;
        $privacy = $upload->privacy ?: $channel->default_privacy;

        if ($publishAt === null) {
            [$privacy, $publishAt] = $this->scheduler->resolve($channel);
        }

        $upload->fill([
            'privacy' => $privacy,
            'publish_at' => $publishAt,
            'status' => Upload::STATUS_UPLOADING,
            'attempts' => $upload->attempts + 1,
        ])->save();

        // 6) Upload resumable.
        $startedAt = microtime(true);

        try {
            $gateway = $this->gateways->for($channel);

            $videoId = $gateway->uploadVideo(
                $video['path'],
                $this->buildSnippet($upload),
                $this->buildStatus($privacy, $publishAt)
            );
        } catch (\Throwable $e) {
            $this->handleApiError($upload, 'upload', $e, $startedAt);

            return;
        }

        $durationMs = (int) ((microtime(true) - $startedAt) * 1000);

        $upload->fill([
            'youtube_video_id' => $videoId,
            'youtube_url' => 'https://www.youtube.com/watch?v='.$videoId,
            'uploaded_at' => now(),
            'status' => Upload::STATUS_PROCESSING,
        ])->save();

        // videos.insert a son propre bucket (100 appels/jour, 1 unité) :
        // ne plus le facturer 1 600 unités dans le bucket des 10 000.
        $this->quota->recordUpload($channel->google_project);
        $this->event($upload, 'upload', durationMs: $durationMs);

        // 7) Enrichissement non bloquant + finalisation.
        $this->enrich($upload);
    }

    /**
     * Enrichissement (miniature, sous-titres, playlist, commentaire) :
     * chaque étape est indépendante et non bloquante — un échec n'empêche
     * jamais la publication.
     */
    private function enrich(Upload $upload): void
    {
        if (! $upload->youtube_video_id) {
            return;
        }

        $channel = $upload->channel;
        $gateway = null;

        // ---- Miniature (JPG < 2 Mo) ------------------------------------
        if ($upload->thumbnail_status === 'pending') {
            $check = $upload->thumbnail_path_l3
                ? $this->storage->check($upload->thumbnail_path_l3, 'miniature')
                : null;

            if ($check === null || ! $check['ok']) {
                $upload->thumbnail_status = 'skipped';
                $this->event($upload, 'thumbnail', code: 'skipped', error: $check['error'] ?? 'Aucune miniature (thumbnail_path) fournie par L3.');
            } elseif ($check['size'] > 2 * 1024 * 1024) {
                $upload->thumbnail_status = 'failed';
                $reason = 'Miniature L3 trop volumineuse ('.round($check['size'] / 1048576, 2).' Mo ; maximum YouTube : 2 Mo).';
                $upload->last_error = $reason;
                $this->event($upload, 'thumbnail', code: 'file_too_large', error: $reason);
            } else {
                $startedAt = microtime(true);

                try {
                    $gateway ??= $this->gateways->for($channel);
                    $gateway->setThumbnail($upload->youtube_video_id, $check['path']);
                    $upload->thumbnail_status = 'done';
                    EnrichmentRetry::clear($upload, 'thumbnail');
                    $this->quota->addUsage($channel->google_project, QuotaService::COST_THUMBNAIL);
                    $this->event($upload, 'thumbnail', durationMs: (int) ((microtime(true) - $startedAt) * 1000));
                } catch (\Throwable $e) {
                    $upload->thumbnail_status = 'failed';
                    // Un 403 « permissions » est repassé automatiquement par
                    // l4:sync dès que la chaîne est vérifiée côté YouTube.
                    EnrichmentRetry::schedule($upload, 'thumbnail', $e);
                    $this->event($upload, 'thumbnail', error: $e, code: EnrichmentRetry::eventCode($e));
                }
            }
        }

        // ---- Sous-titres SRT --------------------------------------------
        if ($upload->caption_status === 'pending') {
            $check = $upload->transcript_path_l3
                ? $this->storage->check($upload->transcript_path_l3, 'transcription SRT')
                : null;

            if ($check === null || ! $check['ok']) {
                $upload->caption_status = 'skipped';
                $this->event($upload, 'caption', code: 'skipped', error: $check['error'] ?? 'Aucune transcription (transcript_path) fournie par L3.');
            } else {
                $startedAt = microtime(true);

                try {
                    $gateway ??= $this->gateways->for($channel);
                    $language = $upload->languageCode();
                    $name = $language === 'ar' ? 'العربية' : 'Français';
                    $gateway->insertCaption($upload->youtube_video_id, $check['path'], $language, $name);
                    $upload->caption_status = 'done';
                    EnrichmentRetry::clear($upload, 'caption');
                    $this->quota->addUsage($channel->google_project, QuotaService::COST_CAPTION);
                    $this->event($upload, 'caption', durationMs: (int) ((microtime(true) - $startedAt) * 1000));
                } catch (\Throwable $e) {
                    $upload->caption_status = 'failed';
                    EnrichmentRetry::schedule($upload, 'caption', $e);
                    $this->event($upload, 'caption', error: $e, code: EnrichmentRetry::eventCode($e));
                }
            }
        }

        // ---- Playlist par défaut ----------------------------------------
        if ($upload->playlist_status === 'pending') {
            $playlistId = $this->resolvePlaylistId($channel);

            if ($playlistId === null) {
                $upload->playlist_status = 'skipped';
                $this->event($upload, 'playlist', code: 'skipped', error: 'Aucune playlist par défaut configurée pour la chaîne '.$channel->code.'.');
            } else {
                $startedAt = microtime(true);

                try {
                    $gateway ??= $this->gateways->for($channel);
                    $gateway->addPlaylistItem($playlistId, $upload->youtube_video_id);
                    $upload->playlist_status = 'done';
                    EnrichmentRetry::clear($upload, 'playlist');
                    $this->quota->addUsage($channel->google_project, QuotaService::COST_PLAYLIST);
                    $this->event($upload, 'playlist', durationMs: (int) ((microtime(true) - $startedAt) * 1000));
                } catch (\Throwable $e) {
                    $upload->playlist_status = 'failed';
                    EnrichmentRetry::schedule($upload, 'playlist', $e);
                    $this->event($upload, 'playlist', error: $e, code: EnrichmentRetry::eventCode($e));
                }
            }
        }

        // ---- Commentaire auteur (offre + don) ---------------------------
        if ($upload->comment_status === 'pending') {
            $startedAt = microtime(true);

            try {
                $gateway ??= $this->gateways->for($channel);
                $gateway->postComment($upload->youtube_video_id, $this->comments->compose($upload));
                $upload->comment_status = 'done';
                EnrichmentRetry::clear($upload, 'comment');
                $this->quota->addUsage($channel->google_project, QuotaService::COST_COMMENT);
                $this->event($upload, 'comment', durationMs: (int) ((microtime(true) - $startedAt) * 1000));
            } catch (\Throwable $e) {
                $upload->comment_status = 'failed';
                EnrichmentRetry::schedule($upload, 'comment', $e);
                $this->event($upload, 'comment', error: $e, code: EnrichmentRetry::eventCode($e));
            }
        }

        $upload->save();

        // ---- Finalisation ------------------------------------------------
        if (in_array($upload->status, [Upload::STATUS_PENDING, Upload::STATUS_UPLOADING, Upload::STATUS_PROCESSING], true)) {
            $wasProcessing = $upload->status === Upload::STATUS_PROCESSING;
            $upload->status = $upload->publish_at
                ? Upload::STATUS_SCHEDULED
                : Upload::STATUS_PUBLISHED;

            if (! $upload->publish_at) {
                $upload->published_at ??= now();
            }

            $upload->save();

            if ($wasProcessing) {
                $this->event($upload, 'publish');
            }
        }

        // ---- Enrichissement de description (non bloquant) ---------------
        // APRÈS la finalisation (la vidéo doit être publiée/programmée) :
        // lien croisé vers la vidéo dans l'autre langue + réseaux sociaux,
        // insérés AVANT le bloc don. La jumelle n'est souvent pas encore en
        // ligne à cet instant : l4:sync rattrape au passage suivant.
        try {
            $this->crossLinks->enrich($upload);
        } catch (\Throwable) {
            // Idempotent : réessayé au prochain l4:sync.
        }

        // ---- Diffusion sociale (non bloquant) ----------------------------
        // Uniquement quand la vidéo est RÉELLEMENT publique (published) :
        // les comptes FR des réseaux reçoivent les vidéos FR, les comptes AR
        // les vidéos AR. Idempotent (contrainte unique upload+plateforme) ;
        // le rattrapage complet tourne à chaque l4:sync.
        try {
            $this->social->registerForUpload($upload);
        } catch (\Throwable) {
            // Idempotent : réessayé au prochain l4:sync.
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** @return array{title: string, description: string, tags: string[], categoryId: string, defaultLanguage: string, defaultAudioLanguage: string} */
    private function buildSnippet(Upload $upload): array
    {
        $language = $upload->languageCode();

        return [
            'title' => $this->seo->sanitizeTitle($upload->title),
            'description' => $this->seo->sanitizeDescription($this->seo->buildDescription($upload)),
            'tags' => $this->seo->youtubeTags($upload),
            'categoryId' => (string) ($upload->category_id ?: 27), // 27 = Education
            'defaultLanguage' => $language,
            'defaultAudioLanguage' => $language,
        ];
    }

    /** @return array{privacyStatus: string, publishAt?: string, selfDeclaredMadeForKids: bool, license: string} */
    private function buildStatus(string $privacy, ?Carbon $publishAt): array
    {
        $status = [
            'privacyStatus' => $publishAt ? 'private' : $privacy,
            'selfDeclaredMadeForKids' => false,
            'license' => 'youtube',
        ];

        if ($publishAt !== null) {
            // RFC 3339 UTC, format exigé par YouTube.
            $status['publishAt'] = $publishAt->copy()->utc()->toRfc3339String();
        }

        return $status;
    }

    private function resolvePlaylistId(Channel $channel): ?string
    {
        if ($channel->default_playlist_id) {
            $playlist = Playlist::query()->find($channel->default_playlist_id);

            if ($playlist !== null && $playlist->is_active) {
                return $playlist->youtube_playlist_id;
            }
        }

        $default = Playlist::query()
            ->where('channel_id', $channel->id)
            ->where('is_default', true)
            ->where('is_active', true)
            ->first();

        return $default?->youtube_playlist_id;
    }

    /** Échec définitif local (aucun appel API). */
    private function fail(Upload $upload, string $message, string $code = 'local_check'): void
    {
        $upload->status = Upload::STATUS_FAILED;
        $upload->last_error = SecretScrubber::clean($message);
        $upload->save();

        $this->event($upload, 'upload', code: $code, error: $message);

        if ($code === 'invalid_video_artifact') {
            // Traçabilité amont : L4 ne écrit jamais dans L3, mais consigne
            // l'artefact fautif avec son identifiant source pour relance.
            Log::warning('L4 refuse un artefact L3 inexploitable — régénération L3 requise', [
                'narration_job_id' => $upload->narration_job_id,
                'source_ref' => $upload->source_ref,
                'channel' => $upload->channel?->code,
                'video_path_l3' => L3Storage::displayPath($upload->video_path_l3),
                'reason' => $upload->last_error,
            ]);
        }
    }

    /**
     * Classification d'une erreur API :
     *  - quota  : refus propre, statut skipped (relance demain) ;
     *  - oauth  : re-connexion nécessaire, échec définitif ;
     *  - retry  : erreur transitoire -> la queue retente (backoff) ;
     *  - final  : erreur métier 4xx -> échec définitif sans retry inutile.
     */
    private function classify(\Throwable $e): string
    {
        if ($e instanceof GoogleServiceException) {
            $code = $e->getCode();
            $reason = (string) ($e->getErrors()[0]['reason'] ?? '');

            // Seules les vraies limites journalières épuisent le quota.
            // rateLimitExceeded / userRateLimitExceeded sont des limites de
            // débit transitoires : les classer « quota » faisait écrire
            // 10 000 unités consommées pour une simple erreur 429/403.
            if (in_array($reason, ['quotaExceeded', 'dailyLimitExceeded', 'uploadLimitExceeded'], true)) {
                return 'quota';
            }

            if ($code === 401 || in_array($reason, [
                'invalid_grant', 'invalid_token', 'unauthorized', 'authError',
                // Le refresh token a été émis par l'ancien client OAuth :
                // reconnexion unique exigée, pas un simple retry.
                'unauthorized_client',
            ], true)) {
                return 'oauth';
            }

            // Les limites de débit (429 OU 403 rateLimitExceeded) sont
            // ambiguës : YouTube a pu accepter la vidéo avant de répondre.
            // Elles ne consomment PAS le quota journalier et ne doivent jamais
            // déclencher un retry aveugle sur une action d'upload.
            if ($code >= 500 || $code === 429
                || in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'sharingRateLimitExceeded'], true)) {
                return 'retry';
            }

            return 'final';
        }

        if ($e instanceof L4OAuthException) {
            return 'oauth';
        }

        if ($e instanceof TransferException) {
            return 'retry'; // réseau / timeout
        }

        return 'retry'; // inconnu : la queue décide via tries/backoff
    }

    private function handleApiError(Upload $upload, string $action, \Throwable $e, float $startedAt): void
    {
        $kind = $this->classify($e);
        $message = SecretScrubber::clean($e->getMessage());
        $httpStatus = $e instanceof GoogleServiceException ? $e->getCode() : null;
        $errorCode = $e instanceof GoogleServiceException
            ? ((string) ($e->getErrors()[0]['reason'] ?? '') ?: 'http_'.$e->getCode())
            : $kind;
        $durationMs = (int) ((microtime(true) - $startedAt) * 1000);

        $upload->last_error = $message;

        // Seules les erreurs réellement ambiguës (réseau/timeout/5xx/429)
        // peuvent laisser un upload orphelin chez YouTube. Une 4xx métier
        // définitive n'est PAS traitée comme « non confirmée » : elle reste
        // un échec permanent corrigeable sans intervention manuelle.
        if ($action === 'upload' && $kind === 'retry') {
            // La requête a peut-être été reçue par YouTube : un retry
            // automatique risquerait de publier la même vidéo deux fois.
            $upload->last_error = Upload::UNCONFIRMED_UPLOAD_PREFIX.' — '.$message;
            $upload->status = Upload::STATUS_FAILED;
            $upload->save();
            $this->event($upload, $action, durationMs: $durationMs, http: $httpStatus, code: 'upload_unconfirmed', error: $upload->last_error);

            return;
        }

        if ($kind === 'quota') {
            // Le refus distant est la vérité, mais il doit être imputé au
            // bon bucket : videos.insert (upload) ou pool des 10 000 unités.
            $this->quota->markRemoteExhausted(
                (string) ($upload->channel->google_project ?? ''),
                $action === 'upload'
            );
            $upload->status = Upload::STATUS_SKIPPED;
            $upload->save();
            $this->event($upload, $action, durationMs: $durationMs, http: $httpStatus, code: 'quota', error: $message);

            return;
        }

        $upload->status = Upload::STATUS_FAILED;
        $upload->save();
        $this->event($upload, $action, durationMs: $durationMs, http: $httpStatus, code: $errorCode, error: $message);

        if ($kind === 'retry') {
            // Laisser la queue retenter (tries=5, backoff 60/300/900/3600 s).
            throw $e;
        }
    }

    private function event(
        Upload $upload,
        string $action,
        int $durationMs = 0,
        ?int $http = null,
        ?string $code = null,
        \Throwable|string|null $error = null,
    ): void {
        $message = match (true) {
            $error instanceof \Throwable => SecretScrubber::clean($error->getMessage()),
            is_string($error) => SecretScrubber::clean($error),
            default => null,
        };

        UploadEvent::create([
            'upload_id' => $upload->id,
            'action' => $action,
            'attempt' => (int) $upload->attempts,
            'http_status' => $http,
            'error_code' => $code !== null ? Str::limit($code, 90) : null,
            'error_message' => $message,
            'duration_ms' => $durationMs,
            'created_at' => now(),
        ]);
    }
}
