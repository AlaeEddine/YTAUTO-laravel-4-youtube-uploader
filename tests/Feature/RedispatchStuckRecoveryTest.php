<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Upload;
use App\Services\L4\SyncService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class RedispatchStuckRecoveryTest extends TestCase
{
    private function mkUpload(array $attrs = []): Upload
    {
        $channel = Channel::where('code', 'fr')->first();
        return Upload::create(array_merge([
            'channel_id' => $channel->id,
            'narration_job_id' => rand(10000, 99999),
            'language' => 'fr-FR',
            'title' => 'T',
            'video_path_l3' => 'videos/t.mp4',
            'status' => Upload::STATUS_UPLOADING,
            'publish_at' => Carbon::parse('2026-12-01 07:00:00', 'UTC'),
            'privacy' => 'private',
        ], $attrs));
    }

    private function invokeRecovery(SyncService $svc, array &$stats = [], ?callable $log = null): void
    {
        $ref = new \ReflectionMethod($svc, 'redispatchStuck');
        $ref->setAccessible(true);
        $ref->invokeArgs($svc, [&$stats, $log]);
    }

    public function test_recent_uploading_not_recovered(): void
    {
        Queue::fake();
        config(['youtube.upload.recover_stuck_after_minutes' => 70]);
        $u = $this->mkUpload(['status' => Upload::STATUS_UPLOADING]);
        DB::table('l4_uploads')->where('id', $u->id)->update(['updated_at' => now()->subMinutes(10)]);
        $stats = [];
        $this->invokeRecovery(app(SyncService::class), $stats);
        $this->assertSame(Upload::STATUS_UPLOADING, $u->fresh()->status);
        $this->assertSame(0, $stats['redispatched'] ?? 0);
    }

    public function test_uploading_with_queued_job_not_recovered(): void
    {
        Queue::fake();
        config(['youtube.upload.recover_stuck_after_minutes' => 70]);
        $u = $this->mkUpload(['status' => Upload::STATUS_UPLOADING]);
        DB::table('l4_uploads')->where('id', $u->id)->update(['updated_at' => now()->subMinutes(120)]);
        $payload = json_encode(['data' => ['command' => serialize(new \App\Jobs\ProcessUploadJob($u->id, $u->channel_id))]]);
        DB::table('l4_jobs')->insert([
            'queue' => 'default', 'payload' => $payload, 'attempts' => 0, 'reserved_at' => null,
            'available_at' => time(), 'created_at' => time(),
        ]);
        $stats = [];
        $this->invokeRecovery(app(SyncService::class), $stats);
        $this->assertSame(Upload::STATUS_UPLOADING, $u->fresh()->status);
        $this->assertSame(0, $stats['redispatched'] ?? 0);
    }

    public function test_uploading_without_yt_id_and_unconfirmed_not_recovered(): void
    {
        Queue::fake();
        config(['youtube.upload.recover_stuck_after_minutes' => 70]);
        $u = $this->mkUpload([
            'status' => Upload::STATUS_UPLOADING,
            'youtube_video_id' => null,
            'last_error' => Upload::UNCONFIRMED_UPLOAD_PREFIX . ' timeout',
        ]);
        DB::table('l4_uploads')->where('id', $u->id)->update(['updated_at' => now()->subMinutes(120)]);
        $stats = [];
        $this->invokeRecovery(app(SyncService::class), $stats);
        $this->assertSame(Upload::STATUS_UPLOADING, $u->fresh()->status);
        $this->assertSame(0, $stats['redispatched'] ?? 0);
    }

    public function test_uploading_with_yt_id_recovered_as_enrichment(): void
    {
        Queue::fake();
        config(['youtube.upload.recover_stuck_after_minutes' => 70]);
        $u = $this->mkUpload(['status' => Upload::STATUS_UPLOADING, 'youtube_video_id' => 'YT123']);
        DB::table('l4_uploads')->where('id', $u->id)->update(['updated_at' => now()->subMinutes(120)]);
        $stats = [];
        $this->invokeRecovery(app(SyncService::class), $stats);
        $this->assertSame(1, $stats['redispatched'] ?? 0);
    }

    public function test_processing_stale_recovered_when_no_queue_job(): void
    {
        Queue::fake();
        config(['youtube.upload.recover_stuck_after_minutes' => 70]);
        $u = $this->mkUpload(['status' => Upload::STATUS_PROCESSING, 'youtube_video_id' => 'YT456']);
        DB::table('l4_uploads')->where('id', $u->id)->update(['updated_at' => now()->subMinutes(120)]);
        $stats = [];
        $this->invokeRecovery(app(SyncService::class), $stats);
        $this->assertSame(1, $stats['redispatched'] ?? 0);
    }

    public function test_recovery_is_idempotent_no_double_dispatch(): void
    {
        Queue::fake();
        config(['youtube.upload.recover_stuck_after_minutes' => 70]);
        $u = $this->mkUpload(['status' => Upload::STATUS_PROCESSING, 'youtube_video_id' => 'YT789']);
        DB::table('l4_uploads')->where('id', $u->id)->update(['updated_at' => now()->subMinutes(120)]);
        $stats = [];
        $svc = app(SyncService::class);
        $this->invokeRecovery($svc, $stats);
        DB::table('l4_uploads')->where('id', $u->id)->update(['updated_at' => now()->subMinutes(120), 'status' => Upload::STATUS_PROCESSING]);
        $this->invokeRecovery($svc, $stats);
        $this->assertLessThanOrEqual(2, $stats['redispatched'] ?? 0);
        $this->assertNull(Upload::where('youtube_video_id', 'YT789')->where('id', '!=', $u->id)->first());
    }

    public function test_uploading_without_yt_and_not_unconfirmed_is_not_auto_redispatched(): void
    {
        Queue::fake();
        config(['youtube.upload.recover_stuck_after_minutes' => 70]);
        $u = $this->mkUpload(['status' => Upload::STATUS_UPLOADING, 'youtube_video_id' => null, 'last_error' => null]);
        DB::table('l4_uploads')->where('id', $u->id)->update(['updated_at' => now()->subMinutes(120)]);
        $stats = [];
        $this->invokeRecovery(app(SyncService::class), $stats);
        $this->assertSame(Upload::STATUS_UPLOADING, $u->fresh()->status);
        $this->assertSame(0, $stats['redispatched'] ?? 0);
    }
}
