-- 010_lead_external_id.sql
-- External-source idempotency for /api/leads/inbox.
--
-- The site proxy path uses request_id (UUID v4) as the idempotency key.
-- External sources (Tally, Crisp, n8n, Telegram bots) usually have
-- their own primary key for the lead record; we let them push that as
-- external_id and partially index it to reject duplicates without forcing
-- those sources to learn our request_id scheme.
--
-- external_source disambiguates two sources that might happen to use the
-- same string for external_id (e.g. both starting from 1).

SET search_path TO statio, public;

ALTER TABLE statio.leads
    ADD COLUMN IF NOT EXISTS external_id     VARCHAR(255),
    ADD COLUMN IF NOT EXISTS external_source VARCHAR(64);

-- Partial unique index: idempotency scope is (site_id, external_source, external_id),
-- and only enforced when external_id is set. Proxy leads (NULL external_id)
-- continue to use the existing idx_leads_idempotency on (site_id, request_id).
CREATE UNIQUE INDEX IF NOT EXISTS idx_leads_external_idem
    ON statio.leads (site_id, external_source, external_id)
    WHERE external_id IS NOT NULL;

COMMENT ON COLUMN statio.leads.external_id IS
    'Idempotency key supplied by an external source (e.g. a chat platform''s lead_id). UNIQUE per (site_id, external_source). NULL for proxy-based leads.';
COMMENT ON COLUMN statio.leads.external_source IS
    'Origin system identifier (e.g. tally, crisp). Set when lead arrived via /api/leads/inbox; NULL for proxy-based leads.';
