<?php

namespace App\Console\Commands;

use App\Models\Upload;
use App\Services\L4\PublishingScheduler;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ReconcileSkippedCadenceCommand extends Command
{
    protected $signature = 'l4:reconcile-skipped-cadence
        {--ids=36,37,38,39 : IDs L4 uploads à réconcilier (CSV)}
        {--apply : INTERDIT sans validation humaine explicite; refuse par défaut}
        {--confirm= : Doit valoir RECONCILE_36_39 pour toute tentative apply}
        {--json : Sortie JSON}';

    protected $description = 'Dry-run read-only: recalculer les prochains slots légaux pour uploads skipped sans YouTube ID. Aucune écriture par défaut.';

    public function handle(PublishingScheduler $scheduler): int
    {
        $ids = collect(explode(',', (string) $this->option('ids')))
            ->map(fn ($v) => (int) trim($v))->filter(fn ($v) => $v > 0)->unique()->values()->all();
        $tz = (string) config('youtube.scheduling.timezone', 'Africa/Casablanca');
        $rows = Upload::query()->with('channel')->whereIn('id', $ids)->orderBy('id')->get()->keyBy('id');

        $missing = array_values(array_diff($ids, $rows->keys()->all()));
        $report = [
            'mode' => $this->option('apply') ? 'apply_requested' : 'dry_run',
            'generated_at' => now()->toIso8601String(),
            'timezone' => $tz,
            'ids' => $ids,
            'missing' => $missing,
            'entries' => [],
            'blocked' => false,
            'block_reason' => null,
        ];

        // Build simulated occupancy from current active uploads excluding targets that are skipped/no YT.
        $activeStatuses = [Upload::STATUS_PENDING, Upload::STATUS_UPLOADING, Upload::STATUS_PROCESSING, Upload::STATUS_SCHEDULED, Upload::STATUS_PUBLISHED];
        $sim = Upload::query()->with('channel')
            ->whereIn('status', $activeStatuses)
            ->get()
            ->map(fn ($u) => [
                'id' => $u->id,
                'channel_id' => $u->channel_id,
                'channel' => $u->channel?->code,
                'publish_at_utc' => $u->publish_at?->copy()->utc()->format('Y-m-d H:i:s'),
                'status' => $u->status,
                'youtube_video_id' => $u->youtube_video_id,
            ])->all();

        $isActiveInSim = function (int $channelId, Carbon $slotUtc) use (&$sim): bool {
            $key = $slotUtc->copy()->utc()->format('Y-m-d H:i:s');
            foreach ($sim as $r) {
                if ((int)$r['channel_id'] === $channelId && $r['publish_at_utc'] === $key) return true;
            }
            return false;
        };
        $countChannelDay = function (int $channelId, Carbon $day) use (&$sim, $tz): int {
            $start = $day->copy()->timezone($tz)->startOfDay()->utc();
            $end = $day->copy()->timezone($tz)->endOfDay()->utc();
            $c=0;
            foreach ($sim as $r) {
                if ((int)$r['channel_id'] !== $channelId || !$r['publish_at_utc']) continue;
                $p = Carbon::parse($r['publish_at_utc'], 'UTC');
                if ($p->betweenIncluded($start,$end)) $c++;
            }
            return $c;
        };
        $countGlobalDay = function (Carbon $day) use (&$sim, $tz): int {
            $start = $day->copy()->timezone($tz)->startOfDay()->utc();
            $end = $day->copy()->timezone($tz)->endOfDay()->utc();
            $c=0;
            foreach ($sim as $r) {
                if (!$r['publish_at_utc']) continue;
                $p = Carbon::parse($r['publish_at_utc'], 'UTC');
                if ($p->betweenIncluded($start,$end)) $c++;
            }
            return $c;
        };

        foreach ($ids as $id) {
            $u = $rows[$id] ?? null;
            if (! $u) {
                $report['entries'][] = ['id'=>$id,'blocked'=>true,'reason'=>'upload introuvable'];
                continue;
            }
            $entry = [
                'id' => $u->id,
                'channel' => $u->channel?->code,
                'channel_id' => $u->channel_id,
                'narration_job_id' => $u->narration_job_id,
                'status' => $u->status,
                'current_publish_at_utc' => $u->publish_at?->copy()->utc()->format('Y-m-d H:i:s'),
                'current_publish_at_local' => $u->publish_at?->copy()->timezone($tz)->format('Y-m-d H:i:s'),
                'youtube_video_id' => $u->youtube_video_id,
                'last_error' => $u->last_error,
                'blocked' => false,
                'reason' => null,
                'proposed_publish_at_utc' => null,
                'proposed_publish_at_local' => null,
                'capacity' => [],
            ];

            if ($u->youtube_video_id) { $entry['blocked']=true; $entry['reason']='youtube_video_id présent - ne pas toucher'; $report['entries'][]=$entry; continue; }
            if ($u->status !== Upload::STATUS_SKIPPED) { $entry['blocked']=true; $entry['reason']='statut non skipped'; $report['entries'][]=$entry; continue; }
            if (! $u->channel) { $entry['blocked']=true; $entry['reason']='channel manquant'; $report['entries'][]=$entry; continue; }

            $found = null;
            $cursor = Carbon::now($tz)->startOfDay();
            // Start from day after current slot or today; be safe.
            for ($d=0; $d<30 && !$found; $d++) {
                $day = $cursor->copy()->addDays($d);
                foreach (\App\Services\L4\PublishingScheduler::officialSlots() as $slot) {
                    $slotLocal = Carbon::parse($day->format('Y-m-d').' '.$slot, $tz);
                    $slotUtc = $slotLocal->copy()->utc();
                    $taken = $isActiveInSim((int)$u->channel_id, $slotUtc);
                    $cCount = $countChannelDay((int)$u->channel_id, $day);
                    $gCount = $countGlobalDay($day);
                    $ok = !$taken && $cCount < 2 && $gCount < 4;
                    $entry['capacity'][] = ['day'=>$day->toDateString(),'slot'=>$slot,'utc'=>$slotUtc->format('Y-m-d H:i:s'),'channel_active'=>$cCount,'global_active'=>$gCount,'slot_taken'=>$taken,'ok'=>$ok];
                    if ($ok) { $found = $slotUtc; break; }
                }
            }
            if (! $found) {
                $entry['blocked']=true; $entry['reason']='aucun slot légal trouvé dans les 30 jours';
            } else {
                $entry['proposed_publish_at_utc'] = $found->format('Y-m-d H:i:s');
                $entry['proposed_publish_at_local'] = $found->copy()->timezone($tz)->format('Y-m-d H:i:s');
                $entry['reason'] = 'proposition dry-run basée sur état DB courant; aucune écriture effectuée';
                // Simulate assignment for subsequent IDs
                $sim[] = ['id'=>$u->id,'channel_id'=>$u->channel_id,'channel'=>$u->channel?->code,'publish_at_utc'=>$found->format('Y-m-d H:i:s'),'status'=>'simulated_pending','youtube_video_id'=>null];
            }
            $report['entries'][] = $entry;
        }

        if ($this->option('apply')) {
            $report['blocked'] = true;
            $report['block_reason'] = 'APPLY BLOQUÉ: réconciliation réelle interdite sans validation humaine explicite. Aucune écriture effectuée.';
            if (! $this->option('json')) { $this->error($report['block_reason']); }
        }

        if ($this->option('json')) {
            $flags = JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE;
            $json = json_encode($report, $flags);
            // Ne jamais laisser une sortie JSON silencieusement vide si une
            // valeur DB contient des octets UTF-8 invalides.
            $this->line($json === false
                ? json_encode(['error'=>'json_encode failed', 'json_last_error'=>json_last_error_msg()], $flags)
                : $json);
        } else {
            $this->info('L4 reconcile-skipped-cadence DRY-RUN (aucune écriture)');
            foreach ($report['entries'] as $e) {
                $this->line(sprintf('#%s %s nj=%s status=%s yt=%s current=%s => %s (%s)',
                    $e['id'], $e['channel'] ?? '?', $e['narration_job_id'] ?? '?', $e['status'] ?? '?', $e['youtube_video_id'] ?? 'null',
                    $e['current_publish_at_local'] ?? $e['current_publish_at_utc'] ?? 'null',
                    $e['proposed_publish_at_local'] ?? 'BLOCKED',
                    $e['reason'] ?? ''
                ));
            }
            if ($report['blocked']) $this->error($report['block_reason']);
        }

        // Never write. Even if apply requested, we blocked above.
        return $report['blocked'] ? self::FAILURE : self::SUCCESS;
    }
}
