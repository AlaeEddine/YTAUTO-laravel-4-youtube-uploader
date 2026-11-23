<?php

namespace App\Console\Commands;

use App\Models\SocialAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * l4:social:auth {platform} {fr|ar} — connexion OAuth d'un compte social
 * (TikTok : son token d'accès expire en 24 h, le flux OAuth intégré le
 * renouvelle automatiquement via le refresh token).
 *
 * Comme l4:auth pour YouTube : affiche l'URL de consentement du compte de
 * la langue, le retour est traité par /l4/social/callback/{platform}, les
 * tokens sont chiffrés en base (l4_social_accounts).
 *
 * Facebook, Instagram et LinkedIn utilisent des tokens longs-durée collés
 * dans .env (pas de flux nécessaire) — voir config/social.php.
 */
class SocialAuthCommand extends Command
{
    protected $signature = 'l4:social:auth
        {platform : tiktok}
        {locale : fr|ar}';

    protected $description = 'Connecter un compte social à sa langue (OAuth TikTok)';

    public function handle(): int
    {
        $platform = strtolower(trim((string) $this->argument('platform')));
        $locale = strtolower(trim((string) $this->argument('locale')));

        if ($platform !== 'tiktok') {
            $this->components->error('Plateforme non prise en charge pour l\'OAuth : seules « tiktok » (Facebook/Instagram/LinkedIn utilisent des tokens .env — voir config/social.php).');

            return self::FAILURE;
        }

        if (! in_array($locale, ['fr', 'ar'], true)) {
            $this->components->error('Argument invalide : l4:social:auth tiktok {fr|ar}.');

            return self::FAILURE;
        }

        $clientKey = trim((string) config('social.tiktok.client_key'));

        if ($clientKey === '') {
            $this->components->error('TikTok non configuré : renseignez TIKTOK_CLIENT_KEY et TIKTOK_CLIENT_SECRET dans le .env de L4 (application TikTok for Developers, produit « Content Posting API », redirection : '.(string) config('social.tiktok.redirect_uri').').');

            return self::FAILURE;
        }

        $nonce = Str::random(40);
        Cache::put('l4:social:oauth:state:'.$platform.':'.$locale, $nonce, now()->addMinutes(15));

        $url = 'https://www.tiktok.com/v2/auth/authorize/?'.http_build_query([
            'client_key' => $clientKey,
            'scope' => 'user.info.basic,video.publish',
            'response_type' => 'code',
            'redirect_uri' => (string) config('social.tiktok.redirect_uri'),
            'state' => $platform.'|'.$locale.'|'.$nonce,
        ]);

        $account = SocialAccount::findAccount($platform, $locale);

        $this->newLine();
        $this->components->twoColumnDetail('Compte', 'TikTok '.strtoupper($locale));
        $this->components->twoColumnDetail('Déjà connecté', $account !== null ? 'oui (token chiffré en base, rafraîchi automatiquement)' : 'non');
        $this->newLine();
        $this->line(' 1. Lancez start-oauth-local.bat (serveur loopback http://127.0.0.1:8000).');
        $this->newLine();
        $this->line(' 2. Ouvrez cette URL avec le COMPTE TikTok de la langue '.strtoupper($locale).' :');
        $this->newLine();
        $this->line(" <href={$url}>{$url}</>");
        $this->newLine();
        $this->line(' 3. Après le consentement, TikTok redirige vers L4 : les tokens sont');
        $this->line('    chiffrés en base et les vidéos '.strtoupper($locale).' seront republiées sur ce compte');
        $this->line('    dès leur publication YouTube.');
        $this->newLine();
        $this->components->warn(
            'Déclarez la redirection « '.(string) config('social.tiktok.redirect_uri').' » à l\'IDENTIQUE dans TikTok for Developers > votre application > Login Kit.'
        );
        $this->components->warn(
            'privacy_level SELF_ONLY (défaut) : tant que l\'application TikTok n\'a pas passé l\'audit « Direct Post », les vidéos restent privées (brouillons). Passez TIKTOK_PRIVACY_'.$locale.'=PUBLIC_TO_EVERYONE après approbation.'
        );

        return self::SUCCESS;
    }
}
