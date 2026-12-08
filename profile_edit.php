<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

$current_user_id = get_current_user_id();
if (!$current_user_id) {
    header('Location: ' . BASE_PATH . '/giris');
    exit;
}

$profile_user = get_user($current_user_id);
if (!$profile_user) {
    header('Location: ' . home_url());
    exit;
}

$errors = [];
$is_premium = is_user_premium($current_user_id);
$tabs = ['profile' => 'Profil', 'notifications' => 'Bildirimler'];
if ($is_premium) {
    $tabs['premium'] = 'Premium';
}
$tabs['account'] = 'Hesap ve Güvenlik';
$tab_slug = $_GET['settings_tab_slug'] ?? null;
$legacy_tab = $_GET['tab'] ?? null;
$requested_tab = $tab_slug === null ? $legacy_tab : array_search($tab_slug, profile_settings_tab_slugs(), true);
$active_tab = is_string($requested_tab) && isset($tabs[$requested_tab]) ? $requested_tab : 'profile';
$tab_url_with_session = static function (string $tab) use ($current_user_id): string {
    $url = profile_settings_tab_url($tab);
    // Preserve only a token already validated by the authentication bootstrap.
    if ((int)($GLOBALS['url_session_user_id'] ?? 0) === (int)$current_user_id
        && is_string($_REQUEST['sid'] ?? null)
        && preg_match('/\A[A-Za-z0-9._-]+\z/', $_REQUEST['sid'])) {
        $url .= '?sid=' . rawurlencode($_REQUEST['sid']);
    }
    return $url;
};
if (in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)
    && is_string($legacy_tab) && isset($tabs[$legacy_tab])) {
    header('Location: ' . $tab_url_with_session($active_tab), true, 302);
    exit;
}
$colors = [
    '#2ecc71' => 'Yeşil', '#3498db' => 'Mavi', '#e74c3c' => 'Kırmızı',
    '#f39c12' => 'Turuncu', '#9b59b6' => 'Mor', '#1abc9c' => 'Turkuaz',
    '#34495e' => 'Koyu Gri', '#e67e22' => 'Portakal',
];
$notification_fields = ['notify_by_email', 'notify_on_mention', 'notify_on_reply', 'notify_on_report', 'notify_on_system'];
$profile_themes = ['default' => 'Varsayılan', 'monochrome' => 'Siyah Beyaz'];
$display_profile_theme = $profile_user['profile_theme'] ?? 'default';
$display_bio = html_entity_decode($profile_user['bio'] ?? '', ENT_QUOTES, 'UTF-8');
$display_remove_image = false;
$display_online_indicator = !empty($profile_user['show_online_indicator']);
$display_notifications = [];
foreach ($notification_fields as $field) {
    $display_notifications[$field] = !empty($profile_user[$field]);
}
$current_badge = null;
if ($is_premium && ($active_tab === 'premium' || ($_POST['action'] ?? null) === 'save_badge')) {
    try {
        $current_badge = get_user_custom_badge($current_user_id);
    } catch (Throwable $e) {
        error_log('profile_edit badge lookup: ' . $e->getMessage());
        $errors['form'] = 'Rozet ayarları yüklenemedi. Lütfen tekrar deneyin.';
    }
}
$display_badge_text = $current_badge['badge_text'] ?? '';
$display_badge_color = $current_badge['badge_color'] ?? '#2ecc71';
if (!isset($colors[$display_badge_color])) {
    $display_badge_color = '#2ecc71';
}
$preview_requested = false;
$settings_notice = '';
$is_post = ($_SERVER['REQUEST_METHOD'] === 'POST');
$action = null;
$action_tabs = [
    'save_profile' => 'profile', 'save_notifications' => 'notifications',
    'save_badge' => 'premium', 'regenerate_event_code' => 'premium',
    'save_online_indicator' => 'account',
];

// Only HTTP strings are valid text/checkbox values; never cast submitted arrays.
$read_text = static function ($field, $limit, $label) use (&$errors) {
    $value = $_POST[$field] ?? null;
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
        $errors[$field] = $label . ' geçerli bir metin olmalıdır.';
        return '';
    }
    if (mb_strlen($value, 'UTF-8') > $limit) {
        $errors[$field] = $label . ' ' . $limit . ' karakterden uzun olamaz.';
    }
    return $value;
};
$read_checkbox = static function ($field, $error_key) use (&$errors) {
    if (!array_key_exists($field, $_POST)) {
        return false;
    }
    if (!is_string($_POST[$field]) || !in_array($_POST[$field], ['1', 'on'], true)) {
        $errors[$error_key] = 'Geçersiz seçim. Lütfen seçenekleri kontrol edin.';
        return false;
    }
    return true;
};

