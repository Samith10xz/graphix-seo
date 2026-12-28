<?php

use App\Modules\Plan\Services\PlanService;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Add steps that were added to config/seo_plan.php to existing projects (disabled).
Artisan::command('plan:sync', function (PlanService $plan) {
    $total = 0;
    Project::query()->each(function (Project $project) use ($plan, &$total) {
        $total += $plan->sync($project);
    });
    $this->info("Added {$total} step(s).");
})->purpose('Sync SEO plan steps from config into existing projects');

/*
| After each Git deploy (Hostinger runs composer but not artisan): generate the app key
| if missing and run migrations once per new commit. Cheap no-op when nothing changed.
*/
Artisan::command('app:post-deploy {--force}', function () {
    // The release build writes its commit to RELEASE. The .git lookup is for deploys straight from
    // main; it finds nothing once git packs its refs, which made this run in full every minute.
    $commit = trim((string) @file_get_contents(base_path('RELEASE')));
    if ($commit === '') {
        $head = trim((string) @file_get_contents(base_path('.git/HEAD')));
        $commit = str_starts_with($head, 'ref: ')
            ? trim((string) @file_get_contents(base_path('.git/'.substr($head, 5))))
            : $head;
    }
    $marker = storage_path('app/deployed_commit');

    if (! $this->option('force') && $commit !== '' && trim((string) @file_get_contents($marker)) === $commit) {
        return;
    }

    if (empty(config('app.key'))) {
        $this->call('key:generate', ['--force' => true]);
    }
    $this->call('migrate', ['--force' => true]);
    // Not optimize:clear: that also empties the cache table, which holds paid DataForSEO results and job locks.
    foreach (['config:clear', 'route:clear', 'view:clear', 'event:clear'] as $command) {
        $this->call($command);
    }
    $this->call('plan:sync');

    file_put_contents($marker, $commit);
    $this->info("Deployed {$commit}");
})->purpose('Run migrations and housekeeping once per deployed commit');

// No overlap lock here: the lock needs the cache table, which this command's migrations create.
Schedule::command('app:post-deploy')->everyMinute();

// Hostinger has no long-running workers: process the database queue from cron each minute.
// (On the VPS a dedicated queue worker runs instead, so this is skipped.)
if (config('queue.default') === 'database') {
    Schedule::command('queue:work database --stop-when-empty --max-time=55 --tries=3 --timeout=240')
        ->everyMinute()
        ->withoutOverlapping(5)
        ->runInBackground();
}

Schedule::command('queue:prune-failed --hours=168')->daily();

// Search Console: refresh every connected project once a day (Google updates its data daily).
Schedule::call(function () {
    Project::query()->get()
        ->filter(fn (Project $p) => filled($p->setting('gsc.property')))
        ->each(fn (Project $p) => \App\Modules\SearchConsole\Jobs\SyncSearchConsole::dispatch($p->id));
})->dailyAt('04:15')->name('gsc:sync-all');

// Google Analytics 4: the same, half an hour later.
Schedule::call(function () {
    Project::query()->get()
        ->filter(fn (Project $p) => filled($p->setting('ga4.property')))
        ->each(fn (Project $p) => \App\Modules\Analytics\Jobs\SyncAnalytics::dispatch($p->id));
})->dailyAt('04:45')->name('ga4:sync-all');

// Scheduled crawls: projects set to crawl weekly or monthly start a new crawl once the last one is that old.
Schedule::call(fn () => app(\App\Modules\Projects\Services\ProjectService::class)->startScheduledCrawls())
    ->hourlyAt(10)->name('crawls:scheduled')->withoutOverlapping();

// Rank tracking: each morning queue a Google search for every Keyword Map keyword last checked a week ago
// (new keywords straight away), then pick up the finished searches every 10 minutes.
Schedule::call(function () {
    $ranks = app(\App\Modules\Keywords\Ranks\RankService::class);
    foreach (Project::query()->get() as $project) {
        try {
            $ranks->queueDue($project);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Rank queue failed', ['project' => $project->id, 'error' => $e->getMessage()]);
        }
    }
})->dailyAt('03:30')->name('ranks:queue')->withoutOverlapping();

Schedule::call(fn () => app(\App\Modules\Keywords\Ranks\RankService::class)->collect())
    ->everyTenMinutes()->name('ranks:collect')->withoutOverlapping();
