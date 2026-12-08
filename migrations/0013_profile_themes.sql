-- Apply once before deploying the profile theme selector.
ALTER TABLE users NOWAIT
    ADD COLUMN IF NOT EXISTS profile_theme VARCHAR(24) NOT NULL DEFAULT 'default',
    ALGORITHM=INSTANT,
    LOCK=NONE;

-- Preserve the existing admin pilot while other profiles keep the default.
UPDATE users
SET profile_theme = 'monochrome'
WHERE username = 'edmin' AND role = 'admin' AND deleted_at IS NULL;
