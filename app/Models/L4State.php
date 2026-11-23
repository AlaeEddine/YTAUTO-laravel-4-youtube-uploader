<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * État persistant de L4 (table l4_state).
 *
 * Clés utilisées :
 *  - last_seen_job_id        : curseur de sync (aucun job manqué, pas de
 *                              reprise de l'historique au premier lancement)
 *  - oauth_production_confirmed : l'écran de consentement Google est passé
 *                              en PRODUCTION (sinon refresh token expiré en 7 j)
 *  - ignored_narration_job_ids  : IDs L3 des tests retirés de L4 ; empêche
 *                              le rattrapage de les réinscrire (tombstones)
 */
class L4State extends Model
{
    protected $table = 'l4_state';

    public $timestamps = false;

    protected $fillable = ['key', 'value'];

    public static function get(string $key, ?string $default = null): ?string
    {
        $value = static::query()->where('key', $key)->value('value');

        return $value === null || $value === '' ? $default : (string) $value;
    }

    public static function set(string $key, string $value): void
    {
        static::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value]
        );
    }

    public static function getInteger(string $key, ?int $default = null): ?int
    {
        $value = static::get($key);

        return $value === null ? $default : (int) $value;
    }
}
