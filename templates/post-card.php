<?php
/**
 * Post Card Template - Sosyomat Style
 * Displays a single post in the feed
 */
require_once __DIR__ . '/../includes/time_helper.php';
$is_admin = function_exists('is_admin') && is_admin();
$current_user_id = get_current_user_id();
if (!empty($post['reshare_source_type'])
    && (empty($post['approved']) || ($post['review_status'] ?? null) === 'pending')
    && (int)$current_user_id !== (int)$post['user_id'] && !$is_admin) {
    return;
}

// Reshare handling: a plain reshare (empty content + reshare_of) renders the
// ORIGINAL post with a "yeniden paylaştı" banner; a quote renders its own
// content plus a compact embed of the original.
$reshare_banner = null;
$quoted_post = null;
$reshare_unavailable = false;
$show_quote_embed = false;
$external_source = null;
$external_plain = false;
if (!empty($post['reshare_of'])) {
    $_rs_viewer = $current_user_id ? (int)$current_user_id : null;
    $_is_plain_reshare = trim((string)($post['content'] ?? '')) === ''
        && empty($post['poll']) && empty($post['test']) && empty($post['article']) && empty($post['image']);
    if ($_is_plain_reshare) {
        $reshare_banner = ['username' => (string)($post['username'] ?? '')];
        $_rs_original = get_reshared_original((int)$post['reshare_of'], $_rs_viewer);
        if ($_rs_original) {
            $post = $_rs_original;
        } else {
            $reshare_unavailable = true;
        }
    }
    // After a potential swap the card may (still) be a quote: embed its original.
    if (!$reshare_unavailable && !empty($post['reshare_of']) && trim((string)($post['content'] ?? '')) !== '') {
        $quoted_post = get_reshared_original((int)$post['reshare_of'], $_rs_viewer);
        $show_quote_embed = true;
    }
    unset($_rs_viewer, $_is_plain_reshare, $_rs_original);
}
if (!empty($post['reshare_source_type']) && !empty($post['reshare_source_id'])) {
    $external_source = get_reshare_source((string)$post['reshare_source_type'], (int)$post['reshare_source_id']);
    $external_plain = trim((string)($post['content'] ?? '')) === '';
}

// Check if this post is deleted
$is_deleted = !empty($post['deleted_at']);
$card_author = get_post_card_authors([(int)$post['user_id']])[(int)$post['user_id']];
$poster = $card_author['user'];
$post_permalink = get_post_url((int)$post['id'], $post['username'] ?? null);

