<?php

namespace App\Services\L4;

use App\Exceptions\L4Exception;
use App\Jobs\ProcessUploadJob;
use App\Models\Channel;
use App\Models\Upload;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Orchestration des dispatches d'uploads (queue l4-database).
 */
class UploadService
{
    /**
     * Dispatch d'un upload sur la file dédiée L4 (jamais la file commune).
     *
     * Frontière de confiance : un seul job actif par upload, jamais de
     * réservation ni de dispatch pour un ID YouTube déjà obtenu, et aucun
     * re-dispatch d'un « upload non confirmé » sans intervention humaine.
     * La validation MP4 elle-même reste dans UploadPipeline::process().
     */
    public function dispatch(Upload $upload): PendingDispatch
    {
        $upload->refresh();

        if (in_array((int) $upload->id, $this->queuedUploadIds(), true)) {
            throw new L4Exception("L'upload #{$upload->id} possède déjà un job actif dans la file L4 — aucun double dispatch.");
        }

        if ($upload->hasUnconfirmedUpload()) {
            throw new L4Exception(
                "L'upload #{$upload->id} peut avoir déjà créé une vidéo sur YouTube (réponse perdue). "
                .'Vérifiez la chaîne avant tout nouveau dispatch.'
            );
        }

        // Un ID YouTube interdit TOUJOURS un second upload. Le dispatch n'est
        // autorisé que pour terminer des enrichissements réellement en attente.
        if ($upload->youtube_video_id && ! $upload->hasPendingEnrichment()) {
            throw new L4Exception("L'upload #{$upload->id} possède déjà un ID YouTube et aucun enrichissement en attente — aucun dispatch.");
        }

        /** @var PublishingScheduler $scheduler */
        $scheduler = app(PublishingScheduler::class);
        $at = ($upload->publish_at ?? $upload->published_at ?? $upload->created_at ?? now())->copy();

        return $scheduler->withCadenceLock($at, function () use ($upload, $scheduler) {
            $fresh = Upload::query()->with('channel')->lockForUpdate()->find($upload->id);
            $target = $fresh ?? $upload;

            if (in_array((int) $target->id, $this->queuedUploadIds(), true)) {
                throw new L4Exception("L'upload #{$target->id} possède déjà un job actif dans la file L4 — aucun double dispatch.");
            }

            if ($target->youtube_video_id) {
                if (! $target->hasPendingEnrichment()) {
                    throw new L4Exception("L'upload #{$target->id} possède déjà un ID YouTube et aucun enrichissement en attente — aucun dispatch.");
                }

                // Reprise d'enrichissement : aucun quota d'upload, aucune
                // réservation de créneau, aucun changement de statut.
                return ProcessUploadJob::dispatch($target->id, $target->channel_id)
                    ->onConnection('l4-database');
            }

            if (in_array($target->status, [Upload::STATUS_UPLOADING, Upload::STATUS_PROCESSING], true)) {
                // Réservation/orphelin sans ID : le pipeline revalidera et
                // refusera tout appel YouTube si l'artefact est invalide.
                return ProcessUploadJob::dispatch($target->id, $target->channel_id)
                    ->onConnection('l4-database');
            }

            if ($target->isTerminalSuccess()) {
                throw new L4Exception("L'upload #{$target->id} est déjà traité avec succès — aucun dispatch.");
            }

            $guard = $scheduler->guardUpload($target);
            if (! ($guard['ok'] ?? false)) {
                $reason = (string) ($guard['reason'] ?? 'Cadence interne refusée.');
                $target->status = Upload::STATUS_SKIPPED;
                $target->last_error = $reason;
                $target->save();
                Log::warning('[l4.cadence] dispatch refusé', ['upload_id' => $target->id, 'reason' => $reason]);
                throw new L4Exception($reason);
            }

            // Réservation atomique: rend le slot/capacité visible aux autres workers
            // avant de quitter le verrou cadence.
            $previousStatus = $target->status;
            $target->status = Upload::STATUS_UPLOADING;
            $target->save();

            try {
                return ProcessUploadJob::dispatch($target->id, $target->channel_id)
                    ->onConnection('l4-database');
            } catch (\Throwable $e) {
                // Crash/erreur entre réservation et dispatch effectif: rollback sûr.
                $freshAfter = Upload::query()->find($target->id);
                if ($freshAfter && $freshAfter->status === Upload::STATUS_UPLOADING && ! $freshAfter->youtube_video_id) {
                    $freshAfter->status = in_array($previousStatus, [Upload::STATUS_PENDING, Upload::STATUS_FAILED, Upload::STATUS_SKIPPED], true)
                        ? $previousStatus
                        : Upload::STATUS_PENDING;
                    $freshAfter->last_error = 'Dispatch échoué après réservation: '.mb_substr($e->getMessage(), 0, 500);
                    $freshAfter->save();
                }
                throw $e;
            }
        });
    }

    /**
     * @return array{ok:bool,reason:?string}
     */
    public function dispatchSafely(Upload $upload): array
    {
        try {
            $this->dispatch($upload);
            return ['ok' => true, 'reason' => null];
        } catch (L4Exception $e) {
            return ['ok' => false, 'reason' => $e->getMessage()];
        }
    }

    /**
     * Garde cadence interne (2/chaîne/jour, 4/jour total, 1/slot/chaîne).
     * Vérification non-atomique legacy; préférer dispatch() qui verrouille.
     */
    private function assertCadenceAllowsDispatch(Upload $upload): void
    {
        $upload->refresh();
        if ($upload->youtube_video_id || $upload->isTerminalSuccess()) {
            return;
        }
        $scheduler = app(PublishingScheduler::class);
        $guard = $scheduler->guardUploadAtomic($upload);
        if (! ($guard['ok'] ?? false)) {
            $reason = (string) ($guard['reason'] ?? 'Cadence interne refusée.');
            $upload->status = Upload::STATUS_SKIPPED;
            $upload->last_error = $reason;
            $upload->save();
            Log::warning('[l4.cadence] dispatch refusé', ['upload_id' => $upload->id, 'reason' => $reason]);
            throw new L4Exception($reason);
        }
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

                $result = $this->dispatchSafely($upload);
                if (! $result['ok']) {
                    $log && $log("Upload #{$id} : re-dispatch après pause refusé — {$result['reason']}");
                    return;
                }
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

        $previousStatus = $upload->status;
        $previousError = $upload->last_error;
        $upload->status = Upload::STATUS_PENDING;
        $upload->attempts = 0;
        $upload->last_error = null;
        $upload->save();

        $result = $this->dispatchSafely($upload);
        if (! $result['ok']) {
            $upload->refresh();
            if ($upload->status === Upload::STATUS_PENDING) {
                $upload->status = $previousStatus;
                $upload->last_error = $previousError;
                $upload->save();
            }
            throw new L4Exception((string) $result['reason']);
        }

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
                $result = $this->dispatchSafely($upload);
                if ($result['ok']) {
                    $count++;
                }
            });

        return $count;
    }
}
