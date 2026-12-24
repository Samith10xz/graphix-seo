<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Crawler\Analysis\Url;
use App\Modules\Crawler\Models\Crawl;
use App\Modules\Crawler\Models\Issue;
use App\Modules\Crawler\Models\Link;
use App\Modules\Crawler\Models\Page;
use App\Modules\Crawler\Services\Fetcher;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Models\StepRow;
use App\Modules\Plan\Support\SiteData;
use App\Modules\Plan\Support\StepResult;
use App\Modules\Projects\Models\Project;

/** Dead addresses that need a redirect, and links that still go through one. */
class RedirectionHandler extends TableStepHandler
{
    public const REDIRECT = 'Add a 301 redirect';
    public const RELINK = 'Update the links';

    /** Gone for good. A 500 or a timeout is a server problem for the Technical Audit, not a redirect. */
    private const GONE = [404, 410];

    /** Search Console pages missing from the crawl that are looked up per refresh. */
    private const MAX_LOOKUPS = 60;

    public function __construct(private SiteData $site, private Fetcher $fetcher) {}

    public function intro(): string
    {
        return 'Addresses on this site that no longer work but still get links or Google visits, and links that point at a redirect. Check each new address before approving.';
    }

    public function columns(): array
    {
        return [
            'url' => ['Old address', 'url'],
            'action' => ['Action', 'pill', ['map' => [self::REDIRECT => 'crit', self::RELINK => 'warn']]],
            'status' => ['Answer', 'text'],
            'links' => ['Pages linking', 'num'],
            'clicks' => ['Google clicks (28 days)', 'num'],
            'to' => ['New address', 'url', ['edit' => true]],
        ];
    }

    public function build(Project $project, ProjectStep $step): StepResult
    {
        $crawl = $this->site->crawl($project);
        if (! $crawl) {
            return StepResult::needs(SiteData::NO_CRAWL);
        }

        $search = $this->site->searchByPage($project);
        $dead = $this->dead($project, $crawl, $search);
        $live = $dead ? $this->site->livePages($crawl)->pluck('url')->all() : [];

        $rows = [];
        foreach ($dead as $url => $d) {
            $rows[] = ['key' => 'dead:'.$url, 'data' => [
                'url' => $url, 'action' => self::REDIRECT, 'status' => 'Error '.$d['status'],
                'links' => $d['links'], 'clicks' => $search[Page::hashUrl($url)]['clicks'] ?? 0,
                'to' => self::suggest($url, $live),
            ]];
        }
        usort($rows, fn ($a, $b) => [$b['data']['clicks'], $b['data']['links']] <=> [$a['data']['clicks'], $a['data']['links']]);

        return new StepResult(array_merge($rows, $this->relinks($crawl)),
            notice: $rows ? 'Suggested addresses are guesses from the words in the address. Empty ones had no close match.' : null);
    }

    /** @return array<string, array{status:int, links:int}> dead addresses on this site */
    private function dead(Project $project, Crawl $crawl, array $search): array
    {
        $dead = [];
        $links = Link::where('crawl_id', $crawl->id)->where('internal', true)->whereIn('status_code', self::GONE)->toBase()
            ->selectRaw('to_url, status_code, COUNT(DISTINCT from_hash) AS sources')->groupBy('to_url', 'status_code')->get();
        foreach ($links as $l) {
            $dead[$l->to_url] = ['status' => (int) $l->status_code, 'links' => (int) $l->sources];
        }
        $known = array_flip(array_map(Page::hashUrl(...), array_keys($dead)));
        foreach ($crawl->pages()->whereIn('status_code', self::GONE)->get(['url', 'url_hash', 'status_code', 'inlinks']) as $p) {
            if (! isset($known[$p->url_hash])) {
                $dead[$p->url] = ['status' => $p->status_code, 'links' => $p->inlinks];
            }
        }

        // Pages Google still sends people to, but that nothing on the site links to any more.
        $crawled = $crawl->pages()->pluck('id', 'url_hash');
        $lookup = [];
        foreach ($search as $hash => $s) {
            if (! isset($crawled[$hash]) && ! isset($known[$hash]) && Url::bareHost($s['url']) === Url::bareHost($project->url)) {
                $lookup[$s['url']] = $s['impressions'];
            }
        }
        arsort($lookup);
        foreach ($this->fetcher->statuses(array_slice(array_keys($lookup), 0, self::MAX_LOOKUPS)) as $url => $status) {
            if (in_array($status, self::GONE, true)) {
                $dead[$url] = ['status' => $status, 'links' => 0];
            }
        }

        return $dead;
    }

