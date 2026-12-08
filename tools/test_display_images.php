<?php
/** Run: php tools/test_display_images.php. No database or session is opened. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../modules/display_images.php';
require_once __DIR__ . '/../modules/social_images.php';
define('BASE_PATH', '/fixture');
function db_connect() { return new stdClass(); }
require_once __DIR__ . '/../includes/functions_legacy.php';
function check_display_image(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    echo "PASS: $message\n";
}

check_display_image(photo_dimension_attributes(['user_id' => 1, 'filename' => '../photo.jpg']) === '', 'Photo dimensions reject path traversal');
check_display_image(photo_dimension_attributes(['user_id' => 1, 'filename' => 'missing-cls-fixture.jpg']) === '', 'Missing photos do not break card rendering');

foreach (['', '*/*', 'image/webp,image/*', 'image/avif;q=0,image/webp', 'image/avif;q=invalid', 'image/avif;q=2'] as $accept) {
    check_display_image(feed_image_format($accept) === 'webp', "Accept '$accept' retains WebP fallback");
}
$avif_supported = Imagick::queryFormats('AVIF') !== [];
foreach (['image/avif,image/webp,*/*;q=0.8', 'IMAGE/AVIF; q=0.8,image/webp'] as $accept) {
    check_display_image(feed_image_format($accept) === ($avif_supported ? 'avif' : 'webp'), 'AVIF is selected only when explicitly accepted and supported by the encoder');
}
foreach (['image/png,image/svg+xml,image/*;q=0.8,*/*;q=0.5', 'image/webp;q=0,image/png', '*/*', ''] as $accept) {
    check_display_image(compatible_image_format($accept) === 'png', "Accept '$accept' uses a compatible transparent fallback");
}
check_display_image(compatible_image_format('image/png,image/*', 'jpeg') === 'jpeg', 'JPEG photos use a compact legacy fallback');
check_display_image(compatible_image_format('IMAGE/WEBP; q=0.8,image/png') === 'webp', 'Explicit WebP support retains optimized images');

$avatar_user = ['username' => 'A & B', 'profile_image' => '/tmp/avatars/2/photo.jpg'];
$avatar_html = render_user_avatar($avatar_user, 40, 'post-card-avatar', false);
check_display_image(
    str_contains($avatar_html, 'src="/fixture/avatar_img.php?src=tmp%2Favatars%2F2%2Fphoto.jpg&amp;size=40&amp;v=2"')
        && str_contains($avatar_html, 'size=80&amp;v=2 2x"'),
    'Local avatars use correctly prefixed 1x and 2x derivative URLs'
);
check_display_image(
    str_contains($avatar_html, 'width="40" height="40" decoding="async"')
        && str_contains($avatar_html, 'alt="A &amp; B avatar"')
        && !str_contains($avatar_html, 'loading="lazy"'),
    'Avatar dimensions and escaped labels are explicit without deferring above-fold avatars'
);
check_display_image(
    str_contains(render_user_avatar($avatar_user, 40, 'post-card-avatar', false, true), 'loading="lazy"'),
    'Callers can still lazy-load below-fold avatars'
);
foreach (['https://example.test/avatar.jpg?a=1&b=2', '/fixture/assets/default-avatar.svg'] as $avatar_url) {
    check_display_image(get_avatar_variant_url($avatar_url, 40) === $avatar_url, 'External avatars and SVG fallbacks bypass conversion');
}
check_display_image(
    str_contains(get_avatar_variant_url('/fixture/uploads/avatars/2/photo.png', 48), 'size=80&v=2'),
    'Nonstandard display sizes round up to a bounded cache size'
);

