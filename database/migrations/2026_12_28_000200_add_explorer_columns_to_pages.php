<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Crawl Explorer: where a redirect points, and the results of the project's custom extraction rules. */
    public function up(): void
    {
        Schema::table('pages', function (Blueprint $table) {
            $table->string('redirect_to', 2048)->nullable()->after('canonical');
            $table->json('custom')->nullable()->after('ai_signals');
        });
    }

    public function down(): void
    {
        Schema::table('pages', function (Blueprint $table) {
            $table->dropColumn(['redirect_to', 'custom']);
        });
    }
};
