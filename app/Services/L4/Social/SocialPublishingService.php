<?php

namespace App\Services\L4\Social;

use App\Jobs\ProcessSocialPostJob;
use App\Models\SocialPost;
use App\Models\Upload;
use App\Models\UploadEvent;
use App\Services\L4\L3Storage;
use App\Services\L4\Support\SecretScrubber;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Str;

/**
 * Orchestration de la publication sociale (comme les chaînes YouTube :
 * chaque réseau a sa version FR et sa version AR).
 *
 * Règles :
 *  - une vidéo n'est JAMAIS diffusée sur les réseaux avant d'être
 *    RÉELLEMENT publique sur YouTube (statut `published` — pas
 *    `scheduled` : on ne partage pas le lien d'une vidéo privée) ;
 *  - la version FR va sur les comptes FR de chaque réseau configuré,
 *    la version AR sur les comptes AR ;
 *  - une plateforme non configurée est ignorée (aucun post créé) ;
 *  - idempotence stricte : contrainte UNIQUE(upload_id, platform) et
 *    external_id enregistré dès la création côté plateforme => un job
 *    rejoué ne republie JAMAIS la même vidéo sur le même réseau ;
 *  - le rattrapage `pass()` tourne à chaque l4:sync : vidéos publiées
 *    tardivement, promotions scheduled -> published, retombées réseau,
 *    rafraîchissement TikTok (publication asynchrone).
 *
 * Erreurs : transitoires (réseau, 5xx) -> la file retente avec backoff ;
 * métier (identifiants, format) -> statut failed, aucun retry inutile.
 */
class SocialPublishingService
{
    public function __construct(
        private SocialGatewayFactory $gateways,
        private L3Storage $storage,
    ) {}

    /**
     * Crée (et dispatch) les posts sociaux d'un upload YouTube publié.
     * Retourne le nombre de posts nouvellement créés.
     */
    public function registerForUpload(Upload $upload): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $upload->refresh();

        if ($upload->status !== Upload::STATUS_PUBLISHED || ! $upload->youtube_video_id) {
            return 0;
        }

        $locale = $upload->languageCode();
        $created = 0;

        foreach ($this->gateways->configuredFor($locale) as $platform => $gateway) {
            if ($this->createPost($upload, $platform, $locale) !== null) {
                $created++;
            }
        }

