<?php

namespace App\Modules\Crawler\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/** HTTP for the PHP crawl engine: parallel page fetches with redirect tracking and timing. */
class Fetcher
{
    /**
     * Statuses that mean "the server would not answer this bot right now", not "the page is gone":
     * auth walls, bot protection, rate limits, LinkedIn's 999. They are never reported as broken.
     */
    public const UNVERIFIED_STATUSES = [401, 402, 403, 405, 406, 429, 503, 999];

    /** Per-crawl overrides from the project's crawl settings; null = config/crawler.php. */
    private ?string $userAgent = null;
    private ?int $concurrency = null;
    private ?int $delayMs = null;

    public function configure(?string $userAgent, ?int $concurrency = null, ?int $delayMs = null): static
    {
        $this->userAgent = $userAgent;
        $this->concurrency = $concurrency;
        $this->delayMs = $delayMs;

        return $this;
    }

    private function ua(): string
    {
        return $this->userAgent ?? (string) config('crawler.user_agent');
    }

    private function concurrency(): int
    {
        return max(1, $this->concurrency ?? (int) config('crawler.concurrency', 5));
    }

    private function delay(): int
    {
        return $this->delayMs ?? (int) config('crawler.delay_ms', 300);
    }

    /** Statuses worth retrying after a pause: rate limits and "try again later". */
    private const RETRY_STATUSES = [429, 503];

    /**
     * Pages behind a sign-in (customer account, login, cart, checkout). A bot gets a 404 or a
     * redirect there that a signed-in shopper never sees, so their links are not checked.
     */
    public const PRIVATE_PATH_RE = '#/(account|accounts|login|signin|sign-in|logout|cart|basket|checkout|checkouts|my-account|wp-admin|wp-login\.php)(/|$|\?)#i';

    public static function isPrivateArea(string $url): bool
    {
        return (bool) preg_match(self::PRIVATE_PATH_RE, (string) parse_url($url, PHP_URL_PATH).'/');
    }

    /** True for a status that proves a link is broken (0 = unreachable, 404, 410, 500…). */
    public static function isBroken(int $status): bool
    {
        return $status === 0 || ($status >= 400 && ! in_array($status, self::UNVERIFIED_STATUSES, true));
    }

    /**
     * True when the response is a rate limit or a bot check (Shopify/Cloudflare "verify you are
     * human") rather than the real page. Such a response must not be audited as the page.
     */
    public static function isThrottled(int $status, string $body = ''): bool
    {
        if ($status === 429) {
            return true;
        }
        if (! in_array($status, [403, 503], true)) {
            return false;
        }

        return (bool) preg_match('/<title>\s*(verifying your connection|just a moment|attention required|access denied|checking your browser)/i', substr($body, 0, 4096));
    }

    /**
     * Fetch many URLs in parallel. A URL answered with 429/503 is retried after a pause
     * (Retry-After when the server sends one, capped), up to CRAWL_RETRIES times, or $retries when given.
     *
     * @param  list<string>  $urls
     * @return array<string, array{status:int, final_url:string, redirect_status:?int, headers:array, body:string, ms:int, error:?string}>
     */
    public function many(array $urls, ?int $retries = null): array
    {
        $started = microtime(true);
        // Retries must fit inside the queued job's time limit (CrawlChunk::$timeout = 240 s).
        $budget = (float) config('crawler.retry_budget', 90);
        $results = [];
        $batches = array_chunk($urls, $this->concurrency());
        foreach ($batches as $n => $batch) {
            if ($n > 0) {
                $this->pause($this->delay());
            }
            foreach ($this->pool($batch) as $url => $r) {
                $results[$url] = $r;
            }
        }

        $retries ??= (int) config('crawler.retries', 2);
        for ($attempt = 1; $attempt <= $retries; $attempt++) {
            $again = array_keys(array_filter($results, fn ($r) => in_array($r['status'], self::RETRY_STATUSES, true)));
            if (! $again) {
                break;
            }
            $wait = max(array_map(fn ($u) => $this->retryAfter($results[$u]['headers'], $attempt), $again));
            if (microtime(true) - $started + $wait / 1000 > $budget) {
                break; // out of time: the caller re-queues what is still throttled
            }
            $this->pause($wait);
            // Retry one at a time: the server just asked us to slow down.
            foreach ($again as $i => $url) {
                if (microtime(true) - $started > $budget) {
                    break 2;
                }
                if ($i > 0) {
                    $this->pause($this->delay());
                }
                $results[$url] = $this->pool([$url])[$url];
            }
        }

        return $results;
    }

