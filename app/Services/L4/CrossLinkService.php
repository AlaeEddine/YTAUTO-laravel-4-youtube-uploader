<?php

namespace App\Services\L4;

use App\Models\Upload;
use App\Models\UploadEvent;
use App\Services\L4\Google\YoutubeGatewayFactory;
use Illuminate\Support\Str;

/**
 * Enrichissement APRÈS upload de la description publiée sur YouTube.
 *
 * La description de L3 (offre, détails, tags, CTA don) est la source de
 * vérité : elle est envoyée telle quelle à l'upload. Ce service ne fait
 * qu'AJOUTER, jamais remplacer :
 *
 *  1. Lien croisé FR <-> AR : dès que la vidéo jumelle (même offre, autre
 *     langue) est en ligne, chaque description reçoit le lien de l'autre
 *     version — « Regarder en francais » sur la vidéo AR, « المشاهدة
 *     بالعربية » sur la vidéo FR.
 *  2. Réseaux sociaux Dream Job (config youtube.social) : une section
 *     « Suivez Dream Job » insérée une seule fois.
 *
 * Les deux sections sont insérées JUSTE AVANT le bloc don (« ☕ Soutenez
 * notre mission ! » / « ☕ عاونونا نكملو هاد المبادرة! ») : le don reste
 * le DERNIER bloc de la description. Si le bloc don est introuvable, la
 * section est ajoutée à la fin.
 *
 * Idempotence :
 *  - la description VIVANTE est lue via videos.list (jamais remplacée) ;
 *  - si l'URL de la vidéo jumelle figure déjà dans le texte publié, rien
 *    n'est fait ;
 *  - meta.crosslinked / meta.social_linked mémorisent ce qui est fait.
 *
 * Déclenchements : à la fin de l'upload (UploadPipeline::enrich) et à
 * chaque passage de l4:sync (la jumelle peut arriver plus tard — le
 * rattrapage se fait tout seul).
 */
class CrossLinkService
{
    /** Délai minimal entre deux tentatives API pour la même vidéo. */
    private const RETRY_DELAY = 1800;

    /** En-têtes du bloc don : l'insertion se fait juste avant. */
    private const DONATION_HEADINGS = [
        '☕ Soutenez notre mission !',
        '☕ عاونونا نكملو هاد المبادرة!',
    ];

    public function __construct(
        private YoutubeGatewayFactory $gateways,
        private QuotaService $quota,
    ) {}

    /**
     * Passe complète : enrichit chaque vidéo publiée dont la jumelle est
     * arrivée depuis le dernier passage. Retourne le nombre de descriptions
     * effectivement modifiées.
     *
     * @param  callable|null  $log  fn(string $message) pour la sortie CLI
     */
    public function pass(?callable $log = null): int
    {
        $enriched = 0;

        $uploads = Upload::query()
            ->whereIn('status', [Upload::STATUS_PUBLISHED, Upload::STATUS_SCHEDULED])
            ->whereNotNull('youtube_video_id')
            ->where('youtube_video_id', '!=', '')
            ->orderBy('id')
            ->get();

        foreach ($uploads as $upload) {
            try {
                if ($this->enrich($upload)) {
                    $enriched++;
                    $log && $log(sprintf(
                        'Cross-link : description de l\'upload #%d (vidéo %s) enrichie.',
                        $upload->id, $upload->youtube_video_id
                    ));
                }
            } catch (\Throwable $e) {
                // Non bloquant : le prochain passage réessaiera.
                $log && $log(sprintf(
                    'Cross-link ignoré pour l\'upload #%d : %s',
                    $upload->id, mb_substr($e->getMessage(), 0, 200)
                ));
            }
        }

        return $enriched;
    }

