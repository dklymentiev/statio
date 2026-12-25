-- Migration 014: outbound_click host extraction
-- Backfills metadata.host from metadata.href on existing outbound_click events
-- so events_by_keyword and top-destinations breakdowns can group by host
-- without re-parsing URLs at query time.
--
-- Forward fix lives in widget/pixel.js (sends host directly from v0.15.0+).

BEGIN;

-- Backfill: extract host from href on every outbound_click that doesn't yet
-- carry a host field. Idempotent -- safe to re-run.
UPDATE statio.events
   SET metadata = jsonb_set(
                    metadata,
                    '{host}',
                    to_jsonb(regexp_replace(metadata->>'href', '^https?://([^/]+).*', '\1'))
                  )
 WHERE event_type = 'outbound_click'
   AND metadata ? 'href'
   AND NOT (metadata ? 'host')
   AND metadata->>'href' ~* '^https?://[^/]+';

-- Index for fast group-by host on outbound_click event filter.
-- Partial index keeps the cost minimal (only ~hundreds of rows per partition
-- typically).
CREATE INDEX IF NOT EXISTS events_outbound_host_idx
    ON statio.events ((metadata->>'host'))
    WHERE event_type = 'outbound_click';

COMMIT;
