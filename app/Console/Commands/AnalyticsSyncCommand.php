<?php

namespace App\Console\Commands;

use App\Services\L4\AnalyticsSyncService;
use Illuminate\Console\Command;

/**
 * l4:analytics:sync — snapshots quotidiens YouTube Analytics par vidéo
 * (planifié chaque jour à 09:00 Africa/Casablanca).
 */
class AnalyticsSyncCommand extends Command
{
    protected $signature = 'l4:analytics:sync {--days=89 : Fenêtre maximale de jours (limite API : 90)}';

    protected $description = 'Synchroniser les statistiques YouTube Analytics (vues, likes, commentaires, abonnés, durée moyenne, rétention)';

    public function handle(AnalyticsSyncService $analytics): int
    {
        $window = max(1, min(89, (int) $this->option('days')));

        $stats = $analytics->sync(fn (string $message) => $this->line(' '.$message), $window);

        $this->components->twoColumnDetail('Vidéos analysées', (string) $stats['uploads']);
        $this->components->twoColumnDetail('Snapshots enregistrés (jour x vidéo)', (string) $stats['snapshots']);

        if ($stats['errors'] > 0) {
            $this->components->warn($stats['errors'].' erreur(s) — voir messages ci-dessus / logs.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
