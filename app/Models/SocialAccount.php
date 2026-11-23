<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Compte social (plateforme × locale) : tokens chiffrés en base.
 *
 * Priorité de résolution d'un token côté passerelles : compte OAuth de cette
 * table (flux l4:social:auth, rafraîchi automatiquement) PUIS variable
 * d'env de repli (ex. TIKTOK_ACCESS_TOKEN_FR, token 24 h).
 */
class SocialAccount extends Model
{
    protected $table = 'l4_social_accounts';

    protected $fillable = [
        'platform', 'locale', 'label', 'external_user_id',
        'access_token', 'refresh_token', 'token_expires_at',
        'refresh_expires_at', 'last_token_refresh_at',
    ];

    protected $hidden = ['access_token', 'refresh_token'];

    protected $casts = [
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'token_expires_at' => 'datetime',
        'refresh_expires_at' => 'datetime',
        'last_token_refresh_at' => 'datetime',
    ];

    public static function findAccount(string $platform, string $locale): ?self
    {
        return static::query()
            ->where('platform', $platform)
            ->where('locale', strtolower(trim($locale)))
            ->first();
    }

    /** Le token d'accès est-il encore valide (avec marge de 5 minutes) ? */
    public function accessTokenValid(): bool
    {
        return $this->access_token !== null
            && $this->token_expires_at !== null
            && $this->token_expires_at->subMinutes(5)->isFuture();
    }

    public function hasRefreshToken(): bool
    {
        return $this->refresh_token !== null && $this->refresh_token !== '';
    }
}
