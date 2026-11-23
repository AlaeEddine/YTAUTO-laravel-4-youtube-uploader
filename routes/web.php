<?php

use App\Http\Controllers\OAuthController;
use App\Livewire\Dashboard;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| L4 — Uploadeur YouTube · Dream Job (UI en français, sans auth)
|--------------------------------------------------------------------------
*/

Route::get('/', Dashboard::class)->name('dashboard');

// Connexion OAuth des chaînes (bouton « Connecter » du dashboard ou l4:auth).
// Une demande arrivée sur un hôte non-bouclage (ex. http://l4.ytauto.local
// via Apache) est automatiquement renvoyée vers le serveur dédié
// http://127.0.0.1:8000 (start-oauth-local.bat) — Google n'accepte en http
// QUE localhost / 127.0.0.1, avec correspondance OCTET PAR OCTET.
Route::get('/l4/oauth/{channel}', [OAuthController::class, 'start'])
    ->name('oauth.start')
    ->whereIn('channel', ['fr', 'ar']);

// Variante historique : active SEULEMENT si vous avez volontairement déclaré
// « http://127.0.0.1:8000/oauth/callback » dans la console Google Cloud
// (YOUTUBE_REDIRECT_URI=http://127.0.0.1:8000/oauth/callback). Par défaut,
// le retour OAuth atterrit sur l'URI racine « / » — voir HandleOAuthRootCallback.
Route::get('/oauth/callback', [OAuthController::class, 'callback'])
    ->name('oauth.callback');

// ---------------------------------------------------------------------------
// Connexion OAuth des réseaux sociaux (TikTok) — même mécanique que YouTube.
// ---------------------------------------------------------------------------
Route::get('/l4/social/oauth/{platform}/{locale}', [\App\Http\Controllers\SocialAuthController::class, 'start'])
    ->name('social.oauth.start')
    ->whereIn('platform', ['tiktok'])
    ->whereIn('locale', ['fr', 'ar']);

Route::get('/l4/social/callback/{platform}', [\App\Http\Controllers\SocialAuthController::class, 'callback'])
    ->name('social.oauth.callback')
    ->whereIn('platform', ['tiktok']);
