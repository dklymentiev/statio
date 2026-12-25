-- 005_server_ingest.sql
-- Platform-agnostic server-to-server ingest endpoint.

-- ----- sites ---------------------------------------------------------------
-- Per-site HMAC credential for POST /api/ingest/server. Hash is
-- HMAC-SHA256(plaintext) with a key made from APP_KEY, which lives in
-- .env only -- changing it invalidates every api_secret at once. Rotating per-site secret is the normal path and writes the
-- old hash to `_previous_hash` for 24h so in-prod webhooks keep working
-- while the customer rolls out the new credential.

ALTER TABLE statio.sites
    ADD COLUMN IF NOT EXISTS api_secret_hash               varchar(64),
    ADD COLUMN IF NOT EXISTS api_secret_version            integer NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS api_secret_rotated_at         timestamptz,
    ADD COLUMN IF NOT EXISTS api_secret_previous_hash      varchar(64),
    ADD COLUMN IF NOT EXISTS api_secret_previous_expires_at timestamptz,

    -- Amplification caps. If a customer's secret leaks, these are the
    -- blast-radius limits. Defaults cover ~5x median SaaS analytics
    -- traffic; customers on paid tiers override.
    ADD COLUMN IF NOT EXISTS daily_event_cap       integer NOT NULL DEFAULT 10000,
    ADD COLUMN IF NOT EXISTS hourly_revenue_cap_cents bigint NOT NULL DEFAULT 1000000;

-- ----- events: session_id nullable -----------------------------------------
-- Server-ingest events (webhooks from Shopify/Stripe/etc) may not have a
-- matching browser session — they're standalone revenue records. Before
-- this change, session_id was NOT NULL because all events came from the
-- browser pixel which always has a session_token.
ALTER TABLE statio.events ALTER COLUMN session_id DROP NOT NULL;
COMMENT ON COLUMN statio.events.session_id IS
    'NULL for server-ingest events without a bridge match (not linked to a browser session).';

-- ----- replay cache --------------------------------------------------------
-- Keyed on (site_id, sha256 of the raw request body). TTL = 2 x timestamp
-- window (so 20 min given a +/- 10 min accept window). Primary key blocks
-- duplicate rows cheaply; a periodic cleanup job prunes expired rows.

CREATE TABLE IF NOT EXISTS statio.ingest_replay_cache (
    site_id     varchar(32) NOT NULL REFERENCES statio.sites(id) ON DELETE CASCADE,
    body_sha256 varchar(64) NOT NULL,
    created_at  timestamptz NOT NULL DEFAULT NOW(),
    expires_at  timestamptz NOT NULL,
    PRIMARY KEY (site_id, body_sha256)
);
CREATE INDEX IF NOT EXISTS idx_ingest_replay_expires
    ON statio.ingest_replay_cache (expires_at);

-- ----- caps counter --------------------------------------------------------
-- Per-site event + revenue counters, bucketed by UTC day or hour. The
-- service upserts on each accept; bucket_key strings use a fixed format
-- so the service can read/write with a single query per bucket.
--
-- `day:YYYY-MM-DD`  -- for daily_event_cap check
-- `hour:YYYY-MM-DDTHH` -- for hourly_revenue_cap check

CREATE TABLE IF NOT EXISTS statio.ingest_counters (
    site_id       varchar(32) NOT NULL REFERENCES statio.sites(id) ON DELETE CASCADE,
    bucket_key    varchar(40) NOT NULL,
    events_count  integer  NOT NULL DEFAULT 0,
    revenue_cents bigint   NOT NULL DEFAULT 0,
    updated_at    timestamptz NOT NULL DEFAULT NOW(),
    PRIMARY KEY (site_id, bucket_key)
);
CREATE INDEX IF NOT EXISTS idx_ingest_counters_updated
    ON statio.ingest_counters (updated_at);

COMMENT ON TABLE statio.ingest_replay_cache IS
    'Request-body dedup for /api/ingest/server. Keyed (site, sha256(body)), TTL 2x timestamp window.';
COMMENT ON TABLE statio.ingest_counters IS
    'Per-site day/hour buckets of ingest events + revenue, used for blast-radius caps.';
COMMENT ON COLUMN statio.sites.api_secret_hash IS
    'HMAC-SHA256(plaintext) with a key made from APP_KEY.';
COMMENT ON COLUMN statio.sites.api_secret_previous_hash IS
    'Previous secret hash kept 24h after rotate so in-prod webhooks can roll over without downtime.';
