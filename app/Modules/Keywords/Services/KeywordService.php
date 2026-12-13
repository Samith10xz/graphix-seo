<?php

namespace App\Modules\Keywords\Services;

use App\Modules\Keywords\Jobs\AnalyzeKeywordUsage;
use App\Modules\Keywords\Models\Keyword;
use App\Modules\Keywords\Models\KeywordPageUsage;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Str;

/** Adding keywords and re-checking their placement. Shared by the Keyword Tracker screen and the Claude connector. */
class KeywordService
{
    public const MAX_KEYWORDS = 500;

    public function __construct(private KeywordInsights $insights) {}

    /**
     * Add keywords, each with an optional target page. Existing keywords keep their data;
     * a given target replaces the old one.
     *
     * @param  iterable<array{0:string,1:?string}>  $entries  [phrase, target]
     * @return array{added:int, updated:int, skipped:int}
     */
    public function add(Project $project, iterable $entries): array
    {
        $existing = $project->keywords()->count();
        $out = ['added' => 0, 'updated' => 0, 'skipped' => 0];

        foreach ($entries as [$phrase, $target]) {
            $phrase = Str::of((string) $phrase)->squish()->lower()->limit(190, '')->value();
            if ($phrase === '') {
                continue;
            }

            $keyword = Keyword::firstOrNew(['project_id' => $project->id, 'keyword' => $phrase]);
            if (! $keyword->exists) {
                if ($existing + $out['added'] >= self::MAX_KEYWORDS) {
                    $out['skipped']++;

                    continue;
                }
                $keyword->source = 'manual';
                $out['added']++;
            } elseif ($target) {
                $out['updated']++;
            }
            if ($target) {
                $keyword->target_url = $this->absoluteUrl($project, $target);
            }
            $keyword->save();
        }

        $this->reanalyse($project);

        return $out;
    }

    /** Parse the textarea format: one per line, optional target after a comma, tab or "|". */
    public static function parseLines(string $text): array
    {
        $entries = [];
        foreach (preg_split('/\R/', $text) as $line) {
            $entries[] = array_pad(preg_split('/\s*[,\t|]\s*/', trim($line), 2), 2, null);
        }

        return $entries;
    }

    public function setTarget(Project $project, Keyword $keyword, ?string $target): void
    {
        $keyword->update(['target_url' => filled($target) ? $this->absoluteUrl($project, $target) : null]);
        $this->reanalyse($project);
    }

    /** Queue a fresh placement check on the latest finished crawl. False when there is no crawl yet. */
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

    /** Accepts "/rates/", "rates" or a full URL on the project's site. */
    public function absoluteUrl(Project $project, string $value): string
    {
        $value = trim($value);
        if (preg_match('#^https?://#i', $value)) {
            return mb_substr($value, 0, 2048);
        }

        return rtrim($project->url, '/').'/'.ltrim($value, '/');
    }
}
