<?php

namespace App\Http\Controllers;

use App\Models\Channel;
use App\Models\Upload;
use App\Services\L4\EnrichmentRetry;
use App\Services\L4\Google\ChannelIdentity;
use App\Services\L4\Google\ClientFactory;
use App\Services\L4\Support\SecretScrubber;
use App\Services\L4\UploadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Connexion OAuth des chaînes.
 *
 *  - GET /l4/oauth/{channel}  : démarre le flux (redirige vers Google) ;
 *  - GET /oauth/callback (ou retour racine « /?code=… » intercepté par
 *    HandleOAuthRootCallback) : reçoit le code, l'échange contre les
 *    tokens, les chiffre en base (casts encrypted), puis re-dispatch
 *    les uploads en attente de la chaîne.
 *
 * Le client OAuth Google doit être de type « Application Web » : la règle
 * est la correspondance EXACTE de l'URI (hôte, port, slash final compris —
 * « localhost » et « 127.0.0.1 » sont deux URI différentes). La correspondance
 * « port de bouclage ignoré » n'existe que pour les clients « Desktop ».
 * Voir ClientFactory et config/youtube.php.
 */
class OAuthController extends Controller
{
    public function start(Request $request, string $channel, ClientFactory $clients): RedirectResponse
    {
        $channel = $this->findChannel($channel);

        // Google n'accepte en http QUE les hôtes de bouclage (localhost /
        // 127.0.0.1) — tout autre hôte (ex. http://l4.ytauto.local servi par
        // Apache) serait refusé d'office. On renvoie alors le navigateur vers
        // le serveur OAuth dédié (start-oauth-local.bat : artisan serve sur
        // http://127.0.0.1:8000), où l'URI de redirection est enregistrée.
        if (! $this->isLoopbackRequest($request)) {
            $start = rtrim((string) config('youtube.oauth_start_uri'), '/').'/'.$channel->code;

            return redirect()->away($start);
        }

        // Auto-détection sur l'hôte de bouclage réellement utilisé : la
        // valeur envoyée à Google est EXACTEMENT l'origine du navigateur
        // (http://127.0.0.1:8000/ ou http://localhost:8000/), donc le retour
        // OAuth atterrit TOUJOURS sur ce même serveur artisan qui servait
        // déjà la demande. Ces deux URI doivent être déclarées à l'identique
        // dans la console Google Cloud du projet de la chaîne.
        $redirectUri = $this->loopbackRedirectUri($request);

        try {
            $client = $clients->create($channel, $redirectUri);
        } catch (\Throwable $e) {
            return redirect('/')->with('error', $e->getMessage());
        }

        $nonce = Str::random(40);
        Cache::put('l4:oauth:state:'.$channel->code, $nonce, now()->addMinutes(15));
        $client->setState($channel->code.'|'.$nonce);

        return redirect()->away($client->createAuthUrl());
    }

