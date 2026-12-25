-- Migration 020: columns that no migration ever created
--
-- The code relied on login_attempts and three sessions columns that only databases older than this
-- migration have, so a clean install could not sign anyone in, accept an invite or record a pageview.
-- Where they exist, this migration changes nothing.
--
-- No BEGIN/COMMIT: scripts/migrate.php owns the transaction.

CREATE TABLE IF NOT EXISTS statio.login_attempts (
    ip_bucket  INET        NOT NULL,
    minute_key TIMESTAMPTZ NOT NULL,
    requests   INTEGER     NOT NULL DEFAULT 0,
    PRIMARY KEY (ip_bucket, minute_key)
);

ALTER TABLE statio.sessions
    ADD COLUMN IF NOT EXISTS ad_platform  VARCHAR(32),
    ADD COLUMN IF NOT EXISTS ad_network   VARCHAR(16),
    ADD COLUMN IF NOT EXISTS ad_placement VARCHAR(255);
