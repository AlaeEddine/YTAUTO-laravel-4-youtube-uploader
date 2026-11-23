<?php

namespace App\Jobs\Middleware;

use Closure;

/**
 * Un seul upload concurrent PAR CHAÎNE (sémantique WithoutOverlapping
 * appliquée au channel_id).
 *
 * Implémentation : verrou fichier flock() sous
 * storage/framework/locks/ — choisi pour sa robustesse multi-plateforme
 * (Windows/XAMPP + Linux) et sa sécurité en cas de crash : le verrou est
 * détenu par le descripteur de fichier du process ; si le worker est tué
 * en plein upload, l'OS libère le verrou immédiatement (contrairement à
 * un verrou cache avec expiration). SQLite (tests) comme MySQL (prod)
 * sont supportés, sans dépendre d'un driver de cache particulier.
 *
 * Si le verrou est déjà détenu (autre worker sur la même chaîne), le job
 * est relâché avec un délai de 60 s — aucun job n'est perdu.
 */
class WithoutChannelOverlap
{
    public function __construct(
        private int $channelId,
        private int $releaseDelay = 60,
    ) {}

    public function handle(object $job, Closure $next): mixed
    {
        $lockHandle = $this->acquire();

        if ($lockHandle === null) {
            // Chaîne occupée par un autre worker : réessayer plus tard.
            $job->release($this->releaseDelay);

            return null;
        }

        try {
            return $next($job);
        } finally {
            $this->release($lockHandle);
        }
    }

    /** @return resource|null handle du verrou, ou null si déjà détenu */
    private function acquire()
    {
        $directory = storage_path('framework/locks');

        if (! is_dir($directory)) {
            @mkdir($directory, 0777, true);
        }

        $path = $directory.DIRECTORY_SEPARATOR.'l4-channel-'.$this->channelId.'.lock';

        $handle = @fopen($path, 'c');

        if ($handle === false) {
            return null; // impossible de verrouiller : sécurité => attendre
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /** @param  resource  $handle */
    private function release($handle): void
    {
        try {
            flock($handle, LOCK_UN);
            fclose($handle);
        } catch (\Throwable) {
            // le descripteur sera libéré par l'OS à la fin du process
        }
    }
}
