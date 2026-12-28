<?php

namespace App\Modules\Keywords\Ranks;

use App\Contracts\RankTracker;
use App\Modules\Keywords\Models\Keyword;
use App\Modules\Keywords\Models\RankCheck;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Weekly Google positions for the Keyword Map: Google of the project's main market, on mobile.
 * queueDue() posts a search for every targeted keyword whose last check is a week old (new keywords
 * at once); collect() fetches the finished searches and records where the site appears.
 */
class RankService
{
    public const DEVICE = 'mobile';

    public const EVERY_DAYS = 7;

    /** A queued task older than this is given up and posted again. */
    public const TASK_EXPIRES_HOURS = 24;

    public function __construct(private RankTracker $tracker) {}

    /** @return int keywords queued */
    public function queueDue(Project $project): int
    {
        return $this->queue($project, $this->free($project)
            ->where(fn ($q) => $q->whereNull('ranked_on')->orWhere('ranked_on', '<=', now()->subDays(self::EVERY_DAYS - 1)->toDateString()))
            ->pluck('keyword', 'id')->all());
    }

    /**
     * Check now every targeted keyword whose last check has no top-10 results saved (checks from before
     * they were kept), so Intent Analysis can see what kind of page Google ranks. @return int keywords queued
     */
    public function queueForTopResults(Project $project): int
    {
        return $this->queue($project, $this->free($project)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('rank_checks')->whereColumn('rank_checks.keyword_id', 'keywords.id')->whereNotNull('top_results'))
            ->pluck('keyword', 'id')->all());
    }

    /** Targeted, tracked keywords with no search waiting in the queue. */
    private function free(Project $project)
    {
        return $project->keywords()->where('status', 'targeting')->where('track_rank', true)
            ->where(fn ($q) => $q->whereNull('rank_task_id')->orWhere('rank_task_at', '<', now()->subHours(self::TASK_EXPIRES_HOURS)));
    }

    /** @param array<int,string> $due keyword id => phrase */
    private function queue(Project $project, array $due): int
    {
        if ($due === []) {
            return 0;
        }
        $market = $project->markets()[0];
        $tasks = $this->tracker->post($due, $market['country'], $market['language'], self::DEVICE);
        foreach ($tasks as $id => $taskId) {
            Keyword::whereKey($id)->update(['rank_task_id' => $taskId, 'rank_task_at' => now()]);
        }

        return count($tasks);
    }

    /** @return int checks recorded */
    public function collect(int $limit = 150): int
    {
        $done = 0;
        $pending = Keyword::with('project')->whereNotNull('rank_task_id')->orderBy('rank_task_at')->limit($limit)->get();
        foreach ($pending as $keyword) {
            try {
                $result = $this->tracker->result($keyword->rank_task_id);
            } catch (Throwable $e) {
                Log::warning('Rank check failed', ['keyword' => $keyword->id, 'error' => $e->getMessage()]);
                $keyword->update(['rank_task_id' => null, 'rank_task_at' => null]);

                continue;
            }
            if ($result === null) {
                continue;
            }
            $this->record($keyword, $result['items']);
            $done++;
        }

        return $done;
    }

    /** Where the project's domain first appears in the organic results; null when not in the top 100. */
    public static function findPosition(string $domain, array $items): array
    {
        $own = preg_replace('/^www\./', '', mb_strtolower($domain));
        foreach ($items as $i) {
            $host = preg_replace('/^www\./', '', mb_strtolower($i['domain']));
            if ($i['type'] === 'organic' && ($host === $own || str_ends_with($host, '.'.$own))) {
                return [$i['rank'], self::cleanUrl($i['url'])];
            }
        }

        return [null, null];
    }

    /** Drop Google's tracking tags (srsltid, utm_*) so one page is always one URL. */
    public static function cleanUrl(?string $url): ?string
    {
        if (! $url || ! str_contains($url, '?')) {
            return $url;
        }
        [$base, $query] = explode('?', $url, 2);
        parse_str(explode('#', $query)[0], $params);
        $params = array_filter($params, fn ($k) => $k !== 'srsltid' && ! str_starts_with((string) $k, 'utm_'), ARRAY_FILTER_USE_KEY);

        return $params ? $base.'?'.http_build_query($params) : $base;
    }

    public function record(Keyword $keyword, array $items): void
    {
        [$position, $url] = self::findPosition($keyword->project->domain, $items);
        $features = array_values(array_unique(array_filter(array_map(fn ($i) => $i['type'] !== 'organic' ? $i['type'] : null, $items))));
        $today = now()->toDateString();
        $top = array_values(array_map(fn ($i) => ['rank' => $i['rank'], 'domain' => $i['domain'], 'url' => self::cleanUrl($i['url'])],
            array_slice(array_values(array_filter($items, fn ($i) => $i['type'] === 'organic')), 0, 10)));
        RankCheck::updateOrCreate(['keyword_id' => $keyword->id, 'checked_on' => $today, 'device' => self::DEVICE],
            ['position' => $position, 'ranking_url' => $url, 'serp_features' => $features, 'top_results' => $top]);
        $keyword->update([
            'position_prev' => $keyword->ranked_on && $keyword->ranked_on->toDateString() !== $today ? $keyword->position : $keyword->position_prev,
            'position' => $position, 'ranking_url' => $url, 'ranked_on' => $today,
            'rank_task_id' => null, 'rank_task_at' => null,
        ]);
    }

    /** Up is good: 12 → 5 is +7. Null when either check is missing; "new" / "lost" for entering or leaving the top 100. */
    public static function change(?int $now, ?int $before, bool $checkedBefore): int|string|null
    {
        return match (true) {
            ! $checkedBefore => null,
            $now !== null && $before === null => 'new',
            $now === null && $before !== null => 'lost',
            $now === null => null,
            default => $before - $now,
        };
    }
}
