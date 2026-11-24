<?php

namespace Tests\Unit;

use App\Models\Upload;
use App\Services\L4\EnrichmentRetry;
use Google\Service\Exception as GoogleServiceException;
use Illuminate\Support\Carbon;
use Tests\TestCase;

final class EnrichmentRetryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-24 20:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function upload(array $meta = []): Upload
    {
        return new Upload(['meta' => $meta]);
    }

    private function google403(string $message): GoogleServiceException
    {
        return new GoogleServiceException($message, 403, null, [
            ['reason' => 'forbidden', 'message' => $message],
        ]);
    }

    public function test_403_permissions_est_classe_permission_denied(): void
    {
        $e = $this->google403("The authenticated user doesn't have permissions to upload and set custom video thumbnails.");

        $this->assertSame('permission', EnrichmentRetry::classify($e));
        $this->assertSame('permission_denied', EnrichmentRetry::eventCode($e));
    }

    public function test_quota_et_transitoire_differents_de_la_permission(): void
    {
        $quota = new GoogleServiceException('quotaExceeded', 403, null, [
            ['reason' => 'quotaExceeded', 'message' => 'quotaExceeded'],
        ]);

        $this->assertSame('quota', EnrichmentRetry::classify($quota));
        $this->assertSame('quota', EnrichmentRetry::eventCode($quota));
        $this->assertSame('api_error', EnrichmentRetry::eventCode(new \RuntimeException('fichier introuvable')));
    }

    public function test_schedule_une_permission_une_heure_plus_tard_sans_toucher_les_autres_etapes(): void
    {
        $upload = $this->upload(['offer_url' => 'https://example.com/offre', 'render_theme' => 'moderne-bleu']);

        EnrichmentRetry::schedule($upload, 'thumbnail', $this->google403('doesn\'t have permissions'));

        $retry = $upload->meta['enrich_retry']['thumbnail'];
        $this->assertSame(1, $retry['attempts']);
        $this->assertSame('permission', $retry['last_code']);
        $this->assertSame('2026-11-24T21:00:00+00:00', $retry['next_at']);
        $this->assertSame('https://example.com/offre', $upload->meta['offer_url']);
        $this->assertSame('moderne-bleu', $upload->meta['render_theme']);
        $this->assertFalse(EnrichmentRetry::due($upload, 'thumbnail'));
        $this->assertFalse(EnrichmentRetry::due($upload, 'caption'));
    }

    public function test_due_progresse_avec_le_temps_et_s_arrete_a_la_limite(): void
    {
        $upload = $this->upload();

        EnrichmentRetry::schedule($upload, 'thumbnail', $this->google403('doesn\'t have permissions'));
        Carbon::setTestNow(Carbon::parse('2026-11-24 21:00:01', 'UTC'));
        $this->assertTrue(EnrichmentRetry::due($upload, 'thumbnail'));

        $meta = $upload->meta;
        $meta['enrich_retry']['thumbnail']['attempts'] = EnrichmentRetry::MAX_ATTEMPTS;
        $upload->meta = $meta;

        $this->assertFalse(EnrichmentRetry::due($upload, 'thumbnail'), 'aucune boucle infinie');
    }

    public function test_erreur_transitoire_utilise_un_backoff_court(): void
    {
        $upload = $this->upload();

        EnrichmentRetry::schedule($upload, 'caption', new \RuntimeException('HTTP 500', 500));

        $this->assertSame('2026-11-24T20:05:00+00:00', $upload->meta['enrich_retry']['caption']['next_at']);
    }

    public function test_erreur_definitive_et_quota_ne_planifient_rien(): void
    {
        $upload = $this->upload();

        EnrichmentRetry::schedule($upload, 'thumbnail', new \RuntimeException('fichier introuvable'));
        EnrichmentRetry::schedule($upload, 'comment', new GoogleServiceException('quotaExceeded', 403));

        $this->assertNull($upload->meta['enrich_retry'] ?? null);
    }

    public function test_clear_ne_supprime_que_l_etape_reussie(): void
    {
        $upload = $this->upload([
            'enrich_retry' => [
                'thumbnail' => ['attempts' => 2, 'next_at' => now()->toIso8601String(), 'last_code' => 'permission'],
                'caption' => ['attempts' => 1, 'next_at' => now()->toIso8601String(), 'last_code' => 'transient'],
            ],
        ]);

        EnrichmentRetry::clear($upload, 'thumbnail');

        $this->assertArrayNotHasKey('thumbnail', $upload->meta['enrich_retry']);
        $this->assertArrayHasKey('caption', $upload->meta['enrich_retry']);
    }
}
