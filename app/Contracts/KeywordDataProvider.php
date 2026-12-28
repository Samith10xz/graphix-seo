<?php

namespace App\Contracts;

interface KeywordDataProvider
{
    /**
     * Domains that compete with $domain in Google for the given location.
     *
     * @return list<array{domain:string, shared_keywords:int, organic_keywords:?int, estimated_traffic:?int}>
     */
    public function competitors(string $domain, string $country, string $language, int $limit = 10): array;

    /**
     * Search volume, difficulty, CPC and intent for keywords.
     *
     * @param  list<string>  $keywords
     * @return array<string, array{volume:?int, difficulty:?int, cpc:?float, intent:?string}>
     */
    public function keywordMetrics(array $keywords, string $country, string $language): array;

    /**
     * Keywords two domains have in common in Google ($shared = true), or the keywords $domain ranks
     * for and $other does not ($shared = false), most searched first.
     *
     * @return list<array{keyword:string, volume:?int, difficulty:?int, cpc:?float, intent:?string,
     *     rank:?int, url:?string, other_rank:?int, other_url:?string}> rank/url belong to $domain
     */
    public function domainKeywords(string $domain, string $other, bool $shared, string $country, string $language, int $limit = 100): array;

    /**
     * Keyword ideas around seed phrases, most searched first.
     *
     * @param  list<string>  $seeds
     * @return list<array{keyword:string, volume:?int, difficulty:?int, cpc:?float, intent:?string}>
     */
    public function keywordIdeas(array $seeds, string $country, string $language, int $limit = 300): array;

    /**
     * Keywords $domain already ranks for, with its position and page, most searched first.
     *
     * @return list<array{keyword:string, volume:?int, difficulty:?int, cpc:?float, intent:?string, rank:?int, url:?string}>
     */
    public function rankedKeywords(string $domain, string $country, string $language, int $limit = 300): array;
}
