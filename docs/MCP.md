# AI connector (MCP)

Graphix SEO is an MCP server, so Claude, ChatGPT, Muse and other MCP apps can read reports and work through fixes without the browser.

- **Server URL:** `https://seo.graphixdesign.agency/mcp`
- **Sign-in:** OAuth. The app registers itself, opens the Graphix SEO sign-in page, and the person
  approves access on a consent screen. Tokens last 24 hours and refresh automatically for 90 days.
- **Access keys:** for apps that take a key instead (Muse). Made on the **Connect AI** screen (`/connect`),
  shown once, sent as `Authorization: Bearer gsk_…`, valid for 30, 90 or 365 days.

The **Connect AI** screen has the steps for each app, lists what is connected and disconnects it.

## Add it to Claude

claude.ai → Settings → Connectors → **Add custom connector** → name `Graphix SEO`, URL above →
**Connect** → sign in → **Allow**. (Team/Enterprise: an owner adds it under Organization settings.)

## Add it to ChatGPT

In a browser: [chatgpt.com/plugins](https://chatgpt.com/plugins) → **+** → **Add custom MCP server** →
URL above, authentication **OAuth** → **Create as a plugin** → install → sign in → **Allow**.
ChatGPT asks before each action that changes something (tools without `readOnlyHint`).

## Add it to Muse

Make an access key on **Connect AI**, then send Muse the message shown there. Muse builds the connector
in the chat and asks for the key in its secure prompt. Never paste the key into the chat itself.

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
- `app/Modules/Mcp/Services/ConnectedApps.php` — connected apps and access keys. A key is an `oauth_tokens`
  row on its own `key_…` client, so it needs no extra tables or checks.
- `MCP_BASE_URL` (optional, `.env`) fixes the public address; by default the request host is used,
  always over https in production.

To cut off every connected client: `DELETE FROM oauth_tokens;` (they must sign in again).
