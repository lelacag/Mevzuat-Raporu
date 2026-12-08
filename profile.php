<?php

// early routing for common paths so we never include the global header
// when we're simply trying to render index/landing/register/logout etc.
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
// NB: the htaccess catch‑all sometimes rewrites even real files to
// profile.php; handle those cases before pulling in header.php.
if ($path === '/anasayfa' || $path === '/anasayfa/' || $path === '/index.php') {
    require __DIR__ . '/index.php';
    exit;
}
if ($path === '/landing' || $path === '/landing.php') {
    require __DIR__ . '/landing.php';
    exit;
}
if ($path === '/kayit' || $path === '/kayit/' || $path === '/kayit.php' || $path === '/register.php') {
    // register page must be served directly so that its own header.php
    // include runs exactly once (avoid double headers and rewrites loops).
    require __DIR__ . '/register.php';
    exit;
}
if (strpos($path, '/captcha_image.php') === 0) {
    // image generation must bypass header completely
    require __DIR__ . '/captcha_image.php';
    exit;
}
if ($path === '/cikis' || $path === '/cikis/' || $path === '/logout' ||
    $path === '/logout/' || $path === '/logout.php') {
    require __DIR__ . '/logout.php';
    exit;
}

// Load core helpers early as this file performs slug lookups before the normal header include.
require_once __DIR__ . '/includes/functions.php';

// Handle reserved clean‑URL keywords that may still arrive as a
// username parameter (e.g. /giris, /kayit etc).  Perform this
// redirect before header output so PHP's Location header works more
// reliably and we avoid spurious buffering.
$profile_user = null;
$username = isset($_GET['username']) ? trim(rawurldecode($_GET['username'])) : '';
$slug = isset($_GET['slug']) ? trim(rawurldecode($_GET['slug'])) : '';

// If slug is provided, use slug lookup as canonical for user pages.
if ($slug !== '') {
    $profile_user = get_user_by_slug($slug);
    if ($profile_user) {
        // Keep this page as a valid slug-based profile but prefer canonical URL in header.
        // Do not redirect to avoid possible loops and 500 on complex names.
        $username = $profile_user['username'];
    }
}

// If this request came in from clean URL path, try slug/username resolution.
$requestedPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
if (!empty($requestedPath) && strpos($requestedPath, '.php') === false && preg_match('#^/([^/]+)$#', $requestedPath, $pm) && !empty($pm[1])) {
    $pathUsername = rawurldecode($pm[1]);

    // Avoid reserved path names (index, login, etc.) here. Those are handled later.
    if ($pathUsername !== '' && $pathUsername !== $username) {
        // If path segment is not URL-safe, redirect to query parameter version.
        if (function_exists('is_username_clean_url_safe') && !is_username_clean_url_safe($pathUsername)) {
            header('Location: ' . BASE_PATH . '/profile.php?username=' . rawurlencode($pathUsername), true, 301);
            exit;
        }

        // First, try slug lookup for clean-path-friendly values (including hyphens).
        $bySlug = get_user_by_slug($pathUsername);
        if ($bySlug) {
            $profile_user = $bySlug;
            $username = $bySlug['username'];
        } else {
            // Fallback to username lookup for clean values.
            $username = $pathUsername;
        }
    }
}

$reserved_paths = [
    'anasayfa'      => '/index.php',
    'index.php'     => '/index.php',
    'giris'         => '/login.php',
    'giris.php'     => '/login.php',
    'kayit'         => '/kayit',
    'kayit.php'     => '/kayit',
    'bildirimler'   => '/notification.php',
    'premium'       => '/premium.php',
    'etkinlikler'   => '/events.php',
    'ara'           => '/search.php',
    'kurallar'      => '/kurallar-sartlar',
    'kurallar-sartlar' => '/kurallar-sartlar',
    'topluluklar'   => '/groups.php',
    'davet-et'      => '/invite.php',
    'landing'       => '/landing.php',
    'landing.php'   => '/landing.php',
    'cikis'         => '/logout.php',
    'logout'        => '/logout.php',
    'logout.php'    => '/logout.php',
    'gizlilik'      => '/gizlilik',
    'kvkk'          => '/kvkk/',
    'cerezler'      => '/cerezler',
    'kurallar-sartlar' => '/kurallar-sartlar',
];
if ($username !== '' && isset($reserved_paths[$username])) {
    header('Location: ' . BASE_PATH . $reserved_paths[$username]);
    exit;
}

if (!$profile_user && $username !== '') {
    $profile_user = get_user_by_username($username);
}
$guest_profile_monochrome_requested = $profile_user
    && ($profile_user['profile_theme'] ?? 'default') === 'monochrome'
    && (!isset($profile_user['is_active']) || $profile_user['is_active'] != 0);
