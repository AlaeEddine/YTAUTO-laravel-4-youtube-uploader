<?php

namespace App\Services\L4\Selection;

use App\Models\Channel;
use App\Models\DailySelection;
use App\Models\Upload;
use App\Services\L4\PublishingScheduler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Choisit l'offre du jour (une par chaîne) parmi les offres validées de L1.
 *
 * Règles :
 *  - seules les offres actives, validées et non expirées sont candidates ;
 *  - une offre déjà servie n'est pas reprise avant `reuse_after_days` ;
 *  - le score (OfferScorer) est orienté vues, avec apprentissage borné
 *    des analytics réelles ;
 *  - la sélection est idempotente pour un jour donné ; `--force` ne
 *    remplace le choix que si L2 n'a pas encore créé de run.
 */
class OfferSelector
{
    public function __construct(private ?OfferScorer $scorer = null) {}

    /**
     * @return array{created: int, skipped: ?string, selections: Collection<int, DailySelection>, candidates: int, relaxed: ?string}
     */
    public function selectFor(Carbon $date, bool $force = false, ?string $onlyChannel = null, ?int $onlySlot = null): array
    {
        $date = $this->day($date);
        $slots = $this->targetSlots($date, $onlySlot);

        $existing = DailySelection::query()
            ->forDate($date)
            ->active()
            ->when($onlyChannel !== null, fn ($q) => $q->where('channel_code', $onlyChannel))
            ->when($onlySlot !== null, fn ($q) => $q->where('slot', $onlySlot))
            ->orderBy('slot')
            ->orderBy('channel_code')
            ->get();

        $needed = $this->neededSelectionKeys($slots, $onlyChannel);
        $existingKeys = $existing->map(fn (DailySelection $s) => $s->slot.':'.$s->channel_code)->unique()->values()->all();
        $missing = array_values(array_diff($needed, $existingKeys));

        if ($missing === [] && ! $force) {
            return [
                'created' => 0,
                'skipped' => 'Sélection déjà complète pour le '.$date->format('d/m/Y').($onlySlot ? " (slot {$onlySlot})" : '').'.',
                'selections' => $existing,
                'candidates' => 0,
                'relaxed' => null,
            ];
        }

        $replaceQuery = DailySelection::query()
            ->forDate($date)
            ->active()
            ->when($onlyChannel !== null, fn ($q) => $q->where('channel_code', $onlyChannel))
            ->when($onlySlot !== null, fn ($q) => $q->where('slot', $onlySlot));

        $toReplace = $force ? $replaceQuery->get() : $replaceQuery->whereIn('slot', collect($missing)->map(fn ($k) => (int) explode(':', $k)[0])->all())->get();

        if ($toReplace->isNotEmpty() && $this->hasAdvancedRunsFor($date, $toReplace->pluck('offer_id')->all())) {
            return [
                'created' => 0,
                'skipped' => 'Impossible de remplacer la sélection : L2 a déjà dépassé l\'étape du script pour une offre sélectionnée.',
                'selections' => $existing,
                'candidates' => 0,
                'relaxed' => null,
            ];
        }

        if ($toReplace->isNotEmpty()) {
            DailySelection::query()->whereIn('id', $toReplace->pluck('id'))->update([
                'status' => DailySelection::STATUS_CANCELLED,
                'reason' => $force ? 'Remplacée par l4:select --force' : 'Remplacée pour compléter les slots du jour',
                'updated_at' => now(),
            ]);
        }

        $used = $this->usedOfferIds($date);
        [$candidates, $relaxed] = $this->candidates($date, $used);

        if ($candidates === []) {
            return [
                'created' => 0,
                'skipped' => 'Aucune offre éligible (validée, active, non expirée, non déjà servie). Lancez la modération L1 ou l4:select --force.',
                'selections' => collect(),
                'candidates' => 0,
                'relaxed' => $relaxed,
            ];
        }

        $scorer = $this->scorer ?? new OfferScorer($this->learningModel());
        $candidates = $this->rank($candidates, $scorer, $date);

        $channels = Channel::query()->where('is_active', true)->orderBy('code')->get();
        if ($onlyChannel !== null) {
            $channels = $channels->where('code', $onlyChannel)->values();
        }

        $shared = (bool) config('selection.shared_across_channels', true);
        $created = 0;
        $chosenToday = [];

        foreach ($slots as $slot) {
            $slotNumber = (int) $slot['slot'];
            $sharedOffer = null;

            foreach ($channels as $channel) {
                $already = DailySelection::query()->forDate($date)->active()->where('channel_code', $channel->code)->where('slot', $slotNumber)->exists();
                if ($already && ! $force) {
                    continue;
                }

                $offer = null;
                if ($shared && $sharedOffer !== null) {
                    $offer = $sharedOffer;
                } else {
                    foreach ($candidates as $candidate) {
                        $id = (string) $candidate['id'];
                        if (! in_array($id, $chosenToday, true)) {
                            $offer = $candidate;
                            break;
                        }
                    }
                    if ($shared) {
                        $sharedOffer = $offer;
                    }
                }

                if ($offer === null) {
                    continue;
                }

                $chosenToday[] = (string) $offer['id'];

                DailySelection::query()->updateOrCreate(
                    [
                        'selection_date' => $date->toDateString(),
                        'channel_code' => $channel->code,
                        'slot' => $slotNumber,
                    ],
                    [
                        'offer_id' => (int) $offer['id'],
                        'offer_table' => (string) config('selection.offer_table', 'job_offers_published'),
                        'score' => $offer['_score'],
                        'breakdown' => $offer['_breakdown'] + [
                            'offer_title' => $offer['title'],
                            'offer_company' => $offer['company'],
                            'offer_location' => $offer['location'],
                            'offer_contract' => $offer['contract_type'],
                            'slot' => $slotNumber,
                            'slot_time' => $slot['time'],
                        ],
                        'status' => DailySelection::STATUS_SELECTED,
                        'reason' => $relaxed,
                    ]
                );

                $created++;
            }
        }

        return [
            'created' => $created,
            'skipped' => null,
            'selections' => DailySelection::query()->forDate($date)->active()->orderBy('slot')->orderBy('channel_code')->get(),
            'candidates' => count($candidates),
            'relaxed' => $relaxed,
        ];
    }

