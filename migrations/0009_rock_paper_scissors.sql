CREATE TABLE IF NOT EXISTS rps_games (
    token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    challenger_id BIGINT UNSIGNED NOT NULL,
    recipient_id BIGINT UNSIGNED NOT NULL,
    challenger_move VARCHAR(8) NOT NULL,
    recipient_move VARCHAR(8) DEFAULT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL,
    completed_at DATETIME DEFAULT NULL,
    KEY idx_rps_challenger (challenger_id, created_at),
    KEY idx_rps_recipient (recipient_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Apply once using the site's PDO connection before opening the test page.
-- Closed test: /tas-kagit-makas. No public navigation links.
-- Previous /rock_paper_scissors_test.php links remain valid.
-- Administrators can start. Members receiving a challenge can respond and invite others.
-- Original HTML/CSS interface; no third-party game code or JavaScript.
-- One pending challenge per pair, in either direction. Moves cannot be changed.
-- Only participants can open a game. The first move is hidden until completion.
-- Declining closes a challenge without revealing either move.
-- No membership points, rewards, polling, or automatic refresh.
-- Verify: php tools/test_rps.php
-- Verify MySQL: php tools/test_rps.php --mysql (connection-local temporary tables).
