<?php

namespace App\Console\Commands;

use App\Services\L4\Social\SocialPublishingService;
use Illuminate\Console\Command;

/**
 * l4:social:publish — publication/rattrapage des réseaux sociaux.
 *
 * Sans argument : passe complète (mêmes règles que l4:sync) — crée les
 * posts manquants des vidéos YouTube réellement publiées (FR vers les
 * comptes FR de chaque réseau, AR vers les comptes AR), re-dispatch les
 * posts bloqués, suit l'état asynchrone TikTok.
 *
 * Options :
 *  --upload=ID    : ne traite que cet upload YouTube (publication sociale
 *                  immédiate, même si le worker n'est pas encore passé) ;
 *  --retry=ID     : relance un post précis (l4_social_posts.id).
 */
class SocialPublishCommand extends Command
{
    protected $signature = 'l4:social:publish
        {--upload= : Traiter uniquement cet upload YouTube (id l4_uploads)}
        {--retry= : Relancer un post précis (id l4_social_posts)}';

    protected $description = 'Publier/rattraper la diffusion sociale des vidéos YouTube (Facebook, TikTok, Instagram, LinkedIn — FR et AR)';

    public function handle(SocialPublishingService $publisher): int
    {
        if (! (bool) config('social.enabled', true)) {
            $this->components->warn('Publication sociale désactivée (L4_SOCIAL_ENABLED=false) : YouTube seul est actif.');

            return self::SUCCESS;
        }

        if ((string) config('social.gateway') === 'fake') {
            $this->components->warn('MODE SIMULATION (SOCIAL_GATEWAY=fake) : aucune vidéo ne sera réellement envoyée aux réseaux.');
        }

        $retryId = (int) $this->option('retry');

        if ($retryId > 0) {
            try {
                $post = $publisher->retry($retryId);
            } catch (\Throwable $e) {
                $this->components->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info("Post #{$post->id} ({$post->platformLabel()} ".strtoupper($post->locale).') relancé sur la file l4-database.');

            return self::SUCCESS;
        }

        $uploadId = (int) $this->option('upload');

        if ($uploadId > 0) {
            $upload = \App\Models\Upload::query()->find($uploadId);

            if ($upload === null) {
                $this->components->error("Upload #{$uploadId} introuvable.");

                return self::FAILURE;
            }

            if (! $upload->isTerminalSuccess() || ! $upload->youtube_video_id) {
                $this->components->error("L'upload #{$uploadId} n'est pas encore réellement publié sur YouTube (statut {$upload->status}) — aucune diffusion sociale.");

                return self::FAILURE;
            }

            $created = $publisher->registerForUpload($upload);

            if ($created === 0) {
                $this->info('Aucun post à créer : soit toutes les plateformes configurées ont déjà leur post, soit aucune plateforme '.strtoupper($upload->languageCode())." n'est configurée (l4:doctor liste ce qui manque).");
            } else {
                $this->info("{$created} post(s) créé(s) et dispatché(s) pour l'upload #{$uploadId} (".strtoupper($upload->languageCode()).').');
            }

            return self::SUCCESS;
        }

        $stats = $publisher->pass(fn (string $message) => $this->line(' '.$message));

        $this->newLine();
        $this->components->twoColumnDetail('Posts créés (et dispatchés)', (string) $stats['created']);
        $this->components->twoColumnDetail('Posts bloqués re-dispatchés', (string) $stats['redispatched']);
        $this->components->twoColumnDetail('Posts TikTok suivis (asynchrone)', (string) $stats['polished']);

        if ($stats['created'] === 0 && $stats['redispatched'] === 0 && $stats['polished'] === 0) {
            $this->components->info('Rien à faire : toutes les vidéos publiées sont à jour sur les réseaux configurés.');
        }

        return self::SUCCESS;
    }
}
