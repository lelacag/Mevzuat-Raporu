<?php
/** Run: php tools/test_tahlil_group_indicator.php */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("
    CREATE TABLE post_tests (test_id INTEGER, post_id INTEGER, group_post_id INTEGER);
    CREATE TABLE group_posts (id INTEGER, group_id INTEGER);
    CREATE TABLE groups_table (id INTEGER, name TEXT, slug TEXT, is_private INTEGER);
    CREATE TABLE group_members (group_id INTEGER, user_id INTEGER);
    INSERT INTO groups_table VALUES (1, 'Yatırım', 'yatirim', 0), (2, 'Private', 'private', 1);
    INSERT INTO group_posts VALUES (10, 1), (20, 2);
    INSERT INTO post_tests VALUES (19, 903, NULL), (19, NULL, 10),
        (20, 904, NULL), (20, NULL, 20), (21, 905, NULL);
    INSERT INTO group_members VALUES (2, 7);
");
function db_connect() { return $GLOBALS['pdo']; }
require __DIR__ . '/../modules/posts.php';

function check_group_indicator(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    echo "PASS: $label\n";
}

$public = [903 => ['name' => 'Yatırım', 'slug' => 'yatirim']];
check_group_indicator(batch_get_test_groups_for_posts([903, 904, 905], null, false) === $public,
    'Guests see the linked public group only');
$both = $public + [904 => ['name' => 'Private', 'slug' => 'private']];
check_group_indicator(batch_get_test_groups_for_posts([903, 904, 905], 7, false) === $both,
    'Members see their private group');
check_group_indicator(batch_get_test_groups_for_posts([903, 904, 905], 8, true) === $both,
    'Administrators see private groups');
check_group_indicator(batch_get_test_groups_for_posts([], null, false) === [],
    'Empty feeds need no group lookup');
