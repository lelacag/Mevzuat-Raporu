<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/logo_decorations.php';
require_once __DIR__ . '/../modules/announcement_images.php';

$current_user_id = get_current_user_id();
if (!$current_user_id) {
    header('Location: ' . BASE_PATH . '/giris');
    exit;
}
if (!is_admin()) {
    http_response_code(403);
    exit('Yetkiniz yok.');
}
$current_user = get_user($current_user_id);
$icons = logo_decoration_icons();
$error = '';
$edit = null;
$selected_icon = '';
$edit_id = isset($_GET['edit']) ? (int)$_GET['edit'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Geçersiz istek (CSRF).');
    }
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    $existing = $id > 0 ? query('SELECT * FROM logo_decorations WHERE id = ?', [$id])->fetch() : false;
    if ($id > 0 && !$existing) {
        $error = 'Logo süsü bulunamadı.';
    } elseif ($action === 'delete' && $existing) {
        query('DELETE FROM logo_decorations WHERE id = ?', [$id]);
        $_SESSION['logo_decoration_success'] = 'Logo süsü silindi.';
    } elseif ($action === 'toggle' && $existing) {
        query('UPDATE logo_decorations SET is_enabled = 1 - is_enabled WHERE id = ?', [$id]);
        $_SESSION['logo_decoration_success'] = 'Logo süsünün durumu güncellendi.';
    } elseif ($action === 'save') {
        $title = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
        $link_url = is_string($_POST['link_url'] ?? null) ? trim($_POST['link_url']) : '';
        $start = is_string($_POST['start_date'] ?? null) ? $_POST['start_date'] : '';
        $end = is_string($_POST['end_date'] ?? null) ? $_POST['end_date'] : '';
        $icon = is_string($_POST['icon'] ?? null) ? $_POST['icon'] : '';
        $size_input = $_POST['size_px'] ?? ($existing['size_px'] ?? 24);
        $size = logo_decoration_size($size_input);
        $selected_icon = $icon;
        $enabled = isset($_POST['is_enabled']) ? 1 : 0;
        $edit = ['id' => $id, 'title' => $title, 'link_url' => $link_url, 'size_px' => is_string($size_input) || is_int($size_input) ? $size_input : '', 'start_date' => $start, 'end_date' => $end, 'is_enabled' => $enabled, 'image_path' => $existing['image_path'] ?? ''];
        $upload = $_FILES['image'] ?? null;
        $has_upload = is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if ($title === '' || mb_strlen($title) > 100) {
            $error = 'Ad 1 ile 100 karakter arasında olmalıdır.';
        } elseif ($link_url !== '' && !logo_decoration_valid_url($link_url)) {
            $error = 'Geçerli bir HTTP veya HTTPS bağlantısı girin (en fazla 2048 karakter).';
        } elseif ($size === null) {
            $error = 'Görsel boyutu 16 ile 64 piksel arasında bir tam sayı olmalıdır.';
        } elseif (($start !== '' && !logo_decoration_valid_date($start)) || ($end !== '' && !logo_decoration_valid_date($end)) || ($start !== '' && $end !== '' && $start > $end)) {
            $error = 'Geçerli bir tarih aralığı girin; bitiş tarihi başlangıçtan önce olamaz.';
        } elseif ($icon !== '' && !isset($icons[$icon])) {
            $error = 'Geçerli bir simge seçin.';
        } elseif (!$has_upload && $icon === '' && !$existing) {
            $error = 'Bir simge veya görsel seçin.';
        } else {
            $image_path = $icon !== '' ? $icon : ($existing['image_path'] ?? '');
            if ($has_upload) {
                $result = store_announcement_uploaded_images([$upload]);
                if ($result['errors']) {
                    $error = implode(' ', $result['errors']);
                } else {
                    $image_path = '/announcement.php?serve=image&name=' . rawurlencode($result['filenames'][0]);
                }
            }
            if ($error === '') {
                $values = [$title, $image_path, $link_url ?: null, $size, $start ?: null, $end ?: null, $enabled];
                if ($existing) {
                    $values[] = $id;
                    query('UPDATE logo_decorations SET title = ?, image_path = ?, link_url = ?, size_px = ?, start_date = ?, end_date = ?, is_enabled = ? WHERE id = ?', $values);
                } else {
                    query('INSERT INTO logo_decorations (title, image_path, link_url, size_px, start_date, end_date, is_enabled) VALUES (?, ?, ?, ?, ?, ?, ?)', $values);
                }
                $_SESSION['logo_decoration_success'] = 'Logo süsü kaydedildi.';
            }
        }
    } else {
        $error = 'Geçersiz işlem.';
    }
    if ($error === '') {
        header('Location: ' . BASE_PATH . '/admin/logo_decorations.php');
        exit;
    }
} elseif ($edit_id > 0) {
    $edit = query('SELECT * FROM logo_decorations WHERE id = ?', [$edit_id])->fetch() ?: null;
    if (!$edit) {
        $error = 'Logo süsü bulunamadı.';
    }
}

