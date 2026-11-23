<?php

namespace App\Services\L4\Google;

use Google\Client as GoogleClient;
use Google\Http\MediaFileUpload;
use Google\Service\YouTube as YouTubeService;
use Google\Service\YouTube\Caption;
use Google\Service\YouTube\CaptionSnippet;
use Google\Service\YouTube\Comment;
use Google\Service\YouTube\CommentSnippet;
use Google\Service\YouTube\CommentThread;
use Google\Service\YouTube\CommentThreadSnippet;
use Google\Service\YouTube\PlaylistItem;
use Google\Service\YouTube\PlaylistItemSnippet;
use Google\Service\YouTube\ResourceId;
use Google\Service\YouTube\Video;
use Google\Service\YouTube\VideoSnippet;
use Google\Service\YouTube\VideoStatus;
use Google\Service\YouTubeAnalytics as YouTubeAnalyticsService;
use RuntimeException;

/**
 * Passerelle YouTube réelle (google/apiclient).
 *
 * Upload resumable par chunks (reprise des erreurs réseau gérée par la
 * librairie Google côté PUT ; reprise complète gérée par la queue L4).
 *
 * Aucune donnée d'authentification n'est journalisée : les messages
 * d'exception remontent au pipeline qui les passe dans SecretScrubber.
 */
class GoogleYoutubeGateway implements YoutubeGateway
{
    private ?YouTubeService $youtube = null;

    public function __construct(private GoogleClient $client) {}

    public function name(): string
    {
        return 'google/apiclient';
    }

    private function service(): YouTubeService
    {
        return $this->youtube ??= new YouTubeService($this->client);
    }

    public function uploadVideo(string $absolutePath, array $snippet, array $status): string
    {
        $video = new Video;
        $videoSnippet = new VideoSnippet;
        $videoSnippet->setTitle($snippet['title']);
        $videoSnippet->setDescription($snippet['description'] ?? '');
        $videoSnippet->setTags($snippet['tags'] ?? []);
        $videoSnippet->setCategoryId((string) ($snippet['categoryId'] ?? '27'));
        $videoSnippet->setDefaultLanguage($snippet['defaultLanguage'] ?? null);
        $videoSnippet->setDefaultAudioLanguage($snippet['defaultAudioLanguage'] ?? null);
        $video->setSnippet($videoSnippet);

        $videoStatus = new VideoStatus;
        $videoStatus->setPrivacyStatus($status['privacyStatus'] ?? 'public');
        if (! empty($status['publishAt'])) {
            $videoStatus->setPublishAt($status['publishAt']); // RFC 3339 UTC
        }
        $videoStatus->setSelfDeclaredMadeForKids((bool) ($status['selfDeclaredMadeForKids'] ?? false));
        $videoStatus->setLicense((string) ($status['license'] ?? 'youtube'));
        $video->setStatus($videoStatus);

        $chunkSize = (int) config('youtube.uploads.chunk_size', 8 * 1024 * 1024);
        $fileSize = (int) filesize($absolutePath);

        if ($fileSize <= 0) {
            throw new RuntimeException("Fichier vidéo vide ou illisible : {$absolutePath}");
        }

        $this->client->setDefer(true);

        try {
            $request = $this->service()->videos->insert('snippet,status', $video);

            $media = new MediaFileUpload($this->client, $request, 'video/*', null, true, $chunkSize);
            $media->setFileSize($fileSize);

            $handle = fopen($absolutePath, 'rb');

            if ($handle === false) {
                throw new RuntimeException("Impossible d'ouvrir la vidéo : {$absolutePath}");
            }

            try {
                $result = false;

                while ($result === false && ! feof($handle)) {
                    $chunk = fread($handle, $chunkSize);

                    if ($chunk === false) {
                        throw new RuntimeException("Erreur de lecture de la vidéo : {$absolutePath}");
                    }

                    $result = $media->nextChunk($chunk);
                }
            } finally {
                fclose($handle);
            }
        } finally {
            $this->client->setDefer(false);
        }

        $videoId = $result instanceof Video ? $result->getId() : null;

        if (! $videoId) {
            throw new RuntimeException("YouTube n'a pas renvoyé d'identifiant de vidéo en réponse de l'upload.");
        }

        return $videoId;
    }

