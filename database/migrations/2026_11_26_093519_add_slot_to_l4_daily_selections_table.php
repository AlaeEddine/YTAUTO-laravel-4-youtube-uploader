<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('l4_daily_selections', function (Blueprint $table) {
            $table->unsignedTinyInteger('slot')->default(1)->after('channel_code');
        });

        DB::table('l4_daily_selections')->whereNull('slot')->orWhere('slot', 0)->update(['slot' => 1]);

        Schema::table('l4_daily_selections', function (Blueprint $table) {
            $table->dropUnique('l4_daily_selections_day_channel_unique');
            $table->unique(['selection_date', 'channel_code', 'slot'], 'l4_daily_selections_day_channel_slot_unique');
            $table->index(['selection_date', 'slot'], 'l4_daily_selections_day_slot_index');
        });
    }

    public function down(): void
    {
        Schema::table('l4_daily_selections', function (Blueprint $table) {
            $table->dropUnique('l4_daily_selections_day_channel_slot_unique');
            $table->dropIndex('l4_daily_selections_day_slot_index');
        });

        // Keep the latest row per day/channel before restoring old unique.
        $rows = DB::table('l4_daily_selections')
            ->orderByDesc('slot')
            ->orderByDesc('id')
            ->get(['id', 'selection_date', 'channel_code']);

        $seen = [];
        foreach ($rows as $row) {
            $key = $row->selection_date.'|'.$row->channel_code;
            if (isset($seen[$key])) {
                DB::table('l4_daily_selections')->where('id', $row->id)->delete();
            } else {
                $seen[$key] = true;
            }
        }

        Schema::table('l4_daily_selections', function (Blueprint $table) {
            $table->unique(['selection_date', 'channel_code'], 'l4_daily_selections_day_channel_unique');
            $table->dropColumn('slot');
        });
    }
};
