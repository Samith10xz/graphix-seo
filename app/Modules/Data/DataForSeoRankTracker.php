<?php

namespace App\Modules\Data;

use App\Contracts\RankTracker;
use App\Support\Markets;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * DataForSEO SERP API, standard queue: the cheapest way to check positions. Tasks are posted in
 * batches of 100 and their results fetched later by CollectRanks; nothing here is cached.
 */
class DataForSeoRankTracker implements RankTracker
{
    public const DEPTH = 100;

    public function post(array $keywords, string $country, string $language, string $device): array
    {
        $location = Markets::locationCode($country) ?? throw new RuntimeException("Country {$country} is not mapped to a DataForSEO location yet");
        $out = [];
        foreach (array_chunk($keywords, 100, true) as $chunk) {
            $payload = [];
            foreach ($chunk as $id => $phrase) {
                $payload[] = ['keyword' => $phrase, 'location_code' => $location, 'language_code' => $language,
                    'device' => $device, 'os' => $device === 'mobile' ? 'android' : 'windows', 'depth' => self::DEPTH, 'tag' => (string) $id];
            }
            foreach ($this->request('post', 'serp/google/organic/task_post', $payload)['tasks'] ?? [] as $task) {
                if (($task['status_code'] ?? 0) === 20100 && isset($task['data']['tag'])) {
                    $out[(int) $task['data']['tag']] = $task['id'];
                }
            }
        }

        return $out;
    }

    public function result(string $taskId): ?array
    {
        $task = $this->request('get', 'serp/google/organic/task_get/regular/'.rawurlencode($taskId))['tasks'][0] ?? [];
        $code = $task['status_code'] ?? 0;
        if (in_array($code, [40601, 40602], true)) { // Task Handed / Task In Queue
            return null;
        }
        if ($code !== 20000) {
            throw new RuntimeException('DataForSEO: '.($task['status_message'] ?? 'unknown error'));
        }
        $items = [];
        foreach ($task['result'][0]['items'] ?? [] as $i) {
            $items[] = ['type' => (string) ($i['type'] ?? ''), 'rank' => (int) ($i['rank_group'] ?? 0),
                'domain' => (string) ($i['domain'] ?? ''), 'url' => (string) ($i['url'] ?? '')];
        }

        return ['items' => $items, 'cost' => (float) ($task['cost'] ?? 0)];
    }

    private function request(string $method, string $endpoint, array $payload = []): array
    {
        $login = config('services.dataforseo.login');
        if (! $login) {
            throw new RuntimeException('DataForSEO login is not set');
        }
        $http = Http::withBasicAuth($login, config('services.dataforseo.password'))->timeout(60);
        $url = config('services.dataforseo.base_url').'/'.$endpoint;

        return ($method === 'post' ? $http->post($url, $payload) : $http->get($url))->throw()->json() ?? [];
    }
}
