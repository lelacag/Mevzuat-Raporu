CREATE TABLE IF NOT EXISTS event_likes (
    event_id INT NOT NULL,
    user_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (event_id, user_id),
    KEY idx_event_likes_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;