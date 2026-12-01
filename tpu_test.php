<?php
require_once __DIR__ . '/includes/maintenance_auth.php';
function safe($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
$action = $_POST['action'] ?? $_GET['action'] ?? '';
if (!is_string($action) || !in_array($action, ['', 'set', 'reset'], true)) {
    error_log('[MAINTENANCE] Invalid TPU action');
    http_response_code(400);
    exit('Invalid action.');
}
if ($action !== '') {
    $fields = ['action' => $action];
    if ($action === 'set') {
        $value = $_POST['value'] ?? $_GET['value'] ?? null;
        if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false || $value === null) {
            error_log('[MAINTENANCE] Invalid TPU count');
            http_response_code(400);
            exit('Invalid count.');
        }
        $fields['value'] = (string)$value;
    }
    maintenance_require_post($fields);
}
foreach (['tpu_limit_set_count', 'tpu_limit_reset_count', 'tpu_limit_counter_file', 'tpu_limit_get_count'] as $helper) {
    if (!function_exists($helper)) {
        error_log('[MAINTENANCE] TPU quota helpers are unavailable');
        http_response_code(503);
        exit('TPU quota helpers are unavailable.');
    }
}
if ($action === 'set') {
    tpu_limit_set_count((int)$_POST['value']);
}
if ($action === 'reset') {
    tpu_limit_reset_count();
    @unlink(__DIR__ . '/tmp/MAINTENANCE');
}
$file = tpu_limit_counter_file();
$count = tpu_limit_get_count();
$limit = TPU_REQUEST_LIMIT;
$host = $_SERVER['HTTP_HOST'] ?? '';
header('Content-Type: text/plain');
echo "FILE={$file}\nCOUNT={$count}\nLIMIT={$limit}\n";
if (!empty($host)) echo "HOST={$host}\n";
?>