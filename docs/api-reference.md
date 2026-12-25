# Statio: API Reference

Index of all Statio HTTP endpoints. Detailed contracts live in topic
files; this page is the navigation layer + minimal reference for thin
endpoints (health, REST API v1) that don't justify their own document.

For the underlying conceptual model (events, sessions, leads, sites,
attribution) and for the architecture
behind the public surface see [`architecture.md`](architecture.md).

## Endpoint table

| Route | Method | Auth | Purpose | Detail |
|-------|--------|------|---------|--------|
| `/api/collect` | POST | none | Pageview ingest from `pixel.js` | [events.md](events.md) |
| `/api/event` | POST | none | Custom event ingest from `pixel.js` (clicks, form submits, conversions) | [events.md](events.md) |
| `/api/behavior` | POST | none | Aggregated bot-detection signals from `pixel.js` (no raw coordinates) | [events.md](events.md) |
| `/api/checkout` | POST | none | Purchase reported by a shop's checkout pixel; tied to the visit by the visitor token | [events.md](events.md) |
| `/api/ingest/server` | POST | HMAC | Server-to-server event ingest for webhooks (Shopify, Stripe, custom) | [server-ingest.md](server-ingest.md) |
| `/api/leads` | POST | HMAC | Server-to-server lead ingest from a first-party CMS / backend proxy | [leads-proxy.md](leads-proxy.md) |
| `/api/leads/inbox` | POST | Bearer | Agnostic lead webhook for external SaaS (chat platforms, form builders, automation tools) | [lead-inbox.md](lead-inbox.md) |
| `/api/v1/sites` | GET | Bearer (PAT) | List sites visible to the token | this doc, below |
| `/api/v1/sites/{id}/stats` | GET | Bearer (PAT) | Aggregated stats snapshot | this doc, below |
| `/api/v1/sites/{id}/events` | GET | Bearer (PAT) | Recent events stream | this doc, below |
| `/mcp` | POST | Bearer (PAT) | MCP server endpoint: JSON-RPC over HTTP | [mcp.md](mcp.md) |
| `/healthz` | GET | none | Liveness + DB probe | this doc, below |

Total **12 public API routes**. UI routes (`/app`, `/sites/*`,
`/login`, `/account/*`, `/admin/*`, `/invite/*`) are out of scope here:
they render HTML and are documented through the dashboard itself.

## Auth schemes at a glance

Statio has three auth shapes for public endpoints. Choose the one that
matches what your caller can do:

| Scheme | How it travels | Where the secret lives | Use when |
|--------|----------------|------------------------|----------|
| **None** (`/api/collect`, `/api/event`, `/api/behavior`, `/api/checkout`) | Open to any browser | Site GUID in query / body: public identifier, not a secret | Pixel running on visitor browsers. Bot scoring + rate limiting + IP truncation handle abuse. |
| **HMAC** (`X-Statio-Signature: sha256=<hex>`) | Header, signature over raw body | `api_secret` (per site, 256 bits, never on browser) | Your own backend can sign payloads before they leave your box. |
| **Bearer token** (`Authorization: Bearer <token>`) | Header | `api_secret` for `/api/leads/inbox` (same secret as HMAC), or PAT for `/api/v1/*` and `/mcp` | External SaaS that can set a static header but not sign payloads, or a third-party agent calling on your behalf. |

The `api_secret` is per-site. Personal Access Tokens (PAT) are
per-user-with-site-scope (see `/account/tokens`). A new `api_secret` is made
on the page of the site, and the old one works for 24 hours more. A PAT is not
rotated: make another and switch the old one off, which works at once.

## Public collector API

Three endpoints, all unauthenticated, all reached from the browser via
[`pixel.js`](../widget/pixel.js):

- `POST /api/collect`: pageview
- `POST /api/event`: custom event (click, form_submit, conversion, …)
- `POST /api/behavior`: totals of what was done on a page, sent each time the person leaves the tab. `page_key` names the page load: a later beacon with the same key updates its row, one without a key adds a row

All three accept JSON, are CSRF-exempt (no cookie auth involved), and
identify the site via `site_guid` (`st_…`) in the body. See
[events.md](events.md) for full payload contracts, the event-type
taxonomy, validation rules, and rate limits.

## Server-to-server ingest

### `/api/ingest/server`: generic webhook ingest

HMAC-signed event ingest for webhooks that originate outside the
browser (Shopify, Stripe, Paddle, WooCommerce, your own backend). Use
this for **events**, especially purchase confirmations that arrive
after the browser has closed the tab.

See [server-ingest.md](server-ingest.md) for the full contract,
signing recipe, replay-protection scheme, and platform notes.

### `/api/leads`: first-party proxy lead ingest

HMAC-signed lead ingest from a site's own backend. Any
backend able to sign HMAC works.

Contract requires `site_guid`, `request_id` (UUID v4, idempotency
key), `consent: true`, at least one of `email` / `phone`. Honeypot
field `_h` for bot drop-through.

See [leads-proxy.md](leads-proxy.md) for full contract, response
shapes, rate limit and bot scoring behavior.

### `/api/leads/inbox`: agnostic external webhook

Bearer-auth lead webhook for external SaaS: chat platforms, form
builders, automation tools, custom bots. Same per-site `api_secret`
as `/api/leads`, but sent in `Authorization` header instead of HMAC
over body: most SaaS can configure a static header but cannot sign
payloads.

See [lead-inbox.md](lead-inbox.md) for full contract, the
external_id idempotency model, session-attribution recipe, and a
worked-example webhook template.

## REST API v1 (Bearer PAT)

