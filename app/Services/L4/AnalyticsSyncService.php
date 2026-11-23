<?php

namespace App\Services\L4;

use App\Models\AnalyticsSnapshot;
use App\Models\Upload;
use App\Services\L4\Google\YoutubeGatewayFactory;
use App\Services\L4\Support\SecretScrubber;
use Illuminate\Support\Carbon;

/**
 * Synchronisation des statistiques YouTube Analytics (l4:analytics:sync,
 * planifié chaque jour à 09:00 Africa/Casablanca).
 *
 * Un snapshot PAR JOUR et PAR VIDÉO (upsert sur UNIQUE(upload_id,
 * captured_on)). Fenêtre limitée à 89 jours (contrainte de l'API).
 */
class AnalyticsSyncService
{
    public function __construct(private YoutubeGatewayFactory $gateways) {}

    /**
     * @param  callable|null  $log  fn(string $message)
     * @return array{uploads: int, snapshots: int, errors: int}
     */
    public function sync(?callable $log = null, int $windowDays = 89): array
    {
        $stats = ['uploads' => 0, 'snapshots' => 0, 'errors' => 0];

        $now = Carbon::now();

        $uploads = Upload::query()
            ->whereNotNull('youtube_video_id')
            ->whereNotNull('published_at')
            ->where(function ($query) use ($now) {
                $query->where('status', Upload::STATUS_PUBLISHED)
                    ->orWhere(function ($inner) use ($now) {
                        $inner->where('status', Upload::STATUS_SCHEDULED)
                            ->where('publish_at', '<=', $now);
                    });
            })
            ->orderBy('id')
            ->get();

        foreach ($uploads as $upload) {
            $channel = $upload->channel;

            $startDate = $upload->published_at->copy()
                ->subDay()
                ->max($now->copy()->subDays($windowDays))
                ->toDateString();
            $endDate = $now->toDateString();

            if ($startDate > $endDate) {
                continue;
            }

            try {
                $gateway = $this->gateways->for($channel);
                $rows = $gateway->queryVideoAnalytics($upload->youtube_video_id, $startDate, $endDate);
            } catch (\Throwable $e) {
                $stats['errors']++;
                $log && $log(sprintf(
                    'Upload #%d (%s) : échec Analytics — %s',
                    $upload->id, $upload->title, SecretScrubber::clean($e->getMessage())
                ));

                continue;
            }

            foreach ($rows as $row) {
                AnalyticsSnapshot::updateOrCreate(
                    [
                        'upload_id' => $upload->id,
                        'captured_on' => $row['date'],
                    ],
                    [
                        'views' => (int) $row['views'],
                        'impressions' => $row['impressions'] ?? null,
                        'ctr' => $row['ctr'] ?? null,
                        'avg_view_duration_seconds' => (int) $row['avg_view_duration_seconds'],
                        'likes' => (int) $row['likes'],
                        'comments' => (int) $row['comments'],
                        'subs_gained' => (int) $row['subs_gained'],
                    ]
                );

                $stats['snapshots']++;
            }

            $stats['uploads']++;
        }

        return $stats;
    }
}
