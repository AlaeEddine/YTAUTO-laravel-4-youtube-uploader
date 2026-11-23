<?php

namespace Tests\Feature;

use App\Models\AnalyticsSnapshot;
use App\Models\Upload;
use App\Services\L4\AnalyticsSyncService;
use Tests\Support\CreatesL3Tables;
use Tests\TestCase;

/**
 * l4:analytics:sync — snapshots quotidiens par vidéo (upsert).
 */
final class AnalyticsSyncTest extends TestCase
{
    use CreatesL3Tables;

    private Upload $upload;

    protected function setUp(): void
    {
        parent::setUp();

        $channel = $this->connectChannel('fr');

        $this->upload = Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => 33,
            'language' => 'fr',
            'title' => 'Analysée',
            'video_path_l3' => 'videos/a.mp4',
            'status' => Upload::STATUS_PUBLISHED,
            'youtube_video_id' => 'FAKEANALYTICS',
            'published_at' => now()->subDays(3),
        ]);
    }

    public function test_sync_cree_un_snapshot_par_jour(): void
    {
        $this->artisan('l4:analytics:sync')->assertSuccessful();

        $snapshots = AnalyticsSnapshot::where('upload_id', $this->upload->id)
            ->orderBy('captured_on')->get();

        $this->assertGreaterThanOrEqual(3, $snapshots->count(), 'un snapshot par jour depuis la publication');

        foreach ($snapshots as $snapshot) {
            $this->assertGreaterThanOrEqual(0, $snapshot->views);
            $this->assertNull($snapshot->impressions, 'impressions non exposées par l\'API');
            $this->assertNull($snapshot->ctr);
        }
    }

    public function test_rejouer_le_sync_ne_cree_pas_de_doublons(): void
    {
        $this->artisan('l4:analytics:sync')->assertSuccessful();
        $first = AnalyticsSnapshot::where('upload_id', $this->upload->id)->count();

        $this->artisan('l4:analytics:sync')->assertSuccessful();
        $second = AnalyticsSnapshot::where('upload_id', $this->upload->id)->count();

        $this->assertSame($first, $second, 'UNIQUE(upload_id, captured_on) respecté');
    }

    public function test_service_direct_utilisable(): void
    {
        $stats = app(AnalyticsSyncService::class)->sync();

        $this->assertSame(1, $stats['uploads']);
        $this->assertGreaterThanOrEqual(3, $stats['snapshots']);
        $this->assertSame(0, $stats['errors']);
    }

    public function test_les_videos_non_publiees_sont_ignorees(): void
    {
        $this->upload->update(['status' => Upload::STATUS_PENDING]);

        $stats = app(AnalyticsSyncService::class)->sync();

        $this->assertSame(0, $stats['uploads']);
    }
}
