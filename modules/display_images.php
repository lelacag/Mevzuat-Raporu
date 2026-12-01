<?php

require_once __DIR__ . '/image_cache.php';

function render_display_image(string $path, int $max_side = 1280, int $quality = 80): string {
    if (!extension_loaded('imagick')) {
        throw new RuntimeException('Imagick is required to generate display images');
    }
    $image = new Imagick();
    try {
        $image->readImage($path . '[0]');
        $image->autoOrient();
        $image->transformImageColorspace(Imagick::COLORSPACE_SRGB);
        if ($image->getImageWidth() > $max_side || $image->getImageHeight() > $max_side) {
            $image->thumbnailImage($max_side, $max_side, true);
        }
        $image->setImageFormat('webp');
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

function cached_display_image(string $path): string {
    return cached_image_variant($path, 'display-v1-1280-80', 'webp', 'render_display_image');
}

function cached_gallery_thumbnail(string $path): string {
    return cached_image_variant($path, 'gallery-v1-480-74', 'webp',
        static fn(string $source): string => render_display_image($source, 480, 74));
}
