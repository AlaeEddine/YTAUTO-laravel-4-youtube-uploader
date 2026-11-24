<?php

namespace App\Services\L4;

use App\Models\L4State;
use App\Models\Upload;
use App\Models\UploadEvent;
use App\Services\L4\Google\YoutubeGatewayFactory;
use App\Services\L4\Social\SocialPublishingService;
use Illuminate\Support\Carbon;

/**
 * Synchronisation L3 -> L4 (source de vérité : L3 en direct, en SQL).
 *
 * 1. Au premier lancement : curseur initialisé à MAX(id) — l'historique
 *    n'est PAS uploadé (aucune limite « 20 derniers jobs » : le curseur
 *    garantit qu'aucun job n'est manqué).
 * 2. Sélection par lots après le curseur, création idempotente des
 *    l4_uploads (contrainte UNIQUE(channel_id, narration_job_id)),
 *    avancée du curseur après CHAQUE lot traité.
 * 3. Jobs sans pack YouTube (youtube_title vide / youtube_generated_at
 *    absent) => statut `skipped` avec raison : L3 régénère son pack via
 *    son dashboard ou POST /api/youtube/{id}.
 * 4. Transition scheduled -> published quand publish_at est atteint, et
 *    re-dispatch d'auto-guérison des uploads bloqués en uploading/processing.
 * 5. Rattrapage : fenêtre sous le curseur re-scannée à chaque passage —
 *    un job dont le pack arrive après le scan n'est jamais perdu.
 * 6. Diffusion sociale : pass complète (vidéos réellement publiées →
 *    comptes FR et AR des réseaux, posts TikTok asynchrones suivis).
 */
class SyncService
{
    public function __construct(
        private L3Reader $reader,
        private ChannelResolver $channels,
        private L3Storage $storage,
        private UploadService $uploads,
        private SeoService $seo,
        private CrossLinkService $crossLinks,
        private SocialPublishingService $social,
        private PublishingScheduler $scheduler,
        private YoutubeGatewayFactory $gateways,
        private QuotaService $quota,
    ) {}

