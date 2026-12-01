<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';

if (!defined('MAIL_ENABLED') || !MAIL_ENABLED) {
    fwrite(STDERR, "Email sending is disabled.\n");
    exit(1);
}

$lock = fopen(sys_get_temp_dir() . '/mevzuat-verification-reminders.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    if (is_resource($lock)) {
        fclose($lock);
    }
    fwrite(STDERR, "Another verification reminder run is in progress.\n");
    exit(1);
}

$sent = 0;
$failed = 0;
$skipped = 0;

try {
    $users = query(
        "SELECT id, username, email, verification_token, verification_token_expiry
         FROM users
         WHERE email_verified = 0
           AND deleted_at IS NULL
           AND (verification_token_expiry IS NULL
                OR verification_token_expiry <= DATE_SUB(NOW(), INTERVAL 13 DAY))
         ORDER BY verification_token_expiry ASC
         LIMIT 50"
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($users as $user) {
        $token = bin2hex(random_bytes(32));
        $expiry = date('Y-m-d H:i:s', strtotime('+24 hours'));
        $token_updated = false;

        try {
            $updated = query(
                "UPDATE users
                 SET verification_token = ?, verification_token_expiry = ?
                 WHERE id = ? AND email_verified = 0 AND deleted_at IS NULL
                   AND verification_token <=> ? AND verification_token_expiry <=> ?
                   AND (verification_token_expiry IS NULL
                        OR verification_token_expiry <= DATE_SUB(NOW(), INTERVAL 13 DAY))",
                [$token, $expiry, $user['id'], $user['verification_token'], $user['verification_token_expiry']]
            );
            if ($updated->rowCount() !== 1) {
                $skipped++;
                continue;
            }
            $token_updated = true;

            if (!send_verification_email($user['email'], $user['username'], $token)) {
                query(
                    'UPDATE users SET verification_token = ?, verification_token_expiry = ?
                     WHERE id = ? AND email_verified = 0
                       AND verification_token = ? AND verification_token_expiry = ?',
                    [$user['verification_token'], $user['verification_token_expiry'], $user['id'], $token, $expiry]
                );
                $token_updated = false;
                error_log('[VERIFICATION_REMINDER] Email send failed for user_id=' . (int)$user['id']);
                $failed++;
                continue;
            }

            $token_updated = false;
            $sent++;
        } catch (Throwable $e) {
            if ($token_updated) {
                try {
                    query(
                        'UPDATE users SET verification_token = ?, verification_token_expiry = ?
                         WHERE id = ? AND email_verified = 0
                           AND verification_token = ? AND verification_token_expiry = ?',
                        [$user['verification_token'], $user['verification_token_expiry'], $user['id'], $token, $expiry]
                    );
                } catch (Throwable $restore_error) {
                    error_log('[VERIFICATION_REMINDER] Could not restore token for user_id=' . (int)$user['id'] . ': ' . $restore_error->getMessage());
                }
            }
            error_log('[VERIFICATION_REMINDER] Failed for user_id=' . (int)$user['id'] . ': ' . $e->getMessage());
            $failed++;
        }
    }
} catch (Throwable $e) {
    error_log('[VERIFICATION_REMINDER] Job failed: ' . $e->getMessage());
    flock($lock, LOCK_UN);
    fclose($lock);
    fwrite(STDERR, "Verification reminder run failed.\n");
    exit(1);
}

flock($lock, LOCK_UN);
fclose($lock);

printf("Verification reminders sent: %d; failed: %d; skipped: %d\n", $sent, $failed, $skipped);
exit($failed > 0 ? 1 : 0);
