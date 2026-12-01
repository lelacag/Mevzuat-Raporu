<?php
/** CLI-only regression test for the landing page's newest-user avatars. */
namespace LandingNewUsersTest;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function check($condition, $message) {
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

function profile_url($username) { return '/profile/' . rawurlencode($username); }
function get_user_avatar_image_url($user, $fallback) { return '/uploads/' . $user['profile_image']; }

define('BASE_PATH', '');

$helpers = file_get_contents(__DIR__ . '/../includes/functions_legacy.php');
$helper_start = strpos($helpers, "if (!function_exists('render_user_avatar')) {");
$helper_end = strpos($helpers, "if (!function_exists('ensure_group_avatar_dir')) {", $helper_start);
check($helper_start !== false && $helper_end !== false, 'Avatar helper must exist');
eval('namespace LandingNewUsersTest; ' . substr($helpers, $helper_start, $helper_end - $helper_start));

$source = file_get_contents(__DIR__ . '/../landing.php');
$start = strpos($source, '<div class="sidebar-section new-users-section">');
$end = strpos($source, '<div class="sidebar-section">', $start);
check($start !== false && $end !== false, 'Newest-users section must exist');
$section = substr($source, $start, $end - $start);
$newest_users = [
    ['username' => 'deniz', 'profile_image' => null, 'is_online' => '0', 'show_online_indicator' => '1'],
    ['username' => 'şule', 'profile_image' => ' ', 'is_online' => 1, 'show_online_indicator' => 1],
    ['username' => 'foto', 'profile_image' => 'photo.jpg', 'is_online' => '1', 'show_online_indicator' => '1'],
];
ob_start();
eval('namespace LandingNewUsersTest; ?>' . $section);
$html = ob_get_clean();

check(substr_count($html, 'avatar-fallback') === 2, 'Missing images render initials');
check(strpos($html, '>D</span>') !== false && strpos($html, '>Ş</span>') !== false, 'Initials are uppercased, including Unicode');
check(strpos($html, 'src="/uploads/photo.jpg"') !== false, 'Uploaded image is preserved');
check(strpos($html, 'loading="lazy"') !== false && strpos($html, 'decoding="async"') !== false, 'Image loading behavior is preserved');
check(substr_count($html, 'class="new-user-item"') === 3 && strpos($html, '/profile/deniz') !== false, 'Each avatar retains its profile link');
check(substr_count($html, 'avatar-frame-online') === 2, 'Only online users get a badge');
check(str_contains($html, 'aria-label="şule — Çevrimiçi"'), 'Online status is available on an initial avatar');
check(str_contains($html, 'alt="foto avatar — Çevrimiçi"'), 'Online status is available on a photo avatar');
check(str_contains($html, 'aria-label="deniz"'), 'Offline users keep their unchanged accessible name');
check(!str_contains(render_user_avatar('deniz'), 'avatar-frame-online'), 'Unknown presence does not get a badge');
check(str_contains(render_user_avatar((object) ['username' => 'deniz', 'is_online' => true, 'show_online_indicator' => true]), 'class="avatar-link" aria-label="deniz — Çevrimiçi"'), 'Linked avatars expose online status in the link name when enabled');
foreach ([null, 'photo.jpg'] as $image) {
    $hidden = render_user_avatar(['username' => 'deniz', 'profile_image' => $image, 'is_online' => '1', 'show_online_indicator' => '0']);
    check(!str_contains($hidden, 'avatar-frame-online') && !str_contains($hidden, 'Çevrimiçi'), 'Opting out hides both the dot and its accessible label');
}
echo "PASS landing newest-user avatars\n";
