<?php

namespace App\Modules\Keywords\Services;

use App\Contracts\KeywordDataProvider;
use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Models\GscQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Plan step 2, Keyword Research: one pool of candidate keywords from every source we have,
 * scored the way the team's keyword workbook does it.
 *
 *  - ideas       DataForSEO keyword ideas around the seed phrases
 *  - ranking     keywords the site already ranks for (with position and page)
 *  - competitor  keywords the top competitors rank for and the site does not
 *  - search_console  real searches from Google Search Console
 *
 * Opportunity score = √volume × (100 − difficulty) ÷ 10 (the square root stops a few huge
 * head terms drowning out winnable long-tail). Verdict: Quick win = 300+ searches at
 * difficulty ≤ 25; Strong = score ≥ 250 at difficulty ≤ 40; otherwise Long game. Calibrated on the
 * team's Lucy & Sam workbook: 2,900 at KD 34 (355) is Strong, 2,400 at KD 42 (284) is Long game.
 */
class KeywordResearch
{
    public const MAX_CANDIDATES = 800;

    public const MAX_SEEDS = 20;

    public const COMPETITORS = 3;

    public const VERDICTS = ['quick_win' => 'Quick win', 'strong' => 'Strong', 'long_game' => 'Long game'];

    public const SOURCES = ['ideas' => 'Keyword ideas', 'ranking' => 'You already rank', 'competitor' => 'Competitor gap', 'search_console' => 'Search Console'];

    /** Problems from individual sources, kept for the page ("Competitor gap: no credit left"). */
    public array $problems = [];

    public function __construct(private KeywordDataProvider $data) {}

    /** Seed phrases to start from when the team has not entered any. */
    public function defaultSeeds(Project $project): array
    {
        $seeds = [];
        if ($project->niche) {
            $seeds[] = $project->niche;
        }
        foreach ($project->keywords()->orderBy('id')->limit(10)->pluck('keyword') as $k) {
            $seeds[] = $k;
        }
        foreach (GscQuery::where('project_id', $project->id)->groupBy('query')->orderByDesc(DB::raw('sum(impressions)'))->limit(10)->pluck('query') as $q) {
            $seeds[] = $q;
        }

        return array_slice(array_values(array_unique(array_map(fn ($s) => mb_strtolower(trim($s)), $seeds))), 0, self::MAX_SEEDS);
    }

    /**
     * @param  list<string>  $seeds
     * @param  list<string>  $exclude  words or phrases; a keyword containing any is dropped
     * @return list<array> candidates, best opportunity first
     */
    public function build(Project $project, array $seeds, array $exclude = []): array
    {
        $this->problems = [];
        $market = $project->markets()[0];
        [$country, $language] = [$market['country'], $market['language']];
        $pool = [];
        $add = function (array $row, string $source, array $extra = []) use (&$pool) {
            $key = mb_strtolower(trim($row['keyword']));
            if ($key === '') {
                return;
            }
            $c = $pool[$key] ?? ['keyword' => $key, 'volume' => null, 'difficulty' => null, 'cpc' => null, 'intent' => null,
                'rank' => null, 'url' => null, 'competitors' => [], 'gsc_clicks' => null, 'gsc_position' => null, 'sources' => []];
            foreach (['volume', 'difficulty', 'cpc', 'intent'] as $f) {
                $c[$f] ??= $row[$f] ?? null;
            }
            foreach ($extra as $f => $v) {
                if ($f === 'competitors') {
                    $c['competitors'] = array_values(array_unique(array_merge($c['competitors'], $v)));
                } elseif ($v !== null) {
                    $c[$f] = $c[$f] === null || $f !== 'rank' ? $v : min($c[$f], $v);
                }
            }
            $c['sources'] = array_values(array_unique(array_merge($c['sources'], [$source])));
            $pool[$key] = $c;
        };

        $try = function (string $label, callable $fn) {
            try {
                return $fn();
            } catch (Throwable $e) {
                Log::warning('Keyword research source failed', ['source' => $label, 'error' => $e->getMessage()]);
                $this->problems[$label] = \App\Modules\Competitors\Jobs\DiscoverCompetitors::noticeFor($e);

                return [];
            }
        };

        foreach ($try('ranking', fn () => $this->data->rankedKeywords($project->domain, $country, $language, 300)) as $r) {
            $add($r, 'ranking', ['rank' => $r['rank'], 'url' => $r['url']]);
        }
        foreach ($try('ideas', fn () => $this->data->keywordIdeas(array_slice($seeds, 0, self::MAX_SEEDS), $country, $language, 300)) as $r) {
            $add($r, 'ideas');
        }
        $rivals = $project->competitors()->where('included', true)->orderByDesc('shared_keywords')->limit(self::COMPETITORS)->pluck('domain');
        foreach ($rivals as $domain) {
            foreach ($try('competitor', fn () => $this->data->domainKeywords($domain, $project->domain, false, $country, $language, 100)) as $r) {
                $add($r, 'competitor', ['competitors' => [$domain]]);
            }
        }
        $gsc = GscQuery::where('project_id', $project->id)->groupBy('query')
            ->select('query', DB::raw('sum(clicks) as clicks'), DB::raw('sum(impressions) as impressions'), DB::raw('sum(position * impressions) / nullif(sum(impressions), 0) as position'))
            ->orderByDesc('impressions')->limit(200)->get();
        foreach ($gsc as $q) {
            $add(['keyword' => $q->query], 'search_console', ['gsc_clicks' => (int) $q->clicks, 'gsc_position' => $q->position !== null ? round((float) $q->position, 1) : null]);
        }

        // Keywords the team marked Not targeting never come back.
        $parked = $project->keywords()->where('status', 'not_targeting')->pluck('keyword')->map(fn ($k) => mb_strtolower($k))->flip();
        $pool = array_diff_key($pool, $parked->all());

        // Competitors' brand names ("babymori") and the team's exclusions never make the list.
        $blocked = array_merge(
            $rivals->map(fn ($d) => mb_strtolower(explode('.', $d)[0]))->filter(fn ($s) => mb_strlen($s) >= 4)->all(),
            array_filter(array_map(fn ($w) => mb_strtolower(trim($w)), $exclude)),
        );
        $out = [];
        foreach ($pool as $c) {
            foreach ($blocked as $b) {
                if ($b !== '' && str_contains(self::squash($c['keyword']), self::squash($b))) {
                    continue 2;
                }
            }
            $out[] = $c + self::score($c['volume'], $c['difficulty']);
        }
        usort($out, fn ($a, $b) => [$b['score'] ?? -1, $b['volume'] ?? 0] <=> [$a['score'] ?? -1, $a['volume'] ?? 0]);

        return array_slice($out, 0, self::MAX_CANDIDATES);
    }

