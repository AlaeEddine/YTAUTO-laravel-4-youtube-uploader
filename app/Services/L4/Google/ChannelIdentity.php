<?php

namespace App\Services\L4\Google;

use Google\Client as GoogleClient;
use Google\Service\YouTube as YouTubeService;
use RuntimeException;

/**
 * Identité réelle de la chaîne autorisée (channels.list mine=true).
 *
 * Sert à refuser un retour OAuth effectué avec le mauvais compte Google :
 * les vidéos FR ne doivent jamais partir sur la chaîne AR.
 */
class ChannelIdentity
{
    private ?YouTubeService $youtube = null;

    /**
     * @return array{id: string, title: string, handle: string, uploads_playlist_id: ?string}
     */
    public function fetch(GoogleClient $client): array
    {
        $youtube = new YouTubeService($client);

        $response = $youtube->channels->listChannels('snippet,contentDetails', ['mine' => 'true']);
        $items = $response->getItems();

        if (empty($items)) {
            throw new RuntimeException(
                'Google n\'a renvoyé aucune chaîne YouTube pour ce compte. '.
                'Vérifiez que le compte Google possède bien la chaîne et que les scopes YouTube sont accordés.'
            );
        }

        $item = $items[0];
        $handle = (string) ($item->getSnippet()?->getCustomUrl() ?? '');
        $handle = $this->normalizeHandle($handle);

        return [
            'id' => (string) $item->getId(),
            'title' => (string) ($item->getSnippet()?->getTitle() ?? ''),
            'handle' => $handle,
            'uploads_playlist_id' => $item->getContentDetails()?->getRelatedPlaylists()?->getUploads(),
        ];
    }

    /** "@Nom" en minuscules, sans espaces ; '' si absent. */
    public function normalizeHandle(string $handle): string
    {
        $handle = strtolower(trim($handle));
        $handle = ltrim($handle, '@');
        $handle = preg_replace('/\s+/', '', $handle) ?? $handle;

        return $handle === '' ? '' : '@'.$handle;
    }
}
