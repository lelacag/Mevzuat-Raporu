CREATE TABLE IF NOT EXISTS community_card_settings (
    group_id INT NOT NULL PRIMARY KEY,
    card_type VARCHAR(16) NOT NULL,
    enabled TINYINT NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_cards (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    group_id INT NOT NULL,
    user_id INT NOT NULL,
    card_type VARCHAR(16) NOT NULL,
    title VARCHAR(200) NOT NULL,
    details TEXT NOT NULL,
    image_mime VARCHAR(32) DEFAULT NULL,
    image_data MEDIUMBLOB DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_community_cards_group (group_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_card_ratings (
    card_id INT NOT NULL,
    user_id INT NOT NULL,
    score TINYINT NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (card_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_card_posts (
    post_id INT NOT NULL PRIMARY KEY,
    card_id INT NOT NULL,
    is_review TINYINT NOT NULL DEFAULT 0,
    spoiler TINYINT NOT NULL DEFAULT 0,
    KEY idx_community_card_posts_card (card_id, post_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
