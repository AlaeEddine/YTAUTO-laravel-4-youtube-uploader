<?php

namespace Tests\Feature;

use App\Models\Channel;
use App\Models\Upload;
use Tests\Support\CreatesL3Tables;
use Tests\TestCase;

/**
 * Dashboard Livewire (UI française, sans authentification).
 */
final class DashboardTest extends TestCase
{
    use CreatesL3Tables;

    public function test_le_dashboard_s_affiche(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('L4');
        $response->assertSee('Dream Job');
        $response->assertSee('Chaîne FR');
        $response->assertSee('Chaîne AR');
        $response->assertSee('File des uploads');
        $response->assertSee('Base <code>joboffers</code> partagée', false);
    }

    public function test_affiche_les_uploads_et_leurs_statuts(): void
    {
        $channel = Channel::query()->where('code', 'fr')->firstOrFail();

        Upload::create([
            'channel_id' => $channel->id,
            'narration_job_id' => 11,
            'language' => 'fr',
            'title' => 'Technicien support — Rabat',
            'video_path_l3' => 'videos/t.mp4',
            'status' => Upload::STATUS_PUBLISHED,
            'youtube_video_id' => 'dQw4w9WgXcQ',
            'meta' => ['render_theme' => 'classique-sombre'],
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('Technicien support — Rabat')
            ->assertSee('Publié')
            ->assertSee('Thème : classique-sombre')
            ->assertSee('https://www.youtube.com/watch?v=dQw4w9WgXcQ');
    }

    public function test_affiche_le_rappel_oauth_quand_la_chaine_nest_pas_connectee(): void
    {
        $this->get('/')->assertOk()->assertSee('Non connectée');
    }

    public function test_pas_dauthentification_requise(): void
    {
        // Aucune route d'authentification (login/register) : l'app est
        // « sans auth » par conception, et le dashboard est public en local.
        $routes = $this->app['router']->getRoutes()->getRoutes();

        foreach ($routes as $route) {
            $this->assertStringNotContainsString('login', $route->uri());
            $this->assertStringNotContainsString('register', $route->uri());
        }

        $this->get('/')->assertOk();
    }
}
