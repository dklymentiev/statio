# MCP: Model Context Protocol

Statio exposes a Model Context Protocol endpoint so any MCP-compatible client (Claude Desktop, claude.ai, Cursor, ChatGPT, custom agents) can read your analytics with a bearer token. No npm install, no stdio bridge, no adapter package: the endpoint runs inside Statio itself.

## 1. Get a token

1. Sign in at `https://your-statio-host`.
2. Go to **Account → Tokens** (`/account/tokens`).
3. Under **Make a token** give it a name like "claude-desktop-laptop" and press **Make a token**.
4. Copy the `stk_...` string **immediately**: it is shown exactly once. If you lose it, switch it off and make a new one.

Tokens are scoped to your user: whatever sites you can see in the dashboard, the token can read. **Switch off** on the same page takes effect on the next request.

## 2. Connect from Claude Desktop

Open Claude Desktop's config file:

- macOS: `~/Library/Application Support/Claude/claude_desktop_config.json`
- Windows: `%APPDATA%\Claude\claude_desktop_config.json`
- Linux: `~/.config/Claude/claude_desktop_config.json`

Add a `statio` entry under `mcpServers`:

```json
{
  "mcpServers": {
    "statio": {
      "url": "https://your-statio-host/mcp",
      "headers": {
        "Authorization": "Bearer stk_PUT_YOUR_TOKEN_HERE"
      }
    }
  }
}
```

Restart Claude Desktop. In a new conversation the six tools should be available.

## 3. Connect from other clients

Same pattern: point the client at `https://your-statio-host/mcp` with `Authorization: Bearer stk_...`. Statio speaks stateless Streamable HTTP (JSON-RPC 2.0 over `POST /mcp`, no SSE), which is the current canonical transport.

Raw protocol check with curl:

```bash
curl -sS -X POST https://your-statio-host/mcp \
  -H "Authorization: Bearer stk_..." \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

## 4. Tools

### `list_sites`
No arguments. Returns every site your token can read with `id`, `guid`, `domain`, `name`, `created_at`. Use the `id` value (e.g. `my-site`) as `site_id` in the other tools.

### `get_stats(site_id, range?, pages_limit?, sources_limit?)`
One-shot site snapshot. `range` defaults to `7d`. Returns:
- `headline`: visitors, sessions, pageviews, bots
- `top_events`: event_type counts with summed `event_value`
- `top_sources`: utm_source / referrer aggregation, top 20 by sessions; `sources_limit` (1-500) returns more
- `top_pages`: most-visited paths, top 20; `pages_limit` (1-500) returns more

Ask Claude things like *"How did my-site perform in the last 30 days?"* or *"Which source drove the most sessions to my-shop this week?"*.

### `get_events(site_id, range?, type?, limit?)`
Raw events. `type` filters by `event_type` (e.g. `purchase`, `add_to_cart`, `form_submit`). `limit` is 1-1000 (default 100). Returns rows with timestamp, type, label, value, metadata, `session_token` and `visitor_token`.

### `events_by_keyword(site_id, range?, event_types?, limit?)`
Events of any types counted by paid keyword, source and referrer.

### `get_visitor_events(site_id, visitor_token, range?, limit?)`
Everything one visitor did, across visits, oldest first.

### `get_purchase_journey(site_id, order_id)`
One order, its buyer, and everything the buyer did before and after it.

Ask things like *"Show me the last 50 purchases on my-shop with their metadata"* or *"What brought order 1042?"*.

`range` is `24h`, `7d`, `30d`, `all`, or a window `{"from": "2026-04-01", "to": "2026-04-30"}`, both days included.

## 5. Security

- Every request requires `Authorization: Bearer stk_...`: missing or invalid → HTTP 401.
- Tokens store only a hashed secret (HMAC-SHA-256 with server pepper); a database leak cannot be reversed into a live token.
- Revoking a token takes effect on the next lookup: no TTL grace period.
- Per-site ACL is enforced on every tool call via `SiteRepository::userHasAccess`, not only at token issuance. If you lose access to a site after issuing a token, that token immediately stops serving that site's data.
- All tools are read-only. There is no write path through MCP.
- Bearer headers are not logged. `last_used_at` is updated at most once per 5 min per token to avoid write amplification on high-frequency tools.

## 6. Limits

- There is no rate limit per token: do not share tokens.
- No pagination: `get_events` caps at 1000 rows per call; for longer windows, make multiple calls with narrowed `range` + `type` filters.
- No subscriptions / server-initiated notifications: every call is request/response.
- Counts include visits flagged as bots, and `headline.bots` says how many; the admin counts only people, so its numbers are lower.

## 7. Troubleshooting

**`401 Unauthorized`**: token revoked, expired, or wrong header format. Header must be literally `Authorization: Bearer stk_...`.

**`-32002 Site not found or access denied`**: the `site_id` doesn't exist or your user isn't a member. Call `list_sites` first to confirm the exact `id`.

**`-32602 Invalid range`**: only `24h`, `7d`, `30d`, `all` or a window of two dates are accepted.

**Claude Desktop doesn't see the tools**: check `~/Library/Logs/Claude/mcp*.log` (macOS) for connection errors. Most common cause: token not copied correctly (trailing whitespace) or config file has a JSON syntax error.
