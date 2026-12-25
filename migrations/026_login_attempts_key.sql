-- Sign-in attempts are limited per network and per person ("u:<id>"), and an INET column refuses the
-- second: with two-factor sign-in on, entering the code ended in a server error.
ALTER TABLE statio.login_attempts ALTER COLUMN ip_bucket TYPE VARCHAR(64) USING host(ip_bucket);
