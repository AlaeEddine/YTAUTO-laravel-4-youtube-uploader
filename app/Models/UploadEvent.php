<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Journal des actions YouTube (upload, miniature, sous-titres, playlist,
 * commentaire, publication, refresh token).
 *
 * error_message ne contient JAMAIS de secret : tout message passe par
 * App\Services\L4\Support\SecretScrubber avant enregistrement.
 */
class UploadEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'l4_upload_events';

    protected $fillable = [
        'upload_id', 'action', 'attempt', 'http_status',
        'error_code', 'error_message', 'duration_ms', 'created_at',
    ];

    protected $casts = [
        'attempt' => 'integer',
        'http_status' => 'integer',
        'duration_ms' => 'integer',
        'created_at' => 'datetime',
    ];

    public function upload(): BelongsTo
    {
        return $this->belongsTo(Upload::class);
    }
}
