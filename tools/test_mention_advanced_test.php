<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (($argv[1] ?? '') === '--fixture') {
    $case = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
    define('BASE_PATH', '');
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE tests (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT);
        CREATE TABLE test_questions (id INTEGER PRIMARY KEY, test_id INTEGER);
        CREATE TABLE question_options (id INTEGER PRIMARY KEY, question_id INTEGER);
        CREATE TABLE test_thresholds (id INTEGER PRIMARY KEY, test_id INTEGER);
        CREATE TABLE post_tests (test_id INTEGER, post_id INTEGER, group_post_id INTEGER);
        CREATE TABLE groups_table (id INTEGER PRIMARY KEY, slug TEXT, is_private INTEGER);
        CREATE TABLE group_posts (id INTEGER PRIMARY KEY, group_id INTEGER, user_id INTEGER, content TEXT);
        CREATE TABLE posts (id INTEGER PRIMARY KEY, content TEXT);
        CREATE TABLE mention_resolutions (content_type TEXT, content_id INTEGER, content_sha256 TEXT, PRIMARY KEY (content_type, content_id));
        CREATE TABLE mention_resolution_targets (content_type TEXT, content_id INTEGER, byte_offset INTEGER, byte_length INTEGER, user_id INTEGER, PRIMARY KEY (content_type, content_id, byte_offset));
        INSERT INTO groups_table VALUES (7, 'grp', 1)");

    function db_connect() { return $GLOBALS['pdo']; }
    function censor_bad_words($text) { return ['clean' => str_replace('bad', '***', $text)]; }
    function verify_csrf_token($token) { return $token === 'valid'; }
    function get_user_by_username($name) {
        if ($name === 'user') return ['id' => 1, 'username' => 'user'];
        if ($name === 'user name') return ['id' => 2, 'username' => 'user name'];
        return false;
    }
    function get_user_by_slug($name) { return false; }
    function create_test_db($user, $title, $questions, $thresholds) {
        $pdo = db_connect();
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO tests (user_id, title) VALUES (?, ?)')->execute([$user, $title]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO test_questions (test_id) VALUES (?)')->execute([$id]);
        $pdo->prepare('INSERT INTO question_options (question_id) VALUES (?)')->execute([(int)$pdo->lastInsertId()]);
        $pdo->prepare('INSERT INTO test_thresholds (test_id) VALUES (?)')->execute([$id]);
        $pdo->commit();
        return ['id' => $id, 'slug' => 'test-' . $id];
    }
    function create_post($user, $content, $parent = null, $scheduled = null, $confirmation = null) {
        $GLOBALS['create_post'][] = [$content, $confirmation];
        if ($GLOBALS['case']['post_fails']) return ['error' => 'suspended'];
        if (mention_resolution_enabled()
            && ($confirmation['text'] ?? null) !== censor_bad_words(trim($content))['clean']) {
            return ['error' => 'db_error'];
        }
        $pdo = db_connect();
        $pdo->prepare('INSERT INTO posts (content) VALUES (?)')->execute([$content]);
        return ['id' => (int)$pdo->lastInsertId()];
    }
    function notify_confirmed_mentions($mentions, $actor, $type, $url, $group, $private) {
        $GLOBALS['notified'][] = [$url, $private, array_column($mentions, 'user_id')];
    }
    function enqueue_group_post_emails($id) { $GLOBALS['emailed'][] = $id; }
    function group_post_url($slug, $id) { return "/g/$slug/$id"; }
    function get_test_by_id($id) { return ['id' => $id]; }
    function generate_slug($text) { return 'slug'; }
    require __DIR__ . '/../modules/mentions.php';
    putenv('MENTION_CONFIRMATION_ENABLED=' . ($case['enabled'] ? '1' : '0'));

    $user_id = 8;
    $errors = [];
    $state = ['title' => 'bad @user name', 'group_slug' => 'grp',
        'questions' => [['question_text' => 'Q', 'options' => [['points' => '1', 'label' => 'O']]]],
        'thresholds' => [['value' => '1', 'out' => 'R']]];
    $_SESSION['test_anket'] = $state;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['csrf_token' => 'valid', 'create_test' => '1', 'title' => 'bad @user name', 'group_slug' => 'grp',
        'mention_choice' => ['title' => [0 => 'first:1']]];

    register_shutdown_function(function () use ($pdo, &$errors) {
        $count = fn($table) => (int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
        $group = $pdo->query('SELECT id, content FROM group_posts')->fetch(PDO::FETCH_ASSOC);
        echo json_encode([
            'errors' => $errors,
            'counts' => array_combine(
                ['tests', 'test_questions', 'question_options', 'test_thresholds', 'post_tests', 'group_posts', 'posts', 'mention_resolutions'],
                array_map($count, ['tests', 'test_questions', 'question_options', 'test_thresholds', 'post_tests', 'group_posts', 'posts', 'mention_resolutions'])),
            'group' => $group,
            'group_mentions' => $group ? load_mention_resolution($pdo, 'group_post', $group['id'], $group['content']) : null,
            'create_post' => $GLOBALS['create_post'] ?? [],
            'notified' => $GLOBALS['notified'] ?? [],
            'emailed' => $GLOBALS['emailed'] ?? [],
            'draft_kept' => isset($_SESSION['test_anket']),
        ]);
    });

    $source = file_get_contents(__DIR__ . '/../test_advanced_poll.php');
    $start = strpos($source, "    if (isset(\$_POST['create_test'])) {");
    $end = strpos($source, '    // If taking test', $start);
    if ($start === false || $end === false) throw new RuntimeException('Advanced test fixture no longer matches controller');
    eval(substr($source, $start, $end - $start));
    exit;
}