    /** @return array<string, array> */
    private function pool(array $batch): array
    {
        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn ($url) => $pool->as($url)->withOptions([
                'allow_redirects' => ['max' => 5, 'track_redirects' => true],
                'http_errors' => false,
            ])->withHeaders(['User-Agent' => $this->ua()])
                ->timeout(config('crawler.timeout', 15))
                ->get($url),
            $batch,
        ));

        $out = [];
        foreach ($batch as $url) {
            $out[$url] = $this->describe($responses[$url] ?? null);
        }

        return $out;
    }

    /** Milliseconds to wait before retry $attempt: Retry-After if given, else 2s, 5s…; at most 15s. */
    private function retryAfter(array $headers, int $attempt): int
    {
        $headers = array_change_key_case($headers);
        $value = $headers['retry-after'] ?? null;
        $value = is_array($value) ? ($value[0] ?? null) : $value;
        $seconds = is_numeric($value) ? (int) $value : ($attempt === 1 ? 2 : 5);

        return min(15, max(1, $seconds)) * 1000;
    }

    protected function pause(int $ms): void
    {
        if ($ms > 0) {
            usleep($ms * 1000);
        }
    }

    /**
     * Status code only (HEAD, falling back to GET when HEAD is refused or rate-limited).
     * 0 = unreachable. Batches are spaced out like page fetches.
     */
    public function statuses(array $urls): array
    {
        $out = [];
        foreach (array_chunk($urls, $this->concurrency()) as $n => $batch) {
            if ($n > 0) {
                $this->pause($this->delay());
            }
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn ($url) => $pool->as($url)->withOptions(['allow_redirects' => true, 'http_errors' => false])
                    ->withHeaders(['User-Agent' => $this->ua()])
                    ->timeout(10)->head($url),
                $batch,
            ));
            foreach ($batch as $url) {
                $r = $responses[$url] ?? null;
                $out[$url] = $r instanceof Response ? $r->status() : 0;
            }
        }

        $retry = array_keys(array_filter($out, fn ($s) => in_array($s, [403, 405, 429, 503], true)));
        foreach ($this->many($retry) as $url => $r) {
            $out[$url] = $r['status'];
        }

        return $out;
    }

    public function textOrNull(string $url): ?string
    {
        try {
            $r = Http::withHeaders(['User-Agent' => $this->ua()])->timeout(10)->get($url);

            return $r->successful() ? $r->body() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function describe(mixed $r): array
    {
        if (! $r instanceof Response) {
            return ['status' => 0, 'final_url' => '', 'redirect_status' => null, 'headers' => [], 'body' => '', 'ms' => 0,
                'error' => $r instanceof Throwable ? $r->getMessage() : 'No response'];
        }

        $psr = $r->toPsrResponse();
        $history = $psr->getHeader('X-Guzzle-Redirect-History');
        $statusHistory = $psr->getHeader('X-Guzzle-Redirect-Status-History');
        $stats = $r->handlerStats();

        return [
            'status' => $r->status(),
            'final_url' => $history ? (string) end($history) : (string) ($stats['url'] ?? ''),
            'redirect_status' => $statusHistory ? (int) $statusHistory[0] : null,
            'headers' => $r->headers(),
            'body' => $r->body(),
            'ms' => (int) round(($stats['total_time'] ?? 0) * 1000),
            'error' => null,
        ];
    }
}
