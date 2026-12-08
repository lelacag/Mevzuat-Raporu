<?php
header('Content-Type: text/html; charset=UTF-8');
header("Content-Security-Policy: default-src 'none'; script-src 'none'; require-trusted-types-for 'script'; style-src 'self'; style-src-attr 'none'; img-src 'self' data:; frame-src 'self'; form-action 'none'; base-uri 'none'; frame-ancestors *");
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function embed_error(int $status, string $message): void {
    http_response_code($status);
    echo '<!doctype html><html lang="tr"><head><meta charset="UTF-8"><title>Gönderi</title></head><body><p>'
        . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p></body></html>';
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$type = $_GET['type'] ?? null;
$raw_id = $_GET['id'] ?? null;
$mode = $_GET['mode'] ?? 'view';
$cookie_notice_post = $method === 'POST' && $mode === 'code'
    && ((($_POST['cookie_notice_accept'] ?? null) === '1' && !isset($_POST['cookie_notice_reject']))
        || (($_POST['cookie_notice_reject'] ?? null) === '1' && !isset($_POST['cookie_notice_accept'])));
if ($method !== 'GET' && $method !== 'HEAD' && !$cookie_notice_post) {
    header('Allow: ' . ($mode === 'code' ? 'GET, HEAD, POST' : 'GET, HEAD'));
    embed_error(405, 'Bu istek yöntemi desteklenmiyor.');
}

$id = is_string($raw_id) ? filter_var($raw_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
if (!is_string($type) || !in_array($type, ['post', 'group'], true)
    || $id === false || !is_string($mode) || !in_array($mode, ['view', 'code'], true)) {
    embed_error(400, 'Geçersiz gönderi bağlantısı.');
}

require_once __DIR__ . '/includes/config.php';
ini_set('display_errors', '0');
define('DB_THROW_ON_CONNECTION_FAILURE', true);

try {
    require_once __DIR__ . '/includes/db.php';
    require_once __DIR__ . '/includes/time_helper.php';
    require_once __DIR__ . '/modules/url_helpers.php';
    require_once __DIR__ . '/modules/groups.php';
    require_once __DIR__ . '/modules/text.php';
    require_once __DIR__ . '/modules/schedule_post/schedule_post.php';
    require_once __DIR__ . '/modules/embed.php';

    $post = get_public_embed_post($type, $id);
    if (!$post) {
        embed_error(404, 'Gönderi bulunamadı veya herkese açık değil.');
    }
    $related = $mode === 'view' ? get_embed_content($type, $id) : null;
} catch (PDOException | UnexpectedValueException $e) {
    error_log('embed.php: ' . $e->getMessage());
    embed_error(500, 'Gönderi şu anda görüntülenemiyor.');
}

$permalink = full_url($type === 'post'
    ? get_post_url($id, $post['username'])
    : group_post_url($post['group_slug'], $id));
$iframe_preview_url = embed_url($type, $id);
$iframe_code = embed_iframe_code($type, $id);
if ($mode === 'code') {
    $META_TITLE = 'Bağlantıyı Yerleştir - ' . SITE_NAME;
    $embed_css = BASE_PATH . '/assets/css/embed.css?v=' . filemtime(__DIR__ . '/assets/css/embed.css');
    $extra_head = '<meta name="robots" content="noindex"><link rel="stylesheet" href="'
        . htmlspecialchars($embed_css, ENT_QUOTES, 'UTF-8') . '">';
    require __DIR__ . '/includes/header.php';
    require __DIR__ . '/templates/embed-code.php';
    require __DIR__ . '/includes/footer.php';
} else {
    require __DIR__ . '/templates/embed-page.php';
}
