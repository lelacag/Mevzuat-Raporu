<?php
/**
 * Tahlil result page: shows the visitor's latest result or an explicitly shared result.
 * URL: /tahlil/{slug}/{id}/sonuc
 */
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if (!$id) {
    http_response_code(404);
    echo "<div class=\"main-container\"><main class=\"content-area\">Tahlil bulunamadı.</main></div>";
    require_once __DIR__ . '/includes/footer.php';
    exit;
}

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions_legacy.php';

$test = get_test_by_id($id);
if (!$test) {
    http_response_code(404);
    echo "<div class=\"main-container\"><main class=\"content-area\">Tahlil bulunamadı.</main></div>";
    require_once __DIR__ . '/includes/footer.php';
    exit;
}

$seo_slug = $test['slug'] ?? (function_exists('generate_slug') ? generate_slug($test['title']) . '-' . $test['id'] : 'tahlil-' . $test['id']);
$seo_url = BASE_PATH . '/tahlil/' . rawurlencode($seo_slug) . '/' . (int)$test['id'];
$result_url = full_url($seo_url . '/sonuc');
$is_shared = array_key_exists('paylas', $_GET);
$share_url = null;
$share_error = false;
$test_result = null;
$shared_username = '';

header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex');
if ($is_shared) {
    $token = $_GET['paylas'];
    $shared_result = is_string($token) ? read_test_result_share_token($token, $id) : null;
    if ($shared_result === null) {
        http_response_code(404);
    } else {
        $test_result = get_test_result_for_score($test, $shared_result['score']);
        if ($shared_result['user_id'] !== null) {
            $sharer = get_user($shared_result['user_id']);
            $shared_username = (string)($sharer['username'] ?? '');
        }
        $CANONICAL_URL = $result_url . '?paylas=' . rawurlencode($token);
    }
} else {
    $user_id = get_current_user_id();
    $test_result = get_user_test_result($test, $user_id);
    if ($test_result === null) {
        header('Location: ' . $seo_url);
        exit;
    }
    if (isset($test_result['sum']) && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'share_result') {
        require_csrf();
        try {
            $token = create_test_result_share_token($id, (int)$test_result['sum'], $user_id ? (int)$user_id : null);
            $share_url = $result_url . '?paylas=' . rawurlencode($token);
        } catch (RuntimeException $error) {
            $share_error = true;
        }
    }
}

// Optional back link to wherever the tahlil was taken from (feed, group, post...).
$back_url = $is_shared ? '' : validate_referer($_GET['ref'] ?? '', '', false);

$META_TITLE = ($shared_username !== '' ? $shared_username . ' | ' : '') . 'Tahlil Sonucu: ' . ($test['title'] ?: 'Tahlil') . ' — ' . SITE_NAME;
$meta_source = strip_tags($is_shared ? ($test_result['out'] ?? '') : ($test['title'] ?? ''));
$META_DESCRIPTION = function_exists('mb_substr') ? mb_substr($meta_source, 0, 160) : substr($meta_source, 0, 160);

