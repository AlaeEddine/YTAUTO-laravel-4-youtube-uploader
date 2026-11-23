<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Consommation quotidienne du quota YouTube Data API par projet Google.
 * usage_date est calculée dans le fuseau America/Los_Angeles (reset du
 * quota à minuit PT, côté Google).
 */
class QuotaUsage extends Model
{
    protected $table = 'l4_quota_usage';

    protected $fillable = ['google_project', 'usage_date', 'units_used', 'uploads_count'];

    protected $casts = [
        'usage_date' => 'date:Y-m-d',
        'units_used' => 'integer',
        'uploads_count' => 'integer',
    ];
}