    public function setThumbnail(string $videoId, string $absolutePath): void
    {
        $this->uploadMedia(
            fn () => $this->service()->thumbnails->set($videoId),
            $absolutePath,
            'image/jpeg'
        );
    }

    public function insertCaption(string $videoId, string $absolutePath, string $language, string $name): string
    {
        $captionSnippet = new CaptionSnippet;
        $captionSnippet->setLanguage($language);
        $captionSnippet->setName($name);
        $captionSnippet->setVideoId($videoId);

        $caption = new Caption;
        $caption->setSnippet($captionSnippet);

        $result = $this->uploadMedia(
            fn () => $this->service()->captions->insert('snippet', $caption),
            $absolutePath,
            'application/octet-stream'
        );

        $captionId = $result instanceof Caption ? $result->getId() : null;

        if (! $captionId) {
            throw new RuntimeException('YouTube n\'a pas renvoyé d\'identifiant pour la piste de sous-titres.');
        }

        return $captionId;
    }

    public function addPlaylistItem(string $playlistId, string $videoId): void
    {
        $resourceId = new ResourceId;
        $resourceId->setKind('youtube#video');
        $resourceId->setVideoId($videoId);

        $snippet = new PlaylistItemSnippet;
        $snippet->setPlaylistId($playlistId);
        $snippet->setResourceId($resourceId);

        $item = new PlaylistItem;
        $item->setSnippet($snippet);

        $this->service()->playlistItems->insert('snippet', $item);
    }

    public function postComment(string $videoId, string $text): void
    {
        $commentSnippet = new CommentSnippet;
        $commentSnippet->setTextOriginal($text);

        $comment = new Comment;
        $comment->setSnippet($commentSnippet);

        $threadSnippet = new CommentThreadSnippet;
        $threadSnippet->setVideoId($videoId);
        $threadSnippet->setTopLevelComment($comment);

        $thread = new CommentThread;
        $thread->setSnippet($threadSnippet);

        $this->service()->commentThreads->insert('snippet', $thread);
    }

    /**
     * Snippet publié (videos.list, part=snippet) : titre et description
     * réellement en ligne. Utilisé par l'enrichissement de description
     * (lien vers la vidéo dans l'autre langue, réseaux sociaux) qui ne
     * doit JAMAIS remplacer ce qui est déjà publié — seulement ajouter.
     *
     * @return array{title: string, description: string}
     */
    public function getVideoSnippet(string $videoId): array
    {
        $response = $this->service()->videos->listVideos('snippet', ['id' => $videoId]);

        $item = $response->getItems()[0] ?? null;

        if ($item === null) {
            throw new RuntimeException("Vidéo YouTube introuvable ({$videoId}) pour la lecture du snippet.");
        }

        $snippet = $item->getSnippet();

        return [
            'title' => (string) ($snippet?->getTitle() ?? ''),
            'description' => (string) ($snippet?->getDescription() ?? ''),
        ];
    }

    /**
     * Met à jour la description publiée (videos.update, part=snippet).
     * Le titre est celui renvoyé par getVideoSnippet : conservé à
     * l'identique, jamais réinventé.
     */
    public function updateVideoDescription(string $videoId, string $description, ?string $title = null): void
    {
        $video = new Video;
        $video->setId($videoId);

        $videoSnippet = new VideoSnippet;
        // Le titre lu par l'appelant est réutilisé : sans cela, un second
        // videos.list était émis sans être comptabilisé dans le quota local.
        $videoSnippet->setTitle($title ?? $this->getVideoSnippet($videoId)['title']);
        $videoSnippet->setDescription($description);
        $video->setSnippet($videoSnippet);

        $this->service()->videos->update('snippet', $video);
    }

    /**
     * videos.update(part=status) : corrige privacyStatus / publishAt sans
     * toucher au snippet. Un publishAt dans le passé n'est pas renvoyé : on
     * passe la vidéo en public pour qu'YouTube la publie immédiatement.
     */
    public function updateVideoStatus(string $videoId, string $privacyStatus, ?string $publishAt = null): void
    {
        $video = new Video;
        $video->setId($videoId);

        $status = new VideoStatus;
        $status->setPrivacyStatus($privacyStatus);

        if ($publishAt !== null && $privacyStatus === 'private') {
            $status->setPublishAt($publishAt);
        }

        $video->setStatus($status);

        $this->service()->videos->update('status', $video);
    }

