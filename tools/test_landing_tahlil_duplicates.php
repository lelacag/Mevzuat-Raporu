<?php
/** Run: php tools/test_landing_tahlil_duplicates.php */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->sqliteCreateFunction('UTC_TIMESTAMP', fn() => '2026-01-01 00:00:00');
$pdo->exec("
    CREATE TABLE users (id INTEGER, username TEXT, is_premium INTEGER, deleted_at TEXT, is_approved INTEGER, role TEXT);
    CREATE TABLE groups_table (id INTEGER, name TEXT, slug TEXT, is_private INTEGER);
    CREATE TABLE group_posts (id INTEGER, group_id INTEGER, user_id INTEGER, content TEXT, created_at TEXT, updated_at TEXT, scheduled_at TEXT, deleted_at TEXT, image_id INTEGER);
    CREATE TABLE posts (id INTEGER, user_id INTEGER, parent_id INTEGER, deleted_at TEXT, scheduled_at TEXT);
    CREATE TABLE post_tests (test_id INTEGER, post_id INTEGER, group_post_id INTEGER);
    CREATE TABLE user_images (id INTEGER, filename TEXT, publish_date TEXT, tags TEXT, user_id INTEGER, deleted_at TEXT);
    CREATE TABLE group_post_likes (post_id INTEGER, user_id INTEGER);
    CREATE TABLE group_post_comments (post_id INTEGER);
    INSERT INTO users VALUES (1, 'author', 0, NULL, 1, 'member'), (2, 'unapproved', 0, NULL, 0, 'member');
    INSERT INTO groups_table VALUES (1, 'Public', 'public', 0);
    INSERT INTO group_posts VALUES
        (1, 1, 1, 'duplicate', '2025-01-01', NULL, NULL, NULL, NULL),
        (2, 1, 1, 'deleted profile post', '2025-01-01', NULL, NULL, NULL, NULL),
        (3, 1, 1, 'scheduled profile post', '2025-01-01', NULL, NULL, NULL, NULL),
        (4, 1, 1, 'unapproved profile post', '2025-01-01', NULL, NULL, NULL, NULL),
        (5, 1, 1, 'standalone', '2025-01-01', NULL, NULL, NULL, NULL),
        (6, 1, 1, 'different test', '2025-01-01', NULL, NULL, NULL, NULL);
    INSERT INTO posts VALUES
        (101, 1, NULL, NULL, NULL),
        (102, 1, NULL, '2025-01-01', NULL),
        (103, 1, NULL, NULL, '2027-01-01'),
        (104, 2, NULL, NULL, NULL),
        (106, 1, NULL, NULL, NULL);
    INSERT INTO post_tests VALUES
        (19, NULL, 1), (19, 101, NULL),
        (20, NULL, 2), (20, 102, NULL),
        (21, NULL, 3), (21, 103, NULL),
        (22, NULL, 4), (22, 104, NULL),
        (23, NULL, 5), (24, NULL, 6), (25, 106, NULL);
");

function query($sql, $params = []) {
    $stmt = $GLOBALS['pdo']->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}
require __DIR__ . '/../modules/posts.php';

$ids = array_map('intval', array_column(get_public_group_posts_for_landing(15), 'id'));
sort($ids);
if ($ids !== [2, 3, 4, 5, 6]) {
    throw new RuntimeException('Unexpected landing group posts: ' . json_encode($ids));
}
echo "PASS: only a tahlil with a visible matching profile post is excluded\n";
