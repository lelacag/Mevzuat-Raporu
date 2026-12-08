<?php
/** CLI-only regression tests with mocked dependencies; no real database or session is used. */
namespace PasswordChangeTest;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use PDO;
use RuntimeException;

class Redirect extends RuntimeException {}
class RejectedCsrf extends RuntimeException {}

function get_current_user_id() { return 7; }
function generate_csrf_token() { return 'fixture-token'; }
function require_csrf() {
    if (($_POST['csrf_token'] ?? null) !== 'fixture-token') {
        throw new RejectedCsrf();
    }
}
function profile_url($username) { return '/test-user'; }
function profile_settings_tab_url($tab) { return '/test-user?tab=' . $tab; }
function header($value) { $GLOBALS['redirect'] = $value; }
function revoke_user_url_sessions($id) { $GLOBALS['revoked'][] = $id; }
function session_regenerate_id($delete_old) { $GLOBALS['regenerated'] = $delete_old; }
function query($sql, $params = []) {
    if (str_starts_with($sql, 'SELECT')) {
        if (!str_contains($sql, 'password_hash') || !str_contains($sql, 'deleted_at IS NULL') || $params !== [7]) {
            throw new RuntimeException('Credentials must be fetched for the current, non-deleted user.');
        }
        return new class {
            public function fetch($mode) {
                return ['id' => 7, 'username' => 'test-user', 'password_hash' => $GLOBALS['stored_hash']];
            }
        };
    }
    $GLOBALS['writes'][] = [$sql, $params];
}

define(__NAMESPACE__ . '\BASE_PATH', '');
$source = file_get_contents(__DIR__ . '/../password_change.php');
$source = preg_replace("~require_once __DIR__ \\. '/includes/[a-z_]+\\.php';~", '', $source);
$source = str_replace('exit;', 'throw new \\PasswordChangeTest\\Redirect();', $source);
$source = str_replace("function_exists('revoke_user_url_sessions')", "function_exists('PasswordChangeTest\\\\revoke_user_url_sessions')", $source);
$source = preg_replace('/^<\?php/', 'namespace PasswordChangeTest; use \\PDO;', $source);
$GLOBALS['stored_hash'] = password_hash('Current123!', PASSWORD_DEFAULT);
$GLOBALS['checks'] = 0;

function run_case($source, $post = null) {
    $_POST = $post ?? [];
    $_SESSION = [];
    $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
    $GLOBALS['writes'] = [];
    $GLOBALS['revoked'] = [];
    $GLOBALS['regenerated'] = false;
    $GLOBALS['redirect'] = null;
    $csrf_rejected = false;
    ob_start();
    try {
        eval($source);
    } catch (Redirect $e) {
    } catch (RejectedCsrf $e) {
        $csrf_rejected = true;
    } finally {
        $html = ob_get_clean();
    }
    return ['html' => $html, 'errors' => $errors ?? [], 'csrf_rejected' => $csrf_rejected];
}

function check($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
    $GLOBALS['checks']++;
}

set_error_handler(function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) { return false; }
    throw new \ErrorException($message, 0, $severity, $file, $line);
});

if (in_array($argv[1] ?? '', ['--render', '--render-error'], true)) {
    $post = ($argv[1] === '--render-error') ? [
        'csrf_token' => 'fixture-token', 'current_password' => 'Wrong123!',
        'new_password' => 'Replacement456!', 'new_password_confirm' => 'Replacement456!',
    ] : null;
    $html = run_case($source, $post)['html'];
    echo '<!doctype html><html lang="tr"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Password settings preview</title><style>';
    echo file_get_contents(__DIR__ . '/../assets/css/main.css');
    echo file_get_contents(__DIR__ . '/../assets/css/profile.css');
    echo '</style><body>' . $html . '</body></html>';
    exit;
}

$r = run_case($source);
check(str_contains($r['html'], 'name="csrf_token" value="fixture-token"'), 'Form must submit its CSRF token.');
check(!$GLOBALS['writes'], 'GET must not change the password.');
$dom = new \DOMDocument();
@$dom->loadHTML('<?xml encoding="UTF-8">' . $r['html']);
$xpath = new \DOMXPath($dom);
check($xpath->query('//h1')->length === 1, 'Page must have one main heading.');
check($xpath->query('//*[@style]')->length === 0, 'Page must not rely on CSP-blocked inline styles.');
check($xpath->query('//input[@type="password" and @required]')->length === 3, 'All password fields must remain required.');
foreach ($xpath->query('//label[@for]') as $label) {
    check($xpath->query('//input[@id="' . $label->getAttribute('for') . '"]')->length === 1, 'Labels must target inputs.');
}
check($xpath->query('//input[@autocomplete="current-password"]')->length === 1, 'Current password must support password managers.');
check($xpath->query('//input[@autocomplete="new-password"]')->length === 2, 'New passwords must support password managers.');
foreach ($xpath->query('//*[@aria-describedby]') as $field) {
    foreach (explode(' ', $field->getAttribute('aria-describedby')) as $id) {
        check($xpath->query('//*[@id="' . $id . '"]')->length === 1, 'Field descriptions must exist.');
    }
}
$valid = ['csrf_token' => 'fixture-token', 'current_password' => 'Current123!',
    'new_password' => 'Replacement456!', 'new_password_confirm' => 'Replacement456!'];

$r = run_case($source, $valid);
check(!$r['errors'] && count($GLOBALS['writes']) === 1, 'Correct current password must allow the change.');
[$sql, $params] = $GLOBALS['writes'][0];
check($sql === 'UPDATE users SET password_hash = ? WHERE id = ?' && $params[1] === 7, 'Update only the current user.');
check(password_verify($valid['new_password'], $params[0]), 'Store a valid hash of the new password.');
check(!password_verify($valid['current_password'], $params[0]), 'New hash must reject the old password.');
check($GLOBALS['revoked'] === [7] && $GLOBALS['regenerated'], 'Revoke URL sessions and regenerate the session.');
check($GLOBALS['redirect'] === 'Location: /test-user' && isset($_SESSION['flash']), 'Successful change must redirect with feedback.');

foreach ([
    ['current_password' => 'Wrong123!'],
    ['current_password' => ''],
    ['new_password_confirm' => 'Mismatch789!'],
    ['new_password' => 'Ab1', 'new_password_confirm' => 'Ab1'],
    ['new_password' => 'lowercase123', 'new_password_confirm' => 'lowercase123'],
    ['new_password' => 'Current123!', 'new_password_confirm' => 'Current123!'],
] as $overrides) {
    $r = run_case($source, array_replace($valid, $overrides));
    check(count($r['errors']) === 1 && !$GLOBALS['writes'], 'Invalid passwords must be rejected without writes.');
    check(!$GLOBALS['revoked'] && !$GLOBALS['regenerated'] && !$GLOBALS['redirect'], 'Rejected change must preserve sessions.');
    check(str_contains($r['html'], 'role="alert"'), 'Validation errors must be announced.');
    check(!str_contains($r['html'], 'value="Current123!"') && !str_contains($r['html'], 'value="Replacement456!"'), 'Never repopulate password values.');
    if (!isset($r['errors']['form'])) {
        check(str_contains($r['html'], 'aria-invalid="true"'), 'Invalid fields must be marked.');
    }
}
foreach ([null, 'invalid-token'] as $token) {
    $r = run_case($source, array_replace($valid, ['csrf_token' => $token]));
    check($r['csrf_rejected'] && !$GLOBALS['writes'], 'Missing or invalid CSRF must prevent changes.');
}

restore_error_handler();
echo 'PASS: ' . $GLOBALS['checks'] . " password-change checks.\n";
