<?php

use App\Http\Controllers\AuthController;
use App\Modules\Crawler\Http\ExplorerController;
use App\Modules\Keywords\Http\KeywordController;
use App\Modules\Mcp\Http\ConnectorController;
use App\Modules\Plan\Http\StepController;
use App\Modules\Plan\Http\StepScreenController;
use App\Modules\Projects\Http\ProjectSettingsController;
use App\Modules\Projects\Http\ProjectController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/projects')->name('home');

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
    Route::get('/projects/{project}/crawl-status', [ProjectController::class, 'status'])->name('projects.status');
    Route::post('/projects/{project}/crawl', [ProjectController::class, 'recrawl'])->name('projects.recrawl');

    Route::get('/projects/{project}/explorer', [ExplorerController::class, 'index'])->name('crawler.explorer');
    Route::get('/projects/{project}/issues', [ExplorerController::class, 'issues'])->name('crawler.issues');

    Route::get('/projects/{project}/keywords', [KeywordController::class, 'index'])->name('keywords.index');
    Route::post('/projects/{project}/keywords', [KeywordController::class, 'store'])->name('keywords.store');
    Route::post('/projects/{project}/keywords/analyse', [KeywordController::class, 'analyse'])->name('keywords.analyse');
    Route::patch('/projects/{project}/keywords/{keyword}', [KeywordController::class, 'update'])->name('keywords.update');
    Route::delete('/projects/{project}/keywords/{keyword}', [KeywordController::class, 'destroy'])->name('keywords.destroy');

    // Claude connector links (MCP)
    Route::get('/connector', [ConnectorController::class, 'index'])->name('connector.index');
    Route::post('/connector', [ConnectorController::class, 'store'])->name('connector.store')->middleware('throttle:10,1');
    Route::delete('/connector/{token}', [ConnectorController::class, 'destroy'])->name('connector.destroy');

    // Project settings
    Route::get('/projects/{project}/settings', [ProjectSettingsController::class, 'edit'])->name('projects.settings');
    Route::put('/projects/{project}/settings', [ProjectSettingsController::class, 'update'])->name('projects.settings.update');

    // SEO plan step screens
    Route::get('/projects/{project}/plan/{step}', [StepScreenController::class, 'show'])->name('plan.step');
    Route::post('/projects/{project}/plan/{step}/approve', [StepScreenController::class, 'approve'])->name('plan.step.approve');
    Route::post('/projects/{project}/plan/{step}/reopen', [StepScreenController::class, 'reopen'])->name('plan.step.reopen');
    Route::post('/projects/{project}/plan/{step}/notes', [StepScreenController::class, 'notes'])->name('plan.step.notes');
    Route::post('/projects/{project}/plan/{step}/regenerate', [StepScreenController::class, 'regenerate'])->name('plan.step.regenerate')->middleware('throttle:10,1');
    Route::post('/projects/{project}/plan/{step}/competitors', [StepScreenController::class, 'addCompetitor'])->name('plan.competitors.add');
    Route::patch('/projects/{project}/plan/{step}/competitors/{competitor}', [StepScreenController::class, 'toggleCompetitor'])->name('plan.competitors.toggle');
    Route::delete('/projects/{project}/plan/{step}/competitors/{competitor}', [StepScreenController::class, 'removeCompetitor'])->name('plan.competitors.remove');

    // Plan steps (JSON API)
    Route::patch('/steps/{step}', [StepController::class, 'update']);
    Route::post('/steps/{step}/approve', [StepController::class, 'approve']);
});