    /**
     * @param  callable|null  $log  fn(string $message) pour la sortie CLI
     * @return array<string, int>
     */
    public function sync(?callable $log = null, bool $dryRun = false): array
    {
        $stats = array_fill_keys(
            ['discovered', 'created', 'skipped', 'dispatched', 'promoted', 'redispatched', 'resumed_after_pause', 'slots_reconciled', 'enrich_retried', 'rechecked', 'crosslinked', 'social_created', 'social_polished'],
            0
        );

        $cursor = L4State::getInteger('last_seen_job_id');

        if ($cursor === null) {
            $max = $this->reader->maxId();
            L4State::set('last_seen_job_id', (string) $max);
            L4State::set('sync_initialized_at', now()->toDateTimeString());
            $log && $log(
                "Premier lancement : curseur initialisé à MAX(id) = {$max} ".
                '(l\'historique L3 ne sera pas uploadé). Les NOUVEAUX jobs complétés seront détectés aux prochains passages.'
            );
            $stats['initialized'] = $max;

            return $stats;
        }

        $stats['cursor_from'] = $cursor;

        $batchSize = 200;

        do {
            $rows = $this->reader->fetchCompletedAfter($cursor, $batchSize);

            foreach ($rows as $row) {
                $stats['discovered']++;
                $this->ingest($row, $stats, $dryRun, $log);
            }

            if (! empty($rows)) {
                $cursor = (int) end($rows)->id;

                if (! $dryRun) {
                    L4State::set('last_seen_job_id', (string) $cursor);
                }

                $stats['cursor_to'] = $cursor;
            }
        } while (count($rows) === $batchSize);

        if (! $dryRun) {
            // Auto-guérison des créneaux figés au mauvais jour par l'ancien
            // calcul « au moment de l'upload ». Appel YouTube -> interdit
            // pendant l'arrêt d'urgence.
            if (! config('youtube.paused')) {
                $stats['slots_reconciled'] = $this->reconcileScheduledSlots($log);
            }

            $this->promoteScheduled($stats, $log);
            $this->redispatchStuck($stats, $log);
            $this->catchUpMissed($stats, $log);

            // Enrichissement des descriptions publiées : lien croisé FR <-> AR
            // (dès que la vidéo jumelle de la même offre est en ligne) et
            // réseaux sociaux. Idempotent, jamais un remplacement de texte.
            // L'arrêt d'urgence couvre AUSSI ces passes : avant ce garde-fou,
            // l4:sync continuait à appeler videos.list/videos.update et les
            // réseaux toutes les 3 minutes malgré YT_PIPELINE_PAUSED=1.
            if (config('youtube.paused')) {
                $log && $log("Arrêt d'urgence : enrichissement et diffusion sociale ignorés (YT_PIPELINE_PAUSED=1).");
            } else {
                // Dès que l'arrêt d'urgence est levé, les uploads absorbés par
                // la pause (job consommé, statut resté pending) repartent tout
                // seuls au passage suivant — sans intervention manuelle.
                $stats['resumed_after_pause'] = $this->uploads->dispatchPendingAfterPause($log);

                // Miniatures / sous-titres / playlist / commentaire : reprises
                // automatiques des 403 « permissions » une fois la chaîne
                // vérifiée et des erreurs transitoires. Aucun appel YouTube
                // tant que la vidéo n'a pas déjà été uploadée ; aucun re-upload.
                $stats['enrich_retried'] = $this->retryFailedEnrichments($log);

                $crossLinked = $this->crossLinks->pass($log);
                $stats['crosslinked'] = ($stats['crosslinked'] ?? 0) + $crossLinked;

                // Diffusion sociale (Facebook/TikTok/Instagram/LinkedIn — FR et
                // AR) : crée les posts des vidéos RÉELLEMENT publiées, re-dispatch
                // les posts bloqués, suit les publications TikTok asynchrones.
                try {
                    $socialStats = $this->social->pass($log);
                    $stats['social_created'] = ($stats['social_created'] ?? 0) + $socialStats['created'] + $socialStats['redispatched'];
                    $stats['social_polished'] = ($stats['social_polished'] ?? 0) + $socialStats['polished'];
                } catch (\Throwable $e) {
                    $log && $log('Diffusion sociale ignorée ce passage : '.mb_substr($e->getMessage(), 0, 200));
                }
            }
        }

        return $stats;
    }

    /**
     * Remet en `pending` les enrichissements dont le délai de reprise est
     * échu, puis redispatch l'upload sur la file L4.
     *
     * `UploadPipeline::process()` recognised un youtube_video_id et se
     * contente d'appeler enrich() : AUCUN second upload n'est possible.
     * Le garde-fou `dispatchIfIdle()` évite deux jobs concurrents pour la
     * même vidéo.
     */
    private function retryFailedEnrichments(?callable $log): int
    {
        $count = 0;

        Upload::query()
            ->whereNotNull('youtube_video_id')
            ->where(function ($query): void {
                $query->where('thumbnail_status', 'failed')
                    ->orWhere('caption_status', 'failed')
                    ->orWhere('playlist_status', 'failed')
                    ->orWhere('comment_status', 'failed');
            })
            ->orderBy('id')
            ->each(function (Upload $upload) use (&$count, $log): void {
                $changed = false;

                foreach (EnrichmentRetry::STEPS as $step) {
                    $field = $step.'_status';

                    if ($upload->{$field} !== 'failed') {
                        continue;
                    }

                    $renewedAt = null;
                    $byTime = EnrichmentRetry::due($upload, $step);
                    $byRenewal = $this->tokenRenewedAfterFailure($upload, $step, $renewedAt);

                    if (! $byTime && ! $byRenewal) {
                        continue;
                    }

                    if ($byRenewal) {
                        // Marqueur anti-boucle : une seule reprise immédiate
                        // par reconnexion OAuth, même si le sync repasse.
                        $meta = $upload->meta ?? [];
                        $meta['enrich_retry'][$step]['next_at'] = Carbon::now()->toIso8601String();
                        $meta['enrich_retry'][$step]['renewed_at'] = $renewedAt;
                        $upload->meta = $meta;
                    }

                    $upload->{$field} = 'pending';
                    $changed = true;
                    $log && $log("Upload #{$upload->id} : reprise automatique de {$step}.");
                }

                if (! $changed) {
                    return;
                }

                $upload->save();

                if ($this->uploads->dispatchIfIdle($upload)) {
                    $count++;
                }
            });

        return $count;
    }

