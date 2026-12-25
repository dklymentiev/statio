# Statio: Architecture

## High-level

```
   ┌─────────────┐        ┌───────────────────────────────────────────┐
   │   Visitor   │  HTTPS │  Statio container                         │
   │  (browser)  │ ─────▶ │                                           │
   └─────────────┘        │  nginx ──▶ php-fpm ──▶ public/index.php  │
                          │                          │                │
                          │                          ▼                │
                          │        ┌─────────────────────────┐        │
   ┌─────────────┐ HTTPS  │        │ Router + AuthMiddleware │        │
   │ Site owner  │ ─────▶ │        └─────────────────────────┘        │
   │ (dashboard) │        │                  │                        │
   └─────────────┘        │       ┌──────────┴──────────┐             │
                          │       ▼                     ▼             │
                          │  Collector path        Dashboard path     │
                          │  (Controllers/ +       (views/ + queries) │
                          │   CollectService)                         │
                          │       │                     │             │
                          │       └──────────┬──────────┘             │
                          │                  ▼                        │
                          │          PDO (Database.php)               │
                          │                  │                        │
                          │                  ▼                        │
                          │       ┌────────────────────┐              │
                          │       │ PostgreSQL 16      │              │
                          │       │   statio schema    │              │
                          │       └────────────────────┘              │
                          └───────────────────────────────────────────┘
```

Two horizontal slices share a single process:

- **Collector slice**: receives pixel traffic, transactional writes. Latency-sensitive. Never renders HTML.
- **Dashboard slice**: owner-facing admin UI. Renders PHP views, runs aggregation SQL. Not latency-sensitive.

## Layering

```
┌──────────────────────────────────────────────┐
│ public/           HTTP entry (index.php)     │
│ server/           Controllers, Middleware,   │
│                   Router, RequestContext     │
│ core/Services/    Business logic             │
│ core/Storage/     Repositories (PDO)         │
│ core/Domain/      Pure models & scorers      │
│ core/Support/     Config, Logger, Mailer,    │
│                   TokenGenerator             │
│ dashboard/        Views + CSS + JS           │
│ landing/          Sign-in pages              │
│ widget/           Client-side pixel source   │
│ migrations/       SQL, numbered, idempotent  │
│ tests/            PHPUnit                    │
└──────────────────────────────────────────────┘
```

Rule: **`core/Domain` imports nothing from the rest of the codebase.** Pure logic, unit-testable without a DB. Everything else may import Domain but not the reverse.

## Components

| Component | Files | Responsibility |
|---|---|---|
| Router | `server/Router.php` | Method + `{param}` path matching. One-file, ~50 lines. |
| AuthMiddleware | `server/Middleware/AuthMiddleware.php` | Reads session cookie, attaches user/superAdmin to context. Exposes `requireAuth()` / `requireSuperAdmin()`. |
| CollectController | `server/Controllers/CollectController.php` | Thin HTTP edge for `/api/collect` + `/api/event`. Parses JSON, delegates, writes JSON response. |
| AuthController | `server/Controllers/AuthController.php` | Login / verify / logout. |
| SiteController | `server/Controllers/SiteController.php` | CRUD on sites (user-owned). |
| CollectService | `core/Services/CollectService.php` | Transactional upsert of visitor + session + pageview/event. Wraps BotScorer + UtmParser + IpMasker. |
| AuthService | `core/Services/AuthService.php` | Magic-link issue + verify + session lifecycle. Honors `closedSignup` flag. |
| SiteManagementService | `core/Services/SiteManagementService.php` | Create / list / delete sites, render embed snippet. |
| ReportService | `core/Services/ReportService.php` | The reports of the admin. |
| DashboardService | `core/Services/DashboardService.php` | The numbers of the REST API and of MCP. |
| VisitEnricher | `core/Services/VisitEnricher.php` | Network, device, source and kind of a visit, worked out in the background. |
| BotScorer | `core/Domain/BotScorer.php` | Server-side scoring. Combines client signals (hints) + server heuristics (rate, UA patterns). Returns 0-100 score. |
| Repositories | `core/Storage/*Repository.php` | One per table. PDO prepared statements. No business logic. |

