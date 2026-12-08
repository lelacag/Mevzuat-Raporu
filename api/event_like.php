<?php
require_once __DIR__ . '/../includes/auth.php';

$user_id = (int)get_current_user_id();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
if (!$user_id || (!is_admin() && !is_user_premium($user_id))) {
    http_response_code(403);
    exit;
}
require_csrf();
$event_id = (int)($_POST['event_id'] ?? 0);
$db = db_connect();
$db->beginTransaction();
try {
    $event_query = $db->prepare('SELECT id, title FROM events WHERE id = ? FOR UPDATE');
    $event_query->execute([$event_id]);
    $event = $event_query->fetch(PDO::FETCH_ASSOC);
    if (!$event) {
        $db->rollBack();
        http_response_code(404);
        exit;
    }
    $delete = $db->prepare('DELETE FROM event_likes WHERE event_id = ? AND user_id = ?');
    $delete->execute([$event_id, $user_id]);
    if (!$delete->rowCount()) {
        $db->prepare('INSERT INTO event_likes (event_id, user_id) VALUES (?, ?)')->execute([$event_id, $user_id]);
    }
    $db->commit();
} catch (Throwable $error) {
    if ($db->inTransaction()) $db->rollBack();
    throw $error;
}
$return_url = ($_POST['return_to'] ?? '') === 'list' ? events_url() : event_view_url($event_id, $event['title']);
header('Location: ' . $return_url . '#event-' . $event_id, true, 303);
exit;