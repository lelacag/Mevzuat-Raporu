<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

if (!community_cards_enabled()) {
    http_response_code(404);
    exit;
}
$id = (int)($_GET['id'] ?? 0);
$card = community_card_get($pdo, $id, get_current_user_id(), is_admin());
if (!$card || empty($card['image_mime'])) {
    http_response_code(404);
    exit;
}
$stmt = $pdo->prepare('SELECT image_data FROM community_cards WHERE id = ?');
$stmt->execute([$id]);
$data = $stmt->fetchColumn();
if (!is_string($data) || $data === '' || !in_array($card['image_mime'], ['image/jpeg', 'image/png'], true)) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . $card['image_mime']);
header('Content-Length: ' . strlen($data));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
echo $data;
