<?php

namespace Tests\Unit;

use App\Models\QuotaUsage;
use App\Services\L4\QuotaService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class QuotaServiceTest extends TestCase
{
    public function test_les_couts_sont_ceux_de_la_doc_officielle_2026(): void
    {
        $this->assertSame(10000, QuotaService::DAILY_UNITS);
        $this->assertSame(100, QuotaService::UPLOAD_DAILY_LIMIT);
        $this->assertSame(1, QuotaService::COST_UPLOAD, 'videos.insert coûte 1 unité depuis le 04/12/2025');
        $this->assertSame(50, QuotaService::COST_THUMBNAIL);
        $this->assertSame(400, QuotaService::COST_CAPTION);
        $this->assertSame(50, QuotaService::COST_PLAYLIST);
        $this->assertSame(50, QuotaService::COST_COMMENT);
        $this->assertSame(550, QuotaService::COST_PER_VIDEO);
        $this->assertSame(4, QuotaService::MAX_UPLOADS_PER_DAY);
    }

    public function test_upload_autorise_avec_quota_neuf(): void
    {
        [$ok, $reason] = app(QuotaService::class)->canUpload('dreamjob-youtube-fr');

        $this->assertTrue($ok, $reason);
        $this->assertSame('', $reason);
    }

    public function test_hard_stop_quand_il_reste_moins_de_550_unites(): void
    {
        QuotaUsage::create([
            'google_project' => 'dreamjob-youtube-fr',
            'usage_date' => QuotaService::quotaDate(),
            'units_used' => 9800, // il reste 200 < 550
            'uploads_count' => 1,
        ]);

        [$ok, $reason] = app(QuotaService::class)->canUpload('dreamjob-youtube-fr');

        $this->assertFalse($ok);
        $this->assertStringContainsString('Quota insuffisant', $reason);
        $this->assertStringContainsString('200 unités restantes', $reason);
        $this->assertStringNotContainsString('2 150', $reason);
    }

    public function test_hard_stop_apres_4_uploads_du_jour(): void
    {
        QuotaUsage::create([
            'google_project' => 'dreamjob-youtube-ar',
            'usage_date' => QuotaService::quotaDate(),
            'units_used' => 550,
            'uploads_count' => 4,
        ]);

        [$ok, $reason] = app(QuotaService::class)->canUpload('dreamjob-youtube-ar');

        $this->assertFalse($ok);
        $this->assertStringContainsString('4/4 uploads', $reason);
    }

    public function test_un_upload_ne_consomme_pas_1600_unites_du_pool_commun(): void
    {
        $quota = app(QuotaService::class);

        $quota->recordUpload('dreamjob-youtube-fr');
        $quota->recordUpload('dreamjob-youtube-fr');

        $usage = $quota->usageFor('dreamjob-youtube-fr');
        $this->assertSame(0, (int) $usage->units_used, 'les appels videos.insert ont leur propre bucket');
        $this->assertSame(2, (int) $usage->uploads_count);
    }

    public function test_add_usage_accumule_le_pool_commun_sans_compter_lupload(): void
    {
        $quota = app(QuotaService::class);

        $quota->recordUpload('dreamjob-youtube-fr');
        $quota->addUsage('dreamjob-youtube-fr', QuotaService::COST_CAPTION);
        $quota->addUsage('dreamjob-youtube-fr', QuotaService::COST_THUMBNAIL + QuotaService::COST_PLAYLIST + QuotaService::COST_COMMENT);

        $usage = $quota->usageFor('dreamjob-youtube-fr');
        $this->assertSame(550, (int) $usage->units_used);
        $this->assertSame(1, (int) $usage->uploads_count);
        $this->assertSame(1, QuotaUsage::query()->count(), 'une seule ligne par projet et par jour');
    }

    public function test_les_projets_sont_independants(): void
    {
        $quota = app(QuotaService::class);
        $quota->addUsage('dreamjob-youtube-fr', 9800, 4);

        [$okFr] = $quota->canUpload('dreamjob-youtube-fr');
        [$okAr] = $quota->canUpload('dreamjob-youtube-ar');

        $this->assertFalse($okFr);
        $this->assertTrue($okAr, 'le quota AR est indépendant (projet Google distinct)');
    }

    public function test_un_quota_exceeded_distant_bloque_les_tentatives_suivantes(): void
    {
        $quota = app(QuotaService::class);

        [$ok] = $quota->canUpload('dreamjob-youtube-fr');
        $this->assertTrue($ok);

        $quota->markRemoteExhausted('dreamjob-youtube-fr');

        [$ok, $reason] = $quota->canUpload('dreamjob-youtube-fr');
        $this->assertFalse($ok);
        $this->assertStringContainsString('Quota insuffisant', $reason);
        $this->assertSame(QuotaService::DAILY_UNITS, (int) $quota->usageFor('dreamjob-youtube-fr')->units_used);
        $this->assertSame(0, (int) $quota->usageFor('dreamjob-youtube-fr')->uploads_count, 'aucun upload réel n\'est inventé');
    }

    public function test_epuisement_du_bucket_upload_ne_brule_pas_les_10000_unites(): void
    {
        $quota = app(QuotaService::class);
        $quota->recordUpload('dreamjob-youtube-ar');

        $quota->markRemoteExhausted('dreamjob-youtube-ar', uploadBucket: true);

        $usage = $quota->usageFor('dreamjob-youtube-ar');
        $this->assertSame(0, (int) $usage->units_used, 'le bucket videos.insert est distinct');
        $this->assertSame(QuotaService::maxUploads(), (int) $usage->uploads_count);

        [$ok] = $quota->canUpload('dreamjob-youtube-ar');
        $this->assertFalse($ok);
    }

    public function test_chaque_chaine_a_son_propre_projet_google(): void
    {
        $fr = (string) config('youtube.channels.fr.google_project');
        $ar = (string) config('youtube.channels.ar.google_project');

        $this->assertNotSame('', $fr);
        $this->assertNotSame('', $ar);
        $this->assertNotSame($fr, $ar, 'un seul projet = quota mutualisé entre les deux chaînes');
    }

    public function test_la_date_de_quota_est_au_fuseau_pacific(): void
    {
        $this->assertSame(
            now()->timezone('America/Los_Angeles')->toDateString(),
            QuotaService::quotaDate()
        );
    }

    public static function rechargeProvider(): array
    {
        return [[0], [550]];
    }

    #[DataProvider('rechargeProvider')]
    public function test_resume_reflete_letat(int $units): void
    {
        QuotaUsage::create([
            'google_project' => 'p',
            'usage_date' => QuotaService::quotaDate(),
            'units_used' => $units,
            'uploads_count' => 0,
        ]);

        $summary = app(QuotaService::class)->summary('p');

        $this->assertSame($units, $summary['units_used']);
        $this->assertSame(
            min(QuotaService::maxUploads(), (int) floor((10000 - $units) / 550)),
            $summary['videos_possible']
        );
        $this->assertSame(4, $summary['upload_limit']);
    }
}
