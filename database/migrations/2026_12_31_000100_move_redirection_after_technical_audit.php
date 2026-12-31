<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Redirection now comes after the Technical Audit. A project that had it open without work in it goes on with the next step. */
return new class extends Migration
{
    public function up(): void
    {
        $audits = DB::table('project_steps')->where('key', 'technical_audit')->get(['project_id', 'position']);
        foreach ($audits as $audit) {
            $redirection = DB::table('project_steps')->where('project_id', $audit->project_id)->where('key', 'redirection')->first();
            if (! $redirection || $redirection->position > $audit->position) {
                continue;
            }
            DB::table('project_steps')->where('project_id', $audit->project_id)->where('position', '>', $audit->position)->increment('position', 10);
            $open = in_array($redirection->status, ['ready', 'review'], true);
            DB::table('project_steps')->where('id', $redirection->id)->update(['position' => $audit->position + 10] + ($open ? ['status' => 'locked'] : []));

            if ($open) {
                $next = DB::table('project_steps')->where('project_id', $audit->project_id)->where('enabled', true)->where('status', '!=', 'approved')->orderBy('position')->first();
                if ($next && $next->status === 'locked') {
                    DB::table('project_steps')->where('id', $next->id)->update(['status' => $next->key === 'redirection' ? $redirection->status : 'review']);
                }
            }
        }
    }

    public function down(): void {}
};
