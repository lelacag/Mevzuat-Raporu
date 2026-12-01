<?php
/** CLI-only profile-header regression tests; no database, session, or writes. */
namespace ProfileHeaderTest;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function check($condition, $message) {
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

function is_user_premium($id) { return $GLOBALS['premium']; }
function get_user_custom_badge($id) { return $GLOBALS['custom_badge']; }
function get_user($id) { return ['id' => $id, 'role' => $GLOBALS['role']]; }
function t($key) { return $key === 'profile_edit_btn' ? 'Profili Düzenle' : 'Askıya al'; }
function following_url($username) { return '/following/' . rawurlencode($username); }
function followers_url($username) { return '/followers/' . rawurlencode($username); }
function profile_url($username) { return '/profile/' . rawurlencode($username); }
function group_url($slug) { return '/group/' . rawurlencode($slug); }
function get_user_avatar_image_url($user, $fallback) { return $fallback; }

define('BASE_PATH', '');
$source = file_get_contents(__DIR__ . '/../profile.php');
$start = strpos($source, '<section class="profile-header profile-summary"');
$end = strpos($source, '</section>', $start);
check($start !== false && $end !== false, 'Profile section must exist');
$header = substr($source, $start, $end + strlen('</section>') - $start);
$sidebar_start = strpos($source, '<!-- Right Sidebar -->');
$sidebar_end = strpos($source, '</aside>', $sidebar_start);
check($sidebar_start !== false && $sidebar_end !== false, 'Profile sidebar must exist');
$sidebar = substr($source, $sidebar_start, $sidebar_end + strlen('</aside>') - $sidebar_start);

// Exercise the actual avatar helper without loading application dependencies.
$helpers = file_get_contents(__DIR__ . '/../includes/functions_legacy.php');
$avatar_start = strpos($helpers, "if (!function_exists('render_user_avatar')) {");
$avatar_end = strpos($helpers, "if (!function_exists('ensure_user_slug_column')) {", $avatar_start);
eval('namespace ProfileHeaderTest; ' . substr($helpers, $avatar_start, $avatar_end - $avatar_start));

function render_case($header, $case) {
    $profile_user_id = 6;
    $profile_user = [
        'id' => 6, 'username' => 'caglar', 'created_at' => '2026-03-13',
        'profile_image' => $case === 'fallback' ? '' : 'fixture.jpg',
        'bio' => $case === 'long' ? str_repeat('UzunBiyografi', 30) . '<script>bad()</script>' : '',
        'is_online' => $case !== 'guest',
        'suspended_until' => $case === 'suspended' ? '2099-01-01 00:00:00' : null,
    ];
    if ($case === 'long') {
        $profile_user['username'] = str_repeat('uzun', 30) . '"<test>';
    }
    $is_own_profile = in_array($case, ['owner', 'long', 'fallback']);
    $current_user_id = $case === 'guest' ? null : ($is_own_profile ? 6 : 7);
    $is_following = $case === 'following';
    $GLOBALS['role'] = in_array($case, ['admin', 'suspended']) ? 'admin' : 'user';
    $GLOBALS['premium'] = !in_array($case, ['guest', 'rookie']);
    $GLOBALS['custom_badge'] = ['badge_text' => $case === 'long' ? str_repeat('Rozet', 40) . '<b>' : 'Yazarşör', 'badge_color' => '#f39c12'];
    $best_tier_badge = $GLOBALS['premium'] ? ['name' => 'Çiçeği Burnunda'] : null;
    $_profile_is_rookie = $case === 'rookie';
    $all_posts = array_fill(0, 87, null);
    $profile_posts_total = 87;
    $polls_count = 8;
    $photos_count = $case === 'owner' || $case === 'guest' ? 0 : 8;
    $following_count = 20;
    $followers_count = 7;
    ob_start();
    eval('namespace ProfileHeaderTest; ?>' . $header);
    return ob_get_clean();
}

function render_sidebar($sidebar, $following, $groups, $following_count) {
    $profile_user = ['username' => 'caglar'];
    $profile_following = $following;
    $profile_groups = $groups;
    $is_own_profile = false;
    ob_start();
    eval('namespace ProfileHeaderTest; ?>' . $sidebar);
    return ob_get_clean();
}

if (isset($argv[1]) && strpos($argv[1], '--render=') === 0) {
    echo render_case($header, substr($argv[1], 9));
    exit;
}

foreach (['owner', 'guest', 'visitor', 'following', 'admin', 'suspended', 'rookie', 'fallback', 'long'] as $case) {
    $html = render_case($header, $case);
    check(substr_count($html, '<h1 ') === 1, "$case: one identity heading");
    check(strpos($html, 'aria-labelledby="profile-name"') !== false, "$case: labelled section");
    check(strpos($html, 'avatar-size-128') !== false, "$case: enlarged scoped avatar");
    $avatar = strpos($html, 'class="profile-avatar-wrapper"');
    $profile_info = strpos($html, 'class="profile-info"');
    $controls = strpos($html, 'class="profile-header-controls"');
    if ($case === 'guest') {
        check($controls === false, 'Guest has no profile action');
    } else {
        check($controls !== false && $controls > $avatar && $controls < $profile_info, "$case: action below avatar, outside username");
    }
    check(strpos($html, 'Kuyruktaki') < strpos($html, 'Kuyrukta</span>'), "$case: following before followers");
    check(strpos($html, 'profile-social-stats') < strpos($html, 'profile-content-stats'), "$case: separate content counts");
    check(strpos($html, 'profile-feed-link') !== false && strpos($html, 'type="application/rss+xml"') !== false, "$case: RSS preserved");
    check(strpos($html, 'Katılım: 13.03.2026') !== false, "$case: joined date");
    check(strpos($html, 'composer-form') === false, "$case: composer outside profile identity");
    check(strpos($html, 'style=') === false, "$case: CSP-compatible markup");
    check(substr_count($html, '<div ') === substr_count($html, '</div>'), "$case: balanced divs");
    check(substr_count($html, '<form ') === substr_count($html, '</form>'), "$case: balanced forms");
    check((strpos($html, 'profile-moderation"') !== false) === in_array($case, ['admin', 'suspended']), "$case: moderation permissions");
    check((strpos($html, 'profile-bio') !== false) === ($case === 'long'), "$case: optional bio");
    if ($case === 'owner') {
        check(strpos($html, '/profil/duzenle') !== false && strpos($html, 'value="follow"') === false, 'Owner edit action only');
        check(strpos($html, 'Fotoğraf') !== false, 'Owner can access empty photos');
    }
    if ($case === 'guest') {
        check(strpos($html, 'profile-primary-action') === false, 'Guest has no authenticated controls');
        check(strpos($html, 'profile-badges-row') === false && strpos($html, 'Fotoğraf') === false, 'Empty guest rows collapse');
        check(strpos($html, 'Çevrimdışı') !== false, 'Offline status preserved');
    }
    if (in_array($case, ['visitor', 'following', 'admin', 'suspended', 'rookie'])) {
        check(strpos($html, 'method="POST"') !== false && strpos($html, 'value="follow"') !== false, "$case: follow submission preserved");
    }
    if ($case === 'following') { check(strpos($html, 'Kuyruğu bırak') !== false, 'Unfollow label'); }
    if ($case === 'admin') {
        $ban = strpos($html, 'action="/profile_ban.php"');
        check($ban !== false, 'Suspend route');
        check($ban > $controls && $ban < $profile_info, 'Ban action next to profile action below avatar');
        check(strpos($html, 'name="username" value="caglar"') !== false, 'Ban target preserved');
    }
    if ($case === 'suspended') { check(strpos($html, 'action="/api/admin_unsuspend_user.php"') !== false, 'Unsuspend route'); }
    if ($case === 'rookie') { check(strpos($html, 'Yeni Gelen') !== false && strpos($html, 'badge-tier') === false, 'Rookie badge'); }
    if ($case === 'fallback') { check(strpos($html, 'avatar-fallback') !== false, 'Avatar fallback'); }
    if ($case === 'long') {
        check(strpos($html, '<script>') === false && strpos($html, '&lt;script&gt;') !== false, 'Bio escaped');
        check(strpos($html, '<test>') === false && strpos($html, '&quot;&lt;test&gt;') !== false, 'Username escaped');
        check(strpos($html, '&lt;b&gt;') !== false, 'Custom badge escaped');
    }
    echo "PASS $case\n";
}

check(strpos($source, '</section>', $start) < strpos($source, 'class="profile-composer"'), 'Composer is a sibling below the header');
echo "PASS profile header regression tests\n";

$sidebar_html = render_sidebar(
    $sidebar,
    array_merge(
        [['username' => 'deniz', 'profile_image' => 'deniz.jpg']],
        array_fill(0, 12, ['username' => 'takip', 'profile_image' => 'takip.jpg'])
    ),
    array_merge(
        [['name' => 'Hukuk', 'slug' => 'hukuk', 'icon' => 'hukuk.png']],
        array_fill(0, 12, ['name' => 'Topluluk', 'slug' => 'topluluk', 'icon' => 'topluluk.png'])
    ),
    13
);
check(strpos($sidebar_html, 'Profil Bilgileri') === false && strpos($sidebar_html, 'Hakkında') === false, 'Profile details removed from sidebar');
check(strpos($sidebar_html, 'profile-sidebar-avatar') !== false && strpos($sidebar_html, '/profile/deniz') !== false, 'Followed user avatar links to profile');
check(strpos($sidebar_html, 'profile-sidebar-group-avatar') !== false && strpos($sidebar_html, '/group/hukuk') !== false, 'Member group avatar links to group');
check(substr_count($sidebar_html, 'class="profile-sidebar-avatar ') === 12, 'Only twelve followed avatars shown');
check(substr_count($sidebar_html, 'profile-sidebar-group-avatar avatar-size-40') === 13, 'Remaining group avatars are expandable');
check(substr_count($sidebar_html, 'Tümünü gör') === 2, 'View-all controls appear when there are more than twelve');
$empty_sidebar_html = render_sidebar($sidebar, [], [], 0);
check(strpos($empty_sidebar_html, 'Henüz kimseyi takip etmiyor.') !== false, 'Empty following state');
check(strpos($empty_sidebar_html, 'Henüz bir topluluğa üye değil.') !== false, 'Empty group state');
echo "PASS profile sidebar avatars\n";