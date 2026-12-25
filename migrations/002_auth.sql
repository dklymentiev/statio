-- Statio 002 — auth tables (magic-link + session cookies)
-- Designed to coexist with existing `users` and `sites` from 001.

SET search_path TO statio, public;

-- Short-lived tokens emailed to users to confirm identity.
CREATE TABLE IF NOT EXISTS magic_links (
    token       VARCHAR(64)  PRIMARY KEY,
    email       VARCHAR(255) NOT NULL,
    expires_at  TIMESTAMPTZ  NOT NULL,
    used_at     TIMESTAMPTZ,
    created_at  TIMESTAMPTZ  DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_magic_links_email ON magic_links(email);

-- Authenticated browser sessions (cookie-bound).
CREATE TABLE IF NOT EXISTS auth_sessions (
    token       VARCHAR(64)  PRIMARY KEY,
    user_id     BIGINT       NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    expires_at  TIMESTAMPTZ  NOT NULL,
    created_at  TIMESTAMPTZ  DEFAULT NOW(),
    user_agent  TEXT,
    ip          INET
);
CREATE INDEX IF NOT EXISTS idx_auth_sessions_user ON auth_sessions(user_id);
CREATE INDEX IF NOT EXISTS idx_auth_sessions_expires ON auth_sessions(expires_at);
