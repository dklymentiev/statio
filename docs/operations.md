# Running Statio

For whoever keeps a server with Statio on it. The first start is in the [README](../README.md).

## Behind a domain

The app listens on `127.0.0.1:8090` and speaks plain HTTP: put a web server with a certificate in
front of it, and set `APP_URL` in `.env` to the public address. With Caddy that is the whole file:

```
stats.example.com {
    reverse_proxy 127.0.0.1:8090
}
```

The proxy has to add the address it sees to `X-Forwarded-For` (Caddy, Traefik and
`$proxy_add_x_forwarded_for` of nginx do). Statio believes the last public address there, and
`CF-Connecting-IP` when that is Cloudflare. If the proxy sends no such header, a visitor can write one
and get around the limits per network.

Two settings to decide before you open it:

- `STATIO_ADMIN_EMAIL`: this person sees all sites and all users.
- `STATIO_CLOSED_SIGNUP`: `true`, as it comes, lets in only invited people and those you made a link for.
  With `false` anybody who finds the address can make an account and add sites of their own.

After a change of `.env`: `docker compose up -d`.

## Signing in without mail

Without `SMTP_HOST` no mail leaves the server, and links are not written to the logs. Make one:

```bash
docker compose exec app php scripts/sign-in-link.php you@example.com
```

It works once, for 15 minutes. A new address gets an account by this.

## Updating

```bash
docker compose exec -T postgres pg_dump -U statio -Fc statio > ../statio-before-update.dump
git pull
docker compose up -d --build
```

The dump goes outside the folder of the code, so that it is never built into the image.

Migrations run at the start, each in a transaction of its own; when one fails, the app does not start
and `docker compose logs app` says why. There is no way back built in: restore the dump and start the
version you had.

Restart the app at least once a year: the tables of the next twelve months are made at the start.

## Backups

Two things, kept apart from each other:

1. The database: the `pg_dump` above. To restore it:

   ```bash
   docker compose stop app
   docker compose exec -T postgres dropdb -U statio --force statio
   docker compose exec -T postgres createdb -U statio statio
   docker compose exec -T postgres pg_restore -U statio -d statio < ../statio-before-update.dump
   docker compose start app
   ```
2. `APP_KEY` from `.env`. It encrypts the second factors and the secrets of the sites; a copy of the
   database without it is not complete.

`data/` holds only the geo databases, which are downloaded again. `logs/` holds logs: a file
over 20 MB starts anew and the one before is kept as `*.log.1`. Without SMTP the texts of mails, leads
included, are in `logs/mail.log`.

Nothing is deleted from the statistics by itself. `pageviews`, `events` and `behavior` have a table for
each month, such as `statio.pageviews_2026_04`: to forget a month, drop its three tables.

## What runs in the background

All of it is inside the app container (`docker/supervisord.conf`):

| Script | What it does | How often |
|--------|--------------|-----------|
| `scripts/geo-resolve.php` | country, region and city of new visits | 5 minutes |
| `scripts/visit-enrich.php` | network, device, source and kind of new visits, see below | 5 minutes, after that |
| `scripts/geo-update-db.sh` | downloads DB-IP City Lite and ASN Lite, about 135 MB, into `data/geo/` | looks daily, downloads monthly |
| `scripts/cleanup.php` | expired links, sessions and counters; the audit log after 2 years | hourly |

A page view never waits for any of them. `docker compose exec app php scripts/geo-resolve.php --status`
says how old the geo database is and how much is resolved; `--all` goes through everything at once.

## What is worked out about a visit

`scripts/visit-enrich.php` fills columns of `statio.sessions` from what is already stored. It never
changes what was recorded and can be run at any time.

| Columns | From | Rule |
|---------|------|------|
| `asn`, `network_name`, `network_type` | truncated address, DB-IP ASN Lite | `core/Domain/Network.php`: `home`, `mobile`, `organization`, `cloud`, `relay` (VPN and privacy relays) or empty |
| `device`, `os`, `browser`, `app` | user agent | `core/Domain/Device.php`; `app` is an in-app browser such as Instagram |
| `source`, `source_session_id` | campaign tag, else referrer, else app | the site's own pages and tags are not a source; a visit with a sale takes the last known source of the same visitor within 30 days |
| `channel`, `origin` | source, `utm_medium`, ad platform | `core/Domain/Channel.php`: `ads`, `search`, `ai`, `social`, `email`, `referral`, `direct`; `unknown` is an order of somebody never seen on the site |
| `visit_label`, `visit_reasons` | all of the above and what was done on the page | `VisitEnricher::labels()`: `person`, `likely`, `unclear` or `automation`; visits of the last two days are looked at again |
| `events.duplicate_of` | `checkout_start` sent by both the browser and the shop's server | reports count the browser's |

`is_bot` is something else: the verdict of the first second, before anything was done on the page.

After a change of a rule, clear the columns it fills and run the script:

```sql
UPDATE statio.sessions SET visit_label = NULL, visit_reasons = NULL;        -- label
UPDATE statio.sessions SET device_parsed = false, visit_label = NULL;       -- device
UPDATE statio.sessions SET network_resolved_at = NULL;                      -- network, then label
UPDATE statio.sessions SET source = NULL, source_session_id = NULL, channel = NULL;  -- source, then channel
```

## Secrets of a site

One `api_secret` per site signs `/api/leads` and `/api/ingest/server` and opens `/api/leads/inbox`.
Rotate it on the page of the site; the old one works for 24 hours more. If it has leaked, rotate at once
and look at what came with it:

```sql
SELECT created_at, event_type, metadata FROM statio.audit_events
 WHERE site_id = 'your-site' AND created_at > now() - interval '7 days' ORDER BY created_at DESC LIMIT 200;
```

## When something is wrong

| What you see | Look at |
|--------------|---------|
| the app restarts again and again | `docker compose logs app`: a failed migration, or `APP_KEY` or `APP_URL` is missing |
| `/healthz` answers 503 | `docker compose ps`: is `postgres` up? |
| no visits | the console of the browser on your site: is `pixel.js` blocked by the Content-Security-Policy or by an ad blocker? |
| visits without a country | `scripts/geo-resolve.php --status`, `logs/geo-update-stderr.log` |
| no mail about leads | `logs/app.log`; `SMTP_LEADS_FROM` and `APP_URL` are needed for them |

## Writing a migration

`migrations/NNN_name.sql`, applied once, in order, and noted in `statio.schema_migrations`. No `BEGIN`
or `COMMIT` in the file: `scripts/migrate.php` wraps it. A migration that has been released is never
changed; the next one corrects it.
