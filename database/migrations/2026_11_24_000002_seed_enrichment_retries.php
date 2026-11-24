<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Les uploads déjà publiés avec thumbnail_status=failed (403 « permissions
 * insuffisantes ») n'ont aucun historique de reprise : sans cette passe ils
 * resteraient définitivement sans miniature même après vérification de la
 * chaîne. On initialise une reprise pour 5 minutes plus tard ; l4:sync
 * remettra l'étape en pending et le worker rejouera SEULEMENT l'enrichissement
 * (youtube_video_id existe déjà => jamais de second upload).
 */
return new class extends Migration
{
    private const STEPS = ['thumbnail', 'caption', 'playlist', 'comment'];

    public function up(): void
    {
        $nextAt = now()->addMinutes(5)->toIso8601String();

        DB::table('l4_uploads')
            ->whereNotNull('youtube_video_id')
            ->where(function ($query): void {
                foreach (self::STEPS as $step) {
                    $query->orWhere($step.'_status', 'failed');
                }
            })
            ->orderBy('id')
            ->chunkById(100, function ($rows) use ($nextAt): void {
                foreach ($rows as $row) {
                    $meta = json_decode((string) ($row->meta ?? ''), true);
                    $meta = is_array($meta) ? $meta : [];
                    $retries = is_array($meta['enrich_retry'] ?? null) ? $meta['enrich_retry'] : [];
                    $changed = false;

                    foreach (self::STEPS as $step) {
                        $field = $step.'_status';

                        if ($row->{$field} === 'failed' && ! isset($retries[$step])) {
                            $retries[$step] = [
                                'attempts' => 1,
                                'next_at' => $nextAt,
                                'last_code' => 'permission_denied',
                            ];
                            $changed = true;
                        }
                    }

                    if (! $changed) {
                        continue;
                    }

                    $meta['enrich_retry'] = $retries;

                    DB::table('l4_uploads')->where('id', $row->id)->update([
                        'meta' => json_encode($meta, JSON_UNESCAPED_UNICODE),
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Rollback purement données : les reprises déjà consommées sont
        // laissées en place (elles ne déclenchent aucun upload supplémentaire).
    }
};
