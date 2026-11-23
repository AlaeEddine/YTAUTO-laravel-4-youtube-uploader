<?php

namespace App\Models;

use App\Models\Concerns\ReadOnlyModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * NarrationJob — table `narration_jobs` de L3. LECTURE SEULE STRICTE.
 *
 * Tout appel d'écriture (save, create, update, delete, truncate,
 * updateOrCreate...) lève App\Exceptions\L4ReadOnlyException.
 * Les lectures effectuées par L4 utilisent le plus souvent App\Services\L4\L3Reader
 * (SQL brut, exactement la requête du cahier des charges).
 *
 * Ce modèle n'existe que pour sécuriser et faciliter les lectures
 * ponctuelles (l4:doctor, comptages) : L4 ne DOIT JAMAIS écrire ici.
 */
class NarrationJob extends ReadOnlyModel
{
    protected $table = 'narration_jobs';

    public $timestamps = false;

    protected $casts = [
        'meta' => 'array',
        'youtube_generated_at' => 'datetime',
    ];

    public function l4Upload(): BelongsTo
    {
        return $this->belongsTo(Upload::class, 'narration_job_id');
    }
}
