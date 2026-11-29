<?php

namespace App\Services\L4;

use App\Exceptions\L4OAuthException;
use App\Models\Upload;
use Google\Service\Exception as GoogleServiceException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Support\Carbon;

/**
 * Politique de REPRISE automatique des enrichissements (miniature,
 * sous-titres, playlist, commentaire) qui ont échoué.
 *
 * Un enrichissement n'est jamais bloquant pour la publication, mais un
 * échec ne doit pas être définitif : YouTube peut refuser `thumbnails.set`
 * tant que la chaîne n'est pas vérifiée, puis l'accepter quelques minutes
 * plus tard sans que l'opérateur ait à relancer quoi que ce soit.
 *
 * L'état est stocké dans `l4_uploads.meta.enrich_retry` (aucune migration
 * de schéma, aucun statut supplémentaire dans l'ENUM) :
 *
 *   enrich_retry.thumbnail = [
 *     'attempts'  => 3,
 *     'next_at'   => '2026-11-24T20:00:00+01:00',
 *     'last_code' => 'permission_denied',
 *   ]
 *
 * `l4:sync` remet l'étape en `pending` quand `next_at` est atteint puis
 * redispatch l'upload ; `UploadPipeline::process()` ne refait JAMAIS
 * l'upload vidéo quand `youtube_video_id` existe déjà.
 */
final class EnrichmentRetry
{
    /** @var string[] */
    public const STEPS = ['thumbnail', 'caption', 'playlist', 'comment'];

    /** 24 tentatives × 1 h = rattrapage sur 24 h après correction du compte. */
    public const MAX_ATTEMPTS = 24;

    public const PERMISSION_WAIT_MINUTES = 60;

    public const TRANSIENT_WAIT_MINUTES = 5;

    /**
     * @return 'quota'|'permission'|'oauth'|'transient'|'permanent'
     */
    public static function classify(\Throwable $e): string
    {
        $message = strtolower($e->getMessage());
        $reason = '';

        if ($e instanceof GoogleServiceException) {
            $reason = strtolower((string) ($e->getErrors()[0]['reason'] ?? ''));
        }

        if (in_array($reason, ['quotaexceeded', 'dailylimitexceeded', 'uploadlimitexceeded'], true)) {
            return 'quota';
        }

        // 403 YouTube : « The authenticated user doesn't have permissions
        // to upload and set custom video thumbnails. » Le scope OAuth est
        // bon : c'est la vérification du compte/channel qui manque.
        if (str_contains($message, "doesn't have permissions")
            || str_contains($message, 'does not have permission')
            || str_contains($message, 'insufficient permissions')
            || str_contains($message, 'not sufficient permission')) {
            return 'permission';
        }

        if ($e instanceof L4OAuthException || $reason === 'unauthorized_client'
            || $reason === 'invalid_grant' || $reason === 'invalid_token') {
            return 'oauth';
        }

        if ($e instanceof TransferException
            || $e->getCode() >= 500 || $e->getCode() === 429) {
            return 'transient';
        }

        return 'permanent';
    }

    /** Code événement lisible dans `l4_upload_events.error_code`. */
    public static function eventCode(\Throwable $e): string
    {
        return match (self::classify($e)) {
            'permission' => 'permission_denied',
            'quota' => 'quota',
            'oauth' => 'oauth',
            'transient' => 'transient',
            default => 'api_error',
        };
    }

    /** Planifie (ou abandonne) une reprise. Appelé sur l'objet en mémoire. */
    public static function schedule(Upload $upload, string $step, \Throwable $e): void
    {
        $kind = self::classify($e);

        if (! in_array($kind, ['permission', 'transient', 'quota'], true)) {
            return; // OAuth / erreur définitive : rien à rejouer seul
        }

        $meta = $upload->meta ?? [];
        $retries = is_array($meta['enrich_retry'] ?? null) ? $meta['enrich_retry'] : [];
        $current = is_array($retries[$step] ?? null) ? $retries[$step] : [];
        $attempts = (int) ($current['attempts'] ?? 0) + 1;

        if ($attempts > self::MAX_ATTEMPTS) {
            return;
        }

        $minutes = match ($kind) {
            'permission' => self::PERMISSION_WAIT_MINUTES,
            'quota' => self::minutesUntilQuotaReset(),
            default => min(60, self::TRANSIENT_WAIT_MINUTES * (2 ** ($attempts - 1))),
        };

        $retries[$step] = [
            'attempts' => $attempts,
            'next_at' => Carbon::now()->addMinutes($minutes)->toIso8601String(),
            'last_code' => $kind,
        ];

        $meta['enrich_retry'] = $retries;
        $upload->meta = $meta;
    }

    private static function minutesUntilQuotaReset(): int
    {
        $now = Carbon::now('America/Los_Angeles');
        $reset = $now->copy()->addDay()->startOfDay()->addMinutes(5);

        return max(15, (int) $now->diffInMinutes($reset, false));
    }

    /**
     * Reconnexion OAuth réussie : on avance la reprise à maintenant pour
     * cette étape, sans toucher aux tentatives déjà effectuées. C'est le
     * moteur qui réessaie tout seul dès que le compte est de nouveau
     * autorisé — aucun opérateur ne doit relancer une miniature à la main.
     */
    public static function retryNow(Upload $upload, string $step, ?string $marker = null): void
    {
        if (! in_array($step, self::STEPS, true)) {
            return;
        }

        $meta = $upload->meta ?? [];
        $retries = is_array($meta['enrich_retry'] ?? null) ? $meta['enrich_retry'] : [];
        $state = is_array($retries[$step] ?? null) ? $retries[$step] : null;

        if ($state === null || (int) ($state['attempts'] ?? 0) >= self::MAX_ATTEMPTS) {
            return;
        }

        $state['next_at'] = Carbon::now()->toIso8601String();

        if ($marker !== null) {
            $state['renewed_at'] = $marker;
        }

        $retries[$step] = $state;
        $meta['enrich_retry'] = $retries;
        $upload->meta = $meta;
        $upload->save();
    }

    /** Succès : on efface l'historique de reprise de cette étape. */
    public static function clear(Upload $upload, string $step): void
    {
        $meta = $upload->meta ?? [];

        if (! is_array($meta['enrich_retry'] ?? null) || ! isset($meta['enrich_retry'][$step])) {
            return;
        }

        unset($meta['enrich_retry'][$step]);

        if ($meta['enrich_retry'] === []) {
            unset($meta['enrich_retry']);
        }

        $upload->meta = $meta;
    }

    /** Vrai si l'étape doit être remise en `pending` lors du prochain sync. */
    public static function due(Upload $upload, string $step): bool
    {
        $retries = $upload->meta['enrich_retry'] ?? null;

        if (! is_array($retries) || ! is_array($retries[$step] ?? null)) {
            return false;
        }

        $state = $retries[$step];

        if ((int) ($state['attempts'] ?? 0) >= self::MAX_ATTEMPTS) {
            return false;
        }

        $nextAt = $state['next_at'] ?? null;

        if (! is_string($nextAt) || $nextAt === '') {
            return false;
        }

        try {
            return Carbon::parse($nextAt)->lessThanOrEqualTo(Carbon::now());
        } catch (\Throwable) {
            return false;
        }
    }
}
