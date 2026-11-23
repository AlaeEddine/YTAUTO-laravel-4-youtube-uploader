<?php

namespace App\Services\L4\Social;

use App\Models\SocialPost;

/**
 * Enveloppe sûre d'un post social, passée aux passerelles pendant
 * `polish()` : lecture des champs utiles, mise à jour contrôlée (external
 * id, permalink, meta) — jamais des statuts ni des tentatives, qui
 * appartiennent au SocialPublishingService.
 */
final class SocialPostRecord
{
    public function __construct(private readonly SocialPost $post) {}

    public function id(): int
    {
        return (int) $this->post->id;
    }

    public function platform(): string
    {
        return (string) $this->post->platform;
    }

    public function locale(): string
    {
        return (string) $this->post->locale;
    }

    public function externalId(): ?string
    {
        $value = $this->post->external_id;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @return array<string, mixed> */
    public function meta(): array
    {
        $meta = $this->post->meta;

        return is_array($meta) ? $meta : [];
    }

    /** Mémorise le retour plateforme (identifiants, permalinks, état). */
    public function record(?string $externalId = null, ?string $permalink = null, array $meta = []): void
    {
        $this->post->refresh();

        if ($externalId !== null && $externalId !== '') {
            $this->post->external_id = $externalId;
        }

        if ($permalink !== null && $permalink !== '') {
            $this->post->permalink_url = mb_substr($permalink, 0, 500);
        }

        if ($meta !== []) {
            $this->post->meta = array_replace($this->meta(), $meta);
        }

        $this->post->save();
    }
}
