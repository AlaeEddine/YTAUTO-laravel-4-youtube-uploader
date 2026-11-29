<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\UploadEvent;
use App\Models\UploadSlot;
use App\Services\L4\Google\FakeYoutubeGateway;
use App\Services\L4\SyncService;
use App\Services\L4\UploadPipeline;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesL3Tables;
use Tests\TestCase;

/**
 * Contrat d'entrée L3 → L4 et refus sûr des artefacts invalides.
 *
 * Périmètre strictement L4 : lecture seule de L3, vérification du MP4
 * avant réservation/upload, traçabilité de l'erreur vers l'amont.
 * Aucune génération TTS, aucun rendu vidéo, aucune écriture L3,
 * aucun appel YouTube réel (passerelle simulée).
 */
final class L3InputContractTest extends TestCase
{
    use CreatesL3Tables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createL3Tables();

        // Aucun créneau : les uploads traités ici partent en publication
        // immédiate, sans planification différée.
        UploadSlot::query()->delete();
    }

    private function minimalMp4(): string
    {
        // Vrai MP4 audio/vidéo généré par FFmpeg et vérifié par FFprobe.
        return (string) file_get_contents(__DIR__.'/../Fixtures/mp4/valid_av.mp4');
    }

    private function moovAbsentMp4(): string
    {
        // Fixture contrôlée : box `moov` remplacée par `free`, taille et boxes
        // restent valides, mais la table d'index est absente (cas NJ63).
        return (string) file_get_contents(__DIR__.'/../Fixtures/mp4/moov_absent.mp4');
    }

    private function writeVideo(string $relative, string $contents): string
    {
        $base = $this->fakeL3Storage();
        @mkdir($base.'/'.dirname($relative), 0777, true);
        file_put_contents($base.'/'.$relative, $contents);

        return $relative;
    }

    private function makeUpload(string $videoPath, string $language = 'fr', int $jobId = 9031): Upload
    {
        $channel = $this->connectChannel(str_starts_with($language, 'ar') ? 'ar' : 'fr');

        return Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => $jobId,
            'source_ref' => 'l3:narration_jobs:'.$jobId,
            'language' => $language,
            'title' => 'Offre transmise par L3',
            'description' => 'Description transmise par L3',
            'tags' => ['emploi', 'maroc'],
            'video_path_l3' => $videoPath,
            'meta' => ['offer_url' => 'https://example.com/offre/9031'],
            'privacy' => 'public',
            'category_id' => 27,
            'status' => Upload::STATUS_PENDING,
        ]);
    }

    public function test_contrat_l3_vers_l4_est_fidele_sans_ecriture_amont_ni_publication(): void
    {
        $video = $this->fakeL3File('videos', 'contract.mp4', 2048);
        $jobId = $this->seedL3Job([
            'language' => 'ar-MA',
            'video_path' => $video,
            'youtube_title' => 'مهندس — الدار البيضاء | Dream Job',
            'youtube_description' => "وصف من L3\nhttps://example.com/offre/123",
            'youtube_tags' => json_encode([' emploi ', 'laravel', 'الدار البيضاء']),
        ]);
        $row = DB::table('narration_jobs')->find($jobId);
        $before = $this->l3Checksum();
        $stats = [];

        $upload = app(SyncService::class)->ingest($row, $stats);

        $this->assertNotNull($upload);
        $this->assertSame($before, $this->l3Checksum(), 'narration_jobs reste en lecture seule');
        $this->assertSame('ar', $upload->channel->code, 'la langue L3 ar-MA sélectionne la chaîne AR');
        $this->assertSame('ar-MA', $upload->language, 'la langue déclarée est conservée telle quelle');
        $this->assertSame($jobId, $upload->narration_job_id);
        $this->assertSame('l3:narration_jobs:'.$jobId, $upload->source_ref);
        $this->assertSame('مهندس — الدار البيضاء | Dream Job', $upload->title);
        $this->assertSame($video, $upload->video_path_l3, 'le bon artefact est associé au bon job');
        $this->assertContains('emploi', $upload->tags);
        $this->assertContains('الدار البيضاء', $upload->tags);
        $this->assertSame(0, FakeYoutubeGateway::count('upload'), 'aucun appel YouTube');
        $this->assertSame(1, $stats['created'] ?? 0);
    }

    public function test_mp4_tronque_sans_atom_moov_est_refuse_sans_appel_youtube_et_trace_vers_l3(): void
    {
        // En-tête valide mais rendu interrompu : exactement le cas NJ63.
        $video = $this->writeVideo('videos/truncated.mp4', $this->moovAbsentMp4());
        $upload = $this->makeUpload($video);
        $quotaBefore = DB::table('l4_quota_usage')->count();

        app(UploadPipeline::class)->process($upload);

        $upload->refresh();
        $this->assertSame(Upload::STATUS_FAILED, $upload->status);
        $this->assertNull($upload->youtube_video_id);
        $this->assertStringContainsString('moov', $upload->last_error);
        $this->assertSame(0, FakeYoutubeGateway::count('upload'));
        $this->assertSame($quotaBefore, DB::table('l4_quota_usage')->count(), 'aucun quota consommé');

        $event = UploadEvent::where('upload_id', $upload->id)->firstOrFail();
        $this->assertSame('invalid_video_artifact', $event->error_code);
        $this->assertStringContainsString('narration_jobs:9031', (string) $upload->source_ref);
        $this->assertStringContainsString('moov', (string) $event->error_message);
    }

    public function test_mp4_vide_ou_corrompu_est_refuse_avant_toute_reservation(): void
    {
        $empty = $this->writeVideo('videos/empty.mp4', '');
        $corrupt = $this->writeVideo('videos/corrupt.mp4', random_bytes(2048));

        foreach ([['videos/empty.mp4' => 'vide'], ['videos/corrupt.mp4' => 'ftyp']] as $index => $case) {
            $path = array_key_first($case);
            $expected = $case[$path];
            $upload = $this->makeUpload($path, 'fr', 9100 + $index);

            app(UploadPipeline::class)->process($upload);

            $upload->refresh();
            $this->assertSame(Upload::STATUS_FAILED, $upload->status);
            $this->assertStringContainsString($expected, $upload->last_error);
            $this->assertNull($upload->youtube_video_id);
            $this->assertSame('invalid_video_artifact', UploadEvent::where('upload_id', $upload->id)->value('error_code'));
        }

        $this->assertSame(0, FakeYoutubeGateway::count('upload'));
    }

    public function test_traversee_de_chemin_l3_est_refusee(): void
    {
        $upload = $this->makeUpload('../secret.mp4');

        app(UploadPipeline::class)->process($upload);

        $upload->refresh();
        $this->assertSame(Upload::STATUS_FAILED, $upload->status);
        $this->assertStringContainsString('introuvable', $upload->last_error);
        $this->assertSame(0, FakeYoutubeGateway::count('upload'));
    }

    public function test_ingestion_refuse_un_mp4_present_mais_invalide_sans_dispatch(): void
    {
        $this->artisan('l4:sync')->assertSuccessful(); // initialisation du curseur

        $video = $this->writeVideo('videos/bad-ingest.mp4', substr($this->minimalMp4(), 0, 24));
        $this->seedL3Job(['video_path' => $video]);
        $before = $this->l3Checksum();

        $this->artisan('l4:sync')->assertSuccessful();

        $upload = Upload::firstOrFail();
        $this->assertSame(Upload::STATUS_SKIPPED, $upload->status);
        $this->assertStringContainsString('inexploitable', $upload->last_error);
        $this->assertStringContainsString('L3', $upload->last_error);
        $this->assertSame(0, DB::table('l4_jobs')->count(), 'aucun job dispatché');
        $this->assertSame(0, FakeYoutubeGateway::count('upload'));
        $this->assertSame($before, $this->l3Checksum(), 'aucune écriture dans narration_jobs');
    }

    public function test_metadonnees_envoyees_a_youtube_correspondent_au_pack_et_au_bon_artefact(): void
    {
        $video = $this->fakeL3File('videos', 'meta.mp4', 2048);
        $thumb = $this->fakeL3File('thumbs', 'meta.jpg', 512);
        $srt = $this->fakeL3File('transcripts', 'meta.srt', 700);
        $channel = $this->connectChannel('ar');

        $upload = Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => 9032,
            'source_ref' => 'l3:narration_jobs:9032',
            'language' => 'ar-MA',
            'title' => 'عنوان عربي',
            'description' => 'وصف عربي',
            'tags' => ['emploi', 'الدار البيضاء'],
            'video_path_l3' => $video,
            'thumbnail_path_l3' => $thumb,
            'transcript_path_l3' => $srt,
            'privacy' => 'public',
            'category_id' => 27,
            'status' => Upload::STATUS_PENDING,
        ]);

        app(UploadPipeline::class)->process($upload);

        $call = collect(FakeYoutubeGateway::$calls)->firstWhere('action', 'upload');
        $this->assertNotNull(
            $call,
            'un appel upload simulé a eu lieu (statut='.$upload->refresh()->status.' erreur='.$upload->last_error.')'
        );
        $this->assertSame(
            str_replace(['/', '\\'], DIRECTORY_SEPARATOR, config('youtube.l3_storage_path').'/'.$video),
            $call['args'][1],
            'le fichier transmis est bien l’artefact L3 associé'
        );
        $this->assertSame('عنوان عربي', $call['args'][2]['title']);
        $this->assertStringContainsString('وصف عربي', $call['args'][2]['description']);
        $this->assertSame(['emploi', 'الدار البيضاء'], $call['args'][2]['tags']);
        $this->assertSame('ar', $call['args'][2]['defaultLanguage']);
        $this->assertSame('ar', $call['args'][2]['defaultAudioLanguage']);
        $this->assertSame('public', $call['args'][3]['privacyStatus']);
        $this->assertSame(Upload::STATUS_PUBLISHED, $upload->refresh()->status);
    }
}
