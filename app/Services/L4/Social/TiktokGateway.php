<?php

namespace App\Services\L4\Social;

use App\Models\SocialAccount;
use App\Services\L4\Support\SecretScrubber;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * TikTok — Content Posting API (publication native, par compte/langue).
 *
 * Flux « Direct Post » FILE_UPLOAD :
 *  1. POST /v2/post/publish/video/init/  → publish_id + upload_url ;
 *  2. PUT de la vidéo par blocs (Content-Range) vers upload_url ;
 *  3. POST /v2/post/publish/status/fetch/ → PUBLISH_COMPLETE (asynchrone,
 *     rattrapé par polish() à chaque passage de l4:sync).
 *
 * Tokens : table l4_social_accounts (flux OAuth l4:social:auth tiktok) ou
 * variable d'env TIKTOK_ACCESS_TOKEN_FR/_AR. Le token d'accès expire en
 * 24 h : il est rafraîchi automatiquement via le refresh token (un an)
 * avant chaque publication.
 *
 * privacy_level SELF_ONLY par défaut : c'est la SEULE valeur acceptée tant
 * que l'application TikTok n'a pas passé l'audit « Direct Post » (voir
 * config/social.php).
 */
class TiktokGateway implements SocialGateway
{
    private SocialCaption $captions;

    public function __construct(SocialCaption $captions)
    {
        $this->captions = $captions;
    }

    public function platform(): string
    {
        return 'tiktok';
    }

    public function label(): string
    {
        return 'TikTok';
    }

    public function isConfigured(string $locale): bool
    {
        return $this->resolveToken($locale) !== null;
    }

    public function requiredEnv(string $locale): string
    {
        $upper = strtoupper($locale);

        return "TIKTOK_CLIENT_KEY + flux « php artisan l4:social:auth tiktok {$locale} » (ou TIKTOK_ACCESS_TOKEN_{$upper} en repli)";
    }

    public function publish(SocialPostPayload $payload): SocialPublishResult
    {
        $locale = $payload->language;
        $credentials = $this->freshCredentials($locale);

        if ($credentials === null) {
            return SocialPublishResult::failure(
                sprintf(
                    'TikTok %s non connecté : lancez « php artisan l4:social:auth tiktok %s » (ou renseignez TIKTOK_ACCESS_TOKEN_%s dans .env).',
                    strtoupper($locale), $locale, strtoupper($locale)
                ),
                false
            );
        }

        [$token, $openId] = $credentials;

        if (! is_file($payload->videoPath) || $payload->videoSize <= 0) {
            return SocialPublishResult::failure("Fichier vidéo introuvable : {$payload->videoPath}", false);
        }

        $privacy = (string) config("social.tiktok.{$locale}.privacy_level", 'SELF_ONLY');
        $title = $this->captions->tiktokCaption($payload);
        $size = $payload->videoSize;
        $chunk = $this->chunkSize($size);

        // 1) Initialisation de la publication.
        try {
            $response = $this->client($token)->post('https://open.tiktokapis.com/v2/post/publish/video/init/', [
                'post_info' => [
                    'title' => $title,
                    'privacy_level' => $privacy,
                    'disable_comment' => false,
                    'disable_duet' => false,
                    'disable_stitch' => false,
                ],
                'source_info' => [
                    'source' => 'FILE_UPLOAD',
                    'video_size' => $size,
                    'chunk_size' => $chunk,
                    'total_chunk_count' => (int) ceil($size / $chunk),
                ],
            ]);
        } catch (\Throwable $e) {
            return SocialPublishResult::failure('Réseau TikTok injoignable : '.SecretScrubber::clean($e->getMessage(), 300));
        }

        if ($response->failed()) {
            return $this->failure($response, $locale, 'init');
        }

        $publishId = (string) ($response->json('data.publish_id') ?? '');
        $uploadUrl = (string) ($response->json('data.upload_url') ?? '');

        if ($publishId === '' || $uploadUrl === '') {
            return SocialPublishResult::failure('TikTok n\'a renvoyé ni publish_id ni upload_url (init).', false, $publishId ?: null);
        }

        // 2) Envoi du fichier par blocs (Content-Range).
        $upload = $this->uploadChunks($token, $uploadUrl, $payload->videoPath, $size, $chunk);

        if ($upload !== null) {
            return SocialPublishResult::failure($upload, true, $publishId);
        }

        // 3) Publication déclenchée — l'état est asynchrone : on mémorise le
        // publish_id et on le POLIT (status/fetch) aux prochains passages.
        return SocialPublishResult::success($publishId, null, [
            'privacy_level' => $privacy,
            'open_id' => $openId,
            'status' => 'processing',
        ]);
    }

    /**
     * Rattrapage asynchrone : interroge le statut réel de la publication
     * (PUBLISH_COMPLETE / FAILED) et complète le post (permalink).
     */
    public function polish(SocialPostRecord $post): bool
    {
        $publishId = $post->externalId();

        if ($publishId === null) {
            return false;
        }

        $credentials = $this->freshCredentials($post->locale());

        if ($credentials === null) {
            return false;
        }

        [$token] = $credentials;

        try {
            $response = $this->client($token)->post('https://open.tiktokapis.com/v2/post/publish/status/fetch/', [
                'publish_id' => $publishId,
            ]);
        } catch (\Throwable) {
            return false; // réseau : le prochain passage réessaiera
        }

        if ($response->failed()) {
            return false;
        }

        $status = (string) ($response->json('data.status') ?? '');
        $meta = $post->meta();
        $previous = (string) ($meta['tiktok_status'] ?? '');

        if ($status === '' || $status === $previous) {
            return false;
        }

        $meta['tiktok_status'] = $status;

        // Deep link / post id du contenu publié (présents une fois complet).
        $deepLink = (string) ($response->json('data.publicaly_available_post.deep_link')
            ?: $response->json('data.publicly_available_post.deep_link')
            ?: $response->json('data.post_id')
            ?: '');

        $meta['tiktok_deep_link'] = $deepLink !== '' ? $deepLink : ($meta['tiktok_deep_link'] ?? '');

        $post->record($publishId, $deepLink !== '' ? $deepLink : null, $meta);

        return true;
    }

