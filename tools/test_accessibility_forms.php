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
eval('namespace { function canonical_url() { return "https://example.test/"; } }');
function kvkk_url() { return '/kvkk'; }
function t($key) { return $key; }
function render_captcha(?string $error = null) {
    $GLOBALS['captcha_error'] = $error;
    echo '<input id="captcha" name="captcha">';
}
function get_relevant_posts_paginated($viewer, $limit, $after) {
    $GLOBALS['pagination_count'] = ($GLOBALS['pagination_count'] ?? 0) + 1;
    $GLOBALS['pagination_call'] = ['general', $viewer, $limit, $after];
    return ['has_next' => true, 'last_id' => 20, 'posts' => []];
}
function get_followed_posts_paginated($viewer, $limit, $after, $before) {
    $GLOBALS['pagination_count'] = ($GLOBALS['pagination_count'] ?? 0) + 1;
    $GLOBALS['pagination_call'] = ['followed', $viewer, $limit, $after, $before];
    return ['has_next' => true, 'last_id' => 20, 'has_prev' => true, 'first_id' => 30, 'posts' => []];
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
    check($xpath->query('//form//button[@type="submit" and normalize-space()]')->length > 0, "$file has a visible submit button");
}

foreach (['header.php', 'landing_header.php'] as $file) {
    $header = file_get_contents(__DIR__ . '/../includes/' . $file);
    check((bool)preg_match('~<form(?:(?!</form>).)*class="landing-search-form[^"]*"(?:(?!</form>).)*<button\\s+type="submit"[^>]*>Ara</button>(?:(?!</form>).)*</form>~s', $header), "$file search has a visible submit button");
}

$notification_source = file_get_contents(__DIR__ . '/../notification.php');
$action_start = strpos($notification_source, '<?php if ($action_button_label): ?>');
$action_end = strpos($notification_source, '<?php endif; ?>', $action_start);
check($action_start !== false && $action_end !== false, 'Notification action controls exist');
$notification_actions = substr($notification_source, $action_start, $action_end - $action_start + strlen('<?php endif; ?>'));
foreach ([
    [null, null, 'Okundu olarak İşaretle'],
    [null, '2026-01-01', 'Bildirimi Aç'],
    ['Daveti Kabul Et', null, 'Daveti Kabul Et'],
] as [$action_button_label, $read_at, $expected]) {
    $notification = ['read_at' => $read_at];
    ob_start();
    eval('namespace AccessibilityFormsTest; ?>' . $notification_actions);
    $html = ob_get_clean();
    $dom = new \DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xpath = new \DOMXPath($dom);
    $buttons = $xpath->query('//button[@type="submit"]');
    check($buttons->length === 1 && trim($buttons->item(0)->textContent) === $expected, 'Every notification state has a visible action button');
}

$landing_header = file_get_contents(__DIR__ . '/../includes/landing_header.php');
$metadata_start = strpos($landing_header, "<?php if (function_exists('canonical_url')):");
$metadata_end = strpos($landing_header, '<?php if (!empty($META_DESCRIPTION)):', $metadata_start);
check($metadata_start !== false && $metadata_end !== false && $metadata_end < strpos($landing_header, '</head>'), 'Landing pagination metadata is in the head');
$metadata = substr($landing_header, $metadata_start, $metadata_end - $metadata_start);
foreach ([
    [['has_next' => true, 'last_id' => '42'], ['/?after=42'], []],
    [['has_next' => true, 'last_id' => '20', 'has_prev' => true, 'first_id' => '30'], ['/?after=20'], ['/?before=30']],
    [['has_prev' => true, 'first_id' => '30'], [], ['/?before=30']],
] as [$pagination, $next, $prev]) {
    ob_start();
    eval('namespace AccessibilityFormsTest; ?>' . $metadata);
    $html = ob_get_clean();
    preg_match_all('~<link rel="(next|prev)" href="([^"]+)">~', $html, $matches, PREG_SET_ORDER);
    $links = ['next' => [], 'prev' => []];
    foreach ($matches as $match) {
        $links[$match[1]][] = $match[2];
    }
    check($links['next'] === $next && $links['prev'] === $prev, 'Landing metadata follows pagination cursors without duplicates');
    check(substr_count($html, 'rel="canonical"') === 1, 'Landing metadata includes one canonical link');
}

