<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * l4_upload_events — journal détaillé de chaque action YouTube.
 *
 * upload_id NULLABLE : les événements token_refresh déclenchés au niveau
 * de la chaîne (commande l4:token:refresh) n'ont pas d'upload associé.
 *
 * JAMAIS de secret dans error_message (passe par SecretScrubber).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('l4_upload_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('upload_id')->nullable()->constrained('l4_uploads')->cascadeOnDelete();
            // 'crosslink' : enrichissement de description après upload
            // (lien FR<->AR + réseaux sociaux, CrossLinkService).
            $table->enum('action', ['upload', 'thumbnail', 'caption', 'playlist', 'comment', 'publish', 'token_refresh', 'crosslink', 'slot_reconcile']);
            $table->unsignedTinyInteger('attempt')->default(0);
            $table->unsignedInteger('http_status')->nullable();
            $table->string('error_code', 100)->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('l4_upload_events');
    }
};
