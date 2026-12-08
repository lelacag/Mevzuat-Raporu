<?php
/** Run: php -n -d extension=pdo tools/test_homepage_performance.php (no database or session). */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

set_error_handler(function($severity, $message, $file, $line) {
    if (error_reporting() & $severity) throw new ErrorException($message, 0, $severity, $file, $line);
    return false;
});

function check(bool $result, string $label): void {
    if (!$result) throw new RuntimeException('FAIL: ' . $label);
    echo "PASS: $label\n";
}

$main_css = file_get_contents(__DIR__ . '/../assets/css/main.css');
check(!preg_match('/@import\s/i', $main_css), 'Main CSS does not create nested stylesheet requests');
$landing_css = file_get_contents(__DIR__ . '/../assets/css/landing-main.css');
check(!preg_match('/@import\s/i', $landing_css), 'Landing CSS does not create nested stylesheet requests');
check(strlen($landing_css) < strlen($main_css) / 2, 'Landing CSS is substantially smaller than shared CSS');

define('BASE_PATH', '/fixture');
$landing_header_source = file_get_contents(__DIR__ . '/../includes/landing_header.php');
$css_start = strpos($landing_header_source, '$main_css_path =');
$css_end = strpos($landing_header_source, '$profile_css_path =', $css_start);
$css_selection = str_replace('__DIR__', var_export(realpath(__DIR__ . '/../includes'), true), substr($landing_header_source, $css_start, $css_end - $css_start));
foreach (['page-landing-basic' => 'landing-main.css', 'login-page' => 'main.css', 'register-page' => 'main.css'] as $body_class => $expected_css) {
    $selected = (static function() use ($css_selection, $body_class) {
        $body_classes = [$body_class];
        $main_css_path = '';
        $main_css_ver = 0;
        eval($css_selection);
        return [$main_css_path, $main_css_ver];
    })();
    check(basename($selected[0]) === $expected_css && $selected[1] === filemtime($selected[0]), $body_class . ' selects the correct cache-versioned stylesheet');
}
check(str_contains($landing_header_source, 'basename($main_css_path)'), 'Landing header emits the selected stylesheet URL');
$inline_start = strpos($landing_header_source, '$inline_landing_css =');
$inline_end = strpos($landing_header_source, '$site_logo =', $inline_start);
$inline_source = str_replace('__DIR__', var_export(realpath(__DIR__ . '/../includes'), true), substr($landing_header_source, $inline_start, $inline_end - $inline_start));
$csp_nonce = 'fixture-nonce';
eval($inline_source);
$first_styles_start = strpos($landing_header_source, "<?php if (in_array('page-landing-basic', \$body_classes, true)): ?>", strpos($landing_header_source, '<head>'));
$first_styles_end = strpos($landing_header_source, '<?php if (!empty($extra_head))', $first_styles_start);
$first_styles = substr($landing_header_source, $first_styles_start, $first_styles_end - $first_styles_start);
$body_classes = ['page-landing-basic'];
$main_css_path = __DIR__ . '/../assets/css/landing-main.css';
ob_start();
eval('?>' . $first_styles);
$first_html = ob_get_clean();
foreach (['landing-main.css', 'icons.css', 'profile.css', 'post_comment.css', 'group_comment.css'] as $filename) {
    $css = file_get_contents(__DIR__ . '/../assets/css/' . $filename);
    check(!preg_match('~</style|@import~i', $css), $filename . ' is safe to inline without additional stylesheet requests');
    $css = str_replace(['../icons/', '../fonts/'], [BASE_PATH . '/assets/icons/', BASE_PATH . '/assets/fonts/'], $css);
    check(str_contains($first_html, '<style nonce="fixture-nonce">' . $css . '</style>'), $filename . ' is inlined with resolved asset URLs and CSP nonce');
}
check(substr_count($first_html, 'rel="stylesheet"') === 1 && str_contains($first_html, '/assets/css/logo-decoration.css'), 'Landing layout only requests the logo decoration stylesheet');
$body_classes = ['login-page'];
$main_css_path = __DIR__ . '/../assets/css/main.css';
$main_css_ver = filemtime($main_css_path);
$profile_css_ver = filemtime(__DIR__ . '/../assets/css/profile.css');
$post_comment_css_path = __DIR__ . '/../assets/css/post_comment.css';
$group_comment_css_path = __DIR__ . '/../assets/css/group_comment.css';
ob_start();
eval('?>' . $first_styles);
$login_styles = ob_get_clean();
check(substr_count($login_styles, 'rel="stylesheet"') === 6 && str_contains($login_styles, '/assets/css/main.css'), 'Login retains external stylesheets');
$late_styles_start = strpos($landing_header_source, "<?php if (in_array('page-landing-basic', \$body_classes, true)): ?>", $first_styles_end);
$late_styles_end = strpos($landing_header_source, "<?php if (!isset(\$_COOKIE['cookie_notice_accepted'])", $late_styles_start);
$late_styles = substr($landing_header_source, $late_styles_start, $late_styles_end - $late_styles_start);
$body_classes = ['page-landing-basic'];
ob_start();
eval('?>' . $late_styles);
$late_html = ob_get_clean();
foreach (['button-theme.css', 'accessibility.css'] as $filename) {
    $css = file_get_contents(__DIR__ . '/../assets/css/' . $filename);
    check(!preg_match('~</style|@import~i', $css), $filename . ' is safe to inline without additional stylesheet requests');
    $css = str_replace(['../icons/', '../fonts/'], [BASE_PATH . '/assets/icons/', BASE_PATH . '/assets/fonts/'], $css);
    check(str_contains($late_html, '<style nonce="fixture-nonce">' . $css . '</style>'), $filename . ' is inlined with resolved asset URLs and CSP nonce');
}
check(!str_contains($late_html, 'rel="stylesheet"'), 'Landing button and accessibility styles create no stylesheet requests');
$body_classes = ['register-page'];
ob_start();
eval('?>' . $late_styles);
check(substr_count(ob_get_clean(), 'rel="stylesheet"') === 2, 'Registration retains external button and accessibility styles');
$card_css_url = BASE_PATH . '/assets/css/post-card.css?v=' . filemtime(__DIR__ . '/../assets/css/post-card.css');
foreach (['header.php', 'landing_header.php'] as $header_name) {
    $header_source = file_get_contents(__DIR__ . '/../includes/' . $header_name);
    $styles_start = strpos($header_source, "<?php if (!isset(\$_COOKIE['cookie_notice_accepted'])");
    $head_end = strrpos($header_source, '</head>');
    check($styles_start !== false && $styles_start < $head_end, $header_name . ' discovers card and cookie styles in the head');
    $head_styles = substr($header_source, $styles_start, $head_end - $styles_start);
    check(!str_contains($header_source, 'href="<?= BASE_PATH ?>/assets/css/cookie-notice.css"'), $header_name . ' has no separate cookie stylesheet request');
    foreach (['new', 'accepted', 'rejected', 'url-session'] as $visitor) {
        $html = (static function() use ($head_styles, $visitor, $inline_landing_css) {
            $_COOKIE = match ($visitor) {
                'accepted' => ['cookie_notice_accepted' => '1'],
                'rejected' => ['cookie_notice_accepted' => '0'],
                default => [],
            };
            $GLOBALS['url_session_user_id'] = $visitor === 'url-session' ? 42 : null;
            $script = 'index.php';
            $__dispatch_file = '/fixture/index.php';
            $body_classes = ['page-landing-basic'];
            $csp_nonce = 'fixture-nonce';
            $viewer_theme_monochrome = false;
            $guest_profile_monochrome = false;
            ob_start();
            eval('?>' . $head_styles);
            return ob_get_clean();
        })();
        check(substr_count($html, $card_css_url) === ($header_name === 'header.php' ? 1 : 0), $header_name . ' loads card CSS in the expected form for ' . $visitor);
        $cookie_css = file_get_contents(__DIR__ . '/../assets/css/cookie-notice.css');
        check(str_contains($html, '<style nonce="fixture-nonce">' . $cookie_css . '</style>') === ($visitor === 'new'), $header_name . ' inlines CSP-safe cookie CSS only for visible notices: ' . $visitor);
        if ($header_name === 'landing_header.php') {
            foreach (['post-card.css', 'accessibility-fixes.css'] as $filename) {
                $css = file_get_contents(__DIR__ . '/../assets/css/' . $filename);
                check(!preg_match('~</style|@import~i', $css) && str_contains($html, '<style nonce="fixture-nonce">' . $css . '</style>'), $filename . ' is safely inlined for ' . $visitor);
            }
        }
    }
    $html = (static function() use ($head_styles, $inline_landing_css) {
        $_COOKIE = ['cookie_notice_accepted' => '1'];
        $script = 'login.php';
        $body_classes = ['login-page'];
        $csp_nonce = 'fixture-nonce';
        $viewer_theme_monochrome = false;
        $guest_profile_monochrome = false;
        ob_start();
        eval('?>' . $head_styles);
        return ob_get_clean();
    })();
    check(!str_contains($html, '/assets/css/post-card.css'), $header_name . ' does not load card CSS on pages without cards');
}
$_COOKIE = [];
unset($GLOBALS['url_session_user_id']);
foreach (['post-card.php', 'group-post-card.php', 'event-comment-post-card.php', 'event-card.php'] as $template_name) {
    $template_source = file_get_contents(__DIR__ . '/../templates/' . $template_name);
    check(!str_contains($template_source, '<link'), $template_name . ' does not emit a stylesheet in the body');
}

