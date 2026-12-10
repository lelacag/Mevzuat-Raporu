-- Apply after 0018_community_cards.sql. Existing activity is deliberately not backfilled.
CREATE TABLE IF NOT EXISTS defters (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(200) NOT NULL,
    description TEXT NOT NULL,
    card_type VARCHAR(16) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'draft',
    archived_at DATETIME(6) DEFAULT NULL,
    archived_review_id INT DEFAULT NULL,
    created_by INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS defter_cards (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    defter_id INT NOT NULL,
    card_id INT NOT NULL,
    position INT NOT NULL DEFAULT 0,
    activated_at DATETIME(6) DEFAULT NULL,
    review_after_id INT NOT NULL DEFAULT 0,
    UNIQUE KEY uq_defter_card (defter_id, card_id),
    KEY idx_defter_card (card_id),
    FOREIGN KEY (defter_id) REFERENCES defters(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- One piece of rating evidence per assignment; repeated rating saves cannot duplicate it.
-- Removing a rating deletes this evidence, including evidence in archived Defters.
CREATE TABLE IF NOT EXISTS defter_card_ratings (
    assignment_id INT NOT NULL,
    user_id INT NOT NULL,
    rated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (assignment_id, user_id),
    KEY idx_defter_rating_user (user_id),
    FOREIGN KEY (assignment_id) REFERENCES defter_cards(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS defter_revocations (
    assignment_id INT NOT NULL,
    user_id INT NOT NULL,
    reason VARCHAR(500) NOT NULL,
    revoked_by INT NOT NULL,
    revoked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (assignment_id, user_id),
    FOREIGN KEY (assignment_id) REFERENCES defter_cards(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS defter_audit_logs (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    admin_id INT NOT NULL,
    action VARCHAR(32) NOT NULL,
    target VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
