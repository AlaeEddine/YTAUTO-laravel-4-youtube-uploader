<?php

namespace Tests\Feature;

use App\Jobs\ProcessUploadJob;
use App\Models\Channel;
use App\Models\Upload;
use App\Services\L4\UploadService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesL3Tables;
use Tests\TestCase;

/**
 * Acceptation n°6 : AUCUNE collision de queue — les jobs L4 vont
 * exclusivement dans la table l4_jobs (file l4-database), jamais dans
 * la table `jobs` que consomment les workers L2/L3. Vérifie aussi les
 * garde-fous d'isolation (migrations, failed_jobs, sessions/cache).
 */
final class QueueIsolationTest extends TestCase
{
    use CreatesL3Tables;

    public function test_la_file_par_defaut_est_l4_database(): void
    {
        $this->assertSame('l4-database', config('queue.default'));
    }

    public function test_les_dispatches_atterrissent_dans_l4_jobs(): void
    {
        $channel = Channel::query()->where('code', 'fr')->firstOrFail();

        $upload = Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => 7,
            'language' => 'fr',
            'title' => 'Test',
            'video_path_l3' => 'videos/t.mp4',
            'status' => Upload::STATUS_PENDING,
        ]);

        app(UploadService::class)->dispatch($upload);

        $this->assertSame(1, DB::table('l4_jobs')->count(), 'job enregistré dans l4_jobs');
        $this->assertSame(1, DB::table('l4_jobs')->whereNull('reserved_at')->count());

        $payload = json_decode(DB::table('l4_jobs')->value('payload'), true);
        $this->assertSame(ProcessUploadJob::class, $payload['displayName']);
        $this->assertSame('l4-database', $payload['connection'] ?? config('queue.default'));
        $this->assertStringNotContainsString(' ya29.', $payload['data']['command'], 'aucun token dans le payload');
    }

    public function test_la_table_jobs_commune_n_est_pas_utilisee(): void
    {
        // La table `jobs` (celle de L2/L3) n'est même PAS créée par les
        // migrations L4 : impossible d'y écrire quoi que ce soit.
        $this->assertFalse(Schema::hasTable('jobs'));
        $this->assertFalse(Schema::hasTable('failed_jobs'));
        $this->assertFalse(Schema::hasTable('job_batches'));

        $this->assertTrue(Schema::hasTable('l4_jobs'));
        $this->assertTrue(Schema::hasTable('l4_failed_jobs'));
    }

    public function test_configuration_isolee(): void
    {
        $this->assertSame('l4_jobs', config('queue.connections.l4-database.table'));
        // Doit rester > ProcessUploadJob::$timeout (3600 s), sinon le job
        // serait relancé en plein upload resumable.
        $this->assertSame(3900, config('queue.connections.l4-database.retry_after'));
        $this->assertGreaterThan(
            (new ProcessUploadJob(0, 0))->timeout,
            config('queue.connections.l4-database.retry_after')
        );
        $this->assertSame('l4_failed_jobs', config('queue.failed.table'));
        $this->assertSame('l4_migrations', config('database.migrations.table'));

        // Les migrations L4 ne créent NI la table sessions NI la table cache
        // (drivers file en production) : aucune collision avec L2/L3.
        $this->assertFalse(Schema::hasTable('sessions'));
        $this->assertFalse(Schema::hasTable('cache'));
        $this->assertFalse(Schema::hasTable('cache_locks'));
    }

    public function test_les_jobs_échoues_vont_dans_l4_failed_jobs(): void
    {
        $this->assertSame('l4_failed_jobs', config('queue.failed.table'));
        $this->assertSame('database-uuids', config('queue.failed.driver'));
    }
}
