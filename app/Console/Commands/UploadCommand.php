<?php

namespace App\Console\Commands;

use App\Models\Upload;
use App\Services\L4\Support\SecretScrubber;
use App\Services\L4\UploadService;
use Illuminate\Console\Command;

/**
 * l4:upload {id} — dispatch manuel d'un upload (id de l4_uploads).
 */
class UploadCommand extends Command
{
    protected $signature = 'l4:upload {id : Identifiant de l\'upload dans l4_uploads}';

    protected $description = 'Dispatcher un upload vers la file l4-database';

    public function handle(UploadService $uploads): int
    {
        $id = (int) $this->argument('id');

        $upload = Upload::query()->with('channel')->find($id);

        if ($upload === null) {
            $this->components->error("Aucun upload #{$id} dans l4_uploads.");

            return self::FAILURE;
        }

        if ($upload->status === Upload::STATUS_PUBLISHED) {
            $this->components->warn("L'upload #{$id} est déjà publié : {$upload->youtube_url}");

            return self::SUCCESS;
        }

        $result = $uploads->dispatchSafely($upload);
        if (! $result['ok']) {
            $this->components->error(SecretScrubber::clean((string) $result['reason']));

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Upload #%d (job L3 #%d, chaîne %s) dispatché — statut actuel : %s.',
            $upload->id, $upload->narration_job_id, $upload->channel->code, $upload->status
        ));
        $this->line(' Suivez le traitement avec : php artisan queue:work l4-database');

        return self::SUCCESS;
    }
}