$profile_stylesheet_monochrome_requested = ($profile_user['profile_theme'] ?? 'default') === 'monochrome';

// At this point nothing special needs to run, load the standard header.
$__dispatch_file = __FILE__;
$skip_link_main = true;
$extra_body_classes = array_merge((array)($extra_body_classes ?? []), ['page-profile']);
$extra_head = ($extra_head ?? '') . '<link rel="stylesheet" href="' . htmlspecialchars(BASE_PATH, ENT_QUOTES, 'UTF-8') . '/assets/css/rock-paper-scissors.css?v=' . filemtime(__DIR__ . '/assets/css/rock-paper-scissors.css') . '">';
require_once __DIR__ . '/includes/header.php';

$current_user_id = get_current_user_id();
$errors = [];

// debug display of username to help diagnose routing problems
if (defined('ENVIRONMENT') && ENVIRONMENT !== 'production') {
    echo "<!-- debug username='" . htmlspecialchars($username, ENT_QUOTES, 'UTF-8') . "' -->\n";
}

// If no username, try slug; otherwise use current user.
if (!$profile_user && empty($username) && $slug !== '') {
    $profile_user = get_user_by_slug($slug);
} elseif (!$profile_user && empty($username)) {
    if ($current_user_id) {
        $profile_user = get_user($current_user_id);
    } else {
        header('Location: ' . BASE_PATH . '/giris');
        exit;
    }
}

if (!$profile_user) {
    ?>
    <div class="main-container">
        <main id="site-content" class="content-wrapper" tabindex="-1">
            <h1 class="section-title">Kullanici Bulunamadi</h1>
            <div class="empty-state">
                <p>Aradiginiz kullanici mevcut degil veya silinmis.</p>
            </div>
        </main>
    </div>
    <?php
    require_once __DIR__ . '/includes/footer.php';
    exit;
}

// Check if account is disabled (only hide from others, not from owner)
$is_own_profile_check = ($current_user_id == $profile_user['id']);
if (!$is_own_profile_check && isset($profile_user['is_active']) && $profile_user['is_active'] == 0) {
    ?>
    <div class="main-container">
        <main id="site-content" class="content-wrapper" tabindex="-1">
            <h1 class="section-title">Profil Mevcut Değil</h1>
            <div class="empty-state">
                <p>Bu kullanıcı hesabını devre dışı bırakmış.</p>
            </div>
        </main>
    </div>
    <?php
    require_once __DIR__ . '/includes/footer.php';
    exit;
}

$profile_user_id = $profile_user['id'];
$is_own_profile = ($current_user_id == $profile_user_id);
// Defensive initialization to avoid undefined variable warnings in some flows
$is_suspended = false;

