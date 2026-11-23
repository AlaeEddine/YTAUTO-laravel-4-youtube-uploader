<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * l4_uploads — file d'attente et suivi des uploads YouTube.
 *
 * NOTE : aucune FK vers narration_jobs (table L3) par conception —
 * L4 ne crée AUCUNE contrainte sur les tables de L3.
 *
 * Colonne `meta` (json) : journalisation par vidéo demandée par le cahier
 * des charges — chaîne, meta.render_theme (thème/palette), variant,
 * offer_url (pour le commentaire auteur), capturés au moment du sync.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('l4_uploads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('channel_id')->constrained('l4_channels')->cascadeOnDelete();
            $table->unsignedBigInteger('narration_job_id'); // id du job L3 (pas de FK : table L3)
            $table->string('source_ref')->nullable();       // ex. "l3:narration_jobs:123"
            $table->string('language', 10);
            $table->string('title');
            $table->longText('description')->nullable();
            $table->json('tags')->nullable();
            $table->string('video_path_l3');
            $table->string('thumbnail_path_l3')->nullable();
            $table->string('transcript_path_l3')->nullable();
            $table->json('meta')->nullable(); // render_theme, variant, offer_url
            $table->enum('privacy', ['public', 'unlisted', 'private'])->default('public');
            $table->timestamp('publish_at')->nullable();
            $table->unsignedInteger('category_id')->default(27);
            $table->enum('status', ['pending', 'uploading', 'processing', 'scheduled', 'published', 'failed', 'skipped'])->default('pending');
            $table->string('youtube_video_id')->nullable();
            $table->string('youtube_url')->nullable();
            $table->enum('thumbnail_status', ['pending', 'done', 'failed', 'skipped'])->default('pending');
            $table->enum('caption_status', ['pending', 'done', 'failed', 'skipped'])->default('pending');
            $table->enum('playlist_status', ['pending', 'done', 'failed', 'skipped'])->default('pending');
            $table->enum('comment_status', ['pending', 'done', 'failed', 'skipped'])->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('uploaded_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            // Idempotence : un job L3 ne peut être uploadé qu'une fois par chaîne.
            $table->unique(['channel_id', 'narration_job_id']);
            $table->index(['status', 'publish_at']);
            $table->index(['channel_id', 'status']);
            $table->index('narration_job_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('l4_uploads');
    }
};
