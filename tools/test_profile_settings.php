<?php
/** CLI-only regression tests. All application dependencies are mocked; no DB or session is opened. */
namespace ProfileSettingsTest;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use PDO;
use RuntimeException;
use Throwable;
use finfo;

class Redirect extends RuntimeException {}
class RejectedCsrf extends RuntimeException {}
class PendingMigration extends \PDOException { protected $code = '42S22'; }
class Database {
    public bool $transaction = false;
    public array $writes = [];
    public array $committed = [];
    public function beginTransaction() { $this->transaction = true; }
    public function inTransaction() { return $this->transaction; }
    public function commit() { $this->committed = $this->writes; $this->transaction = false; }
    public function rollBack() { $this->writes = []; $this->transaction = false; }
}
function get_current_user_id() { return 7; }
function get_user($id) {
    return ['id' => 7, 'username' => 'test-user', 'bio' => 'Kayıtlı biyografi', 'profile_image' => null,
        'profile_theme' => $GLOBALS['profile_theme'],
        'email' => $GLOBALS['email'],
        'notify_by_email' => $GLOBALS['notify_by_email'], 'notify_on_mention' => 1, 'notify_on_reply' => 1,
        'notify_on_report' => 0, 'notify_on_system' => 1,
        'show_online_indicator' => $GLOBALS['show_online_indicator']];
}
function is_user_premium($id) { return $GLOBALS['premium']; }
function get_user_custom_badge($id) { return ['badge_text' => 'Kayıtlı rozet', 'badge_color' => '#3498db']; }
function generate_csrf_token() { return 'fixture-token'; }
function require_csrf() {
    if (($_POST['csrf_token'] ?? null) !== 'fixture-token') { throw new RejectedCsrf(); }
}
function profile_url($name) { return '/test-user'; }
function home_url() { return '/'; }
function render_user_avatar(...$args) { return '<span class="avatar-frame"><img class="profile-avatar profile-upload-preview" src="/assets/default-avatar.svg" alt="Test avatar"></span>'; }
function db_connect() { return $GLOBALS['db']; }
function query($sql, $params = []) {
    if (str_starts_with($sql, 'SELECT notify_on_games') && $GLOBALS['notify_on_games'] === null) {
        throw new RuntimeException('Simulated game preference failure');
    }
    if ($GLOBALS['notify_on_group_post'] === null && str_starts_with($sql, 'SELECT notify_on_group_post')) {
        throw new PendingMigration();
    }
    if (preg_match('/^(UPDATE|INSERT|DELETE)/', $sql)) {
        if (!empty($GLOBALS['fail_insert']) && str_starts_with($sql, 'INSERT')) { throw new RuntimeException('Simulated failure'); }
        $GLOBALS['db']->writes[] = [$sql, $params];
    }
    return new class($sql) {
        public function __construct(private string $sql) {}
        public function fetchColumn() {
            return str_starts_with($this->sql, 'SELECT notify_on_games')
                ? $GLOBALS['notify_on_games'] : $GLOBALS['notify_on_group_post'];
        }
        public function fetch($mode = null) {
            if (str_contains($this->sql, 'FOR UPDATE')) { return ['profile_image' => null]; }
            if (str_starts_with($this->sql, 'SHOW')) { return ['Field' => 'event_code']; }
            return ['event_code' => 'TEST77'];
        }
    };
}
function regenerate_event_code($id) {
    query('UPDATE users SET event_code = ? WHERE id = ?', ['NEW777', $id]);
    return 'NEW777';
}
function header($value, $replace = true, $status = null) { $GLOBALS['redirect'] = [$value, $status]; }

