<?php

namespace App\Console\Commands;

use App\Models\Channel;
use App\Models\QuotaUsage;
use App\Services\L4\QuotaService;
use Illuminate\Console\Command;

/**
 * l4:quota — état du quota YouTube du jour par projet Google, plus
 * l'historique des derniers jours.
 */
class QuotaCommand extends Command
{
    protected $signature = 'l4:quota {--days=7 : Historique en jours}';

    protected $description = 'Afficher la consommation du quota YouTube Data API (unités, uploads, capacité restante)';

    public function handle(QuotaService $quota): int
    {
        $channels = Channel::query()->orderBy('code')->get();

        if ($channels->isEmpty()) {
            $this->components->warn('Aucune chaîne configurée.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line(' Comptage au fuseau du reset Google : America/Los_Angeles (minuit PT).');
        $this->newLine();

        foreach ($channels as $channel) {
            $summary = $quota->summary($channel->google_project);

            $this->components->twoColumnDetail(
                "<fg=cyan;options=bold>{$channel->label}</>",
                "projet {$channel->google_project}"
            );

            $this->table(
                ['Jour ('.$summary['date'].')', 'Unités', 'Uploads', 'Vidéos encore possibles'],
                [[
                    sprintf('%s / %s unités (%s %%)', number_format($summary['units_used'], 0, ',', ' '),
                        number_format($summary['daily_units'], 0, ',', ' '), str_replace('.', ',', (string) $summary['units_percent'])),
                    sprintf('%d / %d', $summary['uploads_count'], $summary['max_uploads']),
                    (string) $summary['videos_possible'],
                    sprintf(
                        'pool 10 000 unités : %d/vidéo (miniature %d + sous-titres %d + playlist %d + commentaire %d) ; videos.insert : %d appel, bucket dédié',
                        $summary['cost_per_video'],
                        QuotaService::COST_THUMBNAIL,
                        QuotaService::COST_CAPTION,
                        QuotaService::COST_PLAYLIST,
                        QuotaService::COST_COMMENT,
                        QuotaService::COST_UPLOAD
                    ),
                ]]
            );
        }

        $days = max(1, min(90, (int) $this->option('days')));

        $history = QuotaUsage::query()
            ->whereIn('google_project', $channels->pluck('google_project'))
            ->where('usage_date', '>=', now()->timezone('America/Los_Angeles')->subDays($days)->toDateString())
            ->orderByDesc('usage_date')
            ->get()
            ->map(fn (QuotaUsage $usage) => [
                $usage->usage_date->format('d/m/Y'),
                $usage->google_project,
                number_format($usage->units_used, 0, ',', ' '),
                (string) $usage->uploads_count,
                (string) min(
                    max(0, QuotaService::maxUploads() - (int) $usage->uploads_count),
                    (int) floor(max(0, QuotaService::DAILY_UNITS - $usage->units_used) / QuotaService::COST_PER_VIDEO)
                ),
            ])
            ->all();

        if ($history !== []) {
            $this->newLine();
            $this->components->twoColumnDetail("Historique ({$days} derniers jours)", '');
            $this->table(['Jour', 'Projet', 'Unités', 'Uploads', 'Vidéos restantes'], $history);
        }

        return self::SUCCESS;
    }
}
