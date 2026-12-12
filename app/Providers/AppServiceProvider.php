<?php

namespace App\Providers;

use App\Contracts\CrawlEngine;
use App\Contracts\KeywordDataProvider;
use App\Modules\AI\AiManager;
use App\Modules\Crawler\Engines\PhpCrawlEngine;
use App\Modules\Crawler\Engines\PythonCrawlEngine;
use App\Modules\Data\DataForSeoClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AiManager::class);
        $this->app->bind(KeywordDataProvider::class, DataForSeoClient::class);

        // One setting decides where crawls run: 'php' (Hostinger) or 'python' (VPS engine).
        $this->app->bind(CrawlEngine::class, fn ($app) => config('crawler.engine') === 'python'
            ? $app->make(PythonCrawlEngine::class)
            : $app->make(PhpCrawlEngine::class));
    }

    public function boot(): void
    {
        // Catch mass-assignment and missing-attribute mistakes early outside production.
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());
        Model::preventAccessingMissingAttributes(! $this->app->isProduction());

        // Claude connector: counted per link, so connector traffic never uses up the
        // per-IP allowance that the login form shares with the rest of the site.
        RateLimiter::for('mcp', fn (Request $request) => Limit::perMinute(240)
            ->by('mcp:'.hash('sha256', (string) $request->route('secret'))));
    }
}
