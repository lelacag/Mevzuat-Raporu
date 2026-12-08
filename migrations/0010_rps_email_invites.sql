CREATE TABLE IF NOT EXISTS rps_email_invites (
    token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    challenger_id BIGINT UNSIGNED NOT NULL,
    email VARCHAR(254) NOT NULL,
    challenger_move VARCHAR(8) NOT NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    sent_at DATETIME DEFAULT NULL,
    KEY idx_rps_email_sender (challenger_id, email, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Closed test only. Email invitations expire after 14 days.
-- Recipients must sign in with a verified account matching the invited email.
-- With migration 0012, recipients can lock a guest move first; registration unlocks the result.
-- Acceptance creates a normal rps_games row with the same token; no membership rewards.
-- Failed email delivery keeps the locked move and permits retrying the same form.
-- Apply once with the site's PDO connection; verify with tools/test_rps.php [--mysql].
