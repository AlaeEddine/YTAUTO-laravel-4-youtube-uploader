<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Offre retenue pour une chaîne un jour donné (une seule par chaîne/jour).
 * Écrite par L4 (`l4:select`), lue en lecture seule par L2.
 */
class DailySelection extends Model
{
    public const STATUS_SELECTED = 'selected';

    public const STATUS_CONSUMED = 'consumed';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'l4_daily_selections';

    protected $fillable = [
        'selection_date', 'channel_code', 'slot', 'offer_id', 'offer_table',
        'score', 'breakdown', 'status', 'reason',
    ];

    protected $casts = [
        'selection_date' => 'date',
        'slot' => 'integer',
        'score' => 'float',
        'breakdown' => 'array',
    ];

    public function scopeForDate($query, Carbon $date)
    {
        return $query->whereDate('selection_date', $date->toDateString());
    }

    public function scopeActive($query)
    {
        return $query->whereIn('status', [self::STATUS_SELECTED, self::STATUS_CONSUMED]);
    }
}
