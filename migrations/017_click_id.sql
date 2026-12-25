-- Migration 017: keep the click id itself, not only what it implies
--
-- `UtmParser` has recognised gclid, gbraid, wbraid, msclkid, fbclid, ttclid,
-- twclid and li_fat_id since the click-id map was added: it reads one, infers
-- source/medium/ad_platform from it, and then THROWS THE VALUE AWAY. So a
-- session knows it came from Google Ads and which keyword, and cannot say which
-- click it was. Two things need that value, and neither is served by the
-- inference:
--
--   1. The ad level. utm_content carries the ad group, so today attribution stops at the group.
--      The click id is what identifies the individual click, and through the
--      platform's own reporting, the individual ad.
--   2. Offline conversion import. Every ad platform accepts conversions keyed by
--      its click id -- that is the only way to report a purchase that happened
--      days later, through a payment webhook, with no browser in sight. Without
--      the value stored, that road is closed.
--
-- The value was never actually lost, which is why this migration can repair the
-- past: `landing_page` holds the whole arrival URL, query string included. The
-- backfill below reads it back out. It is the reason this migration is not
-- purely a catalog change, and it is bounded: the UPDATE touches only the rows
-- that carry a click id.
--
-- WHY A TYPE COLUMN RATHER THAN ONE COLUMN PER PLATFORM. Eight platforms today
-- and the list grows with the ad market; a column each turns every new network
-- into a migration and leaves seven NULLs on every row. One value plus the name
-- of the parameter it came from keeps the schema still and keeps the export job
-- honest: it has to say which platform it is talking to anyway.
--
-- FIRST TOUCH, like the utm columns. SessionRepository patches NULL columns on
-- a later pageview within the same session but never overwrites a value, so a
-- visitor who arrives on an ad and then navigates keeps the click that paid for
-- them.
--
-- The partial index carries the export job's query: rows that have a click id,
-- newest first. It stays small because it indexes only paid arrivals.
--
-- No BEGIN/COMMIT: scripts/migrate.php wraps each file in its own transaction
-- and a COMMIT here would close it early (see the note in 016).

ALTER TABLE statio.sessions
    ADD COLUMN IF NOT EXISTS click_id      VARCHAR(512),
    ADD COLUMN IF NOT EXISTS click_id_type VARCHAR(16);

COMMENT ON COLUMN statio.sessions.click_id IS
    'The ad platform''s own click identifier, exactly as it arrived in the URL. First touch: never overwritten once set. Needed to report a conversion back to the platform and to reach the individual ad.';
COMMENT ON COLUMN statio.sessions.click_id_type IS
    'Which parameter click_id came from: gclid, gbraid, wbraid, msclkid, fbclid, ttclid, twclid, li_fat_id. Names the platform the value can be reported to.';

CREATE INDEX IF NOT EXISTS idx_sessions_click_id
    ON statio.sessions (site_id, started_at DESC)
    WHERE click_id IS NOT NULL;

-- Repair the past from landing_page. Priority matches UtmParser's map order, so
-- a URL carrying both gclid and gbraid resolves the same way here and there.
-- Idempotent: only rows that have no click_id yet are touched.
UPDATE statio.sessions SET
    click_id_type = CASE
        WHEN landing_page ~ '[?&]gclid='     THEN 'gclid'
        WHEN landing_page ~ '[?&]gbraid='    THEN 'gbraid'
        WHEN landing_page ~ '[?&]wbraid='    THEN 'wbraid'
        WHEN landing_page ~ '[?&]msclkid='   THEN 'msclkid'
        WHEN landing_page ~ '[?&]fbclid='    THEN 'fbclid'
        WHEN landing_page ~ '[?&]ttclid='    THEN 'ttclid'
        WHEN landing_page ~ '[?&]twclid='    THEN 'twclid'
        WHEN landing_page ~ '[?&]li_fat_id=' THEN 'li_fat_id'
    END,
    click_id = LEFT(CASE
        WHEN landing_page ~ '[?&]gclid='     THEN substring(landing_page from '[?&]gclid=([^&#]+)')
        WHEN landing_page ~ '[?&]gbraid='    THEN substring(landing_page from '[?&]gbraid=([^&#]+)')
        WHEN landing_page ~ '[?&]wbraid='    THEN substring(landing_page from '[?&]wbraid=([^&#]+)')
        WHEN landing_page ~ '[?&]msclkid='   THEN substring(landing_page from '[?&]msclkid=([^&#]+)')
        WHEN landing_page ~ '[?&]fbclid='    THEN substring(landing_page from '[?&]fbclid=([^&#]+)')
        WHEN landing_page ~ '[?&]ttclid='    THEN substring(landing_page from '[?&]ttclid=([^&#]+)')
        WHEN landing_page ~ '[?&]twclid='    THEN substring(landing_page from '[?&]twclid=([^&#]+)')
        WHEN landing_page ~ '[?&]li_fat_id=' THEN substring(landing_page from '[?&]li_fat_id=([^&#]+)')
    END, 512)
WHERE click_id IS NULL
  AND landing_page ~ '[?&](gclid|gbraid|wbraid|msclkid|fbclid|ttclid|twclid|li_fat_id)=';