$index_source = file_get_contents(__DIR__ . '/../index.php');
$callback_start = strpos($index_source, '$prepare_head_pagination =');
$callback_end = strpos($index_source, "require_once __DIR__ . '/includes/header.php';", $callback_start);
check($callback_start !== false && $callback_end !== false, 'Authenticated pagination is prepared before the head');
eval('namespace AccessibilityFormsTest; ' . substr($index_source, $callback_start, $callback_end - $callback_start));
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/akis/kuyruk?after=40';
$_GET = ['after' => '40'];
$head_pagination = $prepare_head_pagination(7);
check($GLOBALS['pagination_call'] === ['followed', 7, 40, '40', null], 'Followed feed metadata uses the same cursor as the feed');
$feed_start = strpos($index_source, '// Use relevance-based feed for logged-in users');
$feed_end = strpos($index_source, '$posts = $pagination', $feed_start);
check($feed_start !== false && $feed_end !== false, 'Feed pagination selection exists');
$feed = 'followed';
$user_id = 7;
$posts_limit = 40;
$after = '40';
$before = null;
$queries_before_render = $GLOBALS['pagination_count'];
eval('namespace AccessibilityFormsTest; ' . substr($index_source, $feed_start, $feed_end - $feed_start));
check($pagination === $head_pagination['data'] && $GLOBALS['pagination_count'] === $queries_before_render, 'Feed reuses head pagination without querying or publishing scheduled posts twice');
$header = file_get_contents(__DIR__ . '/../includes/header.php');
$metadata_start = strpos($header, '<?php if (!empty($head_pagination)): ?>');
$metadata_end = strpos($header, '<link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/button-theme.css', $metadata_start);
check($metadata_start !== false && $metadata_end !== false && $metadata_end < strrpos($header, '</head>'), 'Authenticated pagination metadata is in the head');
ob_start();
eval('namespace AccessibilityFormsTest; ?>' . substr($header, $metadata_start, $metadata_end - $metadata_start));
$html = ob_get_clean();
check(substr_count($html, 'rel="prev"') === 1 && str_contains($html, '/akis/kuyruk?feed=followed&amp;before=30'), 'Followed feed emits one previous link');
check(substr_count($html, 'rel="next"') === 1 && str_contains($html, '/akis/kuyruk?feed=followed&amp;after=20'), 'Followed feed emits one next link');
$_GET = ['before' => '30'];
$head_pagination = $prepare_head_pagination(7);
check($GLOBALS['pagination_call'] === ['followed', 7, 40, null, '30'], 'Followed feed forwards the previous-page cursor');
$_GET = ['feed' => 'general', 'after' => '20'];
$head_pagination = $prepare_head_pagination(7);
check($GLOBALS['pagination_call'] === ['general', 7, 40, '20'], 'Explicit feed selection overrides the followed-feed path');
$_SERVER['REQUEST_URI'] = '/';
$_GET = [];
$head_pagination = $prepare_head_pagination(7);
check($GLOBALS['pagination_call'] === ['general', 7, 40, null] && empty($head_pagination['data']['has_prev']), 'General feed preserves its existing one-way pagination');
check($prepare_head_pagination(null) === null, 'Guest requests do not query authenticated pagination');
$_SERVER['REQUEST_URI'] = '/bulk-optout';
check($prepare_head_pagination(7) === null, 'Non-feed routes do not query authenticated pagination');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/';
check($prepare_head_pagination(7) === null, 'POST processing keeps pagination after the action');

$footer = file_get_contents(__DIR__ . '/../includes/footer.php');
$rewrite_start = strpos($footer, '$html = preg_replace_callback(');
$rewrite_end = strpos($footer, '// Inject hidden sid input into forms', $rewrite_start);
check($rewrite_start !== false && $rewrite_end !== false, 'URL-session link rewriting exists');
$sid = 'fixture-session';
$html = '<link rel="canonical" href="https://example.test/"><link rel="next" href="/akis/kuyruk?feed=followed&amp;after=20"><link rel="prev" href="/akis/kuyruk?feed=followed&amp;before=30">';
eval('namespace AccessibilityFormsTest; ' . substr($footer, $rewrite_start, $rewrite_end - $rewrite_start));
check(str_contains($html, 'href="https://example.test/"'), 'Absolute canonical URL does not expose the URL session');
check(str_contains($html, 'after=20&amp;sid=fixture-session') && str_contains($html, 'before=30&amp;sid=fixture-session'), 'Pagination links retain the URL session');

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
