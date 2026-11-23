<?php

namespace App\Services\L4\Social;

use App\Services\L4\Support\SecretScrubber;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Instagram — Graph API (compte Business/Créateur, API « Content
 * Publishing ») : publication de la vidéo en Reel sur le compte de la
 * langue.
 *
 * Flux : POST /{ig-user-id}/media (conteneur REELS, video_url PUBLIQUE)
 * puis POST /{ig-user-id}/media_publish (publication), puis lecture du
 * permalink.
 *
 * CONTRAINTE : les serveurs Instagram téléchargent la vidéo depuis une
 * URL publique — impossible de pousser un fichier local. La variable
 * L3_PUBLIC_APP_URL (tunnel Cloudflare/ngrok vers le site L3) rend
 * {L3_PUBLIC_APP_URL}/storage/{video_path} joignable. Sans elle, les
 * posts Instagram passent en `skipped` avec la raison.
 */
class InstagramGateway implements SocialGateway
{
    private SocialCaption $captions;

    public function __construct(SocialCaption $captions)
    {
        $this->captions = $captions;
    }

    public function platform(): string
    {
        return 'instagram';
    }

    public function label(): string
    {
        return 'Instagram';
    }

    public function isConfigured(string $locale): bool
    {
        $config = (array) config("social.instagram.{$locale}");

        return filled($config['business_id'] ?? null) && filled($config['access_token'] ?? null)
            && $this->publicBaseUrl() !== null;
    }

    public function requiredEnv(string $locale): string
    {
        $upper = strtoupper($locale);

        return "INSTAGRAM_BUSINESS_ID_{$upper} / INSTAGRAM_ACCESS_TOKEN_{$upper} (+ L3_PUBLIC_APP_URL pour l'URL publique de la vidéo)";
    }

    public function publish(SocialPostPayload $payload): SocialPublishResult
    {
        $locale = $payload->language;
        $config = (array) config("social.instagram.{$locale}");
        $businessId = trim((string) ($config['business_id'] ?? ''));
        $token = trim((string) ($config['access_token'] ?? ''));
        $version = (string) config('social.instagram.api_version', 'v21.0');
        $baseUrl = $this->publicBaseUrl();

        if ($businessId === '' || $token === '') {
            return SocialPublishResult::failure(
                sprintf(
                    'Instagram %s non configuré : renseignez INSTAGRAM_BUSINESS_ID_%s et INSTAGRAM_ACCESS_TOKEN_%s dans le .env de L4 (compte Instagram Business/Créateur relié à une page Facebook — voir config/social.php).',
                    strtoupper($locale), strtoupper($locale), strtoupper($locale)
                ),
                false
            );
        }

        if ($baseUrl === null) {
            return SocialPublishResult::failure(
                'Instagram exige une URL de vidéo PUBLIQUE : renseignez L3_PUBLIC_APP_URL (tunnel Cloudflare/ngrok vers le site L3) — les serveurs Instagram téléchargent la vidéo eux-mêmes.',
                false
            );
        }

        $videoUrl = $this->videoUrl($baseUrl, $payload);

        if ($videoUrl === null) {
            return SocialPublishResult::failure('Impossible de construire l\'URL publique de la vidéo (chemin L3 absent).', false);
        }

        $caption = $this->captions->caption(
            $payload,
            (int) config('social.limits.instagram_caption', 2100),
            (int) config('social.limits.instagram_hashtags', 10)
        );

        try {
            // 1) Conteneur REELS.
            $container = $this->client($token)->post("https://graph.facebook.com/{$version}/{$businessId}/media", [
                'media_type' => 'REELS',
                'video_url' => $videoUrl,
                'caption' => $caption,
                'share_to_feed' => true,
            ]);
        } catch (\Throwable $e) {
            return SocialPublishResult::failure('Réseau Instagram injoignable : '.SecretScrubber::clean($e->getMessage(), 300));
        }

        if ($container->failed()) {
            return $this->failure($container, $locale, 'conteneur');
        }

        $creationId = (string) ($container->json('id') ?? '');

        if ($creationId === '') {
            return SocialPublishResult::failure('Instagram n\'a renvoyé aucun identifiant de conteneur.', false);
        }

        // 2) Publication effective (le conteneur doit être prêt : Instagram
        // valide la vidéo — on laisse un peu de marge avec les retards).
        $publishResponse = $this->publishContainer($token, $version, $businessId, $creationId);

        if ($publishResponse === null) {
            return SocialPublishResult::failure(
                'Instagram : conteneur créé ('.$creationId.') mais pas encore prêt (la vidéo est encore en préparation) — le prochain passage du pipeline retentera automatiquement.',
                true,
                $creationId
            );
        }

        if ($publishResponse->failed()) {
            return $this->failure($publishResponse, $locale, 'publication');
        }

        $mediaId = (string) ($publishResponse->json('id') ?? '');

        if ($mediaId === '') {
            return SocialPublishResult::failure('Instagram n\'a renvoyé aucun identifiant de média publié.', false, $creationId);
        }

        $permalink = $this->fetchPermalink($token, $version, $mediaId);

        return SocialPublishResult::success($mediaId, $permalink, [
            'container_id' => $creationId,
            'video_url' => $videoUrl,
        ]);
    }

