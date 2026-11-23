<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * l4_state — état persistant de L4 (curseur `last_seen_job_id`, flags).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('l4_state', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('l4_state');
    }
};
