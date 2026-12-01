<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/functions.php';

if (!mention_resolution_enabled()) {
    exit;
}

try {
    $lock = query("SELECT GET_LOCK(CONCAT(LEFT(DATABASE(), 40), ':mention-delivery'), 0)")->fetchColumn();
    if ($lock === null || $lock === false) {
        throw new RuntimeException('Could not acquire the mention delivery lock');
    }
    if ((int)$lock === 0) {
        exit;
    }
    $delivered = deliver_pending_mentions(db_connect());
    if ($delivered > 0) {
        echo "Processed $delivered pending mention deliveries.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, '[MENTION_DELIVERY] Worker failed: ' . $e->getMessage() . "\n");
    exit(1);
}
