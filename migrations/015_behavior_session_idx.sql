-- Migration 015: index behavior(session_id) for batch fetches
-- Dashboard recentPageviews used to fire one LATERAL subquery per row to
-- pull the most-recent behavior snapshot. New implementation batches all
-- session_ids into a single DISTINCT ON (session_id) query; without this
-- index that query falls back to a sequential scan across all monthly
-- behavior partitions.

BEGIN;

CREATE INDEX IF NOT EXISTS idx_behavior_session
    ON statio.behavior (session_id, "timestamp" DESC);

COMMIT;