$decorations = query('SELECT * FROM logo_decorations ORDER BY id DESC')->fetchAll();
$success = $_SESSION['logo_decoration_success'] ?? '';
unset($_SESSION['logo_decoration_success']);
$escape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
include __DIR__ . '/_header.php';
require __DIR__ . '/_nav.php';
?>
<div class="admin-page logo-decoration-admin">
    <h1 class="page-title">Logo Süsleri</h1>
    <p>Özel günlerde site adının yanında bir görsel gösterin. Tarihler <?= $escape(date_default_timezone_get()) ?> saatine göredir ve belirtilen günler dahildir. Tarihleri boş bırakmak süsü manuel olarak yönetmenizi sağlar. Birden fazla süs uygunsa en son eklenen gösterilir.</p>
    <?php if ($error !== ''): ?><div class="flash flash-error" role="alert"><?= $escape($error) ?></div><?php endif; ?>
    <?php if ($success !== ''): ?><div class="flash flash-success" role="status"><?= $escape($success) ?></div><?php endif; ?>
    <h2><?= !empty($edit['id']) ? 'Süsü Düzenle' : 'Yeni Süs' ?></h2>
    <form method="post" enctype="multipart/form-data" class="logo-decoration-form">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
        <label for="decoration-title">Ad / görsel açıklaması</label>
        <input id="decoration-title" name="title" type="text" maxlength="100" required value="<?= $escape($edit['title'] ?? '') ?>">
        <label for="decoration-link">Bağlantı (isteğe bağlı)</label>
        <input id="decoration-link" name="link_url" type="url" maxlength="2048" placeholder="https://" value="<?= $escape($edit['link_url'] ?? '') ?>">
        <small>Bağlantı girilirse görsele tıklanabilir. Dış bağlantılar için onay sayfası gösterilir.</small>
        <label for="decoration-icon">Mevcut simge</label>
        <select id="decoration-icon" name="icon">
            <option value=""><?= $edit && !empty($edit['image_path']) ? 'Mevcut görseli koru' : 'Simge seçin' ?></option>
            <?php foreach ($icons as $path => $name): ?>
                <option value="<?= $escape($path) ?>" <?= $selected_icon === $path ? 'selected' : '' ?>><?= $escape($name) ?></option>
            <?php endforeach; ?>
        </select>
        <label for="decoration-image">Veya görsel yükleyin</label>
        <input id="decoration-image" name="image" type="file" accept="image/jpeg,image/png,image/gif,image/webp">
        <small>JPEG, PNG, GIF veya WebP; en fazla 5 MB. Yüklenen görsel seçili simgenin yerine kullanılır.</small>
        <label for="decoration-size">Görsel boyutu (piksel)</label>
        <input id="decoration-size" name="size_px" type="number" min="16" max="64" step="1" required value="<?= $escape($edit['size_px'] ?? 24) ?>">
        <small>16–64 piksel; varsayılan 24 piksel.</small>
        <?php if (!empty($edit['image_path'])): ?>
            <div>Mevcut: <img class="logo-decoration-preview" src="<?= $escape(BASE_PATH . $edit['image_path']) ?>" alt="<?= $escape($edit['title']) ?>"></div>
        <?php endif; ?>
        <label for="decoration-start">Başlangıç tarihi (isteğe bağlı)</label>
        <input id="decoration-start" name="start_date" type="date" value="<?= $escape($edit['start_date'] ?? '') ?>">
        <label for="decoration-end">Bitiş tarihi (isteğe bağlı)</label>
        <input id="decoration-end" name="end_date" type="date" value="<?= $escape($edit['end_date'] ?? '') ?>">
        <label><input type="checkbox" name="is_enabled" value="1" <?= !isset($edit['is_enabled']) || $edit['is_enabled'] ? 'checked' : '' ?>> Etkin</label>
        <div><button class="btn btn-primary" type="submit">Kaydet</button>
        <?php if (!empty($edit['id'])): ?><a href="<?= BASE_PATH ?>/admin/logo_decorations.php">İptal</a><?php endif; ?></div>
    </form>
    <h2>Kayıtlı Süsler</h2>
    <?php if (!$decorations): ?><p>Henüz logo süsü yok.</p><?php endif; ?>
    <?php foreach ($decorations as $item): ?>
        <div class="logo-decoration-item">
            <img class="logo-decoration-preview" src="<?= $escape(BASE_PATH . $item['image_path']) ?>" alt="">
            <div><strong><?= $escape($item['title']) ?></strong>
                <div><?= $item['is_enabled'] ? 'Etkin' : 'Devre dışı' ?> · <?= (int)$item['size_px'] ?> px · <?= $escape($item['start_date'] ?: 'Başlangıç yok') ?> – <?= $escape($item['end_date'] ?: 'Bitiş yok') ?></div>
            </div>
            <a href="<?= BASE_PATH ?>/admin/logo_decorations.php?edit=<?= (int)$item['id'] ?>">Düzenle</a>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token) ?>">
                <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                <button class="btn" type="submit" name="action" value="toggle"><?= $item['is_enabled'] ? 'Devre dışı bırak' : 'Etkinleştir' ?></button>
                <button class="btn" type="submit" name="action" value="delete">Sil</button>
            </form>
        </div>
    <?php endforeach; ?>
</div>
<?php include __DIR__ . '/_footer.php'; ?>
