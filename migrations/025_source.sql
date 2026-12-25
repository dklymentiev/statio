-- Where a visit came from, in one word, and the visit that brought the buyer.
-- Filled in the background, see VisitEnricher::sources() and ::repeats(). Nothing recorded is changed.
ALTER TABLE statio.sessions
    ADD COLUMN IF NOT EXISTS source            VARCHAR(255),
    ADD COLUMN IF NOT EXISTS source_session_id BIGINT;
ALTER TABLE statio.events
    ADD COLUMN IF NOT EXISTS duplicate_of BIGINT;

CREATE INDEX IF NOT EXISTS idx_sessions_source_queue ON statio.sessions (id) WHERE source IS NULL;

COMMENT ON COLUMN statio.sessions.source_session_id IS 'For a visit with a sale and no source of its own: the last visit of the same visitor, up to 30 days earlier, whose source is known';
COMMENT ON COLUMN statio.events.duplicate_of IS 'The browser reported the same checkout_start: reports count that one';
