<?php
/** Run: php tools/test_captcha_accessibility.php */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('CAPTCHA_STORE_TTL', 300);
define('CAPTCHA_MIN_SECONDS', 0);
define('CAPTCHA_MAX_ATTEMPTS', 2);
define('BASE_PATH', '');

function query($sql, $params = []) {
    if (str_starts_with($sql, 'CREATE TABLE IF NOT EXISTS captcha_')
        || str_starts_with($sql, 'INSERT INTO captcha_generations')
        || str_starts_with($sql, 'INSERT INTO captcha_store')) {
        return null;
    }
    if (str_starts_with($sql, 'SELECT payload')) {
        return new class($GLOBALS['captcha_fixture'] ?? null) {
            public function __construct(private $row) {}
            public function fetch($mode) { return $this->row; }
        };
    }
    if (str_starts_with($sql, 'DELETE FROM captcha_store')) {
        $GLOBALS['captcha_fixture'] = null;
        return null;
    }
    throw new RuntimeException('Unexpected fixture query');
}
function get_client_ip() { return '0.0.0.0'; }
function full_url($path) { return $path; }
function invite_url() { return '/davet-et'; }
function check_captcha($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

require __DIR__ . '/../includes/captcha.php';
$token = str_repeat('a', 32);
$data = ['token' => $token, 'answer' => 'abcdef', 'time' => time(), 'attempts' => 0];
check_captcha(captcha_audio_spoken_text('aqwxiz', 'tr') === "a; ku; duble ve; iks; i; ze.\n", 'Turkish audio spells all letter names in order');
check_captcha(captcha_audio_spoken_text('hkhakh', 'tr') === "he; ke; he; a; ke; he.\n", 'Turkish audio uses distinct H and K letter names in order');
check_captcha(captcha_audio_spoken_text('aqwxiz', 'en') === "a, q, w, x, i, z.\n", 'English audio spells the same answer');
for ($i = 0; $i < 100; $i++) {
    $words = generate_captcha_words();
    check_captcha(count($words) === 4, 'Generates four CAPTCHA words');
    foreach ($words as $word) {
        check_captcha((bool)preg_match('/\A[a-pr-vyz]{6}\z/', $word), 'Generated codes exclude Q, W and X');
    }
}
$_SESSION = ['captcha_data' => $data];
check_captcha(get_active_captcha_data($token) === $data, 'Active session challenge is available');
check_captcha(get_active_captcha_data($token . 'x') === false, 'Malformed token is rejected');
$_SESSION['captcha_data']['time'] = time() - CAPTCHA_STORE_TTL - 1;
check_captcha(get_active_captcha_data($token) === false, 'Expired session challenge is rejected');

$_SESSION = [];
$GLOBALS['captcha_fixture'] = [
    'payload' => base64_encode(serialize($data)),
    'expires_at' => date('Y-m-d H:i:s', time() + CAPTCHA_STORE_TTL),
];
check_captcha(get_active_captcha_data($token) === $data, 'Cookie-free challenge uses the stored token');
check_captcha(verify_captcha('abcdef', $token)['valid'] === true, 'Audio and image use the existing answer verification');
check_captcha(get_active_captcha_data($token) === false, 'Verified challenge cannot be replayed');

$lang = ['captcha_instruction' => 'Enter the code'];
foreach ([null, 'Incorrect code <test>'] as $error) {
    ob_start();
    render_captcha($error);
    $html = ob_get_clean();
    check_captcha(!str_contains($html, '<link'), 'CAPTCHA does not emit stylesheets in the body');
    check_captcha(str_contains($html, 'aria-invalid="' . ($error === null ? 'false' : 'true') . '"'), 'CAPTCHA exposes its validation state');
    check_captcha(str_contains($html, 'aria-describedby="captcha-error"') === ($error !== null), 'Only invalid CAPTCHA input references an error');
    if ($error !== null) {
        check_captcha(str_contains($html, 'id="captcha-error"') && str_contains($html, 'Incorrect code &lt;test&gt;'), 'CAPTCHA error exists and is escaped');
    }
}

echo "PASS: CAPTCHA accessibility token and verification\n";
