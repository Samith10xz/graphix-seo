<?php

namespace App\Modules\Mcp\Tools;

use App\Models\User;
use App\Modules\Competitors\Jobs\DiscoverCompetitors;
use App\Modules\Competitors\Models\Competitor;
use App\Modules\Competitors\Services\CompetitorService;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Mcp\Tools\Concerns\ToolHelpers;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Services\PlanService;
use App\Modules\Plan\Worklist\WorklistService;
use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Jobs\SyncSearchConsole;
use App\Modules\SearchConsole\Models\GoogleConnection;
use App\Modules\SearchConsole\Models\GscQuery;
use App\Modules\SearchConsole\Services\SearchConsoleClient;
use App\Modules\SearchConsole\Services\SearchConsoleReport;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Connector tools for the rest of the app: SEO plan actions, competitors and Google Search
 * Console. They follow the same rules as the screens: anyone in the workspace can read; only
 * owners and managers change things.
 */
class WorkflowTools
{
    use ToolHelpers;

    public function __construct(
        private PlanService $plan,
        private CompetitorService $competitors,
        private SearchConsoleReport $gscReport,
        private KeywordService $keywords,
        private WorklistService $worklists,
    ) {}

    public function definitions(): array
    {
        $project = ['type' => 'string', 'description' => 'Project id, or the site domain (e.g. parcel.lk). See list_projects.'];
        $step = ['type' => 'string', 'description' => 'Plan step key (e.g. competitor_analysis) or its name (e.g. "Competitor Analysis"). See get_plan.'];
        $read = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
        $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false];
        $domain = ['type' => 'string', 'description' => 'Competitor domain, e.g. babymori.com. See list_competitors.'];

