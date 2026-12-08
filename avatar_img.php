<?php

require_once __DIR__ . '/modules/display_images.php';

$source = $_GET['src'] ?? '';
$size = filter_var($_GET['size'] ?? 80, FILTER_VALIDATE_INT);
if (!is_string($source) || !in_array($size, [40, 80, 160, 320], true)
    || !preg_match('#^(tmp/avatars|uploads/avatars|assets/uploads/avatars)/[a-zA-Z0-9_./-]+\.(?:jpe?g|png|webp|gif)$#i', $source, $matches)) {
    http_response_code(400);
    exit('Bad Request');
}

$base = realpath(__DIR__ . '/' . $matches[1]);
$path = realpath(__DIR__ . '/' . $source);
if ($base === false || $path === false || !is_file($path)
    || strpos($path, $base . DIRECTORY_SEPARATOR) !== 0) {
    http_response_code(404);
    exit('Not Found');
}

$format = compatible_image_format($_SERVER['HTTP_ACCEPT'] ?? '');
header('Vary: Accept');
try {
    $cached = cached_avatar_image($path, $size, $format);
} catch (ImagickException | RuntimeException $error) {
    error_log('[AVATAR IMAGE] ' . $error->getMessage());
    http_response_code(500);
    exit('Image preview could not be generated.');
}

$etag = '"' . pathinfo($cached, PATHINFO_FILENAME) . '"';
header('Content-Type: image/' . $format);
$version = $_GET['v'] ?? '';
$max_age = is_string($version) && $version === avatar_image_version($path) ? 31536000 : 86400;
header('Cache-Control: public, max-age=' . $max_age);
header('ETag: ' . $etag);
header('X-Content-Type-Options: nosniff');
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}
header('Content-Length: ' . filesize($cached));
readfile($cached);