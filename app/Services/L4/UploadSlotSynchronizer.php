<?php

namespace App\Services\L4;

use App\Models\Channel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Source de vérité des créneaux de publication (l4_upload_slots).
 *
 * La table a déjà été perdue une fois lors d'une restauration de la base
 * partagée : sans elle, PublishingScheduler ne trouve plus aucun créneau et
 * publie immédiatement (ou pas du tout), et les sélections retombent sur des
 * heures codées en dur. Ce service recrée les créneaux officiels de
 * config('youtube.scheduling.slots') de façon idempotente :
 *  - 1 ligne par chaîne × jour de semaine × créneau,
 *  - les anciennes heures sont désactivées (jamais supprimées),
 *  - appelé par `l4:slots:sync`, `l4:select` et `l4:sync` (auto-guérison).
 */
class UploadSlotSynchronizer
{
    /** Créneaux de secours si la config est absente/invalide. */
    public const DEFAULT_SLOTS = ['10:00', '22:00'];

    /** @return list<string> créneaux officiels au format HH:MM, triés */
    public function officialSlots(): array
    {
        $configured = config('youtube.scheduling.slots', self::DEFAULT_SLOTS);
        $slots = [];

        foreach ((array) $configured as $value) {
            $normalized = $this->normalize((string) $value);

            if ($normalized !== null) {
                $slots[$normalized] = true;
            }
        }

        if ($slots === []) {
            foreach (self::DEFAULT_SLOTS as $value) {
                $slots[$value] = true;
            }
        }

        $result = array_keys($slots);
        sort($result);

        return $result;
    }

    /**
     * Recrée/complète les créneaux de toutes les chaînes actives.
     *
     * @return array{channels:int,active:int,created:int,updated:int,deactivated:int,slots:list<string>}
     */
    public function syncAll(): array
    {
        $stats = [
            'channels' => 0,
            'active' => 0,
            'created' => 0,
            'updated' => 0,
            'deactivated' => 0,
            'slots' => $this->officialSlots(),
        ];

        foreach (Channel::query()->where('is_active', true)->orderBy('id')->get() as $channel) {
            $channelStats = $this->syncChannel($channel);
            $stats['channels']++;
            $stats['active'] += $channelStats['active'];
            $stats['created'] += $channelStats['created'];
            $stats['updated'] += $channelStats['updated'];
            $stats['deactivated'] += $channelStats['deactivated'];
        }

        return $stats;
    }

    /**
     * @return array{active:int,created:int,updated:int,deactivated:int,slots:list<string>}
     */
    public function syncChannel(Channel $channel): array
    {
        $slots = $this->officialSlots();
        $stored = array_map(static fn (string $t): string => $t.':00', $slots);
        $timezone = (string) ($channel->timezone ?: config('youtube.scheduling.timezone', PublishingScheduler::CADENCE_TIMEZONE));
        $now = Carbon::now();

        $stats = ['active' => 0, 'created' => 0, 'updated' => 0, 'deactivated' => 0, 'slots' => $slots];

        // Toute heure qui n'est plus officielle est désactivée, pas supprimée :
        // l'historique des créneaux reste lisible.
        $stats['deactivated'] = DB::table('l4_upload_slots')
            ->where('channel_id', $channel->id)
            ->where('is_active', true)
            ->whereNotIn('time_of_day', $stored)
            ->update(['is_active' => false, 'updated_at' => $now]);

        for ($weekday = 0; $weekday <= 6; $weekday++) {
            foreach ($stored as $time) {
                $key = [
                    'channel_id' => $channel->id,
                    'weekday' => $weekday,
                    'time_of_day' => $time,
                ];

                $exists = DB::table('l4_upload_slots')->where($key)->exists();

                if ($exists) {
                    $stats['updated'] += DB::table('l4_upload_slots')->where($key)->update([
                        'timezone' => $timezone,
                        'is_active' => true,
                        'updated_at' => $now,
                    ]);
                } else {
                    DB::table('l4_upload_slots')->insert($key + [
                        'timezone' => $timezone,
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $stats['created']++;
                }

                $stats['active']++;
            }
        }

        return $stats;
    }

    /** Normalise « 10:00 », « 10:00:00 » ou « 9:5 » en « HH:MM ». */
    public function normalize(string $value): ?string
    {
        $value = trim($value);

        if (preg_match('/^(\d{1,2}):(\d{1,2})(?::\d{1,2})?$/', $value, $m) !== 1) {
            return null;
        }

        $hours = (int) $m[1];
        $minutes = (int) $m[2];

        if ($hours > 23 || $minutes > 59) {
            return null;
        }

        return sprintf('%02d:%02d', $hours, $minutes);
    }
}
