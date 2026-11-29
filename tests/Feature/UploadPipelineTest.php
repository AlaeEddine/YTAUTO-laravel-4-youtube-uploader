<?php

namespace Tests\Feature;

use App\Exceptions\L4Exception;
use App\Models\Playlist;
use App\Models\QuotaUsage;
use App\Models\Upload;
use App\Models\UploadEvent;
use App\Models\UploadSlot;
use App\Services\L4\Google\FakeYoutubeGateway;
use App\Services\L4\QuotaService;
use App\Services\L4\UploadPipeline;
use App\Services\L4\UploadService;
use Google\Service\Exception;
use Tests\Support\CreatesL3Tables;
use Tests\TestCase;

/**
 * Pipeline complet (avec passerelle YouTube simulée) :
 * happy path, idempotence vidéo (jamais de re-upload), quota épuisé
 * (blocage propre), fichier L3 manquant, programmation, playlist,
 * échec API transitoire.
 */
final class UploadPipelineTest extends TestCase
{
    use CreatesL3Tables;

    private Upload $upload;

    private string $videoPath;

    private string $thumbPath;

    private string $srtPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->videoPath = $this->fakeL3File('videos', 'job-1.mp4', 2048);
        $this->thumbPath = $this->fakeL3File('thumbs', 'job-1.jpg', 512);
        $this->srtPath = $this->fakeL3File('transcripts', 'job-1.srt', 700);

        // La migration de peuplement crée des créneaux 18:30 7j/7 : les
        // tests de publication immédiate repartent d'une chaîne SANS
        // créneau (celui qu'il faut est recréé au cas par cas).
        UploadSlot::query()->delete();

        $channel = $this->connectChannel('fr');

