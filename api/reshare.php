<?php
// Toggle a plain (no-comment) reshare of a post — patterned after api/like.php.
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';

$user_id = get_current_user_id();

if (!$user_id) {
    header('Location: ' . BASE_PATH . '/giris');
    exit;
}

require_csrf();

$post_id = intval($_POST['post_id'] ?? 0);
$source_type = $_POST['source_type'] ?? '';
$source_id = (int)($_POST['source_id'] ?? 0);
$referer = $_POST['referer'] ?? $_SERVER['HTTP_REFERER'] ?? (BASE_PATH . '/index.php');
$referer = validate_referer($referer, BASE_PATH . '/index.php', false);

if (is_string($source_type) && in_array($source_type, reshare_source_types(), true) && $source_id > 0) {
    $res = toggle_external_reshare((int)$user_id, $source_type, $source_id);
    if (isset($res['error'])) {
        $_SESSION['flash'] = 'Yeniden paylaşım yapılamadı. İçerik veya hesabınız kullanılabilir değil.';
    } elseif (!$res['reshared']) {
        $_SESSION['flash'] = 'Yeniden paylaşım geri alındı.';
    } elseif (!$res['approved']) {
        $_SESSION['flash'] = 'Yeniden paylaşımınız onay bekliyor.';
    } else {
        $_SESSION['flash'] = 'Yeniden paylaşıldı.';
    }
} elseif ($post_id && $source_type === '') {
    $res = toggle_reshare((int)$user_id, $post_id);
    if (isset($res['error'])) {
        $_SESSION['flash'] = '<strong>⚠️</strong> Bu gönderi şu anda yeniden paylaşılamıyor.';
    } else {
        $post_link = htmlspecialchars(post_url($res['target_id']), ENT_QUOTES, 'UTF-8');
        $post_label = htmlspecialchars('#' . $res['target_id'], ENT_QUOTES, 'UTF-8');
        if ($res['reshared']) {
            $_SESSION['flash'] = '<strong>🔁</strong> <a href="' . $post_link . '">' . $post_label . '</a> yeniden paylaşıldı.';
        } else {
            $_SESSION['flash'] = '<strong>✔</strong> <a href="' . $post_link . '">' . $post_label . '</a> yeniden paylaşımı geri alındı.';
        }
    }
} else {
    http_response_code(400);
    exit('Geçersiz yeniden paylaşım.');
}

header('Location: ' . $referer);
exit;