$queries = 0;
$expired = [];
function query($sql, $params = []) {
    $GLOBALS['queries']++;
    if (str_contains($sql, 'FROM users WHERE')) {
        check(str_contains($sql, 'is_online') && str_contains($sql, 'show_online_indicator'), 'Author presence and visibility are selected in the same batched query');
        $rows = [];
        foreach ($params as $id) {
            if ($id === 99) continue;
            $rows[] = [
                'id' => $id, 'username' => 'Author' . $id, 'profile_image' => null,
                'role' => $id === 3 ? 'admin' : ($id === 1 ? 'rookie' : 'member'),
                'is_approved' => $id === 1 || $id === 5 ? 0 : 1,
                'is_premium' => in_array($id, [2, 4, 6, 7]) ? 1 : 0,
                'premium_until' => $id === 4 ? '2000-01-01' : ($id === 6 ? '2099-01-01' : null),
            ];
        }
    } elseif (str_contains($sql, 'FROM user_badges')) {
        $rows = [
            ['user_id' => 2, 'slug' => 'high', 'name' => 'Highest', 'min_likes' => 100],
            ['user_id' => 2, 'slug' => 'low', 'name' => 'Lower', 'min_likes' => 1],
            ['user_id' => 5, 'slug' => 'yeni-gelen', 'name' => 'Rookie', 'min_likes' => 0],
        ];
        $rows = array_values(array_filter($rows, fn($row) => in_array($row['user_id'], $params)));
    } elseif (str_contains($sql, 'FROM user_custom_badges')) {
        check(!in_array(4, $params), 'Expired premium cannot receive a custom badge');
        $rows = [
            ['user_id' => 2, 'badge_text' => 'Latest', 'badge_color' => 'green'],
            ['user_id' => 2, 'badge_text' => 'Older', 'badge_color' => 'blue'],
        ];
        $rows = array_values(array_filter($rows, fn($row) => in_array($row['user_id'], $params)));
    } else {
        throw new RuntimeException('Unexpected query');
    }
    return new class($rows) {
        public function __construct(private array $rows) {}
        public function fetchAll($mode): array { return $this->rows; }
    };
}
function is_user_premium($id) { $GLOBALS['expired'][] = $id; return false; }

