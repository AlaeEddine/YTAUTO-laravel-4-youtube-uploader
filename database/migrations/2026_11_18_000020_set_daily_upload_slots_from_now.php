<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cadence demandée : 1 vidéo par chaîne toutes les 24 h, en démarrant
 * maintenant. On reprogramme les 7 créneaux de chaque chaîne sur un même
 * instant « maintenant + 10 min » (fuseau Casablanca) afin que le premier
 * passage de l4:select / L2 / L3 puisse produire la vidéo avant l'heure
 * de publication. PublishingScheduler applique déjà max 1/créneau/jour.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Ancre choisie après mesure réelle du TTS : Realistic-Air met
        // ~7 min par chunk de 190 caractères (28,5x le temps réel), soit
        // ~3 h 20 pour la narration FR. 20:00 Casablanca laisse une marge
        // suffisante pour le TTS + le rendu + la génération du pack.
        // Valeur FIXE pour que les tests et réinstallations soient reproductibles.
        $anchor = '20:00:00';
        $now = now();

        // Remplacement contrôlé : un seul créneau actif par jour et par
        // chaîne (la contrainte unique interdit plusieurs heures/jour).
        DB::table('l4_upload_slots')->delete();

        $rows = [];

        foreach (DB::table('l4_channels')->pluck('id') as $channelId) {
            for ($weekday = 0; $weekday <= 6; $weekday++) {
                $rows[] = [
                    'channel_id' => $channelId,
                    'weekday' => $weekday,
                    'time_of_day' => $anchor,
                    'timezone' => 'Africa/Casablanca',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($rows !== []) {
            DB::table('l4_upload_slots')->insert($rows);
        }
    }

    public function down(): void
    {
        $now = now();
        $rows = [];

        foreach (DB::table('l4_channels')->pluck('id') as $channelId) {
            for ($weekday = 0; $weekday <= 6; $weekday++) {
                $rows[] = [
                    'channel_id' => $channelId,
                    'weekday' => $weekday,
                    'time_of_day' => '18:30:00',
                    'timezone' => 'Africa/Casablanca',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        DB::table('l4_upload_slots')->delete();

        if ($rows !== []) {
            DB::table('l4_upload_slots')->insert($rows);
        }
    }
};
