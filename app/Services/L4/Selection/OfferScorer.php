<?php

namespace App\Services\L4\Selection;

use Illuminate\Support\Carbon;

/**
 * Score d'attractivité d'une offre, orienté « maximisation des vues ».
 *
 * Chaque composante est ramenée dans [0, 1] ; le score final est la
 * moyenne pondérée définie dans config/selection.php. Aucune donnée
 * n'est inventée : une information absente donne une composante neutre.
 */
class OfferScorer
{
    /** @var array<string, float> */
    private array $weights;

    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param  array{global: float, buckets: array<string, array<string, array{0: float, 1: int}>>}  $learning
     */
    public function __construct(private array $learning = ['global' => 0.0, 'buckets' => []])
    {
        $this->weights = (array) config('selection.weights', []);
        $this->config = (array) config('selection', []);
    }

    /**
     * @param  array<string, mixed>  $offer
     * @return array{score: float, breakdown: array<string, float>}
     */
    public function score(array $offer, Carbon $today): array
    {
        $components = [
            'freshness' => $this->freshness($offer, $today),
            'urgency' => $this->urgency($offer, $today),
            'salary' => $this->salary($offer),
            'contract' => $this->contract($offer),
            'location' => $this->location($offer),
            'company' => $this->company($offer),
            'appeal' => $this->appeal($offer),
            'quality' => $this->quality($offer),
            'source' => $this->source($offer),
            'learning' => $this->learning($offer),
        ];

        $score = 0.0;

        foreach ($components as $key => $value) {
            $score += ($this->weights[$key] ?? 0.0) * $value;
        }

        // Annonce multi-postes (« recrute 10 profils ») : impossible d'en
        // faire une vidéo d'offre unique crédible — lourdement pénalisée.
        if ($this->isMultiOffer($offer)) {
            $score *= (float) ($this->config['multi_offer_penalty'] ?? 0.55);
            $components['focus'] = 0.0;
        }

        // Départage déterministe entre scores égaux (rotation quotidienne).
        $score += (crc32($offer['id'].'|'.$today->toDateString()) % 1000) / 10_000_000;

        return [
            'score' => round(min(1.0, max(0.0, $score)) * 100, 3),
            'breakdown' => array_map(static fn (float $v): float => round($v, 4), $components),
        ];
    }

    // ------------------------------------------------------------------

    /** @param array<string, mixed> $offer */
    private function freshness(array $offer, Carbon $today): float
    {
        $date = $offer['published_at'] ?? $offer['collected_at'] ?? null;

        if ($date === null || $date === '') {
            return 0.5;
        }

        try {
            $age = max(0, Carbon::parse((string) $date)->startOfDay()->diffInDays($today->copy()->startOfDay(), false));
        } catch (\Throwable) {
            return 0.5;
        }

        // 1.0 aujourd'hui, 0 à 30 jours.
        return (float) max(0.0, 1.0 - ($age / 30));
    }

    /** @param array<string, mixed> $offer */
    private function urgency(array $offer, Carbon $today): float
    {
        $deadline = $offer['application_deadline'] ?? null;

        if ($deadline === null || $deadline === '') {
            return 0.4;
        }

        try {
            $days = Carbon::parse((string) $deadline)->startOfDay()->diffInDays($today->copy()->startOfDay(), false);
        } catch (\Throwable) {
            return 0.4;
        }

        if ($days < 0) {
            return 0.0;
        }

        return match (true) {
            $days <= 3 => 1.0,
            $days <= 7 => 0.9,
            $days <= 14 => 0.7,
            $days <= 30 => 0.5,
            default => 0.35,
        };
    }

    /** @param array<string, mixed> $offer */
    private function salary(array $offer): float
    {
        $monthly = $this->monthlySalary($offer);

        if ($monthly === null) {
            return 0.25; // salaire absent : neutre-faible, jamais inventé
        }

        // 2 500 DH = 0, 15 000 DH et plus = 1.
        return (float) min(1.0, max(0.0, ($monthly - 2500) / 12500));
    }

