<?php

namespace App\Services\L4;

use App\Models\Upload;

/**
 * SEO intégré — SANS réécrire le contenu L3 (source de vérité) :
 *  - 3 hashtags en tête de description s'ils n'y sont pas déjà
 *    (sans dupliquer ceux déjà présents, notamment en fin) ;
 *  - catégorie 27 (Education), defaultLanguage/defaultAudioLanguage ;
 *  - plafonds défensifs YouTube (titre 100, description 5000, tags ~500
 *    caractères) qui ne s'appliquent qu'à des entrées invalides.
 */
class SeoService
{
    public function buildDescription(Upload $upload): string
    {
        $description = (string) $upload->description;

        if (! config('youtube.seo.prepend_hashtags', true)) {
            return $description;
        }

        $existing = $this->extractHashtags($description);
        $max = (int) config('youtube.seo.max_hashtags', 3);

        $candidates = [];

        foreach ((array) $upload->tags as $tag) {
            if (count($candidates) >= $max) {
                break;
            }

            $hashtag = $this->toHashtag((string) $tag);

            if ($hashtag === null) {
                continue;
            }

            if ($this->containsHashtag($existing, $hashtag)) {
                continue;
            }

            if ($this->containsHashtag($candidates, $hashtag)) {
                continue;
            }

            $candidates[] = $hashtag;
        }

        if (empty($candidates)) {
            return $description;
        }

        return implode(' ', $candidates)."\n\n".$description;
    }

    /** Tags L3 (JSON) -> tableau PHP propre. */
    public function normalizeTags(mixed $raw): array
    {
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);

            if (is_array($decoded)) {
                $raw = $decoded;
            } else {
                $raw = array_map('trim', explode(',', $raw));
            }
        }

        if (! is_array($raw)) {
            return [];
        }

        $tags = [];

        foreach ($raw as $tag) {
            if (! is_string($tag)) {
                continue;
            }

            $tag = trim($tag);

            if ($tag !== '') {
                $tags[] = $tag;
            }
        }

        return array_values(array_slice($tags, 0, 30));
    }

    /** Tags plafonnés à ~480 caractères cumulés (limite YouTube ≈ 500). */
    public function youtubeTags(Upload $upload): array
    {
        $tags = [];
        $total = 0;

        foreach ((array) $upload->tags as $tag) {
            $length = mb_strlen((string) $tag);

            if ($total + $length > 480 || $length > 100) {
                continue;
            }

            $tags[] = (string) $tag;
            $total += $length;
        }

        return $tags;
    }

    /**
     * Snippet défensif : titre <= 95 caractères et SANS harakat (tashkil).
     * L3 vise 90 caractères (FOMO préservé) : ce plafond ne doit jamais
     * être atteint en fonctionnement normal.
     */
    public function sanitizeTitle(string $title): string
    {
        // Filet de sécurité : L3 ne doit plus publier de titre avec
        // diacritiques arabes, mais les jobs anciens (ou une régression)
        // ne doivent jamais remonter tels quels vers YouTube.
        $title = preg_replace(
            '/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]/u',
            '',
            $title
        ) ?? $title;

        return trim(mb_substr($title, 0, 95));
    }

    /**
     * Description défensive : <= 4900 caractères, SANS jamais couper une
     * URL. Une URL tronquée devient un texte non cliquable — exactement le
     * défaut signalé sur les liens d'annonces.
     *
     * Si une URL chevauche la limite, on la retire entièrement plutôt que
     * d'en garder un morceau ; sinon on recule sur un saut de ligne ou un
     * espace proche de la limite pour ne pas casser un mot.
     */
    public function sanitizeDescription(string $description): string
    {
        $description = trim($description);
        $limit = 4900;

        if (mb_strlen($description) <= $limit) {
            return $description;
        }

        $cut = $limit;

        if (preg_match_all('~https?://\S+~iu', $description, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [$url, $byteOffset]) {
                $start = mb_strlen(substr($description, 0, (int) $byteOffset));
                $end = $start + mb_strlen((string) $url);

                if ($start < $cut && $end > $cut) {
                    $cut = $start;
                }
            }
        }

        $prefix = mb_substr($description, 0, $cut);
        $boundary = (int) ($limit * 0.7);
        $newline = mb_strrpos($prefix, "\n");
        $space = mb_strrpos($prefix, ' ');

        if ($newline !== false && $newline >= $boundary) {
            $prefix = mb_substr($prefix, 0, $newline);
        } elseif ($space !== false && $space >= $boundary) {
            $prefix = mb_substr($prefix, 0, $space);
        }

        return rtrim($prefix);
    }

    /** @return string[] mots-dièses sans le « # » */
    public function extractHashtags(string $text): array
    {
        preg_match_all('/#([\p{L}\p{N}_]+)/u', $text, $matches);

        return $matches[1] ?? [];
    }

    public function toHashtag(string $tag): ?string
    {
        $tag = trim(ltrim(trim($tag), '#'));

        if ($tag === '') {
            return null;
        }

        $clean = preg_replace('/[^\p{L}\p{N}_]/u', '', $tag);

        if ($clean === '' || $clean === null || mb_strlen($clean) > 40) {
            return null;
        }

        // Première lettre en majuscule (latin ; l'arabe est insensible à la casse).
        $clean = mb_convert_case(mb_substr($clean, 0, 1), MB_CASE_TITLE, 'UTF-8').mb_substr($clean, 1);

        return '#'.$clean;
    }

    /** Comparaison insensible à la casse (latin et arabe). */
    private function containsHashtag(array $haystack, string $hashtag): bool
    {
        $needle = mb_strtolower(ltrim($hashtag, '#'));

        foreach ($haystack as $candidate) {
            if (mb_strtolower(ltrim((string) $candidate, '#')) === $needle) {
                return true;
            }
        }

        return false;
    }
}
