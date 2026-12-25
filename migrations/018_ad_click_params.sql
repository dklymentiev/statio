-- Migration 018: the three ad parameters that arrive and are thrown away
--
-- Ad URLs carry more than the schema has room for, for example:
--
--   /landing?utm_source=google&utm_medium=cpc&utm_campaign=summer
--     &utm_term=best%20garden%20chairs&utm_content=123456789
--     &matchtype=b&network=g&device=m&...&gclid=EXAMPLE
--
-- `network` has a column since the ad_platform work. `matchtype` and `device` do
-- not, so both are parsed by nobody and survive only inside landing_page, where
-- answering "did phrase match convert better than broad" means a regex over a text
-- column. `creative` -- the ad id -- is not in the URL at all yet, because the
-- tracking template does not ask for it; the column is added in the same breath so
-- that the day the template gains {creative} the value lands somewhere instead of
-- being discovered missing a month later.
--
-- WHY COLUMNS RATHER THAN A JSONB BAG. ad_network and ad_placement already set the
-- shape, these three are the same kind of fact, and they are what a report groups
-- and filters by. A bag would make every such query reach into JSON for something
-- that is neither optional nor open-ended.
--
-- VALUES ARE STORED RAW. Google sends single letters (matchtype e/p/b, device
-- m/c/t) and other platforms send their own words. Normalising here would mean
-- inventing a vocabulary and then translating other people's into it, in the
-- ingest path, where being wrong is silent and permanent. The display layer can
-- map letters to words; the row keeps what arrived.
--
-- The backfill repairs matchtype and device from landing_page for every session
-- that still carries them, same trick as 017 and bounded the same way. creative
-- has nothing to repair: it was never in a URL.
--
-- No BEGIN/COMMIT: scripts/migrate.php owns the transaction (see 016).

ALTER TABLE statio.sessions
    ADD COLUMN IF NOT EXISTS ad_matchtype VARCHAR(16),
    ADD COLUMN IF NOT EXISTS ad_device    VARCHAR(16),
    ADD COLUMN IF NOT EXISTS ad_creative  VARCHAR(64);

COMMENT ON COLUMN statio.sessions.ad_matchtype IS
    'How the query matched the keyword, exactly as the platform sent it (Google: e/p/b). Raw, never normalized: the vocabulary is the platform''s, not ours.';
COMMENT ON COLUMN statio.sessions.ad_device IS
    'Device class from the ad platform (Google: m mobile, c computer, t tablet). Raw.';
COMMENT ON COLUMN statio.sessions.ad_creative IS
    'The individual ad''s id, from {creative} or an equivalent macro. Empty until the tracking template asks for it; this is the level below ad group, and the only way to say WHICH AD produced a customer.';

UPDATE statio.sessions SET
    ad_matchtype = coalesce(ad_matchtype, left(substring(landing_page from '[?&]matchtype=([^&#]+)'), 16)),
    ad_device    = coalesce(ad_device,    left(substring(landing_page from '[?&]device=([^&#]+)'), 16))
WHERE (ad_matchtype IS NULL OR ad_device IS NULL)
  AND landing_page ~ '[?&](matchtype|device)=';