    /** @param array<string, mixed> $offer */
    private function monthlySalary(array $offer): ?float
    {
        $min = $this->toFloat($offer['salary_min'] ?? null);
        $max = $this->toFloat($offer['salary_max'] ?? null);
        $value = $max ?? $min;

        if ($value === null || $value <= 0) {
            $value = $this->salaryFromText((string) ($offer['title'] ?? '').' '.(string) ($offer['description'] ?? ''));
        }

        if ($value === null || $value <= 0) {
            return null;
        }

        $period = $this->normalize((string) ($offer['salary_periodicity'] ?? ''));

        return match (true) {
            str_contains($period, 'heure') => $value * 170,
            str_contains($period, 'jour') => $value * 22,
            str_contains($period, 'semaine') => $value * 4.33,
            str_contains($period, 'an') || str_contains($period, 'annee') => $value / 12,
            str_contains($period, 'mois') => $value,
            default => $value, // périodicité inconnue : montant mensuel supposé
        };
    }

    private function salaryFromText(string $text): ?float
    {
        $text = $this->normalize($text);

        if (! preg_match('/(?:salaire|remuneration|paie)[^\d]{0,40}(\d[\d\s.]{2,8})/u', $text, $match)) {
            return null;
        }

        $amount = (float) preg_replace('/\D+/', '', $match[1]);

        return $amount >= 1000 ? $amount : null;
    }

    /** @param array<string, mixed> $offer */
    private function contract(array $offer): float
    {
        $type = $this->normalize((string) ($offer['contract_type'] ?? ''));

        return match (true) {
            str_contains($type, 'cdi') && str_contains($type, 'cdd') => 0.9,
            str_contains($type, 'cdi') => 1.0,
            str_contains($type, 'cdd') => 0.65,
            str_contains($type, 'stage') => 0.45,
            str_contains($type, 'interim') || $type === 'ci' => 0.5,
            str_contains($type, 'freelance') => 0.45,
            str_contains($type, 'recrutement regulier') => 0.6,
            $type === 'autre' => 0.4,
            default => 0.5,
        };
    }

    /** @param array<string, mixed> $offer */
    private function location(array $offer): float
    {
        $cities = (array) ($this->config['cities'] ?? []);
        $haystack = $this->normalize(
            (string) ($offer['location'] ?? '').' '.(string) ($offer['title'] ?? '').' '.(string) ($offer['description'] ?? '')
        );

        $best = 0.0;

        foreach ($cities as $city => $weight) {
            if (str_contains($haystack, $city)) {
                $best = max($best, (float) $weight);
            }
        }

        if (str_contains($haystack, 'teletravail') || str_contains($haystack, 'remote')) {
            $best = max($best, 0.9);
        }

        return $best > 0 ? $best : 0.45;
    }

    /** @param array<string, mixed> $offer */
    private function company(array $offer): float
    {
        $company = $this->normalize((string) ($offer['company'] ?? ''));

        if ($company === '') {
            return 0.25;
        }

        foreach ((array) ($this->config['brands'] ?? []) as $brand) {
            if ($brand !== '' && str_contains($company, (string) $brand)) {
                return 1.0;
            }
        }

        return 0.55;
    }

    /** @param array<string, mixed> $offer */
    private function appeal(array $offer): float
    {
        $title = $this->normalize((string) ($offer['title'] ?? ''));
        $score = 0.25;

        foreach ((array) ($this->config['appeal_keywords'] ?? []) as $keyword => $bonus) {
            if ($keyword !== '' && str_contains($title, (string) $keyword)) {
                $score += (float) $bonus;
            }
        }

        foreach ((array) ($this->config['job_families'] ?? []) as $family => $bonus) {
            if ($family !== '' && str_contains($title, (string) $family)) {
                $score += (float) $bonus;
                break; // une seule famille : pas de cumul artificiel
            }
        }

        return (float) min(1.0, $score);
    }

