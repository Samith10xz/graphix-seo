<?php

use App\Modules\Keywords\Ranks\RankService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The first rank checks kept Google's ?srsltid= tracking tag on ranking URLs; strip it. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['keywords', 'rank_checks'] as $table) {
            DB::table($table)->where('ranking_url', 'like', '%srsltid=%')->orderBy('id')->each(function ($row) use ($table) {
                DB::table($table)->where('id', $row->id)->update(['ranking_url' => RankService::cleanUrl($row->ranking_url)]);
            });
        }
    }

    public function down(): void {}
};
