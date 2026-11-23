<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Publication d'une vidéo YouTube sur un réseau social.
 *
 * Créée automatiquement (et une seule fois — contrainte unique
 * (upload_id, platform)) dès que l'upload YouTube est RÉELLEMENT publié :
 * la vidéo FR va sur les comptes FR (page Facebook FR, compte TikTok FR,
 * Instagram FR, LinkedIn FR), la vidéo AR sur les comptes AR — exactement
 * comme les deux chaînes YouTube.
 *
 * Cycle : pending -> publishing -> published | failed | skipped.
 * La reprise est idempotente : external_id enregistré dès sa réception
 * => aucun re-upload vers la même plateforme.
 */
class SocialPost extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PUBLISHING = 'publishing';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    protected $table = 'l4_social_posts';

    protected $fillable = [
        'upload_id', 'platform', 'locale', 'status',
        'external_id', 'permalink_url', 'meta',
        'attempts', 'last_error', 'published_at',
    ];

    protected $casts = [
        'meta' => 'array',
        'attempts' => 'integer',
        'published_at' => 'datetime',
    ];

    public function upload(): BelongsTo
    {
        return $this->belongsTo(Upload::class);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [self::STATUS_PUBLISHED, self::STATUS_SKIPPED], true);
    }

    public function platformLabel(): string
    {
        return match ($this->platform) {
            'facebook' => 'Facebook',
            'tiktok' => 'TikTok',
            'instagram' => 'Instagram',
            'linkedin' => 'LinkedIn',
            default => ucfirst($this->platform),
        };
    }
}
