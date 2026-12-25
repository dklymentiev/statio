-- One row of behaviour per page load, updated each time the person leaves the tab.
-- engaged_time_ms has been in the table since 001 and is filled from now on.
ALTER TABLE statio.behavior
    ADD COLUMN IF NOT EXISTS page_key         VARCHAR(64),
    ADD COLUMN IF NOT EXISTS touches          INTEGER,
    ADD COLUMN IF NOT EXISTS synthetic_events INTEGER,
    ADD COLUMN IF NOT EXISTS load_ms          INTEGER;

COMMENT ON COLUMN statio.behavior.engaged_time_ms  IS 'Time with the tab in view and no more than 30 seconds since the last action';
COMMENT ON COLUMN statio.behavior.synthetic_events IS 'Clicks, keys, touches and mouse moves made by a script, not by a hand (isTrusted = false)';
