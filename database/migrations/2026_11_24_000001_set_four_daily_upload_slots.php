<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nouvelle cadence : 4 publications par chaîne et par jour.
 *
 * Heures Casablanca : 08:00, 12:30, 18:00 et 20:30. Les anciens créneaux
 * (20:00) sont désactivés plutôt que supprimés : aucune vidéo n'est encore
 * en attente de publication au moment de la migration, donc la passe
 * d'auto-guérison de SyncService n'a rien à déplacer.
 *
 * Idempotent : updateOrInsert respecte la contrainte unique
 * (channel_id, weekday, time_of_day).
 */
return new class extends Migration
{
    /** @var string[] */
    private const TIMES = ['08:00:00', '12:30:00', '18:00:00', '20:30:00'];

    public function up(): void
    {
        $now = now();

        // Aucun upload n'est en attente de publication au moment de cette
        // migration : les anciens créneaux 20:00 peuvent être retirés plutôt
        // que laissés inactifs, afin que la table ne contienne que la
        // nouvelle cadence (et que l'auto-guérison n'ait rien à déplacer).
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
                DB::table('l4_upload_slots')->updateOrInsert(
                    [
                        'channel_id' => $channelId,
                        'weekday' => $weekday,
                        'time_of_day' => '20:00:00',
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
};