if ($is_post) {
    // Reject malformed/oversized bodies before passing a token to the verifier.
    if (!is_string($_POST['csrf_token'] ?? null) || $_POST['csrf_token'] === '') {
        $errors['form'] = 'Geçersiz veya eksik form. Sayfayı yenileyip tekrar deneyin.';
        http_response_code(403);
    } else {
        require_csrf();
    }
    $submitted_action = $_POST['action'] ?? null;
    if (!is_string($submitted_action) || !isset($action_tabs[$submitted_action])) {
        $errors['form'] = 'Geçersiz işlem. Sayfayı yenileyip tekrar deneyin.';
        http_response_code(400);
    } elseif ($action_tabs[$submitted_action] === 'premium' && !$is_premium) {
        $errors['form'] = 'Bu işlem için Premium üyelik gereklidir.';
        http_response_code(403);
    } else {
        $action = $submitted_action;
        $active_tab = $action_tabs[$action];
    }
    if (array_key_exists('preview_badge', $_POST)) {
        if ($action !== 'save_badge' || $_POST['preview_badge'] !== '1') {
            $errors['form'] = 'Geçersiz rozet önizleme isteği.';
            http_response_code(400);
        } else {
            $preview_requested = true;
            $settings_notice = 'Bu yalnızca bir önizlemedir; değişiklikler kaydedilmedi. Kaydetmek için Değişiklikleri Kaydet düğmesini kullanın.';
        }
    }
}
$tab_url = profile_settings_tab_url($active_tab);

$group_post_notifications_available = false;
if ($active_tab === 'notifications') {
    try {
        $game_preference = query(
            'SELECT notify_on_games FROM users WHERE id = ? AND deleted_at IS NULL',
            [$current_user_id]
        )->fetchColumn();
        if ($game_preference === false) {
            throw new RuntimeException('Game email preference not found');
        }
        $display_notifications['notify_on_games'] = (bool)$game_preference;
        $notification_fields[] = 'notify_on_games';
    } catch (Throwable $e) {
        error_log('profile_edit game preference: ' . $e->getMessage());
        $errors['form'] = 'Oyun bildirimi tercihi yüklenemedi. Lütfen daha sonra tekrar deneyin.';
    }
    try {
        $display_notifications['notify_on_group_post'] = (bool)query(
            'SELECT notify_on_group_post FROM users WHERE id = ? AND deleted_at IS NULL',
            [$current_user_id]
        )->fetchColumn();
        $notification_fields[] = 'notify_on_group_post';
        $group_post_notifications_available = true;
    } catch (\PDOException $e) {
        // Keep existing preferences usable while the new column is awaiting migration.
        if ($e->getCode() !== '42S22') {
            error_log('profile_edit group post preference: ' . $e->getMessage());
            $errors['form'] = $errors['form'] ?? 'Grup gönderisi bildirimi tercihi yüklenemedi.';
        }
    }
}

$upload = null;
$upload_selected = false;
$upload_extension = null;
if ($action === 'save_profile') {
    $display_bio = $read_text('bio', 500, 'Biyografi');
    $submitted_theme = array_key_exists('profile_theme', $_POST) ? $_POST['profile_theme'] : $display_profile_theme;
    if (!is_string($submitted_theme) || !isset($profile_themes[$submitted_theme])) {
        $errors['profile_theme'] = 'Listeden geçerli bir profil teması seçin.';
    } else {
        $display_profile_theme = $submitted_theme;
    }
    $display_remove_image = $read_checkbox('remove_profile_image', 'profile_image');
    if (array_key_exists('profile_image', $_FILES)) {
        $file = $_FILES['profile_image'];
        $upload_selected = true;
        if (!is_array($file) || !is_string($file['name'] ?? null)
            || !is_string($file['tmp_name'] ?? null) || !is_int($file['error'] ?? null)
            || !is_int($file['size'] ?? null) || !is_string($file['type'] ?? null)) {
            $errors['profile_image'] = 'Geçersiz avatar yükleme isteği.';
        } else {
            $upload_selected = $file['error'] !== UPLOAD_ERR_NO_FILE || $file['name'] !== '';
            // Removal takes precedence; no supplied file will be stored in that case.
            if (!$display_remove_image && $upload_selected) {
                $mime_by_extension = [
                    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
                    'webp' => 'image/webp', 'gif' => 'image/gif',
                ];
                $upload_extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                if ($file['error'] !== UPLOAD_ERR_OK) {
                    $errors['profile_image'] = 'Avatar yüklenemedi. En fazla 2 MB büyüklüğünde bir dosya seçin.';
                } elseif (!is_uploaded_file($file['tmp_name'])) {
                    $errors['profile_image'] = 'Geçersiz avatar yüklemesi.';
                } elseif ($file['size'] <= 0 || $file['size'] > 2 * 1024 * 1024
                    || ($actual_size = filesize($file['tmp_name'])) === false
                    || $actual_size !== $file['size']) {
                    $errors['profile_image'] = 'Avatar boyutu geçersiz veya 2 MB değerini aşıyor.';
                } else {
                    try {
                        $image_info = @getimagesize($file['tmp_name']);
                        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
                        if (!isset($mime_by_extension[$upload_extension])
                            || $mime !== $mime_by_extension[$upload_extension]
                            || !$image_info || ($image_info['mime'] ?? '') !== $mime
                            || $image_info[0] <= 0 || $image_info[1] <= 0) {
                            $errors['profile_image'] = 'Dosya içeriği ve uzantısı eşleşen geçerli bir JPG, PNG, WEBP veya GIF seçin.';
                        } else {
                            $upload = $file;
                        }
                    } catch (Throwable $e) {
                        error_log('profile_edit upload validation: ' . $e->getMessage());
                        $errors['profile_image'] = 'Avatar doğrulanamadı. Lütfen tekrar deneyin.';
                    }
                }
            }
        }
    }
} elseif ($action === 'save_notifications') {
    foreach ($notification_fields as $field) {
        $display_notifications[$field] = $read_checkbox($field, 'notifications');
    }
} elseif ($action === 'save_online_indicator') {
    $display_online_indicator = $read_checkbox('show_online_indicator', 'show_online_indicator');
} elseif ($action === 'save_badge') {
    $display_badge_text = $read_text('custom_badge', 20, 'Rozet metni');
    $submitted_color = $_POST['badge_color'] ?? null;
    if (!is_string($submitted_color) || !isset($colors[$submitted_color])) {
        $errors['badge_color'] = 'Listeden geçerli bir rozet rengi seçin.';
    } else {
        $display_badge_color = $submitted_color;
    }
    if ($preview_requested && trim($display_badge_text) === '' && !isset($errors['custom_badge'])) {
        $errors['custom_badge'] = 'Önizleme için rozet metni gerekli.';
    }
}

