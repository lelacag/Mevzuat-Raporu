-- Reshare ("yeniden paylaş") support.
-- A reshare is a row in `posts` pointing at the original via `reshare_of`:
--   * plain reshare: content = '' and reshare_of set
--   * quote reshare: content <> '' and reshare_of set
-- Feeds pick reshares up automatically because they are ordinary top-level posts.

ALTER TABLE posts
    ADD COLUMN reshare_of BIGINT(20) UNSIGNED DEFAULT NULL AFTER parent_id,
    ADD KEY idx_posts_reshare_of (reshare_of),
    ADD CONSTRAINT fk_posts_reshare_of FOREIGN KEY (reshare_of)
        REFERENCES posts (id) ON DELETE SET NULL;

-- Notify the original author when their post is reshared.
ALTER TABLE notifications
    MODIFY type ENUM('like','reply','follow','account_approved','report','suspended','unsuspended','mention','system','comment','group','reshare') NOT NULL;
