<?php

namespace Tests\Support;

use App\Models\Channel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * REPLIQUE DE TEST de la table `narration_jobs` de L3.
 *
 * En base de TEST uniquement (SQLite en mémoire) : la vraie base
 * partagée `joboffers` n'est JAMAIS touchée par la suite de tests.
 * Cette réplique reprend exactement les colonnes que L4 lit
 * (voir App\Services\L4\L3Reader::COMPLETED_SQL).
 */
trait CreatesL3Tables
{
    protected function createL3Tables(): void
    {
        Schema::create('narration_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('status', 32)->default('completed');
            $table->string('video_status', 32)->default('completed');
            $table->string('language', 12)->default('fr');
            $table->text('meta')->nullable();
            $table->string('title')->nullable();
            $table->string('video_path')->nullable();
            $table->string('thumbnail_path')->nullable();
            $table->string('transcript_path')->nullable();
            $table->string('youtube_title')->nullable();
            $table->text('youtube_description')->nullable();
            $table->text('youtube_tags')->nullable();
            $table->timestamp('youtube_generated_at')->nullable();
        });
    }

    /**
     * Insère un job L3 « complété » et retourne son id.
     */
    protected function seedL3Job(array $attributes = []): int
    {
        $attributes = array_merge([
            'status' => 'completed',
            'video_status' => 'completed',
            'language' => 'fr',
            'meta' => json_encode([
                'offer_url' => 'https://example.com/offre/123',
                'render_theme' => 'moderne-bleu',
                'variant' => 'fr',
            ]),
            'title' => 'Développeur Laravel — Casablanca',
            'video_path' => 'videos/job.mp4',
            'thumbnail_path' => 'thumbs/job.jpg',
            'transcript_path' => 'transcripts/job.srt',
            'youtube_title' => 'Développeur Laravel H/F — Casablanca | Dream Job',
            'youtube_description' => "Description L3 (source de vérité).\nPostulez : https://example.com/offre/123 #Emploi",
            'youtube_tags' => json_encode(['emploi', 'laravel', 'casablanca', 'maroc']),
            'youtube_generated_at' => now()->subHour(),
        ], $attributes);

        // Les jobs "complétés" doivent référencer un artefact réellement
        // exploitable : L4 exige désormais un MP4 valide (FFprobe inclus).
        // Les tests qui veulent un artefact absent/corrompu fournissent
        // explicitement leur propre `video_path` et leur propre fichier.
        if (($attributes['video_path'] ?? null) === 'videos/job.mp4') {
            $base = $this->fakeL3Storage();
            @mkdir($base.'/videos', 0777, true);
            if (! is_file($base.'/videos/job.mp4')) {
                copy(__DIR__.'/../Fixtures/mp4/valid_av.mp4', $base.'/videos/job.mp4');
            }
        }

        return DB::table('narration_jobs')->insertGetId($attributes);
    }

    /**
     * Empreinte du contenu de narration_jobs (acceptation n°3 : aucune
     * écriture ne doit modifier la table).
     */
    protected function l3Checksum(): string
    {
        return sha1(json_encode(
            DB::table('narration_jobs')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()
        ));
    }

    protected function connectChannel(string $code = 'fr'): Channel
    {
        $channel = Channel::query()->where('code', $code)->firstOrFail();
        $channel->access_token = 'ya29.test-access-token';
        $channel->refresh_token = '1//test-refresh-token';
        $channel->token_expires_at = now()->addHour();
        $channel->save();

        return $channel;
    }
}
