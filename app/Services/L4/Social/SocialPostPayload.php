<?php

namespace App\Services\L4\Social;

use Illuminate\Support\Carbon;

/**
 * Données d'une publication sociale, prêtes pour une passerelle.
 * Tout est déjà résolu (chemin ABSOLU du fichier vidéo, langue fr|ar,
 * titre L3 avec emojis/FOMO, description L3, URLs d'offre/don/YouTube).
 */
final class SocialPostPayload
{
    /**
     * @param  array<int, string>  $tags
     */
    public function __construct(
        public readonly string $platform,
        public readonly string $language, // fr | ar
        public readonly string $videoPath, // chemin ABSOLU du .mp4
        public readonly int $videoSize, // octets
        public readonly string $title,
        public readonly string $description,
        public array $tags = [],
        public readonly ?string $offerUrl = null,
        public readonly ?string $youtubeUrl = null,
        public readonly string $donationUrl = '',
        public readonly ?string $thumbnailPath = null,
        public readonly ?Carbon $publishAt = null,
    ) {}
}
