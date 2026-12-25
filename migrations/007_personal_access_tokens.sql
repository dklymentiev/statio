-- ============================================================================
-- 007_personal_access_tokens.sql -- API tokens for programmatic access
-- ============================================================================
-- Token format: stk_{prefix8}_{secret32}   (Stripe-style)
--   prefix: first 8 chars, stored plaintext, shown in UI for "ends in ..."
--   secret: remaining 32 chars, NEVER stored; only the hash-with-pepper lives here.
-- On verify, middleware looks the row up by prefix (indexed), then hash_equals
-- the provided secret against token_hash.

CREATE TABLE IF NOT EXISTS statio.personal_access_tokens (
    id           bigserial    PRIMARY KEY,
    user_id      bigint       NOT NULL REFERENCES statio.users(id) ON DELETE CASCADE,
    name         varchar(128) NOT NULL,
    prefix       varchar(16)  NOT NULL,
    token_hash   varchar(64)  NOT NULL,
    last_used_at timestamptz,
    created_at   timestamptz  NOT NULL DEFAULT NOW(),
    revoked_at   timestamptz,
    expires_at   timestamptz
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_pat_prefix
    ON statio.personal_access_tokens (prefix)
    WHERE revoked_at IS NULL;

CREATE INDEX IF NOT EXISTS idx_pat_user
    ON statio.personal_access_tokens (user_id, created_at DESC);

COMMENT ON TABLE statio.personal_access_tokens IS
    'User-issued API tokens. Plaintext secret shown once at creation; only hash + prefix stored after.';
