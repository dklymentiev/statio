-- ============================================================================
-- 012_drop_plaintext_secrets.sql -- finalise the at-rest encryption migration
-- ============================================================================
-- Drops the legacy plaintext columns that 011 + backfill_encrypt_secrets.php
-- have rendered redundant. Apply ONLY after:
--
--   * 011 has been applied
--   * scripts/backfill_encrypt_secrets.php has been run (verify with
--     `SELECT id, api_secret_encrypted IS NOT NULL FROM statio.sites
--      WHERE api_secret_hash <> ''`)
--   * the application binary has been rebuilt with the post-012 code that
--     no longer references these columns (writes nor reads).
--
-- Rolling back: restore columns from the pre-011 schema and rerun a reverse
-- backfill that decrypts secret_encrypted back into the plaintext column.
-- This is destructive in the forward direction; have a DB snapshot first.

ALTER TABLE statio.user_totp
    DROP COLUMN IF EXISTS secret_base32;

ALTER TABLE statio.sites
    DROP COLUMN IF EXISTS api_secret_hash,
    DROP COLUMN IF EXISTS api_secret_previous_hash;
