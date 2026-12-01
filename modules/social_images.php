<?php

require_once __DIR__ . '/image_cache.php';

/** Render a full-bleed JPEG card without modifying the original photo. */
function render_social_image(string $path): string {
    if (!extension_loaded('imagick')) {
        throw new RuntimeException('Imagick is required to generate social images');
    }
    $image = new Imagick();
    $canvas = new Imagick();
    try {
        $image->readImage($path . '[0]');
        $image->autoOrient();
        $image->transformImageColorspace(Imagick::COLORSPACE_SRGB);
        $image->cropThumbnailImage(1200, 630);
        $canvas->newImage(1200, 630, new ImagickPixel('white'));
        $canvas->compositeImage(
            $image,
            Imagick::COMPOSITE_OVER,
            (int)((1200 - $image->getImageWidth()) / 2),
            (int)((630 - $image->getImageHeight()) / 2)
        );
        $canvas->setImageFormat('jpeg');
        $canvas->setImageCompressionQuality(80);
        $canvas->setInterlaceScheme(Imagick::INTERLACE_PLANE);
        $canvas->setOption('jpeg:optimize-coding', 'true');
        $canvas->stripImage();
        $data = $canvas->getImageBlob();
        if ($data === '' || strlen($data) >= 5 * 1024 * 1024) {
            throw new RuntimeException('Social image must be nonempty and smaller than 5 MB');
        }

        return $data;
    } finally {
        $image->clear();
        $canvas->clear();
    }
}

function cached_social_image(string $path): string {
    return cached_image_variant($path, 'social-cache-v2-1200-630-q80-progressive', 'jpg', 'render_social_image');
}
