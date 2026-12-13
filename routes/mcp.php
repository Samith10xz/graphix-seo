<?php

use App\Modules\Mcp\Http\AuthenticateMcp;
use App\Modules\Mcp\Http\McpController;
use App\Modules\Mcp\Http\OAuthController;
use Illuminate\Support\Facades\Route;

/*
| MCP connector for Claude (and other MCP clients). Loaded with the stateless "api" middleware
| group but without the /api prefix: no session, no CSRF. The browser part of sign-in
| (/oauth/authorize) is in routes/web.php.
*/

Route::get('/.well-known/oauth-protected-resource', [OAuthController::class, 'protectedResource']);
Route::get('/.well-known/oauth-protected-resource/mcp', [OAuthController::class, 'protectedResource']);
Route::get('/.well-known/oauth-authorization-server', [OAuthController::class, 'authorizationServer']);
Route::get('/.well-known/oauth-authorization-server/mcp', [OAuthController::class, 'authorizationServer']);

Route::post('/oauth/register', [OAuthController::class, 'register'])->middleware('throttle:10,1');
Route::post('/oauth/token', [OAuthController::class, 'token'])->middleware('throttle:60,1');
Route::post('/oauth/revoke', [OAuthController::class, 'revoke'])->middleware('throttle:60,1');

Route::middleware([AuthenticateMcp::class, 'throttle:240,1'])->group(function () {
    Route::post('/mcp', [McpController::class, 'handle']);
    Route::get('/mcp', [McpController::class, 'stream']);
    Route::delete('/mcp', [McpController::class, 'end']);
});
