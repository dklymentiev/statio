-- Migration 016: city and region alongside the country we never filled
--
-- `sessions.ip_country` has existed since 001 and the dashboards select it in
-- four places, but nothing has ever written it. Resolution is being added as a periodic job rather than an
-- ingest-path lookup, so the schema needs somewhere to record that a row has
-- already been looked at -- otherwise every address that does not resolve gets
-- re-queued on every run and the queue never drains.
--
-- `geo_resolved_at` is that marker, and it is deliberately separate from the
-- three value columns: "we tried and found nothing" and "we have not tried yet"
-- are different states, and only the second one is work.
--
-- The partial index carries the job's exact query (unresolved rows, newest
-- first). It stays small because it only indexes the backlog, and once the
-- backfill drains it holds roughly one day of sessions.
--
-- Additive and idempotent: three nullable columns with no default, which in
-- PostgreSQL is a catalog-only change, no table rewrite, no scan.
--
-- No BEGIN/COMMIT here on purpose. scripts/migrate.php already wraps each file
-- in a transaction and records it in schema_migrations inside that same
-- transaction; a COMMIT in the file closes the runner's transaction early, and
-- the runner's own commit then dies with "There is no active transaction".
-- Migrations 014 and 015 do carry BEGIN/COMMIT and have been tripping this on
-- every fresh install; they are left alone because they are applied everywhere.

ALTER TABLE statio.sessions
    ADD COLUMN IF NOT EXISTS ip_region       VARCHAR(128),
    ADD COLUMN IF NOT EXISTS ip_city         VARCHAR(128),
    ADD COLUMN IF NOT EXISTS geo_resolved_at TIMESTAMPTZ;

COMMENT ON COLUMN statio.sessions.ip_region IS
    'Subdivision name from the geo database (US state, oblast, prefecture). Resolved from ip_truncated, never from a full address.';
COMMENT ON COLUMN statio.sessions.ip_city IS
    'City name from the geo database. Resolved from ip_truncated (/24 for v4, /48 for v6), so it is the network''s city, not the visitor''s.';
COMMENT ON COLUMN statio.sessions.geo_resolved_at IS
    'When the geo job last looked at this row. NULL means never looked; a value with all three geo columns NULL means looked and not found.';

CREATE INDEX IF NOT EXISTS idx_sessions_geo_pending
    ON statio.sessions (started_at DESC)
    WHERE geo_resolved_at IS NULL;
