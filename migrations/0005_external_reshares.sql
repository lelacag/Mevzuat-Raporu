ALTER TABLE posts
    ADD COLUMN reshare_source_type VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    ADD COLUMN reshare_source_id INT DEFAULT NULL,
    ADD KEY idx_posts_reshare_source (reshare_source_type, reshare_source_id, deleted_at);
