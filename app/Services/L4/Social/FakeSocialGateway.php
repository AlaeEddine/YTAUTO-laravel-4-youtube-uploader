<?php

namespace App\Services\L4\Social;

/**
 * Passerelle de SIMULATION (SOCIAL_GATEWAY=fake) : les quatre réseaux
 * répondent en local sans aucun appel API — pour valider toute la
 * mécanique (création des posts, file, retries, polish, dashboard)
 * sans compte réel ni consommation. Ne JAMAIS laisser en production.
 */
class FakeSocialGateway implements SocialGateway
{
    public function __construct(private readonly string $platformKey)
    {
        if ($this->platformKey === '') {
            throw new \InvalidArgumentException('FakeSocialGateway : clé de plateforme vide.');
        }
    }

    public function platform(): string
    {
        return $this->platformKey;
    }

    public function label(): string
    {
        return 'Simulation '.ucfirst($this->platformKey);
    }

    public function isConfigured(string $locale): bool
    {
        return true;
    }

    public function requiredEnv(string $locale): string
    {
        return 'MODE SIMULATION (SOCIAL_GATEWAY=fake) — aucun identifiant requis';
    }

    public function publish(SocialPostPayload $payload): SocialPublishResult
    {
        return SocialPublishResult::success(
            sprintf('fake_%s_%s_%d', $this->platformKey, $payload->language, time()),
            sprintf('https://example.com/fake/%s/%s', $this->platformKey, $payload->language),
            ['simulated' => true]
        );
    }

    public function polish(SocialPostRecord $post): bool
    {
        return false;
    }
}
