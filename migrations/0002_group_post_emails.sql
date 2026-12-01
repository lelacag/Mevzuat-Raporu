ALTER TABLE users NOWAIT
    ADD COLUMN IF NOT EXISTS notify_on_group_post TINYINT(1) NOT NULL DEFAULT 0,
    ALGORITHM=INSTANT,
    LOCK=NONE;

CREATE TABLE IF NOT EXISTS group_post_email_queue (
    post_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    available_at DATETIME NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (post_id, user_id),
    KEY idx_group_post_email_due (available_at, post_id, user_id)
) ENGINE=InnoDB;
