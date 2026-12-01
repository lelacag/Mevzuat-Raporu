<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (($argv[1] ?? '') === '--fixture') {
    $case = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
    define('BASE_PATH', '');
    define('PHOTO_FREE_LIMIT', 10);
    define('PHOTO_LICENCE', 'fixture');
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, content TEXT, image_id INTEGER, approved INTEGER);
        CREATE TABLE group_posts (id INTEGER PRIMARY KEY, group_id INTEGER, user_id INTEGER, content TEXT, image_id INTEGER, scheduled_at TEXT);
        CREATE TABLE groups_table (id INTEGER PRIMARY KEY, slug TEXT);
        CREATE TABLE user_images (id INTEGER PRIMARY KEY, user_id INTEGER, filename TEXT, original_filename TEXT, source_type TEXT, publish_date TEXT, tags TEXT, licence TEXT, post_id INTEGER, group_post_id INTEGER);
        INSERT INTO groups_table VALUES (7, 'private')");
    if (!$case['missing_tables']) {
        $pdo->exec('CREATE TABLE mention_resolutions (content_type TEXT, content_id INTEGER, content_sha256 TEXT, PRIMARY KEY (content_type, content_id));
            CREATE TABLE mention_resolution_targets (content_type TEXT, content_id INTEGER, byte_offset INTEGER, byte_length INTEGER, user_id INTEGER, PRIMARY KEY (content_type, content_id, byte_offset))');
    }
    $root = tempnam(sys_get_temp_dir(), 'mention-photo-');
    unlink($root);
    mkdir($root);
    file_put_contents($root . '/draft.jpg', 'fixture');
    function db_connect() { return $GLOBALS['pdo']; }
    function _photo_draft_files($draft) { return $draft['files']; }
    function _photo_draft_path($file) { return $GLOBALS['root'] . '/draft.jpg'; }
    function _photo_discard_draft($draft) { unlink($GLOBALS['root'] . '/draft.jpg'); }
    function photo_upload_dir($id) { return $GLOBALS['root']; }
    function get_user($id) { return ['id' => $id, 'username' => $id === 8 ? 'author' : 'user', 'role' => 'user']; }
    function get_user_by_username($name) {
        if ($name === 'user') return ['id' => 1, 'username' => 'user'];
        if ($name === 'user name') return ['id' => 2, 'username' => 'user name'];
        return false;
    }
    function get_user_by_slug($name) { return false; }
    function verify_csrf_token($token) { return $token === 'valid'; }
    function get_user_roles($id) { return []; }
    function is_group_member($group, $id) { return $group === 7 && $id === 1; }
    function group_post_url($slug, $id) { return "/group/$slug/$id"; }
    function create_notification($id, $type, $actor, $post, $url, $throw = false) { $GLOBALS['notifications'][] = [$id, $url]; }
    function enqueue_group_post_emails($id) {}
    require __DIR__ . '/../modules/mentions.php';
    putenv('MENTION_CONFIRMATION_ENABLED=' . ($case['enabled'] ? '1' : '0'));

    $current_user_id = 8;
    $context = $case['group'] ? 'group' : 'profile';
    $group_id = $case['group'] ? 7 : 0;
    $group = $case['group'] ? ['id' => 7, 'slug' => 'private', 'is_private' => 1] : null;
    $selection_limit = 4;
    $errors = [];
    $step = 2;
    $action = 'publish';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['csrf_token' => 'valid', 'draft_token' => 'draft-token', 'caption' => '@user name',
        'tags_custom' => 'news', 'mention_choice' => ['caption' => [0 => $case['choice']]]];
    $_SESSION['photo_draft'] = ['token' => 'draft-token', 'files' => [['ext' => 'jpg', 'orig_name' => 'image.jpg']],
        'context' => $context, 'group_id' => $group_id];

    register_shutdown_function(function () use ($pdo, $root, &$errors, $case) {
        $table = $case['group'] ? 'group_posts' : 'posts';
        $row = $pdo->query("SELECT id, content FROM $table LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $type = $case['group'] ? 'group_post' : 'post';
        $mentions = $row && !$case['missing_tables'] ? load_mention_resolution($pdo, $type, $row['id'], $row['content']) : null;
        $files = glob($root . '/*');
        $draftExists = is_file($root . '/draft.jpg');
        foreach ($files as $file) unlink($file);
        rmdir($root);
        echo json_encode(['row' => $row, 'mentions' => $mentions, 'notifications' => $GLOBALS['notifications'] ?? [],
            'draft_exists' => $draftExists, 'file_count' => count($files), 'errors' => $errors]);
    });
    $source = file_get_contents(__DIR__ . '/../photo_upload.php');
    $start = strpos($source, "if (\$_SERVER['REQUEST_METHOD'] === 'POST' && \$action === 'publish')");
    $end = strpos($source, '// ─── Step 2 guard', $start);
    if ($start === false || $end === false) throw new RuntimeException('Photo fixture no longer matches controller');
    eval(substr($source, $start, $end - $start));
    exit;
}

function photo_case(bool $group, bool $missingTables = false, string $choice = 'first:1', bool $enabled = true): array {
    $case = ['group' => $group, 'missing_tables' => $missingTables, 'choice' => $choice, 'enabled' => $enabled];
    $process = proc_open([PHP_BINARY, '-n', '-d', 'extension=mbstring.so', '-d', 'extension=pdo.so',
        '-d', 'extension=pdo_sqlite.so', __FILE__, '--fixture', json_encode($case)],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Cannot start photo fixture');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) throw new RuntimeException($errors . $output);
    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}
$private = photo_case(true, false, 'full:2');
if (($private['mentions'][0]['user_id'] ?? null) !== 2 || $private['notifications']) {
    throw new RuntimeException('Private group photo notified a non-member');
}
echo "PASS: private group photo does not notify a non-member\n";
foreach ([false, true] as $group) {
    $success = photo_case($group);
    if (($success['row']['content'] ?? '') !== '@user name #news'
        || ($success['mentions'][0]['user_id'] ?? null) !== 1 || count($success['notifications']) !== 1
        || $success['draft_exists'] || $success['file_count'] !== 1) {
        throw new RuntimeException('Photo publication did not preserve the confirmed mention and staged upload');
    }
    $failure = photo_case($group, true);
    if ($failure['row'] || !$failure['draft_exists'] || $failure['file_count'] !== 1
        || !$failure['errors'] || $failure['notifications']) {
        throw new RuntimeException('Photo publication did not roll back metadata and files safely');
    }
    $disabled = photo_case($group, true, 'first:1', false);
    if (($disabled['row']['content'] ?? '') !== '@user name #news' || $disabled['notifications']
        || $disabled['draft_exists'] || $disabled['file_count'] !== 1 || $disabled['errors']) {
        throw new RuntimeException('Photo publication changed when confirmation is disabled');
    }
    echo 'PASS: ' . ($group ? 'group' : 'profile') . " photo confirmation and rollback\n";
}
