<?php

namespace App\Console\Commands;

use App\Services\L4\Selection\OfferSelector;
use App\Services\L4\UploadSlotSynchronizer;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * l4:select — choisit l'offre du jour (une par chaîne).
 *
 * Idempotent : relancé plusieurs fois, il ne remplace pas un choix déjà
 * fait. `--force` remplace le choix tant que L2 n'a pas dépassé l'étape
 * du script pour l'offre précédente.
 */
class SelectOffersCommand extends Command
{
    protected $signature = 'l4:select
        {--date= : Jour à sélectionner (Y-m-d, défaut : aujourd\'hui à Casablanca)}
        {--channel= : Limiter à une chaîne (fr|ar)}
        {--slot= : Limiter à un slot (1=10:00, 2=22:00 Africa/Casablanca)}
        {--force : Remplacer la sélection du jour}
        {--dry-run : Afficher le classement sans rien enregistrer}
        {--top=10 : Nombre de candidats affichés en simulation}';

    protected $description = 'Sélectionne l\'offre du jour par chaîne pour maximiser les vues';

    public function handle(OfferSelector $selector, UploadSlotSynchronizer $slots): int
    {
        $timezone = (string) config('selection.timezone', 'Africa/Casablanca');

        // Auto-guérison : si l4_upload_slots a été vidée (restauration de la
        // base partagée), on la reconstruit AVANT de choisir les slots, sinon
        // la sélection retombe sur des heures codées en dur et L4 ne peut
        // plus programmer la publication.
        if (! $this->option('dry-run')) {
            $slots->syncAll();
        }

        try {
            $date = $this->option('date')
                ? Carbon::createFromFormat('Y-m-d', (string) $this->option('date'), $timezone)->startOfDay()
                : Carbon::now($timezone)->startOfDay();
        } catch (\Throwable) {
            $this->components->error('Option --date invalide : format attendu Y-m-d.');

            return self::FAILURE;
        }

        $channel = $this->option('channel') ? strtolower((string) $this->option('channel')) : null;
        $slot = $this->option('slot') !== null ? (int) $this->option('slot') : null;

        if ($channel !== null && ! in_array($channel, ['fr', 'ar'], true)) {
            $this->components->error('Option --channel invalide : fr|ar');

            return self::FAILURE;
        }
        if ($slot !== null && $slot < 1) {
            $this->components->error('Option --slot invalide : entier >= 1');
            return self::FAILURE;
        }

        $this->components->twoColumnDetail('Jour de sélection', $date->format('d/m/Y'));
        $this->components->twoColumnDetail('Offres éligibles', (string) $selector->eligibleOffersCount($date));
        $this->components->twoColumnDetail('Déjà servies (exclues)', (string) count($selector->usedOfferIds($date)));

        if ($this->option('dry-run')) {
            $top = $selector->topCandidates($date, max(1, (int) $this->option('top')));

            if ($top === []) {
                $this->components->warn('Aucune offre éligible — lancez la modération L1 puis réessayez.');

                return self::SUCCESS;
            }

            $this->newLine();
            $this->table(
                ['#', 'Score', 'Offre', 'Société', 'Ville', 'Contrat', 'Détail'],
                array_map(function (array $offer, int $index): array {
                    $breakdown = (array) ($offer['breakdown'] ?? []);
                    arsort($breakdown);

                    $detail = collect(array_slice($breakdown, 0, 4, true))
                        ->map(fn ($value, $key) => $key.' '.number_format((float) $value, 2, ',', ' '))
                        ->implode(' · ');

                    return [
                        $index + 1,
                        number_format((float) $offer['score'], 2, ',', ' '),
                        mb_strimwidth((string) $offer['title'], 0, 58, '…'),
                        $offer['company'] ?: '—',
                        $offer['location'] ?: '—',
                        $offer['contract_type'] ?: '—',
                        $detail,
                    ];
                }, $top, array_keys($top))
            );

            $this->components->info('Simulation : aucune sélection enregistrée.');

            return self::SUCCESS;
        }

        $result = $selector->selectFor($date, (bool) $this->option('force'), $channel, $slot);

        if ($result['skipped'] !== null) {
            $this->components->warn($result['skipped']);

            return self::SUCCESS;
        }

        if ($result['relaxed'] !== null) {
            $this->components->warn($result['relaxed']);
        }

        $this->newLine();
        $this->table(
            ['Slot','Chaîne','Score','Offre','Société','Ville','Contrat'],
            $result['selections']->map(function ($selection): array {
                $meta = (array) ($selection->breakdown ?? []);

                return [
                    (string) ($selection->slot ?? 1),
                    strtoupper($selection->channel_code),
                    number_format((float) $selection->score, 2, ',', ' '),
                    mb_strimwidth((string) ($meta['offer_title'] ?? '#'.$selection->offer_id), 0, 62, '…'),
                    $meta['offer_company'] ?? '—',
                    $meta['offer_location'] ?? '—',
                    $meta['offer_contract'] ?? '—',
                ];
            })->all()
        );

        $this->components->info(sprintf(
            '%d sélection(s) enregistrée(s) sur %d candidat(s). L2 créera les runs correspondants au prochain scan.',
            $result['created'],
            $result['candidates']
        ));

        return self::SUCCESS;
    }
}
