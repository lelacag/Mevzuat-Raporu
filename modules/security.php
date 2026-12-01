<?php
// security module — stable per-session CSRF token
// One token is issued per session and reused across forms on the same page.
// A single-use rotating pool was previously used here; it broke multi-form
// pages (timeline composer + follow buttons) once the pool overflowed or a
// token was consumed. Tokens still rotate on login via session_regenerate_id.

if (!function_exists('generate_csrf_token')) {
    function generate_csrf_token() {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            try {
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            } catch (Exception $e) {
                $_SESSION['csrf_token'] = bin2hex(openssl_random_pseudo_bytes(32));
            }
        }
        // Keep a small compatibility list for tokens already rendered before this fix.
        if (!isset($_SESSION['csrf_tokens']) || !is_array($_SESSION['csrf_tokens'])) {
            $_SESSION['csrf_tokens'] = [];
        }
        if (!in_array($_SESSION['csrf_token'], $_SESSION['csrf_tokens'], true)) {
            $_SESSION['csrf_tokens'][] = $_SESSION['csrf_token'];
            if (count($_SESSION['csrf_tokens']) > 5) {
                $_SESSION['csrf_tokens'] = array_slice($_SESSION['csrf_tokens'], -5);
            }
        }
        return $_SESSION['csrf_token'];
    }
}

if (!function_exists('verify_csrf_token')) {
    function verify_csrf_token($token) {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        if (empty($token) || !is_string($token)) {
            return false;
        }

        // Primary: stable session token (not single-use)
        if (!empty($_SESSION['csrf_token']) && is_string($_SESSION['csrf_token'])
            && hash_equals($_SESSION['csrf_token'], $token)) {
            return true;
        }

        // Accept any still-valid tokens from the compatibility pool (do not burn them)
        if (!empty($_SESSION['csrf_tokens']) && is_array($_SESSION['csrf_tokens'])) {
            foreach ($_SESSION['csrf_tokens'] as $stored) {
                if (is_string($stored) && hash_equals($stored, $token)) {
                    return true;
                }
            }
        }

        // Cookie-less / URL-session clients: validate signed sid instead
        if (!empty($GLOBALS['url_session_user_id'])) {
            $sid = $_REQUEST['sid'] ?? '';
            $sid = preg_replace('/[^A-Za-z0-9._-]/', '', (string)$sid);
            if ($sid === '') {
                return false;
            }
            try {
                $uid = null;
                if (function_exists('validate_compact_stateless_token')) {
                    $uid = validate_compact_stateless_token($sid);
                }
                if (!$uid && function_exists('validate_stateless_url_token')) {
                    $uid = validate_stateless_url_token($sid);
                }
                return $uid && (int)$uid === (int)$GLOBALS['url_session_user_id'];
            } catch (Exception $e) {
                return false;
            }
        }

        return false;
    }
}

if (!function_exists('validate_referer')) {
    function validate_referer($referer, $default = null, $require_admin = false) {
        if ($default === null) {
            $default = $require_admin ? BASE_PATH . '/admin/index.php' : home_url();
        }

        if (empty($referer)) return $default;

        $host = $_SERVER['HTTP_HOST'] ?? '';
        $path = $referer;
        $p = parse_url($referer);
        if (isset($p['host'])) {
            if ($p['host'] !== $host) return $default;
            $path = $p['path'] ?? '/';
            if (!empty($p['query'])) $path .= '?' . $p['query'];
        }

        if ($path === '' || $path[0] !== '/') $path = '/' . ltrim($path, '/');
        $allowed_base = rtrim(BASE_PATH, '/');

        if (strpos($path, $allowed_base) === 0) {
            if ($require_admin && strpos($path, '/admin') === false) return $default;
            return $path;
        }

        if ($require_admin) {
            if (strpos($path, '/admin') === 0) return $path;
            return $default;
        }

        if ($path[0] === '/') return $path;
        return $default;
    }
}

if (!function_exists('sanitize_input')) {
    function sanitize_input($input) {
        return htmlspecialchars(trim((string)$input), ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('require_csrf')) {
    function require_csrf() {
        $token = $_POST['csrf_token'] ?? '';
        if (verify_csrf_token($token)) {
            return;
        }
        http_response_code(403);
        if (!empty($_SESSION)) {
            $_SESSION['flash'] = 'Geçersiz veya süresi dolmuş istek (CSRF). Lütfen tekrar deneyin.';
        }
        $back = $_SERVER['HTTP_REFERER'] ?? (defined('BASE_PATH') ? BASE_PATH . '/index.php' : '/index.php');
        header('Location: ' . $back);
        exit;
    }
}