        $this->upload = Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => 42,
            'source_ref' => 'l3:narration_jobs:42',
            'language' => 'fr',
            'title' => 'Développeur Laravel H/F — Casablanca',
            'description' => 'Postulez ici : https://example.com/offre/42 #Emploi',
            'tags' => ['emploi', 'laravel', 'casablanca'],
            'video_path_l3' => $this->videoPath,
            'thumbnail_path_l3' => $this->thumbPath,
            'transcript_path_l3' => $this->srtPath,
            'meta' => ['offer_url' => 'https://example.com/offre/42', 'render_theme' => 'moderne-bleu'],
            'privacy' => 'public',
            'category_id' => 27,
            'status' => Upload::STATUS_PENDING,
        ]);
    }

    private function pipeline(): UploadPipeline
    {
        return app(UploadPipeline::class);
    }

    public function test_happy_path_publie_avec_miniature_sous_titres_playlist_et_commentaire(): void
    {
        Playlist::create([
            'channel_id' => $this->upload->channel_id,
            'youtube_playlist_id' => 'PLtest123',
            'name' => 'Offres Dream Job',
            'slug' => 'offres-dream-job',
            'language' => 'fr',
            'is_default' => true,
        ]);

        $this->pipeline()->process($this->upload);

        $this->upload->refresh();

        // Statuts
        $this->assertSame(Upload::STATUS_PUBLISHED, $this->upload->status);
        $this->assertSame(1, $this->upload->attempts);
        $this->assertNotNull($this->upload->youtube_video_id);
        $this->assertSame(
            'https://www.youtube.com/watch?v='.$this->upload->youtube_video_id,
            $this->upload->youtube_url
        );
        $this->assertNotNull($this->upload->uploaded_at);
        $this->assertNotNull($this->upload->published_at);

        // Étapes
        $this->assertSame('done', $this->upload->thumbnail_status);
        $this->assertSame('done', $this->upload->caption_status);
        $this->assertSame('done', $this->upload->playlist_status);
        $this->assertSame('done', $this->upload->comment_status);

        // Barème 2026 : l'upload va dans son bucket (100 appels), le pool
        // des 10 000 ne paie que 50 + 400 + 50 + 50 = 550 unités.
        $usage = app(QuotaService::class)->usageFor($this->upload->channel->google_project);
        $this->assertSame(550, (int) $usage->units_used);
        $this->assertSame(1, (int) $usage->uploads_count);

        // Appels effectués
        $this->assertSame(1, FakeYoutubeGateway::count('upload'));
        $this->assertSame(1, FakeYoutubeGateway::count('thumbnail'));
        $this->assertSame(1, FakeYoutubeGateway::count('caption'));
        $this->assertSame(1, FakeYoutubeGateway::count('playlist'));
        $this->assertSame(1, FakeYoutubeGateway::count('comment'));

        // Le commentaire contient l'offre + le don
        $comment = collect(FakeYoutubeGateway::$calls)->firstWhere('action', 'comment');
        $this->assertStringContainsString('https://example.com/offre/42', $comment['args'][2]);
        $this->assertStringContainsString('whydonate.com/fundraising/dream-job', $comment['args'][2]);

        // Sous-titres : langue + nom « Français »
        $caption = collect(FakeYoutubeGateway::$calls)->firstWhere('action', 'caption');
        $this->assertSame('fr', $caption['args'][3]);
        $this->assertSame('Français', $caption['args'][4]);

        // Catégorie 27 + SEO hashtags en tête de description
        $uploadCall = collect(FakeYoutubeGateway::$calls)->firstWhere('action', 'upload');
        $this->assertSame('27', $uploadCall['args'][2]['categoryId']);
        $this->assertSame('fr', $uploadCall['args'][2]['defaultLanguage']);
        $this->assertSame('fr', $uploadCall['args'][2]['defaultAudioLanguage']);
        $this->assertStringStartsWith('#Laravel #Casablanca', $uploadCall['args'][2]['description']);
        $this->assertSame('public', $uploadCall['args'][3]['privacyStatus']);
        $this->assertFalse($uploadCall['args'][3]['selfDeclaredMadeForKids']);
        $this->assertSame('youtube', $uploadCall['args'][3]['license']);

        // Journal d'événements complet
        $actions = $this->upload->events()->pluck('action')->all();
        $this->assertContains('upload', $actions);
        $this->assertContains('thumbnail', $actions);
        $this->assertContains('caption', $actions);
        $this->assertContains('playlist', $actions);
        $this->assertContains('comment', $actions);
        $this->assertContains('publish', $actions);
    }

    public function test_video_deja_presente_ne_re_uploade_jamais(): void
    {
        $this->upload->update([
            'youtube_video_id' => 'VIDEXISTANTE',
            'youtube_url' => 'https://www.youtube.com/watch?v=VIDEXISTANTE',
            'status' => Upload::STATUS_PROCESSING,
        ]);

        $this->pipeline()->process($this->upload);

        $this->assertSame(0, FakeYoutubeGateway::count('upload'), 'aucun re-upload');
        $this->assertSame('VIDEXISTANTE', $this->upload->refresh()->youtube_video_id);
        $this->assertSame(Upload::STATUS_PUBLISHED, $this->upload->status, 'enrichissement terminé puis finalisé');
        $this->assertSame('done', $this->upload->thumbnail_status);
    }

    public function test_arret_durgence_bloque_tout_appel_api_sans_changer_le_statut(): void
    {
        config()->set('youtube.paused', true);

        $this->pipeline()->process($this->upload);

        $this->upload->refresh();

        $this->assertSame(Upload::STATUS_PENDING, $this->upload->status);
        $this->assertNull($this->upload->youtube_video_id);
        $this->assertSame(0, FakeYoutubeGateway::count('upload'), 'aucun upload');
        $this->assertSame(0, FakeYoutubeGateway::count('thumbnail'), 'aucune miniature');
        $this->assertSame(0, FakeYoutubeGateway::count('caption'), 'aucun sous-titre');
        $this->assertSame(0, FakeYoutubeGateway::count('comment'), 'aucun commentaire');
        $this->assertTrue(
            UploadEvent::query()
                ->where('upload_id', $this->upload->id)
                ->where('error_code', 'pipeline_paused')
                ->exists(),
            'trace evenementielle présente'
        );
    }

    public function test_quota_epuise_bloc_proprement_sans_perte(): void
    {
        QuotaUsage::create([
            'google_project' => $this->upload->channel->google_project,
            'usage_date' => QuotaService::quotaDate(),
            'units_used' => 9800, // reste 200 < 550
            'uploads_count' => 1,
        ]);

        $this->pipeline()->process($this->upload);

        $this->upload->refresh();

        $this->assertSame(Upload::STATUS_SKIPPED, $this->upload->status);
        $this->assertStringContainsString('Quota insuffisant', $this->upload->last_error);
        $this->assertSame(0, FakeYoutubeGateway::count('upload'), 'aucun appel API effectué');
        $this->assertNull($this->upload->youtube_video_id, 'aucune perte : la vidéo redeviendra uploadable après retry');

        // ... et le lendemain, un retry passe
        QuotaUsage::query()->update(['usage_date' => QuotaService::quotaDate(now()->addDay())]);
        app(UploadService::class)->retry($this->upload->id);
        $this->pipeline()->process($this->upload->refresh());

        $this->assertSame(Upload::STATUS_PUBLISHED, $this->upload->refresh()->status);
    }

    public function test_quota_epuise_avec_creneau_avant_reset_pt_reste_pending(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-11-30 06:30:00'); // 07:30 Casa, 22:30 PT veille
        $this->upload->update([
            'publish_at' => \Illuminate\Support\Carbon::parse('2026-11-30 07:00:00', 'UTC'), // 08:00 Casa, before PT reset
            'status' => Upload::STATUS_PENDING,
        ]);
        QuotaUsage::create([
            'google_project' => $this->upload->channel->google_project,
            'usage_date' => QuotaService::quotaDate(),
            'units_used' => 9800,
            'uploads_count' => 1,
        ]);

        $this->pipeline()->process($this->upload->refresh());
        $this->upload->refresh();

        $this->assertSame(Upload::STATUS_PENDING, $this->upload->status);
        $this->assertSame(0, FakeYoutubeGateway::count('upload'));
        $this->assertNotNull($this->upload->meta['quota_blocked']['next_reset_utc'] ?? null);
        $this->assertDatabaseHas('l4_upload_events', [
            'upload_id' => $this->upload->id,
            'error_code' => 'quota_wait_reset',
        ]);
        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_fichier_video_l3_manquant_ou_vide(): void
    {
        $this->upload->update(['video_path_l3' => 'videos/inexistant.mp4']);

        $this->pipeline()->process($this->upload);

        $this->upload->refresh();

        $this->assertSame(Upload::STATUS_FAILED, $this->upload->status);
        $this->assertStringContainsString('introuvable', $this->upload->last_error);
        $this->assertSame(0, FakeYoutubeGateway::count('upload'));
    }

    public function test_oauth_non_configure(): void
    {
        $channel = $this->upload->channel;
        $channel->refresh_token = null;
        $channel->save();

        $this->pipeline()->process($this->upload);

        $this->upload->refresh();

        $this->assertSame(Upload::STATUS_FAILED, $this->upload->status);
        $this->assertStringContainsString('l4:auth fr', $this->upload->last_error);
    }

    public function test_creneau_actif_programme_la_video(): void
    {
        UploadSlot::create([
            'channel_id' => $this->upload->channel_id,
            'weekday' => now()->timezone('Africa/Casablanca')->addHours(6)->dayOfWeek,
            'time_of_day' => now()->timezone('Africa/Casablanca')->addHours(6)->format('H:i'),
        ]);

        $this->pipeline()->process($this->upload);

        $this->upload->refresh();

        $this->assertSame(Upload::STATUS_SCHEDULED, $this->upload->status);
        $this->assertNotNull($this->upload->publish_at);
        $this->assertTrue($this->upload->publish_at->isFuture());

        $uploadCall = collect(FakeYoutubeGateway::$calls)->firstWhere('action', 'upload');
        $this->assertSame('private', $uploadCall['args'][3]['privacyStatus']);
        $this->assertArrayHasKey('publishAt', $uploadCall['args'][3]);
    }

    public function test_erreur_reseau_pendant_lupload_interdit_toute_relance_automatique(): void
    {
        FakeYoutubeGateway::$failActions['upload'] = new \RuntimeException('connection reset by peer');

        $this->pipeline()->process($this->upload);

        $this->assertTrue($this->upload->hasUnconfirmedUpload());
        $this->assertSame(1, FakeYoutubeGateway::count('upload'));

        try {
            app(UploadService::class)->retry($this->upload->id);
            $this->fail('Une relance automatique créerait une seconde vidéo.');
        } catch (L4Exception $e) {
            $this->assertStringContainsString('Vérifiez la chaîne', $e->getMessage());
        }

        $this->assertSame(1, FakeYoutubeGateway::count('upload'), 'aucun second appel upload');
        $this->assertSame(Upload::STATUS_FAILED, $this->upload->refresh()->status);
        $this->assertStringContainsString('connection reset', $this->upload->last_error);
    }

    public function test_miniature_trop_volumineuse_ne_bloque_pas(): void
    {
        $bigThumb = $this->fakeL3File('thumbs', 'big.jpg', 3 * 1024 * 1024); // > 2 Mo
        $this->upload->update(['thumbnail_path_l3' => $bigThumb]);

        $this->pipeline()->process($this->upload);

        $this->upload->refresh();

        $this->assertSame(Upload::STATUS_PUBLISHED, $this->upload->status);
        $this->assertSame('failed', $this->upload->thumbnail_status);
        $this->assertSame('done', $this->upload->caption_status);
    }

    public function test_sans_playlist_le_statut_playlist_passe_a_ignore(): void
    {
        $this->pipeline()->process($this->upload);

        $this->upload->refresh();

        $this->assertSame('skipped', $this->upload->playlist_status);
        $this->assertSame(Upload::STATUS_PUBLISHED, $this->upload->status);
    }

    public function test_un_quota_exceeded_distant_est_repercute_dans_le_compteur_local(): void
    {
        $quota = app(QuotaService::class);

        $this->assertTrue($quota->canUpload($this->upload->channel->google_project)[0]);

        FakeYoutubeGateway::$failActions['upload'] = new Exception(
            'The caller does not have sufficient quota',
            403,
            null,
            [['domain' => 'global', 'reason' => 'quotaExceeded', 'message' => 'quotaExceeded']]
        );

        $this->pipeline()->process($this->upload);

        $this->upload->refresh();
        $this->assertSame(Upload::STATUS_SKIPPED, $this->upload->status);
        $usage = QuotaUsage::query()->where('google_project', $this->upload->channel->google_project)->firstOrFail();
        $this->assertSame(0, (int) $usage->units_used, 'le refus vient du bucket videos.insert, pas des 10 000 unités');
        $this->assertSame(QuotaService::maxUploads(), (int) $usage->uploads_count);
        $this->assertFalse($quota->canUpload($this->upload->channel->google_project)[0], 'les uploads suivants doivent être refusés avant tout appel YouTube');
        $this->assertSame(0, FakeYoutubeGateway::count('upload') - 1, 'une seule tentative distante');
    }

    public function test_aucun_secret_dans_les_erreurs_enregistrees(): void
    {
        FakeYoutubeGateway::$failActions['upload'] = new \RuntimeException(
            'HTTP 500 body: {"access_token":"ya29.LEAKED","error":"internal"}'
        );

        try {
            $this->pipeline()->process($this->upload);
        } catch (\RuntimeException) {
        }

        $this->upload->refresh();

        $this->assertStringNotContainsString('ya29.LEAKED', (string) $this->upload->last_error);
        $this->assertStringNotContainsString('ya29.LEAKED', (string) optional($this->upload->events()->where('action', 'upload')->first())->error_message);
    }

    public function test_un_rate_limit_est_transitoire_et_ne_brule_pas_le_quota(): void
    {
        $project = $this->upload->channel->google_project;

        FakeYoutubeGateway::$failActions['upload'] = new Exception(
            'Rate limit exceeded',
            403,
            null,
            [['domain' => 'global', 'reason' => 'rateLimitExceeded', 'message' => 'rateLimitExceeded']]
        );

        $this->pipeline()->process($this->upload);

        $this->upload->refresh();
        $this->assertTrue($this->upload->hasUnconfirmedUpload(), 'un 403 rate-limit peut avoir reçu la vidéo : pas de retry aveugle');
        $this->assertNotSame(Upload::STATUS_SKIPPED, $this->upload->status, 'un rate-limit n\'est PAS un épuisement de quota');

        $usage = QuotaUsage::query()->where('google_project', $project)->first();
        $this->assertNull($usage, 'aucune ligne 10 000 unités inventée pour une simple limite de débit');
        $this->assertTrue(app(QuotaService::class)->canUpload($project)[0], 'la chaîne peut réessayer');

        $event = $this->upload->events()->where('action', 'upload')->firstOrFail();
        $this->assertSame('upload_unconfirmed', $event->error_code);
        $this->assertStringContainsString('Rate limit exceeded', (string) $event->error_message);
    }

    public function test_un_quota_exceeded_sur_le_commentaire_ne_figurant_pas_les_10000_unites(): void
    {
        $project = $this->upload->channel->google_project;

        FakeYoutubeGateway::$failActions['comment'] = new Exception(
            'The request cannot be completed because you have exceeded your quota.',
            403,
            null,
            [['domain' => 'youtube.quota', 'reason' => 'quotaExceeded', 'message' => 'quotaExceeded']]
        );

        $this->pipeline()->process($this->upload);

        $this->upload->refresh();
        $this->assertSame(Upload::STATUS_PUBLISHED, $this->upload->status, 'une étape non bloquante ne doit pas annuler la publication');
        $this->assertSame('failed', $this->upload->comment_status);

        $usage = QuotaUsage::query()->where('google_project', $project)->firstOrFail();
        $this->assertSame(QuotaService::COST_THUMBNAIL + QuotaService::COST_CAPTION, (int) $usage->units_used, 'seules les étapes réussies sont facturées');
        $this->assertSame(1, (int) $usage->uploads_count);
        $this->assertLessThan(QuotaService::DAILY_UNITS, (int) $usage->units_used, 'le compteur local ne doit pas être forcé à 10 000');
    }
}
