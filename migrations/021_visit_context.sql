-- Language, time zone and screen size of a visit. The pixel has always sent them; they were
-- dropped. The past cannot be restored. Values are checked by core/Domain/VisitContext.php.
ALTER TABLE statio.sessions
    ADD COLUMN IF NOT EXISTS language     VARCHAR(16),
    ADD COLUMN IF NOT EXISTS timezone     VARCHAR(64),
    ADD COLUMN IF NOT EXISTS screen_class VARCHAR(8);

COMMENT ON COLUMN statio.sessions.screen_class IS
    'small under 768 px wide, medium under 1280, large under 1920, wide above. Exact pixels are not kept: they would help to build a fingerprint.';
