<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Aligne les 2 chaînes sur le projet Google fourni (`dreamjobyoutube`)
 * et sur leurs handles réels :
 *   - fr : https://www.youtube.com/@Dream-Job-Morocco-2
 *   - ar : https://www.youtube.com/@Dream-Job-Morocco
 *
 * Ajoute aussi les créneaux de publication par défaut (18:30, 7j/7) pour
 * garantir une seule vidéo par chaîne et par jour, sans écraser des
 * créneaux déjà personnalisés.
 */
return new class extends Migration
{
    public function up(): void
    {
        // L'ancien schéma imposait un projet distinct par chaîne.
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            $indexes = collect(DB::select('SHOW INDEX FROM l4_channels'))
                ->pluck('Key_name')
                ->unique();

            if ($indexes->contains('l4_channels_google_project_unique')) {
                Schema::table('l4_channels', function (Blueprint $table) {
                    $table->dropUnique('l4_channels_google_project_unique');
                });
            }

            if (! $indexes->contains('l4_channels_google_project_index')) {
                Schema::table('l4_channels', function (Blueprint $table) {
                    $table->index('google_project');
                });
            }
        }

        DB::table('l4_channels')->where('code', 'fr')->update([
            'google_project' => 'dreamjobyoutube',
            'handle' => '@Dream-Job-Morocco-2',
            'label' => 'Chaîne FR — Dream Job Morocco',
            'updated_at' => now(),
        ]);

        DB::table('l4_channels')->where('code', 'ar')->update([
            'google_project' => 'dreamjobyoutube',
            'handle' => '@Dream-Job-Morocco',
            'label' => 'Chaîne AR — Dream Job Morocco',
            'updated_at' => now(),
        ]);

        foreach (DB::table('l4_channels')->pluck('id') as $channelId) {
            if (DB::table('l4_upload_slots')->where('channel_id', $channelId)->exists()) {
                continue;
            }

            $rows = [];

            for ($weekday = 0; $weekday <= 6; $weekday++) {
                $rows[] = [
                    'channel_id' => $channelId,
                    'weekday' => $weekday,
                    'time_of_day' => '18:30:00',
                    'timezone' => 'Africa/Casablanca',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            DB::table('l4_upload_slots')->insert($rows);
        }
    }

    public function down(): void
    {
        // Les créneaux par défaut et les handles ne sont pas retirés :
        // les supprimer retirerait aussi d'éventuelles personnalisations.
    }
};