// Handle follow/unfollow and post creation
$skip_create = false;
$show_schedule = false;
if ($current_user_id && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // Schedule cancel
    if (isset($_POST['schedule_cancel'])) {
        $_POST['scheduled_at'] = '';
        $show_schedule = false;
        $preview_content = $_POST['content'] ?? get_draft($current_user_id);
        save_draft($current_user_id, $preview_content);
        $skip_create = true;
    }

    // Schedule mode toggle
    if (isset($_POST['schedule_mode'])) {
        $show_schedule = true;
        $preview_content = $_POST['content'] ?? get_draft($current_user_id);
        save_draft($current_user_id, $preview_content);
        $skip_create = true;
    }

    // Insert tag helper (no-JS buttons submit here)
    if (isset($_POST['insert_tag'])) {
        $draft = $_POST['content'] ?? get_draft($current_user_id);
        $term = trim($_POST['insert_tag'] ?? 'etiket');
        $tagtext = '#' . ltrim($term, '#');
        $draft = insert_tag_into_text($draft, $tagtext);
        save_draft($current_user_id, $draft);
        header('Location: ' . $_SERVER['REQUEST_URI']);
        exit;
    }

    // Insert type helper (Link / Ekstra / Kod)
    if (isset($_POST['insert_type'])) {
        insert_type_or_append_to_draft($current_user_id, $_POST['insert_type'], $_POST);
        header('Location: ' . $_SERVER['REQUEST_URI']);
        exit;
    }

    // Preview request
    if (isset($_POST['preview'])) {
        $preview_content = $_POST['content'] ?? get_draft($current_user_id);
        if (trim($preview_content) === '') {
            $preview_error = 'Önizlemek için içerik gerekli.';
        } else {
            $preview_html = render_rich_text($preview_content);
        }
        save_draft($current_user_id, $preview_content);
        $skip_create = true;
    }

    if (isset($_POST['action']) && $_POST['action'] === 'follow') {
        toggle_follow($current_user_id, $profile_user_id);
    } elseif (!$skip_create && isset($_POST['action']) && $_POST['action'] === 'create_post') {
        // Post creation from profile page
        $is_schedule_submit = isset($_POST['schedule_submit']);
        $is_publish = isset($_POST['publish']);

        // If neither publish nor schedule_submit, skip
        if (!$is_publish && !$is_schedule_submit) {
            $skip_create = true;
        }

        if (!$skip_create) {
            $content = $_POST['content'] ?? '';
            if (trim($content) === '') {
                $content = get_draft($current_user_id);
            }
            if (empty($content)) {
                $errors[] = 'Gönderi içeriği boş olamaz.';
            } else {
                $scheduled_at = null;
                if ($is_schedule_submit) {
                    $scheduled_at = trim($_POST['scheduled_at'] ?? '');
                    if ($scheduled_at === '') {
                        $errors[] = 'Zamanlanmış zaman gereklidir.';
                        $show_schedule = true;
                    }
                }

                if (empty($errors)) {
                    $mention_confirmation = prepare_post_mention_confirmation($content);
                    $res = create_post($current_user_id, $content, null, $scheduled_at, $mention_confirmation);
                    if (isset($res['error'])) {
                        if ($res['error'] === 'suspended') {
                            $errors[] = 'Hesabınız geçici olarak yasaklıdır (süresince: ' . htmlspecialchars($res['until']) . ').';
                        } elseif ($res['error'] === 'limit_exceeded') {
                            $errors[] = $res['message'];
                        } elseif ($res['error'] === 'scheduled_at_invalid') {
                            $errors[] = 'Geçersiz zamanlanmış tarih/saat.';
                        } elseif ($res['error'] === 'scheduled_at_past') {
                            $errors[] = 'Zamanlanmış zaman geçmiş olamaz.';
                        } elseif ($res['error'] === 'scheduled_at_too_far') {
                            $errors[] = 'Zamanlanmış zaman çok uzakta (en fazla 1 yıl).';
                        } elseif ($res['error'] === 'premium_required_scheduled_post') {
                            $errors[] = 'Zamanlı gönderiler sadece premium kullanıcılar için.';
                        } else {
                            $errors[] = 'Gönderi oluşturulamadı.';
                        }
                    } elseif (isset($res['id'])) {
                        if ($res['has_bad_words']) {
                            $_SESSION['flash'] = t('post_badwords_censored');
                        } elseif ($res['approved']) {
                            $_SESSION['flash'] = 'Gönderiniz paylaşıldı.';
                        } else {
                            $_SESSION['flash'] = 'Gönderiniz onay bekliyor; onaylandıktan sonra görünür.';
                        }
                        // Clear draft on successful creation
                        save_draft($current_user_id, '');
                        header('Location: ' . $_SERVER['REQUEST_URI']);
                        exit;
                    } else {
                        $errors[] = 'Gönderi oluşturulamadı.';
                    }
                }
            }
        }
    }

    // Refresh to avoid form resubmission when nothing else redirected
    if (!$skip_create) {
        header('Location: ' . $_SERVER['REQUEST_URI']);
        exit;
    }
}

// Get profile data
$is_following = $current_user_id ? is_following($current_user_id, $profile_user_id) : false;
$followers_count = get_followers_count($profile_user_id);
$following_count = get_following_count($profile_user_id);
$profile_page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
$profile_pagination = get_profile_feed_paginated((int)$profile_user_id, $current_user_id ? (int)$current_user_id : null, $profile_page);
$all_posts = $profile_pagination['posts'];
$profile_posts_total = $profile_pagination['total'];
get_post_card_authors(array_column($all_posts, 'user_id'));

// Count polls the user has created
try {
    // Ensure we have a DB connection (defensive: some flows may not have $pdo in scope)
    $pdo = $pdo ?? db_connect();
    $stmt = $pdo->prepare("SELECT COUNT(*) AS c FROM polls WHERE user_id = ?");
    $stmt->execute([$profile_user_id]);
    $polls_count = (int)($stmt->fetch()['c'] ?? 0);
} catch (Exception $e) {
    // If polls table does not exist yet, treat as zero and log for debugging
    error_log('profile polls count error: ' . $e->getMessage());
    $polls_count = 0;
}

// Count published journals by this user.
try {
    $pdo = $pdo ?? db_connect();
    require_once __DIR__ . '/includes/content_visibility.php';
    $stmt = $pdo->prepare("SELECT id, user_id, post_id, group_post_id FROM articles WHERE user_id = ? AND kind = 'gunluk'");
    $stmt->execute([$profile_user_id]);
    $journals_count = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $article) {
        if (can_view_article_content($article)) {
            $journals_count++;
        }
    }
} catch (Exception $e) {
    error_log('profile journals count error: ' . $e->getMessage());
    $journals_count = 0;
}

