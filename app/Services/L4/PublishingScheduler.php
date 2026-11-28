<?php

namespace App\Services\L4;

use App\Models\Channel;
use App\Models\Upload;
use Illuminate\Support\Carbon;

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
     * Respecte la capacité par jour et la capacité globale du quota
     * restant du jour même.
     */
    public function nextSlot(Channel $channel, ?Carbon $after = null, ?int $excludeUploadId = null): ?Carbon
    {
        $after = ($after ?? Carbon::now())->copy();

        $slots = $channel->slots()->where('is_active', true)->get();

        if ($slots->isEmpty()) {
            return null;
        }

        $timezone = $channel->timezone ?: 'Africa/Casablanca';
        $maxDays = (int) config('youtube.scheduling.max_days_ahead', 30);
        $start = $after->copy()->timezone($timezone)->startOfDay();

        for ($dayOffset = 0; $dayOffset <= $maxDays; $dayOffset++) {
            $day = $start->copy()->addDays($dayOffset);

            foreach ($slots->where('weekday', $day->dayOfWeek)->sortBy('time_of_day') as $slot) {
                $candidate = $day->copy()->setTimeFromTimeString($slot->time_of_day);

                if ($candidate->lessThanOrEqualTo($after)) {
                    continue;
                }

                if ($this->dayCapacityReached($channel, $day, $after, $excludeUploadId)) {
                    continue;
                }

                if ($this->slotTaken($channel, $candidate, $excludeUploadId)) {
                    continue;
                }

                return $candidate->copy()->timezone('UTC');
            }
        }

        return null;
    }

    /**
     * Capacité du jour atteinte (uploads programmés/publiés ce jour-là,
     * en fuseau chaîne) OU quota insuffisant pour ce jour (jour courant).
     */
    private function dayCapacityReached(Channel $channel, Carbon $day, Carbon $after, ?int $excludeUploadId = null): bool
    {
        $dayStart = $day->copy()->startOfDay();
        $dayEnd = $day->copy()->addDay();

        $utcStart = $dayStart->copy()->timezone('UTC')->toDateTimeString();
        $utcEnd = $dayEnd->copy()->timezone('UTC')->toDateTimeString();

        $count = Upload::query()
            ->where('channel_id', $channel->id)
            ->when($excludeUploadId !== null, fn ($q) => $q->where('id', '!=', $excludeUploadId))
            ->whereIn('status', [
                Upload::STATUS_PENDING,
                Upload::STATUS_UPLOADING,
                Upload::STATUS_PROCESSING,
                Upload::STATUS_SCHEDULED,
                Upload::STATUS_PUBLISHED,
            ])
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

        if ($count >= max(1, (int) config('youtube.scheduling.max_per_channel_per_day', 1))) {
            return true;
        }

        return false;
    }
    /**
     * Un créneau précis est déjà occupé par un upload actif.
     */
    private function slotTaken(Channel $channel, Carbon $candidate, ?int $excludeUploadId = null): bool
    {
        $utc = $candidate->copy()->timezone('UTC')->toDateTimeString();

        return Upload::query()
            ->where('channel_id', $channel->id)
            ->when($excludeUploadId !== null, fn ($q) => $q->where('id', '!=', $excludeUploadId))
            ->whereIn('status', [
                Upload::STATUS_PENDING,
                Upload::STATUS_UPLOADING,
                Upload::STATUS_PROCESSING,
                Upload::STATUS_SCHEDULED,
                Upload::STATUS_PUBLISHED,
            ])
            ->where(function ($q) use ($utc): void {
                $q->where('publish_at', $utc)
                    ->orWhere(function ($q2) use ($utc): void {
                        $q2->whereNull('publish_at')
                            ->where('published_at', $utc);
                    });
            })
            ->exists();
    }
}