// No temporary/system directory or symlink escaping the public root is acceptable.
$public_root = realpath(__DIR__);
$managed_avatar_dirs = [
    'uploads/avatars/' . (int)$current_user_id,
    'uploads/avatars',
    'tmp/avatars/' . (int)$current_user_id,
    'tmp/avatars',
    'assets/uploads/avatars/' . (int)$current_user_id,
];
$is_managed_avatar_dir = static function ($dir) use ($public_root, $managed_avatar_dirs) {
    if (!$public_root || !is_string($dir)) {
        return false;
    }
    foreach ($managed_avatar_dirs as $relative) {
        if ($dir === $public_root . '/' . $relative) {
            return true;
        }
    }
    return false;
};
$delete_managed_avatar = static function ($stored_path) use ($public_root, $current_user_id, $is_managed_avatar_dir) {
    if (!$public_root || !is_string($stored_path) || $stored_path === '' || strpos($stored_path, "\0") !== false) {
        return;
    }
    // Support historical public_html/includes/../uploads paths, but only delete
    // canonical local files in the managed directories with this user's prefix.
    $relative = ltrim(str_replace('\\', '/', $stored_path), '/');
    if (strpos($relative, 'public_html/') === 0) {
        $relative = substr($relative, strlen('public_html/'));
    }
    $candidate = $public_root . '/' . $relative;
    $path = realpath($candidate);
    if (!$path || is_link($candidate) || !is_file($path)
        || !$is_managed_avatar_dir(dirname($path))
        || strpos(basename($path), 'u_' . (int)$current_user_id . '_') !== 0) {
        return;
    }
    if (!@unlink($path)) {
        error_log('profile_edit avatar cleanup failed for user ' . (int)$current_user_id);
    }
};

