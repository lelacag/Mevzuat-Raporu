<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$mode = $argv[1] ?? 'module';
if (!in_array($mode, ['module', 'legacy'], true)) {
    throw new InvalidArgumentException('Expected module or legacy');
}

define('BASE_PATH', '');
define('SITE_URL', 'https://example.test');
function db_connect() {
    if (isset($GLOBALS['mention_test_pdo'])) {
        return $GLOBALS['mention_test_pdo'];
    }
    throw new RuntimeException('Database access is forbidden in this test');
}
function profile_url($username) {
    return '/user/' . rawurlencode($username);
}
function t($key) { return $key; }
function generate_csrf_token() { return 'fixture-token'; }
function get_user($id) {
    $users = [
        1 => ['id' => 1, 'username' => 'user'],
        2 => ['id' => 2, 'username' => 'user name'],
        3 => ['id' => 3, 'username' => 'cool-user'],
        4 => ['id' => 4, 'username' => 'Other Handle'],
    ];
    return $users[$id] ?? false;
}
function get_user_by_username($name) {
    if (($GLOBALS['mention_remove_full'] ?? false) && $name === 'user name') return false;
    $users = [
        'user' => ['id' => 1, 'username' => 'user'],
        'user name' => ['id' => 2, 'username' => 'user name'],
        'cool-user' => ['id' => 3, 'username' => 'cool-user'],
        'Other Handle' => ['id' => 4, 'username' => 'Other Handle'],
    ];
    return $users[$name] ?? false;
}
function get_user_by_slug($name) {
    if (($GLOBALS['mention_remove_full'] ?? false) && $name === 'user-name') return false;
    $users = [
        'user-name' => ['id' => 2, 'username' => 'user name'],
        'cool-user' => ['id' => 3, 'username' => 'cool-user'],
        'display-name' => ['id' => 4, 'username' => 'Other Handle'],
    ];
    return $users[$name] ?? false;
}

if ($mode === 'module') {
    require __DIR__ . '/../modules/text.php';
}
require __DIR__ . '/../includes/functions_legacy.php';

