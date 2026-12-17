<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Upload;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ReconcileSkippedCadenceDryRunTest extends TestCase
{
    private function seedScenario(): void
    {
        $fr = Channel::updateOrCreate(['code'=>'fr'], [
            'name'=>'FR','youtube_channel_id'=>'UC_FR','language'=>'fr',
            'timezone'=>'Africa/Casablanca','default_privacy'=>'private',
            'is_active'=>true,'google_project'=>'proj-fr',
        ]);
        $ar = Channel::updateOrCreate(['code'=>'ar'], [
            'name'=>'AR','youtube_channel_id'=>'UC_AR','language'=>'ar',
            'timezone'=>'Africa/Casablanca','default_privacy'=>'private',
            'is_active'=>true,'google_project'=>'proj-ar',
        ]);

        // Cibles #36-#39 : skipped, sans youtube_video_id.
        $targets = [
            ['id'=>36,'channel_id'=>$fr->id,'nj'=>59,'publish_at'=>'2026-11-30 20:00:00'],
            ['id'=>37,'channel_id'=>$ar->id,'nj'=>60,'publish_at'=>'2026-11-30 20:00:00'],
            ['id'=>38,'channel_id'=>$ar->id,'nj'=>61,'publish_at'=>'2026-12-01 08:00:00'],
            ['id'=>39,'channel_id'=>$fr->id,'nj'=>62,'publish_at'=>'2026-12-01 08:00:00'],
        ];
        foreach ($targets as $t) {
            Upload::insert([
                'id'=>$t['id'],'channel_id'=>$t['channel_id'],'narration_job_id'=>$t['nj'],
                'language'=>$t['channel_id'] === $fr->id ? 'fr-FR' : 'ar',
                'title'=>'T'.$t['nj'],'video_path_l3'=>'videos/'.$t['nj'].'.mp4',
                'status'=>Upload::STATUS_SKIPPED,'publish_at'=>$t['publish_at'],
                'privacy'=>'private','last_error'=>'skipped pour test',
                'created_at'=>now(),'updated_at'=>now(),
            ]);
        }

        // Occupation active : #40-#43 puis #44/#45, comme dans le diagnostic
        // réel, sans toucher aux lignes cibles.
        $active = [
            ['id'=>40,'channel_id'=>$fr->id,'nj'=>63,'publish_at'=>'2026-11-30 08:00:00','yt'=>'YT40'],
            ['id'=>41,'channel_id'=>$fr->id,'nj'=>64,'publish_at'=>'2026-11-30 20:00:00','yt'=>'YT41'],
            ['id'=>42,'channel_id'=>$ar->id,'nj'=>65,'publish_at'=>'2026-11-30 08:00:00','yt'=>'YT42'],
            ['id'=>43,'channel_id'=>$ar->id,'nj'=>66,'publish_at'=>'2026-11-30 20:00:00','yt'=>'YT43'],
            ['id'=>44,'channel_id'=>$fr->id,'nj'=>67,'publish_at'=>'2026-12-01 07:00:00','yt'=>'YT44'],
            ['id'=>45,'channel_id'=>$ar->id,'nj'=>68,'publish_at'=>'2026-12-01 07:00:00','yt'=>'YT45'],
        ];
        foreach ($active as $a) {
            Upload::insert([
                'id'=>$a['id'],'channel_id'=>$a['channel_id'],'narration_job_id'=>$a['nj'],
                'language'=>$a['channel_id'] === $fr->id ? 'fr-FR' : 'ar',
                'title'=>'T'.$a['nj'],'video_path_l3'=>'videos/'.$a['nj'].'.mp4',
                'status'=>Upload::STATUS_SCHEDULED,'publish_at'=>$a['publish_at'],
                'privacy'=>'private','youtube_video_id'=>$a['yt'],
                'created_at'=>now(),'updated_at'=>now(),
            ]);
        }
    }

    /** @return array<string,mixed> */
    private function snapshot(): array
    {
        return DB::table('l4_uploads')
            ->orderBy('id')
            ->get()
            ->map(fn ($r) => (array) $r)
            ->all();
    }

    /** @return array<string,mixed> */
    private function runDryRun(): array
    {
        Artisan::call('l4:reconcile-skipped-cadence', ['--json'=>true]);
        $decoded = json_decode(trim(Artisan::output()), true);
        $this->assertIsArray($decoded, Artisan::output());
        return $decoded;
    }

    public function test_dry_run_is_read_only_deterministic_and_timezone_correct(): void
    {
        $this->seedScenario();
        $before = $this->snapshot();

        $first = $this->runDryRun();
        $second = $this->runDryRun();

        $this->assertSame('dry_run', $first['mode']);
        $this->assertSame('Africa/Casablanca', $first['timezone']);
        $this->assertFalse($first['blocked']);
        $this->assertSame($first['entries'], $second['entries'], 'Dry-run must be deterministic');
        $this->assertCount(4, $first['entries']);

        foreach ($first['entries'] as $entry) {
            $this->assertFalse($entry['blocked'], json_encode($entry));
            $this->assertNotNull($entry['proposed_publish_at_utc'], json_encode($entry));
            $local = Carbon::parse($entry['proposed_publish_at_local'], 'Africa/Casablanca');
            $utc = Carbon::parse($entry['proposed_publish_at_utc'], 'UTC');
            $this->assertContains($local->format('H:i'), \App\Services\L4\PublishingScheduler::officialSlots());
            $this->assertSame($local->copy()->utc()->toDateTimeString(), $utc->toDateTimeString());
            foreach ($entry['capacity'] as $cap) {
                $this->assertLessThan(2, $cap['channel_active']);
                $this->assertLessThan(4, $cap['global_active']);
                if ($cap['ok']) {
                    $this->assertFalse($cap['slot_taken']);
                }
            }
        }

        $this->assertSame($before, $this->snapshot(), 'Dry-run must not mutate any upload row');
    }

    public function test_apply_is_blocked_even_with_confirm_and_never_writes(): void
    {
        $this->seedScenario();
        $before = $this->snapshot();

        $exit = Artisan::call('l4:reconcile-skipped-cadence', [
            '--ids'=>'36,37,38,39','--apply'=>true,'--confirm'=>'RECONCILE_36_39','--json'=>true,
        ]);

        $this->assertSame(1, $exit);
        $report = json_decode(trim(Artisan::output()), true);
        $this->assertIsArray($report);
        $this->assertSame('apply_requested', $report['mode']);
        $this->assertTrue($report['blocked']);
        $this->assertStringContainsString('APPLY BLOQU', (string) $report['block_reason']);
        $this->assertSame($before, $this->snapshot(), 'Apply attempt must not mutate any upload row');
    }
}
