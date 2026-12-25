-- 013_checkout_endpoint.sql
-- Browser-public checkout endpoint (POST /api/checkout) for Shopify Custom
-- Pixel and similar JS sandboxes that cannot run the full pixel.js SDK.
--
-- Trust model: public site_guid (same as /api/collect, /api/event). No HMAC,
-- because the JS sandbox cannot keep a secret. Blast radius is bounded by:
--   1. per-IP rate limit (existing statio.rate_limits + RATE_BLOCK)
--   2. per-site daily event cap (existing statio.ingest_counters)
--   3. per-site hourly revenue cap (existing statio.ingest_counters)
--   4. per-(site, order_id, event_type) idempotency  <-- this table
--   5. per-request value ceiling enforced server-side
--
-- Idempotency table separate from statio.events because events is partitioned
-- on timestamp -- a UNIQUE on (site_id, metadata->>'order_id') would have to
-- include timestamp in the key, defeating dedup. Small standalone table with
-- PK on (site_id, order_id, event_type) gives O(1) dedup with no partition
-- gymnastics.

CREATE TABLE IF NOT EXISTS statio.checkout_orders (
    site_id        varchar(32)  NOT NULL REFERENCES statio.sites(id) ON DELETE CASCADE,
    order_id       varchar(128) NOT NULL,
    event_type     varchar(32)  NOT NULL,    -- 'purchase' | 'checkout_start'
    event_id       bigint       NOT NULL,    -- soft ref to statio.events.id
    value_cents    bigint,
    currency       varchar(3),
    items          integer,
    visitor_token  varchar(64),
    created_at     timestamptz  NOT NULL DEFAULT NOW(),
    PRIMARY KEY (site_id, order_id, event_type)
);

CREATE INDEX IF NOT EXISTS idx_checkout_orders_site_created
    ON statio.checkout_orders (site_id, created_at DESC);
