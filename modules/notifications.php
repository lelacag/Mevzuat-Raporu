<?php
// notifications module — helper functions only
// create_notification() lives in functions_legacy.php (correct schema)

if (!function_exists('notify_thread_reply')) {
    function notify_thread_reply($reply_id) {
        $reply = query(
            "SELECT p.id, p.user_id, p.parent_id
             FROM posts p JOIN users u ON u.id = p.user_id
             WHERE p.id = ? AND p.parent_id IS NOT NULL
               AND p.approved = 1 AND p.deleted_at IS NULL AND u.deleted_at IS NULL
               AND (p.review_status IS NULL OR p.review_status <> 'pending')
               AND (p.scheduled_at IS NULL OR p.scheduled_at <= UTC_TIMESTAMP())",
            [$reply_id]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$reply) {
            return;
        }

        $root = query(
            "WITH RECURSIVE ancestors AS (
                SELECT id, parent_id FROM posts WHERE id = ?
                UNION
                SELECT p.id, p.parent_id FROM posts p JOIN ancestors a ON p.id = a.parent_id
             )
             SELECT p.id, p.deleted_at, p.approved, p.review_status,
                    (p.scheduled_at IS NULL OR p.scheduled_at <= UTC_TIMESTAMP()) AS is_published,
                    u.deleted_at AS author_deleted_at
             FROM ancestors a JOIN posts p ON p.id = a.id JOIN users u ON u.id = p.user_id
             WHERE a.parent_id IS NULL",
            [$reply_id]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$root) {
            throw new RuntimeException('Unable to resolve thread root for reply ' . $reply_id);
        }
        if ($root['deleted_at'] !== null || $root['author_deleted_at'] !== null
            || !$root['approved'] || $root['review_status'] === 'pending' || !$root['is_published']) {
            return;
        }

        $participants = query(
            "WITH RECURSIVE thread AS (
                SELECT id, user_id, parent_id, approved, review_status, deleted_at, scheduled_at
                FROM posts WHERE id = ?
                UNION ALL
                SELECT p.id, p.user_id, p.parent_id, p.approved, p.review_status, p.deleted_at, p.scheduled_at
                FROM posts p JOIN thread t ON p.parent_id = t.id
             )
             SELECT DISTINCT t.user_id FROM thread t JOIN users u ON u.id = t.user_id
             WHERE t.id < ? AND t.user_id <> ? AND t.deleted_at IS NULL
               AND t.approved = 1 AND u.deleted_at IS NULL
               AND (t.review_status IS NULL OR t.review_status <> 'pending')
               AND (t.scheduled_at IS NULL OR t.scheduled_at <= UTC_TIMESTAMP())",
            [$root['id'], $reply_id, $reply['user_id']]
        )->fetchAll(PDO::FETCH_COLUMN);

        $target_url = post_url($root['id']) . '#comment-' . (int)$reply_id;
        foreach ($participants as $participant_id) {
            create_notification($participant_id, 'reply', $reply['user_id'], $reply_id, $target_url);
        }
    }
}

