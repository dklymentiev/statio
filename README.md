# Statio

Self-hosted web analytics that tells people from bots, ties an order to the ad click it came from, and
lets Claude read the numbers.

- **People and bots apart.** Every visit is counted as a person, a likely person, unclear or automation,
  and the report says why. The verdict is made on your server; what the browser says is only a hint.
- **An order knows its ad.** The click id and the tags of the first page stay with the visitor, so a
  purchase, even one reported by your server or by Shopify, is shown under the campaign that brought it.
- **Claude can read it.** An [MCP server](docs/mcp.md) is built in: make a token and ask "which paid
  keywords sold last week?"
- **No cookies, no fingerprint.** No canvas, WebGL, audio or font lists, ever. A random id in
  `localStorage` of your own site, different on every site; addresses are cut to /24. Names and mails are
  kept only for the leads people send you. Whether your country wants consent for an id in `localStorage`
  is for you to check.
- **Many sites, many people.** Owners, admins, viewers, and guests who see totals only.

PHP, Postgres, one script on the page. No build step.

| | Self-hosted | [statio.click](https://statio.click) |
|---|---|---|
| Code | this repository, all of it | the same code |
| Who can sign in | you and the people you invite | by invitation |
| Where the numbers are | on your server | on ours |
| Updates and backups | yours, [three commands](docs/operations.md) | done for you |

## Quick start

### 1. Run Statio

```bash
git clone https://github.com/dklymentiev/statio.git
cd statio
cp .env.example .env
echo "APP_KEY=$(openssl rand -hex 32)" >> .env
echo "DB_PASS=$(openssl rand -hex 16)" >> .env
docker compose up -d
```

The first start builds the image, which takes a minute or two. Statio is then on `http://localhost:8090`.
A domain, mail, updates and backups are in **[docs/operations.md](docs/operations.md)**.

### 2. Sign in and add your site

There are no passwords: a link signs you in. Until you set `SMTP_*` in `.env` no mail is sent, so make
the link on the server:

```bash
docker compose exec app php scripts/sign-in-link.php you@example.com
```

Open it, press **Add site** and enter your domain. You get a site GUID like `st_XXXXXXXXXXXXXXXX`.

### 3. Install the pixel

One `<script>` tag in the `<head>` of every page you want to track:

```html
<script async src="https://your-statio-host/pixel.js?s=st_XXXXXXXXXXXXXXXX"></script>
```

Sent via `navigator.sendBeacon`, so it doesn't block unload. Auto-tracks outbound links, `tel:`/`mailto:` clicks, form submits.

If your site enforces a strict Content-Security-Policy, add your Statio host to `script-src` and `connect-src`.

### 4. See traffic in real time

Open `/app`, choose the site, then Visits. Every visit is one row: the page it came in on, when, from where, the place, the device. Press it for the whole visit: pages, events, source, browser and how it was told from a bot.

### 5. Track conversions and paid ads

#### Custom events

The pixel auto-tracks `phone_click`, `email_click`, `sms_click`, `outbound_click`, and `form_submit` with zero markup. For anything else, either mark elements with `data-statio="event_name"` or fire events from your code:

```js
statio('event', 'purchase', { order_id: 'A123', value: 59.98, currency: 'USD' });
```

Event names are free-form (≤64 chars). Sticking to the standard vocabulary (`add_to_cart`, `checkout_start`, `purchase`, `view_item`, `cta_click`, `sign_up`, …) counts them in the report Results. See **[docs/events.md](docs/events.md)** for the full catalogue, metadata conventions, auto-track rules, and the `data-statio` attribute syntax.

#### Paid ads attribution

Standard UTM works as expected:

```
https://example.com/landing?utm_source=google&utm_medium=cpc&utm_campaign=summer&utm_term=widget&utm_content=group123
```

Statio also auto-detects paid traffic from click-ids even when marketers forget UTM tags:

| Click-id in URL | Detected `ad_platform` |
|---|---|
| `gclid`, `gbraid`, `wbraid`, `gad_source` | `google_ads` |
| `fbclid` | `meta_ads`, when the link carries ad tags; otherwise plain Facebook |
| `msclkid` | `bing_ads` |
| `ttclid` | `tiktok_ads` |
| `twclid` | `x_ads` |
| `li_fat_id` | `linkedin_ads` |

For Google Ads, a recommended tracking template (campaign-level **Final URL suffix**) captures keyword and ad group too:

```
utm_source=google&utm_medium=cpc&utm_campaign={campaignid}&utm_term={keyword}&utm_content={adgroupid}&network={network}
```

After that, Sources breaks people and results down by channel, domain and tagged link.

#### Custom placement (optional)

Pass `&splc=display:cnn.com` or `&utm_platform=affiliate_x` to tag ad-network placements that click-id detection doesn't cover.

### 6. Capture leads from external services (chats, forms, bots)

Statio's lead inbox `POST /api/leads/inbox` accepts webhook-style submissions from any external source (chat platforms, form builders, automation tools, custom bots, …) without per-site PHP bridges. Bearer auth uses the same per-site `api_secret` as the HMAC ingest path.

```bash
curl -X POST https://your-statio-host/api/leads/inbox \
  -H "Authorization: Bearer <site api_secret>" \
  -H "Content-Type: application/json" \
  -d '{
    "site": "your-site-id",
    "source": "chat_widget",
    "name": "Jane Doe",
    "email": "jane@example.com",
    "message": "Saw your ad and want a quote",
    "external_id": "chat-msg-42",
    "session_token": "<from localStorage on the tracked page, optional>"
  }'
```

Notes:
- **Send the bearer in the `Authorization` header, never the URL.** Query strings hit access logs and CDN caches.
- `consent` is **not** required by this endpoint: the upstream source owns GDPR (it has its own consent UI). Don't use this path to bypass consent on a form you control; that's what `/api/leads` + a first-party proxy is for, see [docs/leads-proxy.md](docs/leads-proxy.md).
- `external_id` (+ optional `external_source`) is the idempotency key. Replays return the original `lead_id` with `duplicate: true`. Without `external_id`, every call creates a new lead: the source itself must not double-fire.
- `session_token` is optional but recommended for full attribution. The pixel keeps the session in `localStorage["statio-s"]` as JSON `{"token":"…","ts":…}`; read it on the source side with `JSON.parse(localStorage.getItem("statio-s")).token` and forward as `session_token`. Statio joins the lead to that session and you get UTM / referrer / landing in Leads.
- A site's bearer can only write into its own site. Mismatched `site` in body or `?site=` returns `403`.

## Privacy claim

| Data                        | Stored?                        |
|-----------------------------|--------------------------------|
| Canvas / WebGL / Audio hash | **No**                         |
| Font list                   | **No**                         |
| User-Agent                  | Yes, and the device, system and browser it names |
| Language, time zone         | Yes, as the browser states them |
| Screen                      | Size class only (phone, tablet, desktop), never the pixels |
| What is done on a page      | Totals only: clicks, touches, keys, scroll depth, active time. Never what was typed or where the mouse went |
| IP                          | Truncated to /24 for IPv4, /48 for IPv6 (`10.0.0.0`) |
| Country / region / city     | Yes, looked up **from the truncated network** in a local database: the full address is never used and never leaves memory |
| Network owner and its kind  | Yes (`Comcast`, home), from the same truncated network and a local database |
| UTM / referrer              | Yes                            |
| Cookies set on user         | **None**                       |
| Per-site visitor id         | `localStorage` on the tracked domain, cleared if user clears site data |

If you find a code path that contradicts the table above, file a bug: it's a shipping blocker.

## Stack

- PHP 8.3 + Nginx + PostgreSQL 16 (all in one `docker compose up`)
- Plain PHP, zero client-side deps, one plain-JS pixel
- No build step for the dashboard: plain JS modules and CSS custom properties
- Tests: `tests/run.sh`, needs only docker

## Structure

```
core/      business logic (Domain, Services, Storage, Support)
server/    HTTP layer (Router, Controllers, Middleware)
dashboard/ admin UI (plain JS and CSS, no build step)
landing/   the look of the sign-in pages
widget/    client-side collector source
migrations/ numbered SQL
tests/     phpunit, and Playwright for the pixel and the admin
```

## Theming

`dashboard/app/kit/tokens.css` is the only place color values live, for the admin and the sign-in. Three themes out of the box (light, dark, white and blue), set by `<html data-theme="...">`. No FOUC: a tiny inline script sets the theme before the first paint.

## Documentation

- [Operations](docs/operations.md): domain, sign-in, updates, backups, background jobs
- [Events](docs/events.md): what is tracked by itself, custom events, standard names
- [API reference](docs/api-reference.md): every endpoint, auth, limits
- [Server events](docs/server-ingest.md), [leads from your own backend](docs/leads-proxy.md), [leads from other services](docs/lead-inbox.md)
- [Shopify](docs/integrations/shopify-custom-pixel.md): purchases from the checkout
- [MCP](docs/mcp.md): Claude and other agents read your numbers
- [Architecture](docs/architecture.md), [contributing](CONTRIBUTING.md), [security](SECURITY.md), [changelog](CHANGELOG.md)

## License

[AGPL-3.0](LICENSE). Run it for yourself, your company or your clients, and change it as you like. If you
let others use a changed version over a network, give them the source of it.

The script that goes on your pages, `widget/pixel.js`, is [MIT](widget/LICENSE), so any site may carry it.

One thing that is not the code: geolocation and network names use the **DB-IP City Lite**
and **ASN Lite** databases, which are [CC-BY-4.0](https://creativecommons.org/licenses/by/4.0/). If you run
Statio with it, you have to say so. The attribution ships in the dashboard footer
already: leave it there, or swap the database for one whose licence you prefer by
pointing `GEOIP_DB_PATH` and `ASN_DB_PATH` at any MMDB files. Nothing else in the project depends on
which database that is.
