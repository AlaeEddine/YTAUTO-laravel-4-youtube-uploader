<?php

namespace App\Console\Commands;

use App\Models\Upload;
use App\Services\L4\Support\SecretScrubber;
use App\Services\L4\UploadService;
use Illuminate\Console\Command;

/**
 * l4:retry {id} — relance d'un upload en échec ou ignoré (quota épuisé,
 * erreur passée) : remise à zéro et re-dispatch.
 */
class RetryCommand extends Command
{
    protected $signature = 'l4:retry {id : Identifiant de l\'upload dans l4_uploads}';

    protected $description = 'Relancer un upload en échec ou ignoré (reset des tentatives + dispatch)';

    public function handle(UploadService $uploads): int
    {
        $id = (int) $this->argument('id');

        $upload = Upload::query()->with('channel')->find($id);

        if ($upload === null) {
            $this->components->error("Aucun upload #{$id} dans l4_uploads.");

            return self::FAILURE;
        }

        if ($upload->isTerminalSuccess()) {
            $this->components->warn("L'upload #{$id} est déjà ".($upload->status === Upload::STATUS_PUBLISHED ? 'publié' : 'programmé')." : {$upload->youtube_url}");

            return self::SUCCESS;
        }

        try {
            $upload = $uploads->retry($id);
        } catch (\Throwable $e) {
            $this->components->error(SecretScrubber::clean($e->getMessage()));

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Upload #%d (job L3 #%d, chaîne %s) relancé — statut : %s.',
            $upload->id, $upload->narration_job_id, $upload->channel->code, $upload->status
        ));

        return self::SUCCESS;
    }
}
