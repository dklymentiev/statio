-- Migration 029: how each user set up the admin
--
-- Which cards are on, their order, rows per table, the last site and period. One set for all sites.
-- No BEGIN/COMMIT: scripts/migrate.php owns the transaction.

ALTER TABLE statio.users ADD COLUMN IF NOT EXISTS settings JSONB NOT NULL DEFAULT '{}';
