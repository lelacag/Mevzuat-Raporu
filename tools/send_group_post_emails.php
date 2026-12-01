<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/config.php';

if (!defined('MAIL_ENABLED') || !MAIL_ENABLED) {
    exit;
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../modules/url_helpers.php';
require_once __DIR__ . '/../modules/groups.php';
require_once __DIR__ . '/../modules/email.php';
require_once __DIR__ . '/../modules/group_post_emails.php';

try {
    $lock = query("SELECT GET_LOCK(CONCAT(LEFT(DATABASE(), 40), ':group-post-email'), 0)")->fetchColumn();
    if ($lock === null || $lock === false) {
        throw new RuntimeException('Could not acquire the database worker lock.');
    }
    if ((int)$lock === 0) {
        exit;
    }
    // The connection releases the lock when this CLI process exits.
    $stats = deliver_group_post_emails();
    if (array_sum($stats) > 0) {
        printf("Group post emails sent: %d; failed: %d; skipped: %d\n", $stats['sent'], $stats['failed'], $stats['skipped']);
    }
    exit($stats['failed'] > 0 ? 1 : 0);
} catch (Exception $e) {
    fwrite(STDERR, "[GROUP_POST_EMAIL] Worker failed: " . $e->getMessage() . "\n");
    exit(1);
}
