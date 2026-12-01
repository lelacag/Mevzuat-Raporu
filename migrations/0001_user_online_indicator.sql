-- Apply before deploying the avatar indicator preference.
ALTER TABLE users NOWAIT
    ADD COLUMN IF NOT EXISTS show_online_indicator TINYINT(1) NOT NULL DEFAULT 1,
    ALGORITHM=INSTANT,
    LOCK=NONE;
