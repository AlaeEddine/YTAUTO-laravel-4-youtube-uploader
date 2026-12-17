<?php

namespace App\Services\L4;

use App\Models\QuotaUsage;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * Quota YouTube Data API — barème officiel 2026, vérifié sur
 * https://developers.google.com/youtube/data/determine_quota_cost
 *
 *  - 10 000 unités/jour ET PAR PROJET GOOGLE pour tous les endpoints sauf
 *    search.list et videos.insert (reset à minuit Pacific Time) ;
 *  - videos.insert a désormais SON PROPRE bucket : 100 appels/jour,
 *    1 unité par appel. L'ancien coût de 1 600 unités est obsolète depuis
 *    le 04/12/2025 (et le bucket dédié depuis le 01/06/2026) ;
 *  - miniature 50, sous-titres 400, playlist 50, commentaire 50,
 *    videos.update 50, videos.list 1 ;
 *  - un projet Google = une chaîne = un quota. Deux chaînes ne doivent
 *    JAMAIS partager le même projet (sinon elles se volent leur quota).
 */
class QuotaService
{
    /** Bucket « tous les endpoints » (hors search.list / videos.insert). */
    public const DAILY_UNITS = 10000;

    /** Bucket dédié videos.insert : 100 appels/jour, 1 unité par appel. */
    public const UPLOAD_DAILY_LIMIT = 100;

    public const COST_UPLOAD = 1;

    public const COST_THUMBNAIL = 50;

    public const COST_CAPTION = 400;

    public const COST_PLAYLIST = 50;

    public const COST_COMMENT = 50;

    /** videos.list (lecture du snippet pour l'enrichissement de description). */
    public const COST_SNIPPET = 1;

    /** videos.update (ajout du lien croisé FR<->AR et des réseaux sociaux). */
    public const COST_UPDATE_DESCRIPTION = 50;

    /** videos.update (réalignement du créneau de publication après pause). */
    public const COST_STATUS_UPDATE = 50;

    /** Coût dans le bucket 10 000 (l'upload est compté dans son propre bucket). */
    public const COST_PER_VIDEO = self::COST_THUMBNAIL + self::COST_CAPTION + self::COST_PLAYLIST + self::COST_COMMENT; // 550

    /** Plafond métier : 2 vidéos/jour (1 par chaîne), marge pour les reprises. */
    public const MAX_UPLOADS_PER_DAY = 4;

    public static function quotaDate(?CarbonInterface $now = null): string
    {
        return ($now ?? Carbon::now())->timezone('America/Los_Angeles')->toDateString();
    }

    /**
     * Prochain reset du quota YouTube (minuit Pacific Time), en UTC.
     * Le bucket videos.insert et le pool 10k unités se réinitialisent à 00:00 PT.
     */
    public static function nextResetAtUtc(?CarbonInterface $now = null): Carbon
    {
        $pt = ($now ?? Carbon::now())->copy()->timezone('America/Los_Angeles');

        return $pt->copy()->startOfDay()->addDay()->utc();
    }

    /** Le créneau donné tombe avant le prochain reset PT (même jour quota PT). */
    public static function isBeforeNextPtReset(CarbonInterface $at, ?CarbonInterface $now = null): bool
    {
        return Carbon::instance($at)->lt(self::nextResetAtUtc($now));
    }

    public function usageFor(string $googleProject, ?string $date = null): QuotaUsage
    {
        return QuotaUsage::firstOrNew([
            'google_project' => $googleProject,
            'usage_date' => $date ?? self::quotaDate(),
        ], ['units_used' => 0, 'uploads_count' => 0]);
    }

