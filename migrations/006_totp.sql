-- ============================================================================
-- 006_totp.sql -- TOTP second factor (RFC 6238)
-- ============================================================================
-- Three tables:
--
--   user_totp             one row per enrolled user (secret + enrolled_at)
--   user_recovery_codes   10 single-use backup codes per enrollment
--   auth_pending_2fa      short-lived partial sessions between magic-link
--                         verify and successful TOTP challenge
--
-- The magic-link flow still issues a token, but for TOTP-enrolled users that
-- token goes into auth_pending_2fa (5-minute TTL) instead of auth_sessions.
-- Only /auth/2fa accepts a pending token; everything else redirects there.
-- On successful challenge the row is consumed and a real auth_sessions row
-- is created.

CREATE TABLE IF NOT EXISTS statio.user_totp (
    user_id        bigint      PRIMARY KEY REFERENCES statio.users(id) ON DELETE CASCADE,
    secret_base32  varchar(64) NOT NULL,
    enrolled_at    timestamptz NOT NULL DEFAULT NOW(),
    last_used_counter  bigint  NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS statio.user_recovery_codes (
    id          bigserial    PRIMARY KEY,
    user_id     bigint       NOT NULL REFERENCES statio.users(id) ON DELETE CASCADE,
    code_hash   varchar(64)  NOT NULL,
    used_at     timestamptz,
    created_at  timestamptz  NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_recovery_user
    ON statio.user_recovery_codes (user_id);

CREATE TABLE IF NOT EXISTS statio.auth_pending_2fa (
    token        varchar(64) PRIMARY KEY,
    user_id      bigint      NOT NULL REFERENCES statio.users(id) ON DELETE CASCADE,
    user_agent   text,
    ip           inet,
    created_at   timestamptz NOT NULL DEFAULT NOW(),
    expires_at   timestamptz NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_pending_2fa_expires
    ON statio.auth_pending_2fa (expires_at);

COMMENT ON TABLE statio.user_totp IS
    'Per-user TOTP secret (RFC 6238). last_used_counter prevents code replay within the ±1 window.';
COMMENT ON TABLE statio.user_recovery_codes IS
    'Single-use backup codes (10 per enrollment). SHA-256 hashed, used_at set on redemption.';
COMMENT ON TABLE statio.auth_pending_2fa IS
    'Partial auth state between magic-link verify and TOTP challenge. 5-min TTL.';