$avatar_root = __DIR__ . '/../tmp/avatars';
$created_avatar_root = !is_dir($avatar_root);
if ($created_avatar_root && !mkdir($avatar_root, 0700, true)) {
    throw new RuntimeException('Cannot create avatar test root');
}
$avatar_dir = $avatar_root . '/test-' . bin2hex(random_bytes(8));
if (!mkdir($avatar_dir, 0700)) {
    throw new RuntimeException('Cannot create avatar test directory');
}
$avatar_path = $avatar_dir . '/photo.jpg';
try {
    file_put_contents($avatar_path, 'first image');
    $avatar_url = '/fixture/tmp/avatars/' . basename($avatar_dir) . '/photo.jpg';
    $first_url = get_avatar_variant_url($avatar_url, 40);
    check_display_image(str_contains($first_url, '&size=40&v=4-'), 'Existing local avatars receive a new source version for compatible responses');
    check_display_image(str_contains(get_avatar_variant_url($avatar_url, 80), '&size=80&v=4-'), 'Avatar sizes share source versioning');
    file_put_contents($avatar_path, 'a different image');
    check_display_image(get_avatar_variant_url($avatar_url, 40) !== $first_url, 'Replacing a local avatar changes its derivative URL');
} finally {
    if (is_file($avatar_path)) unlink($avatar_path);
    rmdir($avatar_dir);
    if ($created_avatar_root) rmdir($avatar_root);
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
        check_display_image(display_image_dimensions($path) === [$width, $height], "$format: layout dimensions match source geometry");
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
    $image->readImageBlob(render_display_image($path, 1280, 80, false, 4, 'png'));
    check_display_image($image->getImagePixelColor(0, 0)->getColorValue(Imagick::COLOR_ALPHA) < 0.01, 'Legacy PNG fallback preserves transparency');
    $image->clear();
    $png_avatar = cached_avatar_image($path, 40, 'png');
    $cached_paths[] = $png_avatar;
    $image->readImage($png_avatar);
    check_display_image($image->getImagePixelColor(0, 0)->getColorValue(Imagick::COLOR_ALPHA) < 0.01, 'Legacy avatar fallback preserves transparency');
    $image->clear();
    foreach ([
        cached_display_image($path, 'png'),
        cached_gallery_thumbnail($path, 'png'),
        cached_feed_image($path, 360, 'png'),
    ] as $png_photo) {
        $cached_paths[] = $png_photo;
        $image->readImage($png_photo);
        check_display_image(
            $image->getImageMimeType() === 'image/png' && $image->getImagePixelColor(0, 0)->getColorValue(Imagick::COLOR_ALPHA) < 0.01,
            'Legacy photo variant preserves PNG transparency'
        );
        $image->clear();
    }

    $image->newImage(600, 1800, new ImagickPixel('red'));
    $image->setImageFormat('tiff');
    $image->setImageOrientation(Imagick::ORIENTATION_RIGHTTOP);
    $image->writeImage($path);
    $image->clear();
    check_display_image(display_image_dimensions($path) === [1800, 600], 'Reserved layout dimensions respect camera orientation without decoding the image');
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
    foreach ([
        ['viewer', cached_display_image($path, 'jpeg'), 1280, 853],
        ['gallery', cached_gallery_thumbnail($path, 'jpeg'), 480, 320],
        ['feed', cached_feed_image($path, 360, 'jpeg'), 360, 240],
    ] as [$name, $legacy, $width, $height]) {
        $cached_paths[] = $legacy;
        $size = getimagesize($legacy);
        check_display_image($size[0] === $width && $size[1] === $height && $size['mime'] === 'image/jpeg', "Legacy $name JPEG retains the expected geometry");
        touch($legacy, $old_time);
        clearstatcache(true, $legacy);
        $again = match ($name) {
            'viewer' => cached_display_image($path, 'jpeg'),
            'gallery' => cached_gallery_thumbnail($path, 'jpeg'),
            'feed' => cached_feed_image($path, 360, 'jpeg'),
        };
        check_display_image($again === $legacy && filemtime($legacy) === $old_time, "Warm legacy $name JPEG is reused");
    }
    $feed_avif_paths = [];
    foreach ([360, 720, 1080] as $width) {
        $feed = cached_feed_image($path, $width);
        $cached_paths[] = $feed;
        $size = getimagesize($feed);
        check_display_image($size[0] === $width && $size[1] === (int)round($width * 2 / 3) && $size['mime'] === 'image/webp', "Feed variant uses {$width} px width and retains aspect ratio");
        $previous_feed = cached_image_variant($path, 'feed-v2-' . $width . '-60', 'webp',
            static fn(string $source): string => render_display_image($source, $width, 60, true));
        $cached_paths[] = $previous_feed;
        $previous_feed_bytes = filesize($previous_feed);
        check_display_image(filesize($feed) < $previous_feed_bytes * 0.85, "{$width} px feed saves at least 15 percent over quality 60 ($previous_feed_bytes to " . filesize($feed) . ' bytes)');
        check_display_image($feed !== $previous_feed, "{$width} px feed uses a new cache key for optimized images");
        $slow_feed = cached_image_variant($path, 'feed-v3-' . $width . '-40-m6', 'webp',
            static fn(string $source): string => render_display_image($source, $width, 40, true, 6));
        $cached_paths[] = $slow_feed;
        check_display_image($feed !== $slow_feed, "{$width} px feed invalidates the previous slow-encoder cache");
        check_display_image(
            filesize($feed) <= filesize($slow_feed) * 1.10,
            "{$width} px faster WebP stays within 10 percent of the previous image size"
        );
        check_display_image(filesize($feed) < $preview_bytes, "{$width} px feed variant is smaller than the viewer image");
        touch($feed, $old_time);
        clearstatcache(true, $feed);
        check_display_image(cached_feed_image($path, $width) === $feed && filemtime($feed) === $old_time, "Warm {$width} px feed variant is reused");
        if ($avif_supported) {
            $avif = cached_feed_image($path, $width, 'avif');
            $feed_avif_paths[$width] = $avif;
            $cached_paths[] = $avif;
            $avif_size = getimagesize($avif);
            check_display_image($avif_size[0] === $size[0] && $avif_size[1] === $size[1] && $avif_size['mime'] === 'image/avif', "{$width} px AVIF preserves WebP geometry");
            check_display_image($avif !== $feed && filesize($avif) > 0, "{$width} px AVIF has a separate nonempty cache entry");
            touch($avif, $old_time);
            clearstatcache(true, $avif);
            check_display_image(cached_feed_image($path, $width, 'avif') === $avif && filemtime($avif) === $old_time, "Warm {$width} px AVIF variant is reused");
        }
    }
    foreach ([40, 80, 160, 320] as $avatar_size) {
        $avatar = cached_avatar_image($path, $avatar_size);
        $cached_paths[] = $avatar;
        $size = getimagesize($avatar);
        check_display_image($size[0] === $avatar_size && $size[1] === $avatar_size && $size['mime'] === 'image/webp', "Avatar is a square {$avatar_size} px WebP without stretching its short edge");
        check_display_image(filesize($avatar) < $original_bytes / 10, "{$avatar_size} px avatar saves more than 90 percent of source bytes");
        touch($avatar, $old_time);
        clearstatcache(true, $avatar);
        check_display_image(cached_avatar_image($path, $avatar_size) === $avatar && filemtime($avatar) === $old_time, "Warm {$avatar_size} px avatar is reused");
    }
    check_display_image(hash_file('sha256', $path) === $original_hash, 'Responsive variants leave the original unchanged');
    foreach (['cached_feed_image', 'cached_avatar_image'] as $variant) {
        $rejected_size = false;
        try {
            $variant($path, 999);
        } catch (InvalidArgumentException $error) {
            $rejected_size = true;
        }
        check_display_image($rejected_size, "$variant rejects unbounded cache sizes");
    }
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
    $small_feed = cached_feed_image($path, 360);
    $cached_paths[] = $small_feed;
    $size = getimagesize($small_feed);
    check_display_image($size[0] === 80 && $size[1] === 40, 'Feed variants invalidate on source changes and never upscale');
    if ($avif_supported) {
        $small_avif = cached_feed_image($path, 360, 'avif');
        $cached_paths[] = $small_avif;
        $size = getimagesize($small_avif);
        check_display_image($small_avif !== $feed_avif_paths[360] && $size[0] === 80 && $size[1] === 40, 'AVIF variants invalidate on source changes and never upscale');
    }
    $small_avatar = cached_avatar_image($path, 160);
    $cached_paths[] = $small_avatar;
    $size = getimagesize($small_avatar);
    check_display_image($size[0] === 40 && $size[1] === 40, 'Avatar variants invalidate on source changes and never upscale');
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
