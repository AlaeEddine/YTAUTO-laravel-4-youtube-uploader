<?php

namespace App\Services\L4;

use Illuminate\Support\Facades\DB;

/**
 * LECTURE SEULE de la table `narration_jobs` de L3 (source de vérité).
 *
 * Uniquement des SELECT — aucune écriture, jamais (voir aussi
 * App\Models\NarrationJob qui bloque toute écriture Eloquent).
 */
class L3Reader
{
    /**
     * Requête de découverte du cahier des charges (jobs terminés,
     * pack YouTube généré, vidéo prête), après le curseur persistant.
     */
    public const COMPLETED_SQL = <<<'SQL'
        SELECT id, language, meta, video_path, thumbnail_path, transcript_path,
               youtube_title, youtube_description, youtube_tags, youtube_generated_at
        FROM narration_jobs
        WHERE status = 'completed'
          AND video_status = 'completed'
          AND youtube_title IS NOT NULL AND youtube_title <> ''
          AND video_path IS NOT NULL AND video_path <> ''
          AND id > :last_seen_job_id
        ORDER BY id ASC
        SQL;

    /**
     * Requête de backfill (critères assouplis : sans filtre youtube_title,
     * pour pouvoir enregistrer les jobs « ignorés » avec leur raison).
     */
    public const RANGE_SQL = <<<'SQL'
        SELECT id, language, meta, video_path, thumbnail_path, transcript_path,
               youtube_title, youtube_description, youtube_tags, youtube_generated_at
        FROM narration_jobs
        WHERE status = 'completed'
          AND video_status = 'completed'
          AND id BETWEEN :from_id AND :to_id
        ORDER BY id ASC
        SQL;

    public function tableExists(): bool
    {
        try {
            DB::selectOne('SELECT 1 FROM narration_jobs LIMIT 1');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function count(): int
    {
        return (int) DB::selectOne('SELECT COUNT(*) AS c FROM narration_jobs')->c;
    }

    public function maxId(): int
    {
        return (int) DB::selectOne('SELECT COALESCE(MAX(id), 0) AS m FROM narration_jobs')->m;
    }

    /**
     * Jobs complétés après le curseur. Le LIMIT sert uniquement à traiter
     * par lots : la boucle de SyncService avance le curseur après CHAQUE
     * lot — aucun job ne peut être manqué.
     *
     * @return array<int, object>
     */
    public function fetchCompletedAfter(int $cursor, int $limit = 200): array
    {
        $limit = max(1, min(1000, $limit));

        return DB::select(self::COMPLETED_SQL.' LIMIT '.(int) $limit, [
            'last_seen_job_id' => $cursor,
        ]);
    }

    /**
     * Jobs complétés d'une plage d'ids (backfill --from/--to).
     *
     * @return array<int, object>
     */
    public function fetchRange(int $from, int $to): array
    {
        return DB::select(self::RANGE_SQL, [
            'from_id' => $from,
            'to_id' => $to,
        ]);
    }

    /**
     * Jobs complétés AVEC pack sur une fenêtre d'ids : rattrapage des jobs
     * dont le pack YouTube a été généré après le passage du curseur (la
     * requête de découverte les a invisibles, ils ne doivent pas être
     * perdus pour autant).
     *
     * @return array<int, object>
     */
    public function fetchCompletedBetween(int $from, int $to, ?string $since = null): array
    {
        $sql = str_replace(
            'id > :last_seen_job_id',
            'id BETWEEN :from_id AND :to_id',
            self::COMPLETED_SQL
        );

        $bindings = [
            'from_id' => max(0, $from),
            'to_id' => max(0, $to),
        ];

        // Un job packé AVANT l'initialisation du curseur est de l'historique :
        // il ne doit jamais être récupéré par le rattrapage.
        if ($since !== null && $since !== '') {
            $sql = str_replace(
                'ORDER BY id ASC',
                'AND youtube_generated_at >= :since_generated_at ORDER BY id ASC',
                $sql
            );
            $bindings['since_generated_at'] = $since;
        }

        return DB::select($sql, $bindings);
    }

    /**
     * Dernier job complété avec vidéo (pour l4:doctor : test de résolution
     * de chemin réel).
     */
    public function latestWithVideo(): ?object
    {
        return DB::selectOne(
            'SELECT id, video_path, thumbnail_path, transcript_path
             FROM narration_jobs
             WHERE status = \'completed\' AND video_status = \'completed\'
               AND video_path IS NOT NULL AND video_path <> \'\'
             ORDER BY id DESC LIMIT 1'
        );
    }
}
