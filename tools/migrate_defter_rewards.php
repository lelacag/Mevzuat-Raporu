<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (($argv[1] ?? '') !== '--apply') {
    fwrite(STDERR, "Usage: php tools/migrate_defter_rewards.php --apply\nAdds optional Defter rewards; no gifts or coupons are created automatically.\n");
    exit(1);
}
require_once __DIR__ . '/../includes/db.php';
try {
    $sql = file_get_contents(__DIR__ . '/../migrations/0023_defter_rewards.sql');
    if ($sql === false) throw new RuntimeException('Cannot read Defter reward migration.');
    foreach (explode(';', $sql) as $statement) {
        if (trim($statement) !== '') $pdo->exec($statement);
    }
    echo "PASS: Defter reward schema ready. Configure rewards and coupon stock in Defter administration.\n";
} catch (Throwable $e) {
    error_log('Defter reward migration: ' . $e->getMessage());
    fwrite(STDERR, "Defter reward migration failed. Check the PHP error log; rerun after resolving the error.\n");
    exit(1);
}
