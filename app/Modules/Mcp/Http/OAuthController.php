<?php

namespace App\Modules\Mcp\Http;

use App\Http\Controllers\Controller;
use App\Modules\Mcp\Models\OAuthClient;
use App\Modules\Mcp\Models\OAuthCode;
use App\Modules\Mcp\Models\OAuthToken;
use App\Modules\Mcp\Support\McpUrls;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * OAuth 2.1 authorization server for the MCP connector (RFC 8414 metadata, RFC 7591 dynamic
 * client registration, RFC 9728 protected-resource metadata, PKCE S256, refresh-token rotation).
 *
 * Clients are public (no secret); PKCE protects the code. The person approves access on a
 * consent screen after signing in with their Graphix SEO account.
 */
class OAuthController extends Controller
{
    public const SCOPE = 'seo';
    public const CODE_TTL_MINUTES = 10;
    public const ACCESS_TTL_HOURS = 24;
    public const REFRESH_TTL_DAYS = 90;
    public const MAX_CLIENTS = 500;

    // ── Discovery ────────────────────────────────────────────────────────

    public function protectedResource(Request $request): JsonResponse
    {
        $base = McpUrls::base($request);

        return $this->json([
            'resource' => $base.'/mcp',
            'authorization_servers' => [$base],
            'scopes_supported' => [self::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Graphix SEO',
        ]);
    }

    public function authorizationServer(Request $request): JsonResponse
    {
        $base = McpUrls::base($request);

        return $this->json([
            'issuer' => $base,
            'authorization_endpoint' => $base.'/oauth/authorize',
            'token_endpoint' => $base.'/oauth/token',
            'registration_endpoint' => $base.'/oauth/register',
            'revocation_endpoint' => $base.'/oauth/revoke',
            'scopes_supported' => [self::SCOPE],
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'authorization_response_iss_parameter_supported' => true, // RFC 9207; ChatGPT asks for it
        ]);
    }

    // ── Dynamic client registration ──────────────────────────────────────

    public function register(Request $request): JsonResponse
    {
        $uris = $request->input('redirect_uris');
        if (! is_array($uris) || $uris === [] || count($uris) > 10) {
            return $this->error('invalid_redirect_uri', 'redirect_uris must list 1 to 10 addresses.', 400);
        }
        foreach ($uris as $uri) {
            if (! is_string($uri) || ! self::validRedirect($uri)) {
                return $this->error('invalid_redirect_uri', 'Each redirect URI must be https, or http on localhost.', 400);
            }
        }
        if (OAuthClient::count() >= self::MAX_CLIENTS) {
            return $this->error('invalid_client_metadata', 'Too many registered clients.', 400);
        }

        $client = OAuthClient::create([
            'client_id' => 'gsc_'.Str::random(32),
            'name' => Str::limit(strip_tags((string) $request->input('client_name', 'MCP client')), 100, ''),
            'redirect_uris' => array_values(array_unique($uris)),
        ]);

        return $this->json([
            'client_id' => $client->client_id,
            'client_id_issued_at' => $client->created_at->getTimestamp(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], 201);
    }

    // ── Authorization (browser, signed in) ───────────────────────────────

    public function showAuthorize(Request $request): View|RedirectResponse
    {
        [$client, $problem] = $this->checkAuthorizeRequest($request);
        if ($problem) {
            return view('oauth.error', ['message' => $problem]);
        }

        if ($request->query('response_type') !== 'code') {
            return $this->redirectWithError($request, 'unsupported_response_type');
        }
        if ($request->query('code_challenge_method') !== 'S256' || ! self::validChallenge((string) $request->query('code_challenge'))) {
            return $this->redirectWithError($request, 'invalid_request', 'PKCE with S256 is required.');
        }

        return view('oauth.authorize', [
            'client' => $client,
            'user' => $request->user(),
            // The app picks its own name, so also show where access is really sent.
            'returnHost' => parse_url((string) $request->query('redirect_uri'), PHP_URL_HOST),
            'workspaces' => $request->user()->workspaces()->pluck('name'),
            'params' => $request->only(['client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope', 'resource', 'response_type']),
        ]);
    }

    public function approve(Request $request): RedirectResponse|View
    {
        [$client, $problem] = $this->checkAuthorizeRequest($request);
        if ($problem) {
            return view('oauth.error', ['message' => $problem]);
        }
        if ($request->input('decision') !== 'approve') {
            return $this->redirectWithError($request, 'access_denied', 'The request was declined.');
        }
        if (! self::validChallenge((string) $request->input('code_challenge'))) {
            return $this->redirectWithError($request, 'invalid_request', 'PKCE with S256 is required.');
        }

        $code = Str::random(48);
        OAuthCode::create([
            'code_hash' => hash('sha256', $code),
            'oauth_client_id' => $client->id,
            'user_id' => $request->user()->id,
            'redirect_uri' => (string) $request->input('redirect_uri'),
            'code_challenge' => (string) $request->input('code_challenge'),
            'scope' => self::SCOPE,
            'expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES),
        ]);

        return redirect()->away($this->withQuery((string) $request->input('redirect_uri'), array_filter([
            'code' => $code,
            'state' => $request->input('state'),
            'iss' => McpUrls::base($request),
        ], fn ($v) => $v !== null && $v !== '')));
    }

    // ── Token endpoint ───────────────────────────────────────────────────

    public function token(Request $request): JsonResponse
    {
        return match ($request->input('grant_type')) {
            'authorization_code' => $this->exchangeCode($request),
            'refresh_token' => $this->refresh($request),
            default => $this->error('unsupported_grant_type', 'Use authorization_code or refresh_token.', 400),
        };
    }

    public function revoke(Request $request): JsonResponse
    {
        $hash = hash('sha256', (string) $request->input('token'));
        OAuthToken::where('access_hash', $hash)->orWhere('refresh_hash', $hash)->update(['revoked_at' => now()]);

        return $this->json([]); // RFC 7009: always 200
    }

    private function exchangeCode(Request $request): JsonResponse
    {
        $client = OAuthClient::where('client_id', (string) $request->input('client_id'))->first();
        if (! $client) {
            return $this->error('invalid_client', 'Unknown client.', 401);
        }

        return DB::transaction(function () use ($request, $client) {
            $code = OAuthCode::where('code_hash', hash('sha256', (string) $request->input('code')))->lockForUpdate()->first();
            if (! $code || (int) $code->oauth_client_id !== (int) $client->id || $code->expires_at->isPast()) {
                return $this->error('invalid_grant', 'The code is invalid or has expired.', 400);
            }
            $code->delete(); // single use, even when the checks below fail

            if ($code->redirect_uri !== (string) $request->input('redirect_uri')) {
                return $this->error('invalid_grant', 'redirect_uri does not match.', 400);
            }
            $verifier = (string) $request->input('code_verifier');
            if (! preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier)
                || ! hash_equals($code->code_challenge, self::challengeFor($verifier))) {
                return $this->error('invalid_grant', 'PKCE verification failed.', 400);
            }

            return $this->issue((int) $client->id, (int) $code->user_id, $code->scope);
        });
    }

    private function refresh(Request $request): JsonResponse
    {
        $client = OAuthClient::where('client_id', (string) $request->input('client_id'))->first();
        if (! $client) {
            return $this->error('invalid_client', 'Unknown client.', 401);
        }

        return DB::transaction(function () use ($request, $client) {
            $token = OAuthToken::where('refresh_hash', hash('sha256', (string) $request->input('refresh_token')))->lockForUpdate()->first();
            if (! $token || (int) $token->oauth_client_id !== (int) $client->id || $token->revoked_at || $token->refresh_expires_at->isPast()) {
                return $this->error('invalid_grant', 'The refresh token is invalid or has expired.', 400);
            }
            $token->update(['revoked_at' => now()]); // rotate: each refresh token works once

            return $this->issue((int) $client->id, (int) $token->user_id, $token->scope);
        });
    }

    private function issue(int $clientId, int $userId, ?string $scope): JsonResponse
    {
        $access = 'gsa_'.Str::random(48);
        $refresh = 'gsr_'.Str::random(48);
        OAuthToken::create([
            'access_hash' => hash('sha256', $access),
            'refresh_hash' => hash('sha256', $refresh),
            'oauth_client_id' => $clientId,
            'user_id' => $userId,
            'scope' => $scope,
            'expires_at' => now()->addHours(self::ACCESS_TTL_HOURS),
            'refresh_expires_at' => now()->addDays(self::REFRESH_TTL_DAYS),
        ]);

        return $this->json([
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TTL_HOURS * 3600,
            'refresh_token' => $refresh,
            'scope' => $scope ?? self::SCOPE,
        ]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** @return array{0:?OAuthClient,1:?string} client and a problem that must NOT be redirected */
    private function checkAuthorizeRequest(Request $request): array
    {
        $client = OAuthClient::where('client_id', (string) $request->input('client_id'))->first();
        if (! $client) {
            return [null, 'This app is not registered. Remove the connector and add it again.'];
        }
        if (! $client->allowsRedirect((string) $request->input('redirect_uri'))) {
            return [null, 'The return address does not match the one this app registered.'];
        }

        return [$client, null];
    }

    private function redirectWithError(Request $request, string $error, ?string $description = null): RedirectResponse
    {
        return redirect()->away($this->withQuery((string) $request->input('redirect_uri'), array_filter([
            'error' => $error,
            'error_description' => $description,
            'state' => $request->input('state'),
            'iss' => McpUrls::base($request),
        ], fn ($v) => $v !== null && $v !== '')));
    }

    private function withQuery(string $uri, array $params): string
    {
        return $uri.(str_contains($uri, '?') ? '&' : '?').http_build_query($params);
    }

    public static function challengeFor(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private static function validChallenge(string $challenge): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9\-_]{43,128}$/', $challenge);
    }

    public static function validRedirect(string $uri): bool
    {
        $parts = parse_url($uri);
        if (! $parts || empty($parts['scheme']) || empty($parts['host']) || isset($parts['fragment'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        return $scheme === 'https'
            || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true));
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    private function error(string $code, string $description, int $status): JsonResponse
    {
        return $this->json(['error' => $code, 'error_description' => $description], $status);
    }
}
