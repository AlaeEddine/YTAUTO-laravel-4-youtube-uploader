<?php

namespace App\Services\L4\Google;

use App\Models\Channel;
use Illuminate\Support\Carbon;

/**
 * Passerelle YouTube SIMULÉE (YOUTUBE_GATEWAY=fake).
 *
 * Permet d'exécuter tout le pipeline à blanc — sans appeler l'API Google,
 * sans consommer de quota, sans rien publier — pour valider
 * l'installation, la mécanique de queue et les statuts. Également
 * utilisée par la suite de tests automatisés.
 *
 * NE JAMAIS la laisser active en production (YOUTUBE_GATEWAY=google).
 */
class FakeYoutubeGateway implements YoutubeGateway
{
    /** Journal des appels (pour tests). @var array<int, array{action: string, args: array}> */
    public static array $calls = [];

    /** Actions à faire échouer : ['upload' => Throwable, ...] (pour tests). */
    public static array $failActions = [];

    public function __construct(private ?Channel $channel = null) {}

    /** Description/titre "publiés" par les uploads simulés (pour tests). @var array<string, array{title: string, description: string}> */
    public static array $snippets = [];

    public static function reset(): void
    {
        self::$calls = [];
        self::$failActions = [];
        self::$snippets = [];
    }

    private function guard(string $action): void
    {
        self::$calls[] = ['action' => $action, 'args' => func_get_args()];

        if (isset(self::$failActions[$action])) {
            throw self::$failActions[$action];
        }
    }

    public function name(): string
    {
        return 'simulation locale (fake)';
    }

    public function uploadVideo(string $absolutePath, array $snippet, array $status): string
    {
        $this->guard('upload', $absolutePath, $snippet, $status);

        $videoId = 'FAKE'.strtoupper(bin2hex(random_bytes(6)));

        self::$snippets[$videoId] = [
            'title' => (string) ($snippet['title'] ?? ''),
            'description' => (string) ($snippet['description'] ?? ''),
        ];

        return $videoId;
    }

    public function setThumbnail(string $videoId, string $absolutePath): void
    {
        $this->guard('thumbnail', $videoId, $absolutePath);
    }

    public function insertCaption(string $videoId, string $absolutePath, string $language, string $name): string
    {
        $this->guard('caption', $videoId, $absolutePath, $language, $name);

        return 'FAKECAP'.strtoupper(bin2hex(random_bytes(4)));
    }

    public function addPlaylistItem(string $playlistId, string $videoId): void
    {
        $this->guard('playlist', $playlistId, $videoId);
    }

    public function postComment(string $videoId, string $text): void
    {
        $this->guard('comment', $videoId, $text);
    }

    public function getVideoSnippet(string $videoId): array
    {
        $this->guard('snippet', $videoId);

        return self::$snippets[$videoId] ?? ['title' => '', 'description' => ''];
    }

    public function updateVideoDescription(string $videoId, string $description, ?string $title = null): void
    {
        $this->guard('update_description', $videoId, $description, $title);

        $current = self::$snippets[$videoId] ?? ['title' => '', 'description' => ''];
        self::$snippets[$videoId] = ['title' => $title ?? $current['title'], 'description' => $description];
    }

    public function updateVideoStatus(string $videoId, string $privacyStatus, ?string $publishAt = null): void
    {
        $this->guard('update_status', $videoId, $privacyStatus, $publishAt);
    }

    public function updateVideoSnippet(string $videoId, array $snippet): void
    {
        $this->guard('update_snippet', $videoId, $snippet);

        self::$snippets[$videoId] = [
            'title' => (string) ($snippet['title'] ?? ''),
            'description' => (string) ($snippet['description'] ?? ''),
        ];
    }

    public function getVideoStatus(string $videoId): array
    {
        return [
            'privacy_status' => 'private',
            'upload_status' => 'processed',
            'processing_status' => 'processed',
        ];
    }

    public function queryVideoAnalytics(string $videoId, string $startDate, string $endDate): array
    {
        $rows = [];

        $current = Carbon::parse($startDate);

        do {
            $seed = crc32($videoId.$current->toDateString());
            $views = abs($seed) % 800 + 20;

            $rows[] = [
                'date' => $current->toDateString(),
                'views' => $views,
                'likes' => intdiv($views, 12),
                'comments' => intdiv($views, 90),
                'subs_gained' => intdiv($views, 150),
                'avg_view_duration_seconds' => 45 + (abs($seed) % 180),
                'avg_view_percentage' => (float) (30 + (abs($seed) % 40)),
                'impressions' => null,
                'ctr' => null,
            ];

            $current->addDay();
        } while ($current->toDateString() <= $endDate);

        return $rows;
    }

    /** Nombre d'appels enregistrés pour une action (tests). */
    public static function count(string $action): int
    {
        return collect(self::$calls)->where('action', $action)->count();
    }
}