require __DIR__ . '/../modules/render.php';
$authors = get_post_card_authors(array_merge(range(1, 50), [2, 99]));
check($queries === 3, 'Fifty authors require only three batched queries');
check($authors[1]['rookie'] && $authors[5]['rookie'], 'Rookie roles and lifecycle badges are preserved');
check($authors[2]['tier']['name'] === 'Highest', 'Highest earned tier is displayed');
check($authors[2]['premium'] && $authors[3]['premium'] && $authors[6]['premium'], 'Lifetime, admin and dated premium remain active');
check(!$authors[4]['premium'] && $expired === [4], 'Expired premium keeps existing cleanup');
check($authors[2]['custom_badge']['badge_text'] === 'Latest', 'Most recent approved custom badge wins');
check($authors[99]['user'] === null && !$authors[99]['premium'], 'Deleted authors do not gain badges or premium');
get_post_card_authors([2, 4, 99]);
check($queries === 3 && $expired === [4], 'Repeated authors and missing users use request-local results');
get_post_card_authors([51]);
check($queries === 5, 'Only newly encountered authors are loaded');

// Isolate all disk-cache checks from the live application's cache.
$temp = tempnam('/tmp', 'homepage-cache-test-');
unlink($temp);
mkdir($temp, 0700);
putenv('TMPDIR=' . $temp);
check(sys_get_temp_dir() === $temp, 'Cache test uses an isolated temporary directory');
require __DIR__ . '/../modules/homepage_cache.php';
$dir = $temp . '/mevzuatraporu-homepage-' . substr(hash('sha256', realpath(__DIR__ . '/../modules')), 0, 16);
$keys = ['hit', 'empty', 'expire', 'failure'];
try {
    $calls = 0;
    $load = function() use (&$calls) { $calls++; return [['id' => 1, 'username' => '<Author>']]; };
    $first = remember_homepage_public_data('hit', $load);
    check(remember_homepage_public_data('hit', $load) === $first && $calls === 1, 'Warm cache preserves result shape without repeating the loader');
    $empty_calls = 0;
    $empty_load = function() use (&$empty_calls) { $empty_calls++; return []; };
    remember_homepage_public_data('empty', $empty_load);
    check(remember_homepage_public_data('empty', $empty_load) === [] && $empty_calls === 1, 'Empty results are cached');
    remember_homepage_public_data('expire', $load, 0);
    remember_homepage_public_data('expire', $load);
    check($calls === 3, 'Expired results are refreshed');
    try {
        remember_homepage_public_data('failure', function() { throw new RuntimeException('fixture query failure'); });
        throw new LogicException('Loader failure was swallowed');
    } catch (RuntimeException $e) {
        check($e->getMessage() === 'fixture query failure', 'Database errors propagate instead of being cached');
    }
    check(remember_homepage_public_data('failure', fn() => 42) === 42, 'Failed loaders leave the cache available for recovery');
} finally {
    foreach ($keys as $key) {
        $path = $dir . '/' . hash('sha256', $key) . '.json';
        if (is_file($path)) unlink($path);
    }
    if (is_dir($dir)) rmdir($dir);
    rmdir($temp);
}
