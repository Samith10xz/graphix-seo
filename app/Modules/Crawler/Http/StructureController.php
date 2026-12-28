<?php

namespace App\Modules\Crawler\Http;

use App\Http\Controllers\Controller;
use App\Modules\Crawler\Services\SiteStructure;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Site Structure: the crawled site drawn as a folder tree, with health rolled up per branch. */
class StructureController extends Controller
{
    public function __construct(private SiteStructure $structure) {}

    public function index(Request $request, Project $project): View
    {
        ProjectController::authorizeProject($request, $project);
        $crawl = ProjectController::latestFinished($project);

        return view('crawler.structure', [
            'project' => $project,
            'crawl' => $crawl,
            'running' => $project->crawls()->whereIn('status', ['queued', 'running'])->exists(),
            'structure' => $crawl ? $this->structure->build($crawl, $project->domain) : null,
        ]);
    }
}