    public function callback(
        Request $request,
        ClientFactory $clients,
        UploadService $uploads,
        ChannelIdentity $identity,
    ): RedirectResponse {
        [$code, $nonce] = array_pad(explode('|', (string) $request->query('state', ''), 2), 2, null);

        if (! in_array($code, ['fr', 'ar'], true)) {
            return redirect('/')->with('error', 'Retour OAuth invalide (state inattendu).');
        }

        $expectedNonce = Cache::pull('l4:oauth:state:'.$code);

        if (! $nonce || ! hash_equals((string) $expectedNonce, $nonce)) {
            return redirect('/')->with('error', 'Retour OAuth invalide ou expiré (state incorrect) — relancez la connexion de la chaîne.');
        }

        $channel = Channel::query()->where('code', $code)->firstOrFail();

        if ($request->query('error')) {
            return redirect('/')->with('error', 'Connexion refusée côté Google : '.SecretScrubber::clean((string) $request->query('error'), 200));
        }

        $authorizationCode = (string) $request->query('code', '');

        if ($authorizationCode === '') {
            return redirect('/')->with('error', 'Google n\'a pas renvoyé de code d\'autorisation.');
        }

        try {
            // L'échange du code doit présenter à Google la MÊME URI que celle
            // envoyée au consentement : Google y renvoie exactement le
            // navigateur, donc l'origine de la requête de retour EST cette
            // URI (chemin racine « / » ou variante « /oauth/callback »).
            $client = $clients->create($channel, $this->requestRedirectUri($request));
            $tokens = $client->fetchAccessTokenWithAuthCode($authorizationCode);
        } catch (\Throwable $e) {
            return redirect('/')->with('error', 'Échec de l\'échange du code OAuth : '.SecretScrubber::clean($e->getMessage(), 300));
        }

        if (! is_array($tokens) || empty($tokens['access_token'])) {
            return redirect('/')->with('error', 'Réponse OAuth inattendue de Google (aucun token d\'accès).');
        }

        // Vérification de l'identité AVANT d'enregistrer les tokens :
        // une chaîne FR ne doit jamais recevoir les vidéos AR, et inversement.
        $client->setAccessToken($tokens);

        $identityData = null;
        $identityWarning = null;
        try {
            $identityData = $identity->fetch($client);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            $isQuota = str_contains($msg, 'quotaExceeded') || str_contains($msg, 'exceeded your') || str_contains($msg, 'dailyLimitExceeded') || str_contains($msg, 'rateLimitExceeded') || str_contains($msg, 'userRateLimitExceeded');
            if (! $isQuota) {
                return redirect('/')->with('error', 'Connexion Google réussie, mais impossible de vérifier la chaîne YouTube : '.SecretScrubber::clean($msg, 300).' Aucun token n\'a été enregistré.');
            }
            $identityWarning = 'Identité YouTube non vérifiée (quota API dépassé lors de channels.list). Tokens enregistrés; vérification identité à refaire après reset quota.';
        }

        $expected = $identity->normalizeHandle((string) ($channel->handle ?: config("youtube.expected_handles.{$channel->code}", '')));
        $actual = $identityData ? $identity->normalizeHandle((string) ($identityData['handle'] ?? '')) : '';

        if ($identityData && $expected !== '' && $actual !== $expected) {
            return redirect('/')->with('error', sprintf(
                'Mauvais compte Google : la chaîne autorisée est %s (« %s »), alors que la chaîne %s doit être %s. Aucun token n\'a été enregistré — relancez la connexion avec le compte propriétaire de %s.',
                $actual !== '' ? $actual : 'sans @handle',
                $identityData['title'] !== '' ? $identityData['title'] : 'titre inconnu',
                strtoupper($channel->code),
                $expected,
                $expected
            ));
        }

        $alreadyLinked = $identityData
            ? Channel::query()
                ->where('youtube_channel_id', $identityData['id'])
                ->where('id', '!=', $channel->id)
                ->exists()
            : false;

        if ($alreadyLinked) {
            return redirect('/')->with('error', 'Cette chaîne YouTube est déjà reliée à l\'autre chaîne L4. Utilisez deux comptes Google distincts (un par chaîne).');
        }

        $channel->access_token = (string) $tokens['access_token'];

        // Google ne renvoie le refresh token qu'à la première autorisation
        // (ou après révocation) : sinon on conserve l'existant.
        $gotRefreshToken = ! empty($tokens['refresh_token']);

        if ($gotRefreshToken) {
            $channel->refresh_token = (string) $tokens['refresh_token'];
        }

        $channel->token_expires_at = now()->addSeconds((int) ($tokens['expires_in'] ?? 3600));
        $channel->last_token_refresh_at = now();
        if ($identityData) {
            $channel->youtube_channel_id = $identityData['id'];
            $channel->handle = $actual !== '' ? $actual : $channel->handle;
            $channel->uploads_playlist_id = $identityData['uploads_playlist_id'] ?: $channel->uploads_playlist_id;
        }
        $channel->save();

        $dispatched = $uploads->dispatchPendingForChannel($channel);

        // Une reconnexion réussie est le signal que le compte est de nouveau
        // autorisé : on avance immédiatement les enrichissements en échec
        // (miniatures refusées tant que la chaîne n'était pas vérifiée, etc.).
        // Le moteur les redispatchera sans ré-uploader la vidéo.
        $retried = 0;

        foreach (Upload::query()->where('channel_id', $channel->id)->get() as $upload) {
            foreach (EnrichmentRetry::STEPS as $step) {
                $field = $step.'_status';

                if ($upload->{$field} === 'failed') {
                    $marker = $channel->last_token_refresh_at !== null
                        ? Carbon::parse($channel->last_token_refresh_at)->toIso8601String()
                        : null;
                    EnrichmentRetry::retryNow($upload, $step, $marker);
                    $retried++;
                }
            }
        }

        $identityLabel = $identityData
            ? ($identityData['handle'] ?: $identityData['title'] ?: 'identité vérifiée')
            : 'identité non vérifiée (quota)';
        $status = "Chaîne {$channel->code} connectée à YouTube ({$identityLabel}) — {$dispatched} upload(s) en attente relancé(s), {$retried} enrichissement(s) repris immédiatement.";

        if ($identityWarning) {
            $status .= ' '.$identityWarning;
        }

        if (! $gotRefreshToken) {
            $status .= ' Attention : Google n\'a pas renvoyé de refresh token (un refresh token a déjà été émis pour ce compte). Si nécessaire, révoquez l\'accès sur https://myaccount.google.com/permissions puis relancez php artisan l4:auth '.$channel->code.'.';
        }

        return redirect('/')->with($identityWarning ? 'warning' : 'status', $status);
    }

    private function findChannel(string $code): Channel
    {
        $code = strtolower(trim($code));

        if (! in_array($code, ['fr', 'ar'], true)) {
            abort(404, 'Chaîne inconnue : fr|ar');
        }

        return Channel::query()->where('code', $code)->firstOrFail();
    }

    /** La demande arrive-t-elle sur un hôte de bouclage (http) ? */
    private function isLoopbackRequest(Request $request): bool
    {
        $host = strtolower($request->getHost());

        return in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
    }

    /**
     * URI de redirection = origine EXACTE du navigateur (chemin racine,
     * slash final toujours présent — la correspondance Google est octet
     * par octet). Le port est celui sur lequel le serveur artisan répond
     * réellement (8000 via start-oauth-local.bat).
     */
    private function loopbackRedirectUri(Request $request): string
    {
        $scheme = $request->isSecure() ? 'https' : 'http';
        $host = strtolower($request->getHost());
        $port = (int) $request->getPort();

        if ($port === 80 || $port === 443) {
            return $scheme.'://'.$host.'/';
        }

        return $scheme.'://'.$host.':'.$port.'/';
    }

    /**
     * URI réellement utilisée au consentement : Google renvoie le navigateur
     * EXACTEMENT vers l'URI de redirection envoyée — l'origine de la requête
     * de retour la restitue donc telle quelle (racine « / » ou variante
     * déclarée « /oauth/callback »).
     */
    private function requestRedirectUri(Request $request): string
    {
        $scheme = $request->isSecure() ? 'https' : 'http';
        $host = strtolower($request->getHost());
        $port = (int) $request->getPort();
        $origin = $port === 80 || $port === 443
            ? $scheme.'://'.$host
            : $scheme.'://'.$host.':'.$port;
        $path = '/'.trim($request->getPathInfo(), '/');

        return $origin.$path;
    }
}