if ($action !== null && !$preview_requested && !$errors) {
    $settings_db = null;
    $transaction_started = false;
    $new_image = null;
    $old_image = null;
    $committed = false;
    try {
        // Stage the file only after every field has passed validation.
        if ($upload !== null) {
            $upload_dir = ensure_user_avatar_dir($current_user_id);
            $upload_dir = $upload_dir === false ? false : realpath($upload_dir);
            if (!$is_managed_avatar_dir($upload_dir)) {
                throw new RuntimeException('Avatar helper returned an unavailable or unmanaged directory');
            }
            $filename = 'u_' . (int)$current_user_id . '_' . bin2hex(random_bytes(16)) . '.' . $upload_extension;
            $destination = $upload_dir . '/' . $filename;
            $new_image = substr($destination, strlen($public_root) + 1);
            if (!@move_uploaded_file($upload['tmp_name'], $destination)) {
                throw new RuntimeException('Avatar staging failed');
            }
        }
        $settings_db = db_connect();
        $settings_db->beginTransaction();
        $transaction_started = true;
        // Lock BEFORE reading the old path. Concurrent saves must not reuse a
        // stale path or delete an avatar that a different save just installed.
        $locked_user = query('SELECT profile_image FROM users WHERE id = ? AND deleted_at IS NULL FOR UPDATE', [$current_user_id])->fetch(PDO::FETCH_ASSOC);
        if (!$locked_user) {
            throw new RuntimeException('Settings user no longer available');
        }
        if ($action === 'save_profile') {
            $old_image = $locked_user['profile_image'];
            $stored_image = $display_remove_image ? null : ($new_image ?? $old_image);
            query('UPDATE users SET bio = ?, profile_image = ?, profile_theme = ? WHERE id = ?', [trim($display_bio), $stored_image, $display_profile_theme, $current_user_id]);
            $success_message = 'Profiliniz güncellendi.';
        } elseif ($action === 'save_notifications') {
            $values = [];
            foreach ($notification_fields as $field) {
                $values[] = (int)$display_notifications[$field];
            }
            $values[] = $current_user_id;
            $assignments = implode(' = ?, ', $notification_fields) . ' = ?';
            query('UPDATE users SET ' . $assignments . ' WHERE id = ?', $values);
            $success_message = 'Bildirim tercihleriniz güncellendi.';
        } elseif ($action === 'save_online_indicator') {
            query('UPDATE users SET show_online_indicator = ? WHERE id = ?', [(int)$display_online_indicator, $current_user_id]);
            $success_message = 'Çevrimiçi göstergesi tercihiniz güncellendi.';
        } elseif ($action === 'save_badge') {
            query('DELETE FROM user_custom_badges WHERE user_id = ?', [$current_user_id]);
            if (trim($display_badge_text) !== '') {
                query("INSERT INTO user_custom_badges (user_id, badge_text, badge_color, status) VALUES (?, ?, ?, 'approved')", [$current_user_id, trim($display_badge_text), $display_badge_color]);
            }
            $success_message = 'Rozet ayarlarınız güncellendi.';
        } else {
            // The module helper checks the existing column with SHOW COLUMNS;
            // it performs no schema DDL. Never call get_or_create_event_code here.
            $new_code = regenerate_event_code($current_user_id);
            if (!is_string($new_code) || $new_code === '') {
                throw new RuntimeException('Event code regeneration unavailable');
            }
            $success_message = 'Etkinlik kodunuz yenilendi.';
        }
        $settings_db->commit();
        $transaction_started = false;
        $committed = true;
    } catch (Throwable $e) {
        error_log('profile_edit ' . $action . ': ' . $e->getMessage());
        if ($transaction_started && $settings_db->inTransaction()) {
            try {
                $settings_db->rollBack();
            } catch (Throwable $rollback_error) {
                error_log('profile_edit rollback: ' . $rollback_error->getMessage());
            }
        }
        if ($new_image !== null) {
            $delete_managed_avatar($new_image);
        }
        $errors['form'] = 'Değişiklikler kaydedilemedi. Lütfen tekrar deneyin.';
    }
    if ($committed) {
        if ($action === 'save_profile' && ($display_remove_image || $new_image !== null) && $old_image !== $new_image) {
            $delete_managed_avatar($old_image);
        }
        $_SESSION['flash'] = $success_message;
        header('Location: ' . $tab_url_with_session($active_tab), true, 303);
        exit;
    }
}
if ($action === 'save_profile' && $errors && $upload_selected && !$display_remove_image) {
    $errors['profile_image'] = ($errors['profile_image'] ?? 'Avatar kaydedilmedi.') . ' Lütfen dosyayı yeniden seçin.';
}

$event_code = '';
if ($is_premium && $active_tab === 'premium') {
    try {
        if (query("SHOW COLUMNS FROM users LIKE 'event_code'")->fetch()) {
            $event_row = query('SELECT event_code FROM users WHERE id = ? LIMIT 1', [$current_user_id])->fetch(PDO::FETCH_ASSOC);
            $event_code = (string)($event_row['event_code'] ?? '');
        }
    } catch (Throwable $e) {
        error_log('profile_edit event code lookup: ' . $e->getMessage());
        $errors['form'] = $errors['form'] ?? 'Etkinlik kodu yüklenemedi. Lütfen tekrar deneyin.';
    }
}
$display_notify_email = $display_notifications['notify_by_email'];
$display_notify_mention = $display_notifications['notify_on_mention'];
$display_notify_reply = $display_notifications['notify_on_reply'];
$display_notify_report = $display_notifications['notify_on_report'];
$display_notify_system = $display_notifications['notify_on_system'];
if ($active_tab === 'account') {
    header('Cache-Control: private, no-store');
    $account_email = trim((string)($profile_user['email'] ?? ''));
}
$META_TITLE = $tabs[$active_tab] . ' - Profili Düzenle';

