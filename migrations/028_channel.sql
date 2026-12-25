-- The channel of a visit and the name of its origin, worked out from source, utm_medium and
-- ad_platform by Domain\Channel. Filled in the background, see VisitEnricher::channels().
ALTER TABLE statio.sessions
    ADD COLUMN IF NOT EXISTS channel VARCHAR(10),
    ADD COLUMN IF NOT EXISTS origin  VARCHAR(255);

CREATE INDEX IF NOT EXISTS idx_sessions_channel_queue ON statio.sessions (id) WHERE channel IS NULL;
CREATE INDEX IF NOT EXISTS idx_sessions_brought ON statio.sessions (source_session_id) WHERE source_session_id IS NOT NULL;

COMMENT ON COLUMN statio.sessions.channel IS 'ads, search, ai, social, email, referral, direct, or unknown: an order whose buyer was never seen on the site';
