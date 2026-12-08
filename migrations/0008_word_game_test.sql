CREATE TABLE IF NOT EXISTS word_game_test_accounts (
    user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    points INT UNSIGNED NOT NULL DEFAULT 0,
    referrer_id BIGINT UNSIGNED DEFAULT NULL,
    first_completed TINYINT UNSIGNED NOT NULL DEFAULT 0,
    bonus_day DATE DEFAULT NULL,
    bonus_count TINYINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS word_game_test_games (
    user_id BIGINT UNSIGNED NOT NULL,
    play_day DATE NOT NULL,
    words_json TEXT NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 0,
    finished TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, play_day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS word_game_test_invites (
    token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    inviter_id BIGINT UNSIGNED NOT NULL,
    recipient_id BIGINT UNSIGNED DEFAULT NULL,
    play_day DATE NOT NULL,
    KEY idx_word_game_test_inviter (inviter_id, play_day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Closed beta only: /word_game_test.php. No public routes or membership rewards.
-- Apply once with the site's PDO connection before opening the test page.
-- Verify: php tools/test_word_game.php (isolated SQLite)
-- Verify MySQL: php tools/test_word_game.php --mysql (connection-local temporary tables)
-- Admins can start; other signed-in users must explicitly accept a test invitation.
-- Invitations expire at midnight Europe/Istanbul. Scores remain in these tables only.
-- The original curated vocabulary in modules/word_game_test.php is test-only;
-- review a licensed, comprehensive dictionary before a public launch.
