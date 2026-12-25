-- Statio 003 — Behavior signals: aggregate metrics only (no raw coordinates).
-- Adds columns for scroll/mouse/click/keyboard aggregates; drops click_x/y
-- which were never populated and violate privacy-first principle.

SET search_path TO statio, public;

-- Add new aggregate columns
ALTER TABLE behavior ADD COLUMN IF NOT EXISTS scroll_direction_changes integer;
ALTER TABLE behavior ADD COLUMN IF NOT EXISTS mouse_distance_px integer;
ALTER TABLE behavior ADD COLUMN IF NOT EXISTS mouse_direction_changes integer;
ALTER TABLE behavior ADD COLUMN IF NOT EXISTS mouse_straight_line_ratio smallint;
ALTER TABLE behavior ADD COLUMN IF NOT EXISTS clicks integer;
ALTER TABLE behavior ADD COLUMN IF NOT EXISTS keystrokes integer;
ALTER TABLE behavior ADD COLUMN IF NOT EXISTS time_to_first_move_ms integer;
ALTER TABLE behavior ADD COLUMN IF NOT EXISTS time_to_first_click_ms integer;
ALTER TABLE behavior ADD COLUMN IF NOT EXISTS time_to_first_scroll_ms integer;
ALTER TABLE behavior ADD COLUMN IF NOT EXISTS time_on_page_ms integer;

-- Rename old column for clarity
ALTER TABLE behavior RENAME COLUMN scroll_depth_pct TO scroll_depth;

-- Drop coordinate columns (never populated; privacy risk)
ALTER TABLE behavior DROP COLUMN IF EXISTS click_x;
ALTER TABLE behavior DROP COLUMN IF EXISTS click_y;