    /**
     * Annonce regroupant plusieurs postes : le contenu ne décrit pas UNE
     * offre (salaire, missions, profil) et ne peut pas donner une vidéo
     * honnête. Détection volontairement conservatrice sur le titre.
     *
     * @param  array<string, mixed>  $offer
     */
    private function isMultiOffer(array $offer): bool
    {
        $title = $this->normalize((string) ($offer['title'] ?? ''));

        foreach ([
            '/\b(?:recrute|lance|ouvre)\b.*\b\d+\s+profils?\b/',
            '/\b\d+\s+profils?\s+(?:a|pour|en|sur|dans)\b/',
            '/\brenforce ses equipes\b/',
            '/\bplusieurs (?:postes|profils|opportunites|offres)\b/',
            '/\boffres? d emploi\b/',
            '/\brecrutement (?:de )?\d+\b/',
        ] as $pattern) {
            if (preg_match($pattern, $title)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $offer */
    private function quality(array $offer): float
    {
        $description = $this->cleanText((string) ($offer['description'] ?? ''));
        $length = mb_strlen($description);

        $score = min(1.0, $length / 1500) * 0.5; // 0.5 à 1 500 caractères
        $score += $this->cleanText((string) ($offer['skills'] ?? '')) !== '' ? 0.2 : 0.0;
        $score += $this->monthlySalary($offer) !== null ? 0.15 : 0.0;
        $score += trim((string) ($offer['company'] ?? '')) !== '' ? 0.1 : 0.0;
        $score += trim((string) ($offer['url'] ?? $offer['original_url'] ?? '')) !== '' ? 0.05 : 0.0;

        return (float) min(1.0, $score);
    }

    /** @param array<string, mixed> $offer */
    private function source(array $offer): float
    {
        $source = $this->normalize((string) ($offer['source_site_name'] ?? ''));

        foreach ((array) ($this->config['sources'] ?? []) as $needle => $weight) {
            if ($needle !== '' && str_contains($source, (string) $needle)) {
                return (float) $weight;
            }
        }

        return 0.6;
    }

    /**
     * Apprentissage borné : les catégories / contrats / villes qui ont
     * réellement fait des vues remontent légèrement (+ ou - 15 % max).
     * Sous le seuil d'échantillons, la composante reste neutre.
     *
     * @param  array<string, mixed>  $offer
     */
    private function learning(array $offer): float
    {
        $global = (float) ($this->learning['global'] ?? 0.0);
        $buckets = (array) ($this->learning['buckets'] ?? []);
        $minSamples = (int) ($this->config['learning']['min_samples'] ?? 3);
        $maxEffect = (float) ($this->config['learning']['max_effect'] ?? 0.15);

        if ($global <= 0) {
            return 0.5;
        }

        $values = [
            'category' => $this->bucketKey($offer['category'] ?? ''),
            'contract' => $this->bucketKey($offer['contract_type'] ?? ''),
            'city' => $this->bucketKey($offer['location'] ?? ''),
        ];

        $effects = [];

        foreach ($values as $dimension => $key) {
            if ($key === '') {
                continue;
            }

            [$sum, $count] = $buckets[$dimension][$key] ?? [0.0, 0];

            if ($count < $minSamples) {
                continue;
            }

            $ratio = ($sum / $count) / $global;

            $effects[] = max(-1.0, min(1.0, $ratio - 1.0)) * $maxEffect;
        }

        if ($effects === []) {
            return 0.5;
        }

        return (float) max(0.0, min(1.0, 0.5 + (array_sum($effects) / count($effects))));
    }

    // ------------------------------------------------------------------

    private function toFloat(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (float) $value : null;
    }

    private function bucketKey(mixed $value): string
    {
        $text = $this->normalize((string) $value);

        return mb_substr(trim($text), 0, 80);
    }

    /** Minuscules, sans accents ni ponctuation superflue. */
    private function normalize(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);

        if ($ascii !== false) {
            $text = strtolower($ascii);
        }

        $text = preg_replace('/[^a-z0-9@]+/', ' ', $text) ?? $text;

        return trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    }

    private function cleanText(string $text): string
    {
        $text = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
