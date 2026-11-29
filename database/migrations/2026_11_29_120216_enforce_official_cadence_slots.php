<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cadence officielle (verrouillage) : 08:00 et 20:00 Africa/Casablanca.
 * 2 créneaux/chaîne/jour = 4/jour total. Ne touche pas aux uploads existants.
 * Idempotent: remet les slots actifs officiels et désactive les autres.
 */
return new class extends Migration
{
    private const TIMES = ['08:00:00', '20:00:00'];
    private const TZ = 'Africa/Casablanca';

    public function up(): void
    {
        $now = now();
        $channelIds = DB::table('l4_channels')->pluck('id');

        foreach ($channelIds as $channelId) {
            DB::table('l4_upload_slots')
                ->where('channel_id', $channelId)
                ->whereNotIn('time_of_day', self::TIMES)
                ->update(['is_active' => false, 'updated_at' => $now]);

            for ($weekday = 0; $weekday <= 6; $weekday++) {
                foreach (self::TIMES as $time) {
                    DB::table('l4_upload_slots')->updateOrInsert(
                        [
                            'channel_id' => $channelId,
                            'weekday' => $weekday,
                            'time_of_day' => $time,
                        ],
                        [
                            'timezone' => self::TZ,
                            'is_active' => true,
                            'updated_at' => $now,
                            'created_at' => $now,
                        ]
                    );
                }
            }
        }
    }

    public function down(): void
    {
        // No destructive rollback: cadence lock is forward-only safety.
    }
};
