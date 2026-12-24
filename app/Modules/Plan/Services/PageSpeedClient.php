<?php

namespace App\Modules\Plan\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Google PageSpeed Insights API v5: lab score plus, when Google has enough visits, real-visitor values. */
class PageSpeedClient
{
    private const ENDPOINT = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';

    public function configured(): bool
    {
        return filled(config('services.pagespeed.key'));
    }

    /**
     * Test each address on mobile and desktop, in parallel.
     *
     * @param  list<string>  $urls
     * @return array{0: array<string, array<string, array>>, 1: list<string>} results by url and device, errors
     */
    public function test(array $urls): array
    {
        $responses = Http::pool(function (Pool $pool) use ($urls) {
            foreach ($urls as $i => $url) {
                foreach (['mobile', 'desktop'] as $device) {
                    $pool->as("{$i}:{$device}")->timeout(120)->withHeaders(['X-Goog-Api-Key' => config('services.pagespeed.key')])
                        ->get(self::ENDPOINT, ['url' => $url, 'strategy' => $device, 'category' => 'performance']);
                }
            }
        });

        $out = $errors = [];
        foreach ($urls as $i => $url) {
            foreach (['mobile', 'desktop'] as $device) {
                $r = $responses["{$i}:{$device}"] ?? null;
                if ($r instanceof Response && $r->successful() && $r->json('lighthouseResult.categories.performance.score') !== null) {
                    $out[$url][$device] = self::read($r->json());
                } else {
                    $errors[] = match (true) {
                        ! $r instanceof Response => 'the test took too long',
                        $r->status() === 429 => 'the daily limit of the API key is used up',
                        in_array($r->status(), [400, 401, 403], true) && str_contains(strtolower($r->body()), 'api key') => 'Google did not accept PAGESPEED_API_KEY',
                        default => 'Google could not load '.$url,
                    };
                }
            }
        }

        return [$out, $errors];
    }

    /** @return array{score:int, field:bool, lcp:?int, inp:?int, cls:?float, fixes:list<string>} */
    public static function read(array $json): array
    {
        $audits = $json['lighthouseResult']['audits'] ?? [];
        $field = $json['loadingExperience']['metrics'] ?? [];
        // origin_fallback = values for the whole site, not this page: use the lab test instead.
        $hasField = isset($field['LARGEST_CONTENTFUL_PAINT_MS']['percentile']) && empty($json['loadingExperience']['origin_fallback']);

        return [
            'score' => (int) round($json['lighthouseResult']['categories']['performance']['score'] * 100),
            'field' => $hasField,
            'lcp' => $hasField ? (int) $field['LARGEST_CONTENTFUL_PAINT_MS']['percentile'] : self::ms($audits, 'largest-contentful-paint'),
            'inp' => $hasField && isset($field['INTERACTION_TO_NEXT_PAINT']['percentile']) ? (int) $field['INTERACTION_TO_NEXT_PAINT']['percentile'] : null, // needs real visitors
            'cls' => $hasField && isset($field['CUMULATIVE_LAYOUT_SHIFT_SCORE']['percentile'])
                ? $field['CUMULATIVE_LAYOUT_SHIFT_SCORE']['percentile'] / 100
                : (isset($audits['cumulative-layout-shift']['numericValue']) ? round($audits['cumulative-layout-shift']['numericValue'], 3) : null),
            'fixes' => self::fixes($audits),
        ];
    }

    private static function ms(array $audits, string $id): ?int
    {
        return isset($audits[$id]['numericValue']) ? (int) round($audits[$id]['numericValue']) : null;
    }

    /** Failed checks with an estimated saving, biggest first. @return list<string> */
    private static function fixes(array $audits): array
    {
        $found = [];
        foreach ($audits as $audit) {
            $saving = max(array_merge([(float) ($audit['details']['overallSavingsMs'] ?? 0)],
                array_map(floatval(...), array_intersect_key($audit['metricSavings'] ?? [], array_flip(['LCP', 'FCP', 'TBT', 'INP'])))));
            if (! isset($audit['title']) || ($audit['score'] ?? 1) === null || ($audit['score'] ?? 1) >= 0.9 || $saving < 50) {
                continue;
            }
            $found[$audit['title']] = max($found[$audit['title']] ?? 0, $saving);
        }
        arsort($found);

        return array_map(fn ($title, $ms) => $title.' (about '.number_format($ms / 1000, 1).' s)', array_keys(array_slice($found, 0, 6)), array_slice($found, 0, 6));
    }
}
