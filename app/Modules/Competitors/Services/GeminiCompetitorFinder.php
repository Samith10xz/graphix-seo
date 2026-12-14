<?php

namespace App\Modules\Competitors\Services;

use App\Modules\AI\AiManager;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use RuntimeException;

/**
 * Finds search competitors with Gemini + Google Search grounding: Gemini runs real
 * Google searches for the project's keywords in its country and names the business
 * sites that come up. A domain is only kept when it appears in the search sources
 * Google returned, so nothing comes from the model's memory.
 *
 * Gives no keyword, traffic or backlink numbers: those need a data provider.
 */
class GeminiCompetitorFinder
{
    /** Big platforms that rank for everything but are not business competitors. */
    public const IGNORE = [
        'google.com', 'youtube.com', 'facebook.com', 'instagram.com', 'linkedin.com', 'twitter.com', 'x.com',
        'tiktok.com', 'pinterest.com', 'reddit.com', 'quora.com', 'wikipedia.org', 'amazon.com', 'amazon.co.uk',
        'ebay.com', 'ebay.co.uk', 'etsy.com', 'alibaba.com', 'aliexpress.com', 'yelp.com', 'tripadvisor.com',
        'medium.com', 'apple.com', 'trustpilot.com', 'indeed.com', 'glassdoor.com', 'yellowpages.com', 'vertexaisearch.cloud.google.com',
    ];

    /** What the last search returned, for the "Search details" box (proposed vs. Google sources). */
    public array $lastRun = [];

    public function __construct(private AiManager $ai) {}

    /**
     * @return list<array{domain:string, keywords:list<string>, why:?string}>
     */
    public function find(Project $project, int $limit = 8): array
    {
        $keywords = $project->keywords()->orderByRaw('volume is null')->orderByDesc('volume')->limit(6)->pluck('keyword')->all();
        $country = ProjectController::COUNTRIES[$project->country] ?? $project->country;

        $what = $keywords
            ? 'Search Google for each of these keywords as a searcher in '.$country.' would: '.implode('; ', $keywords).'.'
            : 'First look up '.$project->domain.' to see what it offers'.($project->niche ? " (niche: {$project->niche})" : '')
                .", then search Google for 3 to 5 phrases a customer in {$country} would use to find that kind of business.";

        $system = 'You are an SEO researcher. Today is '.now()->format('j F Y').'. Your own knowledge of which sites rank is out of date, '
            .'so you must run Google searches before answering and base the answer only on those results. '
            .'List businesses that compete for the same customers: skip marketplaces, social networks, directories, news sites, Wikipedia and '
            .$project->domain.' itself.';
        $prompt = $what."\n\nThen list up to {$limit} competing websites, most often seen first, one per line, in exactly this form:\n"
            ."domain.com | keyword it showed up for; another keyword | one short sentence on what they offer\n"
            .'Write domains without https:// or www. No other text.';

        $response = $this->ask($project, $system, $prompt);
        $evidence = $this->sourceDomains($response->meta['grounding'] ?? []);
        $attempts = 1;
        if ($evidence === []) {
            // Gemini decided it did not need to search: ask once more, firmly.
            $response = $this->ask($project, $system, "Run a Google search for each keyword below now. Do not answer from memory.\n\n".$prompt);
            $evidence = $this->sourceDomains($response->meta['grounding'] ?? []);
            $attempts = 2;
        }

        $proposed = $this->parseLines($response->text);
        $this->lastRun = [
            'model' => $response->model,
            'attempts' => $attempts,
            'queries' => array_slice($response->meta['grounding']['webSearchQueries'] ?? [], 0, 10),
            'sources' => array_slice($evidence, 0, 30),
            'proposed' => array_slice(array_column($proposed, 'domain'), 0, 20),
            'answer_read' => $proposed !== [],
            'finish_reason' => $response->meta['finish_reason'] ?? null,
            'thinking_tokens' => $response->meta['thinking_tokens'] ?? null,
            'also_tried' => $response->meta['also_tried'] ?? [],
            'answer_start' => mb_substr($response->text, 0, 200),
        ];
        if ($evidence === []) {
            throw new RuntimeException('Gemini did not return any Google search sources');
        }

        $out = [];
        foreach ($proposed as $row) {
            $domain = self::clean((string) ($row['domain'] ?? ''));
            if ($domain === '' || isset($out[$domain]) || $this->isOwn($domain, $project->domain) || $this->ignored($domain)) {
                continue;
            }
            if (! $this->seen($domain, $evidence)) {
                continue; // not in the search sources: could be from memory, so leave it out
            }
            $out[$domain] = [
                'domain' => $domain,
                'keywords' => array_values(array_slice(array_filter(array_map('strval', (array) ($row['keywords'] ?? []))), 0, 10)),
                'why' => isset($row['why']) ? mb_substr((string) $row['why'], 0, 240) : null,
            ];
            if (count($out) >= $limit) {
                break;
            }
        }

        return array_values($out);
    }