if (!function_exists('deliver_pending_mentions')) {
    function deliver_pending_mentions(PDO $pdo, int $limit = 50): int {
        $readySql = "SELECT q.content_type, q.content_id,
                p.content AS post_content, p.user_id AS post_author,
                gp.content AS group_content, gp.user_id AS group_author,
                g.slug AS group_slug, g.is_private AS group_private, gp.group_id,
                gc.content AS comment_content, gc.user_id AS comment_author, gc.post_id AS comment_post_id,
                cg.slug AS comment_group_slug, cg.is_private AS comment_group_private, cgp.group_id AS comment_group_id
            FROM mention_delivery_queue q
            LEFT JOIN posts p ON q.content_type = 'post' AND p.id = q.content_id
            LEFT JOIN users pu ON pu.id = p.user_id
            LEFT JOIN group_posts gp ON q.content_type = 'group_post' AND gp.id = q.content_id
            LEFT JOIN users gu ON gu.id = gp.user_id
            LEFT JOIN groups_table g ON g.id = gp.group_id
            LEFT JOIN group_post_comments gc ON q.content_type = 'group_comment' AND gc.id = q.content_id
            LEFT JOIN users cu ON cu.id = gc.user_id
            LEFT JOIN group_posts cgp ON cgp.id = gc.post_id
            LEFT JOIN groups_table cg ON cg.id = cgp.group_id
            WHERE ((p.id IS NOT NULL AND p.deleted_at IS NULL AND pu.id IS NOT NULL AND pu.deleted_at IS NULL AND p.approved = 1
                    AND (p.review_status IS NULL OR p.review_status <> 'pending')
                    AND (p.scheduled_at IS NULL OR p.scheduled_at <= UTC_TIMESTAMP()))
                OR (gp.id IS NOT NULL AND gp.deleted_at IS NULL AND gu.id IS NOT NULL AND gu.deleted_at IS NULL AND g.id IS NOT NULL
                    AND (gp.scheduled_at IS NULL OR gp.scheduled_at <= UTC_TIMESTAMP()))
                OR (gc.id IS NOT NULL AND gc.deleted_at IS NULL AND cu.id IS NOT NULL AND cu.deleted_at IS NULL AND cgp.deleted_at IS NULL AND cg.id IS NOT NULL
                    AND (cgp.scheduled_at IS NULL OR cgp.scheduled_at <= UTC_TIMESTAMP())))";
        $limit = max(1, min($limit, 500));
        $jobs = $pdo->query($readySql . " ORDER BY q.content_type, q.content_id LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
        $delivered = 0;
        foreach ($jobs as $job) {
            $params = [$job['content_type'], (int)$job['content_id']];
            $pdo->beginTransaction();
            try {
                $lockSql = 'SELECT 1 FROM mention_delivery_queue WHERE content_type = ? AND content_id = ?';
                if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
                    $lockSql .= ' FOR UPDATE';
                }
                $lock = $pdo->prepare($lockSql);
                $lock->execute($params);
                if (!$lock->fetchColumn()) {
                    $pdo->rollBack();
                    continue;
                }
                $resolutionLock = $pdo->prepare('SELECT 1 FROM mention_resolutions WHERE content_type = ? AND content_id = ?'
                    . ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE'));
                $resolutionLock->execute($params);
                if (!$resolutionLock->fetchColumn()) {
                    throw new RuntimeException('Queued mention resolution is missing');
                }
                $ready = $pdo->prepare($readySql . ' AND q.content_type = ? AND q.content_id = ?');
                $ready->execute($params);
                $row = $ready->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    $pdo->rollBack();
                    continue;
                }

                if ($row['content_type'] === 'post') {
                    $mentions = load_mention_resolution($pdo, 'post', $row['content_id'], $row['post_content']);
                    foreach (array_unique(array_filter(array_column($mentions, 'user_id'))) as $id) {
                        if ((int)$id !== (int)$row['post_author'] && get_user($id)) {
                            create_notification((int)$id, 'mention', (int)$row['post_author'], (int)$row['content_id'], null, true);
                        }
                    }
                } elseif ($row['content_type'] === 'group_post') {
                    $mentions = load_mention_resolution($pdo, 'group_post', $row['content_id'], $row['group_content']);
                    notify_confirmed_mentions($mentions, $row['group_author'], 'group',
                        group_post_url($row['group_slug'], $row['content_id']), $row['group_id'], !empty($row['group_private']));
                } else {
                    $mentions = load_mention_resolution($pdo, 'group_comment', $row['content_id'], $row['comment_content']);
                    notify_confirmed_mentions($mentions, $row['comment_author'], 'group',
                        group_post_url($row['comment_group_slug'], $row['comment_post_id']) . '#comment-' . $row['content_id'],
                        $row['comment_group_id'], !empty($row['comment_group_private']));
                }
                $pdo->prepare('DELETE FROM mention_delivery_queue WHERE content_type = ? AND content_id = ?')->execute($params);
                $pdo->commit();
                $delivered++;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }
        return $delivered;
    }
}

if (!function_exists('mark_notification_read')) {
    function mark_notification_read($notification_id, $user_id = null) {
        if ($user_id !== null) {
            query("UPDATE notifications SET read_at = NOW() WHERE id = ? AND user_id = ?", [$notification_id, $user_id]);
        } else {
            query("UPDATE notifications SET read_at = NOW() WHERE id = ?", [$notification_id]);
        }
    }
}

if (!function_exists('get_notifications_for_user')) {
    function get_notifications_for_user($user_id, $limit = 50) {
        $stmt = query("SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT ?", [$user_id, $limit]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
