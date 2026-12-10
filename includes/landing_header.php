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
require_once __DIR__ . '/logo_decorations.php';

if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
    error_log('Unable to start guest session for accessibility settings');
}
if (session_status() === PHP_SESSION_ACTIVE) {
    $_SESSION['accessibility_ready'] = true;
}
$csrf_token = generate_csrf_token();
$current_user_id = get_current_user_id();
if (isset($prepare_landing_pagination)) {
    $pagination = $prepare_landing_pagination();
}

$csp_nonce = base64_encode(random_bytes(16));
if (php_sapi_name() !== 'cli' && !headers_sent()) {
    header("Content-Security-Policy: default-src 'self'; script-src 'none'; require-trusted-types-for 'script'; style-src 'self' 'nonce-" . $csp_nonce . "'; style-src-attr 'none'; img-src 'self' data:; font-src 'self'; connect-src 'self'; object-src 'none'; form-action 'self'; base-uri 'self'; frame-ancestors 'self'");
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
$landing_css_path = __DIR__ . '/../assets/css/landing-main.css';
if (in_array('page-landing-basic', $body_classes, true) && is_file($landing_css_path)) {
    $main_css_path = $landing_css_path;
}
$main_css_ver = file_exists($main_css_path) ? filemtime($main_css_path) : time();
$profile_css_path = __DIR__ . '/../assets/css/profile.css';
$profile_css_ver = file_exists($profile_css_path) ? filemtime($profile_css_path) : time();
$post_comment_css_path = __DIR__ . '/../assets/css/post_comment.css';
$group_comment_css_path = __DIR__ . '/../assets/css/group_comment.css';
$inline_landing_css = static function(string $filename) use ($csp_nonce): void {
    $css = file_get_contents(__DIR__ . '/../assets/css/' . $filename);
    $css = str_replace(['../icons/', '../fonts/'], [BASE_PATH . '/assets/icons/', BASE_PATH . '/assets/fonts/'], $css);
    echo '<style nonce="' . htmlspecialchars($csp_nonce, ENT_QUOTES, 'UTF-8') . '">' . $css . "</style>\n";
};
$site_logo = ($accessibility_dark || $accessibility_enabled['dark_contrast']) ? '/assets/icons/logo-greened.svg' : '/assets/logo-green.svg';
$site_logo_path = __DIR__ . '/..' . $site_logo;
$site_logo_ver = file_exists($site_logo_path) ? filemtime($site_logo_path) : time();
$logo_decoration = active_logo_decoration();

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
    <?php if (function_exists('canonical_url')): ?>
        <link rel="canonical" href="<?= htmlspecialchars(canonical_url(), ENT_QUOTES, 'UTF-8') ?>">
    <?php endif; ?>
    <?php if (!empty($pagination['has_prev']) && !empty($pagination['first_id'])): ?>
        <link rel="prev" href="<?= htmlspecialchars(BASE_PATH . '/?before=' . rawurlencode((string)$pagination['first_id']), ENT_QUOTES, 'UTF-8') ?>">
    <?php endif; ?>
    <?php if (!empty($pagination['has_next']) && !empty($pagination['last_id'])): ?>
        <link rel="next" href="<?= htmlspecialchars(BASE_PATH . '/?after=' . rawurlencode((string)$pagination['last_id']), ENT_QUOTES, 'UTF-8') ?>">
    <?php endif; ?>
    <?php if (!empty($META_DESCRIPTION)): ?>
        <meta name="description" content="<?= htmlspecialchars(mb_substr($META_DESCRIPTION, 0, 160), ENT_QUOTES, 'UTF-8') ?>">
    <?php endif; ?>
    <?php include __DIR__ . '/favicon.php'; ?>
    <?php if (in_array('page-landing-basic', $body_classes, true)): ?>
        <?php foreach ([basename($main_css_path), 'icons.css', 'profile.css', 'post_comment.css', 'group_comment.css'] as $stylesheet) $inline_landing_css($stylesheet); ?>
    <?php else: ?>
        <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/<?= basename($main_css_path) ?>?v=<?= $main_css_ver ?>">
        <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/icons.css?v=<?= file_exists(__DIR__ . '/../assets/css/icons.css') ? filemtime(__DIR__ . '/../assets/css/icons.css') : time() ?>">
        <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/profile.css?v=<?= $profile_css_ver ?>">
        <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/post_comment.css?v=<?= file_exists($post_comment_css_path) ? filemtime($post_comment_css_path) : time() ?>">
        <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/group_comment.css?v=<?= file_exists($group_comment_css_path) ? filemtime($group_comment_css_path) : time() ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/logo-decoration.css?v=<?= filemtime(__DIR__ . '/../assets/css/logo-decoration.css') ?>">
    <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/logo-ticker.css?v=<?= filemtime(__DIR__ . '/../assets/css/logo-ticker.css') ?>">
    <?php if (!empty($extra_head)) { echo $extra_head; } ?>
    <style nonce="<?= htmlspecialchars($csp_nonce, ENT_QUOTES, 'UTF-8') ?>">
        body.page-landing-basic {
            height: auto;
            min-height: 100vh;
        }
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
            position: sticky;
            top: 0;
            z-index: 100;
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
        @media (min-width: 981px) {
            .landing-header {
                padding-top: 3px;
                padding-bottom: 3px;
            }
            .landing-header .accessibility-trigger {
                width: 32px;
                height: 32px;
                padding: 3px;
            }
            .landing-header .landing-header-right .btn {
                box-sizing: border-box;
                min-height: 32px;
                padding: 5px 12px;
            }
            .page-landing-basic .sidebar-section.invite .invite-btn {
                padding: 5px 12px;
            }
            .page-landing-basic .join-actions-register .btn-post,
            .page-landing-basic .join-actions-login .btn-outline {
                width: 112px !important;
                height: 32px !important;
                padding: 5px 12px !important;
            }
        }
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
    <?php if (in_array('page-landing-basic', $body_classes, true)): ?>
        <?php foreach (['button-theme.css', 'accessibility.css'] as $stylesheet) $inline_landing_css($stylesheet); ?>
    <?php else: ?>
        <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/button-theme.css?v=<?= filemtime(__DIR__ . '/../assets/css/button-theme.css') ?>">
        <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/accessibility.css?v=<?= filemtime(__DIR__ . '/../assets/css/accessibility.css') ?>">
    <?php endif; ?>
    <?php if (!isset($_COOKIE['cookie_notice_accepted']) && empty($GLOBALS['url_session_user_id'])): ?>
        <style nonce="<?= htmlspecialchars($csp_nonce, ENT_QUOTES, 'UTF-8') ?>"><?php readfile(__DIR__ . '/../assets/css/cookie-notice.css'); ?></style>
    <?php endif; ?>
    <?php if (in_array('page-landing-basic', $body_classes, true)): ?>
        <?php $inline_landing_css('post-card.css'); ?>
        <?php $inline_landing_css('reshare-menu.css'); ?>
        <?php $post_card_css_loaded = true; ?>
    <?php else: ?>
        <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/reshare-menu.css?v=<?= filemtime(__DIR__ . '/../assets/css/reshare-menu.css') ?>">
    <?php endif; ?>
    <?php if (in_array('page-landing-basic', $body_classes, true)): ?>
        <?php $inline_landing_css('accessibility-fixes.css'); ?>
    <?php else: ?>
        <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/accessibility-fixes.css?v=<?= filemtime(__DIR__ . '/../assets/css/accessibility-fixes.css') ?>">
    <?php endif; ?>
</head>
<body<?= $body_attr ?>>
    <a href="#site-content" class="skip-link">Üst menüyü geç</a>
    <header class="landing-header">
        <div class="landing-header-inner">
            <div class="logo-decoration-group">
            <a href="<?= BASE_PATH ?>/" class="landing-logo logo">
                <img src="<?= BASE_PATH . $site_logo ?>?v=<?= $site_logo_ver ?>" alt="<?= htmlspecialchars(SITE_NAME, ENT_QUOTES, 'UTF-8') ?> logo" class="site-logo" width="46" height="38">
                <span class="logo-text">
                    <span class="site-name"><?= htmlspecialchars(SITE_NAME, ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="logo-version logo-ticker" aria-label="deneme sürümü 1.06, Rahat Sosyal Medya">
                        <span class="logo-ticker-track" aria-hidden="true">
                            <span class="logo-ticker-line">deneme sürümü 1.06</span>
                            <span class="logo-ticker-line">Rahat Sosyal Medya</span>
                            <span class="logo-ticker-line">deneme sürümü 1.06</span>
                        </span>
                    </span>
                </span>
            </a>
            <?php render_logo_decoration($logo_decoration); ?>
            </div>
            <div class="landing-header-center">
                <form action="<?= BASE_PATH ?><?= search_url() ?>" method="GET" class="landing-search-form">
                    <input type="text" name="q" class="search-bar" aria-label="Ara" placeholder="ara..." value="<?= htmlspecialchars($_GET['q'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <button type="submit" class="search-submit">Ara</button>
                </form>
            </div>
            <div class="landing-header-right">
                <?php include __DIR__ . '/accessibility-menu.php'; ?>
                <a href="<?= $login_url ?>" class="btn btn-outline">Giriş Yap</a>
                <a href="<?= $register_url ?>" class="btn btn-primary">Kayıt Ol</a>
            </div>
        </div>
    </header>
    <?php include __DIR__ . '/cookie-notice.php'; ?>
    <?php if ($celebration): ?>
        <div class="celebration-banner-outer">
            <div class="celebration-banner-content"><?= nl2br(htmlspecialchars($celebration['text'], ENT_QUOTES, 'UTF-8')) ?></div>
        </div>
    <?php endif; ?>
    <?php if (!array_intersect(['page-landing-basic', 'login-page', 'register-page'], $body_classes)): ?>
        <div id="site-content" tabindex="-1"></div>
    <?php endif; ?>
