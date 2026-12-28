<?php

namespace App\Contracts;

/** Google positions for keywords, checked in a queue (post now, collect the result a few minutes later). */
interface RankTracker
{
    /**
     * Queue one Google search per keyword.
     *
     * @param  array<int,string>  $keywords  keyword id => phrase
     * @return array<int,string> keyword id => task id
     */
    public function post(array $keywords, string $country, string $language, string $device): array;

    /**
     * The result of one queued search, or null while it is still waiting.
     *
     * @return array{items:list<array{type:string, rank:int, domain:string, url:string}>, cost:float}|null
     */
    public function result(string $taskId): ?array;
}
