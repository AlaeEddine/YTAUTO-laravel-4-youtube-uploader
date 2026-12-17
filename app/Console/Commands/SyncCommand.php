<?php

namespace App\Console\Commands;

use App\Services\L4\SyncService;
use App\Services\L4\UploadSlotSynchronizer;
use Illuminate\Console\Command;

/**
 * l4:sync — synchronisation L3 -> L4 (source de vérité : L3 en direct).
 * Planifiée toutes les 3 minutes (routes/console.php).
 */
class SyncCommand extends Command
{
    protected $signature = 'l4:sync {--dry-run : Examiner sans créer ni avancer le curseur}';

    protected $description = 'Détecter les nouveaux jobs L3 complétés et créer les uploads (idempotent, curseur persistant)';

    public function handle(SyncService $sync, UploadSlotSynchronizer $slots): int
    {
        $dryRun = (bool) $this->option('dry-run');

        // Auto-guérison des créneaux à chaque passage (3 min) : un upload créé
        // alors que l4_upload_slots est vide partirait en publication
        // immédiate. On reconstruit d'abord 10:00 / 22:00 pour toutes les
        // chaînes, sans jamais toucher aux uploads existants.
        if (! $dryRun) {
            $slots->syncAll();
        }

        if ($dryRun) {
            $this->components->twoColumnDetail('l4:sync — SIMULATION', 'aucune écriture');
        }

        $stats = $sync->sync(fn (string $message) => $this->line(' '.$message), $dryRun);

        if ($dryRun) {
            $this->components->twoColumnDetail('Jobs L3 examinés', (string) $stats['discovered']);

            return self::SUCCESS;
        }

        if (isset($stats['initialized'])) {
            $this->components->twoColumnDetail('Premier lancement — curseur initialisé à MAX(id)', (string) $stats['initialized']);
            $this->components->info('Aucun upload de l\'historique. Les nouveaux jobs complétés seront pris en charge au prochain passage.');

            return self::SUCCESS;
        }

        $this->components->twoColumnDetail('Jobs L3 examinés', (string) $stats['discovered']);

        if ($stats['created'] > 0 || $stats['discovered'] > 0) {
            $this->components->twoColumnDetail('Uploads créés', $stats['created'].' (dont '.$stats['skipped'].' ignoré(s) — pack L3 incomplet)');
            $this->components->twoColumnDetail('Dispatchés vers la file l4-database', (string) $stats['dispatched']);
        }

        if (isset($stats['cursor_from'], $stats['cursor_to'])) {
            $this->components->twoColumnDetail('Curseur', $stats['cursor_from'].' → '.$stats['cursor_to']);
        }

        if ($stats['promoted'] > 0) {
            $this->components->twoColumnDetail('Vidéos passées en « publié »', (string) $stats['promoted']);
        }

        if ($stats['redispatched'] > 0) {
            $this->components->twoColumnDetail('Uploads re-dispatchés (auto-guérison)', (string) $stats['redispatched']);
        }

        if (($stats['crosslinked'] ?? 0) > 0) {
            $this->components->twoColumnDetail('Descriptions enrichies (lien FR↔AR / réseaux sociaux)', (string) $stats['crosslinked']);
        }

        if ($stats['discovered'] === 0 && $stats['promoted'] === 0 && $stats['redispatched'] === 0 && ($stats['crosslinked'] ?? 0) === 0) {
            $this->components->info('Rien de nouveau côté L3.');
        }

        return self::SUCCESS;
    }
}
