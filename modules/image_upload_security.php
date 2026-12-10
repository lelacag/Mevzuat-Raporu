<?php

if (!function_exists('_article_magic_ok')) {
function _article_magic_ok(string $path): bool {
    $fh = @fopen($path, 'rb');
    if (!$fh) return false;
    $header = (string)fread($fh, 12);
    fclose($fh);
    return strncmp($header, "\xFF\xD8\xFF", 3) === 0 || strncmp($header, "\x89PNG\r\n\x1A\n", 8) === 0;
}
}

if (!function_exists('_article_reencode')) {
function _article_reencode(string $path, string $mime): bool {
    if (!extension_loaded('gd')) return false;
    if ($mime === 'image/jpeg') {
        $img = @imagecreatefromjpeg($path);
        if (!$img) return false;
        $ok = (bool)imagejpeg($img, $path, 92);
        imagedestroy($img);
        return $ok;
    }
    if ($mime === 'image/png') {
        $img = @imagecreatefrompng($path);
        if (!$img) return false;
        imagesavealpha($img, true);
        $ok = (bool)imagepng($img, $path, 6);
        imagedestroy($img);
        return $ok;
    }
    return false;
}
}

if (!function_exists('_article_exec_timeout')) {
function _article_exec_timeout(string $cmd, int $timeout_sec, array &$output, int &$rc): void {
    $output = [];
    $rc = -1;
    $timeout_sec = max(1, $timeout_sec);

    $timeout_bin = null;
    foreach (['/usr/bin/timeout', '/bin/timeout'] as $cand) {
        if (is_executable($cand)) {
            $timeout_bin = $cand;
            break;
        }
    }

    if ($timeout_bin !== null) {
        $full = escapeshellarg($timeout_bin) . ' ' . (int)$timeout_sec . ' ' . $cmd;
        exec($full . ' 2>&1', $output, $rc);
        return;
    }

    if (!function_exists('proc_open')) {
        exec($cmd . ' 2>&1', $output, $rc);
        return;
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = @proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($process)) return;

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $start = microtime(true);
    $timed_out = false;
    while (true) {
        $status = proc_get_status($process);
        $chunk1 = stream_get_contents($pipes[1]);
        $chunk2 = stream_get_contents($pipes[2]);
        if ($chunk1 !== false && $chunk1 !== '') $stdout .= $chunk1;
        if ($chunk2 !== false && $chunk2 !== '') $stdout .= $chunk2;
        if (!$status['running']) {
            $rc = (int)$status['exitcode'];
            break;
        }
        if ((microtime(true) - $start) >= $timeout_sec) {
            $timed_out = true;
            @proc_terminate($process, 9);
            $rc = 124;
            break;
        }
        usleep(100000);
    }

    $chunk1 = stream_get_contents($pipes[1]);
    $chunk2 = stream_get_contents($pipes[2]);
    if ($chunk1 !== false && $chunk1 !== '') $stdout .= $chunk1;
    if ($chunk2 !== false && $chunk2 !== '') $stdout .= $chunk2;
    fclose($pipes[1]);
    fclose($pipes[2]);
    $close_rc = proc_close($process);
    if (!$timed_out && $rc < 0) $rc = (int)$close_rc;

    $stdout = trim($stdout);
    if ($stdout === '') {
        $output = [];
    } else {
        $parts = preg_split("/\r\n|\n|\r/", $stdout);
        $output = is_array($parts) ? $parts : [$stdout];
    }
}
}

if (!function_exists('_article_clamav_scan')) {
function _article_clamav_scan(string $path): array {
    $result = [
        'scanned' => false,
        'infected' => false,
        'timed_out' => false,
        'rc' => -1,
        'engine' => '',
    ];
    if ($path === '' || !is_file($path)) return $result;

    $candidates = [];
    if (is_file('/usr/bin/clamdscan') && is_executable('/usr/bin/clamdscan')) {
        $candidates[] = [
            'bin' => '/usr/bin/clamdscan',
            'args' => '--fdpass --no-summary',
            'timeout' => 5,
            'engine' => 'clamdscan',
        ];
    }
    if (is_file('/usr/bin/clamscan') && is_executable('/usr/bin/clamscan')) {
        $candidates[] = [
            'bin' => '/usr/bin/clamscan',
            'args' => '--no-summary',
            'timeout' => 10,
            'engine' => 'clamscan',
        ];
    }

    foreach ($candidates as $cand) {
        $cmd = escapeshellarg($cand['bin']) . ' ' . $cand['args'] . ' ' . escapeshellarg($path);
        $out = [];
        $rc = -1;
        _article_exec_timeout($cmd, (int)$cand['timeout'], $out, $rc);
        $result['rc'] = $rc;
        $result['engine'] = $cand['engine'];

        if ($rc === 124) {
            $result['timed_out'] = true;
            if ($cand['engine'] === 'clamdscan') continue;
            return $result;
        }
        if ($rc === 0 || $rc === 1) {
            $result['scanned'] = true;
            $result['infected'] = ($rc === 1);
            return $result;
        }
    }
    return $result;
}
}
