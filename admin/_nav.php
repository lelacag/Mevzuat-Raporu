<?php /* EN + TR comments used. */
// TOOL TEST
// Simple admin navigation partial
$path = $_SERVER['REQUEST_URI'] ?? '';
$active = '';
$admin_nav_path = parse_url($path, PHP_URL_PATH) ?: '';
$admin_nav_page = basename(rtrim($admin_nav_path, '/'));
if (($admin_nav_page === 'admin' || $admin_nav_page === 'index.php') && ($_GET['section'] ?? '') !== 'maintenance') $active = 'index';
if (strpos($path, 'users.php') !== false) $active = 'users';
if (strpos($path, 'pending_users.php') !== false) $active = 'pending_users';
if (strpos($path, 'reports.php') !== false) $active = 'reports';
if (strpos($path, 'badges.php') !== false || strpos($path, 'badges_edit.php') !== false) $active = 'badges';
if (strpos($path, 'badwords.php') !== false) $active = 'badwords';
if (strpos($path, 'premium_') !== false) $active = 'premium';
if (strpos($path, 'pending_review.php') !== false) $active = 'pending_review';
if (strpos($path, 'approved_words.php') !== false) $active = 'approved_words';

// Get pending review count
$pending_stmt = query("SELECT COUNT(*) as count FROM posts WHERE review_status = 'pending' AND deleted_at IS NULL");
$pending_count = $pending_stmt->fetch()['count'] ?? 0;

// Get pending user approvals count
$pending_users_stmt = query("SELECT COUNT(*) as count FROM users WHERE is_approved = 0 AND deleted_at IS NULL");
$pending_users_count = $pending_users_stmt->fetch()['count'] ?? 0;

// Get open reports count
try {
    $open_reports_stmt = query("SELECT COUNT(*) as count FROM reports WHERE status = 'open'");
    $open_reports_count = (int)($open_reports_stmt->fetch()['count'] ?? 0);
} catch (Exception $e) {
    $open_reports_count = 0;
}
?>

<nav class="admin-nav" aria-label="Yönetim menüsü">
    <div class="admin-nav-row">
    <span class="admin-nav-label">Genel</span>
    <div class="admin-nav-links">
    <?php if (is_admin() || admin_has_perm(null, 'view_admin_dashboard')): ?>
    <a href="<?= BASE_PATH ?>/admin/index.php" class="<?= $active === 'index' ? 'active' : '' ?>">Panel</a>
<?php endif; ?>
    <?php if (is_admin() || admin_has_perm(null, 'manage_users')): ?>
    <a href="<?= BASE_PATH ?>/admin/users.php" class="<?= $active === 'users' ? 'active' : '' ?>">Kullanıcılar</a>
<?php endif; ?>
    <?php if (is_admin() || admin_has_perm(null, 'approve_profiles')): ?>
    <a href="<?= BASE_PATH ?>/admin/pending_users.php" class="<?= $active === 'pending_users' ? 'active' : '' ?>">
        🌱 Onay Bekleyenler
        <?php if ($pending_users_count > 0): ?>
            <span class="notification-badge"><?= $pending_users_count ?></span>
        <?php endif; ?>
    </a>
<?php endif; ?>
    <?php if (is_admin() || admin_has_perm(null, 'view_reports') || admin_has_perm(null, 'moderate_content')): ?>
    <a href="<?= BASE_PATH ?>/admin/reports.php" class="<?= $active === 'reports' ? 'active' : '' ?>">
        Raporlar
        <?php if ($open_reports_count > 0): ?>
            <span class="notification-badge"><?= $open_reports_count ?></span>
        <?php endif; ?>
    </a>
<?php endif; ?>
    </div>
    </div>
    <div class="admin-nav-row">
    <span class="admin-nav-label">İçerik</span>
    <div class="admin-nav-links">
    <?php if (is_admin() || admin_has_perm(null, 'moderate_content')): ?>
    <a href="<?= BASE_PATH ?>/admin/pending_review.php" class="<?= $active === 'pending_review' ? 'active' : '' ?>">
        Şüpheli İçerik
        <?php if ($pending_count > 0): ?>
            <span class="notification-badge"><?= $pending_count ?></span>
        <?php endif; ?>
    </a>
