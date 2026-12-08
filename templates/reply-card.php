<?php
/**
 * Reply / comment card template (supports nested replies).
 *
 * Callers may pass either:
 * - $reply (top-level loops), or
 * - $post already set to the reply row (nested re-entry).
 *
 * Render in an isolated scope so nested cards cannot overwrite parent actions.
 */
(static function ($post, $highlight_id) {
if (!$post || !is_array($post)) {
    return;
}

$post_id = (int)($post['id'] ?? 0);
$root_post_id = isset($_GET['id']) ? (int)$_GET['id'] : $post_id;
$author_username = $post['username'] ?? '';
$content = $post['content'] ?? '';
$created_at = format_time($post['created_at'] ?? null);
$likes_count = (int)($post['likes_count'] ?? $post['like_count'] ?? 0);
$user_id = get_current_user_id();
$is_liked = $user_id && $post_id ? is_liked($user_id, $post_id) : false;
$depth = (int)($post['depth'] ?? 0);
$replies = $post['replies'] ?? [];
$csrf_token = generate_csrf_token();
$max_depth = 5;

// Soft-deleted reply: keep the node, show deleted indicator
$is_deleted = !empty($post['deleted_at']);
$can_moderate = $user_id && admin_has_perm($user_id, 'moderate_content');
$is_owner = $user_id && $user_id == ($post['user_id'] ?? 0);
$has_child_replies = !empty($replies) && is_array($replies);
?>

<div class="comment-thread comment-thread--indented">
    <div class="comment-item<?= $is_deleted ? ' comment-deleted' : '' ?><?= (isset($highlight_id) && (int)$highlight_id === $post_id) ? ' newly-created' : '' ?>" id="comment-<?= $post_id ?>">
        <div class="comment-header">
            <?php if ($is_deleted): ?>
                <span class="comment-author comment-author-deleted">@silinmiş</span>
            <?php else: ?>
                <a href="<?= profile_url($author_username) ?>" class="comment-author">@<?= htmlspecialchars($author_username) ?></a>
            <?php endif; ?>
            <span class="comment-time"><?= $created_at ?></span>
            <?php if ($is_deleted): ?>
                <span class="deleted-badge">Silindi</span>
            <?php endif; ?>
            <?php if (isset($highlight_id) && (int)$highlight_id === $post_id): ?>
                <span class="highlight-label">Yanıtınız eklendi</span>
            <?php endif; ?>
            <?php if ($depth > 0): ?>
                <span class="reply-label">↳ yanıt</span>
            <?php endif; ?>
        </div>

        <div class="comment-content">
            <?php if ($is_deleted): ?>
                <div class="deleted-notice">Bu yanıt silinmiştir.</div>
            <?php else: ?>
                <?= nl2br(linkify_mentions($content, function_exists('content_mention_resolution') ? content_mention_resolution('post', $post_id, $content) : null)) ?>
            <?php endif; ?>
        </div>

        <?php if ($has_child_replies): ?>
            <div class="reply-status">
                <?php if ($is_deleted): ?>
                    ↳ Bu silinmiş yanıta cevap var
                <?php else: ?>
                    ↳ Bu mesaja cevap var
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="comment-actions comment-icon-actions">
            <?php if ($user_id): ?>
                <?php if (!$is_deleted): ?>
                    <form method="POST" action="<?= BASE_PATH ?>/api/like.php" class="action-form">
                        <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                        <input type="hidden" name="post_id" value="<?= $post_id ?>">
                        <input type="hidden" name="referer" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? '') ?>">
                        <button type="submit" class="action-btn like-btn <?= $is_liked ? 'liked' : '' ?>" title="Beğen: <?= $likes_count ?>" aria-label="Beğen: <?= $likes_count ?>" aria-pressed="<?= $is_liked ? 'true' : 'false' ?>">
                            <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#heart"></use></svg>
                            <span class="post-action-count"><?= $likes_count ?></span>
                        </button>
                    </form>

                    <?php if ($depth < $max_depth): ?>
                        <a href="<?= htmlspecialchars(reply_url($root_post_id, $post_id)) ?>" class="action-btn reply-btn" title="Yanıtla" aria-label="Yanıtla">
                            <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#reply"></use></svg>
                        </a>
                    <?php endif; ?>

                    <?php if ($is_owner): ?>
                        <?php $edit_url = edit_post_url($post_id); ?>
                        <a href="<?= htmlspecialchars($edit_url . (str_contains($edit_url, '?') ? '&' : '?') . 'return_id=' . $root_post_id) ?>" class="action-btn edit-btn" title="Düzenle" aria-label="Düzenle">
                            <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#edit"></use></svg>
                        </a>
                    <?php endif; ?>
                    <?php if ($is_owner || $can_moderate): ?>
                        <a href="<?= BASE_PATH ?>/delete_post_confirm.php?id=<?= $post_id ?>&return_id=<?= (int)$root_post_id ?>" class="action-btn delete-btn" title="Sil" aria-label="Sil">
                            <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#delete"></use></svg>
                        </a>
                    <?php endif; ?>
                    <?php if (!$is_owner): ?>
                        <form method="POST" action="<?= BASE_PATH ?>/api/report.php" class="action-form">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                            <input type="hidden" name="target_type" value="reply">
                            <input type="hidden" name="target_id" value="<?= $post_id ?>">
                            <input type="hidden" name="reason" value="spam">
                            <input type="hidden" name="referer" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? '') ?>">
                            <button type="submit" class="action-btn report-btn" title="Bildir" aria-label="Bildir">
                                <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#report"></use></svg>
                            </button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            <?php else: ?>
                <?php if (!$is_deleted): ?>
                    <a href="<?= BASE_PATH ?>/giris" class="action-btn" title="Beğen: <?= $likes_count ?>" aria-label="Beğen: <?= $likes_count ?>"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#heart"></use></svg> <span class="post-action-count"><?= $likes_count ?></span></a>
                    <a href="<?= BASE_PATH ?>/giris" class="action-btn" title="Yanıtla" aria-label="Yanıtla"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#reply"></use></svg></a>
                    <a href="<?= BASE_PATH ?>/giris" class="action-btn" title="Bildir" aria-label="Bildir"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#report"></use></svg></a>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($has_child_replies): ?>
        <div class="comment-replies">
            <?php foreach ($replies as $nested_reply): ?>
                <?php if ($is_deleted && empty($nested_reply['deleted_at'])): ?>
                    <div class="deleted-parent-indicator">Bu yanıt, silinmiş bir yanıta verilmiştir.</div>
                <?php endif; ?>
                <?php
                $post = $nested_reply;
                require __DIR__ . '/reply-card.php';
                ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
<?php })($post ?? $reply ?? null, $highlight_id ?? null); ?>
