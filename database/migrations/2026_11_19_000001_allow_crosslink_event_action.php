<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Étend l'ENUM action de l4_upload_events avec 'crosslink' — l'action
 * journalisée par CrossLinkService (enrichissement de description après
 * upload : lien croisé FR <-> AR + réseaux sociaux).
 *
 * MySQL (production, base joboffers partagée) : ALTER natif, idempotent.
 * SQLite (tests / dev) : rien à faire — le schéma frais est déjà créé avec
 * la valeur (la migration de création a été corrigée en conséquence).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('l4_upload_events')) {
            return;
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE l4_upload_events ".
                "MODIFY action ENUM('upload','thumbnail','caption','playlist','comment','publish','token_refresh','crosslink') ".
                "NOT NULL DEFAULT 'upload'"
            );

            return;
        }

        // SQLite : la table est recréée from scratch par les tests avec le
        // nouvel ENUM (migration 000003 corrigée). Une base SQLite déjà en
        // place n'est utilisée qu'en dev : on force la valeur via un
        // changement de colonne best-effort, sans jamais bloquer.
        try {
            Schema::table('l4_upload_events', function ($table) {
                $table->string('action', 40)->default('upload')->change();
            });
        } catch (\Throwable) {
            // Dev only : la contrainte d'origine reste, l'action 'crosslink'
            // n'est alors pas journalisée mais l'enrichissement fonctionne.
        }
    }

    public function down(): void
    {
        // Pas de retour arrière : les lignes 'crosslink' existeraient déjà.
    }
};
