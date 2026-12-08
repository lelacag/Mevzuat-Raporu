<?php
// tests module
function get_test_result_for_score(array $test, int $sum): array {
    $result_out = null;
    $last_out = '';
    foreach ($test['thresholds'] as $threshold) {
        $last_out = $threshold['out_text'] ?? '';
        if ($sum <= (int)($threshold['value'] ?? 0)) {
            $result_out = $last_out;
            break;
        }
    }
    return ['sum' => $sum, 'out' => $result_out ?? ($last_out ?: 'Sonuç bulunamadı.')];
}

/**
 * Signed-in results belong to the account, not to the current browser session.
 */
function get_user_test_result(array $test, $user_id): ?array {
    if (!$user_id) {
        return $_SESSION['test_results'][$test['id']] ?? null;
    }

    $stmt = db_connect()->prepare(
        'SELECT sum_points FROM test_attempts WHERE test_id = ? AND user_id = ? ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([(int)$test['id'], (int)$user_id]);
    $attempt = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$attempt) {
        return null;
    }
    return get_test_result_for_score($test, (int)$attempt['sum_points']);
}

function create_test_result_share_token(int $test_id, int $score, ?int $user_id): string {
    require_once __DIR__ . '/../includes/crypto.php';
    $key = hash_hmac('sha256', 'tahlil-result-share-v1', URL_SESSION_SECRET, true);
    $payload = $test_id . ':' . $score . ($user_id ? ':' . $user_id : '');
    return rtrim(strtr(encrypt_data_gcm($payload, $key), '+/', '-_'), '=');
}

function read_test_result_share_token(string $token, int $test_id): ?array {
    if (!preg_match('/\A[A-Za-z0-9_-]{40,120}\z/', $token)) {
        return null;
    }

    require_once __DIR__ . '/../includes/crypto.php';
    $key = hash_hmac('sha256', 'tahlil-result-share-v1', URL_SESSION_SECRET, true);
    try {
        $payload = decrypt_data_gcm(strtr($token, '-_', '+/'), $key);
    } catch (InvalidArgumentException | RuntimeException $error) {
        return null;
    }

    if (!preg_match('/\A([0-9]+):(-?[0-9]+)(?::([1-9][0-9]*))?\z/', $payload, $parts) || $parts[1] !== (string)$test_id) {
        return null;
    }
    return ['score' => (int)$parts[2], 'user_id' => isset($parts[3]) ? (int)$parts[3] : null];
}

if (!function_exists('init_test_db')) {
    function init_test_db() {
        // placeholder for a test database initialization helper
        return false;
    }
}

if (!function_exists('cleanup_test_data')) {
    function cleanup_test_data() {
        // placeholder for removing test-generated data
        return true;
    }
}
