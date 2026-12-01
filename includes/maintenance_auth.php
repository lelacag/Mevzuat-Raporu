<?php

require_once __DIR__ . '/auth.php';

header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

// Maintenance tools require a cookie session, never a URL or API token.
if (!is_logged_in() || !is_admin()) {
    error_log('[MAINTENANCE] Access denied');
    http_response_code(403);
    exit('Administrator login required.');
}

function maintenance_require_post(array $fields = []): void {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'GET') {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Confirm maintenance</title>';
        echo '<h1>Confirm maintenance action</h1><p>This action may change application files or data.</p>';
        echo '<form method="post" action="?">';
        $fields['csrf_token'] = generate_csrf_token();
        foreach ($fields as $name => $value) {
            echo '<input type="hidden" name="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8')
                . '" value="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '">';
        }
        echo '<button type="submit">Run maintenance action</button></form></html>';
        exit;
    }
    if ($method !== 'POST') {
        header('Allow: GET, POST');
        http_response_code(405);
        exit('Method not allowed.');
    }
    // Do not allow the application's URL-session fallback to substitute for CSRF.
    $token = $_POST['csrf_token'] ?? null;
    $expected = $_SESSION['csrf_token'] ?? null;
    if (!is_string($token) || !is_string($expected) || $expected === ''
        || !hash_equals($expected, $token) || !verify_csrf_token($token)) {
        error_log('[MAINTENANCE] Invalid CSRF token');
        http_response_code(403);
        exit('Invalid CSRF token.');
    }
    error_log('[MAINTENANCE] Authorized action by user_id=' . (int) get_current_user_id());
}