define('BASE_PATH', '');
define(__NAMESPACE__ . '\SMS_MODULE_ENABLED', true);
require_once __DIR__ . '/../modules/url_helpers.php';
require_once __DIR__ . '/../src/Router.php';
require __DIR__ . '/../src/routes.php';
$source = file_get_contents(__DIR__ . '/../profile_edit.php');
// Never load auth/config/DB/header/footer; exercise the real controller and template with stubs.
$source = preg_replace("~require_once __DIR__ \\. '/includes/[a-z_]+\\.php';~", '', $source);
$source = str_replace('exit;', 'throw new \\ProfileSettingsTest\\Redirect();', $source);
$source = preg_replace('/^<\?php/', 'namespace ProfileSettingsTest; use \\PDO; use \\RuntimeException; use \\Throwable; use \\finfo;', $source);

function run_case($source, $tab = 'profile', $post = null, $premium = true, $files = [], $fail = false, $show_indicator = '1', $params = [], $session_user = null, $email = 'member&profile@example.test', $notify_on_group_post = 0, $notify_on_games = 1, $notify_by_email = 1, $profile_theme = 'default') {
    $_GET = $params + (is_string($tab) && isset(profile_settings_tab_slugs()[$tab])
        ? ['settings_tab_slug' => profile_settings_tab_slugs()[$tab]] : ['tab' => $tab]);
    $_POST = $post ?? [];
    $_FILES = $files;
    $_REQUEST = array_merge($_GET, $_POST);
    $_SESSION = [];
    $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
    $GLOBALS['premium'] = $premium;
    $GLOBALS['show_online_indicator'] = $show_indicator;
    $GLOBALS['email'] = $email;
    $GLOBALS['notify_on_group_post'] = $notify_on_group_post;
    $GLOBALS['notify_on_games'] = $notify_on_games;
    $GLOBALS['notify_by_email'] = $notify_by_email;
    $GLOBALS['profile_theme'] = $profile_theme;
    $GLOBALS['url_session_user_id'] = $session_user;
    $GLOBALS['fail_insert'] = $fail;
    $GLOBALS['db'] = new Database();
    $GLOBALS['redirect'] = null;
    $csrf_token = 'fixture-token';
    $stopped = false;
    ob_start();
    try { eval($source); } catch (Redirect | RejectedCsrf $e) { $stopped = true; }
    $html = ob_get_clean();
    return ['html' => $html, 'errors' => $errors ?? [], 'writes' => $GLOBALS['db']->committed,
        'redirect' => $GLOBALS['redirect'], 'stopped' => $stopped, 'tab' => $active_tab ?? null];
}
function check($value, $message) {
    if (!$value) { throw new RuntimeException($message); }
    $GLOBALS['checks']++;
}

