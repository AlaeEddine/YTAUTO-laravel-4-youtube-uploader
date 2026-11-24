<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cadence retenue après arbitrage : 2 publications par chaîne et par jour
 * (08:00 et 20:30 Casablanca), soit 4 vidéos/jour au total (2 FR + 2 AR).
 *
 * Les créneaux 12:30 et 18:00 sont retirés : le rendu L3 est monothread et
 * CPU-only (~6-10 h par vidéo sur cette machine), il ne peut pas alimenter
 * 4 créneaux par chaîne sans retard permanents.
 *
 * Aucun upload n'est `scheduled` au moment de cette migration : la passe
 * d'auto-guérison de SyncService n'a donc aucune vidéo à déplacer.
 *
 * Idempotent : updateOrInsert respecte la contrainte unique
 * (channel_id, weekday, time_of_day).
 */
return new class extends Migration
{
    /** @var string[] */
    private const TIMES = ['08:00:00', '20:30:00'];

    public function up(): void
    {
        $now = now();

        DB::table('l4_upload_slots')->delete();

        foreach (DB::table('l4_channels')->pluck('id') as $channelId) {
            for ($weekday = 0; $weekday <= 6; $weekday++) {
                foreach (self::TIMES as $time) {
                    DB::table('l4_upload_slots')->updateOrInsert(
                        [
                            'channel_id' => $channelId,
                            'weekday' => $weekday,
                            'time_of_day' => $time,
                        ],
                        [
                            'timezone' => 'Africa/Casablanca',
                            'is_active' => true,
                            'updated_at' => $now,
                        ]
                    );
                }
            }
        }
    }

    public function down(): void
    {
        $now = now();

        DB::table('l4_upload_slots')->delete();

        foreach (DB::table('l4_channels')->pluck('id') as $channelId) {
            for ($weekday = 0; $weekday <= 6; $weekday++) {
                foreach (['08:00:00', '12:30:00', '18:00:00', '20:30:00'] as $time) {
                    DB::table('l4_upload_slots')->updateOrInsert(
                        [
                            'channel_id' => $channelId,
                            'weekday' => $weekday,
                            'time_of_day' => $time,
                        ],
                        [
                            'timezone' => 'Africa/Casablanca',
                            'is_active' => true,
                            'updated_at' => $now,
                        ]
                    );
                }
            }
        }
    }
};
