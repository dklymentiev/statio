-- Who a visit was: person, automation or unclear, and why. Worked out in the background from
-- everything known about the visit, see VisitEnricher::labels(). is_bot stays as it is: it is the
-- verdict of the first second, before anything was done on the page.
ALTER TABLE statio.sessions
    ADD COLUMN IF NOT EXISTS visit_label   VARCHAR(10),
    ADD COLUMN IF NOT EXISTS visit_reasons TEXT[];

CREATE INDEX IF NOT EXISTS idx_sessions_label_queue ON statio.sessions (id) WHERE visit_label IS NULL;
