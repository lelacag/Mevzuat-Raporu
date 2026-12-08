<?php
require_once __DIR__ . '/includes/header.php';

$message = '';
$error = '';
$token = $_GET['token'] ?? '';

if (empty($token)) {
    $error = 'Geçersiz doğrulama bağlantısı.';
} else {
    // Find user with this token
    $stmt = query("SELECT id, username, email, verification_token_expiry FROM users WHERE verification_token = ? AND email_verified = 0", [$token]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$user) {
        $error = 'Doğrulama bağlantısı geçersiz veya zaten kullanılmış.';
    } elseif ($user['verification_token_expiry'] && strtotime($user['verification_token_expiry']) < time()) {
        $error = 'Doğrulama bağlantısının süresi dolmuş. Lütfen yeni bir doğrulama e-postası isteyin.';
    } else {
        // Verify the email
        query("UPDATE users SET email_verified = 1, verification_token = NULL, verification_token_expiry = NULL WHERE id = ?", [$user['id']]);
        $message = 'E-posta adresiniz başarıyla doğrulandı! Artık giriş yapabilirsiniz.';
    }
}
?>

<style nonce="<?= htmlspecialchars($csp_nonce, ENT_QUOTES, 'UTF-8') ?>">
    .verification-page {
        align-content: start;
        padding-top: 32px;
        padding-bottom: 32px;
    }
    .verification-page .verification-content {
        border-radius: 8px;
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
    }
    .verification-card {
        padding: 36px 24px;
        text-align: center;
    }
    .verification-icon {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 52px;
        height: 52px;
        margin-bottom: 16px;
        border-radius: 50%;
        background: #eaf4e4;
        color: #32651e;
        font-size: 28px;
        font-weight: 700;
    }
    .verification-icon-error {
        background: #fbeaea;
        color: #a12626;
    }
    .verification-card h1 {
        margin: 0 0 12px;
        color: #263a21;
        font-size: 22px;
    }
    .verification-card p {
        margin: 0 auto 24px;
        max-width: 400px;
        color: #444;
        line-height: 1.6;
    }
    .verification-card .verification-action {
        display: inline-block;
        padding: 10px 24px;
        font-weight: 600;
        text-decoration: none;
    }
</style>

<div class="main-container single-column verification-page">
    <main class="content-area verification-content">
        <div class="verification-card">
            <div class="verification-icon<?= $error ? ' verification-icon-error' : '' ?>" aria-hidden="true"><?= $error ? '!' : '✓' ?></div>
            <h1>E-posta Doğrulama</h1>

            <?php if ($message): ?>
                <p><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
                <a href="<?= BASE_PATH ?>/giris" class="btn green-action-button verification-action">Giriş Yap</a>
            <?php endif; ?>

            <?php if ($error): ?>
                <p><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
                <a href="<?= BASE_PATH ?>/kayit" class="btn btn-outline-green verification-action">Kayıt Sayfasına Dön</a>
            <?php endif; ?>
        </div>
    </main>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
