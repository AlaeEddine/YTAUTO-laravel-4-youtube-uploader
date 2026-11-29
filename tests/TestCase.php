<?php

namespace Tests;

use App\Models\Channel;
use App\Services\L4\Google\FakeYoutubeGateway;
use App\Services\L4\Google\YoutubeGateway;
use App\Services\L4\Google\YoutubeGatewayFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Passerelle YouTube SIMULÉE pour toute la suite : aucun appel
        // réseau, aucun quota consommé, comportement vérifiable.
        $this->app->instance(YoutubeGatewayFactory::class, new FakeYoutubeGatewayFactory);
        FakeYoutubeGateway::reset();
    }

    /** Répertoire L3 simulé, stable pour toute la durée du test. */
    protected ?string $l3Base = null;

    protected function fakeL3Storage(): string
    {
        if ($this->l3Base === null) {
            $this->l3Base = sys_get_temp_dir().'/l4-test-l3-'.uniqid();
            @mkdir($this->l3Base, 0777, true);
        }

        config(['youtube.l3_storage_path' => $this->l3Base]);

        return $this->l3Base;
    }

    /** Crée un faux média L3 et retourne son chemin RELATIF. */
    protected function fakeL3File(string $subdir, string $name, int $bytes = 4096): string
    {
        $base = $this->fakeL3Storage();

        @mkdir($base.'/'.$subdir, 0777, true);

        // Les MP4 de test sont de VRAIS fichiers audio/vidéo générés par
        // FFmpeg et vérifiés par FFprobe. Les autres médias restent des
        // octets aléatoires (seule la taille est contrôlée par L4).
        if (str_ends_with(strtolower($name), '.mp4')) {
            copy(__DIR__.'/Fixtures/mp4/valid_av.mp4', "{$base}/{$subdir}/{$name}");
        } else {
            file_put_contents("{$base}/{$subdir}/{$name}", random_bytes($bytes));
        }

        return "{$subdir}/{$name}";
    }
}

/** Fabrique de passerelles simulées (injectée dans les tests). */
class FakeYoutubeGatewayFactory extends YoutubeGatewayFactory
{
    public function __construct()
    {
        // pas de TokenManager : aucun appel OAuth en test
    }

    public function for(Channel $channel): YoutubeGateway
    {
        return new FakeYoutubeGateway($channel);
    }
}