        return [
            // ── SEO plan ──
            $this->tool('approve_plan_step', 'Approve plan step',
                'Approve the open SEO plan step (status ready or review). Approving unlocks the next step and starts its preparation. Owners and managers only.',
                ['project' => $project, 'step' => $step], ['project', 'step'], $write),

            $this->tool('reopen_plan_step', 'Reopen plan step',
                'Reopen an approved plan step for edits. Later steps keep their state. Owners and managers only.',
                ['project' => $project, 'step' => $step], ['project', 'step'], $write),

            $this->tool('set_plan_notes', 'Save plan step notes',
                'Replace the notes on a plan step that is not locked (up to 20,000 characters; empty clears them). Owners and managers only.',
                ['project' => $project, 'step' => $step, 'notes' => ['type' => ['string', 'null'], 'description' => 'The full notes text; null or "" clears them']],
                ['project', 'step', 'notes'], $write),

            $this->tool('get_plan_step', 'Get plan step rows',
                'The work list of one plan step (keyword_mapping, meta_titles, meta_descriptions, onpage_audit, content_brief, internal_links, technical_audit, redirection): each row with its id, status (todo, done, ok, skip), what is wrong, and its fields with the current text, the suggestion and the value now. Also says what stops approval.',
                ['project' => $project, 'step' => $step, 'status' => ['type' => 'string', 'enum' => ['todo', 'done', 'ok', 'skip'], 'description' => 'Only rows with this status'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Rows to return (default 50)'], 'offset' => ['type' => 'integer', 'minimum' => 0]],
                ['project', 'step'], $read),

            $this->tool('update_plan_step', 'Update plan step rows',
                'Save texts or decisions on rows of an open plan step: values by field key (e.g. {"title":"…"}), and/or status done, skip (not needed) or todo. Use the row ids from get_plan_step. Changes the plan only, never the website. Owners and managers only.',
                ['project' => $project, 'step' => $step, 'changes' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 200, 'items' => ['type' => 'object', 'required' => ['id'], 'properties' => [
                    'id' => ['type' => 'string'], 'values' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']], 'status' => ['type' => 'string', 'enum' => ['todo', 'done', 'skip']], 'reset' => ['type' => 'boolean', 'description' => 'Back to the suggestion']]]]],
                ['project', 'step', 'changes'], $write),

            $this->tool('check_plan_step', 'Check plan step on the live site',
                'Open up to 5 rows of a plan step on the live website and record what is there now (title, description, on-page checks, links or redirects). Changes nothing on the website. Owners and managers only.',
                ['project' => $project, 'step' => $step, 'ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => 5]], ['project', 'step', 'ids'], $write),

            $this->tool('refresh_competitor_analysis', 'Refresh competitor analysis',
                'Run the Competitor Analysis step again: find competitors (unless discover is false), check their home pages and write the AI summary. Takes a minute or two; then call get_plan. Owners and managers only.',
                ['project' => $project, 'discover' => ['type' => 'boolean', 'description' => 'Look for new competitors too (default true)']],
                ['project'], $write),

            // ── Competitors ──
            $this->tool('list_competitors', 'List competitors',
                'The project\'s competitors: domain, whether included in the analysis, how it was added, and the metrics the data provider returned (shared and organic keywords, estimated traffic, authority, referring domains).',
                ['project' => $project], ['project'], $read),

            $this->tool('add_competitors', 'Add competitors',
                'Add competitor domains by hand (up to '.CompetitorService::MAX.' per project). Their home pages are checked within a minute. Owners and managers only.',
                ['project' => $project, 'domains' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => CompetitorService::MAX]],
                ['project', 'domains'], $write),

            $this->tool('set_competitor_included', 'Include or leave out a competitor',
                'Include a competitor in the analysis, or leave it out without deleting it. Owners and managers only.',
                ['project' => $project, 'domain' => $domain, 'included' => ['type' => 'boolean']], ['project', 'domain', 'included'], $write),

            $this->tool('remove_competitor', 'Remove competitor',
                'Delete a competitor and its metrics from the project. Owners and managers only.',
                ['project' => $project, 'domain' => $domain], ['project', 'domain'],
                ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false]),

            // ── Google Search Console ──
            $this->tool('get_search_console', 'Get Search Console report',
                'Google Search Console for the project: connection and property, last sync, clicks, impressions, CTR and average position for the last 28 days against the 28 before, top search terms (marked when already tracked), top pages, and "almost page 1" terms ranking 4–20.',
                ['project' => $project, 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Rows per list (default 20)']],
                ['project'], $read),

            $this->tool('sync_search_console', 'Update Search Console data',
                'Pull the latest data from Google Search Console now (it also syncs daily). Takes about a minute; then call get_search_console. Owners and managers only.',
                ['project' => $project], ['project'], $write),

            $this->tool('track_search_terms', 'Track Search Console terms as keywords',
                'Add search terms from Search Console to the keyword tracker, each mapped to the page it gets the most clicks with. Use the exact terms from get_search_console. Owners and managers only.',
                ['project' => $project, 'terms' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => 100]],
                ['project', 'terms'], $write),
        ];
    }

    public function has(string $name): bool
    {
        return in_array($name, array_column($this->definitions(), 'name'), true);
    }

    public function call(User $user, string $name, array $args): array
    {
        return match ($name) {
            'approve_plan_step' => $this->approveStep($user, $args),
            'reopen_plan_step' => $this->reopenStep($user, $args),
            'set_plan_notes' => $this->setNotes($user, $args),
            'get_plan_step' => $this->stepRows($user, $args),
            'update_plan_step' => $this->updateRows($user, $args),
            'check_plan_step' => $this->checkRows($user, $args),
            'refresh_competitor_analysis' => $this->refreshCompetitors($user, $args),
            'list_competitors' => $this->listCompetitors($user, $args),
            'add_competitors' => $this->addCompetitors($user, $args),
            'set_competitor_included' => $this->setIncluded($user, $args),
            'remove_competitor' => $this->removeCompetitor($user, $args),
            'get_search_console' => $this->searchConsole($user, $args),
            'sync_search_console' => $this->syncSearchConsole($user, $args),
            'track_search_terms' => $this->trackTerms($user, $args),
            default => throw new ToolError("Unknown tool: {$name}"),
        };
    }

    // ── SEO plan ─────────────────────────────────────────────────────────

    private function approveStep(User $user, array $args): array
    {
        [$project, $step] = $this->managedStep($user, $args);
        $problems = $this->plan->approve($step, $user);
        if ($problems !== []) {
            throw new ToolError('Not approved: '.implode(' ', $problems));
        }
        $next = $project->steps()->where('enabled', true)->where('status', '!=', ProjectStep::APPROVED)->first();

        return [
            'approved' => $step->name,
            'next_step' => $next ? ['key' => $next->key, 'name' => $next->name, 'status' => $next->status] : null,
            'message' => $next ? "{$step->name} approved. {$next->name} is open now." : 'Plan complete: every step is approved.',
        ];
    }

    private function reopenStep(User $user, array $args): array
    {
        [, $step] = $this->managedStep($user, $args);
        if (! $step->isApproved()) {
            throw new ToolError("{$step->name} is {$step->status}, not approved, so there is nothing to reopen.");
        }
        $this->plan->reopen($step);

        return ['reopened' => $step->name, 'status' => $step->fresh()->status];
    }

    private function setNotes(User $user, array $args): array
    {
        [, $step] = $this->managedStep($user, $args);
        if ($step->status === ProjectStep::LOCKED) {
            throw new ToolError("{$step->name} is locked until the steps before it are approved.");
        }
        $notes = isset($args['notes']) ? (string) $args['notes'] : '';
        if (mb_strlen($notes) > 20000) {
            throw new ToolError('Notes can be at most 20,000 characters.');
        }
        $step->update(['notes' => $notes === '' ? null : $notes]);

        return ['step' => $step->name, 'notes_length' => mb_strlen($notes), 'message' => $notes === '' ? 'Notes cleared.' : 'Notes saved.'];
    }

    private function stepRows(User $user, array $args): array
    {
        $step = $this->worklist($this->step($this->project($user, $args), $args));
        $handler = $this->worklists->handler($step);
        $status = $this->oneOf($args, 'status', ['todo', 'done', 'ok', 'skip']);
        $all = collect($step->status === ProjectStep::LOCKED ? [] : $handler->rows($step));
        $rows = $all->when($status, fn ($c) => $c->where('status', $status))->values();
        $offset = max(0, (int) ($args['offset'] ?? 0));

        return ['step' => $step->key, 'name' => $step->name, 'status' => $step->status, 'counts' => $all->countBy('status')->all(), 'total' => $rows->count(),
            'stops_approval' => $step->status === ProjectStep::LOCKED || $step->isApproved() ? [] : $handler->validate($step),
            'rows' => $rows->slice($offset, $this->intArg($args, 'limit', 50, 1, 200))->map(fn ($r) => array_filter([
                'id' => $r['id'], 'group' => $r['group'], 'title' => $r['title'], 'page' => $r['sub'], 'volume' => $r['volume'], 'status' => $r['status'], 'score' => $r['score'] ?? null,
                'to_fix' => collect($r['checks'])->where('ok', false)->pluck('text')->all(), 'notes' => collect($r['checks'])->whereNull('ok')->pluck('text')->all(),
                'fields' => array_map(fn ($f) => array_intersect_key($f, array_flip(['key', 'current', 'suggested', 'value', 'max', 'options'])), $r['fields']), 'info' => $r['info'],
            ], fn ($v) => $v !== null && $v !== []))->values()->all()];
    }

    private function updateRows(User $user, array $args): array
    {
        [, $step] = $this->managedStep($user, $args);
        $changes = array_values(array_filter((array) ($args['changes'] ?? []), fn ($c) => is_array($c) && isset($c['id'])));
        if ($changes === []) {
            throw new ToolError('changes is required: a list of {id, values?, status?}. See get_plan_step.');
        }

        return $this->saved($this->worklist($step), fn ($s) => $this->worklists->change($s, $changes));
    }

    private function checkRows(User $user, array $args): array
    {
        [, $step] = $this->managedStep($user, $args);
        $ids = array_slice(array_map('strval', (array) ($args['ids'] ?? [])), 0, 5);

        return $this->saved($this->worklist($step), fn ($s) => $this->worklists->look($s, $ids)) + ['checked' => $ids];
    }

    private function saved(ProjectStep $step, callable $do): array
    {
        try {
            $step = $do($step);
        } catch (ValidationException $e) {
            throw new ToolError($e->getMessage());
        } catch (HttpException $e) {
            throw new ToolError($e->getMessage() ?: 'This step cannot be changed now.');
        }
        $handler = $this->worklists->handler($step);

        return ['step' => $step->key, 'counts' => collect($handler->rows($step))->countBy('status')->all(), 'stops_approval' => $step->isApproved() ? [] : $handler->validate($step)];
    }

    private function worklist(ProjectStep $step): ProjectStep
    {
        return $this->worklists->handler($step) ? $step : throw new ToolError("{$step->name} has no work list. Use get_plan to read it.");
    }

    private function refreshCompetitors(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $this->requireManager($user, $project);
        $step = $project->steps()->where('key', 'competitor_analysis')->first();
        if (! $step || ! in_array($step->status, [ProjectStep::READY, ProjectStep::REVIEW], true)) {
            throw new ToolError('Competitor Analysis can be refreshed only while it is ready or in review'
                .($step ? " (it is {$step->status})." : '.'));
        }
        $discover = (bool) ($args['discover'] ?? true);
        $step->update(['status' => ProjectStep::GENERATING]);
        DiscoverCompetitors::dispatch($project->id, $step->id, $discover);

        return ['started' => true, 'discover' => $discover, 'message' => 'Refreshing competitor data. This takes a minute or two; then call get_plan.'];
    }

    /** @return array{0: Project, 1: ProjectStep} */
    private function managedStep(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $this->requireManager($user, $project);

        return [$project, $this->step($project, $args)];
    }

    private function step(Project $project, array $args): ProjectStep
    {
        $ref = trim((string) ($args['step'] ?? ''));
        if ($ref === '') {
            throw new ToolError('step is required (a key such as competitor_analysis). Use get_plan.');
        }
        $step = $project->steps()->where('enabled', true)
            ->where(fn ($q) => $q->where('key', $ref)->orWhereRaw('LOWER(name) = ?', [mb_strtolower($ref)]))
            ->first();
        if (! $step) {
            throw new ToolError("No plan step \"{$ref}\" in this project. Use get_plan to see the steps.");
        }

        return $step;
    }

    // ── Competitors ──────────────────────────────────────────────────────

    private function listCompetitors(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $rows = $project->competitors()->orderByDesc('included')->orderByDesc('shared_keywords')->orderBy('domain')->get();

        return [
            'total' => $rows->count(),
            'limit' => CompetitorService::MAX,
            'competitors' => $rows->map(fn (Competitor $c) => [
                'domain' => $c->domain,
                'included' => $c->included,
                'source' => $c->source,
                'shared_keywords' => $c->shared_keywords,
                'organic_keywords' => $c->organic_keywords,
                'estimated_traffic' => $c->estimated_traffic,
                'domain_authority' => $c->domain_authority,
                'referring_domains' => $c->referring_domains,
                'metrics_at' => $c->metrics_at?->toIso8601String(),
            ])->all(),
        ];
    }

    private function addCompetitors(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $this->requireManager($user, $project);
        $domains = array_slice(array_map('strval', (array) ($args['domains'] ?? [])), 0, CompetitorService::MAX);
        if (! array_filter($domains, fn ($d) => trim($d) !== '')) {
            throw new ToolError('domains must list at least one domain, e.g. ["babymori.com"].');
        }
        $result = $this->competitors->add($project, $domains);

        return $result + [
            'total' => $project->competitors()->count(),
            'message' => ($result['added'] ? count($result['added']).' added; their home pages are checked within a minute.' : 'No new competitors added.')
                .($result['skipped'] ? ' Skipped '.count($result['skipped']).': not a valid domain, your own site, or over the limit of '.CompetitorService::MAX.'.' : ''),
        ];
    }

    private function setIncluded(User $user, array $args): array
    {
        [, $competitor] = $this->managedCompetitor($user, $args);
        if (! array_key_exists('included', $args)) {
            throw new ToolError('included is required (true or false).');
        }
        $competitor->update(['included' => (bool) $args['included']]);

        return ['domain' => $competitor->domain, 'included' => $competitor->included];
    }

    private function removeCompetitor(User $user, array $args): array
    {
        [, $competitor] = $this->managedCompetitor($user, $args);
        $competitor->delete();

        return ['removed' => $competitor->domain];
    }

    /** @return array{0: Project, 1: Competitor} */
    private function managedCompetitor(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $this->requireManager($user, $project);
        $domain = preg_replace('#^(https?://)?(www\.)?#i', '', strtolower(trim((string) ($args['domain'] ?? ''))));
        $domain = rtrim(explode('/', $domain)[0], '.');
        $competitor = $domain !== '' ? $project->competitors()->where('domain', $domain)->first() : null;
        if (! $competitor) {
            throw new ToolError('That competitor is not in this project. Use list_competitors.');
        }

        return [$project, $competitor];
    }

    // ── Google Search Console ────────────────────────────────────────────

    private function searchConsole(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $connection = GoogleConnection::where('workspace_id', $project->workspace_id)->first();
        $gsc = (array) $project->setting('gsc', []);
        $status = [
            'configured' => SearchConsoleClient::configured(),
            'connected_as' => $connection?->google_email,
            'property' => $gsc['property'] ?? null,
            'synced_at' => $gsc['synced_at'] ?? null,
            'period' => $gsc['period'] ?? null,
            'sync_error' => $gsc['error'] ?? null,
        ];
        if (! $status['configured']) {
            return $status + ['note' => 'Search Console is not set up on this server (Google client id and secret are missing).'];
        }
        if (! $connection) {
            return $status + ['note' => 'No Google account is connected. Connect one on the project\'s Search Console screen.'];
        }
        if (! $status['property']) {
            return $status + ['note' => 'Google is connected but no property is chosen. Choose one on the project\'s Search Console screen.'];
        }

        $r = $this->gscReport->build($project);
        if (! $r['hasData']) {
            return $status + ['note' => 'No Search Console data yet. Use sync_search_console, then try again in a minute.'];
        }
        $limit = $this->intArg($args, 'limit', 20, 1, 50);
        $tracked = $r['tracked'];
        $round = fn ($v, $d = 1) => $v === null ? null : round((float) $v, $d);
        $totals = fn (?array $t) => $t === null ? null : [
            'clicks' => $t['clicks'], 'impressions' => $t['impressions'],
            'ctr_percent' => $round($t['ctr'] * 100, 2), 'avg_position' => $round($t['position']),
        ];
        $change = fn (string $k) => $r['before'] && $r['before'][$k] > 0
            ? $round(($r['now'][$k] - $r['before'][$k]) / $r['before'][$k] * 100) : null;

        return $status + [
            'last_28_days' => $totals($r['now']),
            'previous_28_days' => $totals($r['before']),
            'change_percent' => ['clicks' => $change('clicks'), 'impressions' => $change('impressions')],
            'search_terms_total' => $r['queryCount'],
            'top_search_terms' => $r['topQueries']->take($limit)->map(fn ($q) => [
                'term' => $q->query, 'clicks' => (int) $q->clicks, 'impressions' => (int) $q->impressions,
                'avg_position' => $round($q->position), 'pages' => (int) $q->pages,
                'tracked' => isset($tracked[mb_strtolower($q->query)]),
            ])->values()->all(),
            'top_pages' => $r['pages']->take(min($limit, 15))->map(fn ($p) => [
                'page' => $p->page, 'clicks' => (int) $p->clicks, 'impressions' => (int) $p->impressions, 'search_terms' => (int) $p->terms,
            ])->values()->all(),
            'almost_page_one' => $r['opportunities']->take($limit)->map(fn ($q) => [
                'term' => $q->query, 'page' => $q->page, 'impressions' => (int) $q->impressions,
                'clicks' => (int) $q->clicks, 'position' => $round($q->position),
                'tracked' => isset($tracked[mb_strtolower($q->query)]),
            ])->values()->all(),
        ];
    }

    private function syncSearchConsole(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $this->requireManager($user, $project);
        if (! GoogleConnection::where('workspace_id', $project->workspace_id)->exists() || ! $project->setting('gsc.property')) {
            throw new ToolError('Search Console is not connected for this project yet. Connect Google and choose a property on its Search Console screen.');
        }
        SyncSearchConsole::dispatch($project->id);

        return ['started' => true, 'message' => 'Updating Search Console data. Call get_search_console in a minute.'];
    }

    private function trackTerms(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $this->requireManager($user, $project);
        $terms = collect((array) ($args['terms'] ?? []))->map(fn ($t) => trim((string) $t))->filter()->unique(fn ($t) => mb_strtolower($t))->take(100);
        if ($terms->isEmpty()) {
            throw new ToolError('terms must list at least one search term from get_search_console.');
        }

        $entries = [];
        $notFound = [];
        foreach ($terms as $term) {
            // The page that gets the most clicks (then impressions) for this term.
            $best = GscQuery::where('project_id', $project->id)->whereRaw('LOWER(query) = ?', [mb_strtolower($term)])
                ->orderByDesc('clicks')->orderByDesc('impressions')->first();
            if (! $best) {
                $notFound[] = $term;
                continue;
            }
            $onSite = str_starts_with($best->page, 'http') && str_contains((string) parse_url($best->page, PHP_URL_HOST), $project->domain);
            $entries[] = [$best->query, $onSite ? $best->page : null];
        }
        if ($entries === []) {
            throw new ToolError('None of those terms are in the Search Console data. Use the exact terms from get_search_console.');
        }

        try {
            $added = $this->keywords->add($project, $entries);
        } catch (InvalidArgumentException $e) {
            throw new ToolError($e->getMessage());
        }

        return [
            'added' => $added,
            'already_tracked' => count($entries) - $added,
            'not_in_search_console' => $notFound,
            'mapped' => array_map(fn ($e) => ['term' => $e[0], 'target_url' => $e[1]], $entries),
            'message' => 'Placement checks run within a minute or two; then call list_keywords.',
        ];
    }
}
