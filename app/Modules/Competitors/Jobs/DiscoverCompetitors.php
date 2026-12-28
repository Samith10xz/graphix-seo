<?php

namespace App\Modules\Competitors\Jobs;

use App\Contracts\KeywordDataProvider;
use App\Modules\AI\AiManager;
use App\Modules\Competitors\Models\Competitor;
use App\Modules\Competitors\Services\GeminiCompetitorFinder;
use App\Modules\Competitors\Services\SnapshotService;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Projects\Models\Project;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 1 automation:
 *  1. ask the data provider which domains share the most keywords with the project
 *     (skipped with a notice when no provider is set up: competitors can be added by hand)
 *  2. fetch every included site's home page for a free side-by-side comparison
 *  3. ask the AI for plain-English gaps, based only on those numbers
 *  4. put the step into review
 */
class DiscoverCompetitors implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;
    public int $timeout = 300;

    /** Details of the Gemini backup search, shown to the team for checking. */
    private ?array $searchDebug = null;

    public function __construct(public int $projectId, public int $stepId, public bool $discover = true) {}

    public function handle(KeywordDataProvider $data, AiManager $ai, SnapshotService $snapshots, ?GeminiCompetitorFinder $finder = null): void
    {
        $project = Project::findOrFail($this->projectId);
        $step = ProjectStep::findOrFail($this->stepId);
        $notice = null;

        if ($this->discover && $project->setting('suggest_competitors', true)) {
            try {
                // Every market the project targets: the main one first, then the extra ones.
                $markets = $project->markets();
                $found = [];   // domain => [country => DataForSEO row]
                $failed = [];  // country => error
                foreach ($markets as $m) {
                    try {
                        foreach ($data->competitors($project->domain, $m['country'], $m['language'], 8) as $row) {
                            if ($row['domain'] !== $project->domain) {
                                $found[$row['domain']][$m['country']] = $row;
                            }
                        }
                    } catch (Throwable $e) {
                        $failed[$m['country']] = $e;
                    }
                }
                if (count($failed) === count($markets)) {
                    throw reset($failed); // nothing worked: same handling as before (credit, login …)
                }

                $main = $project->country;
                foreach ($found as $domain => $perMarket) {
                    // Headline numbers from the main market when it has them, else the market where they overlap most.
                    $best = $perMarket[$main] ?? collect($perMarket)->sortByDesc('shared_keywords')->first();
                    $competitor = Competitor::firstOrNew(['project_id' => $project->id, 'domain' => $domain]);
                    $competitor->fill([
                        'shared_keywords' => $best['shared_keywords'],
                        'organic_keywords' => $best['organic_keywords'],
                        'estimated_traffic' => $best['estimated_traffic'],
                        'metrics_at' => now(),
                    ]);
                    $competitor->metrics = array_merge($competitor->metrics ?? [], ['markets' => array_map(fn ($r) => [
                        'shared_keywords' => $r['shared_keywords'], 'organic_keywords' => $r['organic_keywords'], 'estimated_traffic' => $r['estimated_traffic'],
                    ], $perMarket)]);
                    $competitor->save();
                }
                if ($failed) {
                    $notice = 'No DataForSEO data for '.implode(', ', array_map(fn ($c) => \App\Support\Markets::name($c), array_keys($failed))).' this time; the other markets were checked.';
                }

                // DataForSEO answered but knows no competitors: the site ranks for too few searches in
                // these markets. Not an error, but the same backup search helps.
                if ($found === []) {
                    $where = implode(', ', array_map(fn ($m) => \App\Support\Markets::name($m['country']), $markets));
                    $notice = $this->findWithGemini($project, $finder,
                        "DataForSEO has no ranking data for {$project->domain} in {$where} yet: the site ranks for too few Google searches there to match it with competitors.",
                        'DataForSEO has no ranking data for this site in these markets yet');
                }
            } catch (Throwable $e) {
                Log::warning('Competitor discovery skipped', ['project' => $project->id, 'error' => $e->getMessage()]);
                $notice = self::noticeFor($e);
                $notice = $this->findWithGemini($project, $finder, $notice);
            }
        }

        $competitors = $project->competitors()->where('included', true)->orderByDesc('shared_keywords')->get();

        // Free comparison: home page of the project and of each included competitor.
        $own = null;
        try {
            $snaps = $snapshots->forDomains(array_merge([$project->domain], $competitors->pluck('domain')->all()));
            $own = $snaps[$project->domain] ?? null;
            foreach ($competitors as $c) {
                if (isset($snaps[$c->domain])) {
                    $c->update(['metrics' => array_merge($c->metrics ?? [], ['snapshot' => $snaps[$c->domain]])]);
                }
            }
        } catch (Throwable $e) {
            Log::warning('Competitor snapshots failed', ['project' => $project->id, 'error' => $e->getMessage()]);
        }

        // Nothing real to compare: no AI text, and the step stays open saying what is needed.
        $withData = $competitors->filter(fn ($c) => $c->shared_keywords !== null || $c->organic_keywords !== null
            || ($c->metrics['snapshot']['ok'] ?? false));
        $needs = match (true) {
            $competitors->isEmpty() => 'Add 3–5 competitor websites, then press Refresh data.',
            $withData->isEmpty() => 'No data came back for the competitors yet (their home pages could not be reached). Check the domains, then press Refresh data.',
            default => null,
        };

        $insights = null;
        if ($needs === null) {
            try {
                $insights = $ai->run('analysis', 'competitor_insights', $project,
                    system: 'You are a senior SEO strategist. Use ONLY the numbers given; "?" means unknown, never guess it. '
                        .'Write short, plain English for a business owner. Return 3 to 5 bullet points starting with "- ": '
                        .'where the site is behind its competitors and what to do first.',
                    prompt: "Website: {$project->domain} (".($project->niche ?: 'niche not given').", country {$project->country}).\n"
                        .'Its home page: '.self::line($project->domain, $own)."\n\nCompetitors:\n"
                        .$competitors->map(fn ($c) => self::line($c->domain, $c->metrics['snapshot'] ?? null, $c))->implode("\n"),
                )->text;
            } catch (Throwable $e) {
                Log::warning('Competitor insights failed', ['project' => $project->id, 'error' => $e->getMessage()]);
            }
        }

        $step->refresh();
        $step->update([
            'status' => $step->isApproved() ? ProjectStep::APPROVED : ($needs ? ProjectStep::READY : ProjectStep::REVIEW),
            'data' => array_merge($step->data ?? [], [
                'insights' => $insights,
                'own_snapshot' => $own,
                'notice' => $notice,
                'needs' => $needs,
                'search_details' => $this->searchDebug,
                'generated_at' => now()->toIso8601String(),
            ]),
        ]);
    }

    /**
     * Backup discovery when DataForSEO is unavailable: live Google searches through Gemini.
     * Returns the notice to show, or null when Gemini could not help either.
     */
    private function findWithGemini(Project $project, ?GeminiCompetitorFinder $finder, string $dataNotice, string $because = 'DataForSEO is unavailable'): string
    {
        if (! $finder) {
            return $dataNotice;
        }
        if (! config('ai.providers.gemini.api_key')) {
            return $dataNotice.' Backup search with Google is off: add GEMINI_API_KEY on the server to turn it on.';
        }

        try {
            $found = $finder->find($project);
            $this->searchDebug = $finder->lastRun;
        } catch (Throwable $e) {
            $this->searchDebug = $finder->lastRun + ['error' => mb_substr($e->getMessage(), 0, 300)];
            Log::warning('Gemini competitor search failed', ['project' => $project->id, 'error' => $e->getMessage()]);
            $why = preg_match('/Gemini API error (\d{3})/', $e->getMessage(), $m)
                ? match ((int) $m[1]) {
                    400, 401, 403 => 'Gemini did not accept the API key (error '.$m[1].'). Use a key from aistudio.google.com that starts with "AIza".',
                    429 => 'Gemini\'s limit was reached (error 429). Try again later or check the plan in AI Studio.',
                    default => 'Gemini returned error '.$m[1].'.',
                }
                : 'Gemini returned no usable search results.';

            return $dataNotice.' Backup search with Google also failed: '.$why;
        }

        foreach ($found as $row) {
            $competitor = Competitor::firstOrNew(['project_id' => $project->id, 'domain' => $row['domain']]);
            if (! $competitor->exists) {
                $competitor->source = 'search';
            }
            $competitor->metrics = array_merge($competitor->metrics ?? [], [
                'search' => ['keywords' => $row['keywords'], 'why' => $row['why'], 'found_at' => now()->toIso8601String()],
            ]);
            $competitor->save();
        }

        return $found
            ? 'Found '.count($found).' competitor(s) with live Google searches (through Gemini), because '.$because.'. Keyword and traffic numbers appear once DataForSEO has data for them.'
            : $dataNotice.' Google searches (through Gemini) found no clear competitors either. Add them by hand below.';
    }

    /** Plain-English reason automatic discovery did not run. */
    public static function noticeFor(Throwable $e): string
    {
        $msg = $e->getMessage();
        $status = $e instanceof \Illuminate\Http\Client\RequestException ? $e->response->status() : 0;

        return match (true) {
            str_contains($msg, 'login is not set') => 'Automatic discovery is off: no DataForSEO login is set. Add competitors by hand below; the home-page comparison still works.',
            $status === 402 => 'Automatic discovery is paused: the DataForSEO account has no credit left. Top it up at dataforseo.com, then press Refresh data. Meanwhile, add competitors by hand.',
            in_array($status, [401, 403], true) => 'Automatic discovery failed: DataForSEO did not accept the login. Check DATAFORSEO_LOGIN and DATAFORSEO_PASSWORD on the server.',
            str_contains($msg, 'not mapped to a DataForSEO location') => 'Automatic discovery does not cover this project\'s country yet. Add competitors by hand below.',
            default => 'Automatic discovery failed this time. Add competitors by hand below, or press Refresh data later.',
        };
    }

    /** One line of facts for the AI prompt. */
    public static function line(string $domain, ?array $s, ?Competitor $c = null): string
    {
        $parts = [$domain];
        if ($c) {
            $parts[] = 'shared keywords '.($c->shared_keywords ?? '?');
            $parts[] = 'organic keywords '.($c->organic_keywords ?? '?');
            $parts[] = 'est. monthly traffic '.($c->estimated_traffic ?? '?');
            if (! empty($c->metrics['search']['keywords'])) {
                $parts[] = 'seen in Google results for: '.implode(', ', array_slice($c->metrics['search']['keywords'], 0, 5));
            }
        }
        if ($s && ($s['ok'] ?? false)) {
            $parts[] = "home page: SEO score {$s['seo_score']}, AI score {$s['ai_score']}, {$s['word_count']} words, "
                ."load {$s['load_ms']} ms, title {$s['title_length']} chars, meta description {$s['description_length']} chars, "
                .'H1 '.($s['h1'] ? 'yes' : 'missing').', schema '.(implode('/', $s['schema_types']) ?: 'none')
                .", {$s['question_headings']} question headings";
        } else {
            $parts[] = 'home page not reachable';
        }

        return implode(' | ', $parts);
    }

    public function failed(Throwable $e): void
    {
        ProjectStep::whereKey($this->stepId)->where('status', ProjectStep::GENERATING)->update(['status' => ProjectStep::REVIEW]);
        Log::error('DiscoverCompetitors failed', ['project' => $this->projectId, 'error' => $e->getMessage()]);
    }
}
