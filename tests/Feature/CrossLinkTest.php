<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\UploadEvent;
use App\Services\L4\CrossLinkService;
use App\Services\L4\Google\FakeYoutubeGateway;
use Tests\Support\CreatesL3Tables;
use Tests\TestCase;

/**
 * Enrichissement APRÈS upload des descriptions publiées :
 *  - lien croisé FR <-> AR de la même offre (« Regarder en francais » /
 *    « المشاهدة بالعربية »), inséré par AJOUT — jamais un remplacement ;
 *  - le bloc don (« ☕ Soutenez notre mission ! ») reste le DERNIER bloc ;
 *  - réseaux sociaux (section « Suivez Dream Job »), une seule fois ;
 *  - idempotence : un second passage ne modifie plus rien.
 */
final class CrossLinkTest extends TestCase
{
    use CreatesL3Tables;

    private const FR_DONATION = '☕ Soutenez notre mission !';

    private const AR_DONATION = '☕ عاونونا نكملو هاد المبادرة!';

    protected function setUp(): void
    {
        parent::setUp();

        config(['youtube.social' => []]);
    }

    private function service(): CrossLinkService
    {
        return app(CrossLinkService::class);
    }

    /** Crée une vidéo « publiée » sur une chaîne connectée. */
    private function publishedUpload(string $code, string $videoId, string $description, array $meta = []): Upload
    {
        static $jobId = 7000;

        $jobId += 1;
        $channel = $this->connectChannel($code);

        $upload = Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => $jobId,
            'source_ref' => 'l3:narration_jobs:'.$jobId,
            'language' => $code === 'ar' ? 'ar' : 'fr',
            'title' => 'Offre Dream Job',
            'description' => $description,
            'tags' => ['emploi'],
            'video_path_l3' => 'videos/job.mp4',
            'meta' => array_merge(['offer_url' => 'https://example.com/offre/1'], $meta),
            'privacy' => 'public',
            'category_id' => 27,
            'status' => Upload::STATUS_PUBLISHED,
            'youtube_video_id' => $videoId,
            'youtube_url' => 'https://www.youtube.com/watch?v='.$videoId,
            'thumbnail_status' => 'done',
            'caption_status' => 'done',
            'playlist_status' => 'done',
            'comment_status' => 'done',
            'published_at' => now(),
        ]);

        FakeYoutubeGateway::$snippets[$videoId] = [
            'title' => 'Offre Dream Job',
            'description' => $description,
        ];

        return $upload;
    }

    public function test_lien_croise_fr_ar_insere_avant_le_bloc_don(): void
    {
        $fr = $this->publishedUpload('fr', 'VIDFR01', "Offre et détails.\n\n".self::FR_DONATION."\nMerci pour votre confiance ! ❤️\n👉 Soutenez-nous ici : https://whydonate.com/fundraising/dream-job", [
            'offer_id' => '136', 'offer_table' => 'job_offers_published',
        ]);

        $ar = $this->publishedUpload('ar', 'VIDAR01', "العرض والتفاصيل.\n\n".self::AR_DONATION."\nشكراً على ثقتكم وعلى الدعم ديالكم! ❤️", [
            'offer_id' => '136', 'offer_table' => 'job_offers_published',
        ]);

        $enriched = $this->service()->pass();

        $this->assertSame(2, $enriched, 'les deux descriptions sont enrichies');
        $this->assertSame(2, FakeYoutubeGateway::count('update_description'));
        $this->assertSame(2, FakeYoutubeGateway::count('snippet'));

        // Description AR : lien vers la vidéo FR, libellé français.
        $arLive = FakeYoutubeGateway::$snippets['VIDAR01']['description'];
        $frUrl = 'https://www.youtube.com/watch?v=VIDFR01';
        $this->assertStringContainsString('🌍 Regarder en francais : '.$frUrl, $arLive);

        // Le texte d'origine est conservé (AJOUT, pas remplacement).
        $this->assertStringContainsString('العرض والتفاصيل.', $arLive);
        $this->assertStringContainsString(self::AR_DONATION, $arLive);

        // Le lien croisé arrive AVANT le bloc don : le don reste dernier.
        $this->assertLessThan(
            mb_strpos($arLive, self::AR_DONATION),
            mb_strpos($arLive, 'Regarder en francais'),
            'le lien croisé est inséré avant le bloc don'
        );

        // Description FR : lien vers la vidéo AR, libellé arabe.
        $frLive = FakeYoutubeGateway::$snippets['VIDFR01']['description'];
        $arUrl = 'https://www.youtube.com/watch?v=VIDAR01';
        $this->assertStringContainsString('🌍 المشاهدة بالعربية : '.$arUrl, $frLive);
        $this->assertStringContainsString('Offre et détails.', $frLive);
        $this->assertLessThan(
            mb_strpos($frLive, self::FR_DONATION),
            mb_strpos($frLive, 'المشاهدة بالعربية')
        );

        // Événements journalisés + état mémorisé (idempotence).
        $this->assertSame(1, $fr->events()->where('action', 'crosslink')->count());
        $this->assertSame(1, $ar->events()->where('action', 'crosslink')->count());
        $this->assertContains('VIDFR01', (array) $ar->refresh()->meta['crosslinked']);
        $this->assertContains('VIDAR01', (array) $fr->refresh()->meta['crosslinked']);
    }

    public function test_idempotent_un_second_passage_ne_touche_plus_rien(): void
    {
        $this->publishedUpload('fr', 'VIDFR02', "Offre.\n\n".self::FR_DONATION."\nMerci !", [
            'offer_id' => '200',
        ]);

        $this->publishedUpload('ar', 'VIDAR02', "عرض.\n\n".self::AR_DONATION."\nشكراً!", [
            'offer_id' => '200',
        ]);

        $first = $this->service()->pass();
        $this->assertSame(2, $first);
        $this->assertSame(2, FakeYoutubeGateway::count('snippet'));

        $second = $this->service()->pass();

        $this->assertSame(0, $second, 'rien de nouveau à enrichir');
        $this->assertSame(2, FakeYoutubeGateway::count('snippet'), 'aucune lecture supplémentaire : l’état est mémorisé');
        $this->assertSame(2, FakeYoutubeGateway::count('update_description'), 'aucun videos.update supplémentaire');
    }

    public function test_sans_jumelle_aucune_modification(): void
    {
        $this->publishedUpload('fr', 'VIDFR03', "Offre.\n\n".self::FR_DONATION, [
            'offer_id' => '300',
        ]);

        // Pas d'offre 300 côté AR : rien à faire, aucune écriture.
        $enriched = $this->service()->pass();

        $this->assertSame(0, $enriched);
        $this->assertSame(0, FakeYoutubeGateway::count('update_description'));
        $this->assertSame(0, FakeYoutubeGateway::count('snippet'), 'sans section à insérer, même la lecture du snippet est inutile');
    }

    public function test_reseaux_sociaux_ajoutes_une_fois_avant_le_don(): void
    {
        config(['youtube.social' => [
            'facebook' => 'https://facebook.com/dreamjobmaroc',
            'instagram' => 'https://instagram.com/dreamjobmaroc',
        ]]);

        $this->publishedUpload('fr', 'VIDFR04', "Offre.\n\n".self::FR_DONATION."\nMerci ! ❤️");

        $enriched = $this->service()->pass();

        $this->assertSame(1, $enriched);

        $live = FakeYoutubeGateway::$snippets['VIDFR04']['description'];

        $this->assertStringContainsString('🌐 Suivez Dream Job :', $live);
        $this->assertStringContainsString('▸ Facebook : https://facebook.com/dreamjobmaroc', $live);
        $this->assertStringContainsString('▸ Instagram : https://instagram.com/dreamjobmaroc', $live);
        $this->assertLessThan(mb_strpos($live, self::FR_DONATION), mb_strpos($live, 'Suivez Dream Job'), 'les réseaux sociaux passent avant le don');

        // Un second passage n'ajoute pas une deuxième fois la section.
        $this->service()->pass();

        $this->assertSame(1, FakeYoutubeGateway::count('update_description'));
        $this->assertSame(
            1,
            substr_count(FakeYoutubeGateway::$snippets['VIDFR04']['description'], 'Suivez Dream Job'),
            'la section réseaux sociaux n’apparaît qu’une fois'
        );
    }

    public function test_section_arabe_pour_les_videos_arabes(): void
    {
        config(['youtube.social' => ['tiktok' => 'https://tiktok.com/@dreamjobmaroc']]);

        $this->publishedUpload('ar', 'VIDAR04', "عرض.\n\n".self::AR_DONATION);

        $this->service()->pass();

        $live = FakeYoutubeGateway::$snippets['VIDAR04']['description'];

        $this->assertStringContainsString('🌐 تبعوا Dream Job :', $live);
        $this->assertStringContainsString('▸ Tiktok : https://tiktok.com/@dreamjobmaroc', $live);
        $this->assertLessThan(mb_strpos($live, self::AR_DONATION), mb_strpos($live, 'تبعوا Dream Job'));
    }

    public function test_sans_bloc_don_la_section_part_a_la_fin(): void
    {
        config(['youtube.social' => ['x' => 'https://x.com/dreamjobmaroc']]);

        $this->publishedUpload('fr', 'VIDFR05', 'Offre sans bloc don.');

        $this->service()->pass();

        $live = FakeYoutubeGateway::$snippets['VIDFR05']['description'];

        // Les descriptions YouTube utilisent toujours "\n", même sous Windows.
        $this->assertStringEndsWith("🌐 Suivez Dream Job :\n▸ X : https://x.com/dreamjobmaroc", rtrim($live));
        $this->assertStringContainsString('Offre sans bloc don.', $live);
    }

    public function test_uploads_non_publies_ignores(): void
    {
        $channel = $this->connectChannel('fr');

        Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => 555,
            'source_ref' => 'l3:narration_jobs:555',
            'language' => 'fr',
            'title' => 'Offre',
            'description' => 'Offre.',
            'tags' => [],
            'video_path_l3' => 'videos/job.mp4',
            'status' => Upload::STATUS_PENDING,
        ]);

        $this->assertSame(0, $this->service()->pass());
        $this->assertSame(0, FakeYoutubeGateway::count('update_description'));
    }
}
