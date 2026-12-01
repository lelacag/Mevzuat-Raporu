<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

$current_user_id = get_current_user_id();
if (!$current_user_id) {
    header('Location: ' . BASE_PATH . '/giris');
    exit;
}


$profile_user = query(
    'SELECT id, username, password_hash FROM users WHERE id = ? AND deleted_at IS NULL',
    [$current_user_id]
)->fetch(PDO::FETCH_ASSOC);
if (!$profile_user) {
    error_log("password_change.php: user lookup failed for user_id={$current_user_id}");
    header('Location: ' . BASE_PATH . '/giris');
    exit;
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $current_password = $_POST['current_password'] ?? '';
    $new_password = $_POST['new_password'] ?? '';
    $new_password_confirm = $_POST['new_password_confirm'] ?? '';

    if (empty($current_password) || empty($new_password) || empty($new_password_confirm)) {
        $errors['form'] = 'Lütfen tüm şifre alanlarını doldurun.';
    } elseif (!password_verify($current_password, $profile_user['password_hash'])) {
        $errors['current_password'] = 'Mevcut şifre yanlış.';
    } elseif ($new_password !== $new_password_confirm) {
        $errors['new_password_confirm'] = 'Yeni şifre ile onayı eşleşmiyor.';
    } elseif (strlen($new_password) < 8) {
        $errors['new_password'] = 'Yeni şifre en az 8 karakter olmalıdır.';
    } elseif (!preg_match('/[A-Z]/', $new_password) || !preg_match('/[a-z]/', $new_password) || !preg_match('/[0-9]/', $new_password)) {
        $errors['new_password'] = 'Yeni şifre en az bir büyük harf, bir küçük harf ve bir rakam içermelidir.';
    } elseif (password_verify($new_password, $profile_user['password_hash'])) {
        $errors['new_password'] = 'Yeni şifre önceki şifre ile aynı olmamalıdır.';
    }

    if (empty($errors)) {
        $new_hash = password_hash($new_password, PASSWORD_DEFAULT);
        query('UPDATE users SET password_hash = ? WHERE id = ?', [$new_hash, $current_user_id]);
        if (function_exists('revoke_user_url_sessions')) {
            revoke_user_url_sessions($current_user_id);
        }
        session_regenerate_id(true);
        $_SESSION['flash'] = 'Şifreniz başarıyla değiştirildi.';
        header('Location: ' . profile_url($profile_user['username']));
        exit;
    }
}

$META_TITLE = 'Şifre Değiştir - Hesap Ayarları';
$account_settings_url = profile_settings_tab_url('account');
require_once __DIR__ . '/includes/header.php';
?>
<div class="main-container single-column">
    <main class="content-area form-centered password-settings">
        <a href="<?= htmlspecialchars($account_settings_url, ENT_QUOTES, 'UTF-8') ?>" class="back-link">← Hesap Ayarlarına Dön</a>
        <header class="password-settings-heading">
            <p class="password-settings-eyebrow">Hesap güvenliği</p>
            <h1 class="section-title">Şifre Değiştir</h1>
            <p class="settings-subtitle">Hesabınızı korumak için yalnızca burada kullandığınız güçlü bir şifre seçin.</p>
        </header>

        <?php if (!empty($errors)): ?>
            <div class="profile-settings-errors" id="password-errors" role="alert" tabindex="-1">
                <strong>Şifreniz değiştirilemedi.</strong>
                <ul>
                    <?php foreach ($errors as $field => $error): ?>
                        <li><a href="#<?= $field === 'form' ? 'current_password' : $field ?>"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></a></li>
                    <?php endforeach; ?>
                </ul>
                <p>Güvenliğiniz için şifre alanlarını yeniden doldurun.</p>
            </div>
        <?php endif; ?>

        <form method="POST" class="password-settings-form settings-card" aria-labelledby="password-form-title">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generate_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <h2 class="settings-card-title" id="password-form-title">Yeni şifrenizi belirleyin</h2>
            <p class="password-settings-required">Tüm alanların doldurulması zorunludur.</p>
            <div class="password-settings-field">
                <label for="current_password">Mevcut şifre</label>
                <input type="password" id="current_password" name="current_password" autocomplete="current-password" required aria-invalid="<?= isset($errors['current_password']) ? 'true' : 'false' ?>"<?= isset($errors['current_password']) ? ' aria-describedby="current-password-error"' : '' ?>>
                <?php if (isset($errors['current_password'])): ?>
                    <p class="field-error" id="current-password-error"><?= htmlspecialchars($errors['current_password'], ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
            </div>
            <div class="password-settings-field password-settings-new">
                <label for="new_password">Yeni şifre</label>
                <input type="password" id="new_password" name="new_password" autocomplete="new-password" required aria-describedby="password-requirements<?= isset($errors['new_password']) ? ' new-password-error' : '' ?>" aria-invalid="<?= isset($errors['new_password']) ? 'true' : 'false' ?>">
                <?php if (isset($errors['new_password'])): ?>
                    <p class="field-error" id="new-password-error"><?= htmlspecialchars($errors['new_password'], ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
                <div class="password-settings-requirements" id="password-requirements">
                    <h3>Güçlü bir şifre için</h3>
                    <ul>
                        <li>En az 8 karakter kullanın.</li>
                        <li>En az bir büyük harf, bir küçük harf ve bir rakam ekleyin.</li>
                        <li>Mevcut şifrenizden farklı bir şifre seçin.</li>
                    </ul>
                </div>
            </div>
            <div class="password-settings-field">
                <label for="new_password_confirm">Yeni şifre (tekrar)</label>
                <input type="password" id="new_password_confirm" name="new_password_confirm" autocomplete="new-password" required aria-describedby="password-confirm-hint<?= isset($errors['new_password_confirm']) ? ' password-confirm-error' : '' ?>" aria-invalid="<?= isset($errors['new_password_confirm']) ? 'true' : 'false' ?>">
                <p class="password-settings-hint" id="password-confirm-hint">Doğrulamak için yeni şifrenizi tekrar yazın.</p>
                <?php if (isset($errors['new_password_confirm'])): ?>
                    <p class="field-error" id="password-confirm-error"><?= htmlspecialchars($errors['new_password_confirm'], ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
            </div>
            <div class="profile-settings-action-row">
                <button type="submit" class="profile-settings-primary">Şifreyi Güncelle</button>
                <a href="<?= htmlspecialchars($account_settings_url, ENT_QUOTES, 'UTF-8') ?>" class="profile-settings-secondary">Vazgeç</a>
            </div>
        </form>
        <p class="password-settings-footer">Şifrenizi kimseyle paylaşmayın. Güçlü şifreler oluşturmak ve saklamak için bir şifre yöneticisi kullanabilirsiniz.</p>
    </main>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