// Optional fixture output for isolated visual inspection; still CLI-only.
if (isset($argv[1]) && str_starts_with($argv[1], '--render=')) {
    echo run_case($source, substr($argv[1], 9))['html'];
    exit;
}
$GLOBALS['checks'] = 0;
foreach (['profile' => 'save_profile', 'notifications' => 'save_notifications', 'premium' => 'save_badge', 'account' => 'save_online_indicator'] as $tab => $action) {
    $_SERVER['REQUEST_URI'] = profile_settings_tab_url($tab);
    $route = $router->resolve(dirname(__DIR__));
    check($route['file'] === dirname(__DIR__) . '/profile_edit.php' && $route['params']['settings_tab_slug'] === profile_settings_tab_slugs()[$tab], "$tab clean path routes to settings");
    $r = run_case($source, $tab);
    check(!$r['writes'], "$tab GET must not write");
    check(substr_count($r['html'], '<h1 ') === 1, "$tab must have one page heading");
    check(substr_count($r['html'], 'aria-current="page"') === 1, "$tab must have one active tab");
    check(str_contains($r['html'], 'value="' . $action . '"') && str_contains($r['html'], 'action="' . profile_settings_tab_url($tab) . '"'), "$tab form action");
    if ($tab !== 'account') { check(str_contains($r['html'], profile_settings_tab_url($tab) . '" class="profile-settings-secondary">Vazgeç'), "$tab discard must reload itself"); }
    $dom = new \DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $r['html']);
    $xp = new \DOMXPath($dom);
    check($xp->query('//form//form')->length === 0, "$tab nested forms");
    foreach ($xp->query('//label[@for]') as $label) {
        /** @var \DOMElement $label */
        check($xp->query('//*[@id="' . $label->getAttribute('for') . '"]')->length === 1, "$tab label target");
    }
    if ($tab === 'premium') {
        check($xp->evaluate('string((//form)[1]//button[1]/@name)') !== 'preview_badge', 'Enter should save, not preview');
    }
}
$r = run_case($source, 'premium', null, false);
check($r['tab'] === 'profile' && !str_contains($r['html'], '>Premium<'), 'Premium hidden for ordinary user');
check(run_case($source, ['invalid'])['tab'] === 'profile', 'Malformed GET tab fallback');
check(run_case($source, null, params: ['tab' => 'account'])['redirect'] === ['Location: /profil/duzenle/tab/hesap', 302], 'Old account bookmark redirects to Hesap');
check(run_case($source, null, params: ['tab' => 'account', 'sid' => 'valid.token'], session_user: 7)['redirect'] === ['Location: /profil/duzenle/tab/hesap?sid=valid.token', 302], 'Legacy redirect preserves validated URL session');
check(run_case($source, null, params: ['tab' => 'account', 'sid' => 'invalid.token'])['redirect'] === ['Location: /profil/duzenle/tab/hesap', 302], 'Legacy redirect drops unvalidated URL session');
check(run_case($source, 'account', params: ['tab' => 'profile'])['redirect'] === ['Location: /profil/duzenle/tab/hesap', 302], 'Path takes precedence over query tab');
$base = ['csrf_token' => 'fixture-token'];
$cases = [
    [['action' => 'save_profile', 'bio' => str_repeat('ş', 500)], 1, 'UPDATE users SET bio'],
    [['action' => 'save_profile', 'bio' => str_repeat('ş', 501)], 0, null],
    [['action' => 'save_profile', 'bio' => ['invalid']], 0, null],
    [['action' => 'save_notifications'], 1, 'UPDATE users SET notify_by_email'],
    [['action' => 'save_notifications', 'notify_by_email' => ['invalid']], 0, null],
    [['action' => 'save_notifications', 'notify_on_group_post' => ['invalid']], 0, null],
    [['action' => 'save_notifications', 'notify_on_games' => ['invalid']], 0, null],
    [['action' => 'save_online_indicator', 'show_online_indicator' => ['invalid']], 0, null],
    [['action' => 'save_badge', 'custom_badge' => str_repeat('ğ', 20), 'badge_color' => '#2ecc71'], 2, 'DELETE FROM user_custom_badges'],
    [['action' => 'save_badge', 'custom_badge' => str_repeat('ğ', 21), 'badge_color' => '#2ecc71'], 0, null],
    [['action' => 'save_badge', 'custom_badge' => '', 'badge_color' => '#2ecc71'], 1, 'DELETE FROM user_custom_badges'],
    [['action' => 'save_badge', 'custom_badge' => 'New', 'badge_color' => '#2ecc71', 'preview_badge' => '1'], 0, null],
    [['action' => 'save_badge', 'custom_badge' => 'New', 'badge_color' => 'invalid'], 0, null],
    [['action' => 'regenerate_event_code'], 1, 'UPDATE users SET event_code'],
    [['action' => 'invalid'], 0, null],
    [['action' => ['invalid']], 0, null],
    [[], 0, null],
];
foreach ($cases as [$post, $count, $sql]) {
    $r = run_case($source, 'profile', $post + $base);
    check(count($r['writes']) === $count, 'Unexpected writes: ' . json_encode($post));
    if ($sql) {
        check(str_starts_with($r['writes'][0][0], $sql), 'Cross-tab write');
        check(($r['redirect'][1] ?? null) === 303, 'Save must redirect with 303');
        check($r['redirect'][0] === 'Location: ' . profile_settings_tab_url($r['tab']), 'Save must stay on its own clean tab');
    }
}
foreach ([[], ['csrf_token' => []], ['csrf_token' => 'bad']] as $invalid) {
    $r = run_case($source, 'profile', $invalid + ['action' => 'save_profile', 'bio' => 'attempt']);
    check(!$r['writes'], 'Invalid CSRF must not write');
}
$badge = ['action' => 'save_badge', 'custom_badge' => 'New', 'badge_color' => '#2ecc71'] + $base;
check(!run_case($source, 'premium', $badge, false)['writes'], 'Forged premium request must not write');
check(!run_case($source, 'premium', $badge, true, [], true)['writes'], 'Badge insert failure must roll back deletion');
$file = ['name' => 'large.png', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0, 'type' => 'image/png'];
$r = run_case($source, 'profile', ['action' => 'save_profile', 'bio' => 'Keep this text'] + $base, true, ['profile_image' => $file]);
check(!$r['writes'] && isset($r['errors']['profile_image']), 'Upload errors must prevent profile writes');
check(str_contains($r['html'], 'Keep this text'), 'Failed save must retain entered text');
$r = run_case($source, 'notifications', ['action' => 'save_notifications'] + $base);
check($r['writes'][0][1] === [0, 0, 0, 0, 0, 0, 0, 7], 'All-off notification save');
$r = run_case($source, 'notifications', ['action' => 'save_notifications', 'notify_by_email' => '1', 'notify_on_group_post' => '1'] + $base);
check($r['writes'][0][1] === [1, 0, 0, 0, 0, 0, 1, 7], 'Group email preference is saved for the authenticated user');
foreach ([0, 1] as $value) {
    $r = run_case($source, 'notifications', notify_on_games: $value);
    check((bool)preg_match('/name="notify_on_games"[^>]*\bchecked\b/', $r['html']) === (bool)$value, 'Notifications reflect the stored game email preference');
}
$r = run_case($source, 'notifications', ['action' => 'save_notifications', 'notify_on_games' => '1'] + $base, notify_on_games: null);
check(!$r['writes'] && isset($r['errors']['form']) && !str_contains($r['html'], 'name="notify_on_games"'),
    'Unavailable game preference is reported and cannot overwrite notification settings');
