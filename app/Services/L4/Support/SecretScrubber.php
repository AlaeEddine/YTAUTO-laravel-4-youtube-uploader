<?php

namespace App\Services\L4\Support;

/**
 * Nettoie tout message d'erreur avant stockage (l4_uploads.last_error,
 * l4_upload_events.error_message, logs) : AUCUN secret ne doit jamais
 * apparaître en clair (tokens OAuth, clés API, URLs d'upload signées).
 */
class SecretScrubber
{
    /** Motifs de masquage (jetons d'accès, refresh tokens, clés API, requêtes signées). */
    private const PATTERNS = [
        // Jetons d'accès Google (ya29.…)
        '/ya29\.[A-Za-z0-9._\-]+/' => '[JETON MASQUÉ]',
        // Refresh tokens Google (1//…)
        '/1\/\/[A-Za-z0-9._\-]+/' => '[JETON MASQUÉ]',
        // Clés API Google (AIza…)
        '/AIza[A-Za-z0-9_\-]{20,}/' => '[CLÉ MASQUÉE]',
        // JSON de tokens
        '/("access_token"\s*:\s*")[^"]+(")/' => '$1[MASQUÉ]$2',
        '/("refresh_token"\s*:\s*")[^"]+(")/' => '$1[MASQUÉ]$2',
        // Paramètres d'URL sensibles
        '/(access_token=)[^&\s"\']+/i' => '$1[MASQUÉ]',
        '/(refresh_token=)[^&\s"\']+/i' => '$1[MASQUÉ]',
        '/(upload_id=)[^&\s"\']+/i' => '$1[MASQUÉ]',
        '/(key=)[^&\s"\']+/i' => '$1[MASQUÉE]',
        // En-têtes Authorization
        '/Bearer\s+[A-Za-z0-9._\-]+/i' => 'Bearer [MASQUÉ]',
    ];

    public static function clean(?string $message, int $maxLength = 4000): string
    {
        $message = (string) $message;

        $cleaned = preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $message);

        if ($cleaned === null) {
            return mb_substr($message, 0, $maxLength);
        }

        return mb_substr($cleaned, 0, $maxLength);
    }
}
