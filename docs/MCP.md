# Claude connector (MCP)

Graphix SEO is an MCP server, so Claude can read reports and work through fixes without the browser.

- **Server URL:** `https://seo.graphixdesign.agency/mcp`
- **Sign-in:** OAuth. Claude registers itself, opens the Graphix SEO sign-in page, and the person
  approves access on a consent screen. Tokens last 24 hours and refresh automatically for 90 days.

## Add it to Claude

claude.ai → Settings → Connectors → **Add custom connector** → name `Graphix SEO`, URL above →
**Connect** → sign in → **Allow**. (Team/Enterprise: an owner adds it under Organization settings.)

## Tools

| Tool | Does |
|---|---|
| `list_projects` | Projects you can access, latest crawl and scores |
| `get_project_report` | Full audit summary: scores, status codes, indexability, issue counts, top issues, changes, keywords, plan progress |
| `list_issues` | Issue types in a crawl, most severe first (filter by severity / area) |
| `get_issue` | Why it matters, fix steps, affected pages with their current title/description/H1, broken targets |
| `list_pages` | Crawled pages with Explorer filters, search and sort |
| `get_page` | Everything found on one page: meta, headings, images without alt, schema, issues + fixes, keywords, links |
| `crawl_status` / `start_crawl` | Follow or start a crawl (e.g. to confirm fixes) |
| `create_project` | Add a site and start its first crawl |
| `list_keywords` / `add_keywords` / `set_keyword_target` / `remove_keyword` | Keyword tracking and placement fixes |
| `get_plan` | SEO plan steps and their status |
| `get_plan_step` / `update_plan_step` / `check_plan_step` | Read the rows of a worklist step (Keyword Mapping to Redirection), change them, or check them on the live site |
| `approve_plan_step` / `reopen_plan_step` / `set_plan_notes` | Work through the SEO plan: approve the open step (unlocks the next), reopen one, save notes |
| `refresh_competitor_analysis` | Run competitor discovery, home-page checks and the AI summary again |
| `list_competitors` / `add_competitors` / `set_competitor_included` / `remove_competitor` | Manage the competitors the analysis uses |
| `get_search_console` | Search Console: last 28 days vs the 28 before, top terms (marked when tracked), top pages, "almost page 1" terms |
| `sync_search_console` | Pull the latest Search Console data now (it also syncs daily) |
| `track_search_terms` | Add Search Console terms to the keyword tracker, each mapped to the page it gets most clicks with |
| `get_site_structure` | The site as a folder tree: pages per click depth, orphan and deep pages, sections with broken / redirect / noindex / issue counts; pass `path` to walk into a branch |
| `compare_crawls` | What changed since the previous crawl: new and removed pages, status / title / description / canonical / indexability changes, new and fixed issues |
| `explore_crawl` | The crawl by element (codes, titles, descriptions, headings, images, canonicals, links, schema, custom): filters with counts, then the matching rows |
| `get_competitor_keywords` | For one competitor and market: keywords you both rank for (with both positions), or the gap where only they rank |
| `get_keyword_research` / `run_keyword_research` / `add_research_keywords` | SEO plan step 2: scored candidate keywords (quick wins, strong, long game), run it again with seeds, add chosen ones to the Keyword Map |
| `set_project_markets` | Change the main country / language and up to 5 extra markets; optionally re-run Competitor Analysis |
| `get_analytics` | Google Analytics 4: organic sessions, key events, conversion rate and revenue vs the 28 days before, and organic landing pages with their Search Console clicks |
| `sync_analytics` | Pull the latest Google Analytics data now (it also syncs daily) |

All tools only see projects in the signed-in user's workspaces. As on the screens, anyone in the
workspace can read; only owners and managers can change the plan, competitors and Google settings.

## Typical flow

`get_project_report` → `list_issues` → `get_issue` → fix on the site (for WordPress sites, with
the site's own connector) → `start_crawl` → `crawl_status` → `get_project_report` to compare.

## How it is built

- `routes/mcp.php` — `/mcp`, `/oauth/register`, `/oauth/token`, `/oauth/revoke`, `/.well-known/*`
  (stateless `api` middleware, no `/api` prefix). The consent screen `/oauth/authorize` is in `routes/web.php`.
- `app/Modules/Mcp/Http/McpController.php` — JSON-RPC over Streamable HTTP (POST only, JSON replies, stateless).
- `app/Modules/Mcp/Tools/SeoTools.php` — audit, page and keyword tools; `WorkflowTools.php` — plan,
  competitor and Search Console tools; shared helpers in `Concerns/ToolHelpers.php`. The screens and
  the tools share `SearchConsoleReport` and `CompetitorService`, so both show the same numbers.
- `app/Modules/Mcp/Http/OAuthController.php` — OAuth 2.1: dynamic client registration, PKCE (S256)
  only, refresh-token rotation. Codes and tokens are stored as SHA-256 hashes (`oauth_*` tables).
- `MCP_BASE_URL` (optional, `.env`) fixes the public address; by default the request host is used,
  always over https in production.

To cut off every connected client: `DELETE FROM oauth_tokens;` (they must sign in again).
