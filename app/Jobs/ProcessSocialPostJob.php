<?php

namespace App\Jobs;

use App\Models\SocialPost;
use App\Services\L4\Social\SocialPublishingService;
use App\Services\L4\Support\SecretScrubber;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Publication d'une vidéo sur un réseau social (file DÉDIÉE l4-database,
 * partagée avec les uploads YouTube — un seul worker L4 suffit).
 *
 * Retries : tries=5, backoff 60/300/900/3600 s. Timeout 3600 s (upload
 * vidéo potentiellement long).
 *
 * Reprise sans doublon : external_id enregistré dès la création côté
 * plateforme => un job rejoué finalise, il ne republie jamais.
 */
class ProcessSocialPostJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var array<int, int> délais de retry en secondes */
    public array $backoff = [60, 300, 900, 3600];

    public int $timeout = 3600;

    public function __construct(
        public int $socialPostId,
    ) {}

    public function handle(SocialPublishingService $publisher): void
    {
        $publisher->process($this->socialPostId);
    }

    /** Échec définitif après épuisement des tentatives. */
    public function failed(\Throwable $e): void
    {
        $post = SocialPost::query()->find($this->socialPostId);

        if ($post === null || $post->status === SocialPost::STATUS_PUBLISHED) {
            return;
        }

        $post->status = SocialPost::STATUS_FAILED;
        $post->last_error = SecretScrubber::clean(
            'Publication sociale abandonnée après épuisement des tentatives : '.$e->getMessage()
        );
        $post->save();
    }
}
