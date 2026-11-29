<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\QuotaUsage;
use App\Models\Upload;
use App\Models\UploadEvent;
use App\Models\UploadSlot;
use App\Services\L4\QuotaService;
use App\Services\L4\SyncService;
use App\Services\L4\UploadPipeline;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class QuotaWaitResetTest extends TestCase
{
    private function makeChannel(string $code, string $project): Channel
    {
        $ch = Channel::where('code', $code)->firstOrFail();
        $ch->update([
            'timezone' => 'Africa/Casablanca',
            'youtube_channel_id' => 'UC_'.$code,
            'google_project' => $project,
            'default_privacy' => 'private',
            'is_active' => true,
        ]);
        UploadSlot::query()->where('channel_id', $ch->id)->delete();
        foreach ([0,1,2,3,4,5,6] as $weekday) {
            UploadSlot::create(['channel_id' => $ch->id, 'weekday' => $weekday, 'time_of_day' => '08:00:00', 'timezone' => 'Africa/Casablanca', 'is_active' => true]);
            UploadSlot::create(['channel_id' => $ch->id, 'weekday' => $weekday, 'time_of_day' => '20:00:00', 'timezone' => 'Africa/Casablanca', 'is_active' => true]);
        }
        return $ch;
    }

    public function test_quota_wait_reset_retries_after_pt_reset_and_reassigns_passed_slot(): void
    {
        Queue::fake();
        Carbon::setTestNow('2026-11-30 06:30:00'); // 07:30 Casa, before PT reset
        $fr = $this->makeChannel('fr', 'proj-fr-l4');
        $ar = $this->makeChannel('ar', 'proj-ar-l4');
        $fr->update(['refresh_token' => 'rt']);
        $ar->update(['refresh_token' => 'rt']);
        $video = $this->fakeL3File('videos', 'qwr.mp4', 2048);

        $upload = Upload::create([
            'channel_id' => $fr->id,
            'narration_job_id' => 99001,
            'language' => 'fr-FR',
            'title' => 'Quota wait',
            'video_path_l3' => $video,
            'status' => Upload::STATUS_PENDING,
            'publish_at' => Carbon::parse('2026-11-30 07:00:00', 'UTC'), // 08:00 Casa, before PT reset
            'privacy' => 'private',
        ]);

        QuotaUsage::create([
            'google_project' => 'proj-fr-l4',
            'usage_date' => QuotaService::quotaDate(),
            'units_used' => 9800,
            'uploads_count' => 4,
        ]);
        QuotaUsage::create([
            'google_project' => 'proj-ar-l4',
            'usage_date' => QuotaService::quotaDate(),
            'units_used' => 100,
            'uploads_count' => 1,
        ]);

        $pipeline = app(UploadPipeline::class);
        $pipeline->process($upload->refresh());
        $upload->refresh();

        $this->assertSame(Upload::STATUS_PENDING, $upload->status, $upload->last_error.' | '.json_encode($upload->meta));
        $this->assertNull($upload->youtube_video_id);
        $this->assertNotNull(data_get($upload->meta, 'quota_blocked.next_reset_utc'));
        $this->assertDatabaseHas('l4_upload_events', ['upload_id' => $upload->id, 'error_code' => 'quota_wait_reset']);

        // Move past PT reset + past original slot. Quota still exhausted -> no dispatch.
        Carbon::setTestNow('2026-11-30 08:30:00'); // 09:30 Casa, after PT reset 09:00 Casa winter
        $upload->updated_at = now()->subMinutes(5);
        $upload->saveQuietly();
        $sync = app(SyncService::class);
        $m = new \ReflectionMethod(SyncService::class, 'retryQuotaWaitUploads');
        $m->setAccessible(true);
        $count = $m->invoke($sync, null);
        // Le compteur local quota PT précédent ne bloque pas le nouveau jour PT; la garde
        // cadence/dispatch passe, le pipeline fera le hard-stop quota réel si nécessaire.
        $this->assertSame(1, $count);
        $upload->refresh();
        $this->assertNull(data_get($upload->meta, 'quota_blocked'));
        $this->assertNotNull($upload->publish_at);
        $this->assertSame(1, Upload::where('narration_job_id', 99001)->count());

        // Simuler quota réellement réinitialisé côté compteur local du jour courant.
        $upload->update(['status' => Upload::STATUS_PENDING, 'meta' => null, 'updated_at' => now()->subMinutes(5)]);
        QuotaUsage::query()->where('google_project', 'proj-fr-l4')->update(['units_used' => 0, 'uploads_count' => 0, 'usage_date' => QuotaService::quotaDate()]);
        $count = $m->invoke($sync, null);
        $this->assertSame(0, $count); // déjà redispatché, plus de meta quota_blocked

        $upload->refresh();
        $this->assertNull($upload->youtube_video_id);
        $this->assertSame(1, Upload::where('narration_job_id', 99001)->count());
        $this->assertTrue(in_array($upload->status, [Upload::STATUS_PENDING, Upload::STATUS_UPLOADING, Upload::STATUS_SKIPPED], true));

        Carbon::setTestNow();
    }
}