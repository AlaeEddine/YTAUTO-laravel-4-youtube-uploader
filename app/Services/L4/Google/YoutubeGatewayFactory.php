<?php

namespace App\Services\L4\Google;

use App\Exceptions\L4Exception;
use App\Models\Channel;

/**
 * Fabrique de passerelles YouTube par chaîne.
 *
 * - YOUTUBE_GATEWAY=google (défaut) : passerelle réelle, client OAuth
 *   authentifié via TokenManager (refresh automatique) ;
 * - YOUTUBE_GATEWAY=fake : simulation locale (validation / tests).
 */
class YoutubeGatewayFactory
{
    public function __construct(private TokenManager $tokens) {}

    public function for(Channel $channel): YoutubeGateway
    {
        // Garde-fou CENTRAL : même l4:sync, l4:analytics:sync ou un
        // enrichissement de description ne peuvent appeler Google quand
        // l'arrêt d'urgence est actif (YT_PIPELINE_PAUSED=1).
        if (config('youtube.paused')) {
            throw new L4Exception(
                "Arrêt d'urgence actif (YT_PIPELINE_PAUSED=1) : aucun appel YouTube n'est autorisé."
            );
        }

        if (config('youtube.gateway') === 'fake') {
            // Mode simulation strictement réservé aux environnements non-prod.
            if (app()->environment('production')) {
                throw new L4Exception(
                    'YOUTUBE_GATEWAY=fake est interdit en production : aucun appel réel ne peut être simulé.'
                );
            }

            return new FakeYoutubeGateway($channel);
        }

        return new GoogleYoutubeGateway(
            $this->tokens->authenticatedClient($channel)
        );
    }
}
