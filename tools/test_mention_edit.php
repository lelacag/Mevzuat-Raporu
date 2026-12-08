<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (($argv[1] ?? '') === '--fixture') {
    $case = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
    define('BASE_PATH', '');
    $GLOBALS['db'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo = $GLOBALS['db'];
    $pdo->sqliteCreateFunction('NOW', fn() => '2026-01-01');
    $pdo->exec("CREATE TABLE groups_table (id INTEGER, slug TEXT);
        CREATE TABLE group_posts (id INTEGER, user_id INTEGER, group_id INTEGER, content TEXT, updated_at TEXT);
        CREATE TABLE group_post_comments (id INTEGER, post_id INTEGER, user_id INTEGER, content TEXT, deleted_at TEXT, updated_at TEXT);
        CREATE TABLE events_comments (id INTEGER, user_id INTEGER, content TEXT, deleted_at TEXT, edited_at TEXT);
        CREATE TABLE group_post_edits (post_id INTEGER, editor_id INTEGER, previous_content TEXT, new_content TEXT);
        INSERT INTO groups_table VALUES (1, 'group');
        INSERT INTO group_posts VALUES (10, 8, 1, 'old', NULL);
        INSERT INTO group_post_comments VALUES (11, 10, 8, 'old', NULL, NULL);
        INSERT INTO events_comments VALUES (12, 8, 'old', NULL, NULL)");
    if (!$case['missing_tables']) {
        $pdo->exec('CREATE TABLE mention_resolutions (content_type TEXT, content_id INTEGER, content_sha256 TEXT, PRIMARY KEY (content_type, content_id));
            CREATE TABLE mention_resolution_targets (content_type TEXT, content_id INTEGER, byte_offset INTEGER, byte_length INTEGER, user_id INTEGER, PRIMARY KEY (content_type, content_id, byte_offset))');
    }

    function db_connect() { return $GLOBALS['db']; }
    function query($sql, $params = []) { $stmt = db_connect()->prepare($sql); $stmt->execute($params); return $stmt; }
    function get_current_user_id() { return 8; }
    function is_admin() { return false; }
    function verify_csrf_token($token) { return $token === 'valid'; }
    function require_csrf() { if (!verify_csrf_token($_POST['csrf_token'] ?? '')) { exit('Invalid CSRF'); } }
    function event_view_url($id, $title) { return '/event/' . $id; }
    function validate_referer($url, $fallback, $admin) { return $url; }
    function censor_bad_words($content) { return ['clean' => str_replace('bad', '***', $content)]; }
    function get_user_post_limit($id) { return 0; }
    function render_rich_text($text) { return $text; }
    function get_user_by_username($name) {
        if ($name === 'user') return ['id' => 1, 'username' => 'user'];
        if ($name === 'user name') return ['id' => 2, 'username' => 'user name'];
        return false;
    }
    function get_user_by_slug($name) { return false; }
    require __DIR__ . '/../modules/mentions.php';

    putenv('MENTION_CONFIRMATION_ENABLED=' . ($case['enabled'] ? '1' : '0'));
    $_SESSION = [];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = [
        'csrf_token' => 'valid', 'comment_id' => $case['id'], 'post_id' => $case['id'],
        'event_id' => 15, 'content' => 'bad @user name', 'referer' => '/',
        'mention_choice' => ['content' => [0 => 'first:1']],
    ];
    if ($case['kind'] === 'group_comment') $_POST['post_id'] = 10;

    register_shutdown_function(function () use ($pdo, $case) {
        $tables = ['group_post' => 'group_posts', 'group_comment' => 'group_post_comments', 'event_comment' => 'events_comments'];
        $stmt = $pdo->prepare('SELECT content FROM ' . $tables[$case['kind']] . ' WHERE id = ?');
        $stmt->execute([$case['id']]);
        $content = $stmt->fetchColumn();
        $mentions = !$case['missing_tables'] ? load_mention_resolution($pdo, $case['kind'], $case['id'], $content) : null;
        echo json_encode(['content' => $content, 'mentions' => $mentions, 'session' => $_SESSION]);
    });

    $paths = ['group_post' => 'group_post_edit.php', 'group_comment' => 'group_comment_edit.php', 'event_comment' => 'event_comment_edit.php'];
    $source = file_get_contents(__DIR__ . '/../api/' . $paths[$case['kind']]);
    $source = preg_replace("~require_once __DIR__ \\. '/\\.\\./includes/[^']+';[^\\n]*~", '', $source);
    eval(substr($source, 5));
    exit;
}

function edit_case(string $kind, int $id, bool $enabled, bool $missingTables = false): array {
    $case = ['kind' => $kind, 'id' => $id, 'enabled' => $enabled, 'missing_tables' => $missingTables];
    $process = proc_open([PHP_BINARY, '-n', '-d', 'extension=pdo.so', '-d', 'extension=pdo_sqlite.so',
        __FILE__, '--fixture', json_encode($case)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Cannot start edit fixture');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) throw new RuntimeException($errors . $output);
    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}

foreach (['group_post' => 10, 'group_comment' => 11, 'event_comment' => 12] as $kind => $id) {
    $result = edit_case($kind, $id, true);
    $expected = $kind === 'event_comment' ? 'bad @user name' : '*** @user name';
    if ($result['content'] !== $expected || ($result['mentions'][0]['user_id'] ?? null) !== 1
        || substr($result['content'], $result['mentions'][0]['offset'], $result['mentions'][0]['length']) !== '@user') {
        throw new RuntimeException("$kind did not save its confirmed choice with the final content");
    }
    $failure = edit_case($kind, $id, true, true);
    if ($failure['content'] !== 'old' || empty($failure['session']['flash_error'])) {
        throw new RuntimeException("$kind did not roll back and report a metadata failure");
    }
    $disabled = edit_case($kind, $id, false, true);
    if ($disabled['content'] !== $expected || empty($disabled['session']['flash'])) {
        throw new RuntimeException("$kind changed behavior when confirmation is disabled");
    }
    echo "PASS: $kind preserves confirmed edit decisions, rolls back failures, and works when disabled\n";
}
