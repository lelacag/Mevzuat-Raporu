<?php
/** Run with php tools/test_reshare_notifications.php; uses only in-memory SQLite. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', '/app');
require_once __DIR__ . '/../includes/lang.php';
$GLOBALS['db'] = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
function db_connect(): PDO { return $GLOBALS['db']; }
function get_current_user_id() { return 1; }
function notification_url($filter) { return '/app/bildirimler' . ($filter === 'all' ? '' : '/' . $filter); }
function profile_url($username) { return '/app/' . rawurlencode($username); }
function post_url($id) { return '/app/p/' . (int)$id; }
function format_time($time) { return $time; }
function check(bool $result, string $label): void {
    if (!$result) throw new RuntimeException('FAIL: ' . $label);
    echo "PASS: $label\n";
}

db_connect()->exec('CREATE TABLE notifications (
    id INTEGER PRIMARY KEY, user_id INTEGER, type TEXT, from_user_id INTEGER,
    post_id INTEGER, target_url TEXT, text TEXT, read_at TEXT, created_at TEXT
)');
db_connect()->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT)');
db_connect()->exec('CREATE TABLE posts (
    id INTEGER PRIMARY KEY, content TEXT, reshare_of INTEGER, reshare_source_type TEXT, deleted_at TEXT
)');
db_connect()->exec("INSERT INTO users VALUES (2, 'resharer')");
db_connect()->exec("INSERT INTO posts VALUES
    (10, 'Original post', NULL, NULL, NULL),
    (11, 'A quote', 10, NULL, NULL),
    (12, 'A group quote', NULL, 'group_post', NULL)");
db_connect()->exec("INSERT INTO notifications VALUES
    (1, 1, 'reshare', 2, 10, '/app/p/10', NULL, NULL, '2026-12-03'),
    (2, 1, 'like', 2, 10, '/app/p/10', NULL, NULL, '2026-12-02'),
    (3, 99, 'reshare', 2, 10, '/app/p/10', NULL, NULL, '2026-12-03'),
    (4, 1, 'reshare', 2, 11, '/app/p/11', NULL, NULL, '2026-12-05'),
    (5, 1, 'reshare', 2, 12, '/app/p/12', NULL, NULL, '2026-12-04')");

function render_notifications(string $filter): array {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/bildirimler' . ($filter === 'all' ? '' : '/' . $filter);
    $csrf_token = 'fixture-token';
    $action_button_label = null;
    $source = file_get_contents(__DIR__ . '/../notification.php');
    foreach (['header', 'footer'] as $include) {
        $source = str_replace("require_once __DIR__ . '/includes/$include.php';", '', $source, $count);
        if ($count !== 1) throw new RuntimeException('Notification page fixture is out of date');
    }
    $source = str_replace("__DIR__ . '/assets/", var_export(dirname(__DIR__), true) . " . '/assets/", $source);
    ob_start();
    eval(substr($source, 5));
    return ['html' => ob_get_clean(), 'notifications' => $notifications, 'unread' => $all_unread_count];
}

$all = render_notifications('all');
check(array_column($all['notifications'], 'id') === [4, 5, 1, 2], 'Tümü includes reshares and quotes for only the current user');
check($all['unread'] === 4, 'Tümü unread count includes reshares and quotes');
check(str_contains($all['html'], 'Gönderini yeniden paylaştı')
    && !str_contains($all['html'], 'sana bildirim gönderdi'), 'Reshares use the Turkish reshare message');
check(str_contains($all['html'], 'href="/app/p/10"'), 'Reshare notification retains its post link');
check(substr_count($all['html'], 'Gönderini alıntılayarak paylaştı') === 2
    && substr_count($all['html'], '#quote"></use>') === 2
    && substr_count($all['html'], '#repost"></use>') === 1,
    'Ordinary and group quotes use quote wording and icons, while plain reshares use repost icons');
check(str_contains($all['html'], 'href="/app/p/11"')
    && str_contains($all['html'], 'href="/app/p/12"'), 'Quote notifications link to the quote posts');
check(str_contains($all['html'], 'A group quote') && str_contains($all['html'], 'Original post'),
    'Reshare notifications retain previews of the referenced posts without fetching restricted sources');
$likes = render_notifications('begen');
check(array_column($likes['notifications'], 'id') === [2]
    && !str_contains($likes['html'], 'Gönderini yeniden paylaştı'), 'Reshares do not appear in the likes filter');
foreach (['mention', 'comment', 'reply', 'follow', 'account_approved', 'report', 'suspended', 'unsuspended', 'system', 'group'] as $type) {
    $stmt = db_connect()->prepare("INSERT INTO notifications (user_id, type, from_user_id, created_at) VALUES (1, ?, 2, '2026-12-06')");
    $stmt->execute([$type]);
}
$icons = render_notifications('all')['html'];
check(!preg_match('/<div class="notification-icon"[^>]*>\s*[^<\s]/u', $icons)
    && substr_count($icons, '<svg focusable="false"><use href="/app/assets/icons/notification-tabs.svg') === 14,
    'Every notification type uses a decorative SVG instead of an emoji');
