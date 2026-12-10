-- Existing cards remain published and approved. Future submissions await review.
ALTER TABLE community_cards
    ADD COLUMN moderation_status VARCHAR(16) NOT NULL DEFAULT 'approved',
    ADD COLUMN moderation_reason VARCHAR(500) NOT NULL DEFAULT '',
    ADD COLUMN reviewed_by INT DEFAULT NULL,
    ADD COLUMN reviewed_at DATETIME(6) DEFAULT NULL,
    ADD COLUMN revision INT UNSIGNED NOT NULL DEFAULT 1,
    ADD KEY idx_community_cards_moderation (moderation_status, id);

ALTER TABLE community_cards ALTER COLUMN moderation_status SET DEFAULT 'pending';

CREATE TABLE IF NOT EXISTS community_card_audit_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    card_id INT NOT NULL,
    actor_id INT NOT NULL,
    action VARCHAR(16) NOT NULL,
    before_data TEXT NOT NULL,
    after_data TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_community_card_audit (card_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
