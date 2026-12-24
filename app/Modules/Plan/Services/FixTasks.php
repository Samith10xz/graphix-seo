<?php

namespace App\Modules\Plan\Services;

use App\Modules\Crawler\Analysis\Url;
use App\Modules\Crawler\Models\Crawl;
use App\Modules\Crawler\Models\Issue;
use App\Modules\Crawler\Models\Link;
use App\Modules\Crawler\Models\Page;
use App\Modules\Crawler\Services\Fetcher;
use App\Modules\Keywords\Models\KeywordPageUsage;
use App\Modules\Keywords\Services\KeywordInsights;
use App\Modules\Plan\Handlers\TableStepHandler;
use App\Modules\Plan\Models\FixTask;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Models\StepRow;

/** Approved step rows as tasks, and the check of those tasks against each new crawl. */
class FixTasks
{
    /** Redirects and removed pages looked up on the live site per crawl. */
    private const MAX_LIVE_CHECKS = 150;

    public function __construct(private Fetcher $fetcher) {}

    /** Create, update or drop the task of one row to match its state. */
    public function syncRow(ProjectStep $step, TableStepHandler $handler, StepRow $row): void
    {
        $wanted = $row->state === StepRow::APPROVED ? $handler->task($row) : null;
        $task = $row->task;
        if (! $wanted) {
            if ($task?->isPending()) {
                $task->delete(); // finished work stays on record
            }

            return;
        }

        $task ??= new FixTask(['project_id' => $step->project_id, 'step_row_id' => $row->id, 'step_key' => $step->key]);
        $task->fill([
            'title' => mb_substr($wanted['title'], 0, 500), 'detail' => $wanted['detail'] ?? null,
            'url' => isset($wanted['url']) ? mb_substr($wanted['url'], 0, 2048) : null, 'check' => $wanted['check'] ?? null,
        ])->save();
    }

    /** Compare every task that a crawl can confirm with the new crawl. */
    public function verify(Crawl $crawl): void
    {
        $tasks = $crawl->project->fixTasks()->whereNotNull('check')->get();
        $live = $this->liveAnswers($crawl, $tasks);

        foreach ($tasks as $task) {
            $fixed = $this->isFixed($crawl, $task->check, $live);
            if ($fixed === null) {
                continue; // this crawl cannot tell
            }
            // Marked done after the crawl began: the next crawl decides.
            $tooEarly = $task->done_at && $crawl->started_at && $task->done_at->gt($crawl->started_at);
            $task->update(['checked_at' => now()] + match (true) {
                $fixed => $task->status === FixTask::VERIFIED ? [] : ['status' => FixTask::VERIFIED, 'done_at' => $task->done_at ?? now()],
                $task->status === FixTask::VERIFIED, $task->status === FixTask::DONE && ! $tooEarly => ['status' => FixTask::REOPENED, 'done_at' => null],
                default => [],
            });
        }
    }

    /** true = fixed, false = still there, null = this crawl cannot tell. */
    private function isFixed(Crawl $crawl, array $check, array $live): ?bool
    {
        $page = fn (string $url): ?Page => $crawl->pages()->where('url_hash', Page::hashUrl($url))->first();

        switch ($check['type'] ?? '') {
            case 'issue':
                if (Issue::where('crawl_id', $crawl->id)->where('code', $check['code'])->exists()) {
                    return false;
                }

                // Pages the site refused to serve were not checked, so their problems could still be there.
                return ($crawl->summary['throttled'] ?? 0) > 0 ? null : true;

            case 'keyword':
                $score = KeywordPageUsage::where('keyword_id', $check['keyword_id'])->where('is_target', true)
                    ->whereIn('page_id', $crawl->pages()->select('id'))->value('score');

                return $score === null ? null : $score >= KeywordInsights::WELL_PLACED;

            case 'link':
                $from = $page($check['from']);
                if (! $from || $from->status_code !== 200) {
                    return null;
                }

                return Link::where('crawl_id', $crawl->id)->where('from_hash', $from->url_hash)->where('to_hash', Page::hashUrl($check['to']))->exists();

            case 'relink':
                // Compare the full address: /about and /about/ share a hash, but one redirects to the other.
                return ! Link::where('crawl_id', $crawl->id)->where('internal', true)->where('to_hash', Page::hashUrl($check['from']))->where('to_url', $check['from'])->exists();

            case 'schema':
                $p = $page($check['url']);

                return ! $p || $p->status_code !== 200 ? null : in_array($check['schema'], $p->schema_types ?? [], true);

            case 'redirect':
                $r = $live[$check['from']] ?? null;
                if (! $r || in_array($r['status'], [0, ...Fetcher::UNVERIFIED_STATUSES], true)) {
                    return null;
                }

                return $r['status'] === 200 && $r['redirect_status'] !== null && self::same($r['final_url'], $check['to']);

            case 'gone':
                $r = $live[$check['url']] ?? null;
                if (! $r || in_array($r['status'], [0, ...Fetcher::UNVERIFIED_STATUSES], true)) {
                    return null;
                }

                return in_array($r['status'], [404, 410], true) || ($r['redirect_status'] !== null && ! self::same($r['final_url'], $check['url']));
        }

        return null;
    }

    /** The same page: www/non-www, http/https and a final slash do not matter. */
    private static function same(string $a, string $b): bool
    {
        $norm = fn (string $u) => Url::bareHost($u).Url::normalize('/'.ltrim((string) parse_url($u, PHP_URL_PATH), '/')).'?'.parse_url($u, PHP_URL_QUERY);

        return $norm($a) === $norm($b);
    }

    /** Fetch the old addresses of redirect and removal tasks, least recently checked first. */
    private function liveAnswers(Crawl $crawl, $tasks): array
    {
        $host = Url::bareHost($crawl->project->url);
        $urls = $tasks->filter(fn ($t) => in_array($t->check['type'] ?? '', ['redirect', 'gone'], true))
            ->sortBy(fn ($t) => $t->checked_at?->timestamp ?? 0)
            ->map(fn ($t) => $t->check['from'] ?? $t->check['url'])
            ->filter(fn ($u) => Url::bareHost($u) === $host)
            ->unique()->take(self::MAX_LIVE_CHECKS)->values()->all();

        return $urls ? $this->fetcher->many($urls) : [];
    }
}
