<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Snapshot quotidien des métriques YouTube Analytics d'une vidéo.
 * impressions / ctr restent NULL tant que l'API ne les expose pas.
 */
class AnalyticsSnapshot extends Model
{
    protected $table = 'l4_analytics_snapshots';

    protected $fillable = [
        'upload_id', 'captured_on', 'views', 'impressions', 'ctr',
        'avg_view_duration_seconds', 'likes', 'comments', 'subs_gained',
    ];

    protected $casts = [
        'captured_on' => 'date:Y-m-d',
        'views' => 'integer',
        'impressions' => 'integer',
        'ctr' => 'float',
        'avg_view_duration_seconds' => 'integer',
        'likes' => 'integer',
        'comments' => 'integer',
        'subs_gained' => 'integer',
    ];

    public function upload(): BelongsTo
    {
        return $this->belongsTo(Upload::class);
    }
}
