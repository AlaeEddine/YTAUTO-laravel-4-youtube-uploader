<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * l4_quota_usage — compteur d'unités API consommées par projet Google
 * et par jour (le quota YouTube Data API se réinitialise à minuit,
 * fuseau Pacific Time).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('l4_quota_usage', function (Blueprint $table) {
            $table->id();
            $table->string('google_project');
            $table->date('usage_date');
            $table->unsignedInteger('units_used')->default(0);
            $table->unsignedInteger('uploads_count')->default(0);
            $table->timestamps();

            $table->unique(['google_project', 'usage_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('l4_quota_usage');
    }
};
