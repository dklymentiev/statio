-- Who asked for a sign-in link, as a truncated network: a stranger's requests are counted apart from the owner's.
ALTER TABLE statio.magic_links ADD COLUMN IF NOT EXISTS ip_bucket inet;

-- Addresses of the people who sign in are truncated like those of visitors.
UPDATE statio.auth_sessions    SET ip = host(network(set_masklen(ip::inet, CASE family(ip::inet) WHEN 4 THEN 24 ELSE 48 END)))::inet WHERE ip IS NOT NULL;
UPDATE statio.auth_pending_2fa SET ip = host(network(set_masklen(ip::inet, CASE family(ip::inet) WHEN 4 THEN 24 ELSE 48 END)))::inet WHERE ip IS NOT NULL;
