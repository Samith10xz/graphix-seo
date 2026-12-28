<?php

namespace App\Modules\Analytics\Services;

use App\Modules\SearchConsole\Models\GoogleConnection;
use App\Modules\SearchConsole\Services\SearchConsoleClient;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google Analytics 4, read-only, through the workspace's Google sign-in.
 * Admin API lists the properties; Data API runs reports.
 * Docs: developers.google.com/analytics/devguides/reporting/data/v1
 */
class AnalyticsClient
{
    public const SCOPE = 'https://www.googleapis.com/auth/analytics.readonly';
    public const ADMIN = 'https://analyticsadmin.googleapis.com/v1beta';
    public const DATA = 'https://analyticsdata.googleapis.com/v1beta';

    public function __construct(private SearchConsoleClient $google) {}

    /** Whether the Google sign-in included Analytics access (older sign-ins had Search Console only). */
    public static function allowed(?GoogleConnection $c): bool
    {
        return $c !== null && str_contains((string) $c->scopes, 'analytics');
    }

    /** @return list<array{id:string, name:string, account:string}> GA4 properties the account can read. */
    public function properties(GoogleConnection $c): array
    {
        $out = [];
        $page = null;
        for ($i = 0; $i < 10; $i++) {
            $r = Http::withToken($this->google->token($c))->timeout(30)
                ->get(self::ADMIN.'/accountSummaries', array_filter(['pageSize' => 200, 'pageToken' => $page]));
            $this->check($r);
            foreach ($r->json('accountSummaries', []) as $account) {
                foreach ($account['propertySummaries'] ?? [] as $p) {
                    $out[] = ['id' => $p['property'], 'name' => $p['displayName'] ?? $p['property'], 'account' => $account['displayName'] ?? ''];
                }
            }
            if (! ($page = $r->json('nextPageToken'))) {
                break;
            }
        }
        usort($out, fn ($a, $b) => [$a['account'], $a['name']] <=> [$b['account'], $b['name']]);

        return $out;
    }

    /**
     * runReport, flattened: each row is [dimension name => value, ..., metric name => number].
     *
     * @param  list<string>  $dimensions
     * @param  list<string>  $metrics
     */
    public function report(GoogleConnection $c, string $property, string $start, string $end, array $dimensions, array $metrics, ?string $channel = null, int $limit = 10000): array
    {
        $body = [
            'dateRanges' => [['startDate' => $start, 'endDate' => $end]],
            'dimensions' => array_map(fn ($d) => ['name' => $d], $dimensions),
            'metrics' => array_map(fn ($m) => ['name' => $m], $metrics),
            'limit' => $limit,
            'orderBys' => [['metric' => ['metricName' => $metrics[0]], 'desc' => true]],
        ];
        if ($channel) {
            $body['dimensionFilter'] = ['filter' => ['fieldName' => 'sessionDefaultChannelGroup', 'stringFilter' => ['value' => $channel, 'matchType' => 'EXACT']]];
        }

        $r = Http::withToken($this->google->token($c))->timeout(60)->post(self::DATA.'/'.$property.':runReport', $body);
        $this->check($r);

        return array_map(function ($row) use ($dimensions, $metrics) {
            $out = [];
            foreach ($dimensions as $i => $d) {
                $out[$d] = $row['dimensionValues'][$i]['value'] ?? '';
            }
            foreach ($metrics as $i => $m) {
                $out[$m] = (float) ($row['metricValues'][$i]['value'] ?? 0);
            }

            return $out;
        }, $r->json('rows', []));
    }

    /** The property whose name mentions the site, if exactly one does. */
    public static function suggest(array $properties, string $domain): ?string
    {
        $stem = strtolower(explode('.', $domain)[0]);
        $hits = array_values(array_filter($properties, fn ($p) => str_contains(strtolower($p['name'].' '.$p['account']), strtolower($domain))
            || str_contains(strtolower(str_replace([' ', '-', '&'], '', $p['name'])), str_replace('-', '', $stem))));

        return count($hits) === 1 ? $hits[0]['id'] : null;
    }

    private function check(Response $r): void
    {
        if ($r->successful()) {
            return;
        }
        $message = (string) $r->json('error.message', 'HTTP '.$r->status());
        if (str_contains($message, 'has not been used in project') || str_contains($message, 'is disabled')) {
            throw new RuntimeException('The Google Analytics APIs are not turned on for this app yet. In Google Cloud Console, enable "Google Analytics Data API" and "Google Analytics Admin API" for the project that holds the sign-in client, then try again.');
        }
        if ($r->status() === 403 && str_contains(strtolower($message), 'scope')) {
            throw new RuntimeException('Google did not allow Analytics access. Reconnect with Google and tick the box for Google Analytics data.');
        }

        throw new RuntimeException('Google Analytics: '.$message);
    }
}
