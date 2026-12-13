<?php

namespace App\Modules\Mcp\Http;

use App\Modules\Mcp\Models\OAuthToken;
use App\Modules\Mcp\Support\McpUrls;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer-token check for /mcp. A missing or bad token gets a 401 whose WWW-Authenticate header
 * points the client at the protected-resource metadata, which starts the OAuth sign-in.
 */
class AuthenticateMcp
{
    public function handle(Request $request, Closure $next): Response
    {
        $raw = (string) $request->bearerToken();
        $token = $raw !== ''
            ? OAuthToken::where('access_hash', hash('sha256', $raw))->with('user')->first()
            : null;

        if (! $token || $token->revoked_at || $token->expires_at->isPast() || ! $token->user) {
            $metadata = McpUrls::base($request).'/.well-known/oauth-protected-resource/mcp';
            $error = $raw === '' ? '' : ', error="invalid_token"';

            return response()->json(
                ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => 'Sign in required.']],
                401,
                ['WWW-Authenticate' => 'Bearer resource_metadata="'.$metadata.'"'.$error],
            );
        }

        // Record use at most once a minute, to keep writes down.
        if (! $token->last_used_at || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $request->setUserResolver(fn () => $token->user);

        return $next($request);
    }
}
