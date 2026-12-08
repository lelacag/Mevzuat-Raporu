<?php
// Expects $reshare_type and $reshare_id.
if (!function_exists('get_external_reshare_meta')) return;
$reshare_viewer = get_current_user_id();
$reshare_action = [
    'viewer' => $reshare_viewer,
    'meta' => get_external_reshare_meta($reshare_type, (int)$reshare_id, $reshare_viewer ? (int)$reshare_viewer : null),
    'source_type' => $reshare_type,
    'id' => (int)$reshare_id,
    'quote_url' => BASE_PATH . '/quote_post.php?type=' . rawurlencode($reshare_type) . '&id=' . (int)$reshare_id,
];
require __DIR__ . '/reshare-menu.php';
unset($reshare_action, $reshare_viewer);
