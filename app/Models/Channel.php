<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * Chaîne YouTube (FR ou AR).
 *
 * Un projet Google Cloud distinct par chaîne => quota API séparé.
 * access_token / refresh_token sont chiffrés en base (cast `encrypted`,
 * clé APP_KEY propre à L4 — générée à l'installation, jamais partagée).
 */
class Channel extends Model
{
    protected $table = 'l4_channels';

    protected $fillable = [
        'code', 'label', 'google_project', 'youtube_channel_id', 'handle',
        'access_token', 'refresh_token', 'token_expires_at',
        'default_language', 'default_category_id', 'default_privacy',
        'default_playlist_id', 'uploads_playlist_id', 'timezone',
        'is_active', 'last_token_refresh_at',
    ];

    protected $hidden = ['access_token', 'refresh_token'];

    protected $casts = [
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'token_expires_at' => 'datetime',
        'last_token_refresh_at' => 'datetime',
        'default_category_id' => 'integer',
        'is_active' => 'boolean',
    ];

    public function uploads(): HasMany
    {
        return $this->hasMany(Upload::class);
    }

    public function playlists(): HasMany
    {
        return $this->hasMany(Playlist::class);
    }

    public function slots(): HasMany
    {
        return $this->hasMany(UploadSlot::class);
    }

    /** Posts sociaux de toutes les vidéos de la chaîne (via l4_uploads). */
    public function socialPosts(): HasManyThrough
    {
        return $this->hasManyThrough(
            SocialPost::class,
            Upload::class,
            'channel_id', // clé étrangère sur l4_uploads
            'upload_id',  // clé étrangère sur l4_social_posts
            'id',         // clé locale de l4_channels
            'id'          // clé locale de l4_uploads
        );
    }

    /** État du token pour l'UI / doctor : missing | expired | ok */
    public function tokenState(): string
    {
        if (! $this->refresh_token) {
            return 'missing';
        }

        if (! $this->token_expires_at) {
            return 'ok'; // token stocké, date inconnue : tentative à l'usage
        }

        return $this->token_expires_at->isFuture() ? 'ok' : 'expired';
    }

    /** Secondes restantes avant expiration du token d'accès. */
    public function tokenExpiresIn(): ?int
    {
        $expiresAt = $this->token_expires_at;

        return $expiresAt === null
            ? null
            : max(0, $expiresAt->getTimestamp() - time());
    }
}
