<?php

namespace App\Http\Middleware;

use App\Http\Controllers\OAuthController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
/**
 * Intercepte le retour OAuth Google sur l'URI RACINE.
 *
 * Le client OAuth « Application Web » déclaré dans la console Google Cloud
 * doit contenir EXACTEMENT (octet par octet, slash final compris) :
 *   http://127.0.0.1:8000/   ET   http://localhost:8000/
 * Google renvoie alors le navigateur vers
 *     http://127.0.0.1:8000/?code=…&state=fr|nonce…
 * Cette requête atterrit sur « / » (dashboard servi par le artisan serve
 * de start-oauth-local.bat) : le middleware la détecte et la délègue à
 * OAuthController::callback AVANT tout rendu de page.
 *
 * PRÉCISION IMPORTANTE (cause du « Erreur 400 : redirect_uri_mismatch ») :
 * pour un client Web, Google compare l'URI OCTET PAR OCTET (hôte, PORT,
 * chemin, slash final) — la règle « le port est ignoré sur une adresse de
 * bouclage » n'existe que pour les clients « Application de bureau »
 * (Desktop). Un client Web nouvellement créé n'a AUCUNE URI pré-enregistrée
 * : les deux entrées ci-dessus doivent être ajoutées manuellement dans
 * CHAQUE projet Google Cloud (FR et AR).
 *
 * Si YOUTUBE_REDIRECT_URI pointe vers /oauth/callback (variante déclarée
 * volontairement dans la console), l'ancienne route reste active et c'est
 * elle qui reçoit le retour — les deux chemins fonctionnent.
 */
class HandleOAuthRootCallback
{
    public function handle(Request $request, Closure $next): Response
    {
        if (
            $request->isMethod('GET')
            && $request->is('/')
            && ($request->filled('code') || $request->filled('error'))
        ) {
            return app()->call(
                [app(OAuthController::class), 'callback'],
                ['request' => $request]
            );
        }

        return $next($request);
    }
}
