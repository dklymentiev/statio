-- 004_invites_team.sql
-- Multi-tenant invite/team system with security hardening

-- Track user provenance so invite-created accounts are distinguishable
-- from self-signed-up and admin-provisioned ones. Audit-log uses this.
ALTER TABLE statio.users
    ADD COLUMN IF NOT EXISTS created_via varchar(16) NOT NULL DEFAULT 'signup';

ALTER TABLE statio.users
    DROP CONSTRAINT IF EXISTS users_created_via_check;
ALTER TABLE statio.users
    ADD CONSTRAINT users_created_via_check
        CHECK (created_via IN ('signup','invite','admin'));

-- Pending/accepted/revoked invitations per site. Plaintext token never
-- touches this table — only SHA-256 hash, mirroring MagicLinkRepository.
CREATE TABLE IF NOT EXISTS statio.site_invites (
    id           bigserial PRIMARY KEY,
    site_id      varchar(32)  NOT NULL REFERENCES statio.sites(id) ON DELETE CASCADE,
    email        varchar(255) NOT NULL,
    email_lower  varchar(255) GENERATED ALWAYS AS (lower(email)) STORED,
    role         varchar(16)  NOT NULL CHECK (role IN ('admin','viewer')),
    invited_by   bigint       NOT NULL REFERENCES statio.users(id) ON DELETE CASCADE,
    token_hash   varchar(64)  NOT NULL,
    created_at   timestamptz  DEFAULT NOW(),
    expires_at   timestamptz  NOT NULL,
    accepted_at  timestamptz,
    accepted_by  bigint REFERENCES statio.users(id) ON DELETE SET NULL,
    revoked_at   timestamptz,
    revoked_by   bigint REFERENCES statio.users(id) ON DELETE SET NULL
);

-- Only one ACTIVE invite per (site, email). Prevents double-pending.
-- Accepted and revoked rows ignore the constraint so history can be preserved.
CREATE UNIQUE INDEX IF NOT EXISTS site_invites_active_uniq
    ON statio.site_invites (site_id, email_lower)
    WHERE accepted_at IS NULL AND revoked_at IS NULL;

CREATE INDEX IF NOT EXISTS idx_site_invites_token_hash
    ON statio.site_invites (token_hash);

CREATE INDEX IF NOT EXISTS idx_site_invites_expires_active
    ON statio.site_invites (expires_at)
    WHERE accepted_at IS NULL AND revoked_at IS NULL;

-- Instance-wide rate bucket for invites to unknown (not-yet-registered)
-- emails. Caps how many brand-new user accounts the invite flow can create
-- in a 24h window — limits a compromised webmaster's spam reach.
CREATE TABLE IF NOT EXISTS statio.invite_rate_day (
    day_key               date PRIMARY KEY,
    unknown_email_invites integer NOT NULL DEFAULT 0
);

-- Recipient-initiated block list. A one-click unsubscribe URL in every
-- invite email lets the recipient block future invites from a specific
-- inviter without needing to log in or even have a Statio account.
CREATE TABLE IF NOT EXISTS statio.invite_blocks (
    email_lower        varchar(255) NOT NULL,
    blocked_inviter_id bigint       NOT NULL REFERENCES statio.users(id) ON DELETE CASCADE,
    created_at         timestamptz  DEFAULT NOW(),
    PRIMARY KEY (email_lower, blocked_inviter_id)
);

-- Structured audit log. Super-admin read-only, 2-year retention.
CREATE TABLE IF NOT EXISTS statio.audit_events (
    id          bigserial PRIMARY KEY,
    actor_id    bigint REFERENCES statio.users(id) ON DELETE SET NULL,
    action      varchar(64) NOT NULL,
    target_type varchar(32),
    target_id   varchar(64),
    metadata    jsonb,
    ip_bucket   inet,
    created_at  timestamptz DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_audit_created
    ON statio.audit_events (created_at DESC);
CREATE INDEX IF NOT EXISTS idx_audit_actor
    ON statio.audit_events (actor_id, created_at DESC);

COMMENT ON TABLE statio.site_invites IS
    'Per-site team invitations. SHA-256 hashed tokens only; plaintext in URL/email.';
COMMENT ON TABLE statio.invite_rate_day IS
    'Instance-wide cap on invites to unknown emails per UTC day (anti-spam).';
COMMENT ON TABLE statio.invite_blocks IS
    'Recipient-initiated block list, honored by InviteService::send.';
COMMENT ON TABLE statio.audit_events IS
    'Security-relevant events: invite sent/accepted/revoked, member role changed, impersonate, etc.';
