<?php

namespace App\Services\L4\Social;

/**
 * Fabrique des passerelles sociales.
 *
 * SOCIAL_GATEWAY=fake → les quatre plateformes sont simulées (tests de
 * toute la chaîne sans compte réel). Sinon, passerelles réelles ; les
 * plateformes non configurées (identifiants vides) ne créent AUCUN post :
 * `isConfigured($locale)` décide, la locale est TOUJOURS fr ou ar.
 *
 * @return array<string, SocialGateway> clé = plateforme
 */
class SocialGatewayFactory
{
    public const PLATFORMS = ['facebook', 'tiktok', 'instagram', 'linkedin'];

    public function all(): array
    {
        if (((string) config('social.gateway')) === 'fake') {
            $fakes = [];

            foreach (self::PLATFORMS as $platform) {
                $fakes[$platform] = new FakeSocialGateway($platform);
            }

            return $fakes;
        }

        return [
            'facebook' => new FacebookGateway(new SocialCaption),
            'tiktok' => new TiktokGateway(new SocialCaption),
            'instagram' => new InstagramGateway(new SocialCaption),
            'linkedin' => new LinkedinGateway(new SocialCaption),
        ];
    }

    public function for(string $platform): ?SocialGateway
    {
        $gateways = $this->all();

        return $gateways[$platform] ?? null;
    }

    /** Plateformes prêtes à publier pour une langue donnée. */
    public function configuredFor(string $locale): array
    {
        $ready = [];

        foreach ($this->all() as $platform => $gateway) {
            if ($gateway->isConfigured($locale)) {
                $ready[$platform] = $gateway;
            }
        }

        return $ready;
    }

    public function labels(): array
    {
        $labels = [];

        foreach ($this->all() as $platform => $gateway) {
            $labels[$platform] = $gateway->label();
        }

        return $labels;
    }
}
