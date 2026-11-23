<?php

namespace App\Console\Commands;

use App\Models\Channel;
use App\Services\L4\Google\TokenManager;
use App\Services\L4\Support\SecretScrubber;
use Illuminate\Console\Command;

/**
 * l4:token:refresh — rafraîchissement forcé des tokens d'accès
 * (planifié toutes les heures ; le refresh automatique a aussi lieu
 * à la volée avant chaque appel API).
 */
class TokenRefreshCommand extends Command
{
    protected $signature = 'l4:token:refresh {--channel= : Code de chaîne (fr|ar), sinon toutes}';

    protected $description = 'Rafraîchir le(s) token(s) d\'accès OAuth (test aussi la validité du refresh token)';

    public function handle(TokenManager $tokens): int
    {
        if (config('youtube.paused')) {
            $this->components->warn(
                "Arrêt d'urgence actif (YT_PIPELINE_PAUSED=1) : rafraîchissement OAuth ignoré. ".
                'Le refresh automatique reprendra au premier appel après remise à 0.'
            );

            return self::SUCCESS;
        }

        $query = Channel::query()->whereNotNull('refresh_token');

        if ($this->option('channel')) {
            $query->where('code', strtolower((string) $this->option('channel')));
        }

        $channels = $query->orderBy('code')->get();

        if ($channels->isEmpty()) {
            $this->components->warn('Aucune chaîne connectée : lancez d\'abord php artisan l4:auth {fr|ar}.');

            return self::SUCCESS;
        }

        $failures = 0;

        foreach ($channels as $channel) {
            try {
                $tokens->refresh($channel);
                $this->components->twoColumnDetail(
                    "Chaîne {$channel->code} — token rafraîchi",
                    'expire '.$channel->token_expires_at?->format('H:i')
                );
            } catch (\Throwable $e) {
                $failures++;
                $this->components->twoColumnDetail(
                    "Chaîne {$channel->code} — ÉCHEC",
                    SecretScrubber::clean($e->getMessage(), 160)
                );
            }
        }

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
