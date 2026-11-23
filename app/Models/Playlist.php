<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Playlist métier YouTube (une par défaut possible par chaîne).
 */
class Playlist extends Model
{
    protected $table = 'l4_playlists';

    protected $fillable = [
        'channel_id', 'youtube_playlist_id', 'name', 'slug',
        'language', 'is_default', 'is_active',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }
}
