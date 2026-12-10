<?php
/**
 * Group Post Card Template — matches main timeline post-card.php styling
 * Expects $gp array with group post data
 * Uses $current_user_id and $csrf_token from global scope
 */
require_once __DIR__ . '/../includes/time_helper.php';
$card_author = get_post_card_authors([(int)$gp['user_id']])[(int)$gp['user_id']];
$poster = $card_author['user'];
?>
<article class="post-card post-card-legacy">
    <!-- Header: Username/Timestamp + Group -->
    <div class="post-card-header">
        <div class="post-card-meta">
            <div class="post-card-meta-row">
                <div class="post-card-author-row">
                    <span class="post-card-avatar-wrap">
                        <?= render_user_avatar($poster ?: ['username' => $gp['username'] ?? '', 'profile_image' => $gp['profile_image'] ?? null], 40, 'post-card-avatar', false) ?>
                        <?php if ($card_author['premium']): ?>
                            <span class="premium-star" role="img" aria-label="Premium">⭐</span>
                        <?php endif; ?>
                    </span>
                    <div class="post-card-author-details">
                    <a href="<?= profile_url((string)($gp['username'] ?? '')) ?>" class="post-card-username">
                        <?= htmlspecialchars((string)($gp['username'] ?? '')) ?>
                    </a>
                    <a href="<?= htmlspecialchars(group_url($gp['slug'] ?? ($group['slug'] ?? '')), ENT_QUOTES, 'UTF-8') ?>" class="group-post-label">
                        <?= htmlspecialchars($gp['group_name'] ?? ($group['name'] ?? '')) ?>
                    </a>
                    </div>
                </div>
                <?php
                    $_show_rookie = $card_author['rookie'];
                    $_tier = $card_author['tier'];
                    $pb = $card_author['custom_badge'];
                    $_scheduled = !empty($gp['scheduled_at']) && (function_exists('schedule_post_utc_timestamp') ? schedule_post_utc_timestamp($gp['scheduled_at']) : strtotime($gp['scheduled_at'])) > time();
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
                        <span class="badge badge-info">⏰ Programlı: <?= htmlspecialchars(format_time($gp['scheduled_at'])) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($pb['badge_text'])): ?>
                        <span class="custom-badge custom-badge-<?= badge_color_to_class($pb['badge_color']) ?>"><?= htmlspecialchars($pb['badge_text']) ?></span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <div class="post-card-time">
                <?php
                    $created = (function_exists('schedule_post_display_time') ? schedule_post_display_time($gp) : ($gp['created_at'] ?? null));
                    $updated = $gp['updated_at'] ?? null;
                    $stamp = format_post_card_time($created ?: $updated);
                    echo '<a class="post-card-sent" href="' . htmlspecialchars(group_post_url($gp['slug'] ?? ($group['slug'] ?? ''), $gp['id']), ENT_QUOTES, 'UTF-8') . '" aria-label="Gönderiyi ve yorumları görüntüle: ' . htmlspecialchars($stamp, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($stamp, ENT_QUOTES, 'UTF-8') . '</a>';

                    $edited = isset($gp['has_edits']) ? (bool)$gp['has_edits'] : (!empty($gp['id']) && group_post_has_edits($gp['id']));
                    if ($edited && $updated) {
                        $is_owner = ($current_user_id && $current_user_id == ($gp['user_id'] ?? null));
                        $is_admin = function_exists('is_admin') && is_admin();
                        if ($is_owner || $is_admin) {
                            $compare_link = htmlspecialchars(BASE_PATH . '/g/' . urlencode($gp['slug'] ?? ($group['slug'] ?? '')) . '/post/' . (int)($gp['id'] ?? 0), ENT_QUOTES, 'UTF-8');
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
    
    <?php if (!empty($gp['card_is_review'])): ?>
        <div class="community-card-review-rating" role="group" aria-label="Yazarın değerlendirmesi">
            <span class="community-card-review-label">Değerlendirme</span>
            <span class="community-card-review-score">
                <?php if ($gp['card_review_score'] !== null): ?>
                    <?= community_card_rating_icons((int)$gp['card_review_score'] / 2) ?>
                    <strong><?= htmlspecialchars(number_format((int)$gp['card_review_score'] / 2, 1, ',', '.'), ENT_QUOTES, 'UTF-8') ?> / 5</strong>
                <?php else: ?>Puan verilmedi<?php endif; ?>
            </span>
        </div>
    <?php endif; ?>

    <!-- Post Content — skip when poll/test/article present (their blocks render it) -->
    <?php if (!empty($gp['article'])): ?>
        <?php $article = $gp['article']; require __DIR__ . '/article-block.php'; ?>
    <?php elseif (empty($gp['poll']) && empty($gp['test'])): ?>
    <div class="post-card-content">
        <?php $gp_mentions = function_exists('content_mention_resolution') ? content_mention_resolution('group_post', $gp['id'], $gp['content'] ?? '') : null; ?>
        <?= function_exists('render_rich_text') ? render_rich_text($gp['content'] ?? '', $gp_mentions) : nl2br(linkify_mentions($gp['content'] ?? '', $gp_mentions)) ?>
    </div>
    <?php endif; ?>

    <?php if (empty($hide_community_card_preview)): ?>
        <?php $communityPostId = (int)$gp['id']; require __DIR__ . '/community-card-preview.php'; ?>
    <?php endif; ?>

    <?php if (!empty($gp['poll'])): ?>
        <?php $post = null; $poll = $gp['poll']; require __DIR__ . '/poll-block.php'; ?>
    <?php endif; ?>

    <?php $gp_test = array_key_exists('test', $gp) ? $gp['test'] : get_test_for_group_post($gp['id']); ?>
    <?php if (!empty($gp_test)): ?>
        <?php $test = $gp_test; require __DIR__ . '/test-block.php'; ?>
    <?php endif; ?>

    <?php if (!empty($gp['source_url'])): ?>
        <div class="post-source">Kaynak: <a href="<?= htmlspecialchars(BASE_PATH . '/outbound.php?u=' . rawurlencode($gp['source_url'])) ?>" class="post-link" target="_blank"><?= htmlspecialchars($gp['source_url']) ?></a></div>
    <?php endif; ?>
    <?php if (!empty($gp['image'])): ?>
        <?php
            $gpc_img  = $gp['image'];
            require_once __DIR__ . '/../modules/display_images.php';
            require_once __DIR__ . '/../includes/photo_gallery.php';
            $gallery_photo_ids = get_post_gallery_photos(db_connect(), (int)$gp['id'], (int)$gp['user_id'], true);
            $gpc_date = $gpc_img['publish_date']
                ? date('d.m.Y', strtotime($gpc_img['publish_date']))
                : null;
        ?>
        <?php if (count($gallery_photo_ids) > 1): ?>
            <?php require __DIR__ . '/post-photo-gallery.php'; ?>
        <?php else: ?>
        <div class="post-card-image-wrap">
            <a href="<?= BASE_PATH ?>/foto/<?= (int)$gpc_img['id'] ?>">
                 <img src="<?= BASE_PATH ?>/photo_img.php?id=<?= (int)$gpc_img['id'] ?>&amp;w=720"
                     srcset="<?= BASE_PATH ?>/photo_img.php?id=<?= (int)$gpc_img['id'] ?>&amp;w=360 360w, <?= BASE_PATH ?>/photo_img.php?id=<?= (int)$gpc_img['id'] ?>&amp;w=720 720w, <?= BASE_PATH ?>/photo_img.php?id=<?= (int)$gpc_img['id'] ?>&amp;w=1080 1080w"
                     sizes="(max-width: 760px) calc(100vw - 32px), 720px"
                     alt="Fotoğraf"
                     class="post-card-photo"
                     <?= photo_dimension_attributes($gpc_img) ?>
                     loading="lazy">
            </a>
            <div class="post-card-image-meta">

                <?php if ($gpc_date): ?>
                    <span class="post-card-image-date"><?= htmlspecialchars($gpc_date) ?></span>
                <?php endif; ?>
                <a href="<?= BASE_PATH ?>/foto/<?= (int)$gpc_img['id'] ?>" class="post-card-image-link">Fotoğrafı Görüntüle →</a>
                <a href="<?= BASE_PATH ?>/photo_view.php?id=<?= (int)$gpc_img['id'] ?>&amp;download=1" class="post-card-image-link">Tam boy indir</a>
            </div>
        </div>
        <?php endif; ?>
    <?php
        // Increment view count server-side when image is rendered (skip owner & admins)
        $_gpc_viewer = isset($current_user_id) ? (int)$current_user_id : 0;
        $_gpc_owner  = (int)($gpc_img['user_id'] ?? 0);
        if (!($_gpc_viewer && ($_gpc_viewer === $_gpc_owner || (function_exists('is_admin') && is_admin())))) {
            db_connect()->prepare('UPDATE user_images SET view_count = view_count + 1 WHERE id = ?')
                ->execute([(int)$gpc_img['id']]);
        }
        unset($_gpc_viewer, $_gpc_owner);
    ?>
    <?php endif; ?>

    <?php
    preg_match_all('/#([\p{L}\p{N}_-]+)/u', $gp['content'] ?? '', $matches);
    $_gpc_tags = array_unique($matches[1] ?? []);
    if (!empty($gp['image']['tags'])) {
        foreach (array_map('trim', explode(',', $gp['image']['tags'])) as $_t) {
            if ($_t !== '') $_gpc_tags[] = ltrim($_t, '#');
        }
        $_gpc_tags = array_unique(array_filter($_gpc_tags));
    }
    if (!empty($_gpc_tags)):
    ?>
    <div class="post-card-tags">
        <?php foreach ($_gpc_tags as $tag): ?>
            <a href="<?= search_url() ?>?tag=<?= urlencode($tag) ?>" class="post-tag-link">#<?= htmlspecialchars($tag) ?></a>
        <?php endforeach; ?>
    </div>
    <?php unset($_gpc_tags, $_t); endif; ?>
    
    <!-- Action Buttons -->
    <div class="post-card-actions">
        <?php if (!empty($current_user_id)): ?>
            <form method="POST" action="<?= BASE_PATH ?>/api/group_post_like.php" class="action-form">
                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                <input type="hidden" name="post_id" value="<?= (int)$gp['id'] ?>">
                <input type="hidden" name="referer" value="<?= htmlspecialchars((string)($_SERVER['REQUEST_URI'] ?? '')) ?>">
                <button type="submit" class="post-action like-btn <?= (!empty($gp['user_has_liked'])) ? 'liked' : '' ?>" title="Beğen: <?= (int)($gp['like_count'] ?? 0) ?>" aria-label="Beğen: <?= (int)($gp['like_count'] ?? 0) ?>" aria-pressed="<?= !empty($gp['user_has_liked']) ? 'true' : 'false' ?>">
                    <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#heart"></use></svg>
                    <span class="post-action-count"><?= (int)($gp['like_count'] ?? 0) ?></span>
                </button>
            </form>

            <a href="<?= group_post_url($gp['slug'] ?? ($group['slug'] ?? ''), $gp['id']) ?>" class="post-action" title="Yorum: <?= (int)($gp['comment_count'] ?? 0) ?>" aria-label="Yorum: <?= (int)($gp['comment_count'] ?? 0) ?>">
                <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#comment"></use></svg>
                <span class="post-action-count"><?= (int)($gp['comment_count'] ?? 0) ?></span>
            </a>
            <?php if (empty($gp['deleted_at']) && (empty($gp['scheduled_at']) || strtotime($gp['scheduled_at'] . ' UTC') <= time())): ?>
                <?php $reshare_type = 'group_post'; $reshare_id = (int)$gp['id']; require __DIR__ . '/reshare-source-actions.php'; ?>
            <?php endif; ?>

            <?php if ($current_user_id == $gp['user_id']): ?>
                <?php $_gp_slug = $gp['slug'] ?? ($group['slug'] ?? ''); ?>
                <?php if (!empty($gp['article'])): ?>
                    <a href="<?= BASE_PATH ?>/gunluk/duzenle/<?= (int)$gp['article']['id'] ?>" class="post-action edit-btn" title="Düzenle" aria-label="Düzenle"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#edit"></use></svg></a>
                <?php else: ?>
                    <a href="<?= group_edit_post_url($_gp_slug, $gp['id']) ?>" class="post-action edit-btn" title="Düzenle" aria-label="Düzenle"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#edit"></use></svg></a>
                <?php endif; ?>
                <?php if (empty($gp['poll']) && empty($gp['test'])): ?>
                <?php $del_url = htmlspecialchars(BASE_PATH . '/g/' . urlencode($_gp_slug) . '/post/' . (int)$gp['id'] . '/sil'); ?>
                <a href="<?= $del_url ?>" class="post-action delete-btn" title="Sil" aria-label="Sil"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#delete"></use></svg></a>
                <?php endif; ?>
                <a href="<?= group_post_url($gp['slug'] ?? ($group['slug'] ?? ''), $gp['id']) ?>" class="post-action post-number-btn" title="Gönderi #<?= (int)$gp['id'] ?>">
                    #<?= (int)$gp['id'] ?>
                </a>
            <?php else: ?>
                <form method="POST" action="<?= BASE_PATH ?>/api/report.php" class="action-form">
                    <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                    <input type="hidden" name="target_type" value="group_post">
                    <input type="hidden" name="target_id" value="<?= (int)$gp['id'] ?>">
                    <input type="hidden" name="reason" value="spam">
                    <input type="hidden" name="referer" value="<?= htmlspecialchars((string)($_SERVER['REQUEST_URI'] ?? '')) ?>">
                    <button type="submit" class="post-action report-btn" title="Bildir" aria-label="Bildir"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#report"></use></svg></button>
                </form>
                <a href="<?= group_post_url($gp['slug'] ?? ($group['slug'] ?? ''), $gp['id']) ?>" class="post-action post-number-btn" title="Gönderi #<?= (int)$gp['id'] ?>">
                    #<?= (int)$gp['id'] ?>
                </a>
            <?php endif; ?>
        <?php else: ?>
            <a href="<?= BASE_PATH ?>/giris" class="post-action" title="Beğen: <?= (int)($gp['like_count'] ?? 0) ?>" aria-label="Beğen: <?= (int)($gp['like_count'] ?? 0) ?>"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#heart"></use></svg> <span class="post-action-count"><?= (int)($gp['like_count'] ?? 0) ?></span></a>
            <a href="<?= group_post_url($gp['slug'] ?? ($group['slug'] ?? ''), $gp['id']) ?>" class="post-action" title="Yorum: <?= (int)($gp['comment_count'] ?? 0) ?>" aria-label="Yorum: <?= (int)($gp['comment_count'] ?? 0) ?>"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#comment"></use></svg> <span class="post-action-count"><?= (int)($gp['comment_count'] ?? 0) ?></span></a>
            <?php if (empty($gp['deleted_at']) && (empty($gp['scheduled_at']) || strtotime($gp['scheduled_at'] . ' UTC') <= time())): ?>
                <?php $reshare_type = 'group_post'; $reshare_id = (int)$gp['id']; require __DIR__ . '/reshare-source-actions.php'; ?>
            <?php endif; ?>
            <a href="<?= BASE_PATH ?>/giris" class="post-action" title="Bildir" aria-label="Bildir"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#report"></use></svg></a>
            <a href="<?= group_post_url($gp['slug'] ?? ($group['slug'] ?? ''), $gp['id']) ?>" class="post-action post-number-btn" title="Gönderi #<?= (int)$gp['id'] ?>">
                #<?= (int)$gp['id'] ?>
            </a>
        <?php endif; ?>
        <?php if (empty($gp['deleted_at'])): ?>
            <?php
            $share = [
                'path' => group_post_url($gp['slug'] ?? ($group['slug'] ?? ''), $gp['id']),
                'notice' => 'Özel topluluk gönderilerini yalnızca üyeler ve yöneticiler görebilir.',
                'embed_path' => embed_share_url('group', $gp, $poster ?: null),
            ];
            require __DIR__ . '/share-menu.php';
            unset($share);
            ?>
        <?php endif; ?>
    </div>

    <?php if (!empty($current_user_id) && empty($hide_comment_form)): ?>
    <div class="post-card-comment-form">
        <form method="POST" action="<?= group_post_url($gp['slug'] ?? ($group['slug'] ?? ''), $gp['id']) ?>" class="form-no-padding">
            <input type="hidden" name="action" value="create_comment">
            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
            <input type="hidden" name="referer" value="<?= htmlspecialchars((string)($_SERVER['REQUEST_URI'] ?? '')) ?>">
            <label for="reply-content-g<?= (int)$gp['id'] ?>" class="sr-only">Yorum metni</label>
            <input id="reply-content-g<?= (int)$gp['id'] ?>" type="text" name="content" placeholder="Yorum yaz..." maxlength="500" required class="post-card-comment-input">
            <button type="submit" class="sr-only">Gönder</button>
        </form>
    </div>
    <?php endif; ?>
</article>
