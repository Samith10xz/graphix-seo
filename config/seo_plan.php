<?php

use App\Modules\Plan\Handlers\AiVisibilityHandler;
use App\Modules\Plan\Handlers\ClientBriefHandler;
use App\Modules\Plan\Handlers\CompetitorAnalysisHandler;
use App\Modules\Plan\Handlers\ContentAuditHandler;
use App\Modules\Plan\Handlers\FixTrackerHandler;
use App\Modules\Plan\Handlers\InternalLinksHandler;
use App\Modules\Plan\Handlers\KpiTrackerHandler;
use App\Modules\Plan\Handlers\LocalSeoHandler;
use App\Modules\Plan\Handlers\ManualStepHandler;
use App\Modules\Plan\Handlers\OnPageAuditHandler;
use App\Modules\Plan\Handlers\PageSpeedHandler;
use App\Modules\Plan\Handlers\RedirectionHandler;
use App\Modules\Plan\Handlers\SchemaMarkupHandler;
use App\Modules\Plan\Handlers\TechnicalAuditHandler;

/*
|--------------------------------------------------------------------------
| SEO plan steps
|--------------------------------------------------------------------------
| The default plan copied into every new project (project_steps table).
| Order here = default order. Per project, steps can be disabled, reordered
| or extended without touching this file.
|
| key      unique, never rename once projects use it
| name     shown in the UI
| sheet    the tab of the original SEO plan sheet this step replaces (null = not in the sheet)
| handler  class implementing App\Contracts\PlanStepHandler
| default  enabled for new projects?
| ungated  open from the start and never holds up the steps after it (brief, trackers)
| tracker  runs all through the project, so it is never "the step to work on now"
*/

return [
    'steps' => [
        ['key' => 'client_brief', 'name' => 'Client Brief', 'sheet' => null, 'handler' => ClientBriefHandler::class, 'default' => true, 'ungated' => true],
        ['key' => 'competitor_analysis', 'name' => 'Competitor Analysis', 'sheet' => 'Compititor analysis / 12_Competitor_Analysis', 'handler' => CompetitorAnalysisHandler::class, 'default' => true],
        ['key' => 'keyword_research', 'name' => 'Keyword Research', 'sheet' => '02_Keyword_Research', 'handler' => ManualStepHandler::class, 'default' => true],
        ['key' => 'intent_analysis', 'name' => 'Intent Analysis', 'sheet' => '03_Intent_Analysis', 'handler' => ManualStepHandler::class, 'default' => true],
        ['key' => 'keyword_clustering', 'name' => 'Keyword Clustering', 'sheet' => '04_Keyword_Clustering', 'handler' => ManualStepHandler::class, 'default' => true],
        ['key' => 'keywords_sitemap', 'name' => 'Keywords Sitemap', 'sheet' => 'Keywords Sitemap', 'handler' => ManualStepHandler::class, 'default' => true],
        ['key' => 'redirection', 'name' => 'Redirection', 'sheet' => 'Redirection', 'handler' => RedirectionHandler::class, 'default' => true],
        ['key' => 'keyword_mapping', 'name' => 'Keyword Mapping', 'sheet' => '05_Keyword_Mapping', 'handler' => ManualStepHandler::class, 'default' => true],
        ['key' => 'meta_titles', 'name' => 'Meta Titles', 'sheet' => '06_Meta_Titles', 'handler' => ManualStepHandler::class, 'default' => true],
        ['key' => 'meta_descriptions', 'name' => 'Meta Descriptions', 'sheet' => '07_Meta_Descriptions', 'handler' => ManualStepHandler::class, 'default' => true],
        ['key' => 'onpage_audit', 'name' => 'On-Page Audit', 'sheet' => '08_OnPage_Audit', 'handler' => OnPageAuditHandler::class, 'default' => true],
        ['key' => 'content_audit', 'name' => 'Content Audit', 'sheet' => null, 'handler' => ContentAuditHandler::class, 'default' => true],
        ['key' => 'content_brief', 'name' => 'Content Brief', 'sheet' => '09_Content_Brief', 'handler' => ManualStepHandler::class, 'default' => true],
        ['key' => 'internal_links', 'name' => 'Internal Links', 'sheet' => '10_Internal_Links', 'handler' => InternalLinksHandler::class, 'default' => true],
        ['key' => 'schema_markup', 'name' => 'Schema Markup', 'sheet' => null, 'handler' => SchemaMarkupHandler::class, 'default' => true],
        ['key' => 'technical_audit', 'name' => 'Technical Audit', 'sheet' => '11_Technical_Audit', 'handler' => TechnicalAuditHandler::class, 'default' => true],
        ['key' => 'page_speed', 'name' => 'Page Speed', 'sheet' => null, 'handler' => PageSpeedHandler::class, 'default' => true],
        ['key' => 'local_seo', 'name' => 'Local SEO', 'sheet' => null, 'handler' => LocalSeoHandler::class, 'default' => true],
        ['key' => 'backlink_tracker', 'name' => 'Backlink Tracker', 'sheet' => '13_Backlink_Tracker', 'handler' => ManualStepHandler::class, 'default' => true],
        ['key' => 'ai_visibility', 'name' => 'AI Search Visibility', 'sheet' => null, 'handler' => AiVisibilityHandler::class, 'default' => true],
        ['key' => 'content_calendar', 'name' => 'Content Calendar', 'sheet' => '14_Content_Calendar', 'handler' => ManualStepHandler::class, 'default' => true],
        ['key' => 'kpi_tracker', 'name' => 'KPI Tracker', 'sheet' => '15_KPI_Tracker', 'handler' => KpiTrackerHandler::class, 'default' => true, 'ungated' => true, 'tracker' => true],
        ['key' => 'roadmap_90_day', 'name' => '90-Day Roadmap', 'sheet' => '16_90Day_Roadmap', 'handler' => ManualStepHandler::class, 'default' => true],
        ['key' => 'fix_tracker', 'name' => 'Fix Tracker', 'sheet' => null, 'handler' => FixTrackerHandler::class, 'default' => true, 'ungated' => true, 'tracker' => true],
        ['key' => 'audit_summary', 'name' => 'SEO Audit Summary', 'sheet' => '17_SEO_Audit_Summary', 'handler' => ManualStepHandler::class, 'default' => true],
        ['key' => 'final_checklist', 'name' => 'Final Project Checklist', 'sheet' => '18_Final_Project_Checklist', 'handler' => ManualStepHandler::class, 'default' => true],
    ],
];
