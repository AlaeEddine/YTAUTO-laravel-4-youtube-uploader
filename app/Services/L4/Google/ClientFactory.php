<?php

namespace App\Services\L4\Google;

use App\Exceptions\L4Exception;
use App\Models\Channel;
use Google\Client as GoogleClient;
use GuzzleHttp\Client as GuzzleClient;

/**
 * Fabrique de clients Google OAuth.
 *
 * Chaque chaîne DOIT avoir son propre client OAuth / projet Google : le
 * quota YouTube est attaché au projet, pas à la chaîne. Un client partagé
 * fait consommer le même compteur aux deux chaînes. YOUTUBE_CLIENT_ID/
 * SECRET ne sert que de repli de développement, jamais en production.
 *
 * RÈGLE RÉELLE DE GOOGLE (cause du « Erreur 400 : redirect_uri_mismatch ») :
 * pour un client OAuth « Application Web », l'URI envoyée doit correspondre
 * OCTET PAR OCTET à une « URI de redirection autorisée » déclarée dans la
 * console Google Cloud (API & Services > Identifiants > client OAuth) :
 *   - le schéma compte (http vs https) ;
 *   - l'HÔTE compte (localhost et 127.0.0.1 sont DEUX URI différentes) ;
 *   - le PORT compte ;
 *   - le CHEMIN compte, y compris le SLASH FINAL
 *     (« …:8000 » et « …:8000/ » ne sont PAS interchangeables).
 * La règle « le port est ignoré sur une adresse de bouclage » n'existe QUE
 * pour les clients « Application de bureau » (Desktop) — elle ne s'applique
 * PAS aux clients Web utilisés ici. Un client Web nouvellement créé n'a
 * AUCUNE URI pré-enregistrée : il faut ajouter soi-même, à l'identique :
 *   http://127.0.0.1:8000/   ET   http://localhost:8000/
 *
 * Ne journalise JAMAIS les tokens ; aucun secret n'apparaît dans les
 * exceptions levées ici (identifiants simplement signalés comme manquants).
 */
class ClientFactory
{
    public function create(Channel $channel, ?string $redirectUri = null): GoogleClient
    {
        $config = (array) config("youtube.channels.{$channel->code}");

        $clientId = trim((string) ($config['client_id'] ?? ''));
        $clientSecret = trim((string) ($config['client_secret'] ?? ''));

        if ($clientId === '' || $clientSecret === '') {
            $env = strtoupper('YOUTUBE_'.$channel->code);

            throw new L4Exception(
                "Identifiants OAuth manquants pour la chaîne {$channel->code} : ".
                "renseignez {$env}_CLIENT_ID et {$env}_CLIENT_SECRET dans le fichier .env de L4 ".
                '(client OAuth « Application Web » créé dans le projet Google Cloud de cette chaîne).'
            );
        }

        $client = new GoogleClient;
        $client->setApplicationName('L4 Dream Job — '.$channel->code);
        $client->setClientId($clientId);
        $client->setClientSecret($clientSecret);
        $client->setScopes((array) config('youtube.scopes'));
        $client->setRedirectUri(
            $this->normalizeRedirectUri($redirectUri ?? (string) config('youtube.redirect_uri'))
        );
        $client->setAccessType('offline');        // refresh token
        $client->setPrompt('consent');            // refresh token à chaque autorisation
        $client->setApprovalPrompt('force');      // compatibilité anciens écrans
        $client->setIncludeGrantedScopes(true);
        $client->setHttpClient(new GuzzleClient([
            'timeout' => (int) config('youtube.uploads.http_timeout', 600),
            'connect_timeout' => (int) config('youtube.uploads.connect_timeout', 30),
        ]));

        return $client;
    }

    /**
     * Rend l'URI envoyée à Google DÉTERMINISTIQUE : un chemin vide est
     * complété en « / » (http://127.0.0.1:8000 est envoyé comme
     * http://127.0.0.1:8000/). La correspondance étant octet par octet,
     * ce sont les entrées AVEC slash final qu'il faut déclarer dans la
     * console Google Cloud.
     */
    private function normalizeRedirectUri(string $uri): string
    {
        $uri = trim($uri);

        if ($uri === '') {
            return 'http://127.0.0.1:8000/';
        }

        $parts = parse_url($uri);

        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return 'http://127.0.0.1:8000/';
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = (string) $parts['host'];
        $port = isset($parts['port']) ? ':'.(int) $parts['port'] : '';
        $path = '/'.trim((string) ($parts['path'] ?? ''), '/');

        return $scheme.'://'.$host.$port.$path;
    }
}
