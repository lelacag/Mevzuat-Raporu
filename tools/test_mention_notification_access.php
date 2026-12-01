<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function get_user($id) {
    return [
        1 => ['role' => 'user'], 2 => ['role' => 'user'], 3 => ['role' => 'admin'],
        4 => ['role' => 'user'], 5 => ['role' => 'user'], 6 => ['role' => 'user'],
    ][$id] ?? false;
}
function get_user_roles($id) { return $id === 4 ? [['key' => 'superadmin']] : []; }
function is_user_premium($id) { return $id === 5; }
function is_group_member($groupId, $userId) { return $groupId === 7 && $userId === 1; }
function create_notification($user, $type, $actor, $postId, $target) {
    $GLOBALS['notifications'][] = [$user, $type, $actor, $postId, $target];
}
require __DIR__ . '/../modules/mentions.php';

$mentions = array_map(fn($id) => ['user_id' => $id], [1, 1, 2, 3, 4, 5, 6, 8, null]);
$GLOBALS['notifications'] = [];
notify_confirmed_mentions($mentions, 6, 'group', '/group/7/post/10#comment-11', 7, true);
$recipients = array_column($GLOBALS['notifications'], 0);
if ($recipients !== [1, 3, 4]) throw new RuntimeException('Private group access or deduplication failed');
foreach ($GLOBALS['notifications'] as $notification) {
    if ($notification !== [$notification[0], 'mention', 6, null, '/group/7/post/10#comment-11']) {
        throw new RuntimeException('Incorrect group notification target');
    }
}

$GLOBALS['notifications'] = [];
notify_confirmed_mentions($mentions, 6, 'event', '/event/15#comment-12');
if (array_column($GLOBALS['notifications'], 0) !== [3, 4, 5]) {
    throw new RuntimeException('Event premium/admin access check failed');
}

$GLOBALS['notifications'] = [];
notify_confirmed_mentions($mentions, 6, 'group', '/group/7/post/10', 7, false);
if (array_column($GLOBALS['notifications'], 0) !== [1, 2, 3, 4, 5]) {
    throw new RuntimeException('Public group access check failed');
}
echo "PASS: mention notifications respect access, deleted users, self-mentions, and duplicate mentions\n";
