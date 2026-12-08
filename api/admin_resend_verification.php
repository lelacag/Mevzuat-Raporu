<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';

require_admin_perm('approve_profiles');

$redirect = BASE_PATH . '/admin/pending_users.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $_SESSION['flash_error'] = 'Geçersiz istek';
    header('Location: ' . $redirect);
    exit;
}

if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
    $_SESSION['flash_error'] = 'Geçersiz istek (CSRF)';
    header('Location: ' . $redirect);
    exit;
}

$user_id = (int)($_POST['user_id'] ?? 0);
if ($user_id <= 0) {
    $_SESSION['flash_error'] = 'Kullanıcı bulunamadı.';
    header('Location: ' . $redirect);
    exit;
}

$admin_id = get_current_user_id();
if (!check_rate_limit('verification_reminder', (string)$admin_id, 10, 3600)) {
    $_SESSION['flash_error'] = 'Çok fazla doğrulama hatırlatması gönderildi. Lütfen daha sonra tekrar deneyin.';
    header('Location: ' . $redirect);
    exit;
}

$user = null;
$verification_token = null;
$verification_expiry = null;
$verification_email_sent = false;

try {
    $user = query(
        'SELECT id, username, email, email_verified, verification_token, verification_token_expiry, deleted_at FROM users WHERE id = ? LIMIT 1',
        [$user_id]
    )->fetch(PDO::FETCH_ASSOC);

    if (!$user || $user['deleted_at']) {
        $_SESSION['flash_error'] = 'Kullanıcı bulunamadı.';
        header('Location: ' . $redirect);
        exit;
    }
    if ($user['email_verified']) {
        $_SESSION['flash_error'] = 'Bu kullanıcının e-posta adresi zaten doğrulanmış.';
        header('Location: ' . $redirect);
        exit;
    }
    if (!defined('MAIL_ENABLED') || !MAIL_ENABLED) {
        $_SESSION['flash_error'] = 'E-posta gönderimi şu anda etkin değil.';
        header('Location: ' . $redirect);
        exit;
    }

    $verification_token = bin2hex(random_bytes(32));
    $verification_expiry = date('Y-m-d H:i:s', strtotime('+24 hours'));
    $updated = query(
        'UPDATE users SET verification_token = ?, verification_token_expiry = ?
         WHERE id = ? AND email_verified = 0
           AND verification_token <=> ? AND verification_token_expiry <=> ?',
        [$verification_token, $verification_expiry, $user_id, $user['verification_token'], $user['verification_token_expiry']]
    );
    if ($updated->rowCount() !== 1) {
        $_SESSION['flash_error'] = 'Kullanıcının doğrulama durumu değişmiş. Lütfen sayfayı yenileyin.';
        header('Location: ' . $redirect);
        exit;
    }

    if (!send_verification_email($user['email'], $user['username'], $verification_token)) {
        query(
            'UPDATE users SET verification_token = ?, verification_token_expiry = ?
             WHERE id = ? AND email_verified = 0
               AND verification_token = ? AND verification_token_expiry = ?',
            [$user['verification_token'], $user['verification_token_expiry'], $user_id, $verification_token, $verification_expiry]
        );
        error_log('[ADMIN_RESEND_VERIFICATION] Email send failed for user_id=' . $user_id);
        $_SESSION['flash_error'] = 'Doğrulama e-postası gönderilemedi. Lütfen daha sonra tekrar deneyin.';
        header('Location: ' . $redirect);
        exit;
    }
    $verification_email_sent = true;

    log_admin_action('resend_verification_email', 'resent verification email for user_id=' . $user_id, $admin_id);
    $_SESSION['flash'] = 'E-posta doğrulama hatırlatması @' . $user['username'] . ' kullanıcısına gönderildi.';
} catch (Throwable $e) {
    if ($user && $verification_token !== null && !$verification_email_sent) {
        try {
            query(
                'UPDATE users SET verification_token = ?, verification_token_expiry = ?
                 WHERE id = ? AND email_verified = 0
                   AND verification_token = ? AND verification_token_expiry = ?',
                [$user['verification_token'], $user['verification_token_expiry'], $user_id, $verification_token, $verification_expiry]
            );
        } catch (Throwable $restore_error) {
            error_log('[ADMIN_RESEND_VERIFICATION] Could not restore token for user_id=' . $user_id . ': ' . $restore_error->getMessage());
        }
    }
    error_log('[ADMIN_RESEND_VERIFICATION] Failed for user_id=' . $user_id . ': ' . $e->getMessage());
    $_SESSION['flash_error'] = 'Doğrulama e-postası gönderilirken bir hata oluştu.';
}

header('Location: ' . $redirect);
exit;
