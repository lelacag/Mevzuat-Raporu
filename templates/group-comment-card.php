<?php
/**
 * Group Comment Card Template - Displays a single comment with threaded replies
 * Soft-deleted comments remain as placeholders when they have nested replies.
 */
$comment = isset($comment) ? $comment : null;
if (!$comment || !is_array($comment)) {
    return;
}

$comment_id = (int)($comment['id'] ?? 0);
$group_post_id = (int)($comment['post_id'] ?? ($_GET['id'] ?? 0));
$author_username = $comment['username'] ?? '';
$content = $comment['content'] ?? '';
$created_at = format_time($comment['created_at'] ?? null);
$likes_count = (int)($comment['likes_count'] ?? 0);
$user_id = get_current_user_id();
$is_liked = isset($comment['user_liked']) ? (bool)$comment['user_liked'] : false;
$depth = (int)($comment['depth'] ?? 0);
$nested_comments = $comment['replies'] ?? [];
$csrf_token = generate_csrf_token();
$max_depth = 5;
$is_deleted = !empty($comment['deleted_at']);
$is_admin = function_exists('is_admin') && is_admin();
$has_child_replies = !empty($nested_comments) && is_array($nested_comments);
$commenter = (!$is_deleted && !empty($comment['user_id'])) ? get_user((int)$comment['user_id']) : null;
?>

<div class="comment-thread">
    <div class="comment-item<?= $is_deleted ? ' comment-deleted' : '' ?>" id="group-comment-<?= $comment_id ?>">
        <div class="comment-header">
            <?php if ($is_deleted): ?>
                <span class="comment-author comment-author-deleted gc-author">@silinmiş</span>
            <?php else: ?>
                <div class="group-comment-author-row">
                    <?= render_user_avatar($commenter ?: ['username' => $author_username, 'profile_image' => $comment['profile_image'] ?? null], 40, 'group-comment-avatar', false) ?>
                    <a href="<?= profile_url($author_username) ?>" class="comment-author gc-author">@<?= htmlspecialchars($author_username) ?></a>
                </div>
            <?php endif; ?>
            <span class="comment-time"><?= $created_at ?></span>
            <?php if ($is_deleted): ?>
                <span class="deleted-badge">Silindi</span>
            <?php endif; ?>
            <?php if ($depth > 0): ?>
                <span class="reply-label">↳ yanıt</span>
            <?php endif; ?>
        </div>

        <div class="comment-content">
            <?php if ($is_deleted): ?>
                <div class="deleted-notice">Bu yanıt silinmiştir.</div>
            <?php else: ?>
                <?= nl2br(linkify_mentions($content, function_exists('content_mention_resolution') ? content_mention_resolution('group_comment', $comment_id, $content) : null)) ?>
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
                    <form method="POST" action="<?= BASE_PATH ?>/api/group_comment_like.php" class="action-form">
                        <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                        <input type="hidden" name="comment_id" value="<?= $comment_id ?>">
                        <input type="hidden" name="post_id" value="<?= $group_post_id ?>">
                        <input type="hidden" name="referer" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? '') ?>">
                        <button type="submit" class="action-btn like-btn <?= $is_liked ? 'liked' : '' ?>" title="Beğen: <?= $likes_count ?>" aria-label="Beğen: <?= $likes_count ?>" aria-pressed="<?= $is_liked ? 'true' : 'false' ?>">
                            <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#heart"></use></svg>
                            <span class="post-action-count"><?= $likes_count ?></span>
                        </button>
                    </form>

                    <?php if ($depth < $max_depth): ?>
                        <a href="<?= BASE_PATH ?>/group_comment_reply.php?comment_id=<?= $comment_id ?>&post_id=<?= $group_post_id ?>" class="action-btn reply-btn" title="Yanıtla" aria-label="Yanıtla">
                            <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#reply"></use></svg>
                        </a>
                    <?php endif; ?>
                    <?php $reshare_type = 'group_comment'; $reshare_id = $comment_id; require __DIR__ . '/reshare-source-actions.php'; ?>

                    <?php if ($user_id == ($comment['user_id'] ?? 0) || $is_admin): ?>
                        <a href="<?= BASE_PATH ?>/group_comment_edit.php?id=<?= $comment_id ?>&post_id=<?= $group_post_id ?>" class="action-btn edit-btn" title="Düzenle" aria-label="Düzenle">
                            <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#edit"></use></svg>
                        </a>
                        <a href="<?= BASE_PATH ?>/group_comment_delete_confirm.php?id=<?= $comment_id ?>&post_id=<?= $group_post_id ?>" class="action-btn delete-btn" title="Sil" aria-label="Sil">
                            <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#delete"></use></svg>
                        </a>
                    <?php else: ?>
                        <form method="POST" action="<?= BASE_PATH ?>/api/report.php" class="action-form">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                            <input type="hidden" name="target_type" value="group_comment">
                            <input type="hidden" name="target_id" value="<?= $comment_id ?>">
                            <input type="hidden" name="reason" value="spam">
                            <input type="hidden" name="referer" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? '') ?>">
                            <button type="submit" class="action-btn report-btn" title="Bildir" aria-label="Bildir">
                                <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#report"></use></svg>
                            </button>
                        </form>
                    <?php endif; ?>
                <?php elseif ($is_admin): ?>
                    <a href="<?= BASE_PATH ?>/group_comment_delete_confirm.php?id=<?= $comment_id ?>&post_id=<?= $group_post_id ?>" class="action-btn delete-btn" title="Sil" aria-label="Sil">
                        <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#delete"></use></svg>
                    </a>
                <?php endif; ?>
            <?php else: ?>
                <?php if (!$is_deleted): ?>
                    <a href="<?= BASE_PATH ?>/giris" class="action-btn" title="Beğen: <?= $likes_count ?>" aria-label="Beğen: <?= $likes_count ?>"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#heart"></use></svg> <span class="post-action-count"><?= $likes_count ?></span></a>
                    <a href="<?= BASE_PATH ?>/giris" class="action-btn" title="Yanıtla" aria-label="Yanıtla"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#reply"></use></svg></a>
                    <?php $reshare_type = 'group_comment'; $reshare_id = $comment_id; require __DIR__ . '/reshare-source-actions.php'; ?>
                    <a href="<?= BASE_PATH ?>/giris" class="action-btn" title="Bildir" aria-label="Bildir"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#report"></use></svg></a>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($has_child_replies): ?>
        <div class="comment-replies">
            <?php foreach ($nested_comments as $nested_comment): ?>
                <?php if ($is_deleted && empty($nested_comment['deleted_at'])): ?>
                    <div class="deleted-parent-indicator">Bu yanıt, silinmiş bir yanıta verilmiştir.</div>
                <?php endif; ?>
                <?php
                $__saved_comment = $comment;
                $__saved_is_deleted = $is_deleted;
                $comment = $nested_comment;
                require __DIR__ . '/group-comment-card.php';
                $comment = $__saved_comment;
                $is_deleted = $__saved_is_deleted;
                unset($__saved_comment, $__saved_is_deleted);
                ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
