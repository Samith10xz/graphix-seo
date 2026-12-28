<?php

namespace App\Modules\Crawler\Services;

use App\Modules\Projects\Models\Project;

/**
 * A project's crawl settings (project settings key "crawl"), with defaults, plus the
 * rules that use them. Copied into the crawl's state when it starts, so changing the
 * settings never alters a crawl that is already running.
 */
final class CrawlOptions
{
    public const SPEEDS = ['gentle' => 'Gentle (1 page at a time, 1s pause)', 'normal' => 'Normal', 'fast' => 'Fast (shorter pauses, sites you manage)'];

    public const AGENTS = [
        'bot' => 'Graphix SEO bot',
        'chrome' => 'Chrome on a computer',
        'mobile' => 'Chrome on a phone',
    ];

    public const SCHEDULES = ['off' => 'Only when I start it', 'weekly' => 'Every week', 'monthly' => 'Every month'];

    public const RULE_TYPES = ['contains' => 'Page source contains', 'regex' => 'Regex', 'css' => 'CSS selector', 'xpath' => 'XPath'];

    public const MAX_RULES = 5;

    public static function defaults(): array
    {
        return ['speed' => 'normal', 'user_agent' => 'bot', 'max_depth' => null, 'include' => [], 'exclude' => [], 'schedule' => 'off', 'rules' => []];
    }

    public static function forProject(Project $project): array
    {
        $saved = (array) $project->setting('crawl', []);

        return array_merge(self::defaults(), array_intersect_key($saved, self::defaults()));
    }

    public static function userAgent(string $key): string
    {
        return match ($key) {
            'chrome' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 GraphixSEO',
            'mobile' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36 GraphixSEO',
            default => (string) config('crawler.user_agent'),
        };
    }

    /** [concurrency, pause between batches in ms] */
    public static function pace(string $speed): array
    {
        return match ($speed) {
            'gentle' => [1, 1000],
            // Not above 5 at once: more parallel downloads can crash PHP on shared hosting.
            'fast' => [min(5, max(1, (int) config('crawler.concurrency', 5))), 100],
            default => [(int) config('crawler.concurrency', 5), (int) config('crawler.delay_ms', 300)],
        };
    }

    /**
     * Include / exclude rules match the address. A rule wrapped in slashes is a regex
     * (/\/blog\/\d+/), anything else is plain text the address must contain.
     * With include rules, only matching addresses are crawled; exclude rules always win.
     */
    public static function allows(array $options, string $url): bool
    {
        foreach ($options['exclude'] ?? [] as $rule) {
            if (self::matches($rule, $url)) {
                return false;
            }
        }
        $include = $options['include'] ?? [];
        if ($include === []) {
            return true;
        }
        foreach ($include as $rule) {
            if (self::matches($rule, $url)) {
                return true;
            }
        }

        return false;
    }

    public static function matches(string $rule, string $url): bool
    {
        if (self::isRegex($rule)) {
            return @preg_match($rule.'iu', $url) === 1;
        }

        return stripos($url, $rule) !== false;
    }

    public static function isRegex(string $rule): bool
    {
        return strlen($rule) > 2 && $rule[0] === '/' && str_ends_with($rule, '/');
    }

    /** Null when the pattern is usable, otherwise why not. */
    public static function patternProblem(string $rule): ?string
    {
        if (self::isRegex($rule) && @preg_match($rule.'u', '') === false) {
            return "\"{$rule}\" is not a valid regex.";
        }

        return null;
    }
}
