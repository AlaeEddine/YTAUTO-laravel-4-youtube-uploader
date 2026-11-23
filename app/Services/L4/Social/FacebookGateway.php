<?php

namespace App\Services\L4\Social;

use App\Services\L4\Support\SecretScrubber;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Facebook (Pages) — publication de la vidéo sur la page de la langue.
 *
 * API Graph : POST /{page-id}/videos (multipart « source » = fichier
 * vidéo local, « description » = caption, « title » = titre) puis lecture
 * du permalink de la vidéo créée.
 *
 * Le token utilisé est le token DE LA PAGE (obtenu via /me/accounts —
 * voir config/social.php pour le pas-à-pas) : il n'expire pas tant que
 * la page et le mot de passe du compte propriétaire existent.
 */
class FacebookGateway implements SocialGateway
{
    private SocialCaption $captions;

    public function __construct(SocialCaption $captions)
    {
        $this->captions = $captions;
    }

    public function platform(): string
    {
        return 'facebook';
    }

    public function label(): string
    {
        return 'Facebook';
    }

    public function isConfigured(string $locale): bool
    {
        $config = (array) config("social.facebook.{$locale}");

        return filled($config['page_id'] ?? null) && filled($config['access_token'] ?? null);
    }

    public function requiredEnv(string $locale): string
    {
        $upper = strtoupper($locale);

        return "FACEBOOK_PAGE_ID_{$upper} / FACEBOOK_PAGE_TOKEN_{$upper}";
    }

    public function publish(SocialPostPayload $payload): SocialPublishResult
    {
        $locale = $payload->language;
        $config = (array) config("social.facebook.{$locale}");
        $pageId = trim((string) ($config['page_id'] ?? ''));
        $token = trim((string) ($config['access_token'] ?? ''));
        $version = (string) config('social.facebook.api_version', 'v21.0');

        if ($pageId === '' || $token === '') {
            return SocialPublishResult::failure(
                sprintf(
                    'Facebook %s non configuré : renseignez FACEBOOK_PAGE_ID_%s et FACEBOOK_PAGE_TOKEN_%s dans le .env de L4 (voir config/social.php pour le pas-à-pas du token de page).',
                    strtoupper($locale), strtoupper($locale), strtoupper($locale)
                ),
                false
            );
        }

        if (! is_file($payload->videoPath) || $payload->videoSize <= 0) {
            return SocialPublishResult::failure("Fichier vidéo introuvable : {$payload->videoPath}", false);
        }

        $caption = $this->captions->caption(
            $payload,
            (int) config('social.limits.facebook_description', 5000),
            10
        );

        try {
            $stream = fopen($payload->videoPath, 'rb');

            if ($stream === false) {
                return SocialPublishResult::failure("Impossible de lire la vidéo : {$payload->videoPath}", false);
            }

            $response = Http::timeout((int) config('social.http.timeout', 600))
                ->connectTimeout((int) config('social.http.connect_timeout', 30))
                ->withToken($token)
                ->attach('source', $stream, basename($payload->videoPath))
                ->post("https://graph.facebook.com/{$version}/{$pageId}/videos", [
                    'title' => $this->truncateTitle($payload->title),
                    'description' => $caption,
                ]);
        } catch (\Throwable $e) {
            return SocialPublishResult::failure('Réseau Facebook injoignable : '.SecretScrubber::clean($e->getMessage(), 300));
        } finally {
            if (isset($stream) && is_resource($stream)) {
                fclose($stream);
            }
        }

        if ($response->failed()) {
            return $this->failure($response, $locale);
        }

        $videoId = (string) $response->json('id', '');

        if ($videoId === '') {
            return SocialPublishResult::failure('Facebook n\'a renvoyé aucun identifiant de vidéo.', false);
        }

        // Permalink de la vidéo (facultatif : l'id suffit, l'URL est déduite).
        $permalink = $this->fetchPermalink($version, $token, $videoId);

        return SocialPublishResult::success(
            $videoId,
            $permalink ?? "https://www.facebook.com/{$pageId}/videos/{$videoId}",
            ['page_id' => $pageId]
        );
    }

    /** Rien d'asynchrone côté Facebook : publish() est final. */
    public function polish(SocialPostRecord $post): bool
    {
        return false;
    }

    private function fetchPermalink(string $version, string $token, string $videoId): ?string
    {
        try {
            $response = Http::timeout(60)->withToken($token)
                ->get("https://graph.facebook.com/{$version}/{$videoId}", ['fields' => 'permalink_url,permalink']);

            $url = (string) ($response->json('permalink_url') ?: $response->json('permalink') ?: '');

            return $url !== '' ? $url : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function failure(Response $response, string $locale): SocialPublishResult
    {
        $message = (string) ($response->json('error.message') ?? $response->body());
        $code = (int) ($response->json('error.code') ?? 0);
        $retryable = in_array($response->status(), [0, 429, 500, 502, 503, 504], true)
            || in_array($code, [1, 2, 4], true); // erreurs API temporaires connues

        return SocialPublishResult::failure(
            sprintf('Facebook %s (HTTP %d) : %s', strtoupper($locale), $response->status(), SecretScrubber::clean($message, 300)),
            $retryable
        );
    }

    /** Titre du lecteur Facebook : 255 max, coupe douce. */
    private function truncateTitle(string $title): string
    {
        $title = trim($title);

        return mb_strlen($title) > 250 ? mb_substr($title, 0, 249).'…' : $title;
    }
}
