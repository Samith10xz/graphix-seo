<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Google Analytics 4 (uses the workspace's Google sign-in from google_connections):
     * daily totals per project for 90 days, and organic landing pages for the latest 28 days.
     */
    public function up(): void
    {
        Schema::create('ga4_daily', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('sessions')->default(0);
            $table->unsignedInteger('users')->default(0);
            $table->unsignedInteger('key_events')->default(0);
            $table->decimal('revenue', 12, 2)->default(0);
            $table->unsignedInteger('organic_sessions')->default(0);
            $table->unsignedInteger('organic_key_events')->default(0);
            $table->unique(['project_id', 'date']);
        });

        Schema::create('ga4_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('page', 2048); // landing page path, as GA4 reports it
            $table->unsignedInteger('sessions')->default(0);
            $table->unsignedInteger('engaged_sessions')->default(0);
            $table->unsignedInteger('key_events')->default(0);
            $table->decimal('revenue', 12, 2)->default(0);
            $table->index(['project_id', 'sessions']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ga4_pages');
        Schema::dropIfExists('ga4_daily');
    }
};
