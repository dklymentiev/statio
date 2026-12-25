-- ============================================================================
-- 009_pat_site_scope_and_scopes.sql -- per-site scoping + permission scopes
-- ============================================================================
-- Adds optional per-site scoping and a scopes array to personal access tokens.
-- Lets a super-admin issue a token on behalf of a user that is restricted to
-- ONE site and a specific subset of permissions (e.g. read-only stats for an
-- MCP agent).
--
-- Existing tokens get site_id=NULL (sees all sites the user has access to)
-- and the full default scopes set (back-compat with pre-0.9.0 behavior).

SET search_path TO statio, public;

ALTER TABLE statio.personal_access_tokens
    ADD COLUMN IF NOT EXISTS site_id varchar(64)
        REFERENCES statio.sites(id) ON DELETE CASCADE,
    ADD COLUMN IF NOT EXISTS scopes  text[] NOT NULL
        DEFAULT ARRAY['read:stats','read:events','write:settings']::text[];

CREATE INDEX IF NOT EXISTS idx_pat_site
    ON statio.personal_access_tokens (site_id)
    WHERE site_id IS NOT NULL;

COMMENT ON COLUMN statio.personal_access_tokens.site_id IS
    'Optional site scope. NULL = token inherits user''s site access via owner_id / site_members. Set = token may ONLY query that one site.';

COMMENT ON COLUMN statio.personal_access_tokens.scopes IS
    'Permission scopes granted to this token. Known values: read:stats, read:events, read:keywords, write:settings, write:invites. Default = full read+write for back-compat.';
