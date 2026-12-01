<?php
/**
 * CLI-only announcement and footer encoding regressions, without a database.
 * Run: php tools/test_announcement_escaping.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function check(bool $result, string $label): void {
    if (!$result) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

// Exercise the page itself with fixture dependencies instead of booting production.
$source = file_get_contents(__DIR__ . '/../announcement.php');
$source = preg_replace_callback(
    "~require_once __DIR__ \\. '/includes/(auth|db|functions|header|footer)\\.php';~",
    function ($match) { return ''; },
    $source,
    -1,
    $replacements
);
if ($replacements !== 6) {
    throw new RuntimeException('Announcement fixture dependencies no longer match');
}
foreach ([
    '<em>archive_probe</em>-01',
    '<svg onload=alert(1)>-01',
    '2026-00',
    '2026-13',
    '2026-1',
    '2026-10-extra',
    "2026-10\nprobe",
    ['2026-10'],
] as $month) {
    $code = '$_GET = ' . var_export(['ay' => $month], true) . ';'
        . 'register_shutdown_function(function () { echo "|status:" . http_response_code(); });'
        . 'eval(' . var_export(substr($source, 5), true) . ');';
    $process = proc_open([PHP_BINARY, '-n', '-r', $code], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start isolated announcement test');
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    check($exitCode === 0 && $errors === '' && $output === 'Invalid archive month.|status:400',
        'Invalid archive month is rejected without reflection: ' . json_encode($month));
}
// A valid month takes the archive branch; no single-announcement early exit is used.
define('BASE_PATH', '');
define('SITE_NAME', 'Test');
define('USE_CLEAN_URLS', false);
function home_url() { return '/'; }
function db_connect() {
    return new class {
        public function query($sql) { return $this; }
        public function prepare($sql) { return $this; }
        public function execute($params) {}
        public function fetchAll($mode) { return []; }
    };
}
$_GET = ['ay' => '2026-10'];
ob_start();
eval(substr($source, 5));
$html = ob_get_clean();
check(str_contains($html, 'Ekim 2026'), 'Valid month preserves the archive heading');
check(str_contains($html, 'Bu dönemde duyuru bulunamadı.'), 'Empty archive behavior is preserved');

function rules_url() { return '/rules'; }
function privacy_url() { return '/privacy'; }
function kvkk_url() { return '/kvkk'; }
function cookie_policy_url() { return '/cookies'; }
function is_admin() { return false; }
function t($key) { return $key; }

foreach ([
    '/announcement.php',
    '/announcement.php/" onmouseover="probe',
    '/announcement.php/<em>probe</em>',
    '/announcement.php/a&b',
    '/announcement.php/%22probe',
] as $path) {
    $_SERVER['REQUEST_URI'] = $path . '?sid=test';
    $CURRENT_SID = 'test';
    ob_start();
    ob_start();
    echo '<a href="/announcement.php?ay=2026-10#archive">archive</a>';
    echo '<form action="/announcement.php?ay=2026-10"></form>';
    require __DIR__ . '/../includes/cookie-notice.php';
    require __DIR__ . '/../includes/footer.php';
    $html = ob_get_clean();
    $expected = htmlspecialchars($path, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '?sid=test';
    check(str_contains($html, 'action="' . $expected . '"'), 'Generated form action encodes request path: ' . $path);
    check(!str_contains($html, '" onmouseover="'), 'Request path cannot create event-handler attributes');
    check(str_contains($html, 'href="/announcement.php?ay=2026-10&amp;sid=test#archive"'), 'Link query separators are HTML-encoded and fragments preserved');
    check(str_contains($html, 'action="/announcement.php?ay=2026-10&amp;sid=test"'), 'Existing form query separators are HTML-encoded');
    check(substr_count($html, 'name="sid" value="test"') === 3, 'URL-session hidden inputs remain present');
}