    // ------------------------------------------------------------------
    // Tokens
    // ------------------------------------------------------------------

    /**
     * Token d'accès valide : compte OAuth en base (flux l4:social:auth,
     * rafraîchi au besoin) PRIORITAIRE, sinon token collé dans .env.
     *
     * @return array{0: string, 1: ?string}|null [token, open_id]
     */
    private function freshCredentials(string $locale): ?array
    {
        $account = SocialAccount::findAccount('tiktok', $locale);

        if ($account !== null && $account->access_token !== null) {
            if (! $account->accessTokenValid() && $account->hasRefreshToken()) {
                $this->refreshAccountToken($account);
            }

            $account->refresh();

            if ($account->access_token !== null
                && ($account->accessTokenValid() || $account->token_expires_at === null)) {
                return [$account->access_token, $account->external_user_id];
            }
        }

        return $this->resolveToken($locale);
    }

    /**
     * @return array{0: string, 1: ?string}|null [token, open_id] depuis l'env
     */
    private function resolveToken(string $locale): ?array
    {
        $token = trim((string) config("social.tiktok.{$locale}.access_token"));

        if ($token === '') {
            return null;
        }

        $openId = trim((string) config("social.tiktok.{$locale}.open_id"));

        return [$token, $openId !== '' ? $openId : null];
    }

    /**
     * POST /v2/oauth/token/ (grant_type=refresh_token) : renouvelle le
     * token 24 h ET prolonge le refresh token. Échec non bloquant : on
     * retente au prochain passage.
     */
    private function refreshAccountToken(SocialAccount $account): void
    {
        $clientKey = trim((string) config('social.tiktok.client_key'));
        $clientSecret = trim((string) config('social.tiktok.client_secret'));

        if ($clientKey === '' || $clientSecret === '') {
            return;
        }

        try {
            $response = Http::timeout(60)
                ->asForm()
                ->post('https://open.tiktokapis.com/v2/oauth/token/', [
                    'client_key' => $clientKey,
                    'client_secret' => $clientSecret,
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $account->refresh_token,
                ]);

            if ($response->failed()) {
                return;
            }

            $accessToken = (string) ($response->json('data.access_token') ?? '');
            $refreshToken = (string) ($response->json('data.refresh_token') ?? '');

            if ($accessToken === '') {
                return;
            }

            $account->access_token = $accessToken;
            $account->token_expires_at = now()->addSeconds((int) ($response->json('data.expires_in') ?? 86400));
            $account->last_token_refresh_at = now();

            if ($refreshToken !== '') {
                $account->refresh_token = $refreshToken;
                $account->refresh_expires_at = now()->addSeconds((int) ($response->json('data.refresh_expires_in') ?? 31536000));
            }

            $account->save();
        } catch (\Throwable) {
            // Réseau coupé : rien n'est perdu, on retentera.
        }
    }

    // ------------------------------------------------------------------
    // Upload
    // ------------------------------------------------------------------

    /**
     * PUT des blocs vers upload_url ; retourne un message d'erreur ou null.
     */
    private function uploadChunks(string $token, string $uploadUrl, string $path, int $size, int $chunk): ?string
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return "Impossible de lire la vidéo : {$path}";
        }

        try {
            $offset = 0;

            while ($offset < $size) {
                $length = min($chunk, $size - $offset);
                $data = fread($handle, $length);

                if ($data === false || strlen((string) $data) !== $length) {
                    return 'Lecture vidéo interrompue (bloc à l\'octet '.$offset.').';
                }

                $response = Http::timeout((int) config('social.http.timeout', 600))
                    ->connectTimeout((int) config('social.http.connect_timeout', 30))
                    ->withToken($token)
                    ->withHeaders([
                        'Content-Type' => 'video/mp4',
                        'Content-Range' => sprintf('bytes %d-%d/%d', $offset, $offset + $length - 1, $size),
                    ])
                    ->withBody($data, 'video/mp4')
                    ->put($uploadUrl);

                if ($response->status() >= 300) {
                    return sprintf(
                        'TikTok a refusé un bloc d\'upload (HTTP %d) : %s',
                        $response->status(),
                        SecretScrubber::clean(mb_substr((string) $response->body(), 0, 200), 200)
                    );
                }

                $offset += $length;
            }
        } catch (\Throwable $e) {
            return 'Upload TikTok interrompu : '.SecretScrubber::clean($e->getMessage(), 300);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        return null;
    }

    private function chunkSize(int $size): int
    {
        $max = 64 * 1024 * 1024; // 64 Mo : limite de bloc TikTok

        return min(max(1, $size), $max);
    }

    private function client(string $token): \Illuminate\Http\Client\PendingRequest
    {
        return Http::timeout(120)
            ->connectTimeout((int) config('social.http.connect_timeout', 30))
            ->withToken($token)
            ->acceptJson();
    }

    private function failure(Response $response, string $locale, string $step): SocialPublishResult
    {
        $message = (string) ($response->json('error.message') ?: $response->json('error_description') ?: $response->body());
        $retryable = in_array($response->status(), [0, 429, 500, 502, 503, 504], true);

        return SocialPublishResult::failure(
            sprintf('TikTok %s — étape %s (HTTP %d) : %s', strtoupper($locale), $step, $response->status(), SecretScrubber::clean($message, 300)),
            $retryable
        );
    }
}
