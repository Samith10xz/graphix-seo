<?php

use App\Modules\Crawler\Http\EngineCallbackController;
use App\Modules\Mcp\Http\McpController;
use Illuminate\Support\Facades\Route;

// Called only by the Python engine (X-Engine-Key header)
Route::prefix('internal')->middleware('engine.key')->group(function () {
    Route::post('/crawls/{crawl}/pages', [EngineCallbackController::class, 'pages']);
    Route::post('/crawls/{crawl}/finish', [EngineCallbackController::class, 'finish']);
    Route::post('/crawls/{crawl}/fail', [EngineCallbackController::class, 'fail']);
});

// Claude connector (Model Context Protocol). The secret in the path is the credential.
Route::match(['get', 'post', 'delete'], '/mcp/{secret}', [McpController::class, 'handle'])
    ->where('secret', 'gxs_[A-Za-z0-9]{48}')
    ->middleware('throttle:mcp')
    ->name('mcp');
