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
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../modules/rock_paper_scissors.php';
try {
    $lock = query("SELECT GET_LOCK(CONCAT(LEFT(DATABASE(), 40), ':rps-email'), 0)")->fetchColumn();
    if ($lock === null || $lock === false) {
        throw new RuntimeException('Could not acquire the database worker lock.');
    }
    if ((int)$lock === 0) {
        exit;
    }
    $stats = rps_deliver_game_emails(db_connect());
    if (array_sum($stats) > 0) {
        printf("Game emails sent: %d; failed: %d; skipped: %d\n", $stats['sent'], $stats['failed'], $stats['skipped']);
    }
    exit($stats['failed'] > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, '[RPS_EMAIL] Worker failed: ' . $e->getMessage() . "\n");
    exit(1);
}
