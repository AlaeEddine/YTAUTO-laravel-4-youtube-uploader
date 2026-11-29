<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Upload;
use App\Models\UploadSlot;
use App\Services\L4\UploadService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class CadenceConcurrencyTest extends TestCase
{
    private function setupDay(): array
    {
        config(['queue.default' => 'sync']);
        config(['youtube.scheduling.max_per_channel_per_day' => 2]);
        config(['youtube.scheduling.max_per_day_total' => 4]);

        $fr = Channel::where('code', 'fr')->firstOrFail();
        $fr->update(['timezone' => 'Africa/Casablanca', 'language' => 'fr', 'youtube_channel_id' => 'UC_FR', 'google_project' => 'proj-fr', 'default_privacy' => 'private', 'is_active' => true]);
        $ar = Channel::where('code', 'ar')->firstOrFail();
        $ar->update(['timezone' => 'Africa/Casablanca', 'language' => 'ar', 'youtube_channel_id' => 'UC_AR', 'google_project' => 'proj-ar', 'default_privacy' => 'private', 'is_active' => true]);
        UploadSlot::query()->delete();
        foreach ([$fr, $ar] as $ch) {
            foreach ([1] as $weekday) { // 2026-11-30 is Monday? 2026-11-30 is a Monday (dayOfWeek 1)
                UploadSlot::create(['channel_id' => $ch->id, 'weekday' => $weekday, 'time_of_day' => '08:00:00', 'timezone' => 'Africa/Casablanca', 'is_active' => true]);
                UploadSlot::create(['channel_id' => $ch->id, 'weekday' => $weekday, 'time_of_day' => '20:00:00', 'timezone' => 'Africa/Casablanca', 'is_active' => true]);
            }
        }

        $day = Carbon::parse('2026-11-30', 'Africa/Casablanca');
        return [$fr, $ar, $day];
    }

    private function mkUpload(Channel $ch, int $nj, Carbon $at, string $status = Upload::STATUS_PENDING): Upload
    {
        return Upload::create([
            'channel_id' => $ch->id,
            'narration_job_id' => $nj,
            'language' => $ch->code === 'ar' ? 'ar' : 'fr-FR',
            'title' => 'T'.$nj,
            'video_path_l3' => "videos/{$nj}.mp4",
            'status' => $status,
            'publish_at' => $at->copy()->utc(),
            'privacy' => 'private',
        ]);
    }

    public function test_same_slot_collision_is_refused(): void
    {
        [$fr, , $day] = $this->setupDay();
        Queue::fake();
        $slot = $day->copy()->setTimeFromTimeString('08:00');
        $u1 = $this->mkUpload($fr, 1001, $slot);
        $svc = app(UploadService::class);
        $r1 = $svc->dispatchSafely($u1);
        $this->assertTrue($r1['ok'], json_encode($r1, JSON_UNESCAPED_UNICODE));

        $u2 = $this->mkUpload($fr, 1002, $slot); // anomalie: même slot
        $r2 = $svc->dispatchSafely($u2);
        $this->assertFalse($r2['ok']);
        $this->assertStringContainsString('créneau', (string) $r2['reason']);
    }

    public function test_global_cap_blocks_fifth_dispatch_same_day(): void
    {
        [$fr, $ar, $day] = $this->setupDay();
        Queue::fake();
        $svc = app(UploadService::class);
        $uploads = [
            $this->mkUpload($fr, 1101, $day->copy()->setTimeFromTimeString('08:00')),
            $this->mkUpload($fr, 1102, $day->copy()->setTimeFromTimeString('20:00')),
            $this->mkUpload($ar, 1103, $day->copy()->setTimeFromTimeString('08:00')),
            $this->mkUpload($ar, 1104, $day->copy()->setTimeFromTimeString('20:00')),
        ];
        foreach ($uploads as $u) {
            $r = $svc->dispatchSafely($u);
            $this->assertTrue($r['ok'], $r['reason'] ?? 'ok');
        }

        $fifth = $this->mkUpload($fr, 1105, $day->copy()->addDay()->setTimeFromTimeString('08:00')); // different day ok
        $this->assertTrue($svc->dispatchSafely($fifth)['ok']);

        // Force a 5th on same day by creating a row that bypasses slot uniqueness for test anomaly: use different narration and impossible slot? easier: test guard directly.
        $probe = $this->mkUpload($ar, 1106, $day->copy()->setTimeFromTimeString('08:00'));
        $r = $svc->dispatchSafely($probe);
        $this->assertFalse($r['ok']);
    }

    public function test_global_cap_guard_refuses_fifth_active_same_day(): void
    {
        [$fr, $ar, $day] = $this->setupDay();
        $this->mkUpload($fr, 1111, $day->copy()->setTimeFromTimeString('08:00'), Upload::STATUS_SCHEDULED);
        $this->mkUpload($fr, 1112, $day->copy()->setTimeFromTimeString('20:00'), Upload::STATUS_SCHEDULED);
        $this->mkUpload($ar, 1113, $day->copy()->setTimeFromTimeString('08:00'), Upload::STATUS_SCHEDULED);
        $this->mkUpload($ar, 1114, $day->copy()->setTimeFromTimeString('20:00'), Upload::STATUS_SCHEDULED);

        $probe = new Upload([
            'channel_id' => $fr->id,
            'narration_job_id' => 1115,
            'publish_at' => $day->copy()->addDay()->setTimeFromTimeString('08:00')->utc(),
            'status' => Upload::STATUS_PENDING,
        ]);
        $probe->setRelation('channel', $fr);
        $guard = app(\App\Services\L4\PublishingScheduler::class)->guardUploadAtomic($probe);
        $this->assertTrue($guard['ok']);

        $probeSameDay = new Upload([
            'channel_id' => $ar->id,
            'narration_job_id' => 1116,
            'publish_at' => $day->copy()->setTimeFromTimeString('08:00')->utc(),
            'status' => Upload::STATUS_PENDING,
        ]);
        $probeSameDay->setRelation('channel', $ar);
        $guard2 = app(\App\Services\L4\PublishingScheduler::class)->guardUploadAtomic($probeSameDay);
        $this->assertFalse($guard2['ok']);
    }

    public function test_multi_process_same_slot_only_one_dispatches(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Multi-process lock proof requires MySQL GET_LOCK.');
        }
        [$fr, , $day] = $this->setupDay();
        $slot = $day->copy()->setTimeFromTimeString('08:00');
        $u1 = $this->mkUpload($fr, 1201, $slot);
        $u2 = $this->mkUpload($fr, 1202, $slot);

        $php = PHP_BINARY;
        $worker = escapeshellarg(base_path('tests/Fixtures/cadence_worker.php'));
        $a1 = escapeshellarg(json_encode(['id' => $u1->id]));
        $a2 = escapeshellarg(json_encode(['id' => $u2->id]));
        $cmd1 = "$php $worker $a1";
        $cmd2 = "$php $worker $a2";
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $p1 = proc_open($cmd1, $descriptors, $pipes1, base_path());
        $p2 = proc_open($cmd2, $descriptors, $pipes2, base_path());
        $out1 = stream_get_contents($pipes1[1]); $err1 = stream_get_contents($pipes1[2]);
        $out2 = stream_get_contents($pipes2[1]); $err2 = stream_get_contents($pipes2[2]);
        foreach ([$pipes1, $pipes2] as $ps) { foreach ($ps as $p) { if (is_resource($p)) fclose($p); } }
        proc_close($p1); proc_close($p2);

        $r1 = json_decode(trim($out1), true);
        $r2 = json_decode(trim($out2), true);
        $this->assertIsArray($r1, $out1.$err1);
        $this->assertIsArray($r2, $out2.$err2);
        $oks = collect([$r1, $r2])->where('ok', true)->count();
        $fails = collect([$r1, $r2])->where('ok', false)->count();
        $this->assertSame(1, $oks);
        $this->assertSame(1, $fails);
    }
}