    /**
     * @return array<int, array{slot:int,time:string}>
     */
    private function targetSlots(Carbon $date, ?int $onlySlot = null): array
    {
        $timezone = (string) config('selection.timezone', 'Africa/Casablanca');
        $day = $date->copy()->timezone($timezone);
        $slots = DB::table('l4_upload_slots')
            ->where('is_active', 1)
            ->where('weekday', $day->dayOfWeek)
            ->orderBy('time_of_day')
            ->pluck('time_of_day')
            ->map(fn ($t) => substr((string) $t, 0, 5))
            ->unique()
            ->values();

        if ($slots->isEmpty()) {
            // Repli configuré (jamais d'heure codée en dur) : si la table des
            // créneaux a été vidée, la sélection reste alignée sur 10:00/22:00.
            $slots = collect((array) config('youtube.scheduling.slots', PublishingScheduler::OFFICIAL_SLOTS))
                ->map(fn ($t) => substr((string) $t, 0, 5))
                ->filter(fn (string $t): bool => preg_match('/^\d{2}:\d{2}$/', $t) === 1)
                ->unique()
                ->sort()
                ->values();
        }

        $result = [];
        foreach ($slots as $index => $time) {
            $slot = $index + 1;
            if ($onlySlot !== null && $slot !== $onlySlot) {
                continue;
            }
            $result[] = ['slot' => $slot, 'time' => $time];
        }

        return $result;
    }

    /** @return array<int, string> */
    private function neededSelectionKeys(array $slots, ?string $onlyChannel): array
    {
        $channels = Channel::query()->where('is_active', true)->orderBy('code')->pluck('code')->all();
        if ($onlyChannel !== null) {
            $channels = [$onlyChannel];
        }
        $keys = [];
        foreach ($slots as $slot) {
            foreach ($channels as $channel) {
                $keys[] = $slot['slot'].':'.$channel;
            }
        }

        return $keys;
    }
    /**
     * Top des candidats pour un jour (mode diagnostic / dry-run).
     *
     * @return array<int, array<string, mixed>>
     */
    public function topCandidates(Carbon $date, int $limit = 10): array
    {
        $date = $this->day($date);
        [$candidates] = $this->candidates($date, $this->usedOfferIds($date));

        if ($candidates === []) {
            return [];
        }

        $scorer = $this->scorer ?? new OfferScorer($this->learningModel());
        $ranked = $this->rank($candidates, $scorer, $date);

        return array_slice(array_map(static fn (array $offer): array => [
            'score' => $offer['_score'],
            'breakdown' => $offer['_breakdown'],
        ] + $offer, $ranked), 0, max(1, $limit));
    }

