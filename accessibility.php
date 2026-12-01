<?php
require_once __DIR__ . '/includes/auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['accessibility_action'])) {
    http_response_code(405);
    header('Allow: POST');
    exit('Bu işlem için POST isteği gereklidir.');
}

define('ACCESSIBILITY_SETTINGS_REQUEST', true);
require __DIR__ . '/includes/accessibility.php';
