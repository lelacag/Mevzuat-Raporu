<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', '/site');
$pdo = null;
$test_admin = true;
$test_permissions = [];
$test_defters = true;

function is_admin() { return $GLOBALS['test_admin']; }
function admin_has_perm($user, $permission) { return in_array($permission, $GLOBALS['test_permissions'], true); }
function defters_enabled($pdo) { return $GLOBALS['test_defters']; }
function community_cards_enabled() { return false; }
function t($key) { return 'Roller & İzinler'; }
function query($sql) {
    return new class(strpos($sql, 'FROM posts') !== false ? 3 : 15) {
        private $count;
        public function __construct($count) { $this->count = $count; }
        public function fetch() { return ['count' => $this->count]; }
    };
}
function check_admin_nav($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
function render_admin_nav($uri, $section = '') {
    global $pdo;
    $_SERVER['REQUEST_URI'] = $uri;
    $_GET = $section === '' ? [] : ['section' => $section];
    $is_active = 'unchanged';
    ob_start();
    include __DIR__ . '/../admin/_nav.php';
    $html = ob_get_clean();
    check_admin_nav($is_active === 'unchanged', 'Navigation must not overwrite caller variables');
    return $html;
}
function check_active_link($html, $href) {
    preg_match_all('/<a href="([^"]*)" class="active"(?: aria-current="page")?>/', $html, $matches);
    check_admin_nav(count($matches[1]) === 1, 'Expected exactly one current navigation link');
    check_admin_nav(html_entity_decode($matches[1][0], ENT_QUOTES, 'UTF-8') === BASE_PATH . '/admin/' . $href, 'Incorrect current navigation link');
}

check_active_link(render_admin_nav('/site/admin/'), 'index.php');
check_active_link(render_admin_nav('/site/admin/index.php?section=maintenance', 'maintenance'), 'index.php?section=maintenance');
check_active_link(render_admin_nav('/site/admin/pending_users.php'), 'pending_users.php');
check_active_link(render_admin_nav('/site/admin/premium_subscriptions.php'), 'premium_users.php');
check_active_link(render_admin_nav('/site/admin/badges_edit.php?id=1'), 'badges.php');
check_active_link(render_admin_nav('/site/admin/premium_settings.php'), 'premium_settings.php');
$html = render_admin_nav('/site/admin/index.php');
check_admin_nav(strpos($html, '>15</span>') !== false && strpos($html, '>3</span>') !== false, 'Pending counts must remain visible');
check_admin_nav(strpos($html, '/admin/defters.php') !== false, 'Enabled Defters must be visible to admins');
$test_defters = false;
check_admin_nav(strpos(render_admin_nav('/site/admin/index.php'), '/admin/defters.php') === false, 'Disabled Defters must be hidden');
$test_admin = false;
$test_permissions = ['approve_profiles'];
$html = render_admin_nav('/site/admin/pending_users.php');
check_active_link($html, 'pending_users.php');
check_admin_nav(strpos($html, '/admin/users.php') === false && strpos($html, '/admin/index.php?section=maintenance') === false, 'Unauthorized links must remain hidden');
check_admin_nav(strpos($html, '/admin/defters.php') === false, 'Defter administration must remain hidden from non-admins');
echo "Admin navigation tests passed.\n";
