<?php

namespace Tests\Unit;

use App\Models\Channel;
use App\Models\Upload;
use App\Models\UploadSlot;
use App\Services\L4\PublishingScheduler;
use Illuminate\Support\Carbon;
use Tests\TestCase;

final class PublishingSchedulerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Point d'ancrage fixe : mercredi 18/11/2026, 10:00 Casablanca.
        Carbon::setTestNow(Carbon::parse('2026-11-18 10:00:00', 'Africa/Casablanca')->utc());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function channel(string $code = 'fr'): Channel
    {
        return Channel::query()->where('code', $code)->firstOrFail();
    }

    public function test_aucun_creneau_publication_immediate(): void
    {
        // Le peuplement crée des créneaux 18:30 7j/7 : on teste ici une
        // chaîne volontairement SANS créneau.
        UploadSlot::query()->delete();

        [$privacy, $publishAt] = app(PublishingScheduler::class)->resolve($this->channel());

        $this->assertSame('public', $privacy);
        $this->assertNull($publishAt);
    }

    public function test_prochain_creneau_aujourdhui_si_future(): void
    {
        // On isole le test : la cadence par défaut contient déjà 4 heures/jour.
        UploadSlot::query()->delete();

        UploadSlot::create([
            'channel_id' => $this->channel()->id,
            'weekday' => 3, // mercredi (0 = dimanche)
            'time_of_day' => '20:00',
        ]);

        [$privacy, $publishAt] = app(PublishingScheduler::class)->resolve($this->channel());

        $this->assertSame('private', $privacy);
        $this->assertNotNull($publishAt);
        // stocké en UTC = 17:30 UTC quand Casablanca est à UTC+1
        $this->assertSame('2026-11-18 19:00:00', $publishAt->format('Y-m-d H:i:s'));
    }

    public function test_creneau_passe_aujourdhui_reporte_au_mercredi_suivant(): void
    {
        // Créneaux du peuplement retirés : seul le créneau 08:00 compte.
        UploadSlot::query()->delete();

        UploadSlot::create([
            'channel_id' => $this->channel()->id,
            'weekday' => 3,
            'time_of_day' => '08:00', // déjà passé (il est 10:00)
        ]);

        $slot = app(PublishingScheduler::class)->nextSlot($this->channel());

        $this->assertNotNull($slot);
        $this->assertSame('2026-11-25 07:00:00', $slot->format('Y-m-d H:i:s'), 'mercredi suivant, 08:00 Casablanca (UTC+1)');
    }

    public function test_jour_complet_saute_au_jour_suivant_disponible(): void
    {
        $channel = $this->channel('ar');

        // On isole le test des créneaux par défaut (7j/7) : sinon le créneau
        // du jeudi matin serait choisi avant celui de 12:00.
        UploadSlot::query()->delete();

        UploadSlot::create(['channel_id' => $channel->id, 'weekday' => 3, 'time_of_day' => '18:00']);
        UploadSlot::create(['channel_id' => $channel->id, 'weekday' => 4, 'time_of_day' => '12:00']);

        // 4 uploads déjà programmés mercredi : capacité atteinte
        for ($i = 0; $i < 4; $i++) {
            Upload::create([
                'channel_id' => $channel->id,
                'narration_job_id' => 100 + $i,
                'language' => 'ar',
                'title' => 'V'.$i,
                'video_path_l3' => 'videos/v.mp4',
                'status' => Upload::STATUS_SCHEDULED,
                'publish_at' => Carbon::parse('2026-11-18 18:00:00', 'Africa/Casablanca')->utc(),
            ]);
        }

        $slot = app(PublishingScheduler::class)->nextSlot($channel);

        // jeudi 12:00 Casablanca = 11:00 UTC
        $this->assertSame('2026-11-19 11:00:00', $slot?->format('Y-m-d H:i:s'));
    }

    public function test_publication_immediate_sans_publish_at_bloque_le_jour(): void
    {
        $channel = $this->channel('fr');

        // Ce test verifie le COMPTAGE de published_at : on le place dans
        // l'ancien régime 1 vidéo/jour pour qu'une seule publication suffise.
        config(['youtube.scheduling.max_per_channel_per_day' => 1]);

        UploadSlot::query()->delete();
        UploadSlot::create(['channel_id' => $channel->id, 'weekday' => 3, 'time_of_day' => '18:00']);
        UploadSlot::create(['channel_id' => $channel->id, 'weekday' => 4, 'time_of_day' => '12:00']);

        // Publication immédiate : publish_at reste NULL, seule published_at
        // porte la date. Sans elle dans le comptage, une 2e vidéo partait
        // le même jour.
        Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => 900,
            'language' => 'fr',
            'title' => 'Deja publie',
            'video_path_l3' => 'videos/v.mp4',
            'status' => Upload::STATUS_PUBLISHED,
            'publish_at' => null,
            'published_at' => Carbon::parse('2026-11-18 20:00:00', 'Africa/Casablanca')->utc(),
        ]);

        $slot = app(PublishingScheduler::class)->nextSlot($channel);

        // mercredi complet -> jeudi 12:00 Casablanca = 11:00 UTC
        $this->assertSame('2026-11-19 11:00:00', $slot?->format('Y-m-d H:i:s'));
    }

    public function test_publication_a_minuit_compte_dans_le_jour_suivant_pas_dans_le_precedent(): void
    {
        $channel = $this->channel('fr');

        UploadSlot::query()->delete();
        UploadSlot::create(['channel_id' => $channel->id, 'weekday' => 3, 'time_of_day' => '18:00']);

        // 00:00 Casablanca le 19/11 = 23:00 UTC le 18/11, soit exactement
        // la borne de fin du 18. Avec whereBetween inclusif, cette vidéo
        // bloquait le 18 ET le 19.
        Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => 901,
            'language' => 'fr',
            'title' => 'Minuit',
            'video_path_l3' => 'videos/v.mp4',
            'status' => Upload::STATUS_SCHEDULED,
            'publish_at' => Carbon::parse('2026-11-19 00:00:00', 'Africa/Casablanca')->utc(),
        ]);

        $slot = app(PublishingScheduler::class)->nextSlot($channel);

        $this->assertSame('2026-11-18 17:00:00', $slot?->format('Y-m-d H:i:s'));
    }

    public function test_creneaux_par_defaut_deux_fois_par_jour_et_par_chaine(): void
    {
        $expected = ['10:00:00', '22:00:00'];

        foreach (['fr', 'ar'] as $code) {
            $channelId = $this->channel($code)->id;

            $this->assertSame(
                $expected,
                UploadSlot::query()->where('channel_id', $channelId)->where('is_active', true)
                    ->distinct()->orderBy('time_of_day')->pluck('time_of_day')->all()
            );
            $this->assertGreaterThanOrEqual(14, UploadSlot::query()->where('channel_id', $channelId)->count());
            $this->assertSame(14, UploadSlot::query()->where('channel_id', $channelId)->where('is_active', true)->count());
            $this->assertGreaterThan(0, UploadSlot::query()->where('channel_id', $channelId)->where('is_active', false)->count(), 'Les anciens créneaux restent désactivés, pas supprimés');
            $this->assertSame(
                ['Africa/Casablanca'],
                UploadSlot::query()->where('channel_id', $channelId)
                    ->distinct()->pluck('timezone')->all()
            );
        }

        $this->assertSame(2, (int) config('youtube.scheduling.max_per_channel_per_day'));
        $this->assertSame(4, (int) config('youtube.scheduling.max_per_day_total'));
    }

    public function test_deux_uploads_le_meme_jour_le_troisieme_part_au_jour_suivant(): void
    {
        $channel = $this->channel();

        $slot = app(PublishingScheduler::class)->nextSlot($channel);

        // 10:00 pile : le créneau 10:00 est échu (borne stricte), 22:00 est
        // libre (21:00 UTC).
        $this->assertSame('2026-11-18 21:00:00', $slot?->format('Y-m-d H:i:s'));

        foreach (['10:00', '22:00'] as $i => $time) {
            Upload::create([
                'channel_id' => $channel->id,
                'narration_job_id' => 800 + $i,
                'language' => 'fr',
                'title' => 'V'.$i,
                'video_path_l3' => 'videos/v.mp4',
                'status' => Upload::STATUS_SCHEDULED,
                'publish_at' => Carbon::parse('2026-11-18 '.$time, 'Africa/Casablanca')->utc(),
            ]);
        }

        $slot = app(PublishingScheduler::class)->nextSlot($channel);

        // Jeudi 10:00 Casablanca = 09:00 UTC.
        $this->assertSame('2026-11-19 09:00:00', $slot?->format('Y-m-d H:i:s'));
    }

    public function test_creneau_deja_passe_est_saute(): void
    {
        $channel = $this->channel();

        // Il est 10:00 : le créneau 10:00 est échu, le prochain est 22:00
        // (21:00 UTC).
        $slot = app(PublishingScheduler::class)->nextSlot($channel);

        $this->assertSame('2026-11-18 21:00:00', $slot?->format('Y-m-d H:i:s'));
    }

    public function test_exclude_upload_id_ne_se_compte_pas_lui_meme(): void
    {
        $channel = $this->channel();

        $times = ['10:00', '22:00'];

        foreach ($times as $i => $time) {
            Upload::create([
                'channel_id' => $channel->id,
                'narration_job_id' => 700 + $i,
                'language' => 'fr',
                'title' => 'V'.$i,
                'video_path_l3' => 'videos/v.mp4',
                'status' => Upload::STATUS_SCHEDULED,
                'publish_at' => Carbon::parse('2026-11-18 '.$time, 'Africa/Casablanca')->utc(),
            ]);
        }

        $scheduler = app(PublishingScheduler::class);

        // Jour complet : le 3e part le lendemain à 10:00 (09:00 UTC).
        $this->assertSame(
            '2026-11-19 09:00:00',
            $scheduler->nextSlot($channel)?->format('Y-m-d H:i:s')
        );

        // L'upload exclu est celui de 22:00 : le jour n'est plus complet et
        // le prochain créneau redevient 22:00 (21:00 UTC), pas le lendemain.
        $excluded = Upload::query()->where('narration_job_id', 701)->firstOrFail();

        $this->assertSame(
            '2026-11-18 21:00:00', // 22:00 Casablanca
            $scheduler->nextSlot($channel, null, (int) $excluded->id)?->format('Y-m-d H:i:s')
        );
    }

    public function test_global_daily_cap_blocks_fifth_video(): void
    {
        $fr = $this->channel('fr');
        $ar = $this->channel('ar');

        foreach (['10:00', '22:00'] as $i => $time) {
            Upload::create([
                'channel_id' => $fr->id,
                'narration_job_id' => 900 + $i,
                'language' => 'fr-FR',
                'title' => 'FR'.$i,
                'video_path_l3' => 'videos/v.mp4',
                'status' => Upload::STATUS_SCHEDULED,
                'publish_at' => Carbon::parse('2026-11-18 '.$time, 'Africa/Casablanca')->utc(),
            ]);
            Upload::create([
                'channel_id' => $ar->id,
                'narration_job_id' => 910 + $i,
                'language' => 'ar-MA',
                'title' => 'AR'.$i,
                'video_path_l3' => 'videos/v.mp4',
                'status' => Upload::STATUS_SCHEDULED,
                'publish_at' => Carbon::parse('2026-11-18 '.$time, 'Africa/Casablanca')->utc(),
            ]);
        }

        $slot = app(PublishingScheduler::class)->nextSlot($fr);

        $this->assertSame('2026-11-19 09:00:00', $slot?->format('Y-m-d H:i:s'));
    }

    public function test_slot_collision_is_not_reused_on_same_channel(): void
    {
        $channel = $this->channel('fr');
        UploadSlot::query()->delete();
        UploadSlot::create(['channel_id' => $channel->id, 'weekday' => 3, 'time_of_day' => '20:00', 'is_active' => true, 'timezone' => 'Africa/Casablanca']);

        Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => 950,
            'language' => 'fr-FR',
            'title' => 'Existing',
            'video_path_l3' => 'videos/v.mp4',
            'status' => Upload::STATUS_PENDING,
            'publish_at' => Carbon::parse('2026-11-18 20:00:00', 'Africa/Casablanca')->utc(),
        ]);

        $slot = app(PublishingScheduler::class)->nextSlot($channel);
        $this->assertSame('2026-11-25 19:00:00', $slot?->format('Y-m-d H:i:s'));
    }

    public function test_guard_upload_rejects_global_cap_and_slot_collision(): void
    {
        $fr = $this->channel('fr');
        $ar = Channel::firstWhere('code', 'ar') ?? Channel::create([
            'code' => 'ar', 'label' => 'AR', 'timezone' => 'Africa/Casablanca', 'language' => 'ar',
            'youtube_channel_id' => 'UC_AR_TEST', 'google_project' => 'p-ar', 'default_privacy' => 'private', 'is_active' => true,
        ]);
        UploadSlot::query()->delete();
        foreach ([$fr, $ar] as $ch) {
            UploadSlot::create(['channel_id' => $ch->id, 'weekday' => 2, 'time_of_day' => '08:00', 'is_active' => true, 'timezone' => 'Africa/Casablanca']);
            UploadSlot::create(['channel_id' => $ch->id, 'weekday' => 2, 'time_of_day' => '20:00', 'is_active' => true, 'timezone' => 'Africa/Casablanca']);
        }
        $day = Carbon::parse('2026-11-18', 'Africa/Casablanca');
        foreach ([['ch' => $fr, 'n' => 1, 't' => '08:00'], ['ch' => $fr, 'n' => 2, 't' => '20:00'], ['ch' => $ar, 'n' => 3, 't' => '08:00'], ['ch' => $ar, 'n' => 4, 't' => '20:00']] as $r) {
            Upload::create(['channel_id' => $r['ch']->id, 'narration_job_id' => 960 + $r['n'], 'language' => 'fr-FR', 'title' => 'T', 'video_path_l3' => 'v.mp4', 'status' => Upload::STATUS_PENDING, 'publish_at' => $day->copy()->setTimeFromTimeString($r['t'])->utc()]);
        }
        $probe = new Upload(['channel_id' => $fr->id, 'narration_job_id' => 970, 'publish_at' => $day->copy()->setTimeFromTimeString('08:00')->utc()]);
        $probe->setRelation('channel', $fr);
        $guard = app(PublishingScheduler::class)->guardUpload($probe);
        $this->assertFalse($guard['ok']);
        $this->assertStringContainsString('Cadence interne', $guard['reason']);
    }

    public function test_programmation_desactivable(): void
    {
        config(['youtube.scheduling.enabled' => false]);
        UploadSlot::create(['channel_id' => $this->channel()->id, 'weekday' => 3, 'time_of_day' => '18:30']);

        [$privacy, $publishAt] = app(PublishingScheduler::class)->resolve($this->channel());

        $this->assertSame('public', $privacy);
        $this->assertNull($publishAt);
    }
}
