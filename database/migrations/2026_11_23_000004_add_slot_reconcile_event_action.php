<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * L'auto-guérison des créneaux doit pouvoir journaliser son action.
     * Sans cette valeur dans l'ENUM, l'insert de l'événement échouait et
     * faisait planter l4:sync juste après la correction de la première
     * chaîne (FR corrigée, AR laissée sur le créneau du lendemain).
     */
    public function up(): void
    {
        if (! Schema::hasTable('l4_upload_events')) {
            return;
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE l4_upload_events "
                ."MODIFY action ENUM('upload','thumbnail','caption','playlist','comment','publish','token_refresh','crosslink','social','slot_reconcile') "
                ."NOT NULL DEFAULT 'upload'"
            );

            return;
        }

        // SQLite (tests) : la migration de création contient déjà la valeur.
        // Best-effort pour une base de dev préexistante, sans jamais bloquer.
        try {
            Schema::table('l4_upload_events', function ($table) {
                $table->string('action', 40)->default('upload')->change();
            });
        } catch (\Throwable) {
            // Dev only.
        }
    }

    public function down(): void
    {
        // Pas de retour arrière : les lignes 'slot_reconcile' existeraient déjà.
    }
};
