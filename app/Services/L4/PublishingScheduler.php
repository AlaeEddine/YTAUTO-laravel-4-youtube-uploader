<?php

namespace App\Services\L4;

use App\Models\Channel;
use App\Models\Upload;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Programmation des publications : privacy=private + publishAt calculé
 * sur les créneaux l4_upload_slots de la chaîne (fuseau chaîne, défaut
 * Africa/Casablanca).
 *
 * Si aucun créneau actif n'est configuré (ou programmation désactivée),
 * publication immédiate avec la confidentialité par défaut de la chaîne.
 *
 * La capacité quotidienne (1 publication/chaîne/jour par défaut) est
 * respectée : un jour déjà complet est sauté au profit du créneau suivant.
 */
class PublishingScheduler
{
    public function __construct(private QuotaService $quota) {}

    /** Fuseau officiel de la cadence. */
    public const CADENCE_TIMEZONE = 'Africa/Casablanca';

    /** Créneaux officiels, dans l'ordre (source : config youtube.scheduling.slots). */
    public const OFFICIAL_SLOTS = ['10:00', '22:00'];

    /** @return list<string> */
    public static function officialSlots(): array
    {
        $configured = config('youtube.scheduling.slots', self::OFFICIAL_SLOTS);
        $slots = [];

        foreach ((array) $configured as $value) {
            $value = trim((string) $value);

            if (preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $value) === 1) {
                $slots[] = substr($value, 0, 5);
            }
        }

