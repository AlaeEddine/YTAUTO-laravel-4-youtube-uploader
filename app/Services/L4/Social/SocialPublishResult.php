<?php

namespace App\Services\L4\Social;

/**
 * Résultat d'une tentative de publication sociale.
 *
 * retryable=true  : erreur transitoire (réseau, 5xx, 429) → la file
 *                   retente (backoff 60/300/900/3600 s) ;
 * retryable=false : erreur métier définitive (mauvais identifiants,
 *                   format refusé…) → statut failed, pas de retry inutile.
 */
final class SocialPublishResult
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly bool $success,
        public readonly ?string $externalId = null,
        public readonly ?string $permalink = null,
        public readonly ?string $error = null,
        public readonly bool $retryable = true,
        public readonly array $meta = [],
    ) {}

    /** @param  array<string, mixed>  $meta */
    public static function success(?string $externalId = null, ?string $permalink = null, array $meta = []): self
    {
        return new self(true, $externalId, $permalink, null, false, $meta);
    }

    public static function failure(string $error, bool $retryable = true, ?string $externalId = null): self
    {
        return new self(false, $externalId, null, $error, $retryable);
    }
}
