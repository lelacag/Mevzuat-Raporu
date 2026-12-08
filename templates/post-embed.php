<?php
/**
 * Compact embedded original-post card used inside quote reshares
 * and on the quote compose page.
 * Expects $embed_post (hydrated post row with username) or null.
 */
require_once __DIR__ . '/../includes/time_helper.php';
require_once __DIR__ . '/../includes/reshare_preview.php';
$embed_unavailable = empty($embed_post) || !empty($embed_post['deleted_at']);
?>
<?php if ($embed_unavailable): ?>
    <div class="post-embed post-embed-missing">Alıntılanan gönderi silinmiş veya artık mevcut değil.</div>
<?php else: ?>
    <?php
    $embed_username = (string)($embed_post['username'] ?? '');
    $embed_url = get_post_url((int)$embed_post['id'], $embed_username ?: null);
    $embed_created = function_exists('schedule_post_display_time') ? schedule_post_display_time($embed_post) : ($embed_post['created_at'] ?? null);
    $embed_content = render_reshare_preview_content((string)($embed_post['content'] ?? ''));
    $embed_extras = [];
    if (!empty($embed_post['article'])) { $embed_extras[] = '📓 Günlük'; }
    if (!empty($embed_post['poll']))    { $embed_extras[] = '📊 Anket'; }
    if (!empty($embed_post['test']))    { $embed_extras[] = '🧪 Tahlil'; }
    $embed_photo_ids = [];
    if (!empty($embed_post['image'])) {
        require_once __DIR__ . '/../includes/photo_gallery.php';
        $embed_photo_ids = get_post_gallery_photos(db_connect(), (int)$embed_post['id'], (int)$embed_post['user_id'], false);
    }
    ?>
    <div class="post-embed">
        <div class="post-embed-header">
            <a href="<?= profile_url($embed_username) ?>" class="post-embed-username">@<?= htmlspecialchars($embed_username) ?></a>
            <?php if ($embed_created): ?>
                <span class="post-embed-time"><?= htmlspecialchars(format_post_card_time($embed_created), ENT_QUOTES, 'UTF-8') ?></span>
            <?php endif; ?>
            <svg class="post-embed-reshare-icon" role="img" aria-label="Yeniden paylaşılan gönderi"><title>Yeniden paylaşılan gönderi</title><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=4#repost"></use></svg>
        </div>
        <?php if ($embed_content !== ''): ?>
            <div class="post-embed-content"><?= $embed_content ?></div>
        <?php endif; ?>
        <?php if (!empty($embed_extras)): ?>
            <div class="post-embed-extras"><?= htmlspecialchars(implode(' · ', $embed_extras)) ?></div>
        <?php endif; ?>
        <?php if ($embed_photo_ids): ?>
            <?php $gallery_photo_ids = $embed_photo_ids; require __DIR__ . '/post-photo-gallery.php'; unset($gallery_photo_ids); ?>
        <?php endif; ?>
        <a href="<?= htmlspecialchars($embed_url, ENT_QUOTES, 'UTF-8') ?>" class="post-embed-link">Gönderiyi görüntüle →</a>
    </div>
<?php endif; ?>