    /**
     * Tries les candidats par score décroissant, score précalculé une
     * seule fois (le choix réel doit toujours être le meilleur, jamais
     * simplement l'offre la plus récente).
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<int, array<string, mixed>>
     */
    private function rank(array $candidates, OfferScorer $scorer, Carbon $date): array
    {
        $scored = array_map(function (array $offer) use ($scorer, $date): array {
            $result = $scorer->score($offer, $date);

            return $offer + ['_score' => $result['score'], '_breakdown' => $result['breakdown']];
        }, $candidates);

        usort($scored, static fn (array $a, array $b): int => $b['_score'] <=> $a['_score']);

        return $scored;
    }

    public function eligibleOffersCount(Carbon $date): int
    {
        $date = $this->day($date);
        $table = (string) config('selection.source_table', 'job_offers');

        if (! Schema::hasTable($table)) {
            return 0;
        }

        return (int) DB::table($table)
            ->where('is_active', 1)
            ->where('moderation_status', 'validated')
            ->where(function ($query) use ($date) {
                $query->whereNull('application_deadline')
                    ->orWhereDate('application_deadline', '>=', $date->toDateString());
            })
            ->count();
    }

    /** Offres déjà servies sur la période de réutilisation. */
    public function usedOfferIds(Carbon $date, ?int $days = null): array
    {
        $days = $days ?? max(0, (int) config('selection.reuse_after_days', 60));

        if ($days <= 0) {
            return [];
        }

        return DailySelection::query()
            ->whereDate('selection_date', '>=', $date->copy()->subDays($days)->toDateString())
            ->whereIn('status', [DailySelection::STATUS_SELECTED, DailySelection::STATUS_CONSUMED])
            ->pluck('offer_id')
            ->map(static fn ($id): string => (string) $id)
            ->unique()
            ->all();
    }

    // ------------------------------------------------------------------

    /**
     * @param  array<int, string>  $used
     * @return array{0: array<int, array<string, mixed>>, 1: ?string}
     */
    private function candidates(Carbon $date, array $used): array
    {
        $table = (string) config('selection.source_table', 'job_offers');

        if (! Schema::hasTable($table)) {
            return [[], 'Table source `'.$table.'` introuvable.'];
        }

        $cutoff = $date->copy()->subDays(max(1, (int) config('selection.lookback_days', 45)))->toDateString();

        $query = function (array $exclude) use ($table, $date, $cutoff) {
            return DB::table($table)
                ->where('is_active', 1)
                ->where('moderation_status', 'validated')
                ->where(function ($q) use ($date) {
                    $q->whereNull('application_deadline')
                        ->orWhereDate('application_deadline', '>=', $date->toDateString());
                })
                ->where(function ($q) use ($cutoff) {
                    $q->whereDate('published_at', '>=', $cutoff)
                        ->orWhereDate('collected_at', '>=', $cutoff)
                        ->orWhere(function ($inner) use ($cutoff) {
                            $inner->whereNull('published_at')->whereDate('collected_at', '>=', $cutoff);
                        });
                })
                ->when($exclude !== [], fn ($q) => $q->whereNotIn('id', $exclude))
                ->orderByDesc('id')
                ->limit(max(1, (int) config('selection.candidate_limit', 800)));
        };

        $rows = $query($used)->get([
            'id', 'title', 'company', 'location', 'contract_type', 'skills',
            'salary_min', 'salary_max', 'salary_periodicity', 'salary_currency',
            'description', 'published_at', 'collected_at', 'application_deadline',
            'source_site_name', 'original_url',
        ])->map(fn ($row): array => $this->normalizeRow((array) $row))->all();

        if ($rows !== []) {
            return [$rows, null];
        }

        // Aucune offre neuve : on réduit progressivement la fenêtre
        // d'exclusion (7 jours, puis 2 jours) avant d'abandonner.
        foreach ([7, 2] as $days) {
            $rows = $query($this->usedOfferIds($date, $days))->get([
                'id', 'title', 'company', 'location', 'contract_type', 'skills',
                'salary_min', 'salary_max', 'salary_periodicity', 'salary_currency',
                'description', 'published_at', 'collected_at', 'application_deadline',
                'source_site_name', 'original_url',
            ])->map(fn ($row): array => $this->normalizeRow((array) $row))->all();

            if ($rows !== []) {
                return [$rows, "Aucune offre inédite : réutilisation autorisée ({$days} jours)."];
            }
        }

        return [[], 'Aucune offre inédite dans la fenêtre de '.config('selection.reuse_after_days', 60).' jours.'];
    }

