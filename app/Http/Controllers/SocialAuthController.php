<?php

namespace App\Http\Controllers;

use App\Models\SocialAccount;
use App\Services\L4\Support\SecretScrubber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Connexion OAuth des comptes sociaux (TikTok pour l'instant — Facebook,
 * Instagram et LinkedIn utilisent des tokens longs-durée collés dans .env,
 * TikTok exige un flux OAuth car son token d'accès expire en 24 h).
 *
 *  - GET /l4/social/oauth/{platform}/{locale} : démarre le flux
 *    (redirige vers l'écran de consentement TikTok du compte de la langue) ;
 *  - GET /l4/social/callback/{platform}      : reçoit le code, l'échange
 *    contre les tokens, les CHIFFRE en base (l4_social_accounts).
 *
 * Chaque réseau a son compte FR et son compte AR — exactement comme les
 * deux chaînes YouTube.
 */
class SocialAuthController extends Controller
{
    private const PLATFORMS = ['tiktok'];

    private const LOCALES = ['fr', 'ar'];

    public function start(string $platform, string $locale): RedirectResponse
    {
        [$platform, $locale] = $this->normalize($platform, $locale);

        $clientKey = trim((string) config('social.tiktok.client_key'));

        if ($clientKey === '') {
            return redirect('/')->with('error', 'TikTok non configuré : renseignez TIKTOK_CLIENT_KEY et TIKTOK_CLIENT_SECRET dans le .env de L4 (application TikTok for Developers, produit « Content Posting API »).');
        }

        $nonce = Str::random(40);
        Cache::put('l4:social:oauth:state:'.$platform.':'.$locale, $nonce, now()->addMinutes(15));

        $query = http_build_query([
            'client_key' => $clientKey,
            'scope' => 'user.info.basic,video.publish',
            'response_type' => 'code',
            'redirect_uri' => (string) config('social.tiktok.redirect_uri'),
            'state' => $platform.'|'.$locale.'|'.$nonce,
        ]);

        return redirect()->away('https://www.tiktok.com/v2/auth/authorize/?'.$query);
    }

    public function callback(Request $request, string $platform): RedirectResponse
    {
        if (! in_array(strtolower(trim($platform)), self::PLATFORMS, true)) {
            return redirect('/')->with('error', 'Plateforme sociale inconnue.');
        }

        [$code, $locale, $nonce] = array_pad(
            explode('|', (string) $request->query('state', ''), 3),
            3,
            null
        );

        if (! in_array($locale, self::LOCALES, true)) {
            return redirect('/')->with('error', 'Retour OAuth social invalide (langue inattendue).');
        }

        $expectedNonce = Cache::pull('l4:social:oauth:state:'.$code.':'.$locale);

        if ($code !== $platform || ! $nonce || ! hash_equals((string) $expectedNonce, $nonce)) {
            return redirect('/')->with('error', 'Retour OAuth social invalide ou expiré — relancez « php artisan l4:social:auth tiktok '.strtoupper($locale).' ».');
        }

        if ($request->query('error')) {
            return redirect('/')->with('error', 'Connexion TikTok refusée : '.SecretScrubber::clean((string) $request->query('error'), 200));
        }

        $authorizationCode = (string) $request->query('code', '');

        if ($authorizationCode === '') {
            return redirect('/')->with('error', 'TikTok n\'a pas renvoyé de code d\'autorisation.');
        }

        $clientKey = trim((string) config('social.tiktok.client_key'));
        $clientSecret = trim((string) config('social.tiktok.client_secret'));

        if ($clientKey === '' || $clientSecret === '') {
            return redirect('/')->with('error', 'TikTok non configuré (TIKTOK_CLIENT_KEY/SECRET manquants dans .env).');
        }

        try {
            $response = Http::timeout(60)
                ->asForm()
                ->post('https://open.tiktokapis.com/v2/oauth/token/', [
                    'client_key' => $clientKey,
                    'client_secret' => $clientSecret,
                    'code' => $authorizationCode,
                    'grant_type' => 'authorization_code',
                    'redirect_uri' => (string) config('social.tiktok.redirect_uri'),
                ]);
        } catch (\Throwable $e) {
            return redirect('/')->with('error', 'Échange du code TikTok impossible : '.SecretScrubber::clean($e->getMessage(), 300));
        }

        if ($response->failed()) {
            $message = (string) ($response->json('error_description') ?: $response->body());

            return redirect('/')->with('error', 'TikTok a refusé l\'échange du code : '.SecretScrubber::clean($message, 300));
        }

        $accessToken = (string) ($response->json('data.access_token') ?? '');
        $refreshToken = (string) ($response->json('data.refresh_token') ?? '');
        $openId = (string) ($response->json('data.open_id') ?? '');

        if ($accessToken === '') {
            return redirect('/')->with('error', 'TikTok n\'a pas renvoyé de token d\'accès.');
        }

        SocialAccount::query()->updateOrCreate(
            ['platform' => $code, 'locale' => $locale],
            [
                'label' => 'TikTok '.strtoupper($locale),
                'external_user_id' => $openId !== '' ? $openId : null,
                'access_token' => $accessToken,
                'refresh_token' => $refreshToken !== '' ? $refreshToken : null,
                'token_expires_at' => now()->addSeconds((int) ($response->json('data.expires_in') ?? 86400)),
                'refresh_expires_at' => now()->addSeconds((int) ($response->json('data.refresh_expires_in') ?? 31536000)),
                'last_token_refresh_at' => now(),
            ]
        );

        return redirect('/')->with(
            'status',
            "TikTok {$locale} connecté (tokens chiffrés en base, rafraîchis automatiquement). Les vidéos {$locale} seront republiées sur ce compte TikTok dès leur publication YouTube."
        );
    }

    /** @return array{0: string, 1: string} [platform, locale] */
    private function normalize(string $platform, string $locale): array
    {
        $platform = strtolower(trim($platform));
        $locale = strtolower(trim($locale));

        if (! in_array($platform, self::PLATFORMS, true) || ! in_array($locale, self::LOCALES, true)) {
            abort(404, 'Plateforme ou langue inconnue.');
        }

        return [$platform, $locale];
    }
}
