# Architecture

## Principles

1. **Modules, not one big app.** Each feature (Projects, Crawler, Keywords, Competitors, Plan,
   AI, Backlinks, Outreach, Reports) lives in `app/Modules/<Name>` with its own models,
   services, jobs and routes. A new feature is a new module.
2. **The SEO plan is configuration.** Steps are defined in `config/seo_plan.php`. Each
   project copies them into `project_steps`, where they can be enabled, disabled, reordered or
   extended per client without code changes.
3. **Providers behind contracts.** Data (DataForSEO, Moz, Google) and AI (Claude, Gemini) are
   reached through interfaces in `app/Contracts`. Swap or add a provider by writing one class
   and changing config.
4. **Numbers come from data, words come from AI.** Volumes, rankings and authority come from data
   providers and our crawler. AI explains, groups and writes; it never invents metrics.
5. **Heavy work runs in the background.** Laravel queues jobs; the Python engine crawls and calls
   back with results. The UI shows progress and never blocks.
6. **Multi-tenant from day one.** Every project belongs to a workspace; users have roles per
   workspace (owner, manager, client).

## Flow of a crawl

The crawl engine is chosen by `CRAWL_ENGINE` (`App\Contracts\CrawlEngine`). Both engines produce
identical page data and deliver it through `CrawlIngestService`, so nothing else changes.

**php** (Hostinger, any PHP host)
```
User submits URL → Project + Crawl (queued) → StartCrawl → PhpCrawlEngine
  → reads robots.txt / sitemap / llms.txt, seeds crawl_frontier with the start URL
  → CrawlChunk: fetch next 20 URLs (5 in parallel), analyse, store, add new links → next CrawlChunk
  → FinishCrawl: check linked URL statuses, site-wide checks → ingest finish → keyword usage
```

**python** (VPS)
```
StartCrawl → PythonCrawlEngine → POST engine /v1/site-audits {callback_base}
  → engine-worker crawls, POSTs page batches to /api/internal/crawls/{id}/pages
  → POSTs site summary to /api/internal/crawls/{id}/finish → ingest finish → keyword usage
```

## AI layer

`App\Modules\AI\AiManager` picks a provider per **task** (`config/ai.php`):

| Task | Default provider | Why |
|---|---|---|
| `analysis` (audit summaries, competitor insights, roadmap) | Claude | Reasoning and writing quality |
| `writing` (meta titles, briefs, outreach emails) | Claude | Writing quality |
| `bulk` (intent labels, page summaries at volume) | Gemini Flash | Cost at high volume |

Every call is logged in `ai_requests` (task, provider, model, tokens, cost estimate, project) so
cost per client is visible.

## Data model (core)

| Table | Holds |
|---|---|
| `workspaces`, `workspace_user` | Agencies/clients and member roles |
| `projects` | Website, country, language, niche, settings |
| `project_steps` | The plan per project: key, position, enabled, status, data, approval |
| `competitors` | Competitor domains + metrics |
| `crawls` | One crawl run: status, counts, scores |
| `pages` | One row per URL per crawl |
| `links` | Internal/external links found |
| `issues` | Issue code, severity, area (seo/ai/speed), page |
| `keywords` | Target keywords: volume, KD, intent, target URL |
| `keyword_page_usage` | Placement checks + score per keyword × page |
| `rank_checks` | Keyword position history |
| `ai_requests` | AI usage log |

## Adding a plan step

1. Add an entry to `config/seo_plan.php` (key, name, module, handler class).
2. Write the handler implementing `App\Contracts\PlanStepHandler` (`generate()` fills the step's
   data; `validate()` checks it before approval).
3. Existing projects get it via `php artisan plan:sync` (added disabled, so clients opt in).

### Step 5: the keywords sitemap

`KeywordSitemap::rows()` works the sitemap out from the Step 4 clusters and the latest finished crawl every
time it is read, so there is nothing to refresh. Only the team's changes are stored, in the step's
`data.choices` (cluster name => action and path). Approving stores every row there, the untouched ones marked
`auto`, so later crawls cannot change an approved sitemap; reopening drops the `auto` ones again. Later steps
should read `rows()` with `KeywordsSitemapHandler::choices($step)` and skip rows whose action is `skip`.
The screen is `resources/views/plan/keywords_sitemap.blade.php` with `public/js/sitemap.js` (no build step).

**Check live pages** (`SitemapCheck`, `POST …/keywords_sitemap/check`): opens the planned pages on the real site, five per
request (the screen sends the batches), and keeps the result by path in `data.checks`: `ok`, `fix`, `missing` or `unknown`.
A page found live counts as existing at once, so there is no need to wait for a crawl. A newer finished crawl drops older
results (`KeywordsSitemapHandler::checks()`). Approval is blocked only when an Improve or Keep page is not live or is hidden
from Google; a weak title or text is shown as work to do. It also runs on an approved sitemap, where it changes no choices.

**Steps 6–13 are worklists** (`app/Modules/Plan/Worklist/Worklist.php`): a handler extends `Worklist` and returns rows from
`build()`; the screen (`plan/worklist.blade.php`, `public/js/worklist.js`), saving, undo, AI writing and live checks are shared.
`data.items` holds only what the team changed, `data.live` what the last live check saw; everything else is worked out again from
the newest crawl until the step is approved, when the texts are pinned (`auto`). Order: Keyword Mapping, Meta Titles, Meta
Descriptions, On-Page Audit, Content Brief, Internal Links, Technical Audit, Redirection. To add one: write the handler and set
it in `config/seo_plan.php`.