<?php endif; ?>
    <?php if (is_admin() || admin_has_perm(null, 'manage_whitelist')): ?>
    <a href="<?= BASE_PATH ?>/admin/approved_words.php" class="<?= $active === 'approved_words' ? 'active' : '' ?>">Beyaz Liste</a>
<?php endif; ?>
    <?php if (is_admin() || admin_has_perm(null, 'manage_badges')): ?>
    <a href="<?= BASE_PATH ?>/admin/badges.php" class="<?= $active === 'badges' ? 'active' : '' ?>">Rozetler</a>
<?php endif; ?>
    <?php if (is_admin() || admin_has_perm(null, 'manage_roles')): ?>
        <a href="<?= BASE_PATH ?>/admin/roles.php" class="<?= strpos($path, 'roles.php') !== false ? 'active' : '' ?>"><?= t('admin_roles_title') ?></a>
    <?php endif; ?>
    <?php if (is_admin() || admin_has_perm(null, 'manage_bad_words')): ?>
    <a href="<?= BASE_PATH ?>/admin/badwords.php" class="<?= $active === 'badwords' ? 'active' : '' ?>">Kötü Kelimeler</a>
<?php endif; ?>
    <?php if (is_admin() || admin_has_perm(null, 'manage_nlp_corrections')): ?>
    <?php
    $nlp_pending_count = 0;
    try {
        $nlpTrainLib = dirname(__DIR__) . '/turkce-nlp-demo/nlp_training_lib.php';
        if (is_readable($nlpTrainLib)) {
            require_once $nlpTrainLib;
            if (function_exists('nlp_training_pending_count')) {
                $nlp_pending_count = nlp_training_pending_count();
            }
        }
    } catch (Throwable $e) {
        $nlp_pending_count = 0;
    }
    ?>
    <a href="<?= BASE_PATH ?>/turkce-nlp-demo/corrections-admin.php" class="<?= strpos($path, 'corrections-admin.php') !== false ? 'active' : '' ?>">NLP Düzeltmeleri</a>
    <a href="<?= BASE_PATH ?>/turkce-nlp-demo/training-admin.php" class="<?= strpos($path, 'training-admin.php') !== false ? 'active' : '' ?>">
        NLP İnceleme
        <?php if ($nlp_pending_count > 0): ?>
            <span class="notification-badge"><?= (int) $nlp_pending_count ?></span>
        <?php endif; ?>
    </a>
<?php endif; ?>
    </div>
    </div>
    <div class="admin-nav-row">
    <span class="admin-nav-label">Yönetim</span>
    <div class="admin-nav-links">
    <?php if (is_admin() || admin_has_perm(null, 'manage_billing') || admin_has_perm(null, 'view_billing_reports')): ?>
    <a href="<?= BASE_PATH ?>/admin/premium_users.php" class="<?= ($active === 'premium' && strpos($_SERVER['REQUEST_URI'], 'premium_settings.php') === false) ? 'active' : '' ?>">Premium Yönetimi</a>
    <?php /* IAP Status nav entry removed; module inactive. Restore when IAP_ENABLED=true. */ ?>
    <a href="<?= BASE_PATH ?>/admin/premium_settings.php" class="<?= strpos($_SERVER['REQUEST_URI'], 'premium_settings.php') !== false ? 'active' : '' ?>">Premium Ayarları</a>
<?php endif; ?>
    <?php if (is_admin() || admin_has_perm(null, 'manage_events') || admin_has_perm(null, 'approve_events')): ?>
    <a href="<?= BASE_PATH ?>/admin/events.php" class="<?= strpos($_SERVER['REQUEST_URI'], 'events.php') !== false ? 'active' : '' ?>">Etkinlikler</a>
