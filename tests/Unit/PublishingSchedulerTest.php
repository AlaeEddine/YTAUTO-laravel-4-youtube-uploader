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
        UploadSlot::create([
            'channel_id' => $this->channel()->id,
            'weekday' => 3, // mercredi (0 = dimanche)
            'time_of_day' => '18:30',
        ]);

        [$privacy, $publishAt] = app(PublishingScheduler::class)->resolve($this->channel());

        $this->assertSame('private', $privacy);
        $this->assertNotNull($publishAt);
        // stocké en UTC = 17:30 UTC quand Casablanca est à UTC+1
        $this->assertSame('2026-11-18 17:30:00', $publishAt->format('Y-m-d H:i:s'));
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

    public function test_creneaux_par_defaut_une_fois_par_jour_et_par_chaine(): void
    {
        $this->assertSame(7, UploadSlot::query()->where('channel_id', $this->channel('fr')->id)->count());
        $this->assertSame(7, UploadSlot::query()->where('channel_id', $this->channel('ar')->id)->count());
        $this->assertSame(1, UploadSlot::query()->where('channel_id', $this->channel('fr')->id)->distinct()->count('time_of_day'));
        $this->assertSame(1, (int) config('youtube.scheduling.max_per_channel_per_day'));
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
