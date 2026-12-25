-- ============================================================================
-- 011_encrypt_secrets_at_rest.sql -- AES-GCM envelope columns for at-rest secrets
-- ============================================================================
-- Adds columns for SecretBox-encrypted storage of:
--
--   user_totp.secret_encrypted              -- AES-256-GCM(APP_KEY) envelope
--   sites.api_secret_encrypted              -- envelope for current api_secret
--   sites.api_secret_lookup_hash            -- HMAC(APP_KEY, plaintext) for findByApiSecret
--   sites.api_secret_previous_encrypted     -- envelope for grace-window secret
--   sites.api_secret_previous_lookup_hash   -- lookup hash for grace-window secret
--
-- The plaintext columns (secret_base32, api_secret_hash, api_secret_previous_hash)
-- are kept for now: 011 does NOT drop them. The application code reads
-- encrypted preferring, falls back to plaintext for un-backfilled rows. After
-- backfill_encrypt_secrets.php has run and operations have verified, migration
-- 012 drops the plaintext columns and code drops the fallback path.
--
-- Why the lookup_hash column exists: AES-GCM uses a fresh random nonce per
-- encrypt, so the same plaintext yields different ciphertexts -- you can't
-- look up a row by ciphertext. SiteRepository::findByApiSecret needs to find
-- the site whose secret matches an inbound bearer; we do that by storing
-- HMAC-SHA256(APP_KEY, plaintext) alongside the envelope and indexing it.
-- HMAC is deterministic given the same key, so lookup is a normal indexed
-- equality query. The HMAC also leaks no plaintext under DB-only compromise.
--
-- TOTP doesn't need a lookup_hash -- findByUser already keys on user_id.

ALTER TABLE statio.user_totp
    ADD COLUMN IF NOT EXISTS secret_encrypted text;

ALTER TABLE statio.sites
    ADD COLUMN IF NOT EXISTS api_secret_encrypted             text,
    ADD COLUMN IF NOT EXISTS api_secret_lookup_hash           varchar(64),
    ADD COLUMN IF NOT EXISTS api_secret_previous_encrypted    text,
    ADD COLUMN IF NOT EXISTS api_secret_previous_lookup_hash  varchar(64);

CREATE INDEX IF NOT EXISTS idx_sites_api_secret_lookup_hash
    ON statio.sites (api_secret_lookup_hash)
    WHERE api_secret_lookup_hash IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_sites_api_secret_previous_lookup_hash
    ON statio.sites (api_secret_previous_lookup_hash)
    WHERE api_secret_previous_lookup_hash IS NOT NULL;

COMMENT ON COLUMN statio.user_totp.secret_encrypted IS
    'AES-256-GCM envelope of the TOTP base32 secret. SecretBox helper handles encode/decode. Plaintext secret_base32 column is being phased out (see migration 012).';

COMMENT ON COLUMN statio.sites.api_secret_encrypted IS
    'AES-256-GCM envelope of the per-site api_secret used for inbound HMAC verification. Decrypted on read for hash_hmac comparison; never compared as ciphertext.';

COMMENT ON COLUMN statio.sites.api_secret_lookup_hash IS
    'HMAC-SHA256(APP_KEY, plaintext_api_secret). Deterministic-by-design so findByApiSecret can do an indexed lookup against an inbound bearer. Re-derived on every encrypt/rotate.';