    /**
     * Hard-stop avant upload : les DEUX buckets doivent avoir de la place.
     *
     * @return array{0: bool, 1: string} [autorisé, raison du refus]
     */
    public function canUpload(string $googleProject): array
    {
        $usage = $this->usageFor($googleProject);
        $uploadLimit = self::maxUploads();

        if ($usage->exists && $usage->uploads_count >= $uploadLimit) {
            return [false, sprintf(
                'Quota API YouTube (bucket videos.insert) atteint pour le projet %s : %d/%d uploads enregistrés aujourd\'hui (reset minuit Pacific Time). Ce n\'est pas la cadence interne 10:00/22:00. L\'upload reste enregistré (statut « ignoré ») : relancez-le après reset quota via « Réessayer » ou php artisan l4:retry.',
                $googleProject, $usage->uploads_count, $uploadLimit
            )];
        }

        $remaining = self::DAILY_UNITS - $usage->units_used;

        if ($remaining < self::COST_PER_VIDEO) {
            return [false, sprintf(
                'Quota insuffisant pour le projet %s : %s unités restantes sur %s, il en faut %d par vidéo pour la miniature, les sous-titres, la playlist et le commentaire (l\'upload lui-même est dans son bucket dédié de 100 appels). Reset à minuit Pacific Time. L\'upload reste enregistré (statut « ignoré ») : relancez-le demain.',
                $googleProject, number_format($remaining, 0, ',', ' '), number_format(self::DAILY_UNITS, 0, ',', ' '), self::COST_PER_VIDEO
            )];
        }

        return [true, ''];
    }

    /**
     * Un refus distant « quotaExceeded » ne doit plus être transformé en
     * « 10 000 unités consommées » pour une simple limite de débit.
     *
     * @param bool $uploadBucket true si le refus vient de videos.insert
     */
    public function markRemoteExhausted(string $googleProject, bool $uploadBucket = false): void
    {
        $usage = $this->usageFor($googleProject, self::quotaDate());

        if ($uploadBucket) {
            $usage->uploads_count = max((int) $usage->uploads_count, self::maxUploads());
        } else {
            $usage->units_used = max((int) $usage->units_used, self::DAILY_UNITS);
        }

        $usage->save();
    }

    /** Enregistre un appel videos.insert : 1 unité dans SON bucket, 0 ailleurs. */
    public function recordUpload(string $googleProject): void
    {
        $this->addUsage($googleProject, self::COST_UPLOAD, 1, true);
    }

    /** Enregistre la consommation du bucket 10 000 (incrément atomique). */
    public function addUsage(string $googleProject, int $units, int $uploads = 0, bool $uploadBucket = false): void
    {
        if ($units <= 0 && $uploads <= 0) {
            return;
        }

        // L'upload n'est plus facturé 1 600 unités dans le bucket général.
        $combinedUnits = $uploadBucket ? 0 : max(0, $units);
        $date = self::quotaDate();

        $affected = QuotaUsage::query()
            ->where('google_project', $googleProject)
            ->where('usage_date', $date)
            ->update([
                'units_used' => \DB::raw('units_used + '.$combinedUnits),
                'uploads_count' => \DB::raw('uploads_count + '.max(0, $uploads)),
            ]);

        if ($affected === 0) {
            try {
                QuotaUsage::create([
                    'google_project' => $googleProject,
                    'usage_date' => $date,
                    'units_used' => $combinedUnits,
                    'uploads_count' => max(0, $uploads),
                ]);
            } catch (UniqueConstraintViolationException) {
                QuotaUsage::query()
                    ->where('google_project', $googleProject)
                    ->where('usage_date', $date)
                    ->update([
                        'units_used' => \DB::raw('units_used + '.$combinedUnits),
                        'uploads_count' => \DB::raw('uploads_count + '.max(0, $uploads)),
                    ]);
            }
        }
    }

    public static function maxUploads(): int
    {
        return min(self::UPLOAD_DAILY_LIMIT, self::MAX_UPLOADS_PER_DAY);
    }

    /** Résumé pour l'UI / l4:quota. */
    public function summary(string $googleProject): array
    {
        $usage = $this->usageFor($googleProject);
        $remaining = max(0, self::DAILY_UNITS - (int) $usage->units_used);

        return [
            'project' => $googleProject,
            'date' => $usage->usage_date?->format('d/m/Y') ?? self::quotaDate(),
            'units_used' => (int) $usage->units_used,
            'daily_units' => self::DAILY_UNITS,
            'units_remaining' => $remaining,
            'uploads_count' => (int) $usage->uploads_count,
            'upload_limit' => self::maxUploads(),
            'max_uploads' => self::maxUploads(),
            'cost_per_video' => self::COST_PER_VIDEO,
            'videos_possible' => min(
                max(0, self::maxUploads() - (int) $usage->uploads_count),
                (int) floor($remaining / self::COST_PER_VIDEO)
            ),
            'units_percent' => min(100, round(((int) $usage->units_used / self::DAILY_UNITS) * 100, 1)),
        ];
    }
}
