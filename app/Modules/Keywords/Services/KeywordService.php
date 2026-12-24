<?php

namespace App\Modules\Keywords\Services;

use App\Modules\Crawler\Analysis\Url;
use App\Modules\Keywords\Jobs\AnalyzeKeywordUsage;
use App\Modules\Keywords\Models\Keyword;
use App\Modules\Keywords\Models\KeywordPageUsage;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Adding, retargeting and removing tracked keywords. Shared by the web screens and the MCP tools. */
class KeywordService
{
    public const MAX_KEYWORDS = 500;

    public function __construct(private KeywordInsights $insights) {}

    /**
     * @param  iterable<array{0:string,1:?string}>  $entries  [phrase, target page or null]
     * @return int keywords added (existing ones only get their target updated)
     */
    public function add(Project $project, iterable $entries): int
    {
        // Check every target first, so a bad one saves nothing rather than half the list.
        $entries = is_array($entries) ? $entries : iterator_to_array($entries, false);
        foreach ($entries as [$phrase, $target]) {
            if (filled($target) && self::cleanPhrase((string) $phrase) !== '') {
                self::absoluteUrl($project, (string) $target);
            }
        }

        $existing = $project->keywords()->count();
        $added = 0;
        foreach ($entries as [$phrase, $target]) {
            $phrase = self::cleanPhrase((string) $phrase);
            if ($phrase === '') {
                continue;
            }

            $keyword = Keyword::firstOrNew(['project_id' => $project->id, 'keyword' => $phrase]);
            if (! $keyword->exists) {
                if ($existing + $added >= self::MAX_KEYWORDS) {
                    continue;
                }
                $keyword->source = 'manual';
                $added++;
            }
            if ($target) {
                $keyword->target_url = self::absoluteUrl($project, $target);
            }
            $keyword->save();
        }

        $this->reanalyse($project);

        return $added;
    }

    public function setTarget(Project $project, Keyword $keyword, ?string $target): void
    {
        $keyword->update(['target_url' => filled($target) ? self::absoluteUrl($project, $target) : null]);
        $this->reanalyse($project);
    }

    public function find(Project $project, string $phrase): ?Keyword
    {
        return $project->keywords()->where('keyword', self::cleanPhrase($phrase))->first();
    }

    /** Re-run placement checks on the latest finished crawl. False when there is no crawl yet. */
    public function reanalyse(Project $project): bool
    {
        $crawl = $this->insights->latestCrawl($project);
        if (! $crawl) {
            return false;
        }
        // Mapping can move the target page, so start from a clean slate for this crawl.
        KeywordPageUsage::whereIn('keyword_id', $project->keywords()->select('id'))
            ->whereIn('page_id', $crawl->pages()->select('id'))
            ->delete();
        AnalyzeKeywordUsage::dispatch($crawl->id);

        return true;
    }

    public static function cleanPhrase(string $phrase): string
    {
        return Str::of($phrase)->squish()->lower()->limit(190, '')->value();
    }

    /**
     * Accepts "/rates/", "rates" or a full URL on the project's site (www or not).
     *
     * @throws InvalidArgumentException for a URL on another site
     */
    public static function absoluteUrl(Project $project, string $value): string
    {
        $value = trim($value);
        if (preg_match('#^https?://#i', $value)) {
            $host = preg_replace('/^www\./', '', strtolower((string) parse_url($value, PHP_URL_HOST)));
            if ($host !== preg_replace('/^www\./', '', strtolower((string) $project->domain))) {
                throw new InvalidArgumentException("The target page must be on {$project->domain}: {$value}");
            }

            return mb_substr($value, 0, 2048);
        }

        return rtrim($project->url, '/').'/'.ltrim($value, '/');
    }

    /**
     * A stored target on the address the crawler uses, for matching with crawled pages: it may
     * have been typed with the other of www/non-www or http/https.
     */
    public static function crawledUrl(Project $project, string $target): string
    {
        return Url::origin($project->url).substr($target, strlen(Url::origin($target)));
    }
}
