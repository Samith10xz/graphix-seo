<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Plan steps as reviewable rows, and the approved ones as tasks that later crawls check. */
    public function up(): void
    {
        Schema::create('step_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_step_id')->constrained()->cascadeOnDelete();
            $table->char('row_key', 40);                 // sha1 of what the row is about, so a refresh finds it again
            $table->unsignedInteger('position')->default(0);
            $table->string('state', 12)->default('open'); // open | approved | dismissed
            $table->json('data');                         // collected values
            $table->json('edits')->nullable();            // the team's changes; they win over data and survive a refresh
            $table->timestamps();
            $table->unique(['project_step_id', 'row_key']);
            $table->index(['project_step_id', 'state', 'position']);
        });

        Schema::create('fix_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('step_row_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('step_key');
            $table->string('title', 500);
            $table->text('detail')->nullable();
            $table->string('url', 2048)->nullable();
            $table->json('check')->nullable();            // how a crawl confirms it; null = by hand
            $table->string('status', 12)->default('open'); // open | done | verified | reopened
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_on')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->index(['project_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fix_tasks');
        Schema::dropIfExists('step_rows');
    }
};
