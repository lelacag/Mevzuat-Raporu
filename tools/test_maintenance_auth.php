<?php
/** CLI-only regression tests; authentication dependencies are mocked. */
namespace MaintenanceAuthTest;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function is_logged_in() { return $GLOBALS['logged_in']; }
function is_admin() { return $GLOBALS['admin']; }
function get_current_user_id() { return 7; }
function generate_csrf_token() { return $_SESSION['csrf_token'] = 'session-csrf'; }
function verify_csrf_token($token) { return $token === 'session-csrf'; }

$cases = [
    'anonymous' => [false, false, 'GET', null, 403, 'Administrator login required.'],
    'non-admin' => [true, false, 'GET', null, 403, 'Administrator login required.'],
    'url-session-only' => [false, true, 'GET', null, 403, 'Administrator login required.'],
    'admin-read' => [true, true, 'GET', null, 200, 'READ_ALLOWED'],
    'confirmation' => [true, true, 'GET', null, 200, 'Run maintenance action'],
    'missing-csrf' => [true, true, 'POST', null, 403, 'Invalid CSRF token.'],
    'wrong-csrf' => [true, true, 'POST', 'wrong', 403, 'Invalid CSRF token.'],
    'array-csrf' => [true, true, 'POST', ['session-csrf'], 403, 'Invalid CSRF token.'],
    'query-csrf' => [true, true, 'POST', null, 403, 'Invalid CSRF token.'],
    'valid-post' => [true, true, 'POST', 'session-csrf', 200, 'WRITE_ALLOWED'],
    'unsupported-method' => [true, true, 'PUT', 'session-csrf', 405, 'Method not allowed.'],
];

if (isset($argv[1])) {
    [$GLOBALS['logged_in'], $GLOBALS['admin'], $method, $token] = $cases[$argv[1]];
    $_SESSION = ['csrf_token' => 'session-csrf'];
    $_POST = $token === null ? [] : ['csrf_token' => $token];
    $_GET = ['csrf_token' => 'session-csrf', 'sid' => 'not-a-csrf-token'];
    $_SERVER['REQUEST_METHOD'] = $method;
    http_response_code(200);
    register_shutdown_function(function () {
        echo "\nSTATUS=" . http_response_code();
    });
    $source = file_get_contents(__DIR__ . '/../includes/maintenance_auth.php');
    $source = str_replace("require_once __DIR__ . '/auth.php';", '', $source, $count);
    if ($count !== 1) {
        throw new \RuntimeException('Authentication dependency fixture no longer matches');
    }
    eval('namespace MaintenanceAuthTest; ' . substr($source, 5));
    if ($argv[1] === 'admin-read') {
        echo 'READ_ALLOWED';
        exit;
    }
    maintenance_require_post(['action' => 'reset']);
    echo 'WRITE_ALLOWED';
    exit;
}

foreach ($cases as $name => $case) {
    $output = [];
    $status = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($name) . ' 2>/dev/null', $output, $status);
    $text = implode("\n", $output);
    if ($status !== 0 || strpos($text, 'STATUS=' . $case[4]) === false || strpos($text, $case[5]) === false
        || ($case[4] !== 200 && strpos($text, 'WRITE_ALLOWED') !== false)) {
        throw new \RuntimeException('Failed: ' . $name);
    }
    if ($name === 'confirmation' && (strpos($text, 'name="csrf_token" value="session-csrf"') === false
        || strpos($text, 'method="post" action="?"') === false || strpos($text, 'WRITE_ALLOWED') !== false)) {
        throw new \RuntimeException('Confirmation form is not safely wired');
    }
    echo "PASS: $name\n";
}