require_once __DIR__ . '/includes/header.php';
if ($is_shared) {
    header('Referrer-Policy: no-referrer');
}
?>
<link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/post-card.css?v=<?= filemtime(__DIR__ . '/assets/css/post-card.css') ?>">
<div class="main-container">
    <main id="content" class="content-area narrow" role="main">
        <div class="card-box padded">
            <div class="post-test tahlil-card tahlil-result-page">
                <span class="tahlil-card-badge">TAHLİL</span>
                <h2 class="tahlil-result-page-title"><a href="<?= htmlspecialchars($seo_url, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$test['title']) ?></a></h2>
                <div class="test-result tahlil-result-page-box">
                    <div class="tahlil-result-heading"><?= $is_shared ? 'Paylaşılan Sonuç' : 'Sonucun' ?></div>
                    <?php if ($is_shared && $test_result !== null): ?>
                        <div class="muted small tahlil-result-sharer">
                            <?php if ($shared_username !== ''): ?>
                                <span>Paylaşan:</span>
                                <a class="tahlil-result-sharer-link" href="<?= htmlspecialchars(profile_url($shared_username), ENT_QUOTES, 'UTF-8') ?>">
                                    <span class="tahlil-result-sharer-avatar" aria-hidden="true"><?= render_user_avatar($sharer, 32, 'user-avatar-small', false, true) ?></span>
                                    <?= htmlspecialchars($shared_username, ENT_QUOTES, 'UTF-8') ?>
                                </a>
                            <?php else: ?>
                                Paylaşan belirtilmedi.
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <div class="tahlil-result-page-text"><?= htmlspecialchars($test_result === null ? 'Paylaşım bağlantısı geçersiz.' : (string)($test_result['out'] ?? '')) ?></div>
                </div>
                <?php if (isset($test_result['sum'])): ?>
                    <div class="muted small">Toplam puan: <?= (int)$test_result['sum'] ?></div>
                <?php endif; ?>
                <div class="post-card-actions tahlil-result-page-actions" role="group" aria-label="Tahlil seçenekleri">
                    <?php if (!$is_shared && $user_id): ?>
                        <a href="<?= BASE_PATH ?>/post.php?action=new&amp;share_test_result=<?= (int)$test['id'] ?>" class="post-action" title="Gönderi Olarak Paylaş" aria-label="Gönderi Olarak Paylaş">
                            <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=3#share"></use></svg>
                        </a>
                    <?php endif; ?>
                    <?php if (!$is_shared && isset($test_result['sum'])): ?>
                        <form method="post">
                            <input type="hidden" name="action" value="share_result">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generate_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                            <button type="submit" class="post-action" title="Paylaşım Bağlantısı Oluştur" aria-label="Paylaşım Bağlantısı Oluştur">
                                <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#link"></use></svg>
                            </button>
                        </form>
                    <?php endif; ?>
                    <?php if ($back_url !== '' && $back_url !== $seo_url): ?>
                        <a href="<?= htmlspecialchars($back_url, ENT_QUOTES, 'UTF-8') ?>" class="post-action" title="Geri Dön" aria-label="Geri Dön">
                            <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=3#reply"></use></svg>
                        </a>
                    <?php endif; ?>
                    <a href="<?= htmlspecialchars($seo_url, ENT_QUOTES, 'UTF-8') ?>" class="post-action" title="Tahlili Gör" aria-label="Tahlili Gör">
                        <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#quiz"></use></svg>
                    </a>
                </div>
                <?php if (!$is_shared && !$user_id && $test_result !== null): ?>
                    <div class="tahlil-register-cta" role="region" aria-label="Kayıt ol">
                        <strong class="tahlil-register-cta-title">Sonucunu kaybetme!</strong>
                        <p class="tahlil-register-cta-text">Ücretsiz kayıt ol; sonuçlarını kaydet, paylaş ve diğer tahlilleri çöz.</p>
                        <div class="tahlil-register-cta-actions">
                            <a class="btn-post" href="<?= htmlspecialchars(BASE_PATH . (use_clean_urls() ? '/kayit' : '/register.php'), ENT_QUOTES, 'UTF-8') ?>">Kayıt Ol</a>
                            <a class="btn-outline" href="<?= htmlspecialchars(BASE_PATH . (use_clean_urls() ? '/giris' : '/login.php'), ENT_QUOTES, 'UTF-8') ?>">Giriş Yap</a>
                        </div>
                    </div>
                <?php endif; ?>
                <?php if ($share_url !== null): ?>
                    <label class="tahlil-share-output small" for="tahlil-share-url">
                        Paylaşım bağlantısı
                        <input type="url" id="tahlil-share-url" readonly aria-describedby="tahlil-share-notice" value="<?= htmlspecialchars($share_url, ENT_QUOTES, 'UTF-8') ?>">
                    </label>
                    <small id="tahlil-share-notice" class="muted"><?= $user_id ? 'Bağlantıyı bilen herkes sonucu ve kullanıcı adını görebilir.' : 'Bağlantıyı bilen herkes sonucu görebilir.' ?></small>
                <?php elseif ($share_error): ?>
                    <p role="alert">Paylaşım bağlantısı oluşturulamadı. Tekrar deneyin.</p>
                <?php endif; ?>
            </div>
        </div>
    </main>
</div>

<?php require_once __DIR__ . '/includes/footer.php';