        return $slots !== [] ? array_values(array_unique($slots)) : self::OFFICIAL_SLOTS;
    }

    /**
     * Politique de publication d'un upload.
     *
     * @return array{0: string, 1: ?Carbon} [privacy, publishAt en UTC]
     */
    public function resolve(Channel $channel, ?Carbon $after = null, ?int $excludeUploadId = null): array
    {
        if (! config('youtube.scheduling.enabled', true)) {
            return [$channel->default_privacy, null];
        }

        $slot = $this->nextSlot($channel, $after, $excludeUploadId);

        if ($slot === null) {
            return [$channel->default_privacy, null];
        }

        return ['private', $slot];
    }

    /**
     * Prochain créneau libre (instant en UTC), ou null.
     * Respecte la capacité par chaîne/jour, la capacité globale/jour et
     * l'unicité d'un upload actif par chaîne+créneau.
     */
    public function nextSlot(Channel $channel, ?Carbon $after = null, ?int $excludeUploadId = null): ?Carbon
    {
        $after = ($after ?? Carbon::now())->copy();
        $slots = $channel->slots()->where('is_active', true)->get();
        if ($slots->isEmpty()) {
            return null;
        }

        $timezone = $this->channelTimezone($channel);
        $maxDays = max(1, (int) config('youtube.scheduling.max_days_ahead', 30));
        $start = $after->copy()->timezone($timezone)->startOfDay();

        for ($dayOffset = 0; $dayOffset <= $maxDays; $dayOffset++) {
            $day = $start->copy()->addDays($dayOffset);

            foreach ($slots->where('weekday', $day->dayOfWeek)->sortBy('time_of_day') as $slot) {
                $candidate = $day->copy()->setTimeFromTimeString($slot->time_of_day);

                if ($candidate->lessThanOrEqualTo($after)) {
                    continue;
                }

                if ($this->slotTaken($channel, $candidate, $excludeUploadId)) {
                    continue;
                }

                if ($this->dayCapacityReached($channel, $day, $excludeUploadId)) {
                    continue;
                }

                if ($this->globalDayCapacityReached($day, $excludeUploadId)) {
                    continue;
                }

                return $candidate->copy()->timezone('UTC');
            }
        }

        return null;
    }

    /** @return list<string> HH:MM */
    public function activeSlots(Channel $channel): array
    {
        $slots = $channel->slots()->where('is_active', true)->get();
        if ($slots->isEmpty()) {
            return [];
        }

        return $slots
            ->map(fn ($s) => substr((string) $s->time_of_day, 0, 5))
            ->filter(static fn (string $t): bool => preg_match('/^\d{2}:\d{2}$/', $t) === 1)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public function channelTimezone(Channel $channel): string
    {
        $tz = (string) ($channel->timezone ?: config('youtube.scheduling.timezone', self::CADENCE_TIMEZONE));

        return $tz !== '' ? $tz : self::CADENCE_TIMEZONE;
    }

    /**
     * Capacité quotidienne chaîne atteinte.
     */
    private function dayCapacityReached(Channel $channel, Carbon $day, ?int $excludeUploadId = null): bool
    {
        [$utcStart, $utcEnd] = $this->dayBoundsUtc($day, $this->channelTimezone($channel));
        $max = max(1, (int) config('youtube.scheduling.max_per_channel_per_day', 2));

        return $this->activeUploadsInWindow($utcStart, $utcEnd, $excludeUploadId, (int) $channel->id) >= $max;
    }

    /**
     * Capacité globale quotidienne atteinte (toutes chaînes).
     */
    private function globalDayCapacityReached(Carbon $day, ?int $excludeUploadId = null): bool
    {
        $timezone = (string) config('youtube.scheduling.timezone', self::CADENCE_TIMEZONE);
        [$utcStart, $utcEnd] = $this->dayBoundsUtc($day, $timezone);
        $max = max(1, (int) config('youtube.scheduling.max_per_day_total', 4));

        return $this->activeUploadsInWindow($utcStart, $utcEnd, $excludeUploadId) >= $max;
    }

    /**
     * Un créneau précis est déjà occupé sur cette chaîne.
     * Occupé par statuts actifs, ou toute ligne avec youtube_video_id.
     * Les skipped sans YouTube ID ne bloquent pas indéfiniment un slot.
     */
    private function slotTaken(Channel $channel, Carbon $candidate, ?int $excludeUploadId = null): bool
    {
        $utc = $candidate->copy()->timezone('UTC')->toDateTimeString();

        return Upload::query()
            ->where('channel_id', $channel->id)
            ->when($excludeUploadId !== null, fn ($q) => $q->where('id', '!=', $excludeUploadId))
            ->where(function ($q): void {
                $q->whereIn('status', $this->slotOccupyingStatuses())
                    ->orWhereNotNull('youtube_video_id');
            })
            ->where(function ($q) use ($utc): void {
                $q->where('publish_at', $utc)
                    ->orWhere(function ($q2) use ($utc): void {
                        $q2->whereNull('publish_at')
                            ->where('published_at', $utc);
                    });
            })
            ->exists();
    }

    /** @return array{0:string,1:string} */
    private function dayBoundsUtc(Carbon $day, string $timezone): array
    {
        $local = $day->copy()->timezone($timezone)->startOfDay();

        return [
            $local->copy()->timezone('UTC')->toDateTimeString(),
            $local->copy()->addDay()->timezone('UTC')->toDateTimeString(),
        ];
    }

    private function activeUploadsInWindow(string $utcStart, string $utcEnd, ?int $excludeUploadId = null, ?int $channelId = null): int
    {
        return Upload::query()
            ->when($channelId !== null, fn ($q) => $q->where('channel_id', $channelId))
            ->when($excludeUploadId !== null, fn ($q) => $q->where('id', '!=', $excludeUploadId))
            ->whereIn('status', $this->slotOccupyingStatuses())
            ->where(function ($query) use ($utcStart, $utcEnd): void {
                $query->where(function ($q) use ($utcStart, $utcEnd): void {
                    $q->where('publish_at', '>=', $utcStart)
                        ->where('publish_at', '<', $utcEnd);
                })->orWhere(function ($q) use ($utcStart, $utcEnd): void {
                    $q->whereNull('publish_at')
                        ->where('published_at', '>=', $utcStart)
                        ->where('published_at', '<', $utcEnd);
                });
            })
            ->count();
    }

    /** @return list<string> */
    /** @return list<string> */
    private function activeStatuses(): array
    {
        return [
            Upload::STATUS_PENDING,
            Upload::STATUS_UPLOADING,
            Upload::STATUS_PROCESSING,
            Upload::STATUS_SCHEDULED,
            Upload::STATUS_PUBLISHED,
        ];
    }

    /**
     * Statuts occupant un créneau/capacité.
     * SKIPPED sans youtube_video_id n'occupe pas de capacité réelle YouTube,
     * mais peut garder publish_at pour traçabilité; les collisions sont gérées
     * par guardUpload/reconcile sur lignes actives ou déjà publiées.
     */
    private function slotOccupyingStatuses(): array
    {
        return $this->activeStatuses();
    }

    /**
     * Guard cadence: rejects over-cap or slot collisions before ingest/dispatch.
     * Doit être appelé sous withCadenceLock() pour une garantie atomique.
     *
     * @return array{ok:bool,reason:string}
     */
    public function guardUpload(Upload $upload, ?Carbon $at = null): array
    {
        $channel = $upload->channel;
        if ($channel === null) {
            return ['ok' => false, 'reason' => 'Chaîne introuvable pour la garde cadence.'];
        }

        $at = ($at ?? $upload->publish_at ?? $upload->published_at ?? $upload->created_at ?? Carbon::now())->copy();
        $timezone = $this->channelTimezone($channel);
        $day = $at->copy()->timezone($timezone)->startOfDay();
        $exclude = (int) $upload->id;

        if ($this->dayCapacityReached($channel, $day, $exclude > 0 ? $exclude : null)) {
            $max = max(1, (int) config('youtube.scheduling.max_per_channel_per_day', 2));
            return ['ok' => false, 'reason' => "Cadence interne: limite chaîne atteinte ({$max}/jour/chaîne) pour {$channel->code} le ".$day->format('Y-m-d').' ('.$timezone.').'];
        }

        if ($this->globalDayCapacityReached($day, $exclude > 0 ? $exclude : null)) {
            $max = max(1, (int) config('youtube.scheduling.max_per_day_total', 4));
            return ['ok' => false, 'reason' => "Cadence interne: limite globale atteinte ({$max}/jour total) le ".$day->format('Y-m-d').' ('.$timezone.').'];
        }

        $candidate = ($upload->publish_at ?? $upload->published_at)?->copy();
        if ($candidate !== null && $this->slotTaken($channel, $candidate, $exclude > 0 ? $exclude : null)) {
            return ['ok' => false, 'reason' => 'Cadence interne: créneau déjà occupé pour cette chaîne ('.$candidate->copy()->timezone($timezone)->format('Y-m-d H:i').' '.$timezone.').'];
        }

        return ['ok' => true, 'reason' => ''];
    }

    /**
     * Exécute une section critique cadence sous verrou atomique couvrant le jour.
     * Verrou global (FR+AR) car la limite 4/jour est totale.
     *
     * - MySQL/prod: GET_LOCK nommé (session-level, cross-worker) + transaction.
     * - sqlite/tests: transaction + sentinel row lockForUpdate.
     */
    public function withCadenceLock(Carbon $day, callable $fn, int $timeoutSeconds = 10): mixed
    {
        $timezone = (string) config('youtube.scheduling.timezone', self::CADENCE_TIMEZONE);
        $dayKey = $day->copy()->timezone($timezone)->format('Y-m-d');
        $lockName = 'l4_cadence_'.$dayKey;
        $connection = DB::connection();
        $driver = $connection->getDriverName();

        if ($driver === 'mysql') {
            $timeoutSeconds = max(0, $timeoutSeconds);
            // GET_LOCK/RELEASE_LOCK DOIVENT appartenir à la session qui porte
            // la transaction. `selectOne()` utilise par défaut le PDO de
            // lecture : on force explicitement le PDO d'écriture (3e argument
            // false), sinon un read/write split placerait le verrou sur une
            // autre session que les réservations.
            $row = $connection->selectOne('SELECT GET_LOCK(?, ?) AS l', [$lockName, $timeoutSeconds], false);
            $acquired = $row->l ?? $row->L ?? null;
            if ((int) $acquired !== 1) {
                $reason = $acquired === null ? 'NULL_session_or_db_error' : ((int) $acquired === 0 ? 'timeout_or_busy' : var_export($acquired, true));
                throw new \RuntimeException("Cadence lock indisponible: {$lockName} (GET_LOCK={$reason}, raw=".var_export($acquired, true).')');
            }

            // Capture after acquisition: Laravel may have transparently
            // reconnected while executing GET_LOCK (outside any transaction).
            // The authoritative session is the one that actually owns the lock.
            $writePdo = $connection->getPdo();
            $ownerRow = $connection->selectOne('SELECT CONNECTION_ID() AS id', [], false);
            $ownerId = (int) ($ownerRow->id ?? $ownerRow->ID ?? 0);

            try {
                return $connection->transaction(function () use ($fn, $connection, $writePdo, $lockName, $ownerId) {
                    $result = $fn();

                    // Une reconnexion Laravel pendant la section critique ne
                    // doit jamais être considerée comme la continuité de la
                    // transaction verrouillée. Refus de commit si la session,
                    // le PDO ou la propriété du verrou a changé.
                    if (! $this->sameLockedSession($connection, $writePdo, $lockName, $ownerId)) {
                        throw new \RuntimeException('Cadence lock perdu avant commit: session/PDO modifié pendant la transaction.');
                    }

                    return $result;
                });
            } finally {
                try {
                    // Même session que GET_LOCK, même si une reconnexion a eu
                    // lieu ailleurs dans le code applicatif. Si Laravel a
                    // remplacé le PDO, on libère directement sur l'ancien PDO
                    // (qui doit rester vivant jusqu'ici) plutôt que de risquer
                    // un RELEASE_LOCK sur une session qui ne possède pas le
                    // verrou.
                    if ($connection->getRawPdo() === $writePdo) {
                        $connection->selectOne('SELECT RELEASE_LOCK(?) AS r', [$lockName], false);
                    } else {
                        $release = $writePdo->prepare('SELECT RELEASE_LOCK(?) AS r');
                        $release->execute([$lockName]);
                    }
                } catch (\Throwable) {
                    // best effort: session lock released on disconnect; next caller may wait timeout.
                }
            }
        }

        return $connection->transaction(function () use ($lockName, $fn, $connection) {
            $connection->table('l4_state')->insertOrIgnore([
                'key' => $lockName,
                'value' => '1',
            ]);
            $connection->table('l4_state')->where('key', $lockName)->lockForUpdate()->first();

            return $fn();
        });
    }

    /**
     * Vérifie que la session MySQL qui détient le verrou est toujours celle
     * qui porte la transaction, et qu'aucune reconnexion Laravel n'a remplacé
     * le PDO ou le resolver de connexion pendant la section critique.
     */
    private function sameLockedSession($connection, $writePdo, string $lockName, int $ownerId): bool
    {
        try {
            if (DB::connection() !== $connection || $connection->getPdo() !== $writePdo) {
                return false;
            }
            $row = $connection->selectOne('SELECT IS_USED_LOCK(?) AS owner', [$lockName], false);
            $currentOwner = (int) ($row->owner ?? $row->OWNER ?? 0);

            return $currentOwner === $ownerId && $ownerId > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array{ok:bool,reason:string} */
    public function guardUploadAtomic(Upload $upload, ?Carbon $at = null): array
    {
        $at = ($at ?? $upload->publish_at ?? $upload->published_at ?? $upload->created_at ?? Carbon::now())->copy();
        $timezone = (string) config('youtube.scheduling.timezone', self::CADENCE_TIMEZONE);

        return $this->withCadenceLock($at->copy()->timezone($timezone), function () use ($upload, $at) {
            $fresh = Upload::query()->with('channel')->find($upload->id);
            $target = $fresh ?? $upload;
            if ($target->channel === null && $upload->channel !== null) {
                $target->setRelation('channel', $upload->channel);
            }
            return $this->guardUpload($target, $at);
        });
    }
}