    /** Internal links that go through a redirect: point them at the final address. */
    private function relinks(Crawl $crawl): array
    {
        $targets = [];
        $redirects = Issue::where('issues.crawl_id', $crawl->id)->where('code', 'redirect')
            ->join('pages', 'pages.id', '=', 'issues.page_id')->toBase()->get(['pages.url_hash', 'issues.message']);
        foreach ($redirects as $r) {
            if (preg_match('/\((\d{3})\) to (https?:\/\/\S+)\. Update/', $r->message, $m)) {
                $targets[$r->url_hash] = ['status' => $m[1], 'to' => $m[2]];
            }
        }

        $rows = [];
        foreach (array_chunk(array_keys($targets), 500) as $hashes) {
            $links = Link::where('crawl_id', $crawl->id)->where('internal', true)->whereIn('to_hash', $hashes)->toBase()
                ->selectRaw('to_url, to_hash, COUNT(DISTINCT from_hash) AS sources')->groupBy('to_url', 'to_hash')->get();
            foreach ($links as $l) {
                ['status' => $status, 'to' => $to] = $targets[$l->to_hash];
                // /about and /about/ share a hash: only the one that is not the final address redirects.
                if ($l->to_url !== $to) {
                    $rows[] = ['key' => 'relink:'.$l->to_url, 'data' => [
                        'url' => $l->to_url, 'action' => self::RELINK, 'status' => 'Redirect '.$status,
                        'links' => (int) $l->sources, 'clicks' => null, 'to' => $to,
                    ]];
                }
            }
        }
        usort($rows, fn ($a, $b) => $b['data']['links'] <=> $a['data']['links']);

        return $rows;
    }

    /** The live address that shares most words with the dead one, or '' when none is close. */
    public static function suggest(string $dead, array $live): string
    {
        $words = fn (string $url) => array_values(array_unique(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(rawurldecode((string) parse_url($url, PHP_URL_PATH)))),
            fn ($w) => $w !== '' && ! in_array($w, ['html', 'htm', 'php', 'index', 'the', 'and', 'of', 'in', 'a'], true),
        )));
        $from = $words($dead);
        if ($from === []) {
            return '';
        }

        $best = '';
        $top = 0.5; // at least half of all the words in the two addresses must be shared
        foreach ($live as $url) {
            $to = $words($url);
            $all = count(array_unique(array_merge($from, $to)));
            $score = $all ? count(array_intersect($from, $to)) / $all : 0;
            if ($score > $top || ($score === $top && $best === '')) {
                [$best, $top] = [$url, $score];
            }
        }

        return $best;
    }

    public function cleanEdit(Project $project, string $column, string $value): string
    {
        return $column === 'to' && $value !== '' ? KeywordService::absoluteUrl($project, $value) : $value;
    }

    public function validate(ProjectStep $step): array
    {
        $empty = $this->kept($step)->filter(fn ($r) => blank($r->value('to')))->count();

        return $empty > 0
            ? ["{$empty} address(es) have no new address yet. Fill them in, or dismiss the ones that should stay gone."]
            : parent::validate($step);
    }

    public function task(StepRow $row): ?array
    {
        $to = $row->value('to');
        if (blank($to)) {
            return null; // nothing to do until someone picks the new address
        }
        $relink = $row->data['action'] === self::RELINK;

        return [
            'title' => $relink ? 'Update links that go through a redirect' : 'Redirect a dead address',
            'detail' => $relink ? "Change the links to: {$to}" : "Add a 301 redirect to: {$to}",
            'url' => $row->data['url'],
            'check' => ['type' => $relink ? 'relink' : 'redirect', 'from' => $row->data['url'], 'to' => $to],
        ];
    }

    /**
     * Apache rules for the approved redirects. Addresses with a ?query are left out: RedirectMatch cannot see it.
     *
     * @return array{rules:string, skipped:int}
     */
    public static function apacheRules(iterable $rows): array
    {
        $rules = [];
        $skipped = 0;
        foreach ($rows as $row) {
            $to = (string) $row->value('to');
            if ($row->data['action'] !== self::REDIRECT || $to === '') {
                continue;
            }
            $path = rawurldecode((string) parse_url($row->data['url'], PHP_URL_PATH));
            if (parse_url($row->data['url'], PHP_URL_QUERY) || trim($path, '/') === '' || preg_match('/["\\\\\s$]/', $to) || preg_match('/["\r\n]/', $path)) {
                $skipped++;

                continue;
            }
            $rules[] = 'RedirectMatch 301 "^'.preg_quote(rtrim($path, '/')).'/?$" "'.$to.'"';
        }

        return ['rules' => implode("\n", $rules), 'skipped' => $skipped];
    }
}
