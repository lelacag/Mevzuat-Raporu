<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('MAIL_ENABLED', true);
define('SITE_NAME', 'Example');
define('SITE_URL', 'https://example.test');
define('BASE_PATH', '');
require_once __DIR__ . '/../modules/url_helpers.php';
require_once __DIR__ . '/../modules/groups.php';
require_once __DIR__ . '/../modules/group_post_emails.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$now = gmdate('Y-m-d H:i:s');
$db->sqliteCreateFunction('UTC_TIMESTAMP', static function () use (&$now) { return $now; }, 0);
$db->exec("
    CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, email_verified INTEGER, notify_by_email INTEGER,
                        notify_on_group_post INTEGER, deleted_at TEXT);
    CREATE TABLE groups_table (id INTEGER PRIMARY KEY, slug TEXT, is_private INTEGER);
    CREATE TABLE group_members (group_id INTEGER, user_id INTEGER);
    CREATE TABLE group_posts (id INTEGER PRIMARY KEY, group_id INTEGER, user_id INTEGER, scheduled_at TEXT, deleted_at TEXT);
    CREATE TABLE group_post_email_queue (post_id INTEGER, user_id INTEGER, available_at TEXT, attempts INTEGER DEFAULT 0,
                                         PRIMARY KEY (post_id, user_id));
    INSERT INTO groups_table VALUES (1, 'private-group', 1);
    INSERT INTO group_posts VALUES (10, 1, 1, NULL, NULL), (11, 1, 1, '9999-12-31 00:00:00', NULL),
                                  (12, 1, 1, NULL, NULL), (13, 1, 1, NULL, NULL);
    INSERT INTO users VALUES (1, 'author@example.test', 1, 1, 1, NULL), (2, 'member@example.test', 1, 1, 1, NULL),
                             (3, 'nonmember@example.test', 1, 1, 1, NULL), (4, 'main-off@example.test', 1, 0, 1, NULL),
                             (5, 'group-off@example.test', 1, 1, 0, NULL), (6, 'unverified@example.test', 0, 1, 1, NULL),
                             (7, 'left@example.test', 1, 1, 1, NULL), (8, 'opted-out@example.test', 1, 1, 1, NULL);
    INSERT INTO group_members VALUES (1, 1), (1, 2), (1, 2), (1, 4), (1, 5), (1, 6), (1, 7), (1, 8);
");
$mail = [];
$fail = false;

function query($sql, $params = []) {
    $stmt = $GLOBALS['db']->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}
function send_email($email, $subject, $body) {
    $GLOBALS['mail'][] = [$email, $subject, $body];
    return !$GLOBALS['fail'];
}
function check($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

foreach ([10, 11, 12] as $post_id) {
    enqueue_group_post_emails($post_id);
}
check((int)query('SELECT COUNT(*) FROM group_post_email_queue')->fetchColumn() === 9, 'Only eligible members are queued, once each');
query('DELETE FROM group_members WHERE user_id = 7');
query('UPDATE users SET notify_on_group_post = 0 WHERE id = 8');
query('UPDATE group_posts SET deleted_at = UTC_TIMESTAMP() WHERE id = 12');
check(deliver_group_post_emails() === ['sent' => 1, 'failed' => 0, 'skipped' => 5], 'Exclude members who left or opted out, and deleted and future posts');
check(count($mail) === 1 && $mail[0][0] === 'member@example.test', 'Only the currently eligible member receives mail');
check(str_contains($mail[0][2], 'https://example.test/g/private-group/post/10'), 'Mail links to the group post');
check(str_contains($mail[0][2], 'https://example.test/profil/duzenle/tab/bildirimler'), 'Mail links to notification preferences');
check(deliver_group_post_emails()['sent'] === 0, 'An already sent post is not emailed again');

enqueue_group_post_emails(13);
$fail = true;
check(deliver_group_post_emails()['failed'] === 1, 'A send failure is reported');
check((int)query('SELECT attempts FROM group_post_email_queue WHERE post_id = 13')->fetchColumn() === 1, 'A failed send is retained for retry');
check(deliver_group_post_emails()['failed'] === 0, 'A failed send is not retried immediately');
$fail = false;
$now = '9999-12-31 00:00:00';
check(deliver_group_post_emails() === ['sent' => 2, 'failed' => 0, 'skipped' => 2], 'The retry and scheduled post are delivered once due');
check(count($mail) === 4 && str_contains($mail[3][2], '/post/11'), 'Scheduled post email contains the scheduled post link');
echo "PASS: Group post email queue and delivery checks; no live database or mail used.\n";
