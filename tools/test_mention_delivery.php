<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$dsn = getenv('MENTION_TEST_MYSQL_DSN');
$pdo = new PDO($dsn ?: 'sqlite::memory:', $dsn ? 'root' : null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!$dsn) $pdo->sqliteCreateFunction('UTC_TIMESTAMP', fn() => '2026-01-01 00:00:00');
$schema = "CREATE TABLE mention_resolutions (content_type VARCHAR(32), content_id INTEGER, content_sha256 TEXT, PRIMARY KEY (content_type, content_id));
    CREATE TABLE mention_resolution_targets (content_type VARCHAR(32), content_id INTEGER, byte_offset INTEGER, byte_length INTEGER, user_id INTEGER, PRIMARY KEY (content_type, content_id, byte_offset));
    CREATE TABLE mention_delivery_queue (content_type VARCHAR(32), content_id INTEGER, PRIMARY KEY (content_type, content_id));
    CREATE TABLE users (id INTEGER PRIMARY KEY, deleted_at TEXT);
    CREATE TABLE posts (id INTEGER PRIMARY KEY, content TEXT, user_id INTEGER, deleted_at TEXT, approved INTEGER, review_status TEXT, scheduled_at TEXT);
    CREATE TABLE groups_table (id INTEGER PRIMARY KEY, slug TEXT, is_private INTEGER);
    CREATE TABLE group_posts (id INTEGER PRIMARY KEY, content TEXT, user_id INTEGER, deleted_at TEXT, group_id INTEGER, scheduled_at TEXT);
    CREATE TABLE group_post_comments (id INTEGER PRIMARY KEY, post_id INTEGER, content TEXT, user_id INTEGER, deleted_at TEXT);
    CREATE TABLE notifications (user_id INTEGER, post_id INTEGER, target_url TEXT);
    INSERT INTO users VALUES (8, NULL);
    INSERT INTO posts VALUES (1, '@user', 8, NULL, 1, NULL, '2999-01-01'), (2, '@user', 8, NULL, 1, 'pending', NULL), (3, '@user', 8, NULL, 1, NULL, NULL);
    INSERT INTO groups_table VALUES (7, 'private', 1);
    INSERT INTO group_posts VALUES (10, '@user', 8, NULL, 7, '2999-01-01');
    INSERT INTO group_post_comments VALUES (11, 10, '@user', 8, NULL)";
if ($dsn) $schema = str_replace('CREATE TABLE ', 'CREATE TEMPORARY TABLE ', $schema);
foreach (explode(';', $schema) as $statement) {
    if (trim($statement) !== '') $pdo->exec($statement);
}

function get_user($id) { return in_array($id, [2, 3], true) ? ['id' => $id, 'role' => 'user'] : false; }
function get_user_roles($id) { return []; }
function is_user_premium($id) { return false; }
function is_group_member($group, $id) { return $GLOBALS['member'] && $id === 2; }
function group_post_url($slug, $id) { return "/group/$slug/$id"; }
function create_notification($id, $type, $actor, $post, $url, $throw = false) {
    if ($GLOBALS['fail_notify'] ?? false) throw new RuntimeException('fixture notification failure');
    $stmt = $GLOBALS['pdo']->prepare('INSERT INTO notifications VALUES (?, ?, ?)');
    $stmt->execute([$id, $post, $url]);
    return true;
}
require __DIR__ . '/../modules/mentions.php';
require __DIR__ . '/../modules/notifications.php';

function queue_fixture($type, $id, $recipient) {
    $pdo = $GLOBALS['pdo'];
    $pdo->beginTransaction();
    save_mention_resolution($pdo, $type, $id, '@user', [['offset' => 0, 'length' => 5, 'user_id' => $recipient]]);
    queue_mention_delivery($pdo, $type, $id);
    $pdo->commit();
}
queue_fixture('post', 1, 2);
queue_fixture('post', 2, 3);
queue_fixture('group_post', 10, 2);
queue_fixture('group_comment', 11, 2);
$GLOBALS['member'] = true;
if (deliver_pending_mentions($pdo) !== 0 || $pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn() != 0) {
    throw new RuntimeException('Future and pending content was notified early');
}
$pdo->exec("UPDATE posts SET scheduled_at = '2020-01-01' WHERE id = 1;
    UPDATE posts SET review_status = 'approved' WHERE id = 2;
    UPDATE group_posts SET scheduled_at = '2020-01-01' WHERE id = 10");
$GLOBALS['member'] = false;
if (deliver_pending_mentions($pdo) !== 4
    || array_map('intval', $pdo->query('SELECT user_id FROM notifications ORDER BY user_id')->fetchAll(PDO::FETCH_COLUMN)) !== [2, 3]
    || $pdo->query('SELECT COUNT(*) FROM mention_delivery_queue')->fetchColumn() != 0) {
    throw new RuntimeException('Due delivery or private group permission recheck failed');
}

queue_fixture('post', 3, 2);
$pdo->beginTransaction();
save_mention_resolution($pdo, 'post', 3, '@user', [['offset' => 0, 'length' => 5, 'user_id' => 3]]);
$pdo->commit();
$GLOBALS['fail_notify'] = true;
try {
    deliver_pending_mentions($pdo);
    throw new RuntimeException('Expected delivery to fail');
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'fixture notification failure') throw $e;
}
if ($pdo->query('SELECT COUNT(*) FROM mention_delivery_queue')->fetchColumn() != 1
    || $pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn() != 2) {
    throw new RuntimeException('Failed delivery was not rolled back for retry');
}
$GLOBALS['fail_notify'] = false;
if (deliver_pending_mentions($pdo) !== 1
    || $pdo->query('SELECT user_id FROM notifications WHERE post_id = 3')->fetchColumn() != 3) {
    throw new RuntimeException('Queued edits or retry did not use the latest confirmed recipient');
}
echo "PASS: queued mentions wait for visibility, recheck access, preserve edits, and retry failures\n";