    /** @return array<string, mixed> */
    private function normalizeRow(array $row): array
    {
        $row['title'] = trim((string) ($row['title'] ?? ''));
        $row['company'] = trim((string) ($row['company'] ?? ''));
        $row['location'] = trim((string) ($row['location'] ?? ''));
        $row['contract_type'] = trim((string) ($row['contract_type'] ?? ''));
        $row['skills'] = trim((string) ($row['skills'] ?? ''));
        $row['description'] = (string) ($row['description'] ?? '');
        $row['url'] = trim((string) ($row['original_url'] ?? ''));
        $row['category'] = $this->categoryFor($row['title']);

        return $row;
    }

    private function categoryFor(string $title): string
    {
        $title = strtolower(@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title) ?: $title);

        foreach (array_keys((array) config('selection.job_families', [])) as $family) {
            if ($family !== '' && str_contains($title, (string) $family)) {
                return (string) $family;
            }
        }

        return 'autre';
    }

    /**
     * Vues réelles par catégorie / contrat / ville, apprises des snapshots
     * Analytics (bornées par min_samples et max_effect dans OfferScorer).
     *
     * @return array{global: float, buckets: array<string, array<string, array{0: float, 1: int}>>}
     */
    public function learningModel(): array
    {
        $empty = ['global' => 0.0, 'buckets' => []];

        if (! config('selection.learning.enabled', false)) {
            return $empty;
        }

        $rows = [];
        $total = 0.0;

        $uploads = Upload::query()
            ->whereNotNull('youtube_video_id')
            ->withSum('snapshots', 'views')
            ->get();

        foreach ($uploads as $upload) {
            $views = (int) ($upload->snapshots_sum_views ?? 0);

            if ($views <= 0) {
                continue;
            }

            $meta = (array) ($upload->meta ?? []);
            $total += $views;

            $rows[] = [
                'views' => $views,
                'category' => $this->bucket((string) ($meta['offer_category'] ?? '')),
                'contract' => $this->bucket((string) ($meta['offer_contract'] ?? '')),
                'city' => $this->bucket((string) ($meta['offer_location'] ?? '')),
            ];
        }

        if ($rows === []) {
            return $empty;
        }

        $buckets = ['category' => [], 'contract' => [], 'city' => []];

        foreach ($rows as $row) {
            foreach (array_keys($buckets) as $dimension) {
                $key = $row[$dimension];

                if ($key === '') {
                    continue;
                }

                $buckets[$dimension][$key] ??= [0.0, 0];
                $buckets[$dimension][$key][0] += (float) $row['views'];
                $buckets[$dimension][$key][1]++;
            }
        }

        return [
            'global' => $total / count($rows),
            'buckets' => $buckets,
        ];
    }

    private function bucket(string $value): string
    {
        $value = strtolower(trim($value));
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);

        if ($ascii !== false) {
            $value = strtolower($ascii);
        }

        return mb_substr(trim(preg_replace('/[^a-z0-9]+/', ' ', $value) ?? $value), 0, 80);
    }

    /**
     * L2 a-t-il déjà engagé un travail coûteux sur une de ces offres ?
     * Un run encore à l'étape script (voire en file) peut être remplacé :
     * L2 annule lui-même les runs non retenus à l'étape suivante.
     */
    private function hasAdvancedRunsFor(Carbon $date, array $offerIds): bool
    {
        if ($offerIds === [] || ! Schema::hasTable('pipeline_runs')) {
            return false;
        }

        return DB::table('pipeline_runs')
            ->whereIn('source_id', array_map('strval', $offerIds))
            ->where('source_table', (string) config('selection.offer_table', 'job_offers_published'))
            ->whereDate('created_at', '>=', $date->toDateString())
            ->whereNotIn('status', ['new', 'generating_script', 'validating_script', 'failed', 'cancelled'])
            ->exists();
    }

    private function day(Carbon|\DateTimeInterface|string $date): Carbon
    {
        return Carbon::parse($date)->timezone((string) config('selection.timezone', 'Africa/Casablanca'))->startOfDay();
    }
}
