-- Network and device of a visit. Filled in the background by scripts/visit-enrich.php,
-- for past visits too. The network belongs to the shortened address, not to a person.
ALTER TABLE statio.sessions
    ADD COLUMN IF NOT EXISTS asn                 BIGINT,
    ADD COLUMN IF NOT EXISTS network_name        VARCHAR(128),
    ADD COLUMN IF NOT EXISTS network_type        VARCHAR(12),
    ADD COLUMN IF NOT EXISTS network_resolved_at TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS device              VARCHAR(8),
    ADD COLUMN IF NOT EXISTS os                  VARCHAR(16),
    ADD COLUMN IF NOT EXISTS browser             VARCHAR(16),
    ADD COLUMN IF NOT EXISTS app                 VARCHAR(16),
    ADD COLUMN IF NOT EXISTS device_parsed       BOOLEAN NOT NULL DEFAULT false;

COMMENT ON COLUMN statio.sessions.network_type IS 'mobile, home, organization, cloud, relay; NULL is not known. See core/Domain/Network.php';
COMMENT ON COLUMN statio.sessions.app IS 'The app whose built-in browser opened the page, such as Facebook or Instagram';

-- The queues of the background job. Empty most of the time.
CREATE INDEX IF NOT EXISTS idx_sessions_network_queue ON statio.sessions (ip_truncated) WHERE network_resolved_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_sessions_device_queue  ON statio.sessions (id) WHERE NOT device_parsed;
