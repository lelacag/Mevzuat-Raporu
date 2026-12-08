<?php

function get_post_gallery_photos(PDO $pdo, int $post_id, int $owner_id, bool $is_group): array {
    $parent_column = $is_group ? 'group_post_id' : 'post_id';
    $stmt = $pdo->prepare(
        "SELECT id FROM user_images
         WHERE $parent_column = ? AND user_id = ? AND deleted_at IS NULL
         ORDER BY id ASC LIMIT 4"
    );
    $stmt->execute([$post_id, $owner_id]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}