<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Upload YouTube créé à partir d'un job L3 (narration_jobs).
 *
 * Cycle : pending -> uploading -> processing -> scheduled|published
 * (failed / skipped en sortie d'erreur).
 *
 * youtube_video_id est enregistré DÈS sa réception : si un job est
 * rejoué (worker tué, retry), on ne re-uploade JAMAIS la même vidéo.
 */
class Upload extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_UPLOADING = 'uploading';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    public const SUBSTATUSES = ['pending', 'done', 'failed', 'skipped'];

    /**
     * Préfixe posé quand l'upload a pu atteindre YouTube mais que la
     * réponse n'est jamais revenue (timeout, connexion coupée). Dans ce cas
     * une relance automatique créerait une SECONDE vidéo : elle est refusée
     * tant qu'un humain n'a pas vérifié la chaîne.
     */
    public const UNCONFIRMED_UPLOAD_PREFIX = 'UPLOAD NON CONFIRMÉ';

    protected $table = 'l4_uploads';

    protected $fillable = [
        'channel_id', 'narration_job_id', 'source_ref', 'language',
        'title', 'description', 'tags', 'video_path_l3', 'thumbnail_path_l3',
        'transcript_path_l3', 'meta', 'privacy', 'publish_at', 'category_id',
        'status', 'youtube_video_id', 'youtube_url',
        'thumbnail_status', 'caption_status', 'playlist_status', 'comment_status',
        'attempts', 'last_error', 'uploaded_at', 'published_at',
    ];

    protected $casts = [
        'tags' => 'array',
        'meta' => 'array',
        'publish_at' => 'datetime',
        'uploaded_at' => 'datetime',
        'published_at' => 'datetime',
        'category_id' => 'integer',
        'attempts' => 'integer',
    ];

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(UploadEvent::class)->orderByDesc('id');
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(AnalyticsSnapshot::class);
    }

    /** Publications sociales de cette vidéo (un post par réseau configuré). */
    public function socialPosts(): HasMany
    {
        return $this->hasMany(SocialPost::class)->orderByDesc('id');
    }

    /** Vrai si une vidéo a peut-être déjà été créée sur YouTube. */
    public function hasUnconfirmedUpload(): bool
    {
        return str_starts_with(trim((string) $this->last_error), self::UNCONFIRMED_UPLOAD_PREFIX);
    }

    /** Statuts terminaux avec succès (aucun re-traitement automatique). */
    public function isTerminalSuccess(): bool
    {
        return in_array($this->status, [self::STATUS_PUBLISHED, self::STATUS_SCHEDULED], true);
    }

    /** Vrai si un enrichissement non bloquant reste à tenter après l'upload. */
    public function hasPendingEnrichment(): bool
    {
        foreach (['thumbnail_status', 'caption_status', 'playlist_status', 'comment_status'] as $field) {
            if (in_array((string) ($this->{$field} ?? ''), ['pending', 'failed'], true)) {
                return true;
            }
        }

        return false;
    }

    /** URL de visionnage YouTube (youtube_url en base, sinon reconstruction). */
    public function youtubeWatchUrl(): ?string
    {
        if ($this->youtube_url) {
            return $this->youtube_url;
        }

        return $this->youtube_video_id
            ? 'https://www.youtube.com/watch?v='.$this->youtube_video_id
            : null;
    }

    /** Langue normalisée BCP-47 pour YouTube (fr | ar). */
    public function languageCode(): string
    {
        $language = strtolower(trim((string) $this->language));

        return str_starts_with($language, 'ar') ? 'ar' : 'fr';
    }

    /** meta.offer_url (lien d'offre injecté dans le commentaire auteur). */
    public function offerUrl(): ?string
    {
        $url = $this->meta['offer_url'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    /** meta.render_theme — journalisation SEO (comparaison des thèmes). */
    public function renderTheme(): ?string
    {
        $theme = $this->meta['render_theme'] ?? null;

        return is_string($theme) && $theme !== '' ? $theme : null;
    }
}