Personal Access Tokens (`stk_…`) authorize read-only access to a site's
analytics. Tokens are issued from `/account/tokens`, can be scoped to
specific sites, and have permission scopes (`read:stats`,
`read:events`, etc.). All `/api/v1/*` endpoints require
`Authorization: Bearer <stk_…>` and a scope check on every call.

### `GET /api/v1/sites`

Required scope: any. Returns the sites the token's user can see,
filtered by token's site scope (if any).

```
GET /api/v1/sites HTTP/1.1
Authorization: Bearer stk_xxxxxxxx
```

```json
{
  "sites": [
    { "id": "site_abc123", "guid": "st_abc123", "name": "Example Site",
      "domain": "example.com", "role": "owner" }
  ]
}
```

### `GET /api/v1/sites/{id}/stats`

Required scope: `read:stats`. Returns aggregated dashboard data:
headline, top events, top sources, top pages, keywords, conversions,
cart events.

```
GET /api/v1/sites/site_abc123/stats?range=7d HTTP/1.1
Authorization: Bearer stk_xxxxxxxx
```

Query params:

| Param | Format | Default | Notes |
|-------|--------|---------|-------|
| `range` | `24h` \| `7d` \| `30d` \| `all` \| `from=YYYY-MM-DD&to=YYYY-MM-DD` | `7d` | Inclusive window. Single day = `from=to=YYYY-MM-DD` |

Response (abbreviated):

```json
{
  "site": "site_abc123",
  "range": "7d",
  "headline":     { "sessions": 1234, "pageviews": 4321, "visitors": 980, "bots": 57 },
  "top_pages":    [ { "path": "/", "views": 421 }, … ],
  "sources":      [ { "source": "google", "sessions": 312 }, … ],
  "events":       [ { "event_type": "click", "label": "cta", "count": 89 }, … ],
  "keywords":     [ { "keyword": "blue mug", "sessions": 17 }, … ],
  "conversions_by_keyword": [ … ],
  "cart_detail":            [ … ],
  "cart_events_breakdown":  [ … ]
}
```

### `GET /api/v1/sites/{id}/events`

Required scope: `read:events`. Returns recent raw event rows for the
site, optionally filtered by type.

```
GET /api/v1/sites/site_abc123/events?range=24h&type=purchase&limit=500 HTTP/1.1
Authorization: Bearer stk_xxxxxxxx
```

Query params:

| Param | Format | Default | Notes |
|-------|--------|---------|-------|
| `range` | same as stats | `24h` | |
| `type` | event type string | (any) | e.g. `purchase`, `click`, `form_submit` |
| `limit` | int | 500 | Max per call |

Response:

```json
{ "site": "site_abc123", "range": "24h", "events": [ /* event rows */ ] }
```

## MCP

`POST /mcp` exposes Statio as an MCP server (JSON-RPC over HTTP) for AI
agents. Six tools, read-only. Same PAT auth and scoping as REST API v1.

See [mcp.md](mcp.md) for tool schemas, prompt-side examples, and the
ACL behavior under super-admin tokens.

## Health

### `GET /healthz`

Liveness + DB probe. No auth.

```
GET /healthz HTTP/1.1
```

```json
{ "status": "ok", "ts": "2026-04-25T12:34:56+00:00" }
```

If the DB ping fails, returns `503` with `{ "status": "error", "error": "db" }`.

Use for container readiness / load-balancer health checks. Cheap (one
`SELECT 1`); poll-friendly.

## Common patterns

### Rate limiting

Above a limit the answer is `429`; back off and retry.

| Endpoint | Limit / minute / IP |
|----------|---------------------|
| `/api/collect`, `/api/event`, `/api/behavior`, `/api/checkout` | 120 (`RATE_BLOCK`) |
| `/api/ingest/server` | none; events per day and revenue per hour of the site are capped |
| `/api/leads` | 10 |
| `/api/leads/inbox` | 30 |
| `/api/v1/*`, `/mcp`, `/healthz` | none |

IP masking is `/24` for IPv4, last 80 bits for IPv6 (so corporate NAT
shares one bucket).

### Idempotency

| Endpoint | Idempotency key |
|----------|-----------------|
| `/api/ingest/server` | the same body within the replay window is refused with 409 |
| `/api/checkout` | `order_id` of a purchase |
| `/api/leads` | `request_id` (UUID v4), required |
| `/api/leads/inbox` | `external_id` + `external_source`, optional |
| `/api/collect`, `/api/event`, `/api/behavior` | none: every call writes a row (pixel handles dedup client-side) |

### Error response shape

All API endpoints return errors as JSON:

```json
{ "error": "<short reason>" }
```

with the appropriate HTTP status. Reason strings are stable enough to
parse (see each detail doc) but their exact wording is not part of the
contract: code on `error` keys + status codes, log the string for
humans.

### Versioning

- `/api/v1/*` is the explicitly versioned REST surface. Breaking
  changes will live under `/api/v2/*`; v1 stays for a documented
  deprecation window.
- `/api/collect`, `/api/event`, `/api/behavior` are part of the pixel
  contract; their shape evolves with `pixel.js` and is NOT considered a
  public contract for third parties writing their own pixels (use
  `/api/ingest/server` for that).
- `/api/ingest/server`, `/api/leads`, `/api/leads/inbox`, `/mcp` are
  public contracts: additive changes only, breaking changes go behind
  a new path.

## See also

- [`architecture.md`](architecture.md): How these endpoints fit
  into the layered architecture.
- [`schemas/`](../schemas/README.md): JSON Schemas (draft 2020-12) for
  each request payload, machine-readable. Six schemas covering
  collect / event / behavior / server-ingest / leads / leads-inbox.
