<?php

require_once __DIR__ . '/image_cache.php';

function display_image_dimensions(string $path): array {
    $image = new Imagick();
    try {
        $image->pingImage($path . '[0]');
        $width = $image->getImageWidth();
        $height = $image->getImageHeight();
        if (in_array($image->getImageOrientation(), [5, 6, 7, 8], true)) {
            [$width, $height] = [$height, $width];
        }
        return [$width, $height];
    } finally {
        $image->clear();
    }
}

function photo_dimension_attributes(array $photo): string {
    $filename = (string)($photo['filename'] ?? '');
    $user_id = (int)($photo['user_id'] ?? 0);
    if ($user_id <= 0 || !preg_match('/^[a-zA-Z0-9_\-.]+$/D', $filename) || in_array($filename, ['.', '..'], true)) {
        return '';
    }
    $base = realpath(__DIR__ . '/../users');
    $path = realpath(__DIR__ . '/../users/' . hash('sha256', 'mevzuat_photo_' . $user_id) . '/photos/' . $filename);
    if ($base === false || $path === false || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_file($path)) {
        return '';
    }
    try {
        [$width, $height] = display_image_dimensions($path);
        return $width > 0 && $height > 0 ? 'width="' . $width . '" height="' . $height . '"' : '';
    } catch (ImagickException $error) {
        return '';
    }
}

function render_display_image(string $path, int $max_side = 1280, int $quality = 80, bool $fit_width = false, int $compression_effort = 4, string $format = 'webp'): string {
    if (!in_array($format, ['webp', 'avif', 'jpeg', 'png'], true)) {
        throw new InvalidArgumentException('Unsupported display image format');
    }
    if (!extension_loaded('imagick')) {
        throw new RuntimeException('Imagick is required to generate display images');
    }
    $image = new Imagick();
    try {
        $image->readImage($path . '[0]');
        $image->autoOrient();
        $image->transformImageColorspace(Imagick::COLORSPACE_SRGB);
        if ($fit_width) {
            if ($image->getImageWidth() > $max_side) {
                $image->thumbnailImage($max_side, 0);
            }
        } elseif ($image->getImageWidth() > $max_side || $image->getImageHeight() > $max_side) {
            $image->thumbnailImage($max_side, $max_side, true);
        }
        $image->setImageFormat($format);
        if ($format === 'webp') {
            $image->setOption('webp:method', (string)$compression_effort);
        }
        if ($format === 'avif') {
            $image->setCompressionQuality($quality);
        }
        $image->setImageCompressionQuality($quality);
        $image->stripImage();
        $data = $image->getImageBlob();
        if ($data === '') {
            throw new RuntimeException('Display image is empty');
        }
        return $data;
    } finally {
        $image->clear();
    }
}

function display_image_extension(string $format): string {
    if (!in_array($format, ['webp', 'avif', 'jpeg', 'png'], true)) {
        throw new InvalidArgumentException('Unsupported display image format');
    }
    return $format === 'jpeg' ? 'jpg' : $format;
}

function cached_display_image(string $path, string $format = 'webp'): string {
    $extension = display_image_extension($format);
    $variant = $format === 'webp' ? 'display-v1-1280-80' : 'display-' . $format . '-v1-1280-80';
    return cached_image_variant($path, $variant, $extension,
        static fn(string $source): string => render_display_image($source, 1280, 80, false, 4, $format));
}

function cached_gallery_thumbnail(string $path, string $format = 'webp'): string {
    $extension = display_image_extension($format);
    $variant = $format === 'webp' ? 'gallery-v1-480-74' : 'gallery-' . $format . '-v1-480-74';
    return cached_image_variant($path, $variant, $extension,
        static fn(string $source): string => render_display_image($source, 480, 74, false, 4, $format));
}

function accepts_explicit_image_format(string $accept, string $format): bool {
    foreach (explode(',', $accept) as $entry) {
        $parts = array_map('trim', explode(';', strtolower($entry)));
        if (array_shift($parts) !== 'image/' . $format) {
            continue;
        }
        $quality = 1.0;
        foreach ($parts as $parameter) {
            if (preg_match('/^q\s*=\s*(.*)$/', $parameter, $match)) {
                $quality = is_numeric($match[1]) ? (float)$match[1] : 0.0;
            }
        }
        if ($quality > 0 && $quality <= 1) {
            return true;
        }
    }
    return false;
}

function compatible_image_format(string $accept, string $fallback = 'png'): string {
    if (!in_array($fallback, ['png', 'jpeg'], true)) {
        throw new InvalidArgumentException('Unsupported fallback image format');
    }
    return accepts_explicit_image_format($accept, 'webp') ? 'webp' : $fallback;
}

function feed_image_format(string $accept): string {
    if (accepts_explicit_image_format($accept, 'avif') && Imagick::queryFormats('AVIF') !== []) {
        return 'avif';
    }
    return 'webp';
}

function cached_feed_image(string $path, int $width, string $format = 'webp'): string {
    if (!in_array($width, [360, 720, 1080], true)) {
        throw new InvalidArgumentException('Unsupported feed image width');
    }
    $extension = display_image_extension($format);
    if ($format === 'avif') {
        return cached_image_variant($path, 'feed-avif-v1-' . $width . '-40', 'avif',
            static fn(string $source): string => render_display_image($source, $width, 40, true, 6, 'avif'));
    }
    if ($format !== 'webp') {
        return cached_image_variant($path, 'feed-' . $format . '-v1-' . $width . '-80', $extension,
            static fn(string $source): string => render_display_image($source, $width, 80, true, 4, $format));
    }
    return cached_image_variant($path, 'feed-v4-' . $width . '-40-m4', 'webp',
        static fn(string $source): string => render_display_image($source, $width, 40, true, 4));
}

function cached_avatar_image(string $path, int $size, string $format = 'webp'): string {
    if (!in_array($size, [40, 80, 160, 320], true)) {
        throw new InvalidArgumentException('Unsupported avatar image size');
    }
    if (!in_array($format, ['webp', 'png'], true)) {
        throw new InvalidArgumentException('Unsupported avatar image format');
    }
    $variant = $format === 'webp' ? 'avatar-v2-' . $size . '-76' : 'avatar-png-v1-' . $size;
    return cached_image_variant($path, $variant, $format,
        static function(string $source) use ($size, $format): string {
            if (!extension_loaded('imagick')) {
                throw new RuntimeException('Imagick is required to generate avatars');
            }
            $image = new Imagick();
            try {
                $image->readImage($source . '[0]');
                $image->autoOrient();
                $image->transformImageColorspace(Imagick::COLORSPACE_SRGB);
                $side = min($size, $image->getImageWidth(), $image->getImageHeight());
                $image->cropThumbnailImage($side, $side);
                $image->setImageFormat($format);
                $image->setImageCompressionQuality(76);
                $image->stripImage();
                $data = $image->getImageBlob();
                if ($data === '') {
                    throw new RuntimeException('Avatar image is empty');
                }
                return $data;
            } finally {
                $image->clear();
            }
        });
}
