<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * l4_jobs + l4_failed_jobs — file de queue DÉDIÉE à L4.
 *
 * Isolation complète avec L2/L3 qui consomment la table `jobs` :
 * les workers L2/L3 ne verront jamais un job L4 (et réciproquement).
 * Voir config/queue.php → connexion `l4-database`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('l4_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts')->nullable();
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at')->nullable();
            $table->unsignedInteger('created_at')->nullable();

            $table->index(['queue', 'reserved_at']);
        });

        Schema::create('l4_failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('l4_failed_jobs');
        Schema::dropIfExists('l4_jobs');
    }
};
