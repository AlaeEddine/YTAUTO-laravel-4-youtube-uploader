<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comptes sociaux L4 (Facebook / TikTok / Instagram / LinkedIn).
 *
 * Un compte par (plateforme, locale) — comme YouTube : chaque réseau a sa
 * version FR et sa version AR. Les tokens d'accès / refresh sont chiffrés
 * en base (casts `encrypted`, clé APP_KEY propre à L4).
 *
 * Les comptes sont alimentés :
 *  - TikTok : flux OAuth intégré (/l4/social/oauth/tiktok/{fr|ar},
 *    rafraîchissement automatique du token via le refresh token) ;
 *  - Facebook / Instagram / LinkedIn : token long-durée collé dans .env
 *    (les passerelles lisent l'env en priorité, cette table en repli).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('l4_social_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 20);          // tiktok | facebook | instagram | linkedin
            $table->string('locale', 2);             // fr | ar
            $table->string('label', 120)->nullable();
            $table->string('external_user_id', 190)->nullable(); // open_id TikTok / urn LinkedIn…
            $table->text('access_token')->nullable();   // chiffré
            $table->text('refresh_token')->nullable();  // chiffré
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamp('refresh_expires_at')->nullable();
            $table->timestamp('last_token_refresh_at')->nullable();
            $table->timestamps();

            $table->unique(['platform', 'locale']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('l4_social_accounts');
    }
};
