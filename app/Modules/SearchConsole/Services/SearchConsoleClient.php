<?php

namespace App\Modules\SearchConsole\Services;

use App\Modules\SearchConsole\Models\GoogleConnection;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google OAuth (read-only Search Console and Analytics scopes) and the Search Console API.
 * Docs: developers.google.com/webmaster-tools/v1/api_reference_index
 */
class SearchConsoleClient
{
    public const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    public const API = 'https://www.googleapis.com/webmasters/v3';
    public const SCOPES = 'openid email https://www.googleapis.com/auth/webmasters.readonly https://www.googleapis.com/auth/analytics.readonly';

    public static function configured(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    public function authUrl(string $redirectUri, string $state): string
    {
        return self::AUTH_URL.'?'.http_build_query([
            'client_id' => config('services.google.client_id'),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => self::SCOPES,
            'access_type' => 'offline', // refresh token, so daily syncs work without signing in again
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        ]);
    }

    /** @return array{access_token:string, refresh_token:?string, expires_in:int, scope:?string, email:?string} */
    public function exchangeCode(string $code, string $redirectUri): array
    {
        $r = Http::asForm()->timeout(30)->post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code',
        ]);
        if ($r->failed() || ! $r->json('access_token')) {
            throw new RuntimeException('Google sign-in failed: '.$r->json('error_description', $r->json('error', 'HTTP '.$r->status())));
        }

        return [
            'access_token' => $r->json('access_token'),
            'refresh_token' => $r->json('refresh_token'),
            'expires_in' => (int) $r->json('expires_in', 3600),
            'scope' => $r->json('scope'),
            'email' => self::emailFromIdToken((string) $r->json('id_token')),
        ];
    }

    /** Email claim of the id_token returned straight from Google's token endpoint (over TLS). */
    public static function emailFromIdToken(string $jwt): ?string
    {
        $parts = explode('.', $jwt);
        if (count($parts) < 2) {
            return null;
        }
        $payload = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true);

        return is_array($payload) ? ($payload['email'] ?? null) : null;
    }

    /** A valid access token, refreshed when it is about to expire. */
    public function token(GoogleConnection $c): string
    {
        if ($c->expires_at && $c->expires_at->isAfter(now()->addMinute())) {
            return $c->access_token;
        }

        $r = Http::asForm()->timeout(30)->post(self::TOKEN_URL, [
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'refresh_token' => $c->refresh_token,
            'grant_type' => 'refresh_token',
        ]);
        if ($r->failed() || ! $r->json('access_token')) {
            throw new RuntimeException($r->json('error') === 'invalid_grant'
                ? 'Google access was revoked or expired. Connect with Google again.'
                : 'Could not refresh Google access: '.$r->json('error', 'HTTP '.$r->status()));
        }

        $c->update(['access_token' => $r->json('access_token'), 'expires_at' => now()->addSeconds((int) $r->json('expires_in', 3600))]);

        return $c->access_token;
    }

    /** Properties the Google account can read, e.g. "sc-domain:example.com" or "https://www.example.com/". */
    public function sites(GoogleConnection $c): array
    {
        $r = Http::withToken($this->token($c))->timeout(30)->get(self::API.'/sites');
        if ($r->failed()) {
            throw new RuntimeException('Search Console: '.$r->json('error.message', 'HTTP '.$r->status()));
        }

        return collect($r->json('siteEntry', []))
            ->filter(fn ($s) => ($s['permissionLevel'] ?? '') !== 'siteUnverifiedUser')
            ->pluck('siteUrl')->sort()->values()->all();
    }

    /** searchAnalytics.query rows: each has keys (dimension values), clicks, impressions, ctr, position. */
    public function query(GoogleConnection $c, string $site, string $start, string $end, array $dimensions, int $rowLimit = 5000): array
    {
        $r = Http::withToken($this->token($c))->timeout(60)
            ->post(self::API.'/sites/'.rawurlencode($site).'/searchAnalytics/query', [
                'startDate' => $start,
                'endDate' => $end,
                'dimensions' => $dimensions,
                'rowLimit' => $rowLimit,
                'dataState' => 'all', // include the latest (not yet final) days
            ]);
        if ($r->failed()) {
            throw new RuntimeException('Search Console: '.$r->json('error.message', 'HTTP '.$r->status()));
        }

        return $r->json('rows', []);
    }

    /** Best guess at the property for a domain, from the list the account can read. */
    public static function suggest(array $sites, string $domain): ?string
    {
        foreach (["sc-domain:{$domain}", "https://www.{$domain}/", "https://{$domain}/", "http://www.{$domain}/", "http://{$domain}/"] as $candidate) {
            if (in_array($candidate, $sites, true)) {
                return $candidate;
            }
        }

        return null;
    }
}
