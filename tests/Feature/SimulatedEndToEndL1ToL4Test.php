<?php

namespace Tests\Feature;

use App\Exceptions\L4Exception;
use App\Jobs\ProcessUploadJob;
use App\Models\AnalyticsSnapshot;
use App\Models\DailySelection;
use App\Models\L4State;
use App\Models\Upload;
use App\Models\UploadSlot;
use App\Services\L4\Google\FakeYoutubeGateway;
use App\Services\L4\UploadPipeline;
use App\Services\L4\UploadService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesL3Tables;
use Tests\TestCase;

/**
 * E2E simule L1 -> L2 -> L3 -> L4 -> Analytics, SANS aucune publication
 * ni appel reseau : la passerelle est FakeYoutubeGateway (fournie par TestCase).
 */
final class SimulatedEndToEndL1ToL4Test extends TestCase
{
    use CreatesL3Tables;

    public function test_l1_offer_traverses_l2_l3_l4_and_analytics_without_publication(): void
    {
        $this->createL3Tables();
        $this->createL1AndL2Tables();

        $date = Carbon::parse('2026-12-01', 'Africa/Casablanca')->startOfDay();
        $channel = $this->connectChannel('fr');
        UploadSlot::query()->updateOrCreate([
            'channel_id' => $channel->id,
            'weekday' => $date->dayOfWeek,
            'time_of_day' => '08:00:00',
        ], ['timezone' => 'Africa/Casablanca', 'is_active' => true]);

        // L1 — offre validee, moderee.
        DB::table('job_offers')->insert([
            'id' => 7701,
            'title' => 'Developpeur Laravel — Casablanca',
            'company' => 'Dream Job Test',
            'location' => 'Casablanca',
            'contract_type' => 'CDI',
            'skills' => 'Laravel, PHP',
            'salary_min' => 12000,
            'salary_max' => 18000,
            'salary_periodicity' => 'monthly',
            'salary_currency' => 'MAD',
            'description' => 'Offre de test isolee pour preuve E2E.',
            'published_at' => '2026-11-30 08:00:00',
            'collected_at' => '2026-11-30 08:00:00',
            'application_deadline' => null,
            'source_site_name' => 'test.local',
            'original_url' => 'https://example.test/offre/7701',
            'moderation_status' => 'validated',
            'is_active' => 1,
        ]);

        // L4 selection — une offre selectionnee pour le slot du matin.
        $this->assertSame(0, Artisan::call('l4:select', [
            '--date' => '2026-12-01', '--channel' => 'fr', '--slot' => 1,
        ]));
        $selection = DailySelection::query()->where('channel_code', 'fr')->firstOrFail();
        $this->assertSame(7701, (int) $selection->offer_id);

        // L2 — script editorial simule (aucun appel LLM reel).
        DB::table('generated_scripts')->insert([
            'id' => 8801,
            'offer_id' => 7701,
            'language' => 'fr',
            'title' => 'Developpeur Laravel a Casablanca',
            'script' => 'Script editorial de test, source L1 #7701.',
            'validation_report' => json_encode(['passed' => true]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // L3 — job complet avec pack YouTube et assets simules.
        $video = $this->fakeL3File('videos', 'e2e_7701.mp4', 8192);
        $thumb = $this->fakeL3File('thumbnails', 'e2e_7701.jpg', 4096);
        $srt = $this->fakeL3File('transcripts', 'e2e_7701.srt', 2048);
        $l3Id = $this->seedL3Job([
            'language' => 'fr',
            'title' => 'Developpeur Laravel — Casablanca',
            'video_path' => $video,
            'thumbnail_path' => $thumb,
            'transcript_path' => $srt,
            'youtube_title' => 'Developpeur Laravel Casablanca | Dream Job',
            'youtube_description' => "Description source L3.\nPostulez : https://example.test/offre/7701",
            'youtube_tags' => json_encode(['emploi', 'laravel', 'casablanca']),
            'meta' => json_encode([
                'offer_id' => 7701,
                'generated_script_id' => 8801,
                'variant' => 'fr',
            ]),
        ]);
        $l3Before = $this->l3Checksum();

        // L3 -> L4 — ingestion idempotente.
        L4State::set('last_seen_job_id', '0');
        $this->assertSame(0, Artisan::call('l4:sync'));
        $upload = Upload::query()->where('narration_job_id', $l3Id)->firstOrFail();
        $this->assertSame(Upload::STATUS_UPLOADING, $upload->status);
        $this->assertSame($channel->id, (int) $upload->channel_id);

        // L4 — l4:sync a déjà réservé le créneau et dispatché le job. Un
        // second dispatch doit être refusé (jamais de double envoi YouTube).
        try {
            app(UploadService::class)->dispatch($upload);
            $this->fail('Un second dispatch aurait dû être refusé : job déjà en file L4.');
        } catch (L4Exception) {
            // Comportement attendu : idempotence du dispatch.
        }

        // Traitement réel du job (passerelle simulée).
        (new ProcessUploadJob($upload->id, $channel->id))->handle(app(UploadPipeline::class));

        $upload->refresh();
        $this->assertNotNull($upload->youtube_video_id);
        $this->assertContains($upload->status, [Upload::STATUS_SCHEDULED, Upload::STATUS_PUBLISHED]);
        $this->assertSame($selection->offer_id, 7701);

        // Analytics — snapshot simule, aucune ecriture L3. La publication
        // simulee est volontairement passe pour entrer dans la fenetre API.
        $upload->forceFill([
            'publish_at' => now()->subDay(),
            'published_at' => now()->subDay(),
        ])->save();
        $this->assertSame(0, Artisan::call('l4:analytics:sync'));
        $this->assertGreaterThan(0, AnalyticsSnapshot::query()->where('upload_id', $upload->id)->count());

        $this->assertSame($l3Before, $this->l3Checksum(), 'L3 doit rester en lecture seule');
        $this->assertSame(0, Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0, 'Aucun job L2/L3 cree');
        $this->assertGreaterThan(0, FakeYoutubeGateway::count('upload'));
        $this->assertSame(0, FakeYoutubeGateway::count('setThumbnail'), 'Aucune miniature modifiee');

        // Le pipeline reste simule : aucun ID YouTube reel, aucune URL reelle.
        $this->assertStringStartsWith('FAKE', (string) $upload->youtube_video_id);
    }

    private function createL1AndL2Tables(): void
    {
        Schema::create('job_offers', function (Blueprint $table) {
            $table->id();
            $table->string('title')->nullable();
            $table->string('company')->nullable();
            $table->string('location')->nullable();
            $table->string('contract_type')->nullable();
            $table->text('skills')->nullable();
            $table->unsignedBigInteger('salary_min')->nullable();
            $table->unsignedBigInteger('salary_max')->nullable();
            $table->string('salary_periodicity')->nullable();
            $table->string('salary_currency')->nullable();
            $table->text('description')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('collected_at')->nullable();
            $table->date('application_deadline')->nullable();
            $table->string('source_site_name')->nullable();
            $table->string('original_url')->nullable();
            $table->string('moderation_status')->nullable();
            $table->boolean('is_active')->default(0);
        });

        Schema::create('generated_scripts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('offer_id');
            $table->string('language', 12);
            $table->string('title')->nullable();
            $table->text('script')->nullable();
            $table->text('validation_report')->nullable();
            $table->timestamps();
        });
    }
}
