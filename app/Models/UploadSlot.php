<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Créneau de publication hebdomadaire d'une chaîne.
 * weekday : 0 = dimanche, 1 = lundi, ... 6 = samedi.
 */
class UploadSlot extends Model
{
    protected $table = 'l4_upload_slots';

    protected $fillable = ['channel_id', 'weekday', 'time_of_day', 'timezone', 'is_active'];

    protected $casts = [
        'weekday' => 'integer',
        'is_active' => 'boolean',
    ];

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }
}
