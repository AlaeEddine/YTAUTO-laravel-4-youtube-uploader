<?php

namespace App\Services\L4\Social;

/**
 * Composition des textes (titre + caption) publiés sur les réseaux.
 *
 * Mêmes règles que la description YouTube, adaptées aux limites de chaque
 * plateforme : le titre L3 (avec ses emojis et son FOMO) est conservé
 * tel quel ; les liens (offre, vidéo YouTube, don) suivent ; les hashtags
 * sont repris des tags L3 dans la limite propre à chaque plateforme.
 *
 * Jamais de troncature aveugle : le CTA et le lien du don sont placés en
 * tête de la fin du texte, seuls les hashtags (non essentiels) sont
 * sacrifiés quand la place manque.
 */
class SocialCaption
{
    /**
     * Caption « riche » (Facebook, Instagram, LinkedIn) : titre + liens +
     * CTA don + hashtags — clampée à la limite.
     */
    public function caption(SocialPostPayload $payload, int $maxLength, int $maxHashtags): string
    {
        $body = $this->body($payload);

        $hashtags = $this->hashtags($payload, $maxHashtags);

        if ($hashtags === '') {
            return $this->clamp($body, $maxLength);
        }

        return $this->clamp(rtrim($body)."\n\n".$hashtags, $maxLength);
    }

    /**
     * Caption « courte » TikTok : le titre compte (UTF-16, 150 unités),
     * 4 hashtags maximum, pas de bloc de liens (non cliquables).
     */
    public function tiktokCaption(SocialPostPayload $payload): string
    {
        $limit = (int) config('social.limits.tiktok_title', 145);
        $hashtags = $this->hashtags($payload, (int) config('social.limits.tiktok_hashtags', 4));

        if ($hashtags === '') {
            return $this->clampUtf16($payload->title, $limit);
        }

        $reserved = $this->utf16Length($hashtags) + 2; // "\n\n"

        return $this->clampUtf16($payload->title, max(20, $limit - $reserved))."\n\n".$hashtags;
    }

    /** Corps commun : titre + liens (offre, YouTube) + CTA don. */
    private function body(SocialPostPayload $payload): string
    {
        $lines = [trim($payload->title)];

        if ($payload->language === 'ar') {
            if ($payload->offerUrl !== null) {
                $lines[] = '👉 قدم مباشرة على هذه الوظيفة : '.$payload->offerUrl;
            }

            if ($payload->youtubeUrl !== null) {
                $lines[] = '▶️ شوف الفيديو كامل : '.$payload->youtubeUrl;
            }

            if ($payload->donationUrl !== '') {
                $lines[] = '☕ عاونونا نكملو هاد المبادرة — ساهم معانا بقهوة : '.$payload->donationUrl;
            }
        } else {
            if ($payload->offerUrl !== null) {
                $lines[] = "👉 Postulez directement à l'offre : ".$payload->offerUrl;
            }

            if ($payload->youtubeUrl !== null) {
                $lines[] = '▶️ Voir la vidéo complète : '.$payload->youtubeUrl;
            }

            if ($payload->donationUrl !== '') {
                $lines[] = '☕ Soutenez notre mission — offrez-nous un café : '.$payload->donationUrl;
            }
        }

        return implode("\n\n", $lines);
    }

    /**
     * Hashtags depuis les tags L3, dans la limite de la plateforme,
     * sans doublon et sans dépasser 40 caractères par hashtag.
     */
    private function hashtags(SocialPostPayload $payload, int $max): string
    {
        if ($max <= 0) {
            return '';
        }

        $seen = [];
        $hashtags = [];

        foreach ($payload->tags as $tag) {
            if (count($hashtags) >= $max) {
                break;
            }

            $word = preg_replace('/[^\p{L}\p{N}_]/u', '', trim(ltrim(trim((string) $tag), '#')));

            if ($word === '' || $word === null || mb_strlen($word) > 40) {
                continue;
            }

            $key = mb_strtolower($word);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $hashtags[] = '#'.$word;
        }

        return implode(' ', $hashtags);
    }

    /** Clamp en points de code (plafonds défensifs internes). */
    private function clamp(string $text, int $maxLength): string
    {
        $text = trim($text);

        if (mb_strlen($text) <= $maxLength) {
            return $text;
        }

        return mb_substr($text, 0, max(20, $maxLength - 1)).'…';
    }

    /** Clamp en unités UTF-16 (comptage réel TikTok : 150). */
    private function clampUtf16(string $text, int $maxLength): string
    {
        $text = trim($text);

        if ($this->utf16Length($text) <= $maxLength) {
            return $text;
        }

        // Coupe conservative : 1 point de code = 2 unités au pire.
        $cut = mb_substr($text, 0, max(10, intdiv($maxLength, 2)));

        while ($this->utf16Length($cut) > $maxLength - 1 && mb_strlen($cut) > 10) {
            $cut = mb_substr($cut, 0, mb_strlen($cut) - 1);
        }

        return rtrim($cut).'…';
    }

    /** Longueur UTF-16 (les emojis comptent double côté TikTok). */
    private function utf16Length(string $text): int
    {
        $bytes = strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8'));

        return intdiv($bytes, 2);
    }
}
