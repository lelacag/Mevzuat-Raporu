<?php
/** Run: php tools/test_display_images.php. No database or session is opened. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../modules/display_images.php';
require_once __DIR__ . '/../modules/social_images.php';
function check_display_image(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    echo "PASS: $message\n";
}

// Keep the test cache separate from the web application's private cache.
$dir = tempnam('/tmp', 'display-image-test-');
if ($dir === false || !unlink($dir) || !mkdir($dir, 0700)) {
    throw new RuntimeException('Cannot create image test directory');
}
putenv('TMPDIR=' . $dir);
check_display_image(sys_get_temp_dir() === $dir, 'Cache tests use an isolated temporary directory');
$path = $dir . '/fixture';
$cached_paths = [];
try {
    foreach ([
        ['jpeg', 4160, 2340, 1280, 720],
        ['png', 300, 900, 300, 900],
        ['png', 64, 64, 64, 64],
        ['jpeg', 1800, 300, 1280, 213],
        ['tiff', 1600, 900, 1280, 720],
    ] as [$format, $width, $height, $expected_width, $expected_height]) {
        $image = new Imagick();
        $image->newImage($width, $height, new ImagickPixel('red'));
        $image->setImageFormat($format);
        $image->writeImage($path);
        $image->clear();
        $hash = hash_file('sha256', $path);
        $data = render_display_image($path);
        $size = getimagesizefromstring($data);
        check_display_image(
            $size !== false && $size[0] === $expected_width && $size[1] === $expected_height && $size['mime'] === 'image/webp',
            "$format {$width}x{$height}: fitted WebP, aspect ratio retained and never upscaled"
        );
        check_display_image(hash_file('sha256', $path) === $hash, "$format: full-resolution stored file is byte-for-byte unchanged");
    }

    $image = new Imagick();
    $image->newImage(1800, 600, new ImagickPixel('red'));
    $draw = new ImagickDraw();
    $draw->setFillColor('blue');
    $draw->rectangle(0, 0, 399, 599);
    $draw->setFillColor('lime');
    $draw->rectangle(1400, 0, 1799, 599);
    $image->drawImage($draw);
    $image->setImageFormat('png');
    $image->writeImage($path);
    $draw->clear();
    $image->clear();
    $image->readImageBlob(render_display_image($path));
    $left = $image->getImagePixelColor(0, 0)->getColor();
    $right = $image->getImagePixelColor($image->getImageWidth() - 1, 0)->getColor();
    check_display_image($left['b'] > 230 && $right['g'] > 230, 'Preview preserves both edges instead of cropping the photo');
    $image->clear();

    $image->newImage(100, 50, new ImagickPixel('transparent'));
    $image->setImageFormat('png');
    $image->writeImage($path);
    $image->clear();
    $image->readImageBlob(render_display_image($path));
    check_display_image($image->getImagePixelColor(0, 0)->getColorValue(Imagick::COLOR_ALPHA) < 0.01, 'PNG transparency survives WebP conversion');
    $image->clear();

    $image->newImage(600, 1800, new ImagickPixel('red'));
    $image->setImageFormat('tiff');
    $image->setImageOrientation(Imagick::ORIENTATION_RIGHTTOP);
    $image->writeImage($path);
    $image->clear();
    $size = getimagesizefromstring(render_display_image($path));
    check_display_image($size[0] === 1280 && $size[1] === 427, 'Camera orientation is applied before fitting and stripping metadata');

    $image->newPseudoImage(2400, 1600, 'plasma:fractal');
    $image->setImageFormat('jpeg');
    $image->setImageCompressionQuality(95);
    $image->writeImage($path);
    $image->clear();
    clearstatcache(true, $path);
    $original_bytes = filesize($path);
    $original_hash = hash_file('sha256', $path);
    $cached = cached_display_image($path);
    $cached_paths[] = $cached;
    $preview_bytes = filesize($cached);
    check_display_image($preview_bytes < $original_bytes / 2, "Photo-like fixture shrinks by more than 50% ($original_bytes to $preview_bytes bytes)");
    check_display_image(hash_file('sha256', $path) === $original_hash, 'Generating a cached preview leaves the downloadable file intact');
    check_display_image((fileperms(dirname($cached)) & 0777) === 0700, 'Derivative cache is private to the server user');
    $old_time = time() - 60;
    touch($cached, $old_time);
    clearstatcache(true, $cached);
    check_display_image(cached_display_image($path) === $cached && filemtime($cached) === $old_time, 'Warm previews reuse the cached file without another encode');
    $thumbnail = cached_gallery_thumbnail($path);
    $cached_paths[] = $thumbnail;
    $size = getimagesize($thumbnail);
    $thumbnail_bytes = filesize($thumbnail);
    check_display_image($thumbnail !== $cached && $size[0] === 480 && $size[1] === 320 && $size['mime'] === 'image/webp', 'Gallery thumbnail uses a separate 480 px WebP variant');
    check_display_image($thumbnail_bytes < $preview_bytes / 2, "Gallery thumbnail is less than half the viewer image size ($preview_bytes to $thumbnail_bytes bytes)");
    touch($thumbnail, $old_time);
    clearstatcache(true, $thumbnail);
    check_display_image(cached_gallery_thumbnail($path) === $thumbnail && filemtime($thumbnail) === $old_time, 'Warm gallery thumbnails reuse the cached file');
    $social = cached_social_image($path);
    $cached_paths[] = $social;
    $size = getimagesize($social);
    check_display_image($social !== $cached && $size[0] === 1200 && $size[1] === 630 && $size['mime'] === 'image/jpeg', 'Social JPEG and display WebP use separate cached variants');
    check_display_image(filesize($social) < 512 * 1024, 'Detailed share-card fixture is smaller than 512 KB');
    check_display_image(str_contains(file_get_contents($social), "\xff\xc2"), 'Social JPEG contains the progressive start-of-frame marker');
    touch($social, $old_time);
    clearstatcache(true, $social);
    check_display_image(cached_social_image($path) === $social && filemtime($social) === $old_time, 'Warm social cards reuse the cached JPEG without encoding');
    check_display_image(hash_file('sha256', $path) === $original_hash, 'Share-card compression does not modify the downloadable original');

    $image->newImage(80, 40, new ImagickPixel('blue'));
    $image->setImageFormat('jpeg');
    $image->writeImage($path);
    $image->clear();
    $updated = cached_display_image($path);
    $cached_paths[] = $updated;
    $size = getimagesize($updated);
    check_display_image($updated !== $cached && $size[0] === 80 && $size[1] === 40, 'Changing the source invalidates the derivative');
    $updated_thumbnail = cached_gallery_thumbnail($path);
    $cached_paths[] = $updated_thumbnail;
    $size = getimagesize($updated_thumbnail);
    check_display_image($updated_thumbnail !== $thumbnail && $size[0] === 80 && $size[1] === 40, 'Gallery cache invalidates when the source changes and does not upscale small photos');
    $updated_social = cached_social_image($path);
    $cached_paths[] = $updated_social;
    check_display_image($updated_social !== $social, 'Changing the source also invalidates the cached social card');

    file_put_contents($path, 'not an image');
    $rejected = false;
    try {
        render_display_image($path);
    } catch (ImagickException $e) {
        $rejected = true;
    }
    check_display_image($rejected, 'Invalid images fail explicitly instead of returning a fake preview');
} finally {
    $cache_dir = null;
    foreach (array_unique($cached_paths) as $cached) {
        $cache_dir = dirname($cached);
        if (is_file($cached)) unlink($cached);
        if (is_file($cached . '.lock')) unlink($cached . '.lock');
    }
    if ($cache_dir !== null && is_dir($cache_dir)) rmdir($cache_dir);
    if (is_file($path)) unlink($path);
    rmdir($dir);
}