$r = run_case($source, 'notifications', ['action' => 'save_notifications', 'notify_by_email' => '1', 'notify_on_games' => '1'] + $base);
check($r['writes'][0][1] === [1, 0, 0, 0, 0, 1, 0, 7], 'Game email preference is saved independently for the authenticated user');
$r = run_case($source, 'notifications', notify_by_email: 0);
check(!preg_match('/name="notify_by_email"[^>]*\bchecked\b/', $r['html'])
    && preg_match('/name="notify_on_games"[^>]*\bchecked\b/', $r['html']),
    'Game emails remain enabled in settings when other emails are disabled');
$sublist_start = strpos($r['html'], 'class="checkbox-sublist"');
$sublist_end = strpos($r['html'], '</div>', $sublist_start);
check(strpos($r['html'], 'name="notify_on_games"') > $sublist_end
    && str_contains($r['html'], 'id="game-notifications-hint"'),
    'Independent game preference is outside the general email sublist and explains its opt-out');
$r = run_case($source, 'notifications', ['action' => 'save_notifications', 'notify_on_games' => '1', 'notify_on_mention' => '1', 'notify_on_system' => '1'] + $base);
check($r['writes'][0][1] === [0, 1, 0, 0, 1, 1, 0, 7],
    'Saving independent game emails preserves submitted non-game preferences with general emails off');
