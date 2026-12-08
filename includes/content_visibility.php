<?php

require_once __DIR__ . '/auth.php';

function can_view_group_content(int $group_post_id): bool {
    $stmt = db_connect()->prepare(
        'SELECT gt.id, gt.is_private, gp.user_id, gp.scheduled_at FROM group_posts gp
         JOIN groups_table gt ON gt.id = gp.group_id WHERE gp.id = ? AND gp.deleted_at IS NULL'
    );
    $stmt->execute([$group_post_id]);
    $group = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$group) {
        return false;
    }
    $post = db_connect()->prepare('SELECT 1 FROM group_posts WHERE id = ? AND deleted_at IS NULL AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())');
    $post->execute([$group_post_id]);
    if (!$post->fetchColumn() && !is_admin() && (int)get_current_user_id() !== (int)$group['user_id']) {
        return false;
    }
    if (empty($group['is_private']) || is_admin()) {
        return true;
    }
    $viewer = get_current_user_id();
    if (!$viewer) {
        return false;
    }
    $stmt = db_connect()->prepare('SELECT 1 FROM group_members WHERE group_id = ? AND user_id = ?');
    $stmt->execute([(int)$group['id'], (int)$viewer]);
    return (bool)$stmt->fetchColumn();
}

function can_view_article_content(array $article): bool {
    if (!empty($article['group_post_id']) && !can_view_group_content((int)$article['group_post_id'])) {
        return false;
    }
    if (!empty($article['post_id'])) {
        $post = get_post((int)$article['post_id'], get_current_user_id());
        if (!$post || !empty($post['deleted_at'])) {
            return false;
        }
        if (isset($post['approved']) && !(int)$post['approved']
            && (int)get_current_user_id() !== (int)$article['user_id'] && !is_admin()) {
            return false;
        }
    }
    return true;
}

function can_view_image_content(int $image_id): bool {
    $stmt = db_connect()->prepare('SELECT user_id, group_post_id, post_id FROM user_images WHERE id = ? AND deleted_at IS NULL');
    $stmt->execute([$image_id]);
    $image = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$image) {
        return false;
    }
    if (!can_view_article_content($image)) {
        return false;
    }
    $stmt = db_connect()->prepare(
        'SELECT a.user_id, a.post_id, a.group_post_id FROM article_images ai
         JOIN articles a ON a.id = ai.article_id WHERE ai.image_id = ?'
    );
    $stmt->execute([$image_id]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $article) {
        if (!can_view_article_content($article)) {
            return false;
        }
    }
    return true;
}
