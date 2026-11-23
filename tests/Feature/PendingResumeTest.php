<?php

namespace Tests\Feature;

use App\Jobs\ProcessUploadJob;
use App\Models\L4State;
use App\Models\Upload;
use App\Models\UploadEvent;
use App\Services\L4\UploadService;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesL3Tables;
use Tests\TestCase;

/**
 * Reprise automatique L4 après YT_PIPELINE_PAUSED=1.
 *
 * Un job consommé pendant la pause laisse l'upload `pending` sans ligne dans
 * l4_jobs. Des que le drapeau est leve, l4:sync doit le remettre en file une
 * seule fois, sans toucher aux uploads en attente d'OAuth ni creer de doublon.
 */
final class PendingResumeTest extends TestCase
{
    use CreatesL3Tables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createL3Tables();
    }

    private function pendingUpload(bool $paused): Upload
    {
        $channel = $this->connectChannel('fr');

        $upload = Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => random_int(10000, 99999),
            'source_ref' => 'l3:narration_jobs:test',
            'language' => 'fr',
            'title' => 'Offre test',
            'description' => 'Détails et candidature : https://example.test/offre',
            'tags' => ['emploi'],
            'video_path_l3' => 'video/job.mp4',
            'meta' => ['offer_url' => 'https://example.test/offre'],
            'privacy' => 'public',
            'category_id' => 27,
            'status' => Upload::STATUS_PENDING,
        ]);

        if ($paused) {
            UploadEvent::create([
                'upload_id' => $upload->id,
                'action' => 'upload',
                'error_code' => 'pipeline_paused',
                'error_message' => 'Publication suspendue (YT_PIPELINE_PAUSED=1).',
                'created_at' => now(),
            ]);
        }

        return $upload;
    }

    public function test_upload_absorbe_par_la_pause_repart_automatiquement_une_seule_fois(): void
    {
        $this->pendingUpload(true);

        $service = app(UploadService::class);

        $this->assertSame(1, $service->dispatchPendingAfterPause());
        $this->assertSame(1, DB::table('l4_jobs')->count());

        // Un second passage (l4:sync tourne toutes les 3 minutes) ne doit
        // pas créer de second job : le premier est déjà visible dans la file.
        $this->assertSame(0, $service->dispatchPendingAfterPause());
        $this->assertSame(1, DB::table('l4_jobs')->count());
    }

    public function test_upload_en_attente_doauth_nest_pas_dispatche(): void
    {
        $this->pendingUpload(false);

        $this->assertSame(0, app(UploadService::class)->dispatchPendingAfterPause());
        $this->assertSame(0, DB::table('l4_jobs')->count());
    }

    public function test_job_deja_en_file_nest_pas_duplique(): void
    {
        $upload = $this->pendingUpload(true);
        $channel = $upload->channel;

        // Simule un job déjà visible dans la file (cas où le worker n'a pas
        // encore consommé le job au moment où l4:sync repasse).
        ProcessUploadJob::dispatch($upload->id, (int) $channel->id)->onConnection('l4-database');
        $this->assertSame(1, DB::table('l4_jobs')->count());

        $this->assertSame(0, app(UploadService::class)->dispatchPendingAfterPause());
        $this->assertSame(1, DB::table('l4_jobs')->count());
    }

    public function test_l_arret_durgence_bloque_toute_reprise(): void
    {
        config(['youtube.paused' => true]);
        $this->pendingUpload(true);

        $this->assertSame(0, app(UploadService::class)->dispatchPendingAfterPause());
        $this->assertSame(0, DB::table('l4_jobs')->count());
    }

    public function test_l4_sync_reprend_les_uploads_des_la_levee_de_pause(): void
    {
        $this->pendingUpload(true);
        L4State::set('last_seen_job_id', '0'); // curseur déjà initialisé (sinon sync retourne anticipément)

        $this->artisan('l4:sync')->assertSuccessful();

        $this->assertSame(1, DB::table('l4_jobs')->count());
    }
}
