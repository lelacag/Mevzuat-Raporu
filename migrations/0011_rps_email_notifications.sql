ALTER TABLE users NOWAIT
    ADD COLUMN IF NOT EXISTS notify_on_games TINYINT(1) NOT NULL DEFAULT 1,
    ALGORITHM=INSTANT,
    LOCK=NONE;

CREATE TABLE IF NOT EXISTS rps_game_email_queue (
    user_id BIGINT UNSIGNED NOT NULL,
    target_url VARCHAR(512) NOT NULL,
    from_user_id BIGINT UNSIGNED NOT NULL,
    message TEXT NOT NULL,
    available_at DATETIME NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, target_url),
    KEY idx_rps_game_email_due (available_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Game invitations and responses use the existing email transport.
-- notify_on_games defaults ON and independently controls game emails.
-- notify_by_email continues to control other notification categories, not game emails.
-- Unregistered addresses may receive explicit invitations; registered users' opt-outs apply.
-- Email delivery never rolls back a successfully committed game or site notification.
-- Delivery is attempted after play; failed deliveries retry after 10 minutes, up to 3 attempts.
-- Optional cron retry worker: * * * * * php /srv/www/mevzuatraporu/tools/send_rps_emails.php
