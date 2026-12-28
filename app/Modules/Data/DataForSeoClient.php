<?php

namespace App\Modules\Data;

use App\Contracts\KeywordDataProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * DataForSEO adapter. Every result is cached (config services.dataforseo.cache_days)
 * so repeated lookups for the same domain or keywords cost nothing.
 */
class DataForSeoClient implements KeywordDataProvider
{
    public function competitors(string $domain, string $country, string $language, int $limit = 10): array
    {
        $result = $this->post('dataforseo_labs/google/competitors_domain/live', [[
            'target' => $domain,
            'location_code' => $this->location($country),
            'language_code' => $language,
            'limit' => $limit,
            'exclude_top_domains' => true,
        ]]);

        return collect($result['items'] ?? [])->map(fn ($item) => [
            'domain' => $item['domain'],
            'shared_keywords' => (int) ($item['intersections'] ?? 0),
            'organic_keywords' => $item['full_domain_metrics']['organic']['count'] ?? null,
            'estimated_traffic' => isset($item['full_domain_metrics']['organic']['etv'])
                ? (int) round($item['full_domain_metrics']['organic']['etv']) : null,
        ])->values()->all();
    }

    public function keywordMetrics(array $keywords, string $country, string $language): array
    {
        $result = $this->post('dataforseo_labs/google/keyword_overview/live', [[
            'keywords' => array_values(array_unique($keywords)),
            'location_code' => $this->location($country),
            'language_code' => $language,
        ]]);

        $out = [];
        foreach ($result['items'] ?? [] as $item) {
            $out[$item['keyword']] = [
                'volume' => $item['keyword_info']['search_volume'] ?? null,
                'difficulty' => $item['keyword_properties']['keyword_difficulty'] ?? null,
                'cpc' => $item['keyword_info']['cpc'] ?? null,
                'intent' => $item['search_intent_info']['main_intent'] ?? null,
            ];
        }

        return $out;
    }

    public function domainKeywords(string $domain, string $other, bool $shared, string $country, string $language, int $limit = 100): array
    {
        $result = $this->post('dataforseo_labs/google/domain_intersection/live', [[
            'target1' => $domain,
            'target2' => $other,
            'location_code' => $this->location($country),
            'language_code' => $language,
            'intersections' => $shared,
            'limit' => max(1, min(1000, $limit)),
            'order_by' => ['keyword_data.keyword_info.search_volume,desc'],
        ]]);

        return collect($result['items'] ?? [])->map(fn ($item) => [
            'keyword' => (string) ($item['keyword_data']['keyword'] ?? ''),
            'volume' => $item['keyword_data']['keyword_info']['search_volume'] ?? null,
            'difficulty' => $item['keyword_data']['keyword_properties']['keyword_difficulty'] ?? null,
            'cpc' => $item['keyword_data']['keyword_info']['cpc'] ?? null,
            'intent' => $item['keyword_data']['search_intent_info']['main_intent'] ?? null,
            'rank' => $item['first_domain_serp_element']['rank_group'] ?? null,
            'url' => $item['first_domain_serp_element']['url'] ?? null,
            'other_rank' => $item['second_domain_serp_element']['rank_group'] ?? null,
            'other_url' => $item['second_domain_serp_element']['url'] ?? null,
        ])->filter(fn ($k) => $k['keyword'] !== '')->values()->all();
    }

    public function keywordIdeas(array $seeds, string $country, string $language, int $limit = 300): array
    {
        $seeds = array_values(array_unique(array_filter(array_map(fn ($s) => mb_strtolower(trim($s)), $seeds))));
        if ($seeds === []) {
            return [];
        }
        $result = $this->post('dataforseo_labs/google/keyword_ideas/live', [[
            'keywords' => array_slice($seeds, 0, 200),
            'location_code' => $this->location($country),
            'language_code' => $language,
            'limit' => max(1, min(1000, $limit)),
            'order_by' => ['keyword_info.search_volume,desc'],
        ]]);

        return collect($result['items'] ?? [])->map(fn ($i) => self::keywordRow($i))->filter(fn ($k) => $k['keyword'] !== '')->values()->all();
    }

    public function rankedKeywords(string $domain, string $country, string $language, int $limit = 300): array
    {
        $result = $this->post('dataforseo_labs/google/ranked_keywords/live', [[
            'target' => $domain,
            'location_code' => $this->location($country),
            'language_code' => $language,
            'limit' => max(1, min(1000, $limit)),
            'order_by' => ['keyword_data.keyword_info.search_volume,desc'],
        ]]);

        return collect($result['items'] ?? [])->map(fn ($i) => self::keywordRow($i['keyword_data'] ?? []) + [
            'rank' => $i['ranked_serp_element']['serp_item']['rank_group'] ?? null,
            'url' => $i['ranked_serp_element']['serp_item']['url'] ?? null,
        ])->filter(fn ($k) => $k['keyword'] !== '')->values()->all();
    }

    /** One keyword's numbers from a DataForSEO Labs keyword object. */
    private static function keywordRow(array $k): array
    {
        return [
            'keyword' => (string) ($k['keyword'] ?? ''),
            'volume' => $k['keyword_info']['search_volume'] ?? null,
            'difficulty' => $k['keyword_properties']['keyword_difficulty'] ?? null,
            'cpc' => $k['keyword_info']['cpc'] ?? null,
            'intent' => $k['search_intent_info']['main_intent'] ?? null,
        ];
    }

    private function location(string $country): int
    {
        return \App\Support\Markets::locationCode($country)
            ?? throw new RuntimeException("Country {$country} is not mapped to a DataForSEO location yet");
    }

    /** POST one task, return its first result (cached). */
    private function post(string $endpoint, array $payload): array
    {
        $key = 'dfs:'.sha1($endpoint.json_encode($payload));

        return Cache::remember($key, now()->addDays(config('services.dataforseo.cache_days', 7)), function () use ($endpoint, $payload) {
            $login = config('services.dataforseo.login');
            if (! $login) {
                throw new RuntimeException('DataForSEO login is not set');
            }

            $response = Http::withBasicAuth($login, config('services.dataforseo.password'))
                ->timeout(90)
                ->post(config('services.dataforseo.base_url').'/'.$endpoint, $payload)
                ->throw();

            $task = $response->json('tasks.0');
            if (($task['status_code'] ?? 0) !== 20000) {
                throw new RuntimeException('DataForSEO: '.($task['status_message'] ?? 'unknown error'));
            }

            return $task['result'][0] ?? [];
        });
    }
}
