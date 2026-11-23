<?php

namespace App\Services\L4\Google;

use App\Exceptions\L4OAuthException;
use App\Models\Channel;
use App\Models\Upload;
use App\Models\UploadEvent;
use App\Services\L4\Support\SecretScrubber;
use Google\Client as GoogleClient;

/**
 * Gestion des tokens OAuth par chaîne :
 *  - refresh AUTOMATIQUE dès que le token d'accès expire (ou dans les
 *    120 secondes) ;
 *  - refresh token chiffré en base (cast `encrypted`) ;
 *  - détection du cas « invalid_grant » (mode Testing de l'écran de
 *    consentement : refresh token expiré en 7 jours) avec consigne claire.
 */
class TokenManager
{
    /** Marge de refresh avant expiration (secondes). */
    private const REFRESH_MARGIN = 120;

    public function __construct(private ClientFactory $clients) {}

    /**
     * Client Google authentifié pour la chaîne (refresh si nécessaire).
     *
     * @param  Upload|null  $upload  contexte du journal d'événements
     */
    public function authenticatedClient(Channel $channel, ?Upload $upload = null): GoogleClient
    {
        $client = $this->clients->create($channel);

        // Comparaison de timestamps, PAS diffInSeconds() : selon la version
        // de Carbon, diffInSeconds() sur une date FUTURE renvoie une valeur
        // NÉGATIVE, ce qui rendait `expiresSoon` toujours vrai et provoquait
        // un refresh OAuth à chaque appel API (678 refresh/jour observés).
        $expiresAt = $channel->token_expires_at;
        $expiresSoon = $expiresAt === null
            || $expiresAt->getTimestamp() <= time() + self::REFRESH_MARGIN;

        if (! $channel->access_token || $expiresSoon) {
            $this->refresh($channel, $upload);

            // Le refresh vient de persister une NOUVELLE expiration. La
            // variable locale doit être relue : sinon expires_in reste
            // calculé sur l'ancienne date (déjà expirée), max(60, ...)
            // renvoie 60 s et le client Google relance son propre refresh
            // à chaque requête (bug des centaines de refresh/jour).
            $expiresAt = $channel->token_expires_at;
        }

        $client->setAccessToken([
            'access_token' => $channel->access_token,
            // Google attend un nombre de secondes RESTANT POSITIF. Avec un
            // diff signé négatif, max(60, ...) donnait 60 s et le client
            // Google déclenchait son propre refresh à chaque requête.
            'expires_in' => max(60, $expiresAt ? $expiresAt->getTimestamp() - time() : 3600),
            'created' => time() - 1,
        ]);

        return $client;
    }

    /**
     * Rafraîchit le token d'accès et persiste le nouveau token (chiffré).
     */
    public function refresh(Channel $channel, ?Upload $upload = null): void
    {
        if (! $channel->refresh_token) {
            throw new L4OAuthException(
                "Aucun refresh token pour la chaîne {$channel->code} — ".
                "connectez la chaîne avec : php artisan l4:auth {$channel->code}"
            );
        }

        $client = $this->clients->create($channel);
        $startedAt = microtime(true);

        try {
            $tokens = $client->fetchAccessTokenWithRefreshToken($channel->refresh_token);
        } catch (\Throwable $e) {
            $message = SecretScrubber::clean($e->getMessage());

            if (str_contains(strtolower($message), 'invalid_grant')) {
                $message .= " Le refresh token a été refusé. Si l'écran de consentement OAuth du projet ".
                    'Google Cloud est en mode « Testing », le refresh token expire au bout de 7 jours : '.
                    "passez l'écran en PRODUCTION, puis relancez php artisan l4:auth {$channel->code}. ".
                    'Vérifiez aussi l\'accès sur https://myaccount.google.com/permissions.';
            }

            if (str_contains(strtolower($message), 'unauthorized_client')) {
                $message .= " Ce refresh token a été émis par l'ancien client OAuth (autre projet Google) : ".
                    "reconnectez UNIQUEMENT la chaîne {$channel->code} avec php artisan l4:auth {$channel->code}. ".
                    'Le quota est désormais séparé par projet : cette reconnexion est le prix de cette isolation.';
            }

            $this->recordEvent($channel, $upload, (int) ((microtime(true) - $startedAt) * 1000), $message);

            throw new L4OAuthException($message);
        }

        if (is_array($tokens) && ! empty($tokens['error'])) {
            $message = 'OAuth '.$tokens['error'].' pour la chaîne '.$channel->code.'.';

            if (in_array($tokens['error'], ['unauthorized_client', 'invalid_client'], true)) {
                $message .= " Refresh token émis par l'ancien client OAuth : reconnectez la chaîne avec php artisan l4:auth {$channel->code}.";
            }

            $this->recordEvent($channel, $upload, (int) ((microtime(true) - $startedAt) * 1000), $message);

            throw new L4OAuthException($message);
        }

        if (! is_array($tokens) || empty($tokens['access_token'])) {
            $message = 'Réponse OAuth inattendue lors du rafraîchissement du token (chaîne '.$channel->code.').';
            $this->recordEvent($channel, $upload, (int) ((microtime(true) - $startedAt) * 1000), $message);

            throw new L4OAuthException($message);
        }

        $channel->access_token = (string) $tokens['access_token'];

        if (! empty($tokens['refresh_token'])) {
            $channel->refresh_token = (string) $tokens['refresh_token'];
        }

        $channel->token_expires_at = now()->addSeconds((int) ($tokens['expires_in'] ?? 3600));
        $channel->last_token_refresh_at = now();
        $channel->save();

        $this->recordEvent($channel, $upload, (int) ((microtime(true) - $startedAt) * 1000), null);
    }

    private function recordEvent(Channel $channel, ?Upload $upload, int $durationMs, ?string $error): void
    {
        UploadEvent::create([
            'upload_id' => $upload?->id,
            'action' => 'token_refresh',
            'attempt' => (int) ($upload?->attempts ?? 0),
            'error_message' => $error !== null
                ? 'Chaîne '.$channel->code.' : '.SecretScrubber::clean($error)
                : 'Chaîne '.$channel->code.' : token d\'accès rafraîchi.',
            'duration_ms' => $durationMs,
            'created_at' => now(),
        ]);
    }
}