<?php endif; ?>
    <?php if (is_admin() || admin_has_perm(null, 'manage_notifications')): ?>
    <a href="<?= BASE_PATH ?>/admin/announcements.php" class="<?= strpos($_SERVER['REQUEST_URI'], 'announcements.php') !== false && !isset($_GET['action']) ? 'active' : '' ?>">📢 Duyurular</a>
    <a href="<?= BASE_PATH ?>/admin/announcements.php?action=celebrations" class="<?= strpos($_SERVER['REQUEST_URI'], 'announcements.php') !== false && strpos($_SERVER['REQUEST_URI'], 'action=celebrations') !== false ? 'active' : '' ?>">🎉 Kutlamalar</a>
    <a href="<?= BASE_PATH ?>/admin/announcements.php?action=bulk_optin" class="<?= strpos($_SERVER['REQUEST_URI'], 'announcements.php') !== false && isset($_GET['action']) && $_GET['action'] === 'bulk_optin' ? 'active' : '' ?>">✉️ Bulk Mail</a>
<?php endif; ?>
    <?php if (is_admin()): ?>
    <?php if (community_cards_enabled()):
        $cardReviewPending = (int)$pdo->query("SELECT COUNT(*) FROM community_cards WHERE moderation_status = 'pending'")->fetchColumn(); ?>
        <a href="<?= BASE_PATH ?>/admin/community_cards.php" class="<?= strpos($path, '/admin/community_cards.php') !== false ? 'active' : '' ?>">Kart inceleme<?php if ($cardReviewPending): ?> <span class="notification-badge"><?= $cardReviewPending ?></span><?php endif; ?></a>
    <?php endif; ?>
    <?php if (defters_enabled($pdo)): ?><a href="<?= BASE_PATH ?>/admin/defters.php" class="<?= strpos($path, '/admin/defters.php') !== false ? 'active' : '' ?>">Defterler</a><?php endif; ?>
    <a href="<?= BASE_PATH ?>/admin/logo_decorations.php" class="<?= strpos($path, 'logo_decorations.php') !== false ? 'active' : '' ?>">Logo Süsleri</a>
    <?php endif; ?>
    </div>
    </div>
    <div class="admin-nav-row">
    <span class="admin-nav-label">Sistem</span>
    <div class="admin-nav-links">
    <?php if (is_admin()): ?>
    <a href="<?= BASE_PATH ?>/admin/index.php?section=maintenance" class="<?= (strpos($_SERVER['REQUEST_URI'], 'section=maintenance') !== false) ? 'active' : '' ?>">⚠️ Bakım Modu</a>
    <?php endif; ?>
    <!-- dev-only nav removed -->
    <?php if (is_admin() || admin_has_perm(null, 'view_system_logs')): ?>
    <a href="<?= BASE_PATH ?>/admin/url_sessions.php" class="<?= strpos($_SERVER['REQUEST_URI'], 'url_sessions.php') !== false ? 'active' : '' ?>">URL Oturumları</a>
<?php endif; ?>
    <?php if (is_admin() || admin_has_perm(null, 'moderate_content')): ?>
    <a href="<?= BASE_PATH ?>/admin/captcha_dashboard.php" class="<?= strpos($_SERVER['REQUEST_URI'], 'captcha_dashboard.php') !== false ? 'active' : '' ?>">CAPTCHA Panosu</a>
    <a href="<?= BASE_PATH ?>/admin/captcha_offenders.php" class="<?= strpos($_SERVER['REQUEST_URI'], 'captcha_offenders.php') !== false ? 'active' : '' ?>">CAPTCHA Şüphelileri</a>
<?php endif; ?>
    <?php if (is_admin() || admin_has_perm(null, 'view_system_logs')): ?>
    <a href="<?= BASE_PATH ?>/admin/blocked_ips.php" class="<?= strpos($_SERVER['REQUEST_URI'], 'blocked_ips.php') !== false ? 'active' : '' ?>">Engellenen IP'ler</a>
    <a href="<?= BASE_PATH ?>/admin/audit_logs.php" class="<?= strpos($_SERVER['REQUEST_URI'], 'audit_logs.php') !== false ? 'active' : '' ?>">Denetim Kayıtları</a>
<?php endif; ?>
    </div>
    </div>
</nav>