<?php

function reshare_source_types(): array {
    return ['group_post', 'group_comment', 'event', 'event_update', 'event_comment'];
}

/**
 * Returns a preview only when the current viewer may see the source now.
 */
function get_reshare_source(string $type, int $id): ?array {
    if ($id <= 0 || !in_array($type, reshare_source_types(), true)) {
        return null;
    }

    if ($type === 'group_post' || $type === 'group_comment') {
        require_once __DIR__ . '/../includes/content_visibility.php';
        $postId = $id;
        if ($type === 'group_comment') {
            $postId = (int)query('SELECT post_id FROM group_post_comments WHERE id = ? AND deleted_at IS NULL', [$id])->fetchColumn();
        }
        if (!$postId || !can_view_group_content($postId)) {
            return null;
        }
        if ($type === 'group_post') {
            $row = query(
            "SELECT gp.id, gp.user_id, gp.content, gp.created_at, u.username,
                    g.slug, g.name AS title, gp.image_id
             FROM group_posts gp JOIN groups_table g ON g.id = gp.group_id
             JOIN users u ON u.id = gp.user_id
             WHERE gp.id = ? AND gp.deleted_at IS NULL AND u.deleted_at IS NULL
               AND (gp.scheduled_at IS NULL OR gp.scheduled_at <= UTC_TIMESTAMP())",
                [$id]
            )->fetch(PDO::FETCH_ASSOC);
        } else {
            $row = query(
                "SELECT c.id, c.user_id, c.content, c.created_at, u.username,
                        g.slug, g.name AS title
                 FROM group_post_comments c JOIN group_posts gp ON gp.id = c.post_id
                 JOIN groups_table g ON g.id = gp.group_id JOIN users u ON u.id = c.user_id
                 WHERE c.id = ? AND c.deleted_at IS NULL AND gp.deleted_at IS NULL AND u.deleted_at IS NULL
                   AND (gp.scheduled_at IS NULL OR gp.scheduled_at <= UTC_TIMESTAMP())",
                [$id]
            )->fetch(PDO::FETCH_ASSOC);
        }
        if (!$row) {
            return null;
        }
        $row['title_url'] = group_url($row['slug']);
        $row['url'] = group_post_url($row['slug'], $postId);
        if ($type === 'group_post' && !empty($row['image_id'])) {
            require_once __DIR__ . '/../includes/photo_gallery.php';
            $row['photo_ids'] = get_post_gallery_photos(db_connect(), $postId, (int)$row['user_id'], true);
        }
        if ($type === 'group_comment') {
            $row['url'] .= '#group-comment-' . $id;
        }
        return $row;
    }

    $viewer = get_current_user_id();
    if (!is_admin() && (!$viewer || !is_user_premium($viewer))) {
        return null;
    }
    if ($type === 'event') {
        $row = query(
            "SELECT e.id, e.created_by AS user_id, e.description AS content, e.created_at,
                    e.title, u.username, e.cover_image AS image_path
             FROM events e LEFT JOIN users u ON u.id = e.created_by AND u.deleted_at IS NULL
             WHERE e.id = ?",
            [$id]
        )->fetch(PDO::FETCH_ASSOC);
    } elseif ($type === 'event_update') {
        $row = query(
            "SELECT eu.id, eu.author_id AS user_id, eu.content, eu.created_at, eu.image_path,
                    e.id AS event_id, e.title, u.username
             FROM event_updates eu JOIN events e ON e.id = eu.event_id
             LEFT JOIN users u ON u.id = eu.author_id AND u.deleted_at IS NULL
             WHERE eu.id = ?",
            [$id]
        )->fetch(PDO::FETCH_ASSOC);
    } else {
        $row = query(
            "SELECT c.id, c.user_id, c.content, c.created_at, c.image_path,
                    e.id AS event_id, e.title, u.username
             FROM events_comments c JOIN events e ON e.id = c.event_id
             JOIN users u ON u.id = c.user_id
             WHERE c.id = ? AND c.deleted_at IS NULL AND u.deleted_at IS NULL",
            [$id]
        )->fetch(PDO::FETCH_ASSOC);
    }
    if (!$row) {
        return null;
    }
    $eventId = (int)($row['event_id'] ?? $row['id']);
    $row['title_url'] = event_view_url($eventId, $row['title']);
    $row['url'] = $row['title_url'];
    if ($type === 'event_comment') {
        $row['url'] .= '#comment-' . $id;
    } elseif ($type === 'event_update') {
        $row['url'] .= '#update-' . $id;
    }
    return $row;
}

function get_external_reshare_meta(string $type, int $id, ?int $viewer): array {
    $row = query(
        "SELECT SUM(CASE WHEN approved = 1 AND (review_status IS NULL OR review_status <> 'pending')
                     AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP()) THEN 1 ELSE 0 END) AS count,
                MAX(CASE WHEN user_id = ? AND content = '' THEN 1 ELSE 0 END) AS mine
         FROM posts WHERE reshare_source_type = ? AND reshare_source_id = ?
           AND deleted_at IS NULL",
        [$viewer ?? 0, $type, $id]
    )->fetch(PDO::FETCH_ASSOC);
    return ['count' => (int)$row['count'], 'user_reshared' => (bool)$row['mine']];
}

function toggle_external_reshare(int $userId, string $type, int $id): array {
    $pdo = db_connect();
    $pdo->beginTransaction();
    try {
        $user = query('SELECT id, role, suspended_until FROM users WHERE id = ? AND deleted_at IS NULL FOR UPDATE', [$userId])->fetch(PDO::FETCH_ASSOC);
        if (!$user || (!empty($user['suspended_until']) && strtotime($user['suspended_until']) > time())) {
            $pdo->rollBack();
            return ['error' => 'suspended'];
        }
        $existing = query(
            "SELECT id FROM posts WHERE user_id = ? AND reshare_source_type = ?
             AND reshare_source_id = ? AND content = '' AND deleted_at IS NULL LIMIT 1",
            [$userId, $type, $id]
        )->fetchColumn();
        if ($existing) {
            query('UPDATE posts SET deleted_at = UTC_TIMESTAMP() WHERE id = ? AND user_id = ?', [(int)$existing, $userId]);
            $pdo->commit();
            return ['reshared' => false];
        }
        $source = get_reshare_source($type, $id);
        if (!$source) {
            $pdo->rollBack();
            return ['error' => 'not_found'];
        }
        $approved = $user['role'] !== 'rookie' || get_user_top_level_post_count($userId) < (int)ROOKIE_AUTO_APPROVE_POST_COUNT;
        query(
            "INSERT INTO posts (user_id, content, reshare_source_type, reshare_source_id, approved)
             VALUES (?, '', ?, ?, ?)",
            [$userId, $type, $id, $approved ? 1 : 0]
        );
        $newId = (int)insert_id();
        $pdo->commit();
        if ($approved && !empty($source['user_id']) && (int)$source['user_id'] !== $userId) {
            create_notification((int)$source['user_id'], 'reshare', $userId, $newId, post_url($newId));
        }
        return ['reshared' => true, 'approved' => $approved];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
