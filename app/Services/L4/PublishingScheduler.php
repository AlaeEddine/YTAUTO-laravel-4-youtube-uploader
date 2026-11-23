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
            ->whereIn('status', [Upload::STATUS_SCHEDULED, Upload::STATUS_PUBLISHED])
            // Une publication immédiate n'a pas de publish_at : sans le
            // published_at, elle échappait au comptage et autorisait une
            // deuxième vidéo le même jour. Les deux dates sont considérées.
            // Bornes [start, end) : whereBetween inclusif comptait une
            // publication à 00:00:00 du lendemain dans DEUX jours.
            ->where(function ($query) use ($utcStart, $utcEnd): void {
                $query->where('publish_at', '>=', $utcStart)
                    ->where('publish_at', '<', $utcEnd)
                    ->orWhere(function ($q) use ($utcStart, $utcEnd): void {
                        $q->where('published_at', '>=', $utcStart)
                            ->where('published_at', '<', $utcEnd);
                    });
            })
            ->count();

        if ($count >= max(1, (int) config('youtube.scheduling.max_per_channel_per_day', 1))) {
            return true;
        }

        // Jour courant : vérifier aussi le quota réellement restant.
        if ($dayStart->isSameDay($after->copy()->timezone($day->getTimezone()))) {
            [$ok] = $this->quota->canUpload($channel->google_project);

            if (! $ok) {
                return true;
            }
        }

        return false;
    }
}