// Add deleted class to the post card container
$post_card_classes = 'post-card post-card-legacy';
if ($is_deleted) {
    $post_card_classes .= ' post-deleted';
}
?>
<article class="<?= $post_card_classes ?>">
    <?php if ($reshare_banner || $external_plain): ?>
    <div class="post-card-reshare-banner">
        <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=4#repost"></use></svg>
        <a href="<?= profile_url($reshare_banner['username'] ?? (string)$post['username']) ?>"><?= htmlspecialchars($reshare_banner['username'] ?? (string)$post['username']) ?></a>
        <span>yeniden paylaştı</span>
    </div>
    <?php endif; ?>
    <!-- Header: Icon + Username/Timestamp -->
    <div class="post-card-header">
        <!-- Username & Timestamp -->
        <div class="post-card-meta">
            <div class="post-card-meta-row">
                <div class="post-card-author-row">
                    <span class="post-card-avatar-wrap">
                        <?= render_user_avatar($poster ?: ['username' => $post['username'] ?? '', 'profile_image' => $post['profile_image'] ?? null], 40, 'post-card-avatar', false) ?>
                        <?php if ($card_author['premium']): ?>
                            <span class="premium-star" role="img" aria-label="Premium">⭐</span>
                        <?php endif; ?>
                    </span>
                    <div class="post-card-author-details">
                    <a href="<?= profile_url((string)($post['username'] ?? '')) ?>" class="post-card-username">
                        <?= htmlspecialchars((string)($post['username'] ?? '')) ?>
                    </a>
                    <?php if (!$is_deleted && !empty($post['test']) && !empty($post['test_group'])): ?>
                        <a href="<?= htmlspecialchars(group_url($post['test_group']['slug']), ENT_QUOTES, 'UTF-8') ?>" class="group-post-label"><?= htmlspecialchars($post['test_group']['name'], ENT_QUOTES, 'UTF-8') ?></a>
                    <?php endif; ?>
                    </div>
                </div>
                <?php
                    $_show_rookie = $card_author['rookie'];
                    $_tier = $card_author['tier'];
                    $pb = $card_author['custom_badge'];
                    $_scheduled = !empty($post['scheduled_at']) && (function_exists('schedule_post_utc_timestamp') ? schedule_post_utc_timestamp($post['scheduled_at']) : strtotime($post['scheduled_at'])) > time();
                ?>
                <?php if ($_show_rookie || $_tier || $_scheduled || !empty($pb['badge_text'])): ?>
                <div class="post-card-badges">
                    <?php if ($_show_rookie): ?>
                        <span class="badge badge-rookie">Yeni Gelen</span>
                    <?php endif; ?>
                    <?php if ($_tier): ?>
                        <span class="badge badge-tier"><?= htmlspecialchars((string)($_tier['name'] ?? '')) ?></span>
                    <?php endif; ?>
                    <?php if ($_scheduled): ?>
                        <span class="badge badge-info">⏰ Programlı: <?= htmlspecialchars(format_time($post['scheduled_at'])) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($pb['badge_text'])): ?>
                        <span class="custom-badge custom-badge-<?= badge_color_to_class($pb['badge_color']) ?>"><?= htmlspecialchars($pb['badge_text']) ?></span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <div class="post-card-time">
                <?php
                    $created = (function_exists('schedule_post_display_time') ? schedule_post_display_time($post) : ($post['created_at'] ?? null));
                    $updated = $post['updated_at'] ?? null;
                    $stamp = format_post_card_time($created ?: $updated);
                    echo '<a class="post-card-sent" href="' . htmlspecialchars($post_permalink, ENT_QUOTES, 'UTF-8') . '" aria-label="Gönderiyi ve yorumları görüntüle: ' . htmlspecialchars($stamp, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($stamp, ENT_QUOTES, 'UTF-8') . '</a>';
                    $edited = isset($post['has_edits']) ? (bool)$post['has_edits'] : (!empty($post['id']) && post_has_edits($post['id']));
                    if ($edited && $updated) {
                        $is_owner = ($current_user_id && $current_user_id == $post['user_id']);
                        $is_admin = function_exists('is_admin') && is_admin();
                        if ($is_owner || $is_admin) {
                            $compare_link = htmlspecialchars(BASE_PATH . '/post/' . intval($post['id']) . '/karsilastirma/son-duzenleme', ENT_QUOTES, 'UTF-8');
                            echo ' <a class="post-card-edited" href="' . $compare_link . '">Düzenlendi</a>';
                        } else {
                            echo ' <span class="post-card-edited">Düzenlendi</span>';
                        }
                    }
                ?>
                </div>
            </div>
        </div>
    </div>
    
    <?php if (!$is_deleted && !$reshare_unavailable && ($post['review_status'] ?? null) === 'pending'): ?>
        <div class="post-card-review-notice">Bu gönderi inceleme bekliyor; inceleme tamamlanana kadar yeniden paylaşılamaz.</div>
    <?php endif; ?>

    <!-- Post Content (aligned under username) -->
    <?php if (!empty($post['article'])): ?>
        <?php $article = $post['article']; require __DIR__ . '/article-block.php'; ?>
    <?php elseif (empty($post['poll']) && empty($post['test'])): ?>
    <div class="post-card-content">
        <?php if ($is_deleted): ?>
            <div class="deleted-notice">Bu gönderi silinmiştir.</div>
        <?php elseif ($reshare_unavailable): ?>
            <div class="deleted-notice">Yeniden paylaşılan gönderi artık mevcut değil.</div>
        <?php else: ?>
            <?= render_rich_text($post['content'] ?? '', function_exists('content_mention_resolution') ? content_mention_resolution('post', $post['id'], $post['content'] ?? '') : null) ?>
        <?php endif; ?>
    </div>    
    <?php endif; ?>
    <?php if ($show_quote_embed): ?>
        <?php $embed_post = $quoted_post; require __DIR__ . '/post-embed.php'; unset($embed_post); ?>
    <?php endif; ?>
    <?php if (!$is_deleted && !empty($post['reshare_source_type']) && !empty($post['reshare_source_id'])): ?>
        <?php $source_preview = $external_source; require __DIR__ . '/reshare-source-preview.php'; unset($source_preview); ?>
    <?php endif; ?>

    <?php if (array_key_exists('poll', $post) && $post['poll'] === null): ?>
        <!-- poll key exists but null - nothing to render -->
    <?php elseif (!empty($post['poll'])): ?>
        <?php $gp = null; $poll = $post['poll']; require __DIR__ . '/poll-block.php'; ?>
    <?php endif; ?>
    <?php $post_test = array_key_exists('test', $post) ? $post['test'] : get_test_for_post($post['id']); ?>
    <?php if (!empty($post_test)): ?>
        <?php $test = $post_test; require __DIR__ . '/test-block.php'; ?>
    <?php endif; ?>
    <?php if (!empty($post['source_url'])): ?>
        <div class="post-source">Kaynak: <a href="<?= htmlspecialchars(BASE_PATH . '/outbound.php?u=' . rawurlencode($post['source_url'])) ?>" class="post-link" target="_blank"><?= htmlspecialchars($post['source_url']) ?></a></div>
    <?php endif; ?>
    <?php if (!empty($post['image'])): ?>
        <?php
            $pc_img  = $post['image'];
            require_once __DIR__ . '/../modules/display_images.php';
            require_once __DIR__ . '/../includes/photo_gallery.php';
            $gallery_photo_ids = get_post_gallery_photos(db_connect(), (int)$post['id'], (int)$post['user_id'], false);
            $pc_date = $pc_img['publish_date']
                ? date('d.m.Y', strtotime($pc_img['publish_date']))
                : null;
        ?>
        <?php if (count($gallery_photo_ids) > 1): ?>
            <?php require __DIR__ . '/post-photo-gallery.php'; ?>
        <?php else: ?>
        <div class="post-card-image-wrap">
            <a href="<?= BASE_PATH ?>/foto/<?= (int)$pc_img['id'] ?>">
                 <img src="<?= BASE_PATH ?>/photo_img.php?id=<?= (int)$pc_img['id'] ?>&amp;w=720"
                     srcset="<?= BASE_PATH ?>/photo_img.php?id=<?= (int)$pc_img['id'] ?>&amp;w=360 360w, <?= BASE_PATH ?>/photo_img.php?id=<?= (int)$pc_img['id'] ?>&amp;w=720 720w, <?= BASE_PATH ?>/photo_img.php?id=<?= (int)$pc_img['id'] ?>&amp;w=1080 1080w"
                     sizes="(max-width: 760px) calc(100vw - 32px), 720px"
                     alt="Fotoğraf"
                     class="post-card-photo"
                     <?= photo_dimension_attributes($pc_img) ?>
                     loading="lazy">
            </a>
            <div class="post-card-image-meta">

                <?php if ($pc_date): ?>
                    <span class="post-card-image-date"><?= htmlspecialchars($pc_date) ?></span>
                <?php endif; ?>
                <a href="<?= BASE_PATH ?>/foto/<?= (int)$pc_img['id'] ?>" class="post-card-image-link">Fotoğrafı Görüntüle →</a>
                <a href="<?= BASE_PATH ?>/photo_view.php?id=<?= (int)$pc_img['id'] ?>&amp;download=1" class="post-card-image-link">Tam boy indir</a>
            </div>
        </div>
        <?php endif; ?>
    <?php
        // Increment view count server-side when image is rendered (skip owner & admins)
        $_pc_viewer = isset($current_user_id) ? (int)$current_user_id : 0;
        $_pc_owner  = (int)($pc_img['user_id'] ?? 0);
        if (!($_pc_viewer && ($_pc_viewer === $_pc_owner || (function_exists('is_admin') && is_admin())))) {
            db_connect()->prepare('UPDATE user_images SET view_count = view_count + 1 WHERE id = ?')
                ->execute([(int)$pc_img['id']]);
        }
        unset($_pc_viewer, $_pc_owner);
    ?>
    <?php endif; ?>    
    <?php
    preg_match_all('/#([\p{L}\p{N}_-]+)/u', $post['content'] ?? '', $matches);
    $_pc_tags = array_unique($matches[1] ?? []);
    if (!empty($post['image']['tags'])) {
        foreach (array_map('trim', explode(',', $post['image']['tags'])) as $_t) {
            if ($_t !== '') $_pc_tags[] = ltrim($_t, '#');
        }
        $_pc_tags = array_unique(array_filter($_pc_tags));
    }
    if (!empty($_pc_tags)):
    ?>
    <div class="post-card-tags">
        <?php foreach ($_pc_tags as $tag): ?>
            <a href="<?= search_url() ?>?tag=<?= urlencode($tag) ?>" class="post-tag-link">
                #<?= htmlspecialchars($tag) ?>
            </a>
        <?php endforeach; ?>
    </div>
    <?php unset($_pc_tags, $_t); endif; ?>
    
    <div class="post-card-actions">
        <?php if ($current_user_id): ?>
            <form method="POST" action="<?= BASE_PATH ?>/api/like.php" class="action-form">
                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                <input type="hidden" name="post_id" value="<?= $post['id'] ?>">
                <input type="hidden" name="referer" value="<?= htmlspecialchars((string)($_SERVER['REQUEST_URI'] ?? '')) ?>">
                <button type="submit" class="post-action like-btn <?= (isset($post['user_has_liked']) && $post['user_has_liked']) ? 'liked' : '' ?>" title="Beğen: <?= (int)($post['like_count'] ?? 0) ?>" aria-label="Beğen: <?= (int)($post['like_count'] ?? 0) ?>" aria-pressed="<?= !empty($post['user_has_liked']) ? 'true' : 'false' ?>">
                    <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#heart"></use></svg>
                    <span class="post-action-count"><?= (int)($post['like_count'] ?? 0) ?></span>
                </button>
            </form>
            <?php if (function_exists('favorites_table_exists') && favorites_table_exists()): ?>
                <form method="POST" action="<?= BASE_PATH ?>/api/like.php" class="action-form">
                    <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                    <input type="hidden" name="action" value="favorite">
                    <input type="hidden" name="post_id" value="<?= $post['id'] ?>">
                    <input type="hidden" name="referer" value="<?= htmlspecialchars((string)($_SERVER['REQUEST_URI'] ?? '')) ?>">
                    <?php $favorited = isset($post['user_has_favorited']) ? (bool)$post['user_has_favorited'] : user_has_favorited_post($current_user_id, $post['id']); ?>
                    <button type="submit" class="post-action favorite-btn <?= $favorited ? 'liked' : '' ?>" title="<?= $favorited ? 'Favorilerden Kaldır' : 'Favorilere Ekle' ?>" aria-label="<?= $favorited ? 'Favorilerden Kaldır' : 'Favorilere Ekle' ?>" aria-pressed="<?= $favorited ? 'true' : 'false' ?>">
                        <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#star"></use></svg>
                    </button>
                </form>
            <?php endif; ?>
            <a href="<?= htmlspecialchars($post_permalink) ?>" class="post-action" title="Yorum: <?= (int)($post['comment_count'] ?? 0) ?>" aria-label="Yorum: <?= (int)($post['comment_count'] ?? 0) ?>">
                <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#comment"></use></svg>
                <span class="post-action-count"><?= (int)($post['comment_count'] ?? 0) ?></span>
            </a>
            <?php if (!$is_deleted && $external_plain && $external_source): ?>
                <?php $reshare_type = $post['reshare_source_type']; $reshare_id = (int)$post['reshare_source_id']; require __DIR__ . '/reshare-source-actions.php'; ?>
            <?php elseif (!$is_deleted && !$external_plain && !$reshare_unavailable && function_exists('get_post_reshare_meta')): ?>
                <?php
                $reshare_action = [
                    'viewer' => $current_user_id,
                    'meta' => get_post_reshare_meta((int)$post['id'], (int)$current_user_id),
                    'id' => (int)$post['id'],
                    'quote_url' => BASE_PATH . '/post/' . (int)$post['id'] . '/alinti',
                ];
                require __DIR__ . '/reshare-menu.php';
                unset($reshare_action);
                ?>
            <?php endif; ?>
            <?php if ($current_user_id == $post['user_id']): ?>
                <?php if (!empty($post['article'])): ?>
                    <a href="<?= BASE_PATH ?>/gunluk/duzenle/<?= (int)$post['article']['id'] ?>" class="post-action edit-btn" title="Düzenle" aria-label="Düzenle">
                        <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#edit"></use></svg>
                    </a>
                <?php elseif (empty($post['poll']) && empty($post['test'])): ?>
                    <a href="<?= BASE_PATH ?>/edit_post.php?id=<?= $post['id'] ?>" class="post-action edit-btn" title="Düzenle" aria-label="Düzenle">
                        <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#edit"></use></svg>
                    </a>
                <?php endif; ?>
                <a href="<?= BASE_PATH ?>/delete_post_confirm.php?id=<?= $post['id'] ?>" class="post-action delete-btn" title="Sil" aria-label="Sil">
                    <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#delete"></use></svg>
                </a>
                <a href="<?= htmlspecialchars($post_permalink) ?>" class="post-action post-number-btn" title="Gönderi #<?= (int)$post['id'] ?>">
                    #<?= (int)$post['id'] ?>
                </a>
            <?php else: ?>
                <form method="POST" action="<?= BASE_PATH ?>/api/report.php" class="action-form">
                    <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                    <input type="hidden" name="target_type" value="post">
                    <input type="hidden" name="target_id" value="<?= $post['id'] ?>">
                    <input type="hidden" name="reason" value="spam">
                    <input type="hidden" name="referer" value="<?= htmlspecialchars((string)($_SERVER['REQUEST_URI'] ?? '')) ?>">
                    <button type="submit" class="post-action report-btn" title="Bildir" aria-label="Bildir">
                        <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#report"></use></svg>
                    </button>
                </form>
                <a href="<?= htmlspecialchars($post_permalink) ?>" class="post-action post-number-btn" title="Gönderi #<?= (int)$post['id'] ?>">
                    #<?= (int)$post['id'] ?>
                </a>
            <?php endif; ?>
        <?php else: ?>
            <a href="<?= BASE_PATH ?>/giris" class="post-action" title="Beğen: <?= (int)($post['like_count'] ?? 0) ?>" aria-label="Beğen: <?= (int)($post['like_count'] ?? 0) ?>"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#heart"></use></svg> <span class="post-action-count"><?= (int)($post['like_count'] ?? 0) ?></span></a>
            <a href="<?= htmlspecialchars($post_permalink) ?>" class="post-action" title="Yorum: <?= (int)($post['comment_count'] ?? 0) ?>" aria-label="Yorum: <?= (int)($post['comment_count'] ?? 0) ?>"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#comment"></use></svg> <span class="post-action-count"><?= (int)($post['comment_count'] ?? 0) ?></span></a>
            <?php if (!$is_deleted && $external_plain && $external_source): ?>
                <?php $reshare_type = $post['reshare_source_type']; $reshare_id = (int)$post['reshare_source_id']; require __DIR__ . '/reshare-source-actions.php'; ?>
            <?php elseif (!$is_deleted && !$external_plain && !$reshare_unavailable && function_exists('get_post_reshare_meta')): ?>
                <?php
                $reshare_action = [
                    'viewer' => null,
                    'meta' => get_post_reshare_meta((int)$post['id'], null),
                    'id' => (int)$post['id'],
                    'quote_url' => BASE_PATH . '/post/' . (int)$post['id'] . '/alinti',
                ];
                require __DIR__ . '/reshare-menu.php';
                unset($reshare_action);
                ?>
            <?php endif; ?>
            <a href="<?= BASE_PATH ?>/giris" class="post-action" title="Bildir" aria-label="Bildir"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#report"></use></svg></a>
            <a href="<?= htmlspecialchars($post_permalink) ?>" class="post-action post-number-btn" title="Gönderi #<?= (int)$post['id'] ?>">
                #<?= (int)$post['id'] ?>
            </a>
        <?php endif; ?>
        <?php if (!$is_deleted): ?>
            <?php
            $share = [
                'path' => $post_permalink,
                'embed_path' => embed_share_url('post', $post, $poster ?: null),
            ];
            require __DIR__ . '/share-menu.php';
            unset($share);
            ?>
        <?php endif; ?>
    </div>
    
    <?php if (isset($post['comments']) && !empty($post['comments'])): ?>
    <div class="post-card-comments">
        <?php foreach (array_slice($post['comments'], 0, 3) as $comment): ?>
        <div class="post-comment-block">
            <a href="<?= profile_url((string)($comment['username'] ?? '')) ?>" class="comment-user">
                <?= htmlspecialchars((string)($comment['username'] ?? '')) ?>
            </a>
            <div class="comment-text"><?= render_rich_text($comment['content'] ?? '', function_exists('content_mention_resolution') ? content_mention_resolution('post', $comment['id'] ?? 0, $comment['content'] ?? '') : null) ?></div>
        </div>
        <?php endforeach; ?>
        
        <?php if (count($post['comments']) > 3): ?>
        <a href="<?= post_url($post['id']) ?>" class="comment-more-link">
            <?= count($post['comments']) - 3 ?> yorum daha gör...
        </a>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    
    <?php if ($current_user_id && !isset($hide_comment_form)): ?>
    <div class="post-card-comment-form">
        <form method="POST" action="<?= BASE_PATH ?>/api/reply.php" class="form-no-padding">
            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
            <input type="hidden" name="parent_id" value="<?= $post['id'] ?>">
            <input type="hidden" name="referer" value="<?= htmlspecialchars((string)($_SERVER['REQUEST_URI'] ?? '')) ?>">
            <?php if (!empty($_REQUEST['sid'])): ?>
                <input type="hidden" name="sid" value="<?= htmlspecialchars($_REQUEST['sid']) ?>">
            <?php endif; ?>
            <label for="reply-content-<?= (int)$post['id'] ?>" class="sr-only">Yorum metni</label>
            <label for="reply-content-<?= (int)$post['id'] ?>" class="sr-only">Yorum metni</label>
            <input id="reply-content-<?= (int)$post['id'] ?>" type="text" name="content" placeholder="Yorum yaz..." maxlength="500" required class="post-card-comment-input">
            <button type="submit" class="sr-only">Gönder</button>
        </form>
    </div>
    <?php endif; ?>
</article>
