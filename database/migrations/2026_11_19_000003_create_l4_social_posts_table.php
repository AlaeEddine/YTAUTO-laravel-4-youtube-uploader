<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Publications sociales L4 : une ligne par (upload YouTube, plateforme).
 *
 * Dès qu'une vidéo est réellement PUBLIÉE sur YouTube (statut `published`,
 * pas `scheduled` : on ne diffuse jamais le lien d'une vidéo encore privée),
 * un post est créé pour chaque plateforme configurée — la version FR de la
 * vidéo va sur les comptes FR des réseaux, la version AR sur les comptes AR.
 *
 * Cycle : pending -> publishing -> published | failed | skipped.
 * Contrainte UNIQUE(upload_id, platform) : jamais de doublon, jamais de
 * re-publication d'une vidéo déjà partie sur un réseau.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('l4_social_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('upload_id')->constrained('l4_uploads')->cascadeOnDelete();
            $table->string('platform', 20);          // facebook | tiktok | instagram | linkedin
            $table->string('locale', 2);             // fr | ar (dénormalisé de l'upload)
            $table->string('status', 12)->default('pending'); // pending|publishing|published|failed|skipped
            $table->string('external_id', 190)->nullable();   // id vidéo FB / publish_id TikTok / asset LinkedIn…
            $table->string('permalink_url', 500)->nullable();
            $table->json('meta')->nullable();                  // réponse plateforme (nettoyée de tout secret)
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['upload_id', 'platform']);
            $table->index(['status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('l4_social_posts');
    }
};
