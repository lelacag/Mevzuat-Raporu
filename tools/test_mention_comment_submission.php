<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (($argv[1] ?? '') === '--fixture') {
    $case = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
    define('BASE_PATH', '');
    define('USE_CLEAN_URLS', false);
    $GLOBALS['db'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo = $GLOBALS['db'];
    $pdo->sqliteCreateFunction('NOW', fn() => '2026-01-01');
    $pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, is_premium INTEGER);
        CREATE TABLE groups_table (id INTEGER PRIMARY KEY, slug TEXT, name TEXT, is_private INTEGER, created_by INTEGER);
        CREATE TABLE group_members (id INTEGER PRIMARY KEY, group_id INTEGER, user_id INTEGER, role TEXT);
        CREATE TABLE group_posts (id INTEGER PRIMARY KEY, user_id INTEGER, group_id INTEGER, content TEXT, scheduled_at TEXT);
        CREATE TABLE group_post_comments (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, user_id INTEGER, parent_id INTEGER, content TEXT);
        CREATE TABLE events (id INTEGER PRIMARY KEY, title TEXT);
        CREATE TABLE event_images (event_id INTEGER, filename TEXT, sort_order INTEGER);
        CREATE TABLE events_comments (id INTEGER PRIMARY KEY AUTOINCREMENT, event_id INTEGER, user_id INTEGER, parent_id INTEGER, content TEXT, image_path TEXT, created_at TEXT, replies_count INTEGER);
        INSERT INTO users VALUES (8, 'author', 1);
        INSERT INTO groups_table VALUES (1, 'group', 'Group', 1, 8);
        INSERT INTO group_members VALUES (1, 1, 8, 'member');
        INSERT INTO group_posts VALUES (10, 8, 1, 'post', NULL);
        INSERT INTO group_post_comments (id, post_id, user_id, content) VALUES (11, 10, 8, 'parent');
        INSERT INTO events VALUES (15, 'Event');
        INSERT INTO events_comments (id, event_id, user_id, content) VALUES (12, 15, 8, 'parent')");
    if (!$case['missing_tables']) {
        $pdo->exec('CREATE TABLE mention_resolutions (content_type TEXT, content_id INTEGER, content_sha256 TEXT, PRIMARY KEY (content_type, content_id));
            CREATE TABLE mention_resolution_targets (content_type TEXT, content_id INTEGER, byte_offset INTEGER, byte_length INTEGER, user_id INTEGER, PRIMARY KEY (content_type, content_id, byte_offset));
            CREATE TABLE mention_delivery_queue (content_type TEXT, content_id INTEGER, PRIMARY KEY (content_type, content_id))');
    }
    if ($case['scheduled'] && $case['kind'] !== 'group_create') {
        $pdo->exec("UPDATE group_posts SET scheduled_at = '2999-01-01 00:00:00' WHERE id = 10");
    }

    function db_connect() { return $GLOBALS['db']; }
    function query($sql, $params = []) { $stmt = db_connect()->prepare($sql); $stmt->execute($params); return $stmt; }
    function get_current_user_id() { return 8; }
    function is_admin() { return false; }
    function verify_csrf_token($token) { return $token === 'valid'; }
    function require_csrf() { if (!verify_csrf_token($_POST['csrf_token'] ?? '')) { exit('Invalid CSRF'); } }
    function event_view_url($id, $title) { return '/event/' . $id; }
    function censor_bad_words($content) { return ['clean' => str_replace('bad', '***', $content)]; }
    function set_group_viewed_at($user, $group) {}
    function get_user_post_limit($id) { return 0; }
    function render_rich_text($text) { return $text; }
    function enqueue_group_post_emails($id) {}
    function save_draft($id, $content) {}
    function schedule_post_utc_timestamp($time) { return strtotime($time . ' UTC'); }
    function schedule_post_validate($id, $time) { return ['success' => true, 'scheduled_at_sql' => '2999-01-01 00:00:00']; }
    function group_post_url($slug, $id) { return '/group/' . $slug . '/' . $id; }
    function get_user($id) { return $id === 1 ? ['id' => 1, 'role' => 'user'] : false; }
    function get_user_roles($id) { return []; }
    function is_group_member($group, $id) { return $group == 1 && $id == 1; }
    function is_user_premium($id) { return $id === 1; }
    function create_notification($id, $type, $actor, $post, $url) {
        $GLOBALS['mention_notifications'][] = [$id, $url];
    }
    function test_move_uploaded_file($from, $to) { return rename($from, $to); }
    function get_user_by_username($name) {
        if ($name === 'user') return ['id' => 1, 'username' => 'user'];
        if ($name === 'user name') return ['id' => 2, 'username' => 'user name'];
        return false;
    }
    function get_user_by_slug($name) { return false; }
    require __DIR__ . '/../modules/mentions.php';

    putenv('MENTION_CONFIRMATION_ENABLED=' . ($case['enabled'] ? '1' : '0'));
    $_SESSION = [];
    $_FILES = [];
    if ($case['upload']) {
        $root = tempnam(sys_get_temp_dir(), 'mention-upload-');
        unlink($root);
        mkdir($root);
        $GLOBALS['test_upload_root'] = $root;
        $GLOBALS['test_upload_source'] = $root . '/incoming.jpg';
        file_put_contents($GLOBALS['test_upload_source'], 'fixture');
        $_FILES['image'] = ['error' => UPLOAD_ERR_OK, 'size' => 7, 'tmp_name' => $GLOBALS['test_upload_source'], 'name' => 'image.jpg'];
    }
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_GET = ['id' => 10, 'post_id' => 10, 'slug' => 'group', 'comment_id' => $case['event'] ? 12 : 11, 'event_id' => 15];
    $_POST = [
        'action' => $case['kind'] === 'group_create' ? 'create_post' : ($case['kind'] === 'group_post' ? 'create_comment' : 'create_reply'),
        'csrf_token' => 'valid', 'event_id' => 15, 'content' => 'bad @user name',
        'referer' => '/', 'mention_choice' => ['content' => [0 => 'first:1']],
    ];
    if ($case['scheduled'] && $case['kind'] === 'group_create') $_POST['scheduled_at'] = '2999-01-01T00:00';
    register_shutdown_function(function () use ($pdo, $case) {
        $table = $case['event'] ? 'events_comments' : ($case['kind'] === 'group_create' ? 'group_posts' : 'group_post_comments');
        $type = $case['event'] ? 'event_comment' : ($case['kind'] === 'group_create' ? 'group_post' : 'group_comment');
        $row = $pdo->query("SELECT id, content FROM $table ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $mentions = !$case['missing_tables'] ? load_mention_resolution($pdo, $type, $row['id'], $row['content']) : null;
        $uploadExists = !empty($GLOBALS['uploaded_path']) && is_file($GLOBALS['uploaded_path']);
        $imageCount = (int)$pdo->query('SELECT COUNT(*) FROM event_images')->fetchColumn();
        if ($case['upload']) {
            if ($uploadExists) unlink($GLOBALS['uploaded_path']);
            if (is_file($GLOBALS['test_upload_source'])) unlink($GLOBALS['test_upload_source']);
            if (is_dir($GLOBALS['test_upload_root'] . '/event_15/images')) rmdir($GLOBALS['test_upload_root'] . '/event_15/images');
            if (is_dir($GLOBALS['test_upload_root'] . '/event_15')) rmdir($GLOBALS['test_upload_root'] . '/event_15');
            rmdir($GLOBALS['test_upload_root']);
        }
        echo json_encode(['row' => $row, 'mentions' => $mentions, 'session' => $_SESSION,
            'notifications' => $GLOBALS['mention_notifications'] ?? [],
            'queued' => !$case['missing_tables'] ? (int)$pdo->query('SELECT COUNT(*) FROM mention_delivery_queue')->fetchColumn() : 0,
            'upload_exists' => $uploadExists, 'image_count' => $imageCount]);
    });

    $paths = [
        'group_create' => 'group.php', 'group_post' => 'group_post.php', 'group_reply' => 'group_comment_reply.php',
        'event_api' => 'api/event_comment.php', 'event_reply' => 'event_comment_reply.php',
    ];
    $source = file_get_contents(__DIR__ . '/../' . $paths[$case['kind']]);
    $source = preg_replace("~require_once __DIR__ \\. '/(?:\\.\\./)?includes/[^']+';[^\\n]*~", '', $source);
    if ($case['upload']) {
        $source = str_replace("realpath(__DIR__ . '/../tmp/events')", "\$GLOBALS['test_upload_root']", $source);
        $source = str_replace('move_uploaded_file(', 'test_move_uploaded_file(', $source);
    }
    eval(substr($source, 5));
    exit;
}

function submission_case(string $kind, bool $enabled, bool $missingTables = false, bool $scheduled = false, bool $upload = false): array {
    $case = ['kind' => $kind, 'event' => str_starts_with($kind, 'event_'),
        'enabled' => $enabled, 'missing_tables' => $missingTables, 'scheduled' => $scheduled, 'upload' => $upload];
    $process = proc_open([PHP_BINARY, '-n', '-d', 'extension=pdo.so', '-d', 'extension=pdo_sqlite.so',
        __FILE__, '--fixture', json_encode($case)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Cannot start submission fixture');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) throw new RuntimeException($errors . $output);
    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}

foreach (['group_create', 'group_post', 'group_reply', 'event_api', 'event_reply'] as $kind) {
    $expected = $kind === 'event_api' ? 'bad @user name' : '*** @user name';
    $result = submission_case($kind, true);
    if ($result['row']['content'] !== $expected || ($result['mentions'][0]['user_id'] ?? null) !== 1
        || substr($result['row']['content'], $result['mentions'][0]['offset'], $result['mentions'][0]['length']) !== '@user') {
        throw new RuntimeException("$kind did not save its confirmed choice with the final content");
    }
    if (count($result['notifications']) !== 1 || $result['notifications'][0][0] !== 1) {
        throw new RuntimeException("$kind did not notify the confirmed eligible recipient");
    }
    $failure = submission_case($kind, true, true);
    $previous = $kind === 'group_create' ? 'post' : 'parent';
    if ($failure['row']['content'] !== $previous || empty($failure['session']['flash_error']) || $failure['notifications']) {
        throw new RuntimeException("$kind did not roll back and report a metadata failure");
    }
    $disabled = submission_case($kind, false, true);
    if ($disabled['row']['content'] !== $expected || empty($disabled['session']['flash']) || $disabled['notifications']) {
        throw new RuntimeException("$kind changed behavior when confirmation is disabled");
    }
    echo "PASS: $kind preserves confirmed choices, rolls back failures, and works when disabled\n";
}
foreach (['group_create', 'group_post', 'group_reply'] as $kind) {
    $result = submission_case($kind, true, false, true);
    if ($result['notifications'] || $result['queued'] !== 1) {
        throw new RuntimeException("$kind sent a scheduled mention early or failed to queue it");
    }
    echo "PASS: $kind queues mentions until the group post is visible\n";
}
$withUpload = submission_case('event_api', true, false, false, true);
$failedUpload = submission_case('event_api', true, true, false, true);
if (!$withUpload['upload_exists'] || $withUpload['image_count'] !== 1
    || $failedUpload['upload_exists'] || $failedUpload['image_count'] !== 0
    || empty($failedUpload['session']['flash_error'])) {
    throw new RuntimeException('Event image and mention metadata must commit or roll back together');
}
echo "PASS: event image upload commits with its comment and is cleaned up on metadata failure\n";
