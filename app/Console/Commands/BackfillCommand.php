<?php

namespace App\Console\Commands;

use App\Services\L4\L3Reader;
use App\Services\L4\SyncService;
use Illuminate\Console\Command;

/**
 * l4:backfill --from=ID --to=ID — import rétroactif d'une plage de jobs
 * L3 (critères assouplis : les jobs sans pack YouTube sont enregistrés
 * en « ignoré » avec leur raison).
 *
 * Le curseur n'est PAS modifié : les ids déjà couverts par le sync
 * naturel sont simplement ignorés (idempotence).
 */
class BackfillCommand extends Command
{
    protected $signature = 'l4:backfill {--from= : Premier id narration_jobs (inclus)} {--to= : Dernier id narration_jobs (inclus)} {--dry-run : Examiner sans créer}';

    protected $description = 'Importer une plage de jobs L3 complétés (utile après une période d\'arrêt ou pour de l\'historique ciblé)';

    public function handle(SyncService $sync, L3Reader $reader): int
    {
        $from = (int) $this->option('from');
        $to = (int) $this->option('to');

        if ($from <= 0 || $to <= 0 || $from > $to) {
            $this->components->error('Plage invalide : --from et --to sont requis, --from <= --to (ids strictement positifs).');

            return self::FAILURE;
        }

        $rows = $reader->fetchRange($from, $to);

        if ($rows === []) {
            $this->components->info("Aucun job L3 complété entre #{$from} et #{$to}.");

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');

        $this->components->twoColumnDetail(
            'Backfill '.($dryRun ? '— SIMULATION' : ''),
            sprintf('#%d → #%d (%d job(s) L3)', $from, $to, count($rows))
        );

        $stats = array_fill_keys(['created', 'skipped', 'discovered'], 0);

        foreach ($rows as $row) {
            $stats['discovered']++;
            $upload = $sync->ingest($row, $stats, $dryRun, fn (string $m) => $this->line(' '.$m));

            if ($upload === null && ! $dryRun) {
                // job déjà connu (idempotence)
            }
        }

        $this->components->twoColumnDetail('Uploads créés', $stats['created'].' (dont '.$stats['skipped'].' ignoré(s))');
        $this->components->twoColumnDetail('Curseur de sync', 'NON modifié (backfill indépendant)');

        if (! $dryRun && $stats['created'] > 0) {
            $this->line(' Les uploads créés avec chaîne connectée ont été dispatchés ; lancez le worker si nécessaire :');
            $this->line(' php artisan queue:work l4-database');
        }

        return self::SUCCESS;
    }
}
