<?php

function avatar_image_version(string $path): string {
    clearstatcache(true, $path);
    return '4-' . filemtime($path) . '-' . filesize($path);
}

function cached_image_variant(string $path, string $variant, string $extension, callable $render): string {
    if (!in_array($extension, ['webp', 'jpg', 'png', 'avif'], true)) {
        throw new InvalidArgumentException('Unsupported image cache format');
    }
    $source = realpath($path);
    if ($source === false || !is_file($source)) {
        throw new RuntimeException('Image cache source does not exist');
    }
    clearstatcache(true, $source);
    $key = hash('sha256', $variant . '|' . $source . '|' . filemtime($source) . '|' . filesize($source));
    $dir = sys_get_temp_dir() . '/mevzuatraporu-images-' . substr(hash('sha256', __DIR__), 0, 16);
    if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create image cache directory');
    }
    if (is_link($dir) || (function_exists('posix_geteuid') && fileowner($dir) !== posix_geteuid())) {
        throw new RuntimeException('Invalid image cache ownership');
    }
    $cached = $dir . '/' . $key . '.' . $extension;
    if (is_file($cached) && filesize($cached) > 0) return $cached;
    $lock = fopen($cached . '.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Cannot open image cache lock');
    }
    $temp = null;
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock image cache');
        }
        clearstatcache(true, $cached);
        if (is_file($cached) && filesize($cached) > 0) return $cached;
        $data = $render($source);
        $temp = tempnam($dir, 'image-');
        if ($temp === false) {
            throw new RuntimeException('Cannot create image cache file');
        }
        if (file_put_contents($temp, $data) !== strlen($data) || !rename($temp, $cached)) {
            throw new RuntimeException('Cannot save image cache file');
        }
        return $cached;
    } finally {
        if (is_string($temp) && is_file($temp) && !unlink($temp)) {
            error_log('Cannot remove temporary image cache file');
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