## Data model

```
statio.users ────────────── statio.sites
               (owner_id)         │
                                  │ (site_id)
                                  │
statio.site_members ──────────────┤ ──── statio.visitors ──── statio.sessions ──── statio.pageviews (partitioned)
                                  │                                 │                       │
                                  │                                 └────────────── statio.events (partitioned)
                                  │
statio.magic_links, statio.auth_sessions (user-scope)
statio.rate_limits                       (per-truncated-IP)
```

Full DDL in `migrations/`.

Partitioning: `pageviews`, `events`, `behavior` are RANGE-partitioned by month on `timestamp`. To forget a month, drop its partitions.

## Key design decisions

### D-01: Server-side bot scoring
Client-supplied bot flags are advisory only. `BotScorer` re-scores using connection-level and rate-table signals. This is why per-IP rate limits live in `rate_limits` table (`RateLimitRepository`).

### D-02: No cookies on tracked visitors
Visitor identity lives in the tracked domain's own `localStorage` as a UUID. It never crosses sites (no iframe tricks, no cross-origin read). Clearing site data on the tracked domain resets the visitor, by design.

### D-03: IP truncation in code, not DB
`IpMasker` truncates IPv4 to /24 and IPv6 to /48 in PHP, and we write the already-truncated value. This avoids accidental full-IP storage if a future query bypasses the mask.

### D-04: text/plain for the collector
Pixel posts to `/api/collect` with `Content-Type: text/plain;charset=UTF-8` even though the body is JSON. This is a CORS-safe content type, so no preflight. Server reads `php://input`: Content-Type is advisory. Eliminates a known Chromium quirk where sendBeacon drops POSTs after preflight.

### D-05: ACL at the service layer, not the route
`DashboardService` always filters by `SiteRepository::idsForUser($userId, $superAdmin)`. A bug in route wiring cannot leak cross-tenant data because the query itself won't include another user's site_ids.

### D-06: Promoted columns on events
`event_value`, `event_category`, `event_action`, `event_label` are first-class columns extracted from `metadata` JSON at write time. This is what enables fast attribution and funnel queries without JSON unpacking.

### D-07: Events treated as strictly ordered in funnels
Funnel queries enforce `step_i.ts >= step_{i-1}.ts` within the same session. No re-ordering. No "any order wins". Makes drop-off % meaningful.

### D-08: Closed-signup without user enumeration
With `STATIO_CLOSED_SIGNUP=true`, as it comes, `/login` says "check your email" to an unknown address too, but sends nothing. The words are the same for everybody; the time of the answer is not hidden.

## Deployment topology

```
docker compose up -d
  ├── app:      PHP 8.3 + nginx + supervisord
  └── postgres: PostgreSQL 16; the app applies the migrations when it starts
```

Port 8090 exposed on 127.0.0.1 only.

For a public server see [operations.md](operations.md).

## Extension points (allowed)

- **New report:** a method in `ReportService`, its name in `AppController::REPORTS`, a screen in `dashboard/app/`, a line in `tests/ui/map.js`. A guest cannot read it until it is named in `GuestAccess`.
- **New event type:** standard names in `docs/events.md`. No code change required unless it needs aggregation beyond `event_type`/`event_value`.
- **New repository:** subclass not needed. Add a `core/Storage/XRepository.php` with PDO injected via constructor. Wire in `public/index.php`.

## Extension points (refused)

- **Plugin system**: deliberately absent.
- **Abstract DB layer**: PostgreSQL-specific features (CTE, `FILTER`, partitions, `inet` type) are used freely.
- **ORM**: PDO + prepared statements is the contract.
