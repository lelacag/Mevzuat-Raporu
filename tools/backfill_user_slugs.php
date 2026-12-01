<?php
/**
 * Run only after reviewing the deployment plan and backing up the database:
 * php tools/backfill_user_slugs.php --apply
 *
 * Existing slugs are never changed. Accounts whose generated slug collides
 * receive a unique suffix, so their profile URL may change.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (($argv[1] ?? '') !== '--apply' || count($argv) !== 2) {
    fwrite(STDERR, "Usage: php tools/backfill_user_slugs.php --apply\n");
    exit(1);
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../modules/user_slug_backfill.php';

try {
    verify_user_slug_backfill_schema($pdo);
    $result = backfill_user_slugs($pdo, 'generate_username_slug');
    echo "Assigned {$result['assigned']} slugs; resolved {$result['collisions']} collisions.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Slug backfill failed: ' . $e->getMessage() . "\n");
    exit(1);
}