    private function ask(Project $project, string $system, string $prompt): \App\Modules\AI\AiResponse
    {
        // generous limit: newer Gemini models spend part of it thinking before they answer
        return $this->ai->run('search', 'competitor_discovery', $project, system: $system, prompt: $prompt,
            options: ['google_search' => true, 'max_tokens' => 16384]);
    }

    /**
     * Read "domain | keyword; keyword | why" lines (JSON answers are accepted too).
     *
     * @return list<array{domain:string, keywords:list<string>, why:?string}>
     */
    public function parseLines(string $text): array
    {
        $json = (new \App\Modules\AI\AiResponse($text, ''))->json();
        if (is_array($json['competitors'] ?? null)) {
            return array_values(array_filter(array_map(fn ($r) => is_array($r) ? [
                'domain' => (string) ($r['domain'] ?? ''),
                'keywords' => (array) ($r['keywords'] ?? []),
                'why' => $r['why'] ?? null,
            ] : null, $json['competitors'])));
        }

        $rows = [];
        foreach (preg_split('/\R/', $text) as $line) {
            $line = trim(preg_replace('/^\s*([-*•]|\d+[.)])\s*/u', '', str_replace(['**', '`'], '', $line)));
            if (! str_contains($line, '|')) {
                continue;
            }
            $parts = array_map('trim', explode('|', $line));
            if (self::clean($parts[0]) === '') {
                continue;
            }
            $rows[] = [
                'domain' => $parts[0],
                'keywords' => array_values(array_filter(array_map('trim', explode(';', $parts[1] ?? '')))),
                'why' => $parts[2] ?? null,
            ];
        }

        return $rows;
    }

    /** Domains named by the grounding sources (titles are usually the site's domain). */
    public function sourceDomains(array $grounding): array
    {
        $domains = [];
        foreach ($grounding['groundingChunks'] ?? [] as $chunk) {
            foreach ([$chunk['web']['domain'] ?? null, $chunk['web']['title'] ?? null, parse_url((string) ($chunk['web']['uri'] ?? ''), PHP_URL_HOST)] as $candidate) {
                $d = self::clean((string) $candidate);
                if ($d !== '' && $d !== 'vertexaisearch.cloud.google.com') {
                    $domains[$d] = true;
                }
            }
        }

        return array_keys($domains);
    }

    public static function clean(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('#^https?://#', '', $value);
        $value = preg_replace('#^www\.#', '', explode('/', $value)[0]);

        return preg_match('/^(?=.{4,253}$)([a-z0-9-]+\.)+[a-z]{2,}$/', $value) ? $value : '';
    }

    private function seen(string $domain, array $evidence): bool
    {
        foreach ($evidence as $e) {
            if ($e === $domain || str_ends_with($e, '.'.$domain) || str_ends_with($domain, '.'.$e)) {
                return true;
            }
        }

        return false;
    }

    private function isOwn(string $domain, string $own): bool
    {
        return $domain === $own || str_ends_with($domain, '.'.$own);
    }

    private function ignored(string $domain): bool
    {
        foreach (self::IGNORE as $big) {
            if ($domain === $big || str_ends_with($domain, '.'.$big)) {
                return true;
            }
        }

        return false;
    }
}
