<?php

namespace App\Services\L4\Social;

use App\Services\L4\Support\SecretScrubber;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * LinkedIn — vidéo native + post sur le fil du MEMBRE de la langue.
 *
 * Flux « Assets » (API officielle des vidéos) :
 *  1. POST /v2/assets?action=registerUpload → urn de l'asset + uploadUrl ;
 *  2. PUT du fichier binaire vers uploadUrl ;
 *  3. POST /v2/posts avec l'asset en média → urn:li:share:… (permalink).
 *
 * Token d'accès membre (permission w_member_social) collé dans .env —
 * voir config/social.php pour l'obtenir (valide ~60 jours).
 */
class LinkedinGateway implements SocialGateway
{
    private SocialCaption $captions;

    public function __construct(SocialCaption $captions)
    {
        $this->captions = $captions;
    }

    public function platform(): string
    {
        return 'linkedin';
    }

    public function label(): string
    {
        return 'LinkedIn';
    }

    public function isConfigured(string $locale): bool
    {
        $config = (array) config("social.linkedin.{$locale}");

        return filled($config['person_urn'] ?? null) && filled($config['access_token'] ?? null);
    }

    public function requiredEnv(string $locale): string
    {
        $upper = strtoupper($locale);

        return "LINKEDIN_PERSON_URN_{$upper} / LINKEDIN_ACCESS_TOKEN_{$upper}";
    }

    public function publish(SocialPostPayload $payload): SocialPublishResult
    {
        $locale = $payload->language;
        $config = (array) config("social.linkedin.{$locale}");
        $personUrn = trim((string) ($config['person_urn'] ?? ''));
        $token = trim((string) ($config['access_token'] ?? ''));

        if ($personUrn === '' || $token === '') {
            return SocialPublishResult::failure(
                sprintf(
                    'LinkedIn %s non configuré : renseignez LINKEDIN_PERSON_URN_%s et LINKEDIN_ACCESS_TOKEN_%s dans le .env de L4 (voir config/social.php pour le pas-à-pas).',
                    strtoupper($locale), strtoupper($locale), strtoupper($locale)
                ),
                false
            );
        }

        if (! is_file($payload->videoPath) || $payload->videoSize <= 0) {
            return SocialPublishResult::failure("Fichier vidéo introuvable : {$payload->videoPath}", false);
        }

        // 1) Enregistrement de l'asset vidéo.
        try {
            $register = $this->client($token)->withHeaders([
                'X-Restli-Protocol-Version' => '2.0.0',
            ])->post('https://api.linkedin.com/v2/assets?action=registerUpload', [
                'registerUploadRequest' => [
                    'recipes' => ['urn:li:digitalmediaRecipe:feedshare-video'],
                    'owner' => $personUrn,
                    'serviceRelationships' => [
                        [
                            'relationshipType' => 'OWNER',
                            'identifier' => 'urn:li:userGeneratedContent',
                        ],
                    ],
                ],
            ]);
        } catch (\Throwable $e) {
            return SocialPublishResult::failure('Réseau LinkedIn injoignable : '.SecretScrubber::clean($e->getMessage(), 300));
        }

        if ($register->failed()) {
            return $this->failure($register, $locale, 'registerUpload');
        }

        $assetUrn = (string) ($register->json('value.asset') ?? '');
        $instructions = (array) ($register->json('value.uploadInstructions') ?? []);

        if ($assetUrn === '' || $instructions === []) {
            return SocialPublishResult::failure('LinkedIn n\'a renvoyé ni asset ni URL d\'upload.', false);
        }

        // 2) Upload du fichier (chaque instruction couvre une plage d'octets).
        $upload = $this->uploadInstructions($token, $instructions, $payload->videoPath, $payload->videoSize);

        if ($upload !== null) {
            return SocialPublishResult::failure($upload, true, $assetUrn);
        }

        // 3) Vérification (best effort — l'échec n'empêche pas le post).
        try {
            $this->client($token)->withHeaders([
                'X-Restli-Protocol-Version' => '2.0.0',
            ])->post('https://api.linkedin.com/v2/assets?action=verifyUpload', [
                'verifyUploadRequest' => ['asset' => $assetUrn],
            ]);
        } catch (\Throwable) {
            // non bloquant
        }

        // 4) Création du post avec la vidéo.
        $commentary = $this->captions->caption(
            $payload,
            (int) config('social.limits.linkedin_commentary', 2900),
            8
        );
        $mediaTitle = mb_substr(trim($payload->title), 0, (int) config('social.limits.linkedin_media_title', 190));

        try {
            $post = $this->client($token)->withHeaders([
                'X-Restli-Protocol-Version' => '2.0.0',
            ])->post('https://api.linkedin.com/v2/posts', [
                'author' => $personUrn,
                'commentary' => $commentary,
                'visibility' => 'PUBLIC',
                'distribution' => [
                    'feedDistribution' => 'MAIN_FEED',
                    'targetEntities' => [],
                    'thirdPartyDistributionChannels' => [],
                ],
                'content' => [
                    'media' => [
                        'id' => $assetUrn,
                        'title' => ['text' => $mediaTitle],
                    ],
                ],
                'lifecycleState' => 'PUBLISHED',
                'isReshare' => false,
            ]);
        } catch (\Throwable $e) {
            return SocialPublishResult::failure('Réseau LinkedIn injoignable (post) : '.SecretScrubber::clean($e->getMessage(), 300), true, $assetUrn);
        }

        if ($post->failed()) {
            return $this->failure($post, $locale, 'posts', $assetUrn);
        }

        $postId = (string) ($post->json('id') ?? '');

        if ($postId === '') {
            return SocialPublishResult::failure('LinkedIn n\'a renvoyé aucun identifiant de post.', false, $assetUrn);
        }

        $permalink = 'https://www.linkedin.com/feed/update/'.rawurlencode($postId);

        return SocialPublishResult::success($postId, $permalink, [
            'asset' => $assetUrn,
            'person' => $personUrn,
        ]);
    }

