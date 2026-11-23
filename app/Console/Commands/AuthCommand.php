<?php

namespace App\Console\Commands;

use App\Models\Channel;
use App\Services\L4\Google\ClientFactory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * l4:auth {fr|ar} — connexion OAuth d'une chaîne.
 *
 * Affiche l'URL de consentement Google (projet Google Cloud de la
 * chaîne) ; le retour de Google est traité par la route
 * /oauth/callback qui échange le code, chiffre et stocke les tokens,
 * puis re-dispatch les uploads en attente de la chaîne.
 *
 * Astuce : le dashboard affiche le même lien sous forme de bouton
 * « Connecter » quand la chaîne n'est pas encore authentifiée.
 */
class AuthCommand extends Command
{
    protected $signature = 'l4:auth {channel : Code de la chaîne : fr|ar}';

    protected $description = 'Connecter une chaîne YouTube à son projet Google Cloud (OAuth)';

    public function handle(ClientFactory $clients): int
    {
        $code = strtolower(trim((string) $this->argument('channel')));

        if (! in_array($code, ['fr', 'ar'], true)) {
            $this->components->error('Argument invalide : l4:auth {fr|ar}');

            return self::FAILURE;
        }

        $channel = Channel::query()->where('code', $code)->firstOrFail();

        try {
            $client = $clients->create($channel);
        } catch (\Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        // State signé par un nonce en cache (file driver) — vérifié au callback.
        $nonce = Str::random(40);
        Cache::put('l4:oauth:state:'.$code, $nonce, now()->addMinutes(15));

        $client->setState($code.'|'.$nonce);

        $url = $client->createAuthUrl();
        $redirect = (string) config('youtube.redirect_uri');

        $this->newLine();
        $this->components->twoColumnDetail('Chaîne', "{$channel->handle} — {$channel->label}");
        $this->components->twoColumnDetail('Projet Google (quota)', (string) $channel->google_project);
        $this->components->twoColumnDetail('Scopes demandés', 'youtube.upload, youtube.force-ssl, youtube.readonly, yt-analytics.readonly');
        $this->newLine();
        $this->line(' 1. Déclarez dans Google Cloud Console (projet de CETTE chaîne) :');
        $this->line('    API & Services > Identifiants > votre client OAuth « Application Web » >');
        $this->line('    « URI de redirection autorisées » — ajoutez, à l\'identique (slash final compris) :');
        $this->newLine();
        $this->line('      http://127.0.0.1:8000/');
        $this->line('      http://localhost:8000/');
        $this->newLine();
        $this->line('    Pour un client Web, Google compare OCTET PAR OCTET (hôte, PORT, chemin,');
        $this->line('    slash final) : « localhost » et « 127.0.0.1 » sont deux URI DIFFÉRENTES, et');
        $this->line('    la règle « port de bouclage ignoré » n\'existe que pour les clients Desktop.');
        $this->newLine();
        $this->line(' 2. Lancez start-oauth-local.bat dans le dossier L4 (serveur dédié');
        $this->line('    http://127.0.0.1:8000 — gardez la fenêtre ouverte) puis ouvrez');
        $this->line('    http://127.0.0.1:8000/l4/oauth/'.$code.' dans le navigateur avec le compte');
        $this->line('    propriétaire de la chaîne '.$channel->handle.' :');
        $this->newLine();
        $this->line(" <href={$url}>{$url}</>");
        $this->newLine();
        $this->line(' 3. Validez le consentement Google : vous serez redirigé vers');
        $this->line('    '.$redirect.' — L4 vérifie que le compte');
        $this->line('    correspond bien à '.$channel->handle.', puis enregistre les tokens');
        $this->line('    (chiffrés) et relance les uploads en attente de la chaîne.');
        $this->newLine();

        $this->components->warn(
            'Si l\'écran « Erreur 400 : redirect_uri_mismatch » apparaît : l\'URI envoyée'.
            ' n\'est pas déclarée à l\'identique dans la console du projet de CETTE chaîne.'.
            ' Ajoutez-y exactement http://127.0.0.1:8000/ et http://localhost:8000/'.
            ' (API & Services > Identifiants > client OAuth > URI de redirection autorisées).'
        );

        $this->components->warn(
            "Si l'écran de consentement du projet Google Cloud est en mode « Testing », ".
            'le refresh token expirera dans 7 jours : passez l\'écran en PRODUCTION '.
            '(Google Cloud Console > API & Services > OAuth consent screen > Publish app).'
        );

        return self::SUCCESS;
    }
}
