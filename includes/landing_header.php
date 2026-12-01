<?php
/**
 * Landing page header used only by landing_basic.php.
 * This provides a separate header structure and avoids the shared site header layout.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/lang.php';
require_once __DIR__ . '/cookie-notice-handler.php';
require_once __DIR__ . '/accessibility.php';

if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
    error_log('Unable to start guest session for accessibility settings');
}
if (session_status() === PHP_SESSION_ACTIVE) {
    $_SESSION['accessibility_ready'] = true;
}
$csrf_token = generate_csrf_token();
$current_user_id = get_current_user_id();

$csp_nonce = base64_encode(random_bytes(16));
if (php_sapi_name() !== 'cli' && !headers_sent()) {
    header("Content-Security-Policy: default-src 'self'; script-src 'none'; style-src 'self' 'nonce-" . $csp_nonce . "'; style-src-attr 'none'; img-src 'self' data:; font-src 'self'; connect-src 'self'; object-src 'none'; form-action 'self'; base-uri 'self'; frame-ancestors 'self'");
}

$CURRENT_SID = null;
if (!empty($_REQUEST['sid'])) {
    $CURRENT_SID = preg_replace('/[^A-Za-z0-9._-]/', '', $_REQUEST['sid']);
    ob_start();
}

if (empty($extra_body_classes)) {
    $extra_body_classes = 'page-landing-basic';
}
$body_classes = is_array($extra_body_classes) ? $extra_body_classes : [$extra_body_classes];
$body_attr = $body_classes ? ' class="' . implode(' ', $body_classes) . '"' : '';

$main_css_path = __DIR__ . '/../assets/css/main.css';
$main_css_ver = file_exists($main_css_path) ? filemtime($main_css_path) : time();
$profile_css_path = __DIR__ . '/../assets/css/profile.css';
$profile_css_ver = file_exists($profile_css_path) ? filemtime($profile_css_path) : time();
$post_comment_css_path = __DIR__ . '/../assets/css/post_comment.css';
$group_comment_css_path = __DIR__ . '/../assets/css/group_comment.css';
$logo_path = __DIR__ . '/../assets/logo-green.svg';
$logo_ver = file_exists($logo_path) ? filemtime($logo_path) : time();
$site_logo = ($accessibility_dark || $accessibility_enabled['dark_contrast']) ? '/assets/icons/logo-greened.svg' : '/assets/logo-green.svg';
$site_logo_path = __DIR__ . '/..' . $site_logo;
$site_logo_ver = file_exists($site_logo_path) ? filemtime($site_logo_path) : time();

$register_url = BASE_PATH . (use_clean_urls() ? '/kayit' : '/register.php');
$login_url = BASE_PATH . (use_clean_urls() ? '/giris' : '/login.php');

$celebration = null;
$celebration_bg_color = '#ffffff';
$celebration_text_color = '#000000';
try {
    $today = new DateTimeImmutable('now');
    $celebration_stmt = query(
        'SELECT text, text_color, background_color FROM celebrations WHERE is_active = 1 AND MONTH(display_date) = ? AND DAY(display_date) = ? ORDER BY created_at DESC LIMIT 1',
        [(int)$today->format('m'), (int)$today->format('d')]
    );
    $celebration = $celebration_stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($celebration) {
        $celebration_text_color = preg_match('/^#[0-9A-Fa-f]{6}$/', $celebration['text_color']) ? $celebration['text_color'] : '#000000';
        $celebration_bg_color = preg_match('/^#[0-9A-Fa-f]{6}$/', $celebration['background_color']) ? $celebration['background_color'] : '#ffffff';
    }
} catch (Throwable $e) {
    error_log('Landing celebration query failed: ' . $e->getMessage());
}

?>
<!DOCTYPE html>
<html lang="tr" class="<?= htmlspecialchars(implode(' ', $accessibility_classes), ENT_QUOTES, 'UTF-8') ?>">
<head>
    <link rel="privacy-policy" href="<?= privacy_url() ?>">

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <title><?= htmlspecialchars(SITE_NAME . ' - Rahat Ağ', ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= BASE_PATH ?>/assets/logo-green.svg?v=<?= $logo_ver ?>">
    <link rel="shortcut icon" href="<?= BASE_PATH ?>/assets/logo-green.svg?v=<?= $logo_ver ?>">
    <link rel="apple-touch-icon" href="<?= BASE_PATH ?>/assets/logo-green.svg?v=<?= $logo_ver ?>">
    <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/main.css?v=<?= $main_css_ver ?>">
    <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/icons.css?v=<?= file_exists(__DIR__ . '/../assets/css/icons.css') ? filemtime(__DIR__ . '/../assets/css/icons.css') : time() ?>">
    <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/profile.css?v=<?= $profile_css_ver ?>">
    <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/post_comment.css?v=<?= file_exists($post_comment_css_path) ? filemtime($post_comment_css_path) : time() ?>">
    <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/group_comment.css?v=<?= file_exists($group_comment_css_path) ? filemtime($group_comment_css_path) : time() ?>">
    <?php if (!empty($extra_head)) { echo $extra_head; } ?>
    <style nonce="<?= htmlspecialchars($csp_nonce, ENT_QUOTES, 'UTF-8') ?>">
        .page-landing-basic .new-users-section {
            margin-bottom: 14px;
        }
        .page-landing-basic .new-users-grid {
            display: grid;
            grid-template-columns: repeat(3, 40px);
            gap: 6px;
            justify-content: center;
        }
        .page-landing-basic .new-user-item {
            display: block;
            width: 40px;
            height: 40px;
            padding: 0;
            border-radius: 50%;
            text-decoration: none;
        }
        .page-landing-basic .new-user-item:hover,
        .page-landing-basic .new-user-item:focus-visible {
            outline: 2px solid #407b28;
            outline-offset: 1px;
        }
        .page-landing-basic img.new-user-avatar {
            display: block;
            box-sizing: border-box;
            width: 40px;
            height: 40px;
            margin: 0;
            border-radius: 50%;
            object-fit: cover;
            border: 0;
        }
        .landing-header {
            width: 100%;
            background: #fff;
            border-bottom: 3px solid #407b28;
            box-shadow: 0 2px 5px rgba(0,0,0,0.05);
            padding: 12px 18px;
        }
        .landing-header-inner {
            max-width: 1180px;
            margin: 0 auto;
            display: grid;
            grid-template-columns: minmax(0, 1fr) minmax(120px, 1.8fr) minmax(0, 1fr);
            align-items: center;
            justify-content: space-between;
            gap: 18px;
        }
        .landing-logo {
            display: inline-flex;
            max-width: 100%;
            align-items: center;
            gap: 0;
            font-size: 20px;
            font-weight: 700;
            color: #407b28;
            text-decoration: none;
            white-space: nowrap;
        }
        .landing-logo img, .landing-logo .site-logo {
            height: 32px;
            width: auto;
            display: inline-block;
            margin: 0;
            image-rendering: optimizeQuality;
            align-self: center;
        }
        .landing-logo span {
            display: inline-block;
            line-height: 1;
            margin-top: 0;
        }
        .landing-logo .logo-text {
            display: flex;
            flex-direction: column;
            line-height: 1;
        }
        .landing-logo .logo-version {
            font-size: 11px;
            font-weight: 400;
            opacity: 0.75;
            margin-top: 2px;
        }
        .landing-header-center {
            max-width: 480px;
        }
        .landing-search-form {
            width: 100%;
            max-width: 480px;
        }
        .landing-search-form .search-bar {
            width: 100%;
            min-width: 0;
        }
        .landing-header-right {
            display: flex;
            align-items: center;
            gap: 8px;
            flex: 0 0 auto;
            min-width: 0;
            justify-self: end;
            justify-content: flex-end;
        }
        .landing-header-right .btn {
            white-space: nowrap;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 36px;
            padding: 7px 14px;
            font-size: 13px;
            line-height: 1.3;
            font-weight: 600;
        }
        .landing-header-right .btn-primary {
            background: #407b28;
            color: #fff;
            border-color: #407b28;
        }
        <?php if ($celebration): ?>
        .page-landing-basic .celebration-banner-content {
            background: <?= $celebration_bg_color ?>;
            color: <?= $celebration_text_color ?>;
        }
        <?php endif; ?>
        @media (max-width: 980px) {
            .landing-header-inner {
                grid-template-columns: minmax(0, 1fr) auto;
                gap: 10px;
            }
            .landing-logo {
                min-width: 0;
            }
            .landing-header-center {
                max-width: none;
                grid-column: 1 / -1;
                grid-row: 2;
            }
            .landing-header-right {
                grid-column: 2;
                grid-row: 1;
            }
        }
        @media (max-width: 640px) {
            .landing-header {
                padding: 12px;
            }
            .landing-logo {
                font-size: 16px;
            }
            .landing-logo img, .landing-logo .site-logo {
                height: 24px;
            }
            .landing-header-right .btn {
                padding: 7px 8px;
                font-size: 12px;
            }
        }
    </style>
    <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/button-theme.css?v=<?= filemtime(__DIR__ . '/../assets/css/button-theme.css') ?>">
    <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/accessibility.css?v=<?= filemtime(__DIR__ . '/../assets/css/accessibility.css') ?>">
</head>
<body<?= $body_attr ?>>
    <a href="#site-content" class="skip-link">Üst menüyü geç</a>
    <header class="landing-header">
        <div class="landing-header-inner">
            <a href="<?= BASE_PATH ?>/" class="landing-logo logo">
                <img src="<?= BASE_PATH . $site_logo ?>?v=<?= $site_logo_ver ?>" alt="<?= htmlspecialchars(SITE_NAME, ENT_QUOTES, 'UTF-8') ?> logo" class="site-logo">
                <span class="logo-text">
                    <span class="site-name"><?= htmlspecialchars(SITE_NAME, ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="logo-version">deneme sürüm 1.05</span>
                </span>
            </a>
            <div class="landing-header-center">
                <form action="<?= BASE_PATH ?><?= search_url() ?>" method="GET" class="landing-search-form">
                    <input type="text" name="q" class="search-bar" aria-label="Ara" placeholder="ara..." value="<?= htmlspecialchars($_GET['q'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                </form>
            </div>
            <div class="landing-header-right">
                <?php include __DIR__ . '/accessibility-menu.php'; ?>
                <a href="<?= $login_url ?>" class="btn btn-outline">Giriş Yap</a>
                <a href="<?= $register_url ?>" class="btn btn-primary">Kayıt Ol</a>
            </div>
        </div>
    </header>
    <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/cookie-notice.css">
    <?php include __DIR__ . '/cookie-notice.php'; ?>
    <?php if ($celebration): ?>
        <div class="celebration-banner-outer">
            <div class="celebration-banner-content"><?= nl2br(htmlspecialchars($celebration['text'], ENT_QUOTES, 'UTF-8')) ?></div>
        </div>
    <?php endif; ?>
    <?php if (!array_intersect(['page-landing-basic', 'login-page', 'register-page'], $body_classes)): ?>
        <div id="site-content" tabindex="-1"></div>
    <?php endif; ?>