    /**
     * Chosen candidates become tracked keywords with their volume, difficulty, CPC, intent and,
     * when the site already ranks with a page, that page as the target.
     *
     * @return array{added:int, unknown:list<string>}
     */
    public static function addToMap(Project $project, array $candidates, array $chosen, KeywordService $keywords): array
    {
        $pool = collect($candidates)->keyBy('keyword');
        $wanted = array_values(array_unique(array_map(fn ($k) => mb_strtolower(trim((string) $k)), $chosen)));
        $rows = $pool->only($wanted);
        $own = fn (?string $url) => $url && str_contains((string) parse_url($url, PHP_URL_HOST), $project->domain) ? $url : null;
        $added = $rows->isEmpty() ? 0 : $keywords->add($project, $rows->map(fn ($r) => [$r['keyword'], $own($r['url'])])->values()->all());
        foreach ($rows as $r) {
            $project->keywords()->where('keyword', KeywordService::cleanPhrase($r['keyword']))->update(array_filter([
                'volume' => $r['volume'], 'difficulty' => $r['difficulty'], 'cpc' => $r['cpc'], 'intent' => $r['intent'],
            ], fn ($v) => $v !== null) + ['source' => 'research']);
        }

        return ['added' => $added, 'unknown' => array_values(array_diff($wanted, $rows->keys()->all()))];
    }

    /** Words that say nothing about the topic, left out when matching keywords to the seeds. */
    private const GENERIC = ['near', 'best', 'buy', 'cheap', 'online', 'shop', 'store', 'sale', 'uk', 'new', 'the', 'for', 'and',
        'with', 'how', 'what', 'where', 'top', 'from', 'your', 'you', 'are', 'can', 'free', 'deal', 'offer', 'price', 'open', 'opening',
        'time', 'hour', 'brand', 'review', 'cheapest', 'london', 'england', 'outlet'];

    /** Words that mean the same thing for matching ("clothing" counts as "clothes", "newborn" as "baby"). */
    private const SAME = ['clothing' => 'clothe', 'outfit' => 'clothe', 'wear' => 'clothe', 'newborn' => 'baby', 'infant' => 'baby',
        'kids' => 'kid', 'child' => 'kid', 'children' => 'kid', 'childrens' => 'kid', 'toddler' => 'kid'];

    /** "Marks & Spencer" and "marksandspencer.com" compare equal. */
    public static function squash(string $s): string
    {
        return preg_replace('/[^a-z0-9]/', '', str_replace('&', 'and', mb_strtolower($s)));
    }

    /** @return list<string> the words of a phrase, singular and lower-case ("babies' clothes" → baby, clothe) */
    public static function words(string $phrase): array
    {
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($phrase), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            $w = self::SAME[$w] ?? $w;
            if (mb_strlen($w) > 4) {
                $w = preg_replace(['/ies$/', '/(?<=[^s])s$/'], ['y', ''], $w);
            }
            $w = self::SAME[$w] ?? $w;
            if (mb_strlen($w) >= 3 && ! in_array($w, self::GENERIC, true)) {
                $out[] = $w;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * The topic: the words of each seed phrase ("organic baby clothes" → organic, baby, clothe).
     *
     * @return list<list<string>>
     */
    public static function topicWords(array $seeds, array $candidates = []): array
    {
        return array_values(array_filter(array_map(fn ($s) => self::words((string) $s), $seeds)));
    }

    /**
     * On topic: the site already ranks for it or people find the site with it, or it has two words of
     * one seed phrase (all of a one-word seed). "baby boy clothes" and "newborn sleepsuits" pass; "baby
     * bouncer", "kids bikes" or a big general rival's "marks & spencer near me" do not.
     */
    public static function onTopic(array $candidate, array $topicWords): bool
    {
        if (array_intersect($candidate['sources'] ?? [], ['ranking', 'search_console']) !== [] || $topicWords === []) {
            return true;
        }
        $words = self::words($candidate['keyword']);
        foreach ($topicWords as $seed) {
            if (count(array_intersect($seed, $words)) >= min(2, count($seed))) {
                return true;
            }
        }

        return false;
    }

    /** @return array{score:?float, verdict:?string} */
    public static function score(?int $volume, ?int $difficulty): array
    {
        if ($volume === null || $difficulty === null) {
            return ['score' => null, 'verdict' => null];
        }
        $score = round(sqrt(max(0, $volume)) * (100 - min(100, max(0, $difficulty))) / 10, 1);
        $verdict = match (true) {
            $volume >= 300 && $difficulty <= 25 => 'quick_win',
            $difficulty <= 40 && $score >= 250 => 'strong',
            default => 'long_game',
        };

        return ['score' => $score, 'verdict' => $verdict];
    }
}
