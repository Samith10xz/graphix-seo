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

All tools only see projects in the signed-in user's workspaces.

## Typical flow

`get_project_report` → `list_issues` → `get_issue` → fix on the site (for WordPress sites, with
the site's own connector) → `start_crawl` → `crawl_status` → `get_project_report` to compare.

## How it is built

- `routes/mcp.php` — `/mcp`, `/oauth/register`, `/oauth/token`, `/oauth/revoke`, `/.well-known/*`
  (stateless `api` middleware, no `/api` prefix). The consent screen `/oauth/authorize` is in `routes/web.php`.
- `app/Modules/Mcp/Http/McpController.php` — JSON-RPC over Streamable HTTP (POST only, JSON replies, stateless).
- `app/Modules/Mcp/Tools/SeoTools.php` — tool definitions and handlers.
- `app/Modules/Mcp/Http/OAuthController.php` — OAuth 2.1: dynamic client registration, PKCE (S256)
  only, refresh-token rotation. Codes and tokens are stored as SHA-256 hashes (`oauth_*` tables).
- `MCP_BASE_URL` (optional, `.env`) fixes the public address; by default the request host is used,
  always over https in production.

To cut off every connected client: `DELETE FROM oauth_tokens;` (they must sign in again).
