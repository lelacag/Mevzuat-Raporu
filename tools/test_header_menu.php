<?php
/** CLI-only header regressions; no database or session. Run: php -n tools/test_header_menu.php */
namespace HeaderMenuTest;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function check($condition, $message) {
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

function get_unread_count($id) { return 3; }
function use_clean_urls() { return $GLOBALS['clean_urls']; }
function search_url() { return '/search.php'; }
function is_admin() { return $GLOBALS['admin']; }
function admin_has_perm($id, $permission) { return $GLOBALS['dashboard_permission']; }
function user_url($username) { return BASE_PATH . '/user/' . rawurlencode($username); }
function render_user_avatar($user, $size, $class, $link) {
    return '<span class="avatar-frame avatar-size-40"><span class="' . $class . ' avatar-fallback">E</span></span>';
}

define('BASE_PATH', '/app');
define('SITE_NAME', 'Mevzuat Raporu');
require_once __DIR__ . '/../includes/logo_decorations.php';
$source = file_get_contents(__DIR__ . '/../includes/header.php');
$start = strpos($source, '<header class="header-container">');
$end = strpos($source, '                    <?php' . "\n" . '                    // Show rookie', $start);
check($start !== false && $end !== false, 'Header template boundaries exist');
$header = substr($source, $start, $end - $start) . '</nav></div></div></header>';
$header = str_replace("__DIR__ . '/accessibility-menu.php'", '$accessibility_template', $header);

function render_header($header, $case) {
    $current_user_id = in_array($case, ['guest', 'hidden-guest']) ? null : 1;
    $current_user = ['username' => $case === 'long' ? str_repeat('username', 20) . '"><test>' : 'edmin'];
    if ($case === 'missing-username') {
        $current_user = [];
    }
    $hide_header_auth_links = $case === 'hidden-guest';
    $GLOBALS['admin'] = $case === 'admin';
    $GLOBALS['dashboard_permission'] = $case === 'permitted';
    $GLOBALS['clean_urls'] = $case !== 'legacy';
    $header_cta_html = '';
    $rps_unread_count = 0;
    $site_logo = '/assets/logo-green.svg';
    $site_logo_ver = 'fixture';
    $logo_decoration = null;
    $accessibility_template = __DIR__ . '/../includes/accessibility-menu.php';
    $accessibility_open = false;
    $accessibility_dark = false;
    $accessibility_size = 'normal';
    $accessibility_sizes = ['normal' => 100];
    $accessibility_options = ['dyslexia' => 'Disleksi yazı tipi', 'letter_spacing' => 'Harf aralığı', 'line_height' => 'Satır aralığı', 'dark_contrast' => 'Yüksek kontrastlı koyu görünüm', 'monochrome' => 'Siyah beyaz görünüm'];
    $accessibility_enabled = array_fill_keys(array_keys($accessibility_options), false);
    $csrf_token = 'test-token';
    $_SERVER['REQUEST_URI'] = '/app/test?x=1';
    $_GET['q'] = '"><test>';
    ob_start();
    eval('namespace HeaderMenuTest; ?>' . $header);
    return ob_get_clean();
}

if (isset($argv[1]) && str_starts_with($argv[1], '--render=')) {
    echo '<!doctype html><html lang="tr"><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><style>';
    foreach (['main.css', 'header-avatar.css', 'button-theme.css', 'accessibility.css', 'accessibility-fixes.css'] as $css) {
        echo file_get_contents(__DIR__ . '/../assets/css/' . $css);
    }
    echo '</style><body>' . render_header($header, substr($argv[1], 9)) . '</body></html>';
    exit;
}

foreach (['admin', 'permitted', 'member', 'guest', 'hidden-guest', 'missing-username', 'long', 'legacy'] as $case) {
    $html = render_header($header, $case);
    check(str_contains($html, 'class="site-logo" width="46" height="38"'), "$case: logo reserves its intrinsic aspect ratio before loading");
    $authenticated = !in_array($case, ['guest', 'hidden-guest']);
    check((strpos($html, '<details class="header-account-menu">') !== false) === $authenticated, "$case: authenticated account disclosure only");
    check(!preg_match('~<script\b|\bonclick=~i', $html), "$case: no JavaScript needed");
    check(strpos($html, 'value="&quot;&gt;&lt;test&gt;"') !== false, "$case: search value escaped");
    check(strpos($html, 'aria-label="Ara"') !== false, "$case: search has a label");
    check(strpos($html, 'id="mobile-menu-toggle" class="mobile-menu-toggle" aria-label=') !== false, "$case: mobile toggle is labelled");
    check(strpos($html, 'aria-controls="site-navigation"') !== false && strpos($html, 'id="site-navigation"') !== false, "$case: mobile toggle controls navigation");
    check(substr_count($html, '<a href="/app/tas-kagit-makas" class="mobile-menu-link mobile-only"><span class="menu-icon icon-rock-paper-scissors" aria-hidden="true"></span><span class="menu-label">Taş, Kâğıt, Makas</span></a>') === 1, "$case: mobile game link and icon appear once");
    check(strpos($html, 'action="/app/accessibility.php"') !== false && strpos($html, 'name="accessibility_return" value="/app/test?x=1"') !== false, "$case: accessibility settings use their own endpoint");
    foreach (['dyslexia', 'letter_spacing', 'line_height', 'dark_contrast', 'monochrome'] as $option) {
        check(strpos($html, 'value="' . $option . '" aria-pressed="false"') !== false, "$case: $option starts off");
        check(strpos($html, 'href="#accessibility-icon-' . $option . '"') !== false, "$case: $option has an icon");
    }
    $search = strpos($html, 'class="landing-header-center header-search"');
    $navigation = strpos($html, '<nav id="site-navigation"');
    $menu_links = strpos($html, '<div class="menu-links">');
    $accessibility = strpos($html, '<details class="accessibility-menu"');
    check($search < $accessibility && $accessibility < $navigation, "$case: accessibility menu remains available when navigation is closed");
    check(substr_count($html, '<details class="accessibility-menu"') === 1, "$case: one accessibility menu");
    check((strpos($html, '>Yönetim</a>') !== false) === in_array($case, ['admin', 'permitted']), "$case: dashboard permission preserved");
    if ($authenticated) {
        check(preg_match('~<summary class="header-user-link">\s*<span class="header-user-content">.*?<span class="header-account-chevron" aria-hidden="true"></span>\s*</span>\s*</summary>~s', $html) === 1, "$case: avatar, username and chevron share an inner layout container");
        $panel = strpos($html, '<div class="header-account-panel">');
        $account_menu = strpos($html, '<details class="header-account-menu">');
        check($accessibility < $account_menu, "$case: accessibility menu precedes account menu");
        $logout = strpos($html, '>Çıkış</a>');
        check($logout > $panel && substr_count($html, '>Çıkış</a>') === 1, "$case: logout inside account panel only");
        check(strpos($html, $case === 'legacy' ? '/app/logout.php' : '/app/cikis') !== false, "$case: logout route preserved");
        check((strpos($html, '>Profilim</a>') !== false) === ($case !== 'missing-username'), "$case: profile access preserved");
        check(strpos($html, '<details class="header-account-menu" open') === false, "$case: starts closed");
    } else {
        check((strpos($html, '>Giriş Yap</a>') !== false) === ($case === 'guest'), "$case: guest authentication links preserved");
        check((strpos($html, '>Kayıt Ol</a>') !== false) === ($case === 'guest'), "$case: guest registration preserved");
    }
    if ($case === 'long') {
        check(strpos($html, '&quot;&gt;&lt;test&gt;</span>') !== false, 'Username escaped');
    }
    if (in_array($case, ['admin', 'permitted'])) {
        check(strpos($html, '>Yönetim</a>') > $panel, "$case: management inside account panel");
    }
}
$theme_start = strpos($source, '$viewer_theme_monochrome =');
$theme_end = strpos($source, ';', $theme_start);
check($theme_start !== false && $theme_end !== false, 'Personal theme selection exists');
$theme_selection = substr($source, $theme_start, $theme_end - $theme_start + 1);
$guest_start = strpos($source, '$guest_profile_monochrome =');
$guest_end = strpos($source, ';', $guest_start);
check($guest_start !== false && $guest_end !== false, 'Guest profile theme selection exists');
$guest_selection = substr($source, $guest_start, $guest_end - $guest_start + 1);
$logo_start = strpos($source, '$site_logo =');
$logo_end = strpos($source, ';', $logo_start);
$logo_selection = substr($source, $logo_start, $logo_end - $logo_start + 1);
$classes_start = strpos($source, '$body_classes = [];');
$classes_end = strpos($source, 'if (!empty($is_in_app))', $classes_start);
$theme_classes = substr($source, $classes_start, $classes_end - $classes_start);
$styles_start = strpos($source, '<?php if ($viewer_theme_monochrome || $guest_profile_monochrome): ?>');
$styles_end = strpos($source, '<?php endif; ?>', $styles_start) + strlen('<?php endif; ?>');
$theme_styles = str_replace('__DIR__', var_export(dirname(__DIR__) . '/includes', true), substr($source, $styles_start, $styles_end - $styles_start));
$index = file_get_contents(__DIR__ . '/../index.php');
$home_start = strpos($index, '<div class="main-container');
$home_end = strpos($index, '<!-- Left Navigation Menu -->', $home_start);
$home_wrapper = substr($index, $home_start, $home_end - $home_start);
foreach ([
    [null, 'monochrome', false],
    [1, 'default', false],
    [1, 'monochrome', true],
    [1, '../../invalid', false],
] as [$current_user_id, $saved_theme, $expected]) {
    $current_user = ['profile_theme' => $saved_theme];
    eval($theme_selection);
    $guest_profile_monochrome_requested = false;
    eval($guest_selection);
    check($viewer_theme_monochrome === $expected, 'Only the authenticated viewer can select the personal theme');
    $accessibility_dark = false;
    $accessibility_enabled = ['dark_contrast' => false];
    eval($logo_selection);
    check($site_logo === ($expected ? '/assets/icons/logo-greened.svg' : '/assets/logo-green.svg'), 'Monochrome uses the transparent logo without changing the default logo');
    eval($theme_classes);
    check(in_array('user-theme-monochrome', $body_classes, true) === $expected, 'Header appearance follows the viewer, not the profile being visited');
    $monochrome_css_loaded = false;
    ob_start();
    eval('?>' . $theme_styles);
    $html = ob_get_clean();
    check($monochrome_css_loaded === $expected && str_contains($html, '/profile-themes/monochrome.css?v=') === $expected, 'Personal theme loads the cache-versioned stylesheet only when needed');
    ob_start();
    eval('?>' . $home_wrapper);
    $html = ob_get_clean();
    check(str_contains($html, 'profile-theme-monochrome') === $expected, 'Home feed inherits the authenticated viewer theme');
}
echo "PASS: personal header and home theme isolation\n";

foreach ([
    [null, true, true],
    [null, false, false],
    [1, true, false],
] as [$current_user_id, $guest_profile_monochrome_requested, $expected]) {
    $current_user = ['profile_theme' => 'default'];
    eval($theme_selection);
    eval($guest_selection);
    eval($logo_selection);
    eval($theme_classes);
    check($guest_profile_monochrome === $expected, 'Only guests inherit the profile header theme');
    check(in_array('guest-profile-monochrome', $body_classes, true) === $expected, 'Guest theme class is scoped');
    check(!in_array('user-theme-monochrome', $body_classes, true), 'Guest theme does not become a personal theme');
    check($site_logo === ($expected ? '/assets/icons/logo-greened.svg' : '/assets/logo-green.svg'), 'Guest header uses the matching logo');
    $monochrome_css_loaded = false;
    ob_start();
    eval('?>' . $theme_styles);
    $html = ob_get_clean();
    check($monochrome_css_loaded === $expected && str_contains($html, '/profile-themes/monochrome.css?v=') === $expected, 'Guest header loads the theme when required');
}
echo "PASS: guest profile header theme isolation\n";

$_SESSION = ['accessibility_dyslexia' => true, 'accessibility_monochrome' => true, 'accessibility_line_height' => 'true'];
require __DIR__ . '/../includes/accessibility.php';
check(in_array('accessibility-dyslexia', $accessibility_classes, true), 'Enabled font preference is applied');
check(in_array('accessibility-monochrome', $accessibility_classes, true), 'Enabled monochrome preference is applied independently');
check(!in_array('accessibility-line-height', $accessibility_classes, true), 'Non-boolean preference is not applied');
echo "PASS: header menu (8 cases)\n";