// Count photos the user has uploaded
try {
    $pdo = $pdo ?? db_connect();
    $stmt = $pdo->prepare("SELECT COUNT(*) AS c FROM user_images WHERE user_id = ? AND deleted_at IS NULL");
    $stmt->execute([$profile_user_id]);
    $photos_count = (int)($stmt->fetch()['c'] ?? 0);
} catch (Exception $e) {
    error_log('profile photos count error: ' . $e->getMessage());
    $photos_count = 0;
}

$profile_following = get_following($profile_user_id, 13);
$pdo = $pdo ?? db_connect();
$stmt = $pdo->prepare("
    SELECT g.name, g.slug, g.icon
    FROM group_members gm
    JOIN groups_table g ON g.id = gm.group_id
    WHERE gm.user_id = ?
      AND (COALESCE(g.is_private, 0) = 0 OR ? = 1)
    ORDER BY gm.joined_at DESC
");
$stmt->execute([$profile_user_id, $is_own_profile ? 1 : 0]);
$profile_groups = $stmt->fetchAll(PDO::FETCH_ASSOC);

$profile_view_username = $profile_user['username'];
// Only show tier badge when user is fully approved; unapproved rookies show only 'Yeni Gelen'
$best_tier_badge = (!empty($profile_user['is_approved']) && function_exists('get_user_best_badge')) ? get_user_best_badge($profile_user_id) : null;
$_profile_is_rookie = empty($profile_user['is_approved']);
$profile_theme = $profile_user['profile_theme'] ?? 'default';
?>

<div class="main-container<?= $profile_theme === 'monochrome' ? ' profile-theme-monochrome' : '' ?>">
    <!-- Left Navigation Menu -->
    <aside class="sidebar sidebar-left sidebar-card">
        <div class="sidebar-section mb-12">
            <div class="sidebar-section-title">Gezinti</div>
            <?php
                $home_link = home_url();
                $search_link = search_url();
                $notifications_link = notification_url();
                $groups_link = BASE_PATH . (use_clean_urls() ? '/topluluklar' : '/groups.php');
                $events_link = events_url();
                $favorites_link = favorites_url();
                $login_link = BASE_PATH . (use_clean_urls() ? '/giris' : '/login.php');
                $profile_link = null;
                if (!empty($current_user) && !empty($current_user['username'])) {
                    $profile_link = user_url($current_user['username']);
                } elseif (!empty($profile_user['username'])) {
                    $profile_link = user_url($profile_user['username']);
                }
                $settings_link = settings_url();
                $unread_notif_count = $current_user_id ? get_unread_count($current_user_id) : 0;
            ?>
            <ul class="side-menu no-margin">
                <?php if ($current_user_id): ?>
                    <li><a href="<?= $home_link ?>"><span class="menu-icon icon-home" aria-hidden="true"></span>Ana Sayfa</a></li>
                    <li><a href="<?= $search_link ?>"><span class="menu-icon icon-search" aria-hidden="true"></span>Ara</a></li>
                    <li>
                        <a href="<?= $notifications_link ?>"><span class="menu-icon icon-bell" aria-hidden="true"></span>Bildirimler</a>
                        <?php if ($unread_notif_count > 0): ?>
                            <span class="badge red"><?= $unread_notif_count ?></span>
                        <?php endif; ?>
                    </li>
                    <li><a href="<?= $groups_link ?>"><span class="menu-icon icon-users" aria-hidden="true"></span>Topluluklar</a></li>
                    <li><a href="<?= $events_link ?>"><span class="menu-icon icon-calendar" aria-hidden="true"></span>Etkinlikler</a></li>
                    <li><a href="<?= BASE_PATH ?>/tas-kagit-makas"><span class="menu-icon icon-rock-paper-scissors" aria-hidden="true"></span>Taş, Kâğıt, Makas</a><?php require __DIR__ . '/templates/rps-navigation-badge.php'; ?></li>
                    <li><a href="<?= $favorites_link ?>"><span class="menu-icon icon-star" aria-hidden="true"></span>Favoriler</a></li>
                    <?php if ($profile_link): ?>
                        <li><a href="<?= $profile_link ?>"><span class="menu-icon icon-user" aria-hidden="true"></span>Profil</a></li>
                    <?php endif; ?>
                    <li><a href="<?= $settings_link ?>"><span class="menu-icon icon-settings" aria-hidden="true"></span>Ayarlar</a></li>
                <?php else: ?>
                    <li><a href="<?= $home_link ?>"><span class="menu-icon icon-home" aria-hidden="true"></span>Ana Sayfa</a></li>
                    <li><a href="<?= $groups_link ?>"><span class="menu-icon icon-users" aria-hidden="true"></span>Topluluklar</a></li>
                    <li><a href="<?= $events_link ?>"><span class="menu-icon icon-calendar" aria-hidden="true"></span>Etkinlikler</a></li>
                    <li><a href="<?= BASE_PATH ?>/tas-kagit-makas"><span class="menu-icon icon-rock-paper-scissors" aria-hidden="true"></span>Taş, Kâğıt, Makas</a></li>
                    <li><a href="<?= $login_link ?>"><span class="menu-icon icon-star" aria-hidden="true"></span>Favoriler</a></li>
                <?php endif; ?>
            </ul>
        </div>
        <div class="sidebar-section invite">
            <div class="sidebar-section-title">Davet</div>
            <div class="sidebar-note padded">
                Arkadaşlarını davet ederek topluluğu büyütebilirsin.
            </div>
            <a href="<?= BASE_PATH ?>/davet-et" class="invite-btn">📩 Davet Et</a>
        </div>
    </aside>

    <!-- Main Content -->
    <main id="site-content" class="content-area form-centered" tabindex="-1">
        <!-- Profile Header -->
        <section class="profile-header profile-summary" aria-labelledby="profile-name">
            <?php $cur = $current_user_id ? get_user($current_user_id) : null; ?>
            <?php $is_suspended = !empty($profile_user['suspended_until']) && strtotime($profile_user['suspended_until']) > time(); ?>
            <div class="profile-top-row">
                <div class="profile-avatar-wrapper">
                    <?= render_user_avatar($profile_user, 128, 'profile-avatar', false) ?>
                </div>
                <?php if ($is_own_profile || $current_user_id): ?>
                <div class="profile-header-controls">
                    <?php if ($is_own_profile): ?>
                        <a href="<?= BASE_PATH ?>/profil/duzenle" class="green-action-button"><?= t('profile_edit_btn') ?></a>
                    <?php else: ?>
                        <form method="POST" class="inline-form">
                            <input type="hidden" name="action" value="follow">
                            <button type="submit" class="profile-primary-action <?= $is_following ? 'following' : 'profile-follow-action' ?>">
                                <?= $is_following ? 'Kuyruğu bırak' : 'Kuyruk' ?>
                            </button>
                        </form>
                        <?php if (!$is_suspended): ?>
                            <?php require_once __DIR__ . '/modules/rock_paper_scissors.php'; ?>
                            <?php require __DIR__ . '/templates/profile-rps-controls.php'; ?>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($cur && $cur['role'] === 'admin' && $profile_user_id != $cur['id'] && !$is_suspended): ?>
                        <div class="profile-moderation" role="group" aria-label="Profil yönetimi">
                            <form method="GET" action="<?= BASE_PATH ?>/profile_ban.php" class="inline-form">
                                <input type="hidden" name="username" value="<?= htmlspecialchars($profile_user['username']) ?>">
                                <button type="submit" class="profile-moderation-action"><?= t('profile_ban_btn') ?></button>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="profile-info">
                <div class="profile-name-row">
                    <h1 id="profile-name" class="profile-username" title="@<?= htmlspecialchars($profile_user['username'], ENT_QUOTES, 'UTF-8') ?>">@<?= htmlspecialchars($profile_user['username']) ?></h1>
                    <?php if (is_user_premium($profile_user_id)): ?>
                        <span class="premium-star" role="img" aria-label="Premium">⭐</span>
                    <?php endif; ?>
                </div>

                    <!-- Preserve earned, rookie, and custom badges. -->
                    <?php
                        $custom_badge = is_user_premium($profile_user_id) ? get_user_custom_badge($profile_user_id) : null;
                        $color_map = [
                            '#2ecc71' => 'green', '#3498db' => 'blue', '#e74c3c' => 'red',
                            '#f39c12' => 'orange', '#9b59b6' => 'purple', '#1abc9c' => 'turquoise',
                            '#34495e' => 'darkgray', '#e67e22' => 'orangered'
                        ];
                        if ($custom_badge) {
                            $badge_color_raw = trim(strtolower($custom_badge['badge_color'] ?? ''));
                            if ($badge_color_raw !== '' && $badge_color_raw[0] !== '#') $badge_color_raw = '#' . $badge_color_raw;
                            $color_class = $color_map[$badge_color_raw] ?? 'green';
                        }
                    ?>
                    <?php if ($custom_badge || $best_tier_badge || $_profile_is_rookie): ?>
                    <div class="profile-badges-row">
                        <?php if ($_profile_is_rookie): ?>
                            <span class="badge badge-rookie profile-badge">Yeni Gelen</span>
                        <?php endif; ?>
                        <?php if ($best_tier_badge): ?>
                            <span class="badge badge-tier profile-badge"><?= htmlspecialchars($best_tier_badge['name']) ?></span>
                        <?php endif; ?>
                        <?php if ($custom_badge): ?>
                            <span class="custom-badge custom-badge-<?= $color_class ?>"><?= htmlspecialchars($custom_badge['badge_text']) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                <?php if (!empty($profile_user['bio'])): ?>
                    <p class="profile-bio"><?= nl2br(htmlspecialchars($profile_user['bio'])) ?></p>
                <?php endif; ?>
                
                <div class="profile-meta">
                    <span class="profile-joined">Katılım: <?= date('d.m.Y', strtotime($profile_user['created_at'])) ?></span>
                    <span class="online-status">
                        <span class="status-dot <?= !empty($profile_user['is_online']) ? 'online' : 'offline' ?>" aria-hidden="true"></span>
                        <span><?= !empty($profile_user['is_online']) ? 'Çevrimiçi' : 'Çevrimdışı' ?></span>
                    </span>
                    <a class="profile-feed-link" href="<?= BASE_PATH ?>/user/<?= rawurlencode($profile_user['username']) ?>/rss.xml" rel="alternate" type="application/rss+xml" title="<?= htmlspecialchars($profile_user['username'] . ' — RSS', ENT_QUOTES, 'UTF-8') ?>">RSS</a>
                </div>
                
                <div class="profile-stats profile-social-stats">
                    <a href="<?= following_url($profile_user['username']) ?>" class="stat">
                        <span class="stat-value"><?= $following_count ?></span>
                        <span class="stat-label">Kuyruktaki</span>
                    </a>
                    <a href="<?= followers_url($profile_user['username']) ?>" class="stat">
                        <span class="stat-value"><?= $followers_count ?></span>
                        <span class="stat-label">Kuyrukta</span>
                    </a>
                </div>
                <div class="profile-stats profile-content-stats">
                    <a href="<?= htmlspecialchars(user_content_search_url($profile_user['username'], 'user_posts'), ENT_QUOTES, 'UTF-8') ?>" class="stat">
                        <span class="stat-value"><?= $profile_posts_total ?></span>
                        <span class="stat-label">Gönderi</span>
                    </a>
                    <a href="<?= htmlspecialchars(user_content_search_url($profile_user['username'], 'user_polls'), ENT_QUOTES, 'UTF-8') ?>" class="stat">
                        <span class="stat-value"><?= $polls_count ?></span>
                        <span class="stat-label">Anket</span>
                    </a>
                    <a href="<?= htmlspecialchars(user_content_search_url($profile_user['username'], 'user_articles'), ENT_QUOTES, 'UTF-8') ?>" class="stat" aria-label="<?= $journals_count ?> günlük">
                        <span class="stat-value"><?= $journals_count ?></span>
                        <span class="stat-label">Günlük</span>
                    </a>
                    <?php if ($photos_count > 0 || $is_own_profile): ?>
                    <a href="<?= BASE_PATH ?>/fotograf/<?= rawurlencode($profile_user['username']) ?>" class="stat">
                        <span class="stat-value"><?= $photos_count ?></span>
                        <span class="stat-label">Fotoğraf</span>
                    </a>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($cur && $cur['role'] === 'admin' && $profile_user_id != $cur['id'] && $is_suspended): ?>
                <div class="profile-moderation" role="group" aria-label="Profil yönetimi">
                    <form method="POST" action="<?= BASE_PATH ?>/api/admin_unsuspend_user.php" class="inline-form">
                        <input type="hidden" name="user_id" value="<?= $profile_user_id ?>">
                        <button type="submit" class="profile-moderation-action">Kaldır</button>
                    </form>
                    <span>Askıya alınma bitişi: <?= htmlspecialchars($profile_user['suspended_until']) ?></span>
                </div>
            <?php endif; ?>
        </section>

                <?php if ($is_own_profile): ?>
            <div class="profile-composer">
                    <!-- Post Creation Form on Profile (allow long posts and auto-splitting like index) -->
                    <div class="post-form-container">
                        <?php $trending_tags = get_trending_tags(8); // show small set near the composer ?>
                        <?php if (!empty($trending_tags)): ?>
                            <div class="tag-navigation" style="margin-bottom:10px;">
                                <span class="tag-label">Revaçtaki Mevzuatlar:</span>
                                <?php foreach ($trending_tags as $tag):
                                    $tag_clean = ltrim($tag['tag'], '#');
                                ?>

                                    <span class="tag-item">
                                        <?php if ($current_user_id): ?>
                                            <button type="submit" class="insert-tag" form="composer-form" name="insert_tag" value="<?= htmlspecialchars($tag_clean) ?>" aria-label="Insert #<?= htmlspecialchars($tag_clean) ?>">+</button>
                                        <?php endif; ?>
                                        <a href="<?= BASE_PATH ?>/ara?tag=<?= urlencode($tag_clean) ?>" class="tag-nav-item" data-tag="<?= htmlspecialchars($tag_clean) ?>">
                                            <?= htmlspecialchars($tag_clean) ?>
                                        </a>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="tag-navigation tag-navigation-empty" style="margin-bottom:10px;">
                                <span class="tag-label">Revaçtaki Mevzuatlar:</span>
                                <span class="tag-empty" style="color:#666; font-size:12px;">Henüz popüler etiket yok. Yeni bir #etiket ile başlayın.</span>
                            </div>
                        <?php endif; ?>

                        <!-- insert-helpers removed: helper mini-forms were intentionally removed to simplify composer UI -->

                        <form method="POST" class="post-form" id="composer-form">
                            <input type="hidden" name="action" value="create_post">
                            <?php $prefill = !$is_own_profile ? '@' . htmlspecialchars($profile_user['username']) . ' ' : ''; ?>
                            <textarea name="content" placeholder="bugün ne düşünüyorsun?" required><?= sanitize_input($_POST['content'] ?? get_draft($current_user_id)) ?></textarea>

                            <?php if ((is_user_premium($current_user_id) || is_admin()) && ($show_schedule || !empty($_POST['scheduled_at']))): ?>
                                <div class="post-schedule-row">
                                    <label for="scheduled_at">⏰ Zamanla:</label>
                                    <input id="scheduled_at" type="datetime-local" name="scheduled_at" value="<?= htmlspecialchars($_POST['scheduled_at'] ?? '') ?>" />
                                    <button type="submit" name="schedule_submit" value="1" class="btn-post">Kaydet</button>
                                    <button type="submit" name="schedule_cancel" value="1" class="btn-outline">İptal</button>
                                </div>
                            <?php endif; ?>

                            <?php if (!empty($preview_html)): ?>
                                <div class="post-preview" style="border:1px solid #eee;padding:12px;margin-top:8px;background:#fafafa;"><?= $preview_html ?></div>
                            <?php endif; ?>
                            <div class="post-toolbar">
                                <div class="toolbar-actions">
                                    <button type="submit" name="insert_type" value="link" class="btn-small composer-tool" title="Link" aria-label="Link"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#link"></use></svg></button>
                                    <button type="submit" name="insert_type" value="spoiler" class="btn-small composer-tool" title="Ekstra (Spoiler / Referans)" aria-label="Ekstra (Spoiler / Referans)"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#extra"></use></svg></button>
                                    <button type="submit" name="insert_type" value="kod" class="btn-small composer-tool" title="Kod" aria-label="Kod"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#code"></use></svg></button>
                                    <?php if (!is_user_creation_restricted($current_user_id)): ?>
                                        <a href="<?= BASE_PATH ?>/anket/olustur" class="btn-small composer-tool" title="Anket" aria-label="Anket"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#poll"></use></svg></a>
                                        <a href="<?= BASE_PATH ?>/tahlil/olustur" class="btn-small composer-tool" title="Tahlil" aria-label="Tahlil"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#quiz"></use></svg></a>
                                        <a href="<?= BASE_PATH ?>/gunluk/olustur" class="btn-small composer-tool" title="Günlük" aria-label="Günlük"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#journal"></use></svg></a>
                                        <a href="<?= BASE_PATH ?>/fotograf-yukle?context=profile" class="btn-small composer-tool" title="Fotoğraf" aria-label="Fotoğraf"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#photo"></use></svg></a>
                                    <?php else: ?>
                                        <button type="button" class="btn-small composer-tool muted" disabled title="Anket — Yeni hesaplar için devre dışı" aria-label="Anket — Yeni hesaplar için devre dışı"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#poll"></use></svg></button>
                                        <button type="button" class="btn-small composer-tool muted" disabled title="Tahlil — Yeni hesaplar için devre dışı" aria-label="Tahlil — Yeni hesaplar için devre dışı"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#quiz"></use></svg></button>
                                        <button type="button" class="btn-small composer-tool muted" disabled title="Günlük — Yeni hesaplar için devre dışı" aria-label="Günlük — Yeni hesaplar için devre dışı"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#journal"></use></svg></button>
                                    <?php endif; ?>
                                </div>
                                <div class="composer-primary-actions">
                                    <button type="submit" name="preview" value="1" class="btn-small composer-tool" title="Önizleme" aria-label="Önizleme" <?php if (trim((string)($_POST['content'] ?? get_draft($current_user_id))) === '') echo 'disabled'; ?>><svg class="composer-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                                    <?php if (is_user_premium($current_user_id) || is_admin()): ?>
                                        <button type="submit" name="schedule_mode" value="1" class="btn-small composer-tool" title="Zamanla" aria-label="Zamanla"><svg class="composer-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></button>
                                    <?php endif; ?>
                                    <button type="submit" name="publish" value="1" class="btn-post">Paylaş</button>
                                </div>
                            </div>

                            <?php if (!empty($show_upgrade_cta)): ?>
                                <div class="upgrade-cta"><?= $errors ? implode('<br>', array_map('htmlspecialchars', $errors)) : '' ?></div>
                            <?php endif; ?>
                            <?php if (get_user_post_limit($current_user_id) != 0): ?>
                                <div class="composer-limit">
                                    <span class="char-count">En fazla <?= MAX_POST_LENGTH ?> karakter</span>
                                </div>
                            <?php endif; ?>
                        </form>
                    </div>
            </div>
                <?php endif; ?>
        
        <!-- User's Posts and Group Posts (merged by timestamp) -->
        <section class="profile-posts" id="profile-posts">
            <h2 class="section-title"><?= $is_own_profile ? 'Gonderilerim' : '@' . htmlspecialchars($profile_user['username']) . '\'nin Gonderileri' ?></h2>
            
            <?php if (empty($all_posts)): ?>
                <div class="empty-state">
                    <p><?= $is_own_profile ? 'Henuz hic gonderi paylasmadin.' : 'Bu kullanici henuz gonderi paylasmamis.' ?></p>
                </div>
            <?php else: ?>
                <div class="posts-feed">
                <?php foreach ($all_posts as $item): ?>
                    <?php if ($item['_type'] === 'post'): ?>
                        <?php $post = $item; ?>
                        <?php require __DIR__ . '/templates/post-card.php'; ?>
                    <?php elseif (!empty($item['_type']) && $item['_type'] === 'group_post'): ?>
                        <?php $gp = $item; ?>
                        <?php require __DIR__ . '/templates/group-post-card.php'; ?>
                    <?php elseif (!empty($item['_type']) && $item['_type'] === 'event_comment'): ?>
                        <?php $ec = $item; $item = ['data' => $ec]; require __DIR__ . '/templates/event-comment-post-card.php'; ?>
                    <?php endif; ?>
                <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php require __DIR__ . '/templates/profile-pagination.php'; ?>
        </section>
    </main>

    <!-- Right Sidebar -->
    <aside class="sidebar sidebar-right">
        <div class="sidebar-section">
            <div class="sidebar-title">Kuyruktakiler</div>
            <?php if (!empty($profile_following)): ?>
                <div class="profile-sidebar-avatars">
                    <?php foreach (array_slice($profile_following, 0, 12) as $followed_user): ?>
                        <?= render_user_avatar($followed_user, 40, 'profile-sidebar-avatar') ?>
                    <?php endforeach; ?>
                </div>
                <?php if (count($profile_following) > 12): ?>
                    <a class="profile-sidebar-more" href="<?= following_url($profile_user['username']) ?>">Tümünü gör</a>
                <?php endif; ?>
            <?php else: ?>
                <p class="profile-sidebar-empty">Henüz kimseyi takip etmiyor.</p>
            <?php endif; ?>
        </div>
        <div class="sidebar-section">
            <div class="sidebar-title">Üye Olduğu Topluluklar</div>
            <?php if (!empty($profile_groups)): ?>
                <div class="profile-sidebar-avatars">
                    <?php foreach (array_slice($profile_groups, 0, 12) as $group): ?>
                        <?= render_group_avatar($group, 40, 'profile-sidebar-group-avatar', true) ?>
                    <?php endforeach; ?>
                </div>
                <?php if (count($profile_groups) > 12): ?>
                    <details class="profile-sidebar-expansion">
                        <summary class="profile-sidebar-more">Tümünü gör</summary>
                        <div class="profile-sidebar-avatars">
                            <?php foreach (array_slice($profile_groups, 12) as $group): ?>
                                <?= render_group_avatar($group, 40, 'profile-sidebar-group-avatar', true) ?>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php endif; ?>
            <?php else: ?>
                <p class="profile-sidebar-empty">Henüz bir topluluğa üye değil.</p>
            <?php endif; ?>
        </div>
    </aside>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
