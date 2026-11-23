<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * l4_channels — une ligne par chaîne YouTube (FR et AR).
 *
 * Un même projet Google Cloud peut couvrir les deux chaînes (même quota
 * API), chaque chaîne gardant son propre refresh token et ses playlists.
 *
 * Les tokens (access_token, refresh_token) sont chiffrés via les casts
 * `encrypted` du modèle App\Models\Channel (clé APP_KEY de L4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('l4_channels', function (Blueprint $table) {
            $table->id();
            $table->enum('code', ['fr', 'ar'])->unique();
            $table->string('label');
            $table->string('google_project')->index();
            $table->string('youtube_channel_id')->nullable();
            $table->string('handle')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->string('default_language', 10)->default('fr');
            $table->unsignedInteger('default_category_id')->default(27); // 27 = Education
            $table->enum('default_privacy', ['public', 'unlisted', 'private'])->default('public');
            $table->unsignedBigInteger('default_playlist_id')->nullable();
            $table->string('uploads_playlist_id')->nullable();
            $table->string('timezone', 64)->default('Africa/Casablanca');
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_token_refresh_at')->nullable();
            $table->timestamps();
        });

        // Données de configuration initiales (nécessaires au bon
        // fonctionnement : les FK de l4_uploads pointent ici).
        DB::table('l4_channels')->insert([
            [
                'code' => 'fr',
                'label' => 'Chaîne FR — Dream Job',
                'google_project' => 'dreamjob-youtube-fr',
                'default_language' => 'fr',
                'default_category_id' => 27,
                'default_privacy' => 'public',
                'timezone' => 'Africa/Casablanca',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'code' => 'ar',
                'label' => 'Chaîne AR — Dream Job',
                'google_project' => 'dreamjob-youtube-ar',
                'default_language' => 'ar',
                'default_category_id' => 27,
                'default_privacy' => 'public',
                'timezone' => 'Africa/Casablanca',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('l4_channels');
    }
};
