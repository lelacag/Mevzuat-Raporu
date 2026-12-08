<?php
// Render an event comment as a feed post-card (used on main/profile feed)
// Expects $item['data'] to contain the event comment row with event_title
if (empty($item) || empty($item['data'])) return;
$cm = $item['data'];
if (!empty($cm['deleted_at'])) return;
$direct_link = event_view_url((int)$cm['event_id'], $cm['event_title'] ?? '') . '#comment-' . (int)$cm['id'];
?>
<article class="post-card event-comment-feed">
    <div class="post-card-header">
        <div class="post-card-meta-row">
            <a href="<?= profile_url($cm['username'] ?? '') ?>" class="post-card-username">@<?= htmlspecialchars($cm['username'] ?? '') ?></a>
            <div class="post-card-time">· <?= date('d.m.Y H:i', strtotime($cm['created_at'])) ?></div>
        </div>
        <div class="post-card-meta-row">
            <a href="<?= htmlspecialchars(event_view_url((int)$cm['event_id'], $cm['event_title'] ?? '')) ?>" class="post-card-username">📅 <?= htmlspecialchars($cm['event_title'] ?? 'Etkinlik') ?></a>
        </div>
    </div>

    <div class="post-card-content">
        <?php $comment_content = $cm['content'] ?? ''; $comment_mentions = function_exists('content_mention_resolution') ? content_mention_resolution('event_comment', $cm['id'], $comment_content) : null; ?>
        <?= nl2br($comment_mentions === null ? linkify_text(htmlspecialchars($comment_content)) : linkify_text($comment_content, $comment_mentions)) ?>
        <div class="event-comment-see-link"><a href="<?= $direct_link ?>">Etkinlikte gör</a></div>
    </div>

    <div class="post-card-actions mt-8">
        <?php $reshare_type = 'event_comment'; $reshare_id = (int)$cm['id']; require __DIR__ . '/reshare-source-actions.php'; ?>
        <form method="POST" action="<?= BASE_PATH ?>/api/event_comment_like.php" class="action-form action-form-inline-block">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generate_csrf_token()) ?>">
            <input type="hidden" name="comment_id" value="<?= (int)$cm['id'] ?>">
            <input type="hidden" name="event_id" value="<?= (int)$cm['event_id'] ?>">
            <input type="hidden" name="referer" value="<?= $direct_link ?>">
            <button class="post-action like-btn" type="submit" title="Beğen: <?= (int)($cm['likes_count'] ?? 0) ?>" aria-label="Beğen: <?= (int)($cm['likes_count'] ?? 0) ?>"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#heart"></use></svg> <span class="post-action-count"><?= (int)($cm['likes_count'] ?? 0) ?></span></button>
        </form>

        <!-- Yorum counter (shows reply count) -->
        <a class="post-action" href="<?= $direct_link ?>" title="Yorum: <?= (int)($cm['replies_count'] ?? 0) ?>" aria-label="Yorum: <?= (int)($cm['replies_count'] ?? 0) ?>"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#comment"></use></svg> <span class="post-action-count"><?= (int)($cm['replies_count'] ?? 0) ?></span></a>

        <!-- (removed inline reply — replaced by post-card style textbox below) -->
        <?php if (!get_current_user_id()): ?>
            <a class="post-action" href="<?= BASE_PATH ?>/giris" title="Yanıtla" aria-label="Yanıtla"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#reply"></use></svg></a>
        <?php endif; ?>

        <!-- Report (bildir) - moved into actions to match post-card layout -->
        <?php if (get_current_user_id() && get_current_user_id() !== (int)($cm['user_id'] ?? 0)): ?>
            <form method="POST" action="<?= BASE_PATH ?>/api/event_comment_report.php" class="action-form action-form-report">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generate_csrf_token()) ?>">
                <input type="hidden" name="comment_id" value="<?= (int)$cm['id'] ?>">
                <input type="hidden" name="event_id" value="<?= (int)$cm['event_id'] ?>">
                <input type="hidden" name="reason" value="spam">
                <input type="hidden" name="referer" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? BASE_PATH . '/index.php') ?>">
                <button class="post-action report-btn" type="submit" title="Bildir" aria-label="Bildir"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#report"></use></svg></button>
            </form>
        <?php elseif (!get_current_user_id()): ?>
            <a class="post-action" href="<?= BASE_PATH ?>/giris" title="Bildir" aria-label="Bildir"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=2#report"></use></svg></a>
        <?php endif; ?>
        <?php
        $share = [
            'path' => $direct_link,
            'notice' => 'Etkinlikleri yalnızca premium üyeler ve yöneticiler görebilir.',
        ];
        require __DIR__ . '/share-menu.php';
        unset($share);
        ?>
    </div>

    <!-- Place reply textbox under the card like ordinary post cards -->
    <?php if (get_current_user_id()): ?>
    <div class="post-card-comment-form">
        <form method="POST" action="<?= BASE_PATH ?>/api/event_comment.php" class="form-no-padding">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generate_csrf_token()) ?>">
            <input type="hidden" name="event_id" value="<?= (int)$cm['event_id'] ?>">
            <input type="hidden" name="parent_id" value="<?= (int)$cm['id'] ?>">
            <input type="hidden" name="referer" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? $direct_link) ?>">
            <?php if (!empty($_REQUEST['sid'])): ?>
                <input type="hidden" name="sid" value="<?= htmlspecialchars($_REQUEST['sid']) ?>">
            <?php endif; ?>

            <!-- same attributes and classes as post-card comment input -->
            <input type="text" name="content" placeholder="Yorum yaz..." maxlength="500" required class="post-card-comment-input">
            <button type="submit" class="sr-only">Gönder</button>
        </form>
    </div>
    <?php endif; ?>
</article>
