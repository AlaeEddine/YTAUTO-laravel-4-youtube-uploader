<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Le quota est attaché au projet Google Cloud réel. Les migrations
     * précédentes utilisaient des libellés fictifs (`dreamjob-youtube-fr` /
     * `-ar`) ; on aligne la colonne sur les IDs fournis par les fichiers
     * client_secret : dreamjobyoutubefr (FR) et dreamjobyoutube (AR).
     */
    public function up(): void
    {
        foreach (['fr' => 'dreamjobyoutubefr', 'ar' => 'dreamjobyoutube'] as $code => $project) {
            DB::table('l4_channels')
                ->where('code', $code)
                ->update(['google_project' => $project]);
        }
    }

    public function down(): void
    {
        foreach (['fr' => 'dreamjob-youtube-fr', 'ar' => 'dreamjob-youtube-ar'] as $code => $project) {
            DB::table('l4_channels')
                ->where('code', $code)
                ->update(['google_project' => $project]);
        }
    }
};
