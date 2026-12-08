<?php

function enqueue_group_post_emails(int $post_id): void {
    if (!defined('MAIL_ENABLED') || !MAIL_ENABLED) {
        return;
    }

    try {
        query(
            'INSERT INTO group_post_email_queue (post_id, user_id, available_at)
             SELECT DISTINCT gp.id, u.id, COALESCE(gp.scheduled_at, UTC_TIMESTAMP())
             FROM group_posts gp
             JOIN group_members gm ON gm.group_id = gp.group_id
             JOIN users u ON u.id = gm.user_id
             WHERE gp.id = ? AND gp.deleted_at IS NULL AND u.id <> gp.user_id
               AND u.deleted_at IS NULL AND u.email_verified = 1 AND u.email <> \'\'
               AND u.notify_by_email = 1 AND u.notify_on_group_post = 1',
            [$post_id]
        );
    } catch (PDOException $e) {
        error_log("[GROUP_POST_EMAIL] Could not queue post {$post_id}: " . $e->getMessage());
    }
}

/** Call from a single worker holding the database advisory lock. */
function deliver_group_post_emails(): array {
    $pending = query(
        'SELECT post_id, user_id, attempts FROM group_post_email_queue
         WHERE available_at <= UTC_TIMESTAMP()
         ORDER BY available_at, post_id, user_id
         LIMIT 50'
    )->fetchAll(PDO::FETCH_ASSOC);
    $stats = ['sent' => 0, 'failed' => 0, 'skipped' => 0];

    foreach ($pending as $job) {
        $key = [$job['post_id'], $job['user_id']];
        // Check membership and preferences immediately before delivery, including for private groups.
        $recipient = query(
            'SELECT u.email, g.slug
             FROM group_posts gp
             JOIN groups_table g ON g.id = gp.group_id
             JOIN users u ON u.id = ?
             WHERE gp.id = ? AND gp.deleted_at IS NULL AND u.id <> gp.user_id
               AND (gp.scheduled_at IS NULL OR gp.scheduled_at <= UTC_TIMESTAMP())
               AND u.deleted_at IS NULL AND u.email_verified = 1 AND u.email <> \'\'
               AND u.notify_by_email = 1 AND u.notify_on_group_post = 1
               AND EXISTS (SELECT 1 FROM group_members gm WHERE gm.group_id = gp.group_id AND gm.user_id = u.id)',
            [$job['user_id'], $job['post_id']]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$recipient) {
            $stats['skipped']++;
        } else {
            $post_url = full_url(group_post_url($recipient['slug'], $job['post_id']));
            $settings_url = full_url(profile_settings_tab_url('notifications'));
            $sent = send_email(
                $recipient['email'],
                SITE_NAME . ' - Yeni grup gönderisi',
                "Üyesi olduğunuz bir grupta yeni bir gönderi paylaşıldı.\n\n"
                . "Gönderiyi görüntüle: {$post_url}\n\nBildirim tercihleri: {$settings_url}"
            );
            if ($sent) {
                $stats['sent']++;
            } else {
                $stats['failed']++;
                $attempts = (int)$job['attempts'] + 1;
                error_log("[GROUP_POST_EMAIL] Send failed for post {$job['post_id']}, user {$job['user_id']} (attempt {$attempts}/3)");
                if ($attempts < 3) {
                    query(
                        'UPDATE group_post_email_queue SET attempts = ?, available_at = ? WHERE post_id = ? AND user_id = ?',
                        [$attempts, gmdate('Y-m-d H:i:s', time() + 600), ...$key]
                    );
                    continue;
                }
            }
        }

        query('DELETE FROM group_post_email_queue WHERE post_id = ? AND user_id = ?', $key);
    }
    return $stats;
}
