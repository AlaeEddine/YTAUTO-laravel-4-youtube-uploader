<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Le quota YouTube est attribué au PROJET Google Cloud, pas à la chaîne.
     * La migration 2026_11_18_000010 avait aligné les deux chaînes sur un
     * seul projet (`dreamjobyoutube`) : la chaîne FR épuisait donc le quota
     * de la chaîne AR et inversement. On rétablit un projet par chaîne,
     * surchargeable via YOUTUBE_FR_GOOGLE_PROJECT / YOUTUBE_AR_GOOGLE_PROJECT.
     */
    public function up(): void
    {
        foreach (['fr', 'ar'] as $code) {
            $project = trim((string) config("youtube.channels.$code.google_project", ''));

            if ($project === '') {
                continue;
            }

            DB::table('l4_channels')
                ->where('code', $code)
                ->update(['google_project' => $project]);
        }
    }

    public function down(): void
    {
        DB::table('l4_channels')
            ->whereIn('code', ['fr', 'ar'])
            ->update(['google_project' => 'dreamjobyoutube']);
    }
};