require_once __DIR__ . '/includes/header.php';
?>
<div class="main-container single-column">
    <main class="content-area form-centered profile-settings-container">

        <div class="profile-settings">
            <div class="settings-page-header">
                <a href="<?= profile_url($profile_user['username']) ?>" class="back-link">← Profilime Dön</a>
                <div class="settings-header-copy">
                    <h1 class="section-title">Profili Düzenle</h1>
                    <p class="settings-subtitle">Profil, bildirimler ve güvenlik ayarlarını tek ekranda yönetin.</p>
                </div>
            </div>

            <nav class="settings-tabs" aria-label="Profil ayarları sekmeleri">
                <?php foreach ($tabs as $tab_key => $tab_label): ?>
                    <a href="<?= htmlspecialchars(profile_settings_tab_url($tab_key), ENT_QUOTES, 'UTF-8') ?>"
                       class="settings-tab <?= $active_tab === $tab_key ? 'active' : '' ?>"
                       aria-current="<?= $active_tab === $tab_key ? 'page' : 'false' ?>">
                        <?= htmlspecialchars($tab_label, ENT_QUOTES, 'UTF-8') ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php if ($active_tab !== 'account'): ?>
                <p class="settings-save-reminder">Her sekme ayrı kaydedilir. Sekme değiştirmeden veya sayfadan ayrılmadan önce değişikliklerinizi kaydedin. Vazgeç, bu sekmedeki kayıtlı değerleri geri yükler.</p>
            <?php endif; ?>

            <?php if (!empty($settings_notice)): ?>
                <div class="profile-settings-note" role="status"><?= htmlspecialchars($settings_notice, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <?php if (!empty($errors)): ?>
                <div class="profile-settings-errors" id="settings-errors" role="alert" tabindex="-1">
                    <strong>Kontrol edilmesi gereken alanlar var.</strong>
                    <ul class="errors">
                        <?php foreach ($errors as $error_key => $e): ?>
                            <?php $error_targets = ['bio' => 'profile_bio', 'profile_theme' => 'profile_theme', 'profile_image' => 'profile_image', 'custom_badge' => 'custom_badge', 'badge_color' => 'badge-colors', 'notifications' => 'notifications', 'show_online_indicator' => 'show_online_indicator']; ?>
                            <li><a href="#<?= $error_targets[$error_key] ?? 'settings-errors' ?>"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($active_tab === 'profile'): ?>
                <form method="POST" enctype="multipart/form-data" action="<?= htmlspecialchars($tab_url, ENT_QUOTES, 'UTF-8') ?>" class="profile-settings-form">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                    <input type="hidden" name="action" value="save_profile">

                    <section class="settings-card">
                        <h2 class="settings-card-title">Profil Teması</h2>
                        <div class="form-row">
                            <label class="form-label" for="profile_theme">Görünüm</label>
                            <select id="profile_theme" name="profile_theme" class="form-control input-full" aria-describedby="profile-theme-hint<?= isset($errors['profile_theme']) ? ' profile-theme-error' : '' ?>" aria-invalid="<?= isset($errors['profile_theme']) ? 'true' : 'false' ?>">
                                <?php foreach ($profile_themes as $theme_id => $theme_label): ?>
                                    <option value="<?= htmlspecialchars($theme_id, ENT_QUOTES, 'UTF-8') ?>" <?= $display_profile_theme === $theme_id ? 'selected' : '' ?>><?= htmlspecialchars($theme_label, ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p id="profile-theme-hint" class="hint muted small mt-8">Seçtiğiniz tema ana sayfanızın ve üst menünüzün görünümünü de değiştirir. Profiliniz ziyaretçilere bu temayla gösterilir; diğer profiller kendi temalarını korur. Gönderileriniz ve fotoğraflarınız değişmez. Temayı uygulamak için değişiklikleri kaydedin.</p>
                            <?php if (isset($errors['profile_theme'])): ?>
                                <p id="profile-theme-error" class="field-error"><?= htmlspecialchars($errors['profile_theme'], ENT_QUOTES, 'UTF-8') ?></p>
                            <?php endif; ?>
                        </div>
                    </section>

                    <section class="settings-card">
                        <h2 class="settings-card-title">🖼️ Profil Fotoğrafı</h2>
                        <div class="form-row">
                            <label class="form-label" for="profile_image">Avatar yükle</label>
                            <div class="avatar-upload-box">
                                <?= render_user_avatar($profile_user, 40, 'profile-avatar profile-upload-preview', false) ?>
                                <input type="file" id="profile_image" name="profile_image" accept="image/png,image/jpeg,image/webp,image/gif" class="form-control" aria-describedby="avatar-hint<?= isset($errors['profile_image']) ? ' avatar-error' : '' ?>" aria-invalid="<?= isset($errors['profile_image']) ? 'true' : 'false' ?>">
                            </div>
                            <?php if (!empty($profile_user['profile_image'])): ?>
                                <label class="checkbox-row mt-10">
                                    <input type="checkbox" name="remove_profile_image" <?= !empty($display_remove_image) ? 'checked' : '' ?>>
                                    <span>Mevcut avatarı kaldır</span>
                                </label>
                            <?php endif; ?>
                            <p id="avatar-hint" class="hint muted small mt-8">PNG, JPG, WEBP veya GIF. Maksimum 2 MB. Kaldırma seçiliyse yeni dosya yüklenmez.</p>
                            <?php if (isset($errors['profile_image'])): ?>
                                <p id="avatar-error" class="field-error"><?= htmlspecialchars($errors['profile_image'], ENT_QUOTES, 'UTF-8') ?></p>
                            <?php endif; ?>
                        </div>
                    </section>

                    <section class="settings-card">
                        <h2 class="settings-card-title">👤 Biyografi</h2>
                        <div class="form-row">
                            <label class="form-label" for="profile_bio">Kendinizi kısaca tanıtın <span class="muted">(maks. 500 karakter)</span></label>
                            <textarea id="profile_bio" name="bio" class="textarea-large" rows="5" maxlength="500" placeholder="Kendinizi tanıtın..." <?= isset($errors['bio']) ? 'aria-describedby="bio-error"' : '' ?> aria-invalid="<?= isset($errors['bio']) ? 'true' : 'false' ?>"><?= htmlspecialchars($display_bio, ENT_QUOTES, 'UTF-8') ?></textarea>
                            <?php if (isset($errors['bio'])): ?>
                                <p id="bio-error" class="field-error"><?= htmlspecialchars($errors['bio'], ENT_QUOTES, 'UTF-8') ?></p>
                            <?php endif; ?>
                        </div>
                    </section>

                    <div class="profile-settings-action-row">
                        <button type="submit" class="profile-settings-primary">Değişiklikleri Kaydet</button>
                        <a href="<?= htmlspecialchars($tab_url, ENT_QUOTES, 'UTF-8') ?>" class="profile-settings-secondary">Vazgeç</a>
                    </div>
                </form>
            <?php elseif ($active_tab === 'notifications'): ?>
                <form method="POST" action="<?= htmlspecialchars($tab_url, ENT_QUOTES, 'UTF-8') ?>" class="profile-settings-form">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                    <input type="hidden" name="action" value="save_notifications">

                    <section class="settings-card">
                        <h2 class="settings-card-title">📧 E-posta Bildirimleri</h2>
                        <p id="notifications-hint" class="settings-subtitle">Genel e-posta tercihi aşağıdaki bildirimler için geçerlidir. Oyun e-postaları ayrı olarak yönetilir.</p>
                        <div class="checkbox-list" id="notifications" role="group" aria-label="E-posta tercihleri" tabindex="-1" aria-describedby="notifications-hint<?= isset($errors['notifications']) ? ' notifications-error' : '' ?>">
                            <label class="checkbox-row">
                                <input type="checkbox" name="notify_by_email" value="1" <?= !empty($display_notify_email) ? 'checked' : '' ?>>
                                <span>Oyun dışındaki bildirimleri e-posta ile al</span>
                            </label>
                            <div class="checkbox-sublist">
                                <label class="checkbox-row">
                                    <input type="checkbox" name="notify_on_mention" value="1" <?= !empty($display_notify_mention) ? 'checked' : '' ?>>
                                    <span>Bahsedildiğimde</span>
                                </label>
                                <label class="checkbox-row">
                                    <input type="checkbox" name="notify_on_reply" value="1" <?= !empty($display_notify_reply) ? 'checked' : '' ?>>
                                    <span>Gönderilerime yanıt geldiğinde</span>
                                </label>
                                <label class="checkbox-row">
                                    <input type="checkbox" name="notify_on_report" value="1" <?= !empty($display_notify_report) ? 'checked' : '' ?>>
                                    <span>Gönderilerim rapor edildiğinde</span>
                                </label>
                                <label class="checkbox-row">
                                    <input type="checkbox" name="notify_on_system" value="1" <?= !empty($display_notify_system) ? 'checked' : '' ?>>
                                    <span>Sistem mesajları (ban / aktivasyon)</span>
                                </label>
                                <?php if ($group_post_notifications_available): ?>
                                    <label class="checkbox-row">
                                        <input type="checkbox" name="notify_on_group_post" value="1" <?= $display_notifications['notify_on_group_post'] ? 'checked' : '' ?>>
                                        <span>Üyesi olduğum gruplarda yeni gönderi paylaşıldığında</span>
                                    </label>
                                <?php else: ?>
                                    <p class="muted">Grup gönderisi bildirimleri şu anda kullanılamıyor.</p>
                                <?php endif; ?>
                            </div>
                            <?php if (array_key_exists('notify_on_games', $display_notifications)): ?>
                                <label class="checkbox-row">
                                    <input type="checkbox" name="notify_on_games" value="1" aria-describedby="game-notifications-hint" <?= $display_notifications['notify_on_games'] ? 'checked' : '' ?>>
                                    <span>Taş, kâğıt, makas daveti veya oyunuma yanıt geldiğinde e-posta al</span>
                                </label>
                                <p id="game-notifications-hint" class="settings-subtitle">Oyun e-postaları varsayılan olarak açıktır ve genel e-posta tercihinden bağımsızdır. İstemiyorsan bu seçeneği kapatıp kaydet.</p>
                            <?php endif; ?>
                        </div>
                        <?php if (isset($errors['notifications'])): ?>
                            <p id="notifications-error" class="field-error"><?= htmlspecialchars($errors['notifications'], ENT_QUOTES, 'UTF-8') ?></p>
                        <?php endif; ?>
                    </section>

                    <div class="profile-settings-action-row">
                        <button type="submit" class="profile-settings-primary">Değişiklikleri Kaydet</button>
                        <a href="<?= htmlspecialchars($tab_url, ENT_QUOTES, 'UTF-8') ?>" class="profile-settings-secondary">Vazgeç</a>
                    </div>
                </form>
            <?php elseif ($active_tab === 'premium'): ?>
                <?php if ($is_premium): ?>
                    <form method="POST" action="<?= htmlspecialchars($tab_url, ENT_QUOTES, 'UTF-8') ?>" class="profile-settings-form">
                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                        <input type="hidden" name="action" value="save_badge">

                        <section class="settings-card premium-card">
                            <h2 class="settings-card-title">⭐ Özel Rozet</h2>
                            <div class="form-row">
                                <label class="form-label" for="custom_badge">Rozet Metni <span class="muted">(maks. 20 karakter)</span></label>
                                <input id="custom_badge" type="text" name="custom_badge" maxlength="20" value="<?= htmlspecialchars($display_badge_text, ENT_QUOTES, 'UTF-8') ?>" placeholder="Örn: Kod Sihirbazı" class="form-control input-full" aria-describedby="badge-hint<?= isset($errors['custom_badge']) ? ' badge-error' : '' ?>" aria-invalid="<?= isset($errors['custom_badge']) ? 'true' : 'false' ?>">
                                <p id="badge-hint" class="hint muted small">Rozetinizi kaldırmak için metni boş bırakıp kaydedin. Önizleme değişiklikleri kaydetmez.</p>
                                <?php if (isset($errors['custom_badge'])): ?>
                                    <p id="badge-error" class="field-error"><?= htmlspecialchars($errors['custom_badge'], ENT_QUOTES, 'UTF-8') ?></p>
                                <?php endif; ?>
                            </div>

                            <fieldset id="badge-colors" class="form-row settings-color-field" tabindex="-1" <?= isset($errors['badge_color']) ? 'aria-describedby="badge-color-error"' : '' ?>>
                                <legend class="form-label">Rozet Rengi</legend>
                                <div class="color-grid">
                                    <?php foreach ($colors as $value => $label): ?>
                                        <?php $hex = ltrim($value, '#'); ?>
                                        <?php $is_selected = ($display_badge_color === $value); ?>
                                        <label class="color-option color-<?= $hex ?>">
                                            <input type="radio" name="badge_color" value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>" <?= $is_selected ? 'checked' : '' ?> class="radio-small" aria-invalid="<?= isset($errors['badge_color']) ? 'true' : 'false' ?>">
                                            <span class="swatch" aria-hidden="true"></span>
                                            <span class="swatch-label"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <?php if (isset($errors['badge_color'])): ?>
                                    <p id="badge-color-error" class="field-error"><?= htmlspecialchars($errors['badge_color'], ENT_QUOTES, 'UTF-8') ?></p>
                                <?php endif; ?>
                            </fieldset>

                            <?php if ($display_badge_text !== ''): ?>
                                <div class="badge-preview-row">
                                    <span class="badge-preview-label">Önizleme:</span>
                                    <span class="badge-pill color-<?= ltrim($display_badge_color, '#') ?>"><?= htmlspecialchars($display_badge_text, ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                            <?php endif; ?>
                        </section>

                        <div class="profile-settings-action-row">
                            <button type="submit" class="profile-settings-primary">Değişiklikleri Kaydet</button>
                            <button type="submit" name="preview_badge" value="1" class="profile-settings-ghost">Önizleme</button>
                            <a href="<?= htmlspecialchars($tab_url, ENT_QUOTES, 'UTF-8') ?>" class="profile-settings-secondary">Vazgeç</a>
                        </div>
                    </form>

                    <form method="POST" action="<?= htmlspecialchars($tab_url, ENT_QUOTES, 'UTF-8') ?>" class="profile-settings-form premium-code-form">
                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                        <input type="hidden" name="action" value="regenerate_event_code">
                        <section class="settings-card">
                            <h2 class="settings-card-title">🎟️ Etkinlik Kodu</h2>
                            <div class="event-code-row">
                                <?php if ($event_code !== ''): ?>
                                    <code class="event-code-display"><?= htmlspecialchars($event_code, ENT_QUOTES, 'UTF-8') ?></code>
                                <?php else: ?>
                                    <span class="muted">Henüz bir etkinlik kodunuz yok.</span>
                                <?php endif; ?>
                                <button type="submit" class="profile-settings-secondary"><?= $event_code !== '' ? 'Kodu Yenile' : 'Kod Oluştur' ?></button>
                            </div>
                            <p class="hint muted small mt-8">Bu kodu etkinliklerde kullanıcı adınızla birlikte temsil edebilirsiniz. İsterseniz yenileyebilirsiniz.</p>
                            <p class="settings-save-reminder">Bu işlem sayfayı yeniler. Önce yukarıdaki rozet değişikliklerinizi kaydedin.</p>
                        </section>
                    </form>
                <?php else: ?>
                    <section class="settings-card empty-state-card">
                        <h2 class="settings-card-title">⭐ Premium</h2>
                        <p class="muted">Bu bölümün kullanımı için Premium üyelik gerekir.</p>
                    </section>
                <?php endif; ?>
            <?php elseif ($active_tab === 'account'): ?>
                <section class="settings-card">
                    <h2 class="settings-card-title">📧 E-posta Adresi</h2>
                    <p><?= $account_email !== '' ? htmlspecialchars($account_email, ENT_QUOTES, 'UTF-8') : 'Hesabınıza kayıtlı e-posta adresi yok.' ?></p>
                </section>

                <form method="POST" action="<?= htmlspecialchars($tab_url, ENT_QUOTES, 'UTF-8') ?>" class="profile-settings-form">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                    <input type="hidden" name="action" value="save_online_indicator">
                    <section class="settings-card mt-20">
                        <h2 class="settings-card-title">Çevrimiçi Göstergesi</h2>
                        <label for="show_online_indicator" class="checkbox-row">
                            <input type="checkbox" id="show_online_indicator" name="show_online_indicator" value="1"
                                   aria-describedby="online-indicator-help" <?= $display_online_indicator ? 'checked' : '' ?>>
                            <span>Avatarımda yeşil noktayı göster</span>
                        </label>
                        <p id="online-indicator-help" class="muted">Bu seçenek yalnızca avatarınızdaki yeşil noktayı kontrol eder. Diğer çevrimiçi durum bilgileri değişmez.</p>
                        <button type="submit" class="profile-settings-primary">Değişiklikleri Kaydet</button>
                    </section>
                </form>

                <section class="settings-card mt-20">
                    <h2 class="settings-card-title">🔒 Güvenlik</h2>
                    <p class="muted">Şifrenizi değiştirmek için aşağıdaki butona tıklayın.</p>
                    <a href="<?= BASE_PATH ?>/profil/sifre-degistir" class="profile-settings-secondary inline-link">Şifreyi Değiştir</a>
                </section>

                <section class="settings-card mt-20">
                    <h2 class="settings-card-title">📦 Veri İndir</h2>
                    <p class="muted">Hesabınıza ait profil bilgileriniz, gönderileriniz ve ayarlarınız dahil tüm verilerinizi indirin. Bu işlem hesabınızı silmez.</p>
                    <a href="<?= BASE_PATH ?>/download_user_data.php" class="profile-settings-primary inline-link">Verilerimi İndir</a>
                    <?php if (!empty($_SESSION['user_data_exported_at'])): ?>
                        <p class="hint muted small mt-8">Son dışa aktarım: <?= htmlspecialchars($_SESSION['user_data_exported_at'], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                </section>

                <?php if (defined('SMS_MODULE_ENABLED') && SMS_MODULE_ENABLED): ?>
                    <section class="settings-card mt-20">
                        <h2 class="settings-card-title">📱 SMS ile Gönderi Paylaşma</h2>
                        <?php if (!empty($profile_user['phone_verified'])): ?>
                            <p class="muted">✓ <strong>Telefon Doğrulandı:</strong> <?= htmlspecialchars($profile_user['phone_number'], ENT_QUOTES, 'UTF-8') ?></p>
                            <p class="hint muted small">Artık <strong><?= htmlspecialchars(defined('SMS_NUMBER') && SMS_NUMBER ? SMS_NUMBER : 'belirtilen numaraya', ENT_QUOTES, 'UTF-8') ?></strong> SMS göndererek paylaşım yapabilirsiniz.</p>
                        <?php else: ?>
                            <p class="muted">SMS ile gönderi paylaşmak için telefon numaranızı doğrulayın.</p>
                            <a href="<?= BASE_PATH ?>/modules/sms/verify_phone.php" class="profile-settings-primary inline-link">Telefon Numaranızı Doğrulayın</a>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>

                <section class="settings-card danger-card mt-20">
                    <h2 class="settings-card-title">⚠️ Tehlikeli Bölge</h2>
                    <div class="danger-section">
                        <h3 class="danger-heading">Hesabı Devre Dışı Bırak</h3>
                        <p class="muted">Hesabınız geçici olarak devre dışı bırakılır ve oturumunuz kapatılır.</p>
                        <form method="POST" action="<?= BASE_PATH ?>/api/disable_account.php">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                            <button type="submit" class="profile-settings-danger">Hesabı Devre Dışı Bırak</button>
                        </form>
                    </div>

                    <hr class="danger-divider">

                    <div>
                        <h3 class="danger-heading">Hesabı Kalıcı Olarak Sil</h3>
                        <p class="muted"><strong>Dikkat:</strong> Bu işlem geri alınamaz! Hesabınız ve tüm verileriniz kalıcı olarak silinecektir.</p>
                        <a href="<?= BASE_PATH ?>/delete_account_confirm.php" class="profile-settings-danger inline-link">Hesabı Kalıcı Olarak Sil</a>
                    </div>
                </section>
            <?php endif; ?>
        </div>

    </main>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>