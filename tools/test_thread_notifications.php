<?php
/**
 * CLI-only thread notification regressions using SQLite in memory, never the app database.
 * Run: php tools/test_thread_notifications.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', '');
define('MAIL_ENABLED', true);
define('SITE_NAME', 'Notification fixture');
define('ROOKIE_AUTO_APPROVE_POST_COUNT', 10);

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->sqliteCreateFunction('UTC_TIMESTAMP', fn() => gmdate('Y-m-d H:i:s'));
function db_connect() { return $GLOBALS['pdo']; }
function query($sql, $params = []) {
    $stmt = db_connect()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}
function insert_id() { return db_connect()->lastInsertId(); }
function get_user($id) { return query('SELECT * FROM users WHERE id = ?', [$id])->fetch(); }
function get_user_post_limit($id) { return 10000; }
function get_reshare_source($type, $id) { return $type === 'event' && $id === 20 && !empty($GLOBALS['source_visible']) ? ['id' => $id] : null; }
function render_rich_text($text) { return $text; }
function censor_bad_words($text) { return ['clean' => $text, 'has_bad_words' => false]; }
function is_user_premium($id) { return true; }
function is_admin() { return false; }
function save_post_edit($post, $editor, $before, $after) { return true; }
function check_suspicious_content($text) { return ['suspicious' => $GLOBALS['pending'] ?? false]; }
function get_user_by_username($name) {
    return query('SELECT * FROM users WHERE username = ? AND deleted_at IS NULL', [$name])->fetch();
}
function get_user_by_slug($name) {
    return get_user_by_username($name);
}
function approve_word($word, $admin) { $GLOBALS['whitelisted'][] = [$word, $admin]; }
function post_url($id) { return '/post.php?id=' . (int)$id; }
function get_post_url($id) { return post_url($id); }
function full_url($url) { return 'https://example.test' . $url; }
function send_email($email, $subject, $body) {
    $GLOBALS['emails'][] = compact('email', 'subject', 'body');
    return true;
}

require_once __DIR__ . '/../modules/notifications.php';
require_once __DIR__ . '/../modules/geo.php';
require_once __DIR__ . '/../includes/functions_legacy.php';

function check_thread(bool $result, string $label): void {
    if (!$result) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

query("CREATE TABLE users (
    id INTEGER PRIMARY KEY, username TEXT, role TEXT DEFAULT 'member',
    is_approved INTEGER DEFAULT 1, deleted_at TEXT, suspended_until TEXT,
    email TEXT, notify_by_email INTEGER DEFAULT 0, notify_on_reply INTEGER DEFAULT 1,
    notify_on_mention INTEGER DEFAULT 0
)");
query("CREATE TABLE posts (
    id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, content TEXT DEFAULT '',
    parent_id INTEGER, approved INTEGER DEFAULT 1, review_status TEXT,
    has_censored_words INTEGER DEFAULT 0, scheduled_at TEXT, deleted_at TEXT,
    replies_count INTEGER DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT,
    reshare_source_type TEXT, reshare_source_id INTEGER
)");
$pdo->sqliteCreateFunction('NOW', fn() => gmdate('Y-m-d H:i:s'));
query("CREATE TABLE notifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, type TEXT,
    from_user_id INTEGER, post_id INTEGER, target_url TEXT
)");
foreach ([2, 8, 9, 10, 11, 12, 13, 14] as $id) {
    query('INSERT INTO users (id, username, email) VALUES (?, ?, ?)',
        [$id, 'member' . $id, 'member' . $id . '@example.test']);
}
query("UPDATE users SET username = 'cool-user' WHERE id = 10");
query("UPDATE users SET notify_by_email = 1 WHERE id IN (2, 9)");
query("UPDATE users SET notify_on_reply = 0 WHERE id = 9");
query("UPDATE users SET deleted_at = '2026-01-01' WHERE id = 14");
foreach ([
    [110, 8, null, 1, null, null],
    [111, 2, 110, 1, null, null],
    [112, 2, 111, 1, null, null],
    [113, 9, 112, 1, null, null],
    [114, 10, 110, 1, null, '2026-01-01'],
    [115, 11, 110, 0, null, null],
    [116, 12, 110, 1, 'pending', null],
    [117, 14, 110, 1, null, null],
    [118, 13, null, 1, null, null],
    [119, 13, 118, 1, null, null],
] as $row) {
    query('INSERT INTO posts (id, user_id, parent_id, approved, review_status, deleted_at)
        VALUES (?, ?, ?, ?, ?, ?)', $row);
}

function recipients($reply_id): array {
    return array_map('intval', query("SELECT user_id FROM notifications
        WHERE type = 'reply' AND post_id = ? ORDER BY user_id", [$reply_id])->fetchAll(PDO::FETCH_COLUMN));
}

$GLOBALS['emails'] = [];
$mentioned_post = create_post(8, 'Hello @cool user!');
$mention_recipients = query("SELECT user_id FROM notifications WHERE type = 'mention' AND post_id = ?",
    [$mentioned_post['id']])->fetchAll(PDO::FETCH_COLUMN);
check_thread(array_map('intval', $mention_recipients) === [10],
    'A spaced mention creates a notification for the hyphenated username');

$created = create_post(8, 'Root author returns to the thread', 110);
check_thread(!empty($created['id']), 'Reply creation succeeds');
$reply_id = (int)$created['id'];
check_thread(recipients($reply_id) === [2, 9],
    'Root author reply notifies earlier participants across nested branches once, without self-notifying');
$notification = query('SELECT * FROM notifications WHERE post_id = ? LIMIT 1', [$reply_id])->fetch();
check_thread((int)$notification['from_user_id'] === 8
    && $notification['target_url'] === '/post.php?id=110#comment-' . $reply_id,
    'Notification identifies the new reply and links to its anchor in the root thread');
check_thread(count($GLOBALS['emails']) === 1
    && $GLOBALS['emails'][0]['email'] === 'member2@example.test'
    && str_contains($GLOBALS['emails'][0]['body'], '#comment-' . $reply_id),
    'Email respects recipient preferences and links to the new reply');
notify_thread_reply($reply_id);
check_thread(recipients($reply_id) === [2, 9] && count($GLOBALS['emails']) === 1,
    'Retrying delivery does not duplicate notifications or email');

$created = create_post(13, 'A reply to a nested participant', 112);
$nested_id = (int)$created['id'];
check_thread(recipients($nested_id) === [2, 8, 9],
    'Nested reply notifies root author, parent author and other participants, not unrelated threads');

$GLOBALS['pending'] = true;
$created = create_post(8, 'Reply awaiting suspicious-content approval', 110);
$pending_id = (int)$created['id'];
check_thread(recipients($pending_id) === [], 'Pending suspicious reply sends no premature thread notification');
$GLOBALS['pending'] = false;
approve_post_review($pending_id, 2);
check_thread(recipients($pending_id) === [2, 9, 13],
    'Approve-only releases thread notifications');
$count = count($GLOBALS['emails']);
approve_post_review($pending_id, 2, ['allowed']);
check_thread(recipients($pending_id) === [2, 9, 13] && count($GLOBALS['emails']) === $count
    && $GLOBALS['whitelisted'] === [['allowed', 2]],
    'Whitelist approval preserves whitelist behavior without re-notifying participants');

query("INSERT INTO posts (user_id, parent_id, approved, review_status) VALUES (8, 110, 0, 'pending')");
$unapproved_id = insert_id();
approve_post_review($unapproved_id, 2);
check_thread(recipients($unapproved_id) === [], 'Review approval does not notify for an otherwise unapproved reply');
query("INSERT INTO posts (user_id, parent_id, deleted_at) VALUES (8, 110, '2026-01-01')");
$deleted_id = insert_id();
notify_thread_reply($deleted_id);
check_thread(recipients($deleted_id) === [], 'Deleted replies do not generate notifications');
query("INSERT INTO posts (user_id, parent_id, scheduled_at) VALUES (8, 110, '2999-01-01 00:00:00')");
$future_id = insert_id();
notify_thread_reply($future_id);
check_thread(recipients($future_id) === [], 'Future scheduled replies do not generate notifications early');

query("UPDATE posts SET deleted_at = '2026-01-01' WHERE id = 110");
$created = create_post(8, 'Reply under a deleted root', 112);
check_thread(recipients($created['id']) === [], 'A deleted root thread does not generate notifications');
query("UPDATE posts SET deleted_at = NULL, review_status = 'pending' WHERE id = 110");
$created = create_post(8, 'Reply under a pending root', 112);
check_thread(recipients($created['id']) === [], 'A root awaiting review does not generate notifications');
query("UPDATE posts SET review_status = NULL, approved = 0 WHERE id = 110");
$created = create_post(8, 'Reply under an unapproved root', 112);
check_thread(recipients($created['id']) === [], 'An unapproved root thread does not generate notifications');

create_notification(2, 'reply', 8, 118);
create_notification(2, 'reply', 8, 118);
check_thread(count(recipients(118)) === 2,
    'Legacy event reply notifications without explicit targets retain their existing behavior');

query('CREATE TABLE mention_resolutions (content_type TEXT, content_id INTEGER, content_sha256 TEXT, PRIMARY KEY (content_type, content_id))');
query('CREATE TABLE mention_resolution_targets (content_type TEXT, content_id INTEGER, byte_offset INTEGER, byte_length INTEGER, user_id INTEGER, PRIMARY KEY (content_type, content_id, byte_offset))');
query('CREATE TABLE mention_delivery_queue (content_type TEXT, content_id INTEGER, PRIMARY KEY (content_type, content_id))');
putenv('MENTION_CONFIRMATION_ENABLED=1');
$content = 'Hello @member2 member9';
$confirmation = ['text' => $content, 'mentions' => [['offset' => 6, 'length' => 8, 'user_id' => 2]]];
$created = create_post(8, $content, null, null, $confirmation);
$stored = load_mention_resolution($pdo, 'post', $created['id'], $content);
$recipients = query("SELECT user_id FROM notifications WHERE type = 'mention' AND post_id = ?", [$created['id']])->fetchAll(PDO::FETCH_COLUMN);
check_thread($stored === $confirmation['mentions'] && array_map('intval', $recipients) === [2],
    'Confirmed regular posts atomically save and notify only the chosen user');
$before = (int)query('SELECT COUNT(*) FROM posts')->fetchColumn();
$bad = create_post(8, $content . ' changed', null, null, $confirmation);
check_thread(isset($bad['error']) && (int)query('SELECT COUNT(*) FROM posts')->fetchColumn() === $before,
    'Changed moderated content cannot reuse confirmation or create a post');
check_thread((create_post(8, $content)['error'] ?? '') === 'mention_confirmation_required',
    'Unintegrated posting paths cannot silently bypass enabled confirmation');
$GLOBALS['pending'] = true;
$pendingMention = create_post(8, $content, null, null, $confirmation);
$GLOBALS['pending'] = false;
check_thread((int)query("SELECT COUNT(*) FROM mention_delivery_queue WHERE content_type = 'post' AND content_id = ?", [$pendingMention['id']])->fetchColumn() === 1
    && (int)query("SELECT COUNT(*) FROM notifications WHERE type = 'mention' AND post_id = ?", [$pendingMention['id']])->fetchColumn() === 0,
    'Posts awaiting review queue mentions without notifying early');
$scheduledMention = create_post(8, $content, null, date('Y-m-d H:i', time() + 86400), $confirmation);
check_thread(!empty($scheduledMention['id']), 'Confirmed scheduled post is created');
check_thread((int)query("SELECT COUNT(*) FROM mention_delivery_queue WHERE content_type = 'post' AND content_id = ?", [$scheduledMention['id']])->fetchColumn() === 1
    && (int)query("SELECT COUNT(*) FROM notifications WHERE type = 'mention' AND post_id = ?", [$scheduledMention['id']])->fetchColumn() === 0,
    'Scheduled posts queue mentions without notifying early');
$editedText = 'Edited @member2 member9';
$editedConfirmation = ['text' => $editedText, 'mentions' => [['offset' => 7, 'length' => 8, 'user_id' => 2]]];
$edited = edit_post(8, $created['id'], $editedText, null, $editedConfirmation);
check_thread(!empty($edited['success'])
    && load_mention_resolution($pdo, 'post', $created['id'], $editedText) === $editedConfirmation['mentions'],
    'Post edits atomically replace mention decisions for the updated content');
query('UPDATE users SET notify_on_mention = 1 WHERE id = 2');
$GLOBALS['emails'] = [];
create_notification(2, 'mention', 8, null, '/group/7/post/10#comment-11');
create_notification(2, 'mention', 8, null, '/group/7/post/10#comment-11');
check_thread(count($GLOBALS['emails']) === 1
    && str_contains($GLOBALS['emails'][0]['body'], 'https://example.test/group/7/post/10#comment-11'),
    'Targeted mention emails use the correct URL and are deduplicated');
query('CREATE TABLE polls (id INTEGER PRIMARY KEY, user_id INTEGER, post_id INTEGER, group_post_id INTEGER, title TEXT, slug TEXT)');
query('CREATE TABLE poll_options (id INTEGER PRIMARY KEY, poll_id INTEGER, text TEXT, votes_count INTEGER)');
query("INSERT INTO polls VALUES (1, 8, ?, NULL, 'title', 'poll-1')", [$created['id']]);
query("INSERT INTO poll_options VALUES (1, 1, 'a', 0), (2, 1, 'b', 0)");
$pollText = 'Poll @member2 member9';
$pollMentions = [['offset' => 5, 'length' => 8, 'user_id' => 2]];
$pollResult = update_poll(8, 1, 'title', $pollText, ['a', 'b'], $pollMentions);
check_thread(!empty($pollResult['id'])
    && load_mention_resolution($pdo, 'post', $created['id'], $pollText) === $pollMentions,
    'Poll edits update the associated post and its confirmed mentions atomically');
$invalidPoll = update_poll(8, 1, 'title', 'changed', ['a', 'b'], $pollMentions);
check_thread(isset($invalidPoll['error'])
    && query('SELECT content FROM posts WHERE id = ?', [$created['id']])->fetchColumn() === $pollText,
    'Invalid poll mention decisions roll back the content update');
$GLOBALS['source_visible'] = true;
$quoteText = 'Event quote';
$quote = create_post(8, $quoteText, null, null, ['text' => $quoteText, 'mentions' => []], ['type' => 'event', 'id' => 20]);
$quoteRow = query('SELECT content, reshare_source_type, reshare_source_id FROM posts WHERE id = ?', [$quote['id']])->fetch();
check_thread($quoteRow['content'] === $quoteText && $quoteRow['reshare_source_type'] === 'event' && (int)$quoteRow['reshare_source_id'] === 20,
    'Quote content and source are created together');
$GLOBALS['source_visible'] = false;
$beforeQuote = (int)query('SELECT COUNT(*) FROM posts')->fetchColumn();
$quote = create_post(8, $quoteText, null, null, ['text' => $quoteText, 'mentions' => []], ['type' => 'event', 'id' => 20]);
check_thread(($quote['error'] ?? '') === 'reshare_source_unavailable'
    && (int)query('SELECT COUNT(*) FROM posts')->fetchColumn() === $beforeQuote,
    'Unavailable sources reject the quote without creating a post');
putenv('MENTION_CONFIRMATION_ENABLED=0');