function advanced_case(bool $enabled, bool $postFails = false): array {
    $case = ['enabled' => $enabled, 'post_fails' => $postFails];
    $process = proc_open([PHP_BINARY, '-n', '-d', 'extension=mbstring.so', '-d', 'extension=pdo.so',
        '-d', 'extension=pdo_sqlite.so', __FILE__, '--fixture', json_encode($case)],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Cannot start advanced test fixture');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) throw new RuntimeException($errors . $output);
    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}

$ok = advanced_case(true);
[$profileContent, $profileConfirmation] = $ok['create_post'][0] ?? [null, null];
if ($ok['errors'] || $ok['counts']['tests'] !== 1 || $ok['counts']['post_tests'] !== 2
    || $ok['group']['content'] !== '*** @user name' || ($ok['group_mentions'][0]['user_id'] ?? null) !== 1
    || $profileContent !== 'bad @user name (Grup: grp)'
    || ($profileConfirmation['text'] ?? null) !== '*** @user name (Grup: grp)'
    || ($profileConfirmation['mentions'][0]['user_id'] ?? null) !== 1
    || $ok['notified'] !== [['/g/grp/1', true, [1]]] || $ok['emailed'] !== [1] || $ok['draft_kept']) {
    throw new RuntimeException('Confirmed advanced test did not publish its group and profile posts: ' . json_encode($ok));
}
echo "PASS: advanced test publishes confirmed group and profile mentions\n";

$failed = advanced_case(true, true);
$leftovers = array_filter($failed['counts']);
if ($leftovers || $failed['notified'] || $failed['emailed'] || !$failed['draft_kept']
    || !in_array('Hesabınız askıya alındığı için paylaşım yapılamıyor.', $failed['errors'], true)) {
    throw new RuntimeException('Failed linked post left an orphaned test or notified users: ' . json_encode($failed));
}
echo "PASS: failed linked post removes the new test and group post without notifying\n";

$disabled = advanced_case(false);
if ($disabled['errors'] || $disabled['counts']['post_tests'] !== 2 || $disabled['group']['content'] !== 'bad @user name'
    || !array_key_exists(1, $disabled['create_post'][0] ?? []) || $disabled['create_post'][0][1] !== null || $disabled['notified']) {
    throw new RuntimeException('Disabled confirmation changed advanced test publishing: ' . json_encode($disabled));
}
echo "PASS: disabled confirmation keeps existing advanced test publishing\n";
