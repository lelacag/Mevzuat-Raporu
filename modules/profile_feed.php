<?php

function get_profile_feed_paginated(int $user_id, ?int $viewer_id, int $page = 1): array {
    if (function_exists('schedule_post_publish_due')) schedule_post_publish_due();
    $limit = 20;
    $viewer = $viewer_id ? get_user($viewer_id) : null;
    $admin = ($viewer['role'] ?? '') === 'admin' ? 1 : 0;
    if (!$admin && $viewer_id && function_exists('get_current_user_id')
        && (int)get_current_user_id() === $viewer_id && function_exists('is_admin')) {
        $admin = is_admin() ? 1 : 0;
    }
    $scheduled = $admin || $viewer_id === $user_id ? 1 : 0;
    $union = "
        SELECT p.id, 'post' AS _type, p.created_at
        FROM posts p JOIN users u ON u.id = p.user_id
        WHERE p.user_id = ? AND p.parent_id IS NULL AND p.deleted_at IS NULL AND u.deleted_at IS NULL
          AND (? = 1 OR p.scheduled_at IS NULL OR p.scheduled_at <= UTC_TIMESTAMP())
        UNION ALL
        SELECT gp.id, 'group_post' AS _type, gp.created_at
        FROM group_posts gp JOIN groups_table g ON g.id = gp.group_id
        WHERE gp.user_id = ? AND gp.deleted_at IS NULL
          AND (? = 1 OR gp.scheduled_at IS NULL OR gp.scheduled_at <= UTC_TIMESTAMP())
          AND (? = 1 OR COALESCE(g.is_private, 0) = 0 OR EXISTS(
              SELECT 1 FROM group_members gm WHERE gm.group_id = g.id AND gm.user_id = ?))
        UNION ALL
        SELECT c.id, 'event_comment' AS _type, c.created_at
        FROM events_comments c JOIN events e ON e.id = c.event_id
        WHERE c.user_id = ? AND c.deleted_at IS NULL
    ";
    $params = [$user_id, $scheduled, $user_id, $scheduled, $admin, $viewer_id ?? 0, $user_id];
    $total = (int)query("SELECT COUNT(*) FROM ($union) profile_items", $params)->fetchColumn();
    $page = max(1, min($page, max(1, (int)ceil($total / $limit))));
    $selected = query(
        "SELECT * FROM ($union) profile_items ORDER BY created_at DESC, _type DESC, id DESC LIMIT ? OFFSET ?",
        array_merge($params, [$limit, ($page - 1) * $limit])
    )->fetchAll(PDO::FETCH_ASSOC);
    $ids = ['post' => [], 'group_post' => [], 'event_comment' => []];
    foreach ($selected as $item) $ids[$item['_type']][] = (int)$item['id'];
    $rows = [
        'post' => array_column(get_user_posts($user_id, $limit, $viewer_id, $ids['post']), null, 'id'),
        'group_post' => array_column(get_user_group_posts($user_id, $limit, $viewer_id, $ids['group_post']), null, 'id'),
        'event_comment' => [],
    ];
    if ($ids['event_comment']) {
        $ph = implode(',', array_fill(0, count($ids['event_comment']), '?'));
        $comments = query(
            "SELECT c.*, u.username, u.is_premium, e.title AS event_title,
                (SELECT COUNT(*) FROM events_comments ec WHERE ec.parent_id = c.id AND ec.deleted_at IS NULL) AS replies_count
             FROM events_comments c JOIN users u ON u.id = c.user_id JOIN events e ON e.id = c.event_id
             WHERE c.id IN ($ph) AND c.user_id = ? AND c.deleted_at IS NULL",
            array_merge($ids['event_comment'], [$user_id])
        )->fetchAll(PDO::FETCH_ASSOC);
        $rows['event_comment'] = array_column($comments, null, 'id');
    }
    $items = [];
    foreach ($selected as $item) {
        $row = $rows[$item['_type']][$item['id']] ?? null;
        if ($row === null) continue; // A post can be deleted between selection and hydration.
        $row['_type'] = $item['_type'];
        $items[] = $row;
    }
    return ['posts' => $items, 'total' => $total, 'page' => $page, 'has_prev' => $page > 1, 'has_next' => $page * $limit < $total];
}
