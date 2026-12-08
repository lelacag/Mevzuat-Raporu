<?php
/**
 * photo_img.php — Serves user-uploaded photos stored in users/
 *
 * Usage:
 *   /photo_img.php?id=123 (cached WebP or JPEG/PNG fallback, fitted within 1280x1280)
 *   /photo_img.php?id=123&w=360 (feed AVIF/WebP or JPEG/PNG fallback, widths: 360, 720, 1080)
 *   /photo_img.php?id=123&download=1 (full-resolution stored file)
 *   /social-images/social-v2/123.jpg (1200x630 JPEG sharing card)
 *   /photo_img.php?id=123&preview=social-v2 (1200x630 JPEG sharing card)
 *   Legacy social-v1 preview URLs remain supported.
 *
 * Group and article visibility applies to image requests.
 * Security: basename-only filenames, realpath containment check, MIME whitelist.
 */

$projectRoot = realpath(__DIR__) ?: __DIR__;
$photosBase  = $projectRoot . '/users';

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/content_visibility.php';
header('Cache-Control: private, no-store');

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    http_response_code(400);
    exit('Bad Request');
}

// Look up image record
$stmt = db_connect()->prepare(
    "SELECT filename, user_id, original_filename FROM user_images WHERE id = ? AND deleted_at IS NULL LIMIT 1"
);
$stmt->execute([$id]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$row || !can_view_image_content($id)) {
    http_response_code(404);
    exit('Not Found');
}

// Do not serialize other photo requests behind a session lock during conversion.
if (session_status() === PHP_SESSION_ACTIVE && !session_write_close()) {
    error_log('[DISPLAY IMAGE] Could not close session before serving image');
}

$user_id  = (int)$row['user_id'];
$filename = basename($row['filename']);

// Validate filename characters — only safe chars allowed
if ($filename === '' || $filename === '.' || $filename === '..') {
    http_response_code(400);
    exit('Bad Request');
}
if (!preg_match('/^[a-zA-Z0-9_\-\.]+$/', $filename)) {
    http_response_code(400);
    exit('Bad Request');
}

// Build and validate full path — must stay within photosBase
$user_hash = hash('sha256', 'mevzuat_photo_' . $user_id);
$fullPath = realpath($photosBase . '/' . $user_hash . '/photos/' . $filename);
$realBase = realpath($photosBase);

if ($fullPath === false || $realBase === false) {
    http_response_code(404);
    exit('Not Found');
}

// Strict path containment check — prevent traversal
if (strpos($fullPath, $realBase . DIRECTORY_SEPARATOR) !== 0) {
    http_response_code(403);
    exit('Forbidden');
}

if (!is_file($fullPath)) {
    http_response_code(404);
    exit('Not Found');
}

// Detect MIME type — runtime detection first, then extension fallback
$mime = null;
if (function_exists('finfo_open')) {
    $fi = finfo_open(FILEINFO_MIME_TYPE);
    if ($fi) {
        $mime = finfo_file($fi, $fullPath);
        unset($fi);
    }
}
if (!$mime && function_exists('mime_content_type')) {
    $mime = mime_content_type($fullPath);
}
if (!$mime) {
    $ext    = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
    $extMap = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'tif'  => 'image/tiff',
        'tiff' => 'image/tiff',
    ];
    $mime = $extMap[$ext] ?? null;
}

$allowed = ['image/jpeg', 'image/png', 'image/tiff'];
if (!$mime || !in_array($mime, $allowed, true)) {
    http_response_code(403);
    exit('Forbidden');
}

// All variants use the same visibility checks above.
$download = !empty($_GET['download']);
if (!$download && in_array($_GET['preview'] ?? '', ['social-v1', 'social-v2'], true)) {
    require_once __DIR__ . '/modules/social_images.php';
    try {
        $fullPath = cached_social_image($fullPath);
    } catch (ImagickException | RuntimeException $e) {
        error_log('[SOCIAL IMAGE] id=' . $id . ': ' . $e->getMessage());
        http_response_code(500);
        exit('Image preview could not be generated.');
    }
    $mime = 'image/jpeg';
} elseif (!$download) {
    require_once __DIR__ . '/modules/display_images.php';
    $width = isset($_GET['w']) ? filter_var($_GET['w'], FILTER_VALIDATE_INT) : null;
    if ($width !== null && !in_array($width, [360, 720, 1080], true)) {
        http_response_code(400);
        exit('Bad Request');
    }
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    $format = compatible_image_format($accept, $mime === 'image/jpeg' ? 'jpeg' : 'png');
    header('Vary: Accept');
    if ($width !== null && ($_GET['preview'] ?? '') !== 'gallery-v1' && feed_image_format($accept) === 'avif') {
        $format = 'avif';
    }
    try {
        $fullPath = ($_GET['preview'] ?? '') === 'gallery-v1'
            ? cached_gallery_thumbnail($fullPath, $format)
            : ($width !== null ? cached_feed_image($fullPath, $width, $format) : cached_display_image($fullPath, $format));
    } catch (ImagickException | RuntimeException $e) {
        error_log('[DISPLAY IMAGE] id=' . $id . ': ' . $e->getMessage());
        http_response_code(500);
        exit('Image preview could not be generated.');
    }
    $mime = 'image/' . $format;
}

// Stream the file
$size = filesize($fullPath);
header('Content-Type: ' . $mime);
header('Content-Length: ' . $size);
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
if ($download) {
    $safe_dl = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', basename($row['original_filename'] ?? $filename));
    header('Content-Disposition: attachment; filename="' . $safe_dl . '"');
}
readfile($fullPath);
exit;
