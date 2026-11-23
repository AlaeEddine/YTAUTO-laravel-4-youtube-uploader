<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Étend l'ENUM action de l4_upload_events avec 'social' — l'action
 * journalisée par la publication multi-réseaux (Facebook, TikTok,
 * Instagram, LinkedIn — chaque réseau ayant sa version FR et AR).
 *
 * MySQL (production, base joboffers partagée) : ALTER natif, idempotent.
 * SQLite (tests / dev) : rien à faire — le schéma frais est déjà créé
 * avec la valeur (la migration de création a été corrigée en conséquence).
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
                "MODIFY action ENUM('upload','thumbnail','caption','playlist','comment','publish','token_refresh','crosslink','social') ".
                "NOT NULL DEFAULT 'upload'"
            );

            return;
        }

        // SQLite : best-effort, jamais bloquant (voir migration 000001).
        try {
            Schema::table('l4_upload_events', function ($table) {
                $table->string('action', 40)->default('upload')->change();
            });
        } catch (\Throwable) {
        }
    }

    public function down(): void
    {
        // Pas de retour arrière : des lignes 'social' existeraient déjà.
    }
};
