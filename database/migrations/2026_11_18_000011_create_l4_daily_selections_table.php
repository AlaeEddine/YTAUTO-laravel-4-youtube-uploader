<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * l4_daily_selections — l'offre choisie chaque jour pour chaque chaîne.
 *
 * Une ligne par (jour, chaîne) : L2 lit cette table en lecture seule pour
 * ne créer que les runs du jour, et L4 exclut les offres déjà servies.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('l4_daily_selections', function (Blueprint $table) {
            $table->id();
            $table->date('selection_date');
            $table->enum('channel_code', ['fr', 'ar']);
            $table->unsignedBigInteger('offer_id');
            $table->string('offer_table', 64)->default('job_offers_published');
            $table->decimal('score', 8, 3)->default(0);
            $table->json('breakdown')->nullable();
            $table->enum('status', ['selected', 'consumed', 'expired', 'cancelled'])->default('selected');
            $table->string('reason')->nullable();
            $table->timestamps();

            $table->unique(['selection_date', 'channel_code'], 'l4_daily_selections_day_channel_unique');
            $table->index(['offer_id', 'selection_date']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('l4_daily_selections');
    }
};
