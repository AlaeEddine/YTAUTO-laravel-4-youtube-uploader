<?php

namespace Tests\Unit;

use App\Services\L4\Support\SecretScrubber;
use Tests\TestCase;

/**
 * Aucun secret en clair, ni en base ni dans les logs.
 */
final class SecretScrubberTest extends TestCase
{
    public function test_masque_les_jetons_acces_google(): void
    {
        $cleaned = SecretScrubber::clean('Erreur HTTP: ya29.a0ARrdaM-abcDEF123_-.xyz refusé');

        $this->assertStringNotContainsString('ya29.', $cleaned);
        $this->assertStringContainsString('[JETON MASQUÉ]', $cleaned);
    }

    public function test_masque_les_refresh_tokens(): void
    {
        $cleaned = SecretScrubber::clean('refresh 1//0abcDEF-_123456 invalide');

        $this->assertStringNotContainsString('1//0abcDEF', $cleaned);
    }

    public function test_masque_les_cles_api(): void
    {
        $cleaned = SecretScrubber::clean('key=AIzaSyD-1234567890abcdefghij refusée');

        $this->assertStringNotContainsString('AIzaSyD-1234567890abcdefghij', $cleaned);
    }

    public function test_masque_le_json_de_tokens(): void
    {
        $cleaned = SecretScrubber::clean('{"access_token":"ya29.xx","refresh_token":"1//yy","expires_in":3599}');

        $this->assertStringNotContainsString('ya29.xx', $cleaned);
        $this->assertStringNotContainsString('1//yy', $cleaned);
    }

    public function test_masque_les_entetes_bearer(): void
    {
        $cleaned = SecretScrubber::clean('Authorization: Bearer ya29.someTokenValue123 rejeté');

        $this->assertStringNotContainsString('ya29.someTokenValue123', $cleaned);
        $this->assertStringContainsString('Bearer [JETON MASQUÉ]', $cleaned);
    }

    public function test_masque_les_urls_dupload_signees(): void
    {
        $cleaned = SecretScrubber::clean('PUT https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&upload_id=ABC123_secret&key=AIzaSyXx long');

        $this->assertStringNotContainsString('ABC123_secret', $cleaned);
    }

    public function test_tronque_les_messages_trop_longs(): void
    {
        $this->assertSame(200, mb_strlen(SecretScrubber::clean(str_repeat('a', 5000), 200)));
    }
}
