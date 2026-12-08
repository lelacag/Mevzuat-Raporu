<?php

// Email styles are isolated here; the editor keeps the site's no-script CSP.
header("Content-Security-Policy: sandbox; default-src 'none'; script-src 'none'; style-src 'unsafe-inline'; img-src 'self' https: data:; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Content-Type: text/plain; charset=UTF-8');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../modules/announcement_email.php';

header('Cache-Control: no-store, private');

$user_id = get_current_user_id();
if (!$user_id || !admin_has_perm($user_id, 'manage_notifications')) {
    http_response_code(403);
    echo 'E-posta önizlemesi ve test gönderimi için duyuru yönetim yetkisiyle giriş yapmalısınız.';
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET' || $method === 'HEAD') {
    echo ($_GET['panel'] ?? '') === 'test'
        ? 'Test gönderim sonucu burada gösterilir. Henüz test e-postası gönderilmedi.'
        : 'Formdaki içeriği görmek için E-posta Önizle veya Düz Metin Önizle düğmesine basın.';
    exit;
}
if ($method !== 'POST') {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    echo 'Bu işlem yalnızca form üzerinden yapılabilir.';
    exit;
}

if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    http_response_code(413);
    echo 'Form verileri alınamadı; yükleme boyutu sınırı aşılmış olabilir. Düzenleyicide daha az veya daha küçük görseller seçip önce “Görselleri Metne Ekle” düğmesini kullanın.';
    exit;
}

$csrf_token = $_POST['csrf_token'] ?? null;
if (!is_string($csrf_token) || !verify_csrf_token($csrf_token)) {
    http_response_code(403);
    echo 'Geçersiz veya süresi dolmuş istek. Düzenleyiciyi yeniden açıp tekrar deneyin.';
    exit;
}

$email_action = $_POST['email_action'] ?? '';
if (!in_array($email_action, ['preview_html', 'preview_text', 'send_test'], true)) {
    http_response_code(400);
    echo 'Geçersiz e-posta işlemi.';
    exit;
}

if (_article_normalize_files($_FILES['announcement_images'] ?? $_FILES['announcement_image'] ?? []) !== []) {
    http_response_code(422);
    echo 'Seçili görselleri önce “Görselleri Metne Ekle” düğmesiyle yazıya ekleyin, ardından e-postayı önizleyin veya test gönderin.';
    exit;
}

$announcement = [];
foreach (['title', 'content', 'email_subject', 'email_greeting', 'email_signoff'] as $field) {
    $value = $_POST[$field] ?? '';
    if (!is_string($value)) {
        http_response_code(422);
        echo 'Duyuru ve e-posta alanları metin olmalıdır.';
        exit;
    }
    $announcement[$field] = $value;
}

$subject = announcement_email_subject($announcement);
if (preg_match('/\A[^\r\n]{1,255}\z/u', $subject) !== 1 || trim($announcement['content']) === '') {
    http_response_code(422);
    echo 'Önizleme veya test için içerik ve 1-255 karakterlik tek satırlı bir e-posta konusu (ya da duyuru başlığı) gereklidir.';
    exit;
}

$id = $_POST['id'] ?? '';
if ($id !== '' && $id !== '0') {
    if (!is_string($id) || filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
        http_response_code(422);
        echo 'Geçersiz duyuru kimliği.';
        exit;
    }
    try {
        $stmt = db_connect()->prepare('SELECT id, slug, created_at FROM announcements WHERE id = ?');
        $stmt->execute([(int)$id]);
        $saved = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('[ANNOUNCEMENTS] Email preview lookup failed: ' . $e->getMessage());
        http_response_code(500);
        echo 'Duyuru bilgileri yüklenemedi. Sunucu günlüklerini kontrol edip tekrar deneyin.';
        exit;
    }
    if (!$saved) {
        http_response_code(404);
        echo 'Duyuru bulunamadı.';
        exit;
    }
    $announcement = array_merge($saved, $announcement);
}

try {
    $message = announcement_email_message($announcement);
} catch (RuntimeException $e) {
    error_log('[ANNOUNCEMENTS] Email preview rendering failed: ' . $e->getMessage());
    http_response_code(500);
    echo 'E-posta oluşturulamadı. Sunucu günlüklerini kontrol edip tekrar deneyin.';
    exit;
}

if ($email_action === 'send_test') {
    if (send_announcement_email_test($message)) {
        echo 'Test e-postası ' . ANNOUNCEMENT_EMAIL_TEST_RECIPIENT . ' adresi için posta sunucusuna iletildi.';
        echo "\nKonu: [TEST] " . $message['subject'];
        echo "\nDuyuru kaydedilmedi, yayınlanmadı ve toplu gönderim kuyruğuna eklenmedi.";
    } else {
        http_response_code(502);
        echo 'Test e-postası gönderilemedi. Posta ayarlarını ve sunucu günlüklerini kontrol edip tekrar deneyin.';
    }
    exit;
}

if ($email_action === 'preview_text') {
    echo $message['text'];
} else {
    header('Content-Type: text/html; charset=UTF-8');
    echo $message['html'];
}
