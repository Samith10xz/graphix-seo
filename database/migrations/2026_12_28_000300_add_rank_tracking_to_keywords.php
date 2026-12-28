<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Weekly Google position for every keyword in the Keyword Map, and how far each keyword has got in the plan. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('keywords', function (Blueprint $table) {
            $table->string('status')->default('targeting'); // targeting | not_targeting
            $table->string('stage')->default('researched'); // researched | intent | clustered | mapped | optimised
            $table->unsignedSmallInteger('position')->nullable();      // latest check; null = not in top 100 or not checked
            $table->unsignedSmallInteger('position_prev')->nullable(); // the check before it
            $table->string('ranking_url', 2048)->nullable();
            $table->date('ranked_on')->nullable();                     // date of the latest check
            $table->string('rank_task_id')->nullable();                // DataForSEO task waiting in the queue
            $table->timestamp('rank_task_at')->nullable();
            $table->index(['rank_task_id']);
        });
    }

    public function down(): void
    {
        Schema::table('keywords', function (Blueprint $table) {
            $table->dropIndex(['rank_task_id']);
            $table->dropColumn(['status', 'stage', 'position', 'position_prev', 'ranking_url', 'ranked_on', 'rank_task_id', 'rank_task_at']);
        });
    }
};
