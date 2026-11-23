<?php

namespace Tests\Feature;

use App\Exceptions\L4Exception;
use App\Exceptions\L4OAuthException;
use App\Models\Channel;
use App\Models\Upload;
use App\Models\UploadEvent;
use App\Services\L4\Google\ClientFactory;
use App\Services\L4\Google\TokenManager;
use App\Services\L4\Google\YoutubeGatewayFactory;
use App\Services\L4\UploadService;
use Google\Client as GoogleClient;
use Tests\TestCase;

/**
 * Non-régressions des défauts trouvés lors de l'audit L1→L4.
 * Aucun appel réseau : passerelle factice et client Google simulé.
 */
final class SafetyRegressionsTest extends TestCase
{
    public function test_arret_durgence_bloque_la_fabrique_de_passerelles(): void
    {
        config(['youtube.paused' => true]);

        $factory = new YoutubeGatewayFactory($this->createMock(TokenManager::class));

        $this->expectException(L4Exception::class);
        $this->expectExceptionMessage('YT_PIPELINE_PAUSED=1');

        $factory->for(Channel::query()->where('code', 'fr')->firstOrFail());
    }

    public function test_arret_durgence_bloque_le_rafraichissement_oauth(): void
    {
        config(['youtube.paused' => true]);

        $channel = Channel::query()->where('code', 'fr')->firstOrFail();
        $before = $channel->token_expires_at?->getTimestamp();

        $this->artisan('l4:token:refresh')->assertSuccessful();

        $this->assertSame($before, $channel->refresh()->token_expires_at?->getTimestamp());
        $this->assertSame(0, UploadEvent::query()->where('action', 'token_refresh')->count());
    }

    public function test_retry_refuse_une_video_deja_programmee(): void
    {
        $upload = Upload::create([
            'channel_id' => Channel::query()->where('code', 'fr')->firstOrFail()->id,
            'narration_job_id' => 771,
            'language' => 'fr',
            'title' => 'Deja programmee',
            'video_path_l3' => 'videos/v.mp4',
            'status' => Upload::STATUS_SCHEDULED,
            'youtube_video_id' => 'ABCDEFGHIJK',
            'publish_at' => now()->addDay(),
        ]);

        try {
            app(UploadService::class)->retry($upload->id);
            $this->fail('Un retry sur une vidéo programmée doit être refusé.');
        } catch (L4Exception $e) {
            $this->assertStringContainsString('programmé', $e->getMessage());
        }

        $this->assertSame(Upload::STATUS_SCHEDULED, $upload->refresh()->status);
    }

    public function test_token_expire_utilise_la_nouvelle_date_apres_refresh(): void
    {
        $channel = Channel::query()->where('code', 'fr')->firstOrFail();
        $channel->forceFill([
            'access_token' => 'ancien-token',
            'refresh_token' => 'refresh-token-de-test',
            'token_expires_at' => now()->subHour(),
        ])->save();

        $google = $this->createMock(GoogleClient::class);
        $google->expects($this->once())
            ->method('fetchAccessTokenWithRefreshToken')
            ->with('refresh-token-de-test')
            ->willReturn(['access_token' => 'nouveau-token', 'expires_in' => 3600]);
        $google->expects($this->once())
            ->method('setAccessToken')
            ->with($this->callback(static function (array $token): bool {
                return $token['access_token'] === 'nouveau-token'
                    && $token['expires_in'] > 3500; // pas 60 s sur une ancienne date expirée
            }));

        $clients = $this->createMock(ClientFactory::class);
        $clients->method('create')->willReturn($google);

        (new TokenManager($clients))->authenticatedClient($channel);

        $this->assertSame('nouveau-token', $channel->refresh()->access_token);
    }

    public function test_un_refresh_token_empar_ancien_client_donne_la_consigne_de_reconnexion(): void
    {
        $channel = Channel::query()->where('code', 'fr')->firstOrFail();
        $channel->forceFill([
            'access_token' => 'ancien-token',
            'refresh_token' => 'refresh-token-de-lancien-projet',
            'token_expires_at' => now()->subHour(),
        ])->save();

        $google = $this->createMock(GoogleClient::class);
        $google->method('fetchAccessTokenWithRefreshToken')
            ->willReturn(['error' => 'unauthorized_client']);

        $clients = $this->createMock(ClientFactory::class);
        $clients->method('create')->willReturn($google);

        try {
            (new TokenManager($clients))->authenticatedClient($channel);
            $this->fail('Un refresh token émis par un autre projet doit être signalé.');
        } catch (L4OAuthException $e) {
            $this->assertStringContainsString('unauthorized_client', $e->getMessage());
            $this->assertStringContainsString('l4:auth fr', $e->getMessage());
        }

        $event = UploadEvent::query()->where('action', 'token_refresh')->latest('id')->firstOrFail();
        $this->assertStringContainsString('unauthorized_client', (string) $event->error_message);
    }
}
