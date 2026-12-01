<?php
/** Run: php tools/test_accessibility_forms.php. Controllers run with mocked dependencies; no DB writes. */
namespace AccessibilityFormsTest;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', '');
define('SITE_NAME', 'Test');
define('MIN_PASSWORD_LENGTH', 8);

function get_current_user_id() { return null; }
function generate_csrf_token() { return 'fixture-token'; }
function verify_csrf_token($token) { return $token === 'fixture-token'; }
function sanitize_input($value) { return trim($value); }
function verify_captcha($input, $token) {
    return ['valid' => $input === 'valid', 'error' => 'Incorrect code <test>'];
}
function check_rate_limit(...$args) { return true; }
function rules_url() { return '/kurallar'; }
function privacy_url() { return '/gizlilik'; }
function kvkk_url() { return '/kvkk'; }
function t($key) { return $key; }
function render_captcha(?string $error = null) {
    $GLOBALS['captcha_error'] = $error;
    echo '<input id="captcha" name="captcha">';
}

function render_form(string $file, array $post = []): \DOMXPath {
    $source = file_get_contents(__DIR__ . '/../' . $file);
    $source = preg_replace("~(?:require_once|include) __DIR__ \\. '/includes/[^']+\\.php';~", '', $source);
    $_SESSION = $_GET = [];
    $_POST = $post;
    $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
    $_SERVER['REQUEST_URI'] = '/test-form';
    $csp_nonce = $csrf_token = 'fixture-token';
    $GLOBALS['captcha_error'] = null;
    ob_start();
    try {
        eval('namespace AccessibilityFormsTest; ?>' . $source);
        $html = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    $dom = new \DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new \DOMXPath($dom);
}

function check(bool $condition, string $message): void {
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

foreach (['login.php', 'register.php'] as $file) {
    $xpath = render_form($file);
    check($xpath->query('//main[@id="site-content"][@tabindex="-1"]//h1')->length === 1, "$file has a focusable main landmark with a page heading");
    check($xpath->query('//*[@aria-invalid="true"]')->length === 0, "$file does not mark untouched fields invalid");
}

$post = ['csrf_token' => 'fixture-token', 'captcha' => 'valid', 'username' => 'test-user', 'email' => 'test@example.test', 'password' => 'password123'];
foreach (['username' => 'ab', 'password' => 'short', 'email' => 'invalid-email'] as $field => $invalid) {
    $xpath = render_form('register.php', array_replace($post, [$field => $invalid]));
    check($xpath->query('//input[@id="' . $field . '"][@aria-invalid="true"]')->length === 1, "$field validation identifies the invalid input");
    check($xpath->query('//input[@id="' . $field . '"][contains(@aria-describedby, "register-' . $field . '-error")]')->length === 1, "$field references its correction message");
    check($xpath->query('//*[@id="register-' . $field . '-error"]')->length === 1, "$field correction message exists");
    check($xpath->query('//*[@id="register-errors"]//a[@href="#' . $field . '"]')->length === 1, "$field is linked from the error summary");
    check($xpath->query('//*[@id="register-errors"][@tabindex="-1"][@autofocus]')->length === 1, 'Invalid submissions focus the error summary without scripts');
    check($xpath->query('//input[@id="password"][@value]')->length === 0, 'Password is never echoed back');
}

render_form('register.php', array_replace($post, ['captcha' => 'incorrect']));
check($GLOBALS['captcha_error'] === 'CAPTCHA verification failed: Incorrect code <test>', 'CAPTCHA receives its own validation error');
$xpath = render_form('login.php', ['csrf_token' => 'invalid']);
check($xpath->query('//input[@id="username" or @id="password"][@aria-describedby="login-errors"]')->length === 2, 'Login fields reference the generic error without falsely blaming either credential');
check($xpath->query('//*[@id="login-errors"][@role="alert"]//li')->length === 1, 'Login error summary exposes its message');
check($xpath->query('//*[@id="login-errors"][@tabindex="-1"][@autofocus]')->length === 1, 'Login errors receive native focus');

echo "PASS: accessible form landmarks and field-linked server validation\n";
