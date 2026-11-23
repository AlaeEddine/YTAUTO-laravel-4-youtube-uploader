<?php

namespace App\Services\L4;

use App\Models\Channel;

/**
 * Mapping chaîne : `language` commençant par "ar" (ou meta.variant = "ar")
 * => chaîne AR, sinon chaîne FR. Jamais de contenu identique sur les deux
 * chaînes : L3 produit déjà des scripts/visuels distincts.
 */
class ChannelResolver
{
    public function resolveCode(object $row): string
    {
        $language = strtolower(trim((string) ($row->language ?? '')));

        if (str_starts_with($language, 'ar')) {
            return 'ar';
        }

        $meta = $this->decodeMeta($row->meta ?? null);

        if (($meta['variant'] ?? null) === 'ar') {
            return 'ar';
        }

        return 'fr';
    }

    public function resolveChannel(object $row): Channel
    {
        return Channel::query()->where('code', $this->resolveCode($row))->firstOrFail();
    }

    public function decodeMeta(mixed $meta): array
    {
        if (is_array($meta)) {
            return $meta;
        }

        if (is_string($meta) && $meta !== '') {
            $decoded = json_decode($meta, true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }
}
