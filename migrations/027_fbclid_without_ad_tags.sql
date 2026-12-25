-- Facebook puts fbclid on every outgoing link, so visits without the advertiser's own tags were
-- stored as Meta Ads by mistake. Same rule as UtmParser::taggedAsAd(). The old values stay
-- in backup_027_fbclid; to undo:
--   UPDATE statio.sessions s SET utm_medium = b.utm_medium, ad_platform = b.ad_platform
--     FROM statio.backup_027_fbclid b WHERE b.id = s.id;
CREATE TABLE statio.backup_027_fbclid AS
SELECT id, utm_medium, ad_platform, now() AS created_at
  FROM statio.sessions
 WHERE click_id_type = 'fbclid' AND ad_platform = 'meta_ads'
   AND landing_page !~ '[?&]utm_platform=[^&#]'
   AND NOT CASE WHEN landing_page ~ '[?&]utm_medium=[^&#]' THEN utm_medium ~* 'paid|cpc|cpm|ppc|\yads?\y'
                ELSE landing_page ~ '[?&]utm_campaign=[^&#]' END;
ALTER TABLE statio.backup_027_fbclid ADD PRIMARY KEY (id);

UPDATE statio.sessions s
   SET ad_platform = NULL,
       utm_medium  = CASE WHEN s.landing_page ~ '[?&]utm_medium=[^&#]' THEN s.utm_medium ELSE 'social' END
  FROM statio.backup_027_fbclid b
 WHERE b.id = s.id;
