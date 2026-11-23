<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * l4_analytics_snapshots — snapshot quotidien des métriques YouTube
 * Analytics par vidéo (views, likes, comments, subs_gained, durée moyenne
 * de visionnage, rétention moyenne).
 *
 * impressions / ctr : l'API YouTube Analytics ne les expose PAS encore
 * (demande refusée par Google — statut « Won't Fix »). Colonnes prévues,
 * laissées NULL tant que l'API ne les remonte pas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('l4_analytics_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('upload_id')->constrained('l4_uploads')->cascadeOnDelete();
            $table->date('captured_on');
            $table->unsignedBigInteger('views')->default(0);
            $table->unsignedBigInteger('impressions')->nullable();
            $table->decimal('ctr', 6, 2)->nullable();
            $table->unsignedInteger('avg_view_duration_seconds')->default(0);
            $table->unsignedBigInteger('likes')->default(0);
            $table->unsignedBigInteger('comments')->default(0);
            $table->unsignedInteger('subs_gained')->default(0);
            $table->timestamps();

            $table->unique(['upload_id', 'captured_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('l4_analytics_snapshots');
    }
};
