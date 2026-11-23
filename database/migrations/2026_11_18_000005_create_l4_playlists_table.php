<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * l4_playlists — playlists métier par chaîne (une par défaut possible).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('l4_playlists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('channel_id')->constrained('l4_channels')->cascadeOnDelete();
            $table->string('youtube_playlist_id');
            $table->string('name');
            $table->string('slug');
            $table->string('language', 10)->default('fr');
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['channel_id', 'youtube_playlist_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('l4_playlists');
    }
};