        return $created;
    }

    /** Dispatch d'un post sur la file dédiée L4 (jamais la file commune). */
    public function dispatch(SocialPost $post): PendingDispatch
    {
        return ProcessSocialPostJob::dispatch((int) $post->id)
            ->onConnection('l4-database');
    }

    /**
     * Publication effective (appelée par ProcessSocialPostJob).
     */
    public function process(int $socialPostId): void
    {
        $post = SocialPost::query()->find($socialPostId);

        if ($post === null || $post->isTerminal()) {
            return; // supprimé ou déjà publié/ignoré : rien à faire
        }

        $post->refresh();
        $upload = $post->upload;

        if ($upload === null) {
            $this->skip($post, 'Upload YouTube supprimé.');

            return;
        }

        if (! $upload->isTerminalSuccess() || ! $upload->youtube_video_id) {
            $this->skip($post, 'Vidéo YouTube pas encore réellement publiée (programmée ou en échec) — aucune diffusion sociale.');

            return;
        }

        // Idempotence : un identifiant externe déjà enregistré signifie que
        // la vidéo est DÉJÀ partie sur cette plateforme (worker tué en
        // plein traitement) : on finalise, jamais de re-upload.
        if (filled($post->external_id)) {
            $post->status = SocialPost::STATUS_PUBLISHED;
            $post->published_at ??= now();
            $post->save();

            return;
        }

        $gateway = $this->gateways->for($post->platform);

        if ($gateway === null) {
            $this->skip($post, 'Plateforme inconnue : '.$post->platform.'.');

            return;
        }

        $locale = $upload->languageCode();

        if (! $gateway->isConfigured($locale)) {
            $this->skip($post, sprintf('%s %s non configuré : %s', $gateway->label(), strtoupper($locale), $gateway->requiredEnv($locale)));

            return;
        }

        [$payload, $error] = $this->payloadFor($upload, $post->platform, $locale);

        if ($payload === null) {
            $this->fail($post, $error ?? 'Vidéo L3 indisponible.', false);

            return;
        }

        $post->status = SocialPost::STATUS_PUBLISHING;
        $post->attempts = (int) $post->attempts + 1;
        $post->last_error = null;
        $post->save();

        $startedAt = microtime(true);
        $result = $gateway->publish($payload);
        $durationMs = (int) ((microtime(true) - $startedAt) * 1000);

        if ($result->success) {
            $post->fill([
                'status' => SocialPost::STATUS_PUBLISHED,
                'external_id' => $result->externalId,
                'permalink_url' => $result->permalink,
                'meta' => $this->scrubbedMeta($result->meta),
                'published_at' => $post->published_at ?? now(),
            ])->save();

            $this->recordEvent($post, $durationMs);

            return;
        }

        $this->fail($post, $result->error ?? 'Échec inconnu.', $result->retryable, $result->externalId);
    }

    /**
     * Passe de rattrapage (appelée par l4:sync et l4:social:publish) :
     *  1. posts manquants des uploads publiés (promotion scheduled ->
     *     published, délais, config arrivée entre-temps) ;
     *  2. re-dispatch des posts restés `publishing` (worker tué) ;
     *  3. polish : état asynchrone TikTok (PUBLISH_COMPLETE, deep link).
     *
     * @param  callable|null  $log  fn(string $message)
     * @return array<string, int>
     */
    public function pass(?callable $log = null): array
    {
        $stats = ['created' => 0, 'dispatched' => 0, 'redispatched' => 0, 'polished' => 0];

        if (! $this->enabled()) {
            return $stats;
        }

        foreach ($this->gateways->all() as $platform => $gateway) {
            $created = $this->createMissingFor($platform, $gateway, $log);

            if ($created > 0) {
                $stats['created'] += $created;
                $stats['dispatched'] += $created;
            }
        }

        $stats['redispatched'] = $this->redispatchStuck($log);
        $stats['polished'] = $this->polishAsync($log);

        return $stats;
    }

    /**
     * Relance manuelle (l4:social:publish --retry=ID, dashboard).
     */
    public function retry(int $socialPostId): SocialPost
    {
        $post = SocialPost::query()->findOrFail($socialPostId);

        if ($post->status === SocialPost::STATUS_PUBLISHED) {
            throw new \RuntimeException("Le post #{$post->id} est déjà publié sur {$post->platformLabel()} — aucun retry nécessaire.");
        }

        if (filled($post->external_id)) {
            // Déjà parti côté plateforme : finaliser, pas republier.
            $post->status = SocialPost::STATUS_PUBLISHED;
            $post->published_at ??= now();
            $post->save();

            return $post;
        }

        $post->status = SocialPost::STATUS_PENDING;
        $post->attempts = 0;
        $post->last_error = null;
        $post->save();

        $this->dispatch($post);

        return $post;
    }

    /**
     * @return array{0: ?SocialPostPayload, 1: ?string} [payload, erreur]
     */
    private function payloadFor(Upload $upload, string $platform, string $locale): array
    {
        // Même frontière de confiance que pour YouTube : la distribution
        // sociale consomme le MP4 L3, elle ne peut pas se contenter d'une
        // présence/taille (un MP4 tronqué doit être refusé ici aussi).
        $video = $this->storage->checkVideo($upload->video_path_l3);

        if (! $video['ok']) {
            return [null, $video['error']];
        }

        $thumbnail = $upload->thumbnail_path_l3
            ? $this->storage->absolute($upload->thumbnail_path_l3)
            : null;

        $payload = new SocialPostPayload(
            platform: $platform,
            language: $locale,
            videoPath: (string) $video['path'],
            videoSize: (int) $video['size'],
            title: (string) $upload->title,
            description: (string) $upload->description,
            tags: array_values((array) $upload->tags),
            offerUrl: $upload->offerUrl(),
            youtubeUrl: $upload->youtubeWatchUrl(),
            donationUrl: trim((string) config('youtube.donation.url')),
            thumbnailPath: $thumbnail,
        );

        return [$payload, null];
    }

    /**
     * Crée le post d'une plateforme pour un upload (idempotent : retourne
     * null si la ligne existe déjà ou si l'upload n'est pas publié).
     */
    private function createPost(Upload $upload, string $platform, string $locale): ?SocialPost
    {
        $existing = SocialPost::query()
            ->where('upload_id', $upload->id)
            ->where('platform', $platform)
            ->first();

        if ($existing !== null) {
            return null;
        }

        $post = SocialPost::query()->create([
            'upload_id' => $upload->id,
            'platform' => $platform,
            'locale' => $locale,
            'status' => SocialPost::STATUS_PENDING,
            'attempts' => 0,
        ]);

        $this->dispatch($post);

        return $post;
    }

    /**
     * Uploads publiés sans post pour une plateforme donnée (langue
     * correspondant à un compte configuré).
     */
    private function createMissingFor(string $platform, SocialGateway $gateway, ?callable $log): int
    {
        $created = 0;

        Upload::query()
            ->where('status', Upload::STATUS_PUBLISHED)
            ->whereNotNull('youtube_video_id')
            ->where('youtube_video_id', '!=', '')
            ->whereNotExists(function ($query) use ($platform) {
                $query->selectRaw('1')
                    ->from('l4_social_posts')
                    ->whereColumn('l4_social_posts.upload_id', 'l4_uploads.id')
                    ->where('l4_social_posts.platform', $platform);
            })
            ->orderBy('id')
            ->chunkById(50, function ($uploads) use (&$created, $platform, $gateway, $log) {
                foreach ($uploads as $upload) {
                    $locale = $upload->languageCode();

                    if (! $gateway->isConfigured($locale)) {
                        continue;
                    }

                    if ($this->createPost($upload, $platform, $locale) !== null) {
                        $created++;

                        $log && $log(sprintf(
                            'Réseau %s : vidéo YouTube #%d (%s) → post %s créé et dispatché.',
                            $gateway->label(), $upload->id, strtoupper($locale), strtoupper($locale)
                        ));
                    }
                }
            });

        return $created;
    }

    /**
     * Posts restés `publishing` (worker tué en plein traitement) :
     * re-dispatch après 30 minutes d'inactivité. La reprise est sans
     * doublon (external_id => finalisation, pas de re-upload).
     */
    private function redispatchStuck(?callable $log): int
    {
        $count = 0;

        SocialPost::query()
            ->where('status', SocialPost::STATUS_PUBLISHING)
            ->where('updated_at', '<', now()->subMinutes(30))
            ->orderBy('id')
            ->chunkById(50, function ($posts) use (&$count, $log) {
                foreach ($posts as $post) {
                    $post->status = SocialPost::STATUS_PENDING;
                    $post->save();

                    $this->dispatch($post);
                    $count++;

                    $log && $log(sprintf('Réseau social : post #%d (%s) re-dispatch après blocage détecté.', $post->id, $post->platformLabel()));
                }
            });

        return $count;
    }

    /**
     * Rattrapage asynchrone : TikTok publie en différé (status/fetch).
     * Seuls les posts de moins de 7 jours sont suivis, et pas plus d'une
     * fois toutes les 5 minutes (updated_at).
     */
    private function polishAsync(?callable $log): int
    {
        $count = 0;

        SocialPost::query()
            ->where('status', SocialPost::STATUS_PUBLISHED)
            ->where('platform', 'tiktok')
            ->where('updated_at', '<', now()->subMinutes(5))
            ->where('created_at', '>', now()->subDays(7))
            ->orderBy('id')
            ->chunkById(50, function ($posts) use (&$count, $log) {
                $gateway = $this->gateways->for('tiktok');

                if ($gateway === null) {
                    return;
                }

                foreach ($posts as $post) {
                    $meta = is_array($post->meta) ? $post->meta : [];
                    $status = (string) ($meta['tiktok_status'] ?? '');

                    // Terminé (ou échec définitif côté TikTok) : plus rien à suivre.
                    if (str_starts_with($status, 'PUBLISH')) {
                        continue;
                    }

                    if ($gateway->polish(new SocialPostRecord($post))) {
                        $count++;

                        $log && $log(sprintf('TikTok : post #%d suivi (statut distant actualisé).', $post->id));
                    }
                }
            });

        return $count;
    }

    private function skip(SocialPost $post, string $reason): void
    {
        $post->status = SocialPost::STATUS_SKIPPED;
        $post->last_error = SecretScrubber::clean($reason, 1000);
        $post->save();
    }

    /** Journal l4_upload_events (action 'social', code = plateforme). */
    private function recordEvent(SocialPost $post, int $durationMs): void
    {
        UploadEvent::create([
            'upload_id' => (int) $post->upload_id,
            'action' => 'social',
            'attempt' => (int) $post->attempts,
            'error_code' => Str::limit($post->platform, 90),
            'duration_ms' => $durationMs,
            'created_at' => now(),
        ]);
    }

    private function fail(SocialPost $post, string $message, bool $retryable, ?string $externalId = null): void
    {
        $post->status = SocialPost::STATUS_FAILED;
        $post->last_error = SecretScrubber::clean($message, 1000);

        if ($externalId !== null && $externalId !== '' && ! filled($post->external_id)) {
            $post->external_id = $externalId;
        }

        $post->save();

        if ($retryable) {
            // Laisser la file retenter (tries=5, backoff 60/300/900/3600 s).
            throw new \RuntimeException($post->last_error);
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function scrubbedMeta(array $meta): array
    {
        $clean = [];

        foreach ($meta as $key => $value) {
            if (! is_string($key)) {
                continue;
            }

            $clean[$key] = is_scalar($value) || $value === null
                ? SecretScrubber::clean((string) $value, 500)
                : $value;
        }

        return $clean;
    }

    private function enabled(): bool
    {
        return (bool) config('social.enabled', true);
    }
}
