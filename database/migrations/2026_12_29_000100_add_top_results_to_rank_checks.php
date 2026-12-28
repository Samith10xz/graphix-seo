<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The top 10 organic results of each rank check, so Intent Analysis can see what kind of page Google ranks. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rank_checks', function (Blueprint $table) {
            $table->json('top_results')->nullable(); // [{rank, domain, url}]
        });
    }

    public function down(): void
    {
        Schema::table('rank_checks', fn (Blueprint $table) => $table->dropColumn('top_results'));
    }
};
