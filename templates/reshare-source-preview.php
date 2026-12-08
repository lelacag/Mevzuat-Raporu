<?php require_once __DIR__ . '/../includes/reshare_preview.php'; ?>
<?php if (empty($source_preview)): ?>
    <div class="post-embed post-embed-missing">Bu içerik mevcut değil veya görme yetkiniz yok.</div>
<?php else: ?>
    <?php
    $preview_content = render_reshare_preview_content((string)$source_preview['content']);
    ?>
    <div class="post-embed">
        <div class="post-embed-header">
            <?php if (!empty($source_preview['username'])): ?>
                <a class="post-embed-username" href="<?= htmlspecialchars(profile_url($source_preview['username']), ENT_QUOTES, 'UTF-8') ?>">@<?= htmlspecialchars($source_preview['username'], ENT_QUOTES, 'UTF-8') ?></a>
            <?php endif; ?>
            <a class="post-embed-title" href="<?= htmlspecialchars($source_preview['title_url'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($source_preview['title'], ENT_QUOTES, 'UTF-8') ?></a>
            <svg class="post-embed-reshare-icon" role="img" aria-label="Yeniden paylaşılan içerik"><title>Yeniden paylaşılan içerik</title><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=4#repost"></use></svg>
        </div>
        <?php if ($preview_content !== ''): ?>
            <div class="post-embed-content"><?= $preview_content ?></div>
        <?php endif; ?>
        <?php if (!empty($source_preview['photo_ids'])): ?>
            <?php $gallery_photo_ids = $source_preview['photo_ids']; require __DIR__ . '/post-photo-gallery.php'; unset($gallery_photo_ids); ?>
        <?php elseif (!empty($source_preview['image_path'])): ?>
            <div class="post-embed-extras">Fotoğraf</div>
        <?php endif; ?>
        <a class="post-embed-link" href="<?= htmlspecialchars($source_preview['url'], ENT_QUOTES, 'UTF-8') ?>">İçeriği görüntüle →</a>
    </div>
<?php endif; ?>