    /**
     * Rattrapage asynchrone : un conteneur « pas prêt » est retenté (les
     * posts en échec avec container_id et erreur « pas encore prêt »).
     */
    public function polish(SocialPostRecord $post): bool
    {
        return false; // la reprise passe par le statut failed + retry de la file
    }

    // ------------------------------------------------------------------

    /** @var int délai entre deux essais de media_publish (secondes) */
    private const PUBLISH_ATTEMPTS = 3;

    private function publishContainer(string $token, string $version, string $businessId, string $creationId): ?Response
    {
        $response = null;

        for ($attempt = 1; $attempt <= self::PUBLISH_ATTEMPTS; $attempt++) {
            try {
                $response = $this->client($token)->post(
                    "https://graph.facebook.com/{$version}/{$businessId}/media_publish",
                    ['creation_id' => $creationId]
                );
            } catch (\Throwable) {
                return null;
            }

            // 202/400 « not ready" : la vidéo Instagram n'a pas fini d'être
            // préparée — on attend et on retente.
            $message = mb_strtolower((string) ($response->json('error.message') ?? ''));

            if ($response->successful() || ! str_contains($message, 'not ready')) {
                return $response;
            }

            if ($attempt < self::PUBLISH_ATTEMPTS) {
                sleep(6);
            }
        }

        return $response;
    }

    private function fetchPermalink(string $token, string $version, string $mediaId): ?string
    {
        try {
            $response = $this->client($token, 60)
                ->get("https://graph.facebook.com/{$version}/{$mediaId}", ['fields' => 'permalink']);

            $url = (string) ($response->json('permalink') ?? '');

            return $url !== '' ? $url : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * URL publique de la vidéo : {L3_PUBLIC_APP_URL}/storage/{video_path}.
     * Le chemin de la payload est ABSOLU — on retrouve le chemin RELATIF en
     * le soustrayant de la racine du disque public L3.
     */
    private function videoUrl(string $baseUrl, SocialPostPayload $payload): ?string
    {
        $relative = trim((string) config('youtube.l3_storage_path'));

        if ($relative === '') {
            return null;
        }

        $base = rtrim(str_replace(['/', '\\'], '/', $relative), '/');
        $video = str_replace(['/', '\\'], '/', $payload->videoPath);
        $relative = ltrim(str_replace($base, '', $video), '/');

        if ($relative === '' || str_contains($relative, '..')) {
            return null;
        }

        return rtrim($baseUrl, '/').'/storage/'.$relative;
    }

    private function publicBaseUrl(): ?string
    {
        $url = trim((string) config('social.instagram.public_base_url'));

        if ($url === '') {
            return null;
        }

        if (! preg_match('~^https?://[^/]+~i', $url)) {
            return null;
        }

        return $url;
    }

    private function client(string $token, int $timeout = 120): \Illuminate\Http\Client\PendingRequest
    {
        return Http::timeout($timeout)
            ->connectTimeout((int) config('social.http.connect_timeout', 30))
            ->withToken($token);
    }

    private function failure(Response $response, string $locale, string $step): SocialPublishResult
    {
        $message = (string) ($response->json('error.message') ?? $response->body());
        $retryable = in_array($response->status(), [0, 429, 500, 502, 503, 504], true)
            || str_contains(mb_strtolower($message), 'not ready');

        return SocialPublishResult::failure(
            sprintf('Instagram %s — étape %s (HTTP %d) : %s', strtoupper($locale), $step, $response->status(), SecretScrubber::clean($message, 300)),
            $retryable
        );
    }
}
