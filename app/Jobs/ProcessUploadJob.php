<?php

namespace App\Jobs;

use App\Jobs\Middleware\WithoutChannelOverlap;
use App\Models\Upload;
use App\Models\UploadEvent;
use App\Services\L4\Support\SecretScrubber;
use App\Services\L4\UploadPipeline;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Traitement d'un upload L4 sur la file DÉDIÉE `l4-database`.
 *
 * Retries : tries=5, backoff 60/300/900/3600 s (cahier des charges).
 * Timeout : 3600 s (upload resumable potentiellement long).
 * Concurrency : un seul upload à la fois PAR CHAÎNE
 * (middleware WithoutChannelOverlap).
 *
 * Reprise après arrêt brutal SANS doublon :
 *  - retry_after=3900s sur la connexion l4-database (> timeout 3600s) : le
 *    job redevient disponible après un arrêt du worker, jamais en plein vol ;
 *  - youtube_video_id enregistré dès réception => aucun re-upload.
 */
class ProcessUploadJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var array<int, int> délais de retry en secondes */
    public array $backoff = [60, 300, 900, 3600];

    public int $timeout = 3600;

    public function __construct(
        public int $uploadId,
        public int $channelId,
    ) {}

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            new WithoutChannelOverlap($this->channelId),
        ];
    }

    public function handle(UploadPipeline $pipeline): void
    {
        $upload = Upload::query()->find($this->uploadId);

        if ($upload === null) {
            return; // upload supprimé : rien à faire
        }

        $pipeline->process($upload);
    }

    /** Échec définitif après épuisement des tentatives. */
    public function failed(\Throwable $e): void
    {
        $upload = Upload::query()->find($this->uploadId);

        if ($upload === null || $upload->isTerminalSuccess()) {
            return;
        }

        $upload->status = Upload::STATUS_FAILED;
        $upload->last_error = SecretScrubber::clean(
            'Job abandonné après épuisement des tentatives : '.$e->getMessage()
        );
        $upload->save();

        UploadEvent::create([
            'upload_id' => $upload->id,
            'action' => 'upload',
            'attempt' => (int) $upload->attempts,
            'error_code' => 'job_failed',
            'error_message' => $upload->last_error,
            'created_at' => now(),
        ]);
    }
}