    /**
     * Un échec de miniature/sous-titre datant d'avant une reconnexion OAuth
     * doit être rejoué tout de suite : le compte vient d'être ré-autorisé,
     * attendre l'heure de backoff précédente n'a aucun sens. La condition
     * redevient fausse dès que `next_at` est avancé, donc une seule reprise
     * immédiate par reconnexion.
     */
    private function tokenRenewedAfterFailure(Upload $upload, string $step, ?string &$renewedAt): bool
    {
        $retry = $upload->meta['enrich_retry'][$step] ?? null;

        if (! is_array($retry) || empty($retry['next_at'])) {
            return false;
        }

        $channel = $upload->channel;

        if ($channel === null || $channel->last_token_refresh_at === null) {
            return false;
        }

        try {
            $renewedAt = Carbon::parse($channel->last_token_refresh_at)->toIso8601String();

            if (($retry['renewed_at'] ?? null) === $renewedAt) {
                return false; // déjà rejoué après cette reconnexion
            }

            $wait = ($retry['last_code'] ?? '') === 'permission' ? 60 : 5;
            $failedAt = Carbon::parse((string) $retry['next_at'])->subMinutes($wait);

            return Carbon::parse($renewedAt)->greaterThanOrEqualTo($failedAt);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Rattrapage : un job L3 dont le pack YouTube est généré APRÈS le
     * passage du curseur est invisible pour la requête de découverte
     * (youtube_title encore vide au moment du scan) et serait perdu pour
     * toujours. On re-scanne une fenêtre récente sous le curseur et on
     * intègre tout job packé qui n'a encore aucun upload (idempotent :
     * contrainte UNIQUE(channel_id, narration_job_id)).
     *
     * @param  array<string, int>  $stats
     */
    private function catchUpMissed(array &$stats, ?callable $log): void
    {
        $cursor = L4State::getInteger('last_seen_job_id');

        if ($cursor === null || $cursor <= 0) {
            return;
        }

        $window = max(50, (int) config('youtube.sync.catchup_window', 500));
        $since = L4State::get('sync_initialized_at');
        $rows = $this->reader->fetchCompletedBetween(max(1, $cursor - $window), $cursor, $since);

        foreach ($rows as $row) {
            $already = Upload::query()
                ->where('narration_job_id', (int) $row->id)
                ->exists();

            if ($already) {
                continue;
            }

            $stats['rechecked']++;
            $log && $log("Rattrapage : job L3 #{$row->id} packé après le passage du curseur → intégré maintenant.");

            $this->ingest($row, $stats, false, $log);
        }
    }

    /**
     * Intégration d'un job L3 (idempotent). Utilisée par l4:sync et
     * l4:backfill.
     *
     * @param  array<string, int>  $stats
     */
    public function ingest(object $row, array &$stats = [], bool $dryRun = false, ?callable $log = null): ?Upload
    {
        if (in_array((int) ($row->id ?? 0), $this->ignoredJobIds(), true)) {
            $log && $log("Job L3 #{$row->id} ignoré : upload de test retiré de L4 (tombstone).");

            return null;
        }

        $channel = $this->channels->resolveChannel($row);

        $existing = Upload::query()
            ->where('channel_id', $channel->id)
            ->where('narration_job_id', $row->id)
            ->first();

        if ($existing !== null) {
            // Idempotence : ne jamais recréer l'upload. En revanche le pack
            // YouTube de L3 peut être régénéré APRÈS la première ingestion
            // (titre, description, tags). Le statut, le video_id YouTube et
            // les chemins de médias restent intacts : on ne touche qu'aux
            // champs éditoriaux, pour que la prochaine publication/reprise
            // utilise le pack courant au lieu d'un ancien figé.
            if ($existing->status !== Upload::STATUS_PUBLISHED) {
                $fresh = [
                    'title' => (string) ($row->youtube_title ?? ''),
                    'description' => (string) ($row->youtube_description ?? ''),
                    'tags' => $this->seo->normalizeTags($row->youtube_tags ?? null),
                ];

                $changed = [];

                foreach ($fresh as $key => $value) {
                    if ($existing->{$key} !== $value) {
                        $changed[$key] = $value;
                    }
                }

                if ($changed !== []) {
                    $existing->fill($changed)->save();
                    $log && $log(sprintf(
                        '[refresh] upload #%d : pack L3 mis à jour (%s)',
                        $existing->id,
                        implode(', ', array_keys($changed))
                    ));
                }

                // Un upload « skipped » parce que le pack L3 était incomplet
                // doit REVENIR automatiquement quand le pack est régénéré.
                // Auparavant seul l4:retry manuel le réactivait : un pack
                // corrigé côté L3 restait ignoré indéfiniment.
                $packReady = trim((string) ($row->youtube_title ?? '')) !== ''
                    && ! empty($row->youtube_generated_at)
                    && trim((string) ($row->video_path ?? '')) !== ''
                    && $channel->is_active;

                if ($packReady) {
                    if (! $dryRun) {
                        $existing->status = Upload::STATUS_PENDING;
                        $existing->last_error = null;

                        if ($existing->publish_at === null) {
                            [$privacy, $publishAt] = $this->scheduler->resolve($channel);
                            $existing->privacy = $privacy;
                            $existing->publish_at = $publishAt;
                        }

                        $existing->save();

                        if ($channel->refresh_token) {
                            $this->uploads->dispatch($existing);
                        }
                    }

                    $stats['reactivated'] = ($stats['reactivated'] ?? 0) + 1;
                    $log && $log("Upload #{$existing->id} réactivé : le pack L3 est maintenant complet.");
                }
            }

            return $existing;
        }

        $meta = $this->channels->decodeMeta($row->meta ?? null);

        $data = [
            'channel_id' => $channel->id,
            'narration_job_id' => (int) $row->id,
            'source_ref' => 'l3:narration_jobs:'.$row->id,
            'language' => (string) ($row->language ?? ''),
            'title' => (string) ($row->youtube_title ?? ''),
            'description' => (string) ($row->youtube_description ?? ''),
            'tags' => $this->seo->normalizeTags($row->youtube_tags ?? null),
            'video_path_l3' => (string) ($row->video_path ?? ''),
            'thumbnail_path_l3' => $row->thumbnail_path ?: null,
            'transcript_path_l3' => $row->transcript_path ?: null,
            'meta' => array_filter([
                'render_theme' => $meta['render_theme'] ?? null,
                'variant' => $meta['variant'] ?? null,
                'offer_url' => $meta['offer_url'] ?? null,
                // Traçabilité de l'offre : sert à l'apprentissage des vues
                // (catégorie, contrat, ville) et au diagnostic.
                'offer_id' => $meta['offer_id'] ?? null,
                'offer_table' => $meta['offer_table'] ?? null,
                'offer_category' => $meta['offer_category'] ?? null,
                'offer_location' => $meta['offer_location'] ?? null,
                'offer_contract' => $meta['offer_contract'] ?? null,
                'offer_salary' => $meta['offer_salary'] ?? null,
            ], static fn ($value): bool => $value !== null && $value !== ''),
            'privacy' => $channel->default_privacy,
            'category_id' => $channel->default_category_id,
        ];

        // Raison d'ignorage (le pack YouTube doit être régénéré CÔTÉ L3)
        if (trim((string) ($row->youtube_title ?? '')) === '') {
            $data['status'] = Upload::STATUS_SKIPPED;
            $data['last_error'] = 'Pack YouTube non généré côté L3 (youtube_title vide) — régénérez-le depuis L3 (dashboard ou POST /api/youtube/'.$row->id.').';
        } elseif (empty($row->youtube_generated_at)) {
            $data['status'] = Upload::STATUS_SKIPPED;
            $data['last_error'] = 'Pack YouTube non généré côté L3 (youtube_generated_at absent) — régénérez-le depuis L3 (dashboard ou POST /api/youtube/'.$row->id.').';
        } elseif (trim((string) ($row->video_path ?? '')) === '') {
            $data['status'] = Upload::STATUS_SKIPPED;
            $data['last_error'] = 'Aucun fichier vidéo (video_path vide) côté L3.';
        } elseif (! $channel->is_active) {
            $data['status'] = Upload::STATUS_SKIPPED;
            $data['last_error'] = "Chaîne {$channel->code} inactive (l4_channels.is_active = 0).";
        } else {
            $data['status'] = Upload::STATUS_PENDING;

            // Le créneau est figé À LA CRÉATION, pas au moment où le worker
            // finit par traiter le job. Sans cela, un upload créé le 23 à
            // 00h39 mais absorbé par YT_PIPELINE_PAUSED jusqu'à 20h25 se
            // voyait attribuer le créneau du 24 : la vidéo n'apparaissait
            // jamais « aujourd'hui » alors que le moteur avait bien travaillé.
            [$privacy, $publishAt] = $this->scheduler->resolve($channel);
            $data['privacy'] = $privacy;
            $data['publish_at'] = $publishAt;
        }

        if ($dryRun) {
            $log && $log(sprintf(
                '[simulation] job L3 #%d → chaîne %s, statut %s',
                $row->id, $channel->code, $data['status']
            ));

            return null;
        }

        $upload = Upload::create($data);
        $stats['created'] = ($stats['created'] ?? 0) + 1;

        if ($upload->status === Upload::STATUS_SKIPPED) {
            $stats['skipped'] = ($stats['skipped'] ?? 0) + 1;
            $log && $log("Job L3 #{$row->id} ignoré : {$upload->last_error}");

            return $upload;
        }

        if ($channel->refresh_token) {
            $this->uploads->dispatch($upload);
            $stats['dispatched'] = ($stats['dispatched'] ?? 0) + 1;
            $log && $log(sprintf(
                'Job L3 #%d → upload #%d créé (chaîne %s) et dispatché.',
                $row->id, $upload->id, $channel->code
            ));
        } else {
            $log && $log(sprintf(
                'Job L3 #%d → upload #%d créé (chaîne %s), EN ATTENTE : OAuth non configuré (php artisan l4:auth %s).',
                $row->id, $upload->id, $channel->code, $channel->code
            ));
        }

        return $upload;
    }

    /**
     * AUTO-GUÉRISON : réaligne le publish_at des vidéos déjà uploadées sur le
     * créneau qui aurait dû être le leur au moment de leur CRÉATION.
     *
     * Ancien défaut : UploadPipeline recalculait `nextSlot(now())` au moment
     * où le worker traitait le job. Un upload créé le 23 à 00h39, absorbé par
     * l'arrêt d'urgence puis re-dispatché à 20h30, recevait le créneau du 24 :
     * la vidéo existait bien sur YouTube mais n'apparaissait pas « aujourd'hui ».
     * Le créneau est désormais figé à l'ingestion ; cette passe corrige aussi
     * les lignes déjà enregistrées avec l'ancien calcul, via videos.update.
     */
    private function reconcileScheduledSlots(?callable $log): int
    {
        $count = 0;

        Upload::query()
            ->where('status', Upload::STATUS_SCHEDULED)
            ->whereNotNull('youtube_video_id')
            ->whereNotNull('created_at')
            ->with('channel')
            ->orderBy('id')
            ->chunkById(50, function ($uploads) use (&$count, $log): void {
                foreach ($uploads as $upload) {
                    $channel = $upload->channel;

                    if ($channel === null) {
                        continue;
                    }

                    [$privacy, $expected] = $this->scheduler->resolve(
                        $channel,
                        $upload->created_at->copy(),
                        (int) $upload->id
                    );

                    if ($expected === null) {
                        continue;
                    }

                    if ($upload->publish_at) {
                        // Déjà échu : promoteScheduled s'en occupe, ne pas
                        // repousser une publication qui doit partir maintenant.
                        if ($upload->publish_at->lessThanOrEqualTo(now())) {
                            continue;
                        }

                        if ($upload->publish_at->equalTo($expected)) {
                            continue;
                        }

                        // Correctif unidirectionnel : on ne déplace JAMAIS un
                        // créneau plus tard que celui déjà programmé.
                        if ($expected->greaterThan($upload->publish_at)) {
                            continue;
                        }
                    }

                    $publishNow = $expected->lessThanOrEqualTo(now());
                    $newPrivacy = $publishNow ? 'public' : 'private';
                    $publishAtRfc = $publishNow ? null : $expected->copy()->utc()->toRfc3339String();

                    try {
                        $this->gateways->for($channel)->updateVideoStatus(
                            (string) $upload->youtube_video_id,
                            $newPrivacy,
                            $publishAtRfc
                        );
                        $this->quota->addUsage($channel->google_project, QuotaService::COST_STATUS_UPDATE);
                    } catch (\Throwable $e) {
                        $this->recordEvent($upload, 'slot_reconcile', 'Correction du créneau impossible : '.mb_substr($e->getMessage(), 0, 200));
                        $log && $log(sprintf(
                            'Upload #%d : correction du créneau impossible — %s',
                            $upload->id,
                            mb_substr($e->getMessage(), 0, 160)
                        ));

                        continue;
                    }

                    $upload->privacy = $newPrivacy;
                    $upload->publish_at = $expected;
                    $upload->save();

                    try {
                        $this->recordEvent($upload, 'slot_reconcile', sprintf(
                            'Créneau recalculé depuis la création (%s) : %s%s',
                            $upload->created_at->format('d/m/Y H:i'),
                            $expected->format('d/m/Y H:i'),
                            $publishNow ? ' — publication immédiate' : ''
                        ));
                    } catch (\Throwable $e) {
                        // La journalisation ne doit jamais bloquer la correction.
                        $log && $log("Journal correction créneau indisponible : ".mb_substr($e->getMessage(), 0, 120));
                    }

                    $count++;

                    $log && $log(sprintf(
                        'Upload #%d (%s) : créneau corrigé vers %s%s.',
                        $upload->id,
                        strtoupper($channel->code),
                        $expected->format('d/m/Y H:i'),
                        $publishNow ? ' (publication immédiate)' : ''
                    ));
                }
            });

        return $count;
    }

    /**
     * Programmés dont l'heure de publication est atteinte -> publiés
     * (YouTube publie automatiquement la vidéo à publishAt).
     *
     * @param  array<string, int>  $stats
     */
    private function promoteScheduled(array &$stats, ?callable $log): void
    {
        $due = Upload::query()
            ->where('status', Upload::STATUS_SCHEDULED)
            ->whereNotNull('publish_at')
            ->where('publish_at', '<=', now())
            ->get();

        foreach ($due as $upload) {
            $upload->status = Upload::STATUS_PUBLISHED;
            $upload->published_at = $upload->publish_at;
            $upload->save();

            $this->recordEvent($upload, 'publish');

            $stats['promoted']++;
            $log && $log(sprintf(
                'Upload #%d : publication effective atteinte (%s) — statut « publié ».',
                $upload->id, $upload->publish_at->format('d/m/Y H:i')
            ));
        }
    }

    /**
     * Auto-guérison : uploads restés en uploading/processing (worker tué
     * en plein traitement) re-dispatchés après 30 minutes d'inactivité.
     * La reprise est sans doublon : youtube_video_id déjà enregistré =>
     * pas de re-upload, l'enrichissement reprend où il s'était arrêté.
     *
     * @param  array<string, int>  $stats
     */
    private function redispatchStuck(array &$stats, ?callable $log): void
    {
        $stuck = Upload::query()
            ->whereIn('status', [Upload::STATUS_UPLOADING, Upload::STATUS_PROCESSING])
            ->where('updated_at', '<', now()->subMinutes(30))
            ->get();

        foreach ($stuck as $upload) {
            $upload->status = Upload::STATUS_PENDING;
            $upload->save();

            $this->uploads->dispatch($upload);
            $stats['redispatched']++;
            $log && $log("Upload #{$upload->id} : re-dispatch après blocage détecté (reprise sans doublon).");
        }
    }

    /** @return list<int> */
    private function ignoredJobIds(): array
    {
        $raw = (string) (L4State::get('ignored_narration_job_ids', '') ?? '');

        if ($raw === '') {
            return [];
        }

        $ids = array_map('intval', preg_split('/[,\s]+/', $raw) ?: []);

        return array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
    }

    private function recordEvent(Upload $upload, string $action, ?string $error = null): void
    {
        UploadEvent::create([
            'upload_id' => $upload->id,
            'action' => $action,
            'attempt' => (int) $upload->attempts,
            'error_message' => $error,
            'created_at' => now(),
        ]);
    }
}
