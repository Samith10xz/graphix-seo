<?php

use App\Http\Controllers\AuthController;
use App\Modules\Competitors\Http\CompetitorController;
use App\Modules\Competitors\Http\CompetitorKeywordsController;
use App\Modules\Analytics\Http\AnalyticsController;
use App\Modules\Crawler\Http\CrawlSettingsController;
use App\Modules\Crawler\Http\ExplorerController;
use App\Modules\Crawler\Http\StructureController;
use App\Modules\Plan\Http\KeywordResearchController;
use App\Modules\Plan\Http\PlanController;
use App\Modules\Projects\Http\ProjectSettingsController;
use App\Modules\Keywords\Http\KeywordController;
use App\Modules\Mcp\Http\OAuthController;
use App\Modules\Plan\Http\StepController;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\SearchConsole\Http\GoogleAuthController;
use App\Modules\SearchConsole\Http\SearchConsoleController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/projects')->name('home');

// Address in the crawler's user agent: tells site owners what visited them and how to block it.
Route::view('/bot', 'bot')->name('bot');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:20,1');
    Route::get('/setup', [AuthController::class, 'showSetup'])->name('setup');
    Route::post('/setup', [AuthController::class, 'setup'])->middleware('throttle:5,1');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/projects', [ProjectController::class, 'index'])->name('projects.index');
    Route::post('/projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::get('/projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
    Route::get('/projects/{project}/settings', [ProjectSettingsController::class, 'edit'])->name('projects.settings');
    Route::post('/projects/{project}/settings', [ProjectSettingsController::class, 'update'])->name('projects.settings.update');
    Route::get('/projects/{project}/crawl-status', [ProjectController::class, 'status'])->name('projects.status');
    Route::post('/projects/{project}/crawl', [ProjectController::class, 'recrawl'])->name('projects.recrawl');

    Route::get('/projects/{project}/explorer', [ExplorerController::class, 'index'])->name('crawler.explorer');
    Route::get('/projects/{project}/issues', [ExplorerController::class, 'issues'])->name('crawler.issues');
    Route::get('/projects/{project}/structure', [StructureController::class, 'index'])->name('crawler.structure');
    Route::get('/projects/{project}/compare', [CrawlSettingsController::class, 'compare'])->name('crawler.compare');
    Route::post('/projects/{project}/crawl-settings', [CrawlSettingsController::class, 'save'])->name('crawler.settings');

    Route::get('/projects/{project}/keywords', [KeywordController::class, 'index'])->name('keywords.index');
    Route::post('/projects/{project}/keywords', [KeywordController::class, 'store'])->name('keywords.store');
    Route::post('/projects/{project}/keywords/analyse', [KeywordController::class, 'analyse'])->name('keywords.analyse');
    Route::patch('/projects/{project}/keywords/{keyword}', [KeywordController::class, 'update'])->name('keywords.update');
    Route::delete('/projects/{project}/keywords/{keyword}', [KeywordController::class, 'destroy'])->name('keywords.destroy');
    Route::patch('/projects/{project}/keywords/{keyword}/status', [KeywordController::class, 'status'])->name('keywords.status');
    Route::post('/projects/{project}/keywords/ranks', [KeywordController::class, 'checkRanks'])->middleware('throttle:6,1')->name('keywords.ranks');

    // SEO Plan tab: one screen per step
    Route::get('/projects/{project}/plan', [PlanController::class, 'index'])->name('plan.index');
    Route::get('/projects/{project}/plan/{key}', [PlanController::class, 'show'])->name('plan.show');
    Route::post('/projects/{project}/plan/keyword_research/research', [KeywordResearchController::class, 'research'])->middleware('throttle:6,1')->name('research.run');
    Route::post('/projects/{project}/plan/intent_analysis/analyse', [\App\Modules\Plan\Http\IntentAnalysisController::class, 'analyse'])->middleware('throttle:6,1')->name('intent.analyse');
    Route::post('/projects/{project}/plan/intent_analysis/keywords', [\App\Modules\Plan\Http\IntentAnalysisController::class, 'update'])->name('intent.update');
    Route::post('/projects/{project}/plan/keyword_clustering/run', [\App\Modules\Plan\Http\KeywordClusteringController::class, 'run'])->middleware('throttle:10,1')->name('clusters.run');
    Route::post('/projects/{project}/plan/keyword_clustering/rename', [\App\Modules\Plan\Http\KeywordClusteringController::class, 'rename'])->name('clusters.rename');
    Route::post('/projects/{project}/plan/keyword_clustering/move', [\App\Modules\Plan\Http\KeywordClusteringController::class, 'move'])->name('clusters.move');
    Route::post('/projects/{project}/plan/keywords_sitemap/update', [\App\Modules\Plan\Http\KeywordsSitemapController::class, 'update'])->name('sitemap.update');
    Route::post('/projects/{project}/plan/keywords_sitemap/check', [\App\Modules\Plan\Http\KeywordsSitemapController::class, 'check'])->name('sitemap.check');
    Route::post('/projects/{project}/plan/keywords_sitemap/reset', [\App\Modules\Plan\Http\KeywordsSitemapController::class, 'reset'])->name('sitemap.reset');
    Route::post('/projects/{project}/plan/keyword_research/choose', [KeywordResearchController::class, 'choose'])->name('research.choose');
    Route::post('/projects/{project}/plan/{key}/rows', [\App\Modules\Plan\Http\WorklistController::class, 'update'])->name('worklist.update');
    Route::post('/projects/{project}/plan/{key}/run', [\App\Modules\Plan\Http\WorklistController::class, 'run'])->middleware('throttle:120,1')->name('worklist.run');
    Route::post('/projects/{project}/plan/{key}/approve', [PlanController::class, 'approve'])->name('plan.approve');
    Route::post('/projects/{project}/plan/{key}/reopen', [PlanController::class, 'reopen'])->name('plan.reopen');
    Route::post('/projects/{project}/plan/{key}/notes', [PlanController::class, 'notes'])->name('plan.notes');
    Route::post('/projects/{project}/plan/{key}/refresh', [PlanController::class, 'refresh'])->middleware('throttle:6,1')->name('plan.refresh');

    Route::post('/projects/{project}/competitors', [CompetitorController::class, 'store'])->name('competitors.store');
    Route::patch('/projects/{project}/competitors/{competitor}', [CompetitorController::class, 'update'])->name('competitors.update');
    Route::delete('/projects/{project}/competitors/{competitor}', [CompetitorController::class, 'destroy'])->name('competitors.destroy');
    Route::get('/projects/{project}/competitors/{competitor}/keywords', [CompetitorKeywordsController::class, 'show'])->name('competitors.keywords');
    Route::post('/projects/{project}/competitors/{competitor}/keywords', [CompetitorKeywordsController::class, 'track'])->name('competitors.keywords.track');

    // Google Search Console
    Route::get('/projects/{project}/search-console', [SearchConsoleController::class, 'index'])->name('gsc.index');
    Route::post('/projects/{project}/search-console/property', [SearchConsoleController::class, 'property'])->name('gsc.property');
    Route::post('/projects/{project}/search-console/sync', [SearchConsoleController::class, 'sync'])->middleware('throttle:6,1')->name('gsc.sync');
    Route::post('/projects/{project}/search-console/keywords', [SearchConsoleController::class, 'addKeywords'])->name('gsc.keywords');
    Route::get('/projects/{project}/analytics', [AnalyticsController::class, 'index'])->name('ga4.index');
    Route::post('/projects/{project}/analytics/property', [AnalyticsController::class, 'property'])->name('ga4.property');
    Route::post('/projects/{project}/analytics/sync', [AnalyticsController::class, 'sync'])->middleware('throttle:6,1')->name('ga4.sync');
    Route::post('/projects/{project}/google/connect', [GoogleAuthController::class, 'connect'])->name('google.connect');
    Route::post('/projects/{project}/google/disconnect', [GoogleAuthController::class, 'disconnect'])->name('google.disconnect');
    Route::get('/google/callback', [GoogleAuthController::class, 'callback'])->name('google.callback');

    // Plan steps (JSON, used by the MCP connector and scripts)
    Route::patch('/steps/{step}', [StepController::class, 'update']);
    Route::post('/steps/{step}/approve', [StepController::class, 'approve']);

    // MCP connector sign-in: the consent screen Claude sends the browser to (see routes/mcp.php)
    Route::get('/oauth/authorize', [OAuthController::class, 'showAuthorize'])->name('oauth.authorize');
    Route::post('/oauth/authorize', [OAuthController::class, 'approve'])->middleware('throttle:30,1');
});
