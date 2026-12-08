<?php

// Only shared, non-personalized widget data belongs in this cache.
function remember_homepage_public_data(string $key, callable $load, int $ttl = 30) {
    $dir = sys_get_temp_dir() . '/mevzuatraporu-homepage-' . substr(hash('sha256', __DIR__), 0, 16);
    if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
        error_log('Homepage cache directory unavailable; querying live data');
        return $load();
    }
    if (is_link($dir) || (function_exists('posix_geteuid') && fileowner($dir) !== posix_geteuid())) {
        error_log('Homepage cache directory ownership invalid; querying live data');
        return $load();
    }
    $path = $dir . '/' . hash('sha256', $key) . '.json';
    $file = @fopen($path, 'c+');
    if (!$file) {
        error_log('Homepage cache file unavailable; querying live data');
        return $load();
    }
    try {
        if (!flock($file, LOCK_EX)) {
            error_log('Homepage cache lock unavailable; querying live data');
            return $load();
        }
        $raw = stream_get_contents($file);
        $cached = $raw !== false && $raw !== '' ? json_decode($raw, true) : null;
        if ($raw !== '' && ($raw === false || !is_array($cached))) {
            error_log('Homepage cache unreadable or invalid; refreshing data');
        }
        if (is_array($cached) && ($cached['expires_at'] ?? 0) > time() && array_key_exists('value', $cached)) {
            return $cached['value'];
        }
        $value = $load();
        $json = json_encode(['expires_at' => time() + $ttl, 'value' => $value], JSON_THROW_ON_ERROR);
        if (!rewind($file) || !ftruncate($file, 0) || fwrite($file, $json) !== strlen($json) || !fflush($file)) {
            error_log('Homepage cache write failed');
        }
        return $value;
    } finally {
        flock($file, LOCK_UN);
        fclose($file);
    }
}
