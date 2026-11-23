<?php

namespace Tests\Feature;

use Illuminate\Console\Events\CommandStarting;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Support\CreatesL3Tables;
use Tests\TestCase;

/**
 * Garde-fou : les commandes destructrices pour la base partagée
 * (migrate:fresh, db:wipe, schema:dump) sont bloquées.
 *
 * NOTE : CommandStarting n'est émis par le kernel QUE hors tests
 * (runningUnitTests) ; on valide donc le listener directement en
 * dispatchant l'événement — c'est exactement ce que fait le kernel
 * artisan en production (y compris via le scheduler).
 */
final class DestructiveCommandGuardTest extends TestCase
{
    use CreatesL3Tables;

    /** @var array<int, string> */
    private array $blockedCommands = ['migrate:fresh', 'db:wipe', 'schema:dump'];

    public function test_migrate_fresh_est_bloque(): void
    {
        $this->assertCommandBlocked('migrate:fresh');
    }

    public function test_db_wipe_est_bloque(): void
    {
        $this->assertCommandBlocked('db:wipe');
    }

    public function test_schema_dump_est_bloque(): void
    {
        $this->assertCommandBlocked('schema:dump');
    }

    public function test_les_commandes_normales_ne_sont_pas_bloquees(): void
    {
        foreach (['l4:sync', 'l4:quota', 'l4:doctor', 'l4:token:refresh', 'migrate', 'migrate:rollback', 'queue:work'] as $command) {
            $this->assertCommandAllowed($command);
        }
    }

    private function assertCommandBlocked(string $command): void
    {
        try {
            event(new CommandStarting($command, new ArrayInput([]), new NullOutput));
            $blocked = false;
        } catch (\RuntimeException $e) {
            $blocked = true;
            $this->assertStringContainsString('INTERDITE', $e->getMessage());
            $this->assertStringContainsString($command, $e->getMessage());
        }

        $this->assertTrue($blocked, "« {$command} » doit être bloqué");
    }

    private function assertCommandAllowed(string $command): void
    {
        event(new CommandStarting($command, new ArrayInput([]), new NullOutput));

        $this->assertTrue(true, "« {$command} » ne doit pas être bloqué par le garde-fou");
    }
}