function check_mention(bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

$cases = [
    ['@user name hello', '<a href="/user/user%20name">@user name</a> hello', 2],
    ['@cool user hello', '<a href="/user/cool-user">@cool user</a> hello', 3],
    ['@display name hello', '<a href="/user/Other%20Handle">@display name</a> hello', 4],
    ['@user hello', '<a href="/user/user">@user</a> hello', 1],
    ['@cool-user!', '<a href="/user/cool-user">@cool-user</a>!', 3],
];
foreach ($cases as [$input, $expected, $id]) {
    check_mention(render_rich_text($input) === $expected, "Rich text: $input");
    check_mention(linkify_mentions($input) === $expected, "Mention links: $input");
    check_mention(linkify_text($input) === $expected, "Plain text: $input");
    $users = get_mentions($input);
    check_mention(count($users) === 1 && $users[0]['id'] === $id, "Notification recipient: $input");
}

check_mention(linkify_text('@missing words') === '@missing words', 'Unknown mentions remain plain text');
check_mention(get_mentions('@missing words') === [], 'Unknown mentions do not notify anyone');
$users = get_mentions('@cool user and @cool-user');
check_mention(count($users) === 1 && $users[0]['id'] === 3, 'Repeated mentions notify only once');
check_mention(
    render_rich_text('@cool user <script>') === '<a href="/user/cool-user">@cool user</a> &lt;script&gt;',
    'Mention rendering preserves HTML escaping'
);
putenv('MENTION_CONFIRMATION_ENABLED=0');
check_mention(content_mention_resolution('post', 9, '@user name') === null,
    'Disabled confirmation does not query mention metadata');

$text = '📝 @user name hello';
$pending = resolve_mention_decisions($text);
check_mention(count($pending['questions']) === 1 && !$pending['mentions'],
    'Ambiguous mentions require an explicit choice');
foreach ([
    'full:2' => ['@user name', 2],
    'first:1' => ['@user', 1],
    'none' => ['@user name', null],
] as $choice => [$expected, $recipient]) {
    $result = resolve_mention_decisions($text, [0 => $choice]);
    $mention = $result['mentions'][0];
    check_mention(!$result['questions'] && $mention['user_id'] === $recipient
        && substr($text, $mention['offset'], $mention['length']) === $expected,
        "Mention decision preserves the $choice selection and UTF-8 byte offsets");
}
$result = resolve_mention_decisions('@user hello @missing words');
check_mention(!$result['questions'] && $result['mentions'][0]['user_id'] === 1
    && $result['mentions'][1]['user_id'] === null,
    'Unambiguous and unknown mentions have stable explicit outcomes');
$result = resolve_mention_decisions('@cool user', [0 => 'first:1']);
check_mention(count($result['questions']) === 1, 'Invalid choices cannot select a nonexistent user');
$result = resolve_mention_decisions('@user name', [0 => 'full:99']);
check_mention(count($result['questions']) === 1, 'A changed account cannot reuse an earlier confirmation');
$GLOBALS['mention_remove_full'] = true;
$result = resolve_mention_decisions('@user name', [0 => 'full:2']);
check_mention(count($result['questions']) === 1 && !$result['mentions'],
    'A removed full-name account cannot silently redirect its confirmation to the first name');
$result = resolve_mention_decisions('@user name', [0 => 'first:1']);
check_mention(!$result['questions'] && $result['mentions'][0]['user_id'] === 1,
    'An unchanged first-name selection remains valid after the full-name account disappears');
unset($GLOBALS['mention_remove_full']);

$text = '@user name <script>';
$field = 'content';
$questions = resolve_mention_decisions($text)['questions'];
$post = ['content' => $text, 'csrf_token' => 'old-token', 'action' => 'create_post'];
$allChoices = [];
$files = ['image' => ['error' => UPLOAD_ERR_OK]];
ob_start();
require __DIR__ . '/../templates/mention-confirmation.php';
$form = ob_get_clean();
check_mention(str_contains($form, 'value="full:2"') && str_contains($form, 'value="first:1"')
    && str_contains($form, 'name="image" required') && !str_contains($form, '<script>'),
    'Confirmation preserves the form safely and requests file reselection');
$questions = [0 => ['text' => '@user name', 'full' => null, 'first' => get_user(1)]];
$allChoices = ['content' => [0 => 'full:2', 1 => 'none']];
$files = [];
ob_start();
require __DIR__ . '/../templates/mention-confirmation.php';
$form = ob_get_clean();
check_mention(!str_contains($form, 'value="full:2"') && str_contains($form, 'value="first:1"')
    && str_contains($form, 'name="mention_choice[content][1]" value="none"'),
    'Confirmation re-prompts changed accounts and preserves other valid choices');

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE mention_resolutions (content_type TEXT, content_id INTEGER, content_sha256 TEXT, PRIMARY KEY (content_type, content_id))');
$pdo->exec('CREATE TABLE mention_resolution_targets (content_type TEXT, content_id INTEGER, byte_offset INTEGER, byte_length INTEGER, user_id INTEGER, PRIMARY KEY (content_type, content_id, byte_offset))');
check_mention(load_mention_resolution($pdo, 'post', 9, $text) === null,
    'Old content without stored decisions remains unchanged');
$resolution = resolve_mention_decisions($text, [0 => 'first:1'])['mentions'];
$pdo->beginTransaction();
save_mention_resolution($pdo, 'post', 9, $text, $resolution);
$pdo->commit();
check_mention(load_mention_resolution($pdo, 'post', 9, $text) === $resolution,
    'Confirmed decisions persist separately from original content');
$GLOBALS['mention_test_pdo'] = $pdo;
putenv('MENTION_CONFIRMATION_ENABLED=1');
check_mention(content_mention_resolution('post', 9, $text) === $resolution
    && content_mention_resolution('post', 10, $text) === null,
    'Enabled rendering loads decisions while leaving older content unchanged');
putenv('MENTION_CONFIRMATION_ENABLED=0');
unset($GLOBALS['mention_test_pdo']);
try {
    load_mention_resolution($pdo, 'post', 9, $text . ' changed');
    throw new RuntimeException('Expected stale mention decisions to fail');
} catch (UnexpectedValueException $e) {
    check_mention(true, 'Changed content cannot reuse stale mention decisions');
}
try {
    save_mention_resolution($pdo, 'post', 9, $text, $resolution);
    throw new RuntimeException('Expected transaction validation to fail');
} catch (LogicException $e) {
    check_mention(true, 'Saving mention decisions requires a content transaction');
}

{
    $text = '📝 @user name hello';
    $first = resolve_mention_decisions($text, [0 => 'first:1'])['mentions'];
    check_mention(render_rich_text($text, $first) === '📝 <a href="/user/user">@user</a> name hello',
        'Rendering links only the selected account');
    check_mention(linkify_mentions($text, $first) === '📝 <a href="/user/user">@user</a> name hello'
        && linkify_text($text, $first) === '📝 <a href="/user/user">@user</a> name hello',
        'All text renderers respect confirmed mentions');
    $none = resolve_mention_decisions($text, [0 => 'none'])['mentions'];
    check_mention(render_rich_text($text, $none) === $text, 'A rejected mention remains plain text');
    $code = '[code]@user name[/code]';
    $mentions = resolve_mention_decisions($code, [0 => 'first:1'])['mentions'];
    check_mention(!str_contains(render_rich_text($code, $mentions), '<a '),
        'Mention decisions cannot inject links into code blocks');
    $link = '[link url="https://example.test/@user name"]label[/link]';
    $mentions = resolve_mention_decisions($link, [0 => 'first:1'])['mentions'];
    check_mention(substr_count(render_rich_text($link, $mentions), '<a ') === 1,
        'Mention decisions cannot inject markup into link attributes');
}

