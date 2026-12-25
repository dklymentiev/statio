-- Migration 019: guest role with an end date
--
-- A guest is an outsider, for example an advertiser, who may look at the summary
-- pages of one site until access_until, that day included (UTC). Which pages a
-- guest gets is decided in code (GuestAccess, SiteRepository), not here.
-- The date is mandatory for guests and forbidden for everyone else, so a guest
-- without an end cannot exist.
--
-- No BEGIN/COMMIT: scripts/migrate.php owns the transaction (see 016).

ALTER TABLE statio.site_members ADD COLUMN access_until date;
ALTER TABLE statio.site_members DROP CONSTRAINT site_members_role_check;
ALTER TABLE statio.site_members ADD CONSTRAINT site_members_role_check
    CHECK (role IN ('owner','admin','viewer','guest'));
ALTER TABLE statio.site_members ADD CONSTRAINT site_members_guest_until_check
    CHECK ((role = 'guest') = (access_until IS NOT NULL));

ALTER TABLE statio.site_invites ADD COLUMN access_until date;
ALTER TABLE statio.site_invites DROP CONSTRAINT site_invites_role_check;
ALTER TABLE statio.site_invites ADD CONSTRAINT site_invites_role_check
    CHECK (role IN ('admin','viewer','guest'));
ALTER TABLE statio.site_invites ADD CONSTRAINT site_invites_guest_until_check
    CHECK ((role = 'guest') = (access_until IS NOT NULL));

COMMENT ON COLUMN statio.site_members.access_until IS
    'Last day (UTC, inclusive) a guest sees the site. NULL for every other role.';
