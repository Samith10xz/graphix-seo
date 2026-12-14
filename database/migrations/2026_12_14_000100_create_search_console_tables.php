<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Google Search Console: one Google sign-in per workspace (tokens encrypted),
     * daily totals per project, and the latest 28 days of search terms by page.
     */
    public function up(): void
    {
        Schema::create('google_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // who connected it
            $table->string('google_email')->nullable();
            $table->text('access_token');   // encrypted
            $table->text('refresh_token');  // encrypted
            $table->timestamp('expires_at')->nullable();
            $table->string('scopes')->nullable();
            $table->timestamps();
        });

        Schema::create('gsc_daily', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('clicks')->default(0);
            $table->unsignedInteger('impressions')->default(0);
            $table->decimal('ctr', 6, 4)->default(0);       // 0.0312 = 3.12%
            $table->decimal('position', 6, 2)->nullable();
            $table->unique(['project_id', 'date']);
        });

        Schema::create('gsc_queries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('query', 500);
            $table->string('page', 2048);
            $table->unsignedInteger('clicks')->default(0);
            $table->unsignedInteger('impressions')->default(0);
            $table->decimal('ctr', 6, 4)->default(0);
            $table->decimal('position', 6, 2)->nullable();
            $table->index(['project_id', 'impressions']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gsc_queries');
        Schema::dropIfExists('gsc_daily');
        Schema::dropIfExists('google_connections');
    }
};
