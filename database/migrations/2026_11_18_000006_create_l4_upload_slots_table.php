<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * l4_upload_slots — créneaux de publication par chaîne.
 * weekday : 0 = dimanche, 1 = lundi, ... 6 = samedi (convention MySQL/PHP).
 * time_of_day est interprété dans le fuseau `timezone` de la colonne
 * (défaut : celui de la chaîne, Africa/Casablanca).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('l4_upload_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('channel_id')->constrained('l4_channels')->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday')->comment('0 = dimanche');
            $table->time('time_of_day');
            $table->string('timezone', 64)->default('Africa/Casablanca');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['channel_id', 'weekday', 'time_of_day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('l4_upload_slots');
    }
};
