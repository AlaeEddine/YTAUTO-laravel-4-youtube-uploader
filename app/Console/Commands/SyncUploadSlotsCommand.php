<?php

namespace App\Console\Commands;

use App\Services\L4\UploadSlotSynchronizer;
use Illuminate\Console\Command;

/**
 * l4:slots:sync — (re)crée les créneaux officiels 10:00 / 22:00 dans
 * l4_upload_slots pour chaque chaîne active. Idempotent et sans danger :
 * aucune ligne d'upload n'est touchée, les anciennes heures sont seulement
 * désactivées.
 */
class SyncUploadSlotsCommand extends Command
{
    protected $signature = 'l4:slots:sync {--show : Afficher les créneaux actifs après synchronisation}';

    protected $description = 'Synchronise les créneaux de publication officiels (10:00 et 22:00 Africa/Casablanca)';

    public function handle(UploadSlotSynchronizer $syncer): int
    {
        $stats = $syncer->syncAll();

        $this->components->twoColumnDetail('Créneaux officiels', implode(' / ', $stats['slots']));
        $this->components->twoColumnDetail('Chaînes actives', (string) $stats['channels']);
        $this->components->twoColumnDetail('Créneaux actifs', (string) $stats['active']);
        $this->components->twoColumnDetail('Créés', (string) $stats['created']);
        $this->components->twoColumnDetail('Mis à jour', (string) $stats['updated']);
        $this->components->twoColumnDetail('Désactivés (anciennes heures)', (string) $stats['deactivated']);

        if ($this->option('show')) {
            $this->newLine();
            $this->table(
                ['Chaîne', 'Jour', 'Heure', 'Fuseau', 'Actif'],
                \App\Models\UploadSlot::query()
                    ->with('channel')
                    ->orderBy('channel_id')
                    ->orderBy('weekday')
                    ->orderBy('time_of_day')
                    ->get()
                    ->map(fn ($slot) => [
                        (string) ($slot->channel?->code ?? $slot->channel_id),
                        (string) $slot->weekday,
                        substr((string) $slot->time_of_day, 0, 5),
                        (string) $slot->timezone,
                        $slot->is_active ? 'oui' : 'non',
                    ])
                    ->all()
            );
        }

        return self::SUCCESS;
    }
}
