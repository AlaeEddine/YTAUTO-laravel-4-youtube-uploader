<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Le 22/11, la ligne « dreamjobyoutube » a été forcée à 10 000 unités
     * après un quotaExceeded distant alors que le compteur local affichait
     * 1 867. Ce projet n'existe plus depuis la migration 000001 : on archive
     * ces lignes sous un libellé explicite, sans les supprimer, pour qu'elles
     * ne puissent jamais servir de garde-fou à une chaîne active.
     *
     * Idempotent : seule la valeur exacte `dreamjobyoutube` est ciblée.
     */
    private const LEGACY = 'dreamjobyoutube';

    private const ARCHIVE = 'dreamjobyoutube (archive - quota mutualise)';

    public function up(): void
    {
        DB::table('l4_quota_usage')
            ->where('google_project', self::LEGACY)
            ->update(['google_project' => self::ARCHIVE]);
    }

    public function down(): void
    {
        DB::table('l4_quota_usage')
            ->where('google_project', self::ARCHIVE)
            ->update(['google_project' => self::LEGACY]);
    }
};
