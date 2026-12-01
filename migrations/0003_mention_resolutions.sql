CREATE TABLE IF NOT EXISTS mention_resolutions (
    content_type VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    content_id BIGINT UNSIGNED NOT NULL,
    content_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (content_type, content_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS mention_resolution_targets (
    content_type VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    content_id BIGINT UNSIGNED NOT NULL,
    byte_offset INT UNSIGNED NOT NULL,
    byte_length INT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (content_type, content_id, byte_offset),
    CONSTRAINT fk_mention_resolution_target
        FOREIGN KEY (content_type, content_id)
        REFERENCES mention_resolutions (content_type, content_id)
        ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS mention_delivery_queue (
    content_type VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    content_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (content_type, content_id),
    CONSTRAINT fk_mention_delivery_resolution
        FOREIGN KEY (content_type, content_id)
        REFERENCES mention_resolutions (content_type, content_id)
        ON DELETE CASCADE
) ENGINE=InnoDB;
