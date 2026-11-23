<?php

namespace App\Services\L4\Google;

/**
 * Passerelle YouTube — abstraction des appels API Data + Analytics.
 *
 * Implémentations :
 *  - GoogleYoutubeGateway : appels réels (google/apiclient, upload resumable) ;
 *  - FakeYoutubeGateway   : simulation locale (YOUTUBE_GATEWAY=fake, tests).
 */
interface YoutubeGateway
{
    /**
     * Upload resumable d'une vidéo.
     *
     * @param  array{title: string, description: string, tags: string[], categoryId: string, defaultLanguage: string, defaultAudioLanguage: string}  $snippet
     * @param  array{privacyStatus: string, publishAt?: string, selfDeclaredMadeForKids: bool, license: string}  $status
     * @return string identifiant de la vidéo YouTube
     */
    public function uploadVideo(string $absolutePath, array $snippet, array $status): string;

    /** Miniature personnalisée (JPG < 2 Mo, contrôlé en amont). */
    public function setThumbnail(string $videoId, string $absolutePath): void;

    /**
     * Import du fichier de sous-titres SRT.
     *
     * @return string identifiant de la piste de sous-titres
     */
    public function insertCaption(string $videoId, string $absolutePath, string $language, string $name): string;

    /** Ajout de la vidéo à une playlist. */
    public function addPlaylistItem(string $playlistId, string $videoId): void;

    /** Publication du commentaire auteur (offre + don). */
    public function postComment(string $videoId, string $text): void;

    /**
     * Snippet publié d'une vidéo (videos.list) : le titre et la description
     * VIVANTS sur YouTube, base de l'enrichissement de description.
     *
     * @return array{title: string, description: string}
     */
    public function getVideoSnippet(string $videoId): array;

    /**
     * Met à jour la description publiée d'une vidéo (videos.update).
     * Le titre est renvoyé tel que lu par getVideoSnippet : jamais réécrit.
     */
    public function updateVideoDescription(string $videoId, string $description, ?string $title = null): void;

    /**
     * Corrige la confidentialité / la date de publication d'une vidéo déjà
     * uploadée (videos.update, part=status). Utilisé par l'auto-guérison des
     * créneaux après un arrêt d'urgence prolongé.
     *
     * @param  string|null  $publishAt  RFC 3339 UTC, ou null pour publier maintenant
     */
    public function updateVideoStatus(string $videoId, string $privacyStatus, ?string $publishAt = null): void;

    /**
     * Corrige le snippet publié (titre, description, tags, langue, catégorie)
     * sans toucher au statut ni à la date de publication (videos.update).
     *
     * @param  array{title:string,description:string,tags?:array,categoryId?:string,defaultLanguage?:string,defaultAudioLanguage?:string}  $snippet
     */
    public function updateVideoSnippet(string $videoId, array $snippet): void;

    /**
     * État d'une vidéo (videos.list : status + processingDetails).
     *
     * @return array{privacy_status?: string, upload_status?: string, processing_status?: string}
     */
    public function getVideoStatus(string $videoId): array;

    /**
     * Rapport YouTube Analytics quotidien d'une vidéo.
     *
     * @return array<int, array{date: string, views: int, likes: int, comments: int, subs_gained: int, avg_view_duration_seconds: int, avg_view_percentage: float, impressions: ?int, ctr: ?float}>
     */
    public function queryVideoAnalytics(string $videoId, string $startDate, string $endDate): array;

    /** Nom lisible de la passerelle (doctor / journalisation). */
    public function name(): string;
}
