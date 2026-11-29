<?php

namespace Tests\Feature;

use App\Models\L4State;
use App\Models\Upload;
use App\Services\L4\Google\FakeYoutubeGateway;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesL3Tables;
use Tests\TestCase;

/**
 * Acceptation n°2 : relancer l4:sync ne crée AUCUN doublon
 * (contrainte unique + curseur). Vérifie aussi l'initialisation du
 * curseur (pas d'upload de l'historique), le mapping FR/AR, les jobs
 * ignorés (pack L3 incomplet) et l'intégrité de narration_jobs.
 */
final class SyncCommandTest extends TestCase
{
    use CreatesL3Tables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createL3Tables();
    }

    public function test_premier_lancement_initialise_le_curseur_a_max_id_sans_uploader_historique(): void
    {
        $this->seedL3Job();
        $this->seedL3Job();
        $historiqueId = $this->seedL3Job(['youtube_title' => 'Ancien job']);

        $this->artisan('l4:sync')->assertSuccessful();

        $this->assertSame(3, L4State::getInteger('last_seen_job_id'));
        $this->assertSame(0, Upload::count(), 'aucun upload créé pour l\'historique');
        $this->assertSame(0, DB::table('l4_jobs')->count(), 'aucun job dispatché');
    }

    public function test_rattrapage_ne_remonte_pas_l_historique_pack_avant_initialisation(): void
    {
        $this->connectChannel('fr');
        $this->seedL3Job([
            'youtube_title' => 'Ancien job déjà packé',
            'youtube_generated_at' => now()->subDay(),
        ]);

        $this->artisan('l4:sync')->assertSuccessful(); // init curseur + horodatage
        $this->artisan('l4:sync')->assertSuccessful(); // rattrapage

        $this->assertSame(0, Upload::count(), 'aucun upload historique ne doit être créé');
        $this->assertNotNull(L4State::get('sync_initialized_at'));
    }

    public function test_detecte_les_nouveaux_jobs_et_dispatch_sur_la_file_l4(): void
    {
        $this->artisan('l4:sync')->assertSuccessful(); // init curseur

        $this->connectChannel('fr');
        $this->connectChannel('ar');

        $fr = $this->seedL3Job(['language' => 'fr']);
        $ar = $this->seedL3Job([
            'language' => 'ar-MA',
            'meta' => json_encode(['offer_url' => 'https://example.com/ar', 'render_theme' => 'orient-vert', 'variant' => 'ar']),
        ]);

        $this->artisan('l4:sync')->assertSuccessful();

        $this->assertSame(2, Upload::count());
        $this->assertSame(2, DB::table('l4_jobs')->count(), 'chaque upload créé a été dispatché');

        $frUpload = Upload::where('narration_job_id', $fr)->first();
        $this->assertSame('fr', $frUpload->channel->code);
        $this->assertContains($frUpload->status, [Upload::STATUS_PENDING, Upload::STATUS_UPLOADING]);
        $this->assertSame(['emploi', 'laravel', 'casablanca', 'maroc'], $frUpload->tags);
        $this->assertSame('moderne-bleu', $frUpload->meta['render_theme']);
        $this->assertSame('https://example.com/offre/123', $frUpload->meta['offer_url']);
        $this->assertSame('l3:narration_jobs:'.$fr, $frUpload->source_ref);

        $arUpload = Upload::where('narration_job_id', $ar)->first();
        $this->assertSame('ar', $arUpload->channel->code);
        $this->assertSame('orient-vert', $arUpload->meta['render_theme']);

        $this->assertSame(2, L4State::getInteger('last_seen_job_id'), 'curseur avancé');
    }

    public function test_rejouer_le_sync_ne_cree_aucun_doublon(): void
    {
        $this->artisan('l4:sync')->assertSuccessful();
        $this->connectChannel('fr');
        $this->seedL3Job();

        $this->artisan('l4:sync')->assertSuccessful();
        $this->artisan('l4:sync')->assertSuccessful();
        $this->artisan('l4:sync')->assertSuccessful();

        $this->assertSame(1, Upload::count());
        $this->assertSame(1, DB::table('l4_uploads')->where('narration_job_id', 1)->count());
    }

    public function test_job_sans_pack_youtube_enregistre_en_ignore_avec_raison(): void
    {
        $this->artisan('l4:sync')->assertSuccessful();

        $this->seedL3Job(['youtube_generated_at' => null]);

        $this->artisan('l4:sync')->assertSuccessful();

        $upload = Upload::first();

        $this->assertSame(Upload::STATUS_SKIPPED, $upload->status);
        $this->assertStringContainsString('régénérez-le depuis L3', $upload->last_error);
        $this->assertSame(0, DB::table('l4_jobs')->count(), 'rien de dispatché pour un job ignoré');
        $this->assertSame(1, L4State::getInteger('last_seen_job_id'), 'le curseur avance quand même (job examiné)');
    }

    public function test_chaîne_non_connectee_cree_lupload_mais_ne_dispatch_pas(): void
    {
        $this->artisan('l4:sync')->assertSuccessful();
        $this->seedL3Job();

        $this->artisan('l4:sync')->assertSuccessful();

        $this->assertSame(1, Upload::count());
        $this->assertSame(Upload::STATUS_PENDING, Upload::first()->status);
        $this->assertSame(0, DB::table('l4_jobs')->count(), 'attente de la connexion OAuth');
    }

    public function test_aucune_ecriture_dans_narration_jobs(): void
    {
        $this->artisan('l4:sync')->assertSuccessful();
        $this->connectChannel('fr');

        $this->seedL3Job();
        $this->seedL3Job(['language' => 'ar']);
        $this->seedL3Job(['youtube_generated_at' => null]);

        $before = $this->l3Checksum();

        $this->artisan('l4:sync')->assertSuccessful();
        $this->artisan('l4:sync')->assertSuccessful();

        $this->assertSame($before, $this->l3Checksum(), 'narration_jobs est intact (lecture seule)');
        $this->assertSame(3, DB::table('narration_jobs')->count(), 'aucune ligne ni créée ni supprimée');
    }

    public function test_backfill_importe_une_plage_sans_toucher_le_curseur(): void
    {
        $this->seedL3Job();
        $this->seedL3Job();
        $this->artisan('l4:sync')->assertSuccessful(); // curseur = 2

        $this->connectChannel('fr');
        $this->seedL3Job(); // id 3, au-delà du curseur

        $this->artisan('l4:backfill', ['--from' => 1, '--to' => 3])->assertSuccessful();

        $this->assertSame(3, Upload::count(), 'les 3 jobs importés (y compris l\'historique 1-2)');
        $this->assertSame(2, L4State::getInteger('last_seen_job_id'), 'le curseur de sync est inchangé');

        // un sync ensuite ne crée pas de doublon (id 3 déjà importé)
        $this->artisan('l4:sync')->assertSuccessful();
        $this->assertSame(3, Upload::count());
    }

    public function test_dry_run_n_ecrit_rien(): void
    {
        $this->artisan('l4:sync')->assertSuccessful(); // init curseur (MAX = 0, table vide)
        $this->seedL3Job();

        $this->artisan('l4:sync', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, Upload::count());
        $this->assertSame(0, L4State::getInteger('last_seen_job_id'), 'curseur non avancé en dry-run');
    }

    public function test_transmission_schedule_vers_publie_quand_publish_at_atteint(): void
    {
        $channel = $this->connectChannel('fr');

        Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => 555,
            'language' => 'fr',
            'title' => 'Programmée',
            'video_path_l3' => 'videos/v.mp4',
            'status' => Upload::STATUS_SCHEDULED,
            'youtube_video_id' => 'abc',
            'publish_at' => now()->subMinutes(10),
        ]);

        $this->artisan('l4:sync')->assertSuccessful(); // 1er passage : initialisation du curseur
        $this->artisan('l4:sync')->assertSuccessful(); // 2e passage : promotion des programmés arrivés à échéance

        $upload = Upload::first();
        $this->assertSame(Upload::STATUS_PUBLISHED, $upload->status);
        $this->assertNotNull($upload->published_at);
    }

    public function test_creneau_fige_a_la_creation_est_realigne_automatiquement(): void
    {
        $channel = $this->connectChannel('fr');

        $upload = Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => 556,
            'language' => 'fr',
            'title' => 'Absorbée par la pause',
            'video_path_l3' => 'videos/v.mp4',
            'status' => Upload::STATUS_SCHEDULED,
            'youtube_video_id' => 'abc',
            // Ancien calcul : repoussé au lendemain parce que le worker a
            // traité le job 20 h après sa création.
            'publish_at' => now()->addDay(),
        ]);
        $upload->forceFill(['created_at' => now()->subHours(20)])->save();

        $this->artisan('l4:sync')->assertSuccessful(); // init curseur
        $this->artisan('l4:sync')->assertSuccessful(); // auto-guérison + promotion

        $upload->refresh();

        $this->assertSame('public', $upload->privacy);
        $this->assertSame(Upload::STATUS_PUBLISHED, $upload->status);
        $this->assertLessThanOrEqual(now(), $upload->publish_at);
        $this->assertNotNull($upload->published_at);

        $statusCalls = array_values(array_filter(
            FakeYoutubeGateway::$calls,
            static fn (array $call): bool => $call['action'] === 'update_status'
        ));
        $this->assertNotSame([], $statusCalls, 'videos.update(status) doit être appelé pour corriger YouTube.');
    }

    public function test_miniature_en_echec_est_reprise_automatiquement_sans_second_upload(): void
    {
        $this->artisan('l4:sync')->assertSuccessful(); // initialisation du curseur

        $channel = $this->connectChannel('fr');

        $upload = Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => 557,
            'language' => 'fr',
            'title' => 'Miniature refusée',
            'video_path_l3' => 'videos/v.mp4',
            'thumbnail_path_l3' => 'thumbnails/t.jpg',
            'status' => Upload::STATUS_PUBLISHED,
            'youtube_video_id' => 'dejaEnLigne',
            'thumbnail_status' => 'failed',
            'meta' => [
                'enrich_retry' => [
                    'thumbnail' => [
                        'attempts' => 1,
                        'next_at' => now()->subMinute()->toIso8601String(),
                        'last_code' => 'permission',
                    ],
                ],
            ],
        ]);

        $this->artisan('l4:sync')->assertSuccessful();

        $upload->refresh();

        $this->assertSame('pending', $upload->thumbnail_status);
        $this->assertSame(1, DB::table('l4_jobs')->count(), 'un seul job de reprise, pas de second upload');

        // Un passage suivant ne redispatch PAS tant que le job est en file.
        $this->artisan('l4:sync')->assertSuccessful();
        $this->assertSame(1, DB::table('l4_jobs')->count());
    }

    public function test_reconnexion_oauth_rejoue_immediatement_sans_boucler(): void
    {
        $this->artisan('l4:sync')->assertSuccessful(); // initialisation du curseur

        $channel = $this->connectChannel('fr');
        $channel->last_token_refresh_at = now();
        $channel->save();

        $upload = Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => 558,
            'language' => 'fr',
            'title' => 'Miniature après reconnexion',
            'video_path_l3' => 'videos/v2.mp4',
            'thumbnail_path_l3' => 'thumbnails/t2.jpg',
            'status' => Upload::STATUS_PUBLISHED,
            'youtube_video_id' => 'dejaEnLigne2',
            'thumbnail_status' => 'failed',
            'meta' => [
                'enrich_retry' => [
                    'thumbnail' => [
                        'attempts' => 1,
                        'next_at' => now()->addHour()->toIso8601String(),
                        'last_code' => 'permission',
                    ],
                ],
            ],
        ]);

        $this->artisan('l4:sync')->assertSuccessful();

        $upload->refresh();
        $this->assertSame('pending', $upload->thumbnail_status, 'backoff court-circuité après reconnexion');
        $this->assertArrayHasKey('renewed_at', $upload->meta['enrich_retry']['thumbnail']);
        $this->assertSame(1, DB::table('l4_jobs')->count());

        // Un 2e échec après cette reconnexion retombe sur le backoff normal :
        // le marqueur empêche une boucle de reprise à chaque sync.
        $upload->thumbnail_status = 'failed';
        $upload->save();

        $this->artisan('l4:sync')->assertSuccessful();
        $this->assertSame(1, DB::table('l4_jobs')->count(), 'aucune boucle de reprise');
    }
}
