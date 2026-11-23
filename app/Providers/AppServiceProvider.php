<?php

namespace App\Providers;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->blockDestructiveCommands();
    }

    /**
     * PROTECTION de la base `joboffers` partagée avec L1/L2/L3.
     *
     * Les commandes qui supprimeraient TOUTES les tables de la base
     * (migrate:fresh, db:wipe, schema:dump) sont interdites d'exécution
     * sur L4, quelle que soit la manière (artisan direct, schedule…).
     *
     * Autorisées : `migrate` (ne crée que les tables l4_*), et
     * `migrate:rollback`/`migrate:reset` qui ne touchent QUE les
     * migrations enregistrées dans l4_migrations (donc que les tables
     * l4_*).
     */
    private function blockDestructiveCommands(): void
    {
        $blocked = ['migrate:fresh', 'db:wipe', 'schema:dump'];

        Event::listen(CommandStarting::class, function (CommandStarting $event) use ($blocked) {
            $command = $event->command;

            if (is_string($command) && in_array($command, $blocked, true)) {
                throw new RuntimeException(
                    "Commande « {$command} » INTERDITE sur L4 : la base `joboffers` est partagée avec L1/L2/L3. ".
                    'Utilisez `php artisan migrate` (tables l4_* uniquement) ou `migrate:rollback` (limité aux tables l4_*).'
                );
            }
        });
    }
}
