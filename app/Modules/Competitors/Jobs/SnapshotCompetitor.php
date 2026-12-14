<?php

namespace App\Modules\Competitors\Jobs;

use App\Modules\Competitors\Models\Competitor;
use App\Modules\Competitors\Services\SnapshotService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Home-page comparison for one competitor added by hand. */
class SnapshotCompetitor implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 60;

    public function __construct(public int $competitorId) {}

    public function handle(SnapshotService $snapshots): void
    {
        $competitor = Competitor::find($this->competitorId);
        if (! $competitor) {
            return;
        }

        $snap = $snapshots->forDomains([$competitor->domain])[$competitor->domain] ?? null;
        if ($snap) {
            $competitor->update(['metrics' => array_merge($competitor->metrics ?? [], ['snapshot' => $snap])]);
        }
    }
}
