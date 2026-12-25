-- Statio 001 — initial schema
-- Privacy-first: no fingerprint storage, visitor identity via client-supplied UUID only.
-- Multi-tenant: users own sites; site_members allow shared access (agencies).

CREATE SCHEMA IF NOT EXISTS statio;
SET search_path TO statio, public;

-- ---------------------------------------------------------------------------
-- Users (multi-tenant foundation)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
    id             BIGSERIAL PRIMARY KEY,
    email          VARCHAR(255) NOT NULL UNIQUE,
    plan_tier      VARCHAR(32)  DEFAULT 'free',
    email_verified_at TIMESTAMPTZ,
    created_at     TIMESTAMPTZ  DEFAULT NOW()
);

-- ---------------------------------------------------------------------------
-- Sites
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS sites (
    id                       VARCHAR(32) PRIMARY KEY,     -- internal slug
    guid                     VARCHAR(64) NOT NULL UNIQUE, -- public tracker id
    domain                   VARCHAR(255) NOT NULL,
    name                     VARCHAR(128),
    owner_id                 BIGINT REFERENCES users(id) ON DELETE SET NULL,
    track_events             BOOLEAN DEFAULT TRUE,
    track_behavior           BOOLEAN DEFAULT FALSE,
    session_timeout_minutes  INTEGER DEFAULT 30,
    created_at               TIMESTAMPTZ DEFAULT NOW(),
    updated_at               TIMESTAMPTZ DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_sites_owner ON sites(owner_id);

-- ---------------------------------------------------------------------------
-- Site members (agency / team access)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS site_members (
    site_id     VARCHAR(32) NOT NULL REFERENCES sites(id)  ON DELETE CASCADE,
    user_id     BIGINT      NOT NULL REFERENCES users(id)  ON DELETE CASCADE,
    role        VARCHAR(16) NOT NULL CHECK (role IN ('owner','admin','viewer')),
    created_at  TIMESTAMPTZ DEFAULT NOW(),
    PRIMARY KEY (site_id, user_id)
);

-- ---------------------------------------------------------------------------
-- Visitors — NO fingerprint, identity is a client-supplied UUID (localStorage).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS visitors (
    id                BIGSERIAL PRIMARY KEY,
    site_id           VARCHAR(32) NOT NULL REFERENCES sites(id) ON DELETE CASCADE,
    visitor_token     VARCHAR(64) NOT NULL,    -- random UUID from client's localStorage
    first_seen_at     TIMESTAMPTZ DEFAULT NOW(),
    last_seen_at      TIMESTAMPTZ DEFAULT NOW(),
    total_sessions    INTEGER DEFAULT 0,
    total_pageviews   INTEGER DEFAULT 0,
    UNIQUE (site_id, visitor_token)
);

-- ---------------------------------------------------------------------------
-- Sessions — analytics sessions (not auth sessions; those are statio.auth_sessions).
-- IP is truncated to /24 when PRIVACY_TRUNCATE_IP=true.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS sessions (
    id                  BIGSERIAL PRIMARY KEY,
    session_token       VARCHAR(64) NOT NULL,   -- random UUID from client
    visitor_id          BIGINT REFERENCES visitors(id) ON DELETE CASCADE,
    site_id             VARCHAR(32) NOT NULL REFERENCES sites(id) ON DELETE CASCADE,
    started_at          TIMESTAMPTZ DEFAULT NOW(),
    ended_at            TIMESTAMPTZ,
    last_activity_at    TIMESTAMPTZ DEFAULT NOW(),
    duration_seconds    INTEGER DEFAULT 0,
    landing_page        TEXT,
    referrer            TEXT,
    referrer_domain     VARCHAR(255),
    utm_source          VARCHAR(128),
    utm_medium          VARCHAR(128),
    utm_campaign        VARCHAR(255),
    utm_term            VARCHAR(255),
    utm_content         VARCHAR(255),
    ip_truncated        INET,                   -- /24 bucket
    ip_country          VARCHAR(2),
    user_agent          TEXT,
    bot_score           SMALLINT DEFAULT 0,
    is_bot              BOOLEAN  DEFAULT FALSE,
    bot_signals         JSONB,                  -- for debugging, not identity
    created_at          TIMESTAMPTZ DEFAULT NOW(),
    UNIQUE (site_id, session_token)
);
CREATE INDEX IF NOT EXISTS idx_sessions_site_time  ON sessions(site_id, started_at DESC);
CREATE INDEX IF NOT EXISTS idx_sessions_visitor    ON sessions(visitor_id);
CREATE INDEX IF NOT EXISTS idx_sessions_referer    ON sessions(referrer_domain);

-- ---------------------------------------------------------------------------
-- Pageviews — partitioned by month.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS pageviews (
    id               BIGSERIAL,
    session_id       BIGINT NOT NULL,
    site_id          VARCHAR(32) NOT NULL,
    url              TEXT NOT NULL,
    url_path         VARCHAR(512),
    url_query        TEXT,
    title            TEXT,
    time_on_page_ms  INTEGER,
    is_bounce        BOOLEAN DEFAULT TRUE,
    timestamp        TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    PRIMARY KEY (id, timestamp)
) PARTITION BY RANGE (timestamp);

CREATE INDEX IF NOT EXISTS idx_pageviews_site_time ON pageviews(site_id, timestamp DESC);
CREATE INDEX IF NOT EXISTS idx_pageviews_session   ON pageviews(session_id);

CREATE TABLE IF NOT EXISTS pageviews_2026_04 PARTITION OF pageviews
    FOR VALUES FROM ('2026-04-01') TO ('2026-05-01');
CREATE TABLE IF NOT EXISTS pageviews_2026_05 PARTITION OF pageviews
    FOR VALUES FROM ('2026-05-01') TO ('2026-06-01');

-- ---------------------------------------------------------------------------
-- Events — partitioned by month. Arbitrary user-defined events.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS events (
    id                BIGSERIAL,
    session_id        BIGINT NOT NULL,
    pageview_id       BIGINT,
    site_id           VARCHAR(32) NOT NULL,
    event_type        VARCHAR(64) NOT NULL,
    event_category    VARCHAR(64),
    event_action      VARCHAR(128),
    event_label       VARCHAR(255),
    event_value       NUMERIC,
    metadata          JSONB,
    timestamp         TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    PRIMARY KEY (id, timestamp)
) PARTITION BY RANGE (timestamp);

CREATE INDEX IF NOT EXISTS idx_events_site_type    ON events(site_id, event_type, timestamp DESC);
CREATE INDEX IF NOT EXISTS idx_events_session      ON events(session_id);

CREATE TABLE IF NOT EXISTS events_2026_04 PARTITION OF events
    FOR VALUES FROM ('2026-04-01') TO ('2026-05-01');
CREATE TABLE IF NOT EXISTS events_2026_05 PARTITION OF events
    FOR VALUES FROM ('2026-05-01') TO ('2026-06-01');

-- ---------------------------------------------------------------------------
-- Behavior signals — scroll / engaged time / click heatmap. Opt-in per-site.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS behavior (
    id                BIGSERIAL,
    session_id        BIGINT NOT NULL,
    pageview_id       BIGINT,
    site_id           VARCHAR(32) NOT NULL,
    scroll_depth_pct  SMALLINT,
    engaged_time_ms   INTEGER,
    click_x           INTEGER,
    click_y           INTEGER,
    viewport_width    INTEGER,
    viewport_height   INTEGER,
    timestamp         TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    PRIMARY KEY (id, timestamp)
) PARTITION BY RANGE (timestamp);

CREATE INDEX IF NOT EXISTS idx_behavior_site_time  ON behavior(site_id, timestamp DESC);
CREATE INDEX IF NOT EXISTS idx_behavior_pageview   ON behavior(pageview_id);

CREATE TABLE IF NOT EXISTS behavior_2026_04 PARTITION OF behavior
    FOR VALUES FROM ('2026-04-01') TO ('2026-05-01');
CREATE TABLE IF NOT EXISTS behavior_2026_05 PARTITION OF behavior
    FOR VALUES FROM ('2026-05-01') TO ('2026-06-01');

-- ---------------------------------------------------------------------------
-- Rate limiter state (tiny, per-IP, per-minute counters).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS rate_limits (
    ip_bucket   INET NOT NULL,
    minute_key  TIMESTAMPTZ NOT NULL,
    requests    INTEGER DEFAULT 0,
    PRIMARY KEY (ip_bucket, minute_key)
);
