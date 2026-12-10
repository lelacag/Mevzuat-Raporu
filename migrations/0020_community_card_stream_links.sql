CREATE TABLE IF NOT EXISTS community_card_stream_links (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    card_id INT NOT NULL,
    provider VARCHAR(100) NOT NULL,
    url VARCHAR(2048) NOT NULL,
    KEY idx_community_card_stream_links_card (card_id),
    CONSTRAINT fk_community_card_stream_links_card
        FOREIGN KEY (card_id) REFERENCES community_cards (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
