<?php
// Preferences use the existing session and do not require JavaScript or extra cookies.
$accessibility_sizes = [
    's50' => 50, 's60' => 60, 's70' => 70,
    'smallest' => 80, 'small' => 90, 'normal' => 100,
    'large' => 110, 'largest' => 120, 's130' => 130,
    's140' => 140, 's150' => 150, 's160' => 160,
    's170' => 170, 's180' => 180, 's190' => 190,
    's200' => 200,
];
$accessibility_size = $_SESSION['accessibility_size'] ?? 'normal';
if (!is_string($accessibility_size) || !isset($accessibility_sizes[$accessibility_size])) {
    $accessibility_size = 'normal';
}
$accessibility_dark = ($_SESSION['accessibility_dark'] ?? false) === true;
$accessibility_options = [
    'dyslexia' => 'Disleksi yazı tipi',
    'letter_spacing' => 'Harf aralığı',
    'line_height' => 'Satır aralığı',
    'dark_contrast' => 'Yüksek kontrastlı koyu görünüm',
    'monochrome' => 'Siyah beyaz görünüm',
];
$accessibility_enabled = [];
$accessibility_classes = ['accessibility-size-' . $accessibility_size];
if ($accessibility_dark) {
    $accessibility_classes[] = 'accessibility-dark';
}
foreach ($accessibility_options as $option => $label) {
    $accessibility_enabled[$option] = ($_SESSION['accessibility_' . $option] ?? false) === true;
    if ($accessibility_enabled[$option]) {
        $accessibility_classes[] = 'accessibility-' . str_replace('_', '-', $option);
    }
}
$accessibility_open = !empty($_SESSION['accessibility_open']);
unset($_SESSION['accessibility_open']);

if (defined('ACCESSIBILITY_SETTINGS_REQUEST')) {
    $action = $_POST['accessibility_action'];
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !verify_csrf_token($token)) {
        http_response_code(403);
        exit('Oturum doğrulanamadı. Lütfen sayfayı yenileyip tekrar deneyin.');
    }
    if (!is_string($action)
        || (!in_array($action, ['theme', 'smaller', 'larger', 'reset'], true)
            && !array_key_exists($action, $accessibility_options))) {
        http_response_code(400);
        exit('Geçersiz erişilebilirlik seçeneği.');
    }
    $redirect = $_POST['accessibility_return'] ?? '';
    if (!is_string($redirect) || !str_starts_with($redirect, '/') || str_starts_with($redirect, '//')
        || strpbrk($redirect, "\\\r\n") !== false || preg_match('/[\x00-\x1f\x7f]/', $redirect)) {
        http_response_code(400);
        exit('Geçersiz dönüş adresi.');
    }
    if ($action === 'theme') {
        $_SESSION['accessibility_dark'] = !$accessibility_dark;
    } elseif (array_key_exists($action, $accessibility_options)) {
        $_SESSION['accessibility_' . $action] = !$accessibility_enabled[$action];
    } elseif ($action === 'reset') {
        $_SESSION['accessibility_size'] = 'normal';
    } else {
        $size_keys = array_keys($accessibility_sizes);
        $index = array_search($accessibility_size, $size_keys, true);
        $index += $action === 'larger' ? 1 : -1;
        $_SESSION['accessibility_size'] = $size_keys[max(0, min(count($size_keys) - 1, $index))];
    }
    $_SESSION['accessibility_ready'] = true;
    $_SESSION['accessibility_open'] = true;

    header('Location: ' . $redirect . '#accessibility-settings', true, 303);
    exit;
}