    /** LinkedIn est synchrone : publish() est final. */
    public function polish(SocialPostRecord $post): bool
    {
        return false;
    }

    // ------------------------------------------------------------------

    /**
     * PUT des plages d'octets vers les uploadUrl ; retourne un message
     * d'erreur ou null.
     *
     * @param  array<int, array{uploadUrl?: string, firstByte?: int, lastByte?: int}>  $instructions
     */
    private function uploadInstructions(string $token, array $instructions, string $path, int $size): ?string
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return "Impossible de lire la vidéo : {$path}";
        }

        try {
            foreach ($instructions as $instruction) {
                $url = (string) ($instruction['uploadUrl'] ?? '');
                $first = (int) ($instruction['firstByte'] ?? 0);
                $last = (int) ($instruction['lastByte'] ?? $size - 1);

                if ($url === '') {
                    continue;
                }

                if (ftell($handle) !== $first) {
                    fseek($handle, $first);
                }

                $length = max(0, $last - $first + 1);
                $data = fread($handle, $length);

                if ($data === false || strlen((string) $data) !== $length) {
                    return 'Lecture vidéo interrompue (plage '.$first.'–'.$last.').';
                }

                $response = $this->client($token, (int) config('social.http.timeout', 600))
                    ->withHeaders(['Content-Type' => 'application/octet-stream'])
                    ->withBody($data, 'application/octet-stream')
                    ->put($url);

                if ($response->status() >= 300) {
                    return sprintf(
                        'LinkedIn a refusé une plage d\'upload (HTTP %d) : %s',
                        $response->status(),
                        SecretScrubber::clean(mb_substr((string) $response->body(), 0, 200), 200)
                    );
                }
            }
        } catch (\Throwable $e) {
            return 'Upload LinkedIn interrompu : '.SecretScrubber::clean($e->getMessage(), 300);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        return null;
    }

    private function client(string $token, int $timeout = 120): PendingRequest
    {
        return Http::timeout($timeout)
            ->connectTimeout((int) config('social.http.connect_timeout', 30))
            ->withToken($token);
    }

    private function failure(Response $response, string $locale, string $step, ?string $assetUrn = null): SocialPublishResult
    {
        $message = (string) ($response->json('message') ?? $response->body());
        $retryable = in_array($response->status(), [0, 429, 500, 502, 503, 504], true);

        return SocialPublishResult::failure(
            sprintf('LinkedIn %s — étape %s (HTTP %d) : %s', strtoupper($locale), $step, $response->status(), SecretScrubber::clean($message, 300)),
            $retryable,
            $assetUrn
        );
    }
}
