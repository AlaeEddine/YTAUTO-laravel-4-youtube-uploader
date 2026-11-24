<?php

namespace App\Services\L4;

use App\Exceptions\L4Exception;
use App\Jobs\ProcessUploadJob;
use App\Models\Channel;
use App\Models\Upload;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Facades\DB;

/**
 * Orchestration des dispatches d'uploads (queue l4-database).
 */
class UploadService
{
    /** Dispatch d'un upload sur la file dédiée L4 (jamais la file commune). */
    public function dispatch(Upload $upload): PendingDispatch
    {
        return ProcessUploadJob::dispatch($upload->id, $upload->channel_id)
            ->onConnection('l4-database');
    }

    /**
     * Reprise AUTOMATIQUE après `YT_PIPELINE_PAUSED=1`.
     *
     * Pendant l'arrêt d'urgence, `ProcessUploadJob` est consommé par le worker
     * puis ressort sans écrire youtube_video_id : l'upload reste `pending`,
     * mais son job a disparu de la file. Sans ce rattrapage, lever la pause ne
     * produisait AUCUN upload : la vidéo restait coincée indéfiniment.
     *
     * Conditions volontairement strictes (aucun doublon, aucun upload sauvage)
     *  - le drapeau d'urgence est levé ;
     *  - statut `pending`, aucune ligne active dans `l4_jobs` pour cet upload ;
     *  - la chaîne est active et connectée (refresh_token présent) ;
     *  - un événement `pipeline_paused` prouve que le job a été absorbé par la
     *    pause (les uploads en attente d'OAuth ne sont donc pas touchés).
     */
    public function dispatchPendingAfterPause(?callable $log = null): int
    {
        if (config('youtube.paused')) {
            return 0;
        }

        $queued = $this->queuedUploadIds();
        $count = 0;

        Upload::query()
            ->where('status', Upload::STATUS_PENDING)
            ->orderBy('id')
            ->each(function (Upload $upload) use (&$queued, &$count, $log): void {
                $id = (int) $upload->id;

                if (in_array($id, $queued, true)) {
                    return;
                }

                $channel = $upload->channel;

                if ($channel === null || ! $channel->is_active || ! $channel->refresh_token) {
                    return;
                }

                $wasPaused = $upload->events()
                    ->where('action', 'upload')
                    ->where('error_code', 'pipeline_paused')
                    ->exists();

                if (! $wasPaused) {
                    return;
                }

                $this->dispatch($upload);
                // Mémoire locale : l4:sync peut passer plusieurs fois pendant
                // que le job n'est pas encore visible dans la table.
                $queued[] = $id;
                $count++;

                $log && $log("Upload #{$id} : re-dispatch après levée de l'arrêt d'urgence.");
            });

        return $count;
    }

    /**
     * Dispatch d'un upload déjà uploadé sur YouTube, uniquement s'il n'y a
     * pas déjà un job pour lui (reprise d'enrichissement miniature/SRT).
     */
    public function dispatchIfIdle(Upload $upload): bool
    {
        if (in_array((int) $upload->id, $this->queuedUploadIds(), true)) {
            return false;
        }

        $this->dispatch($upload);

        return true;
    }

    /** IDs des uploads déjà présents dans la file L4 (jobs actifs ou réservés). */
    private function queuedUploadIds(): array
    {
        $connection = (string) (config('queue.connections.l4-database.connection') ?: config('database.default'));
        $table = (string) config('queue.connections.l4-database.table', 'l4_jobs');

        try {
            $rows = DB::connection($connection)->table($table)->select(['id', 'payload'])->get();
        } catch (\Throwable) {
            return []; // table de file absente : ne jamais bloquer la sync
        }

        $ids = [];

        foreach ($rows as $row) {
            $payload = json_decode((string) $row->payload, true);
            $command = (string) (is_array($payload) ? ($payload['data']['command'] ?? '') : '');

            if ($command === '' || ! str_contains($command, 'ProcessUploadJob')) {
                continue;
            }

            $job = @unserialize($command, ['allowed_classes' => [ProcessUploadJob::class]]);

            if ($job instanceof ProcessUploadJob) {
                $ids[] = (int) $job->uploadId;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Relance manuelle (dashboard « Réessayer » ou l4:retry) :
     * remet à zéro les compteurs et re-dispatch.
     */
    public function retry(int $uploadId): Upload
    {
        $upload = Upload::query()->findOrFail($uploadId);

        // published ET scheduled sont des succès terminaux : un retry
        // d'une vidéo programmée la ferait repasser par enrich() puis
        // pourrait écraser sa date de publication.
        if ($upload->hasUnconfirmedUpload()) {
            throw new L4Exception(
                "L'upload #{$upload->id} peut avoir déjà créé une vidéo sur YouTube (réponse perdue). "
                .'Vérifiez la chaîne, notez l\'ID réel puis effacez manuellement le champ last_error avant de réessayer.'
            );
        }

        if ($upload->isTerminalSuccess()) {
            throw new L4Exception(
                "L'upload #{$upload->id} est déjà ".($upload->status === Upload::STATUS_PUBLISHED ? 'publié' : 'programmé').' sur YouTube — aucun retry nécessaire.'
            );
        }

        $upload->status = Upload::STATUS_PENDING;
        $upload->attempts = 0;
        $upload->last_error = null;
        $upload->save();

        $this->dispatch($upload);

        return $upload;
    }

    /**
     * Dispatch de tous les uploads en attente d'une chaîne (après
     * connexion OAuth réussie, par exemple).
     */
    public function dispatchPendingForChannel(Channel $channel): int
    {
        $count = 0;

        Upload::query()
            ->where('channel_id', $channel->id)
            ->where('status', Upload::STATUS_PENDING)
            ->each(function (Upload $upload) use (&$count) {
                $this->dispatch($upload);
                $count++;
            });

        return $count;
    }
}
