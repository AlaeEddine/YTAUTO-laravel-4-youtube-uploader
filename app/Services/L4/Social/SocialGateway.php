<?php

namespace App\Services\L4\Social;

/**
 * Contrat d'une passerelle de réseau social (une classe par plateforme,
 * une instance par plateforme — la locale fait partie de la payload).
 */
interface SocialGateway
{
    /** Clé de la plateforme : facebook | tiktok | instagram | linkedin. */
    public function platform(): string;

    /** Nom affiché : Facebook, TikTok, Instagram, LinkedIn. */
    public function label(): string;

    /** La locale (fr|ar) est-elle prête à publier (identifiants complets) ? */
    public function isConfigured(string $locale): bool;

    /** Variables d'environnement attendues (affichage doctor / erreur). */
    public function requiredEnv(string $locale): string;

    /** Publier la vidéo sur le compte de la langue donnée. */
    public function publish(SocialPostPayload $payload): SocialPublishResult;

    /**
     * Nettoyage après coup (idempotent) : par exemple rafraîchissement
     * d'un traitement asynchrone côté plateforme. Retourne true si l'état
     * du post a changé.
     */
    public function polish(SocialPostRecord $post): bool;
}