foreach ([0, 1] as $value) {
    $r = run_case($source, 'notifications', notify_on_group_post: $value);
    check((bool)preg_match('/name="notify_on_group_post"[^>]*\bchecked\b/', $r['html']) === (bool)$value, 'Notifications reflect the stored group email preference');
}
$r = run_case($source, 'notifications', ['action' => 'save_notifications', 'notify_by_email' => '1'] + $base, notify_on_group_post: null);
check($r['writes'][0][1] === [1, 0, 0, 0, 0, 0, 7], 'Existing email preferences remain savable before group migration');
check(str_contains(run_case($source, 'account')['html'], 'member&amp;profile@example.test'), 'Account shows the escaped email');
check(str_contains(run_case($source, 'account', email: null)['html'], 'Hesabınıza kayıtlı e-posta adresi yok.'), 'Account explains when there is no email');
check(!str_contains(run_case($source, 'profile')['html'], '@example.test'), 'Email is not shown on the profile settings tab');
foreach ([0, 1] as $value) {
    $r = run_case($source, 'account', show_indicator: (string)$value);
    check((bool)preg_match('/id="show_online_indicator"[^>]*\bchecked\b/', $r['html']) === (bool)$value, 'Account checkbox reflects the stored preference');
    $post = ['action' => 'save_online_indicator'] + $base + ($value ? ['show_online_indicator' => '1'] : []);
    $r = run_case($source, 'account', $post + ['user_id' => '99']);
    check($r['writes'] === [['UPDATE users SET show_online_indicator = ? WHERE id = ?', [$value, 7]]], 'Only the authenticated account preference is written');
    check($r['redirect'] === ['Location: /profil/duzenle/tab/hesap', 303], 'Saving preference returns to Hesap');
}
check(!run_case($source, 'account', ['action' => 'save_online_indicator'])['writes'], 'Indicator save requires CSRF protection');

foreach (['default', 'monochrome'] as $theme) {
    $r = run_case($source, 'profile', premium: false, profile_theme: $theme);
    check((bool)preg_match('/<option value="' . $theme . '" selected>/', $r['html']), 'Ordinary users see their saved theme selected');
    $r = run_case($source, 'profile', ['action' => 'save_profile', 'bio' => 'New bio', 'profile_theme' => $theme, 'user_id' => '99'] + $base, premium: false);
    check($r['writes'] === [['UPDATE users SET bio = ?, profile_image = ?, profile_theme = ? WHERE id = ?', ['New bio', null, $theme, 7]]],
        'Theme is saved with the profile only for the authenticated user');
    check($r['redirect'] === ['Location: /profil/duzenle/tab/profil', 303], 'Theme save returns to the profile settings tab');
}
foreach (['unknown', '../../file', ['monochrome'], null] as $invalid_theme) {
    $r = run_case($source, 'profile', ['action' => 'save_profile', 'bio' => 'New bio', 'profile_theme' => $invalid_theme] + $base);
    check(!$r['writes'] && isset($r['errors']['profile_theme']), 'Invalid theme is rejected without changing the profile');
    check(str_contains($r['html'], 'href="#profile_theme"') && str_contains($r['html'], 'id="profile-theme-error"'), 'Theme errors are linked to the selector');
}
$r = run_case($source, 'profile', ['action' => 'save_profile', 'bio' => str_repeat('a', 501), 'profile_theme' => 'monochrome'] + $base);
check(!$r['writes'] && str_contains($r['html'], '<option value="monochrome" selected>'), 'Failed profile validation retains the chosen theme');
$r = run_case($source, 'profile', ['action' => 'save_profile', 'bio' => 'Old form'] + $base, profile_theme: 'monochrome');
check($r['writes'][0][1] === ['Old form', null, 'monochrome', 7], 'Older profile forms preserve the stored theme');
$r = run_case($source, 'profile', ['action' => 'save_profile', 'bio' => 'New bio', 'profile_theme' => 'monochrome']);
check(!$r['writes'], 'Theme changes require CSRF protection');
echo 'PASS: ' . $GLOBALS['checks'] . " isolated profile-settings checks; no live database used.\n";