    public function updateVideoSnippet(string $videoId, array $snippet): void
    {
        $video = new Video;
        $video->setId($videoId);

        $videoSnippet = new VideoSnippet;
        $videoSnippet->setTitle((string) ($snippet['title'] ?? ''));
        $videoSnippet->setDescription((string) ($snippet['description'] ?? ''));

        if (! empty($snippet['tags'])) {
            $videoSnippet->setTags(array_values((array) $snippet['tags']));
        }

        if (! empty($snippet['categoryId'])) {
            $videoSnippet->setCategoryId((string) $snippet['categoryId']);
        }

        if (! empty($snippet['defaultLanguage'])) {
            $videoSnippet->setDefaultLanguage((string) $snippet['defaultLanguage']);
        }

        if (! empty($snippet['defaultAudioLanguage'])) {
            $videoSnippet->setDefaultAudioLanguage((string) $snippet['defaultAudioLanguage']);
        }

        $video->setSnippet($videoSnippet);

        // part=snippet uniquement : privacyStatus / publishAt restent intacts.
        $this->service()->videos->update('snippet', $video);
    }

    public function getVideoStatus(string $videoId): array
    {
        $response = $this->service()->videos->listVideos('status,processingDetails', ['id' => $videoId]);

        $item = $response->getItems()[0] ?? null;

        if ($item === null) {
            return [];
        }

        return [
            'privacy_status' => $item->getStatus()?->getPrivacyStatus(),
            'upload_status' => $item->getStatus()?->getUploadStatus(),
            'processing_status' => $item->getProcessingDetails()?->getProcessingStatus(),
        ];
    }

    public function queryVideoAnalytics(string $videoId, string $startDate, string $endDate): array
    {
        $analytics = new YouTubeAnalyticsService($this->client);

        $response = $analytics->reports->query([
            'ids' => 'channel==MINE',
            'startDate' => $startDate,
            'endDate' => $endDate,
            'metrics' => (string) config('youtube.analytics.metrics'),
            'dimensions' => 'day',
            'filters' => 'video=='.$videoId,
            'sort' => 'day',
        ]);

        $headers = collect($response->getColumnHeaders() ?? [])
            ->map(fn ($header) => (string) $header->getName())
            ->all();

        $rows = [];

        foreach ((array) ($response->getRows() ?? []) as $row) {
            $values = is_array($row) ? array_values($row) : [];
            $record = array_combine(
                array_merge(['day'], array_slice($headers, 1)),
                $values
            );

            if (! isset($record['day'])) {
                continue;
            }

            $rows[] = [
                'date' => (string) $record['day'],
                'views' => (int) ($record['views'] ?? 0),
                'likes' => (int) ($record['likes'] ?? 0),
                'comments' => (int) ($record['comments'] ?? 0),
                'subs_gained' => (int) ($record['subscribersGained'] ?? 0),
                'avg_view_duration_seconds' => (int) ($record['averageViewDuration'] ?? 0),
                'avg_view_percentage' => (float) ($record['averageViewPercentage'] ?? 0),
                // Non exposées par l'API (demande Google refusée) :
                'impressions' => null,
                'ctr' => null,
            ];
        }

        return $rows;
    }

    /**
     * Upload d'un média (miniature / sous-titres) via MediaFileUpload.
     * Ces fichiers sont petits : un seul chunk suffit.
     *
     * @return mixed réponse décodée de l'API
     */
    private function uploadMedia(callable $createRequest, string $absolutePath, string $mimeType)
    {
        $fileSize = (int) filesize($absolutePath);

        if ($fileSize <= 0) {
            throw new RuntimeException("Fichier vide ou illisible : {$absolutePath}");
        }

        $chunkSize = 1024 * 512;

        $this->client->setDefer(true);

        try {
            $request = $createRequest();

            $media = new MediaFileUpload($this->client, $request, $mimeType, null, true, $chunkSize);
            $media->setFileSize($fileSize);

            $handle = fopen($absolutePath, 'rb');

            if ($handle === false) {
                throw new RuntimeException("Impossible d'ouvrir le fichier : {$absolutePath}");
            }

            try {
                $result = false;

                while ($result === false && ! feof($handle)) {
                    $result = $media->nextChunk(fread($handle, $chunkSize));
                }
            } finally {
                fclose($handle);
            }
        } finally {
            $this->client->setDefer(false);
        }

        return $result;
    }
}
