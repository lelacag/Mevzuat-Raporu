<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../modules/user_slug_backfill.php';

$mysqlDsn = getenv('SLUG_TEST_MYSQL_DSN');
$pdo = new PDO($mysqlDsn ?: 'sqlite::memory:', $mysqlDsn ? 'root' : null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
if ($mysqlDsn) {
    $pdo->exec('CREATE TEMPORARY TABLE users (id INTEGER PRIMARY KEY, username VARCHAR(255), slug VARCHAR(255)) ENGINE=InnoDB');
    try {
        verify_user_slug_backfill_schema($pdo);
        throw new RuntimeException('Expected an index validation failure');
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(), 'unique index')) {
            throw $e;
        }
    }
    $pdo->exec('DROP TEMPORARY TABLE users');
    $pdo->exec('CREATE TEMPORARY TABLE users (id INTEGER PRIMARY KEY, username VARCHAR(255), slug VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin UNIQUE) ENGINE=InnoDB');
    try {
        verify_user_slug_backfill_schema($pdo);
        throw new RuntimeException('Expected a collation validation failure');
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(), 'case-insensitive')) {
            throw $e;
        }
    }
    $pdo->exec('DROP TEMPORARY TABLE users');
    $pdo->exec('CREATE TEMPORARY TABLE users (id INTEGER PRIMARY KEY, username VARCHAR(255), slug VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci UNIQUE) ENGINE=InnoDB');
    verify_user_slug_backfill_schema($pdo);
} else {
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, slug TEXT COLLATE NOCASE UNIQUE)');
}
$pdo->exec("INSERT INTO users VALUES
    (1, 'Existing', 'same-name'),
    (2, 'Same Name', NULL),
    (3, 'Same Name', NULL),
    (4, 'Long', NULL)");
$generate = fn($name) => $name === 'Long' ? str_repeat('a', 260) : 'SAME-NAME';
$result = backfill_user_slugs($pdo, $generate);
$slugs = $pdo->query('SELECT slug FROM users ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
if ($result['assigned'] !== 3 || $slugs[0] !== 'same-name'
    || $slugs[1] !== 'SAME-NAME-2' || $slugs[2] !== 'SAME-NAME-3'
    || strlen($slugs[3]) !== 255) {
    throw new RuntimeException('Backfill must preserve existing slugs and resolve collisions');
}
if (backfill_user_slugs($pdo, $generate)['assigned'] !== 0) {
    throw new RuntimeException('Backfill must be repeatable');
}

$pdo->exec("INSERT INTO users VALUES (5, 'New', NULL), (6, 'Broken', NULL)");
try {
    backfill_user_slugs($pdo, function ($name) {
        if ($name === 'Broken') {
            throw new RuntimeException('Fixture failure');
        }
        return 'new';
    });
    throw new RuntimeException('Expected backfill to fail');
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'Fixture failure') {
        throw $e;
    }
}
if ($pdo->query('SELECT slug FROM users WHERE id = 5')->fetchColumn() !== null) {
    throw new RuntimeException('A failed backfill must roll back');
}
echo "PASS: collision-safe and transactional user slug backfill\n";
