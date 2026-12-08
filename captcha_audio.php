<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/captcha.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

$token = $_GET['token'] ?? null;
$data = get_active_captcha_data($token);
if ($data === false) {
    http_response_code(404);
    exit('Güvenlik kodu bulunamadı veya süresi doldu.');
}
if (!check_rate_limit('captcha_audio', hash('sha256', $token), 15, CAPTCHA_STORE_TTL)) {
    http_response_code(429);
    header('Retry-After: ' . CAPTCHA_STORE_TTL);
    exit('Çok fazla ses isteği. Lütfen yeni bir kod alın.');
}

$answer = $data['answer'] ?? null;
if (!is_string($answer) || !preg_match('/\A[a-z]{6}\z/', $answer)) {
    error_log('[CAPTCHA] Invalid stored audio challenge');
    http_response_code(500);
    exit('Sesli doğrulama oluşturulamadı.');
}
$engine = captcha_audio_engine();
if (!captcha_audio_available($engine)) {
    error_log('[CAPTCHA] Offline audio engine is unavailable');
    http_response_code(503);
    exit('Sesli doğrulama şu anda kullanılamıyor.');
}

$language = $engine['language'];
$spoken = captcha_audio_spoken_text($answer, $language);
$command = [$engine['executable'], '-v', $language, '-s', '125', '--stdout', '--stdin'];
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$process = proc_open(
    $command,
    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
    $pipes,
    null,
    ['PATH' => '/usr/bin:/bin', 'LANG' => 'C.UTF-8']
);
if (!is_resource($process)) {
    error_log('[CAPTCHA] Unable to start offline audio engine');
    http_response_code(503);
    exit('Sesli doğrulama şu anda kullanılamıyor.');
}
$written = fwrite($pipes[0], $spoken);
fclose($pipes[0]);
$audio = stream_get_contents($pipes[1], 2097153);
fclose($pipes[1]);
stream_get_contents($pipes[2]);
fclose($pipes[2]);
$status = proc_close($process);
if ($written !== strlen($spoken) || $status !== 0 || !is_string($audio) || strlen($audio) > 2097152
    || strlen($audio) < 44 || substr($audio, 0, 4) !== 'RIFF'
    || substr($audio, 8, 4) !== 'WAVE' || substr($audio, 36, 4) !== 'data') {
    error_log('[CAPTCHA] Offline audio generation failed; exit status ' . $status);
    http_response_code(503);
    exit('Sesli doğrulama oluşturulamadı.');
}

$audio = substr_replace($audio, pack('V', strlen($audio) - 8), 4, 4);
$audio = substr_replace($audio, pack('V', strlen($audio) - 44), 40, 4);
header('Content-Type: audio/wav');
header('Content-Length: ' . strlen($audio));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
echo $audio;