    /**
     * Enrichit UNE description publiée (lien croisé + réseaux sociaux).
     * Retourne true si un appel videos.update a été effectué.
     */
    public function enrich(Upload $upload): bool
    {
        $upload->refresh();

        $videoId = (string) $upload->youtube_video_id;

        if ($videoId === '' || ! $upload->isTerminalSuccess()) {
            return false;
        }

        $channel = $upload->channel;
        $language = $upload->languageCode();
        $meta = is_array($upload->meta) ? $upload->meta : [];

        $sections = [];

        // ---- 1. Lien croisé vers la vidéo dans l'autre langue ------------
        $linked = array_values(array_filter((array) ($meta['crosslinked'] ?? []), 'is_string'));
        $newLinked = $linked;
        $newSocialLinked = (bool) ($meta['social_linked'] ?? false);
        $sibling = $this->findSibling($upload);

        if ($sibling !== null && ! in_array($sibling->youtube_video_id, $linked, true)) {
            $url = $sibling->youtubeWatchUrl();

            if ($url !== null) {
                // Label dans la langue POINTÉE (regle du projet) : la vidéo AR
                // reçoit « Regarder en francais » + lien FR ; la vidéo FR
                // reçoit « المشاهدة بالعربية » + lien AR.
                $label = $language === 'ar' ? 'Regarder en francais' : 'المشاهدة بالعربية';
                $sections[] = '🌍 '.$label.' : '.$url;

                $newLinked[] = (string) $sibling->youtube_video_id;
            }
        }

        // ---- 2. Réseaux sociaux (une seule fois par vidéo) ----------------
        $social = $this->socialLinks();

        if ($social !== [] && ! $newSocialLinked) {
            $lines = [$language === 'ar' ? '🌐 تبعوا Dream Job :' : '🌐 Suivez Dream Job :'];

            foreach ($social as $platform => $url) {
                $lines[] = '▸ '.$platform.' : '.$url;
            }

            $sections[] = implode("\n", $lines);
            $newSocialLinked = true;
        }

        // IMPORTANT : les flags de réussite ne sont PAS écrits ici. S'ils
        // l'étaient avant les appels API, une erreur 403/quota figerait
        // `sections = []` au passage suivant et le lien ne serait PLUS
        // jamais réessayé, même après expiration de RETRY_DELAY.

        if ($sections === []) {
            return false;
        }

        // Anti-abus : l4:sync passe toutes les 3 minutes. Sans ce délai, une
        // erreur YouTube (quota, 403) provoquait 4 appels API + 4 refresh
        // OAuth toutes les 3 minutes, pour rien. On persiste la tentative
        // AVANT l'appel, afin qu'une exception ne relance pas immédiatement.
        $lastAttempt = $meta['crosslink_last_attempt_at'] ?? null;

        if (is_string($lastAttempt)) {
            $timestamp = strtotime($lastAttempt);

            if ($timestamp !== false && $timestamp > time() - self::RETRY_DELAY) {
                return false;
            }
        }

        $meta['crosslink_last_attempt_at'] = now()->toDateTimeString();
        $upload->forceFill(['meta' => $meta])->save();

        // ---- Publication : lecture du texte VIVANT puis insertion ---------
        $gateway = $this->gateways->for($channel);
        $startedAt = microtime(true);

        $snippet = $gateway->getVideoSnippet($videoId);
        $this->quota->addUsage($channel->google_project, QuotaService::COST_SNIPPET);

        // Les flags ne deviennent vrais qu'APRÈS une lecture effective de
        // la description vivante : on mémorise ce qui est déjà en ligne.
        $meta['crosslinked'] = $newLinked;
        $meta['social_linked'] = $newSocialLinked;

        $description = (string) $snippet['description'];

        // Idempotence réelle : une URL déjà présente ne sera pas re-ajoutée.
        $pending = [];

        foreach ($sections as $section) {
            if (! $this->sectionAlreadyPublished($description, $section)) {
                $pending[] = $section;
            }
        }

        if ($pending === []) {
            // Rien de neuf en ligne : mémoriser quand même pour éviter les
            // lectures répétées de snippet.
            $upload->forceFill(['meta' => $meta])->save();

            return false;
        }

        foreach ($pending as $section) {
            $description = $this->insertBeforeDonation($description, $section);
        }

        // Le titre est passé au gateway pour éviter un SECOND videos.list
        // interne (coût quota non comptabilisé auparavant).
        $gateway->updateVideoDescription($videoId, $description, (string) ($snippet['title'] ?? ''));
        $this->quota->addUsage($channel->google_project, QuotaService::COST_UPDATE_DESCRIPTION);

        $upload->forceFill([
            'meta' => $meta,
            'description' => $description,
        ])->save();

        UploadEvent::create([
            'upload_id' => $upload->id,
            'action' => 'crosslink',
            'attempt' => (int) $upload->attempts,
            'duration_ms' => (int) ((microtime(true) - $startedAt) * 1000),
            'created_at' => now(),
        ]);

        return true;
    }

    /**
     * Vidéo jumelle : même offre (meta.offer_id), autre langue, déjà en
     * ligne (youtube_video_id présent, statut terminal de succès).
     */
    private function findSibling(Upload $upload): ?Upload
    {
        $meta = is_array($upload->meta) ? $upload->meta : [];
        $offerId = $meta['offer_id'] ?? null;
        $offerTable = $meta['offer_table'] ?? null;

        if ($offerId === null || $offerId === '') {
            return null;
        }

        $candidates = Upload::query()
            ->where('id', '!=', $upload->id)
            ->whereNotNull('youtube_video_id')
            ->where('youtube_video_id', '!=', '')
            ->whereIn('status', [Upload::STATUS_PUBLISHED, Upload::STATUS_SCHEDULED])
            ->orderBy('id')
            ->get();

        foreach ($candidates as $candidate) {
            $candidateMeta = is_array($candidate->meta) ? $candidate->meta : [];

            if (($candidateMeta['offer_id'] ?? null) !== $offerId) {
                continue;
            }

            if ($offerTable !== null && ($candidateMeta['offer_table'] ?? null) !== $offerTable) {
                continue;
            }

            if ($candidate->languageCode() === $upload->languageCode()) {
                continue; // même langue : pas une jumelle
            }

            return $candidate;
        }

        return null;
    }

    /**
     * @return array<string,string> plateforme => URL (seules les URL configurées)
     */
    private function socialLinks(): array
    {
        $links = [];

        foreach ((array) config('youtube.social', []) as $platform => $url) {
            $url = trim((string) $url);

            if ($url !== '' && is_string($platform)) {
                $links[ucfirst((string) $platform)] = $url;
            }
        }

        return $links;
    }

    /**
     * Une section est-elle déjà publiée ? Le lien qu'elle porte suffit comme
     * empreinte (URL de la vidéo jumelle ou d'un réseau social).
     */
    private function sectionAlreadyPublished(string $description, string $section): bool
    {
        if (preg_match('~https?://\S+~u', $section, $match)) {
            return str_contains($description, $match[0]);
        }

        return str_contains($description, Str::limit($section, 40, ''));
    }

    /**
     * Insère une section juste avant le bloc don (qui reste le DERNIER bloc
     * de la description). Sans bloc don, la section part à la fin.
     */
    private function insertBeforeDonation(string $description, string $section): string
    {
        $description = rtrim((string) $description);

        foreach (self::DONATION_HEADINGS as $heading) {
            $position = mb_stripos($description, $heading);

            if ($position !== false) {
                $before = rtrim(mb_substr($description, 0, $position));
                $after = ltrim(mb_substr($description, $position));

                return ($before !== '' ? $before."\n\n" : '').$section."\n\n".$after;
            }
        }

        return $description."\n\n".$section;
    }
}
