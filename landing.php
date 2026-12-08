<?php
/**
 * Simplified guest landing page using the site index layout.
 * Keeps the header/search intact and replaces index-specific logged-in widgets with landing CTAs.
 */
$extra_body_classes = 'page-landing-basic';
$META_DESCRIPTION = "Mevzuat Raporu, içerik odaklı ve gizliliğe önem veren bir sosyal ağdır. Gönderileri keşfedin, topluluklara katılın ve etkinlikleri takip edin.";
$prepare_landing_pagination = static function () {
    if (get_current_user_id()) {
        header('Location: ' . home_url());
        exit;
    }
    return get_landing_feed_paginated(15, $_GET['after'] ?? null, $_GET['before'] ?? null);
};
require_once __DIR__ . '/includes/landing_header.php';

$register_url = BASE_PATH . (use_clean_urls() ? '/kayit' : '/register.php');
$login_url = BASE_PATH . (use_clean_urls() ? '/giris' : '/login.php');

$posts = $pagination['posts'];
$test_post_ids = [];
foreach ($posts as $feed_post) {
    if (($feed_post['type'] ?? 'post') === 'post' && !empty($feed_post['test'])) {
        $test_post_ids[] = (int)$feed_post['id'];
    }
}
$test_groups = batch_get_test_groups_for_posts($test_post_ids, null, false);
foreach ($posts as &$feed_post) {
    if (($feed_post['type'] ?? 'post') === 'post' && isset($test_groups[$feed_post['id']])) {
        $feed_post['test_group'] = $test_groups[$feed_post['id']];
    }
}
unset($feed_post);
$has_next = $pagination['has_next'] ?? false;
$has_prev = $pagination['has_prev'] ?? false;
$first_id = $pagination['first_id'] ?? null;
$last_id = $pagination['last_id'] ?? null;

// Ensure image attachments are hydrated for guest feed posts.
if (!empty($posts) && function_exists('batch_get_images_for_posts')) {
    $post_ids = array_column(array_filter($posts, function($item) { return isset($item['type']) && $item['type'] === 'post'; }), 'id');
    $images_map = batch_get_images_for_posts($post_ids);
    foreach ($posts as &$post) {
        if (($post['type'] ?? 'post') === 'post' && empty($post['image']) && !empty($post['image_id'])) {
            $post['image'] = $images_map[$post['id']] ?? null;
        }
    }
    unset($post);
}

$trending_tags = [];
if (function_exists('get_trending_tags')) {
    $trending_tags = remember_homepage_public_data('trending-tags-guest', fn() => get_trending_tags(10));
}

$newest_users = [];
try {
    // Keep presence preferences out of the shared cache so disabling the dot takes effect on the next visit.
    $newest_users = query(
        "SELECT id, username, profile_image, is_online, show_online_indicator, created_at
         FROM users
         WHERE deleted_at IS NULL AND email_verified = 1
         ORDER BY created_at DESC
         LIMIT 18"
    )->fetchAll(PDO::FETCH_ASSOC);
    shuffle($newest_users);
} catch (Throwable $e) {
    error_log('Landing newest users query failed: ' . $e->getMessage());
    $newest_users = [];
}
?>

<div class="main-container">
    <aside class="sidebar sidebar-left sidebar-card">
        <div class="sidebar-section mb-12">
            <div class="sidebar-section-title">Gezinti</div>
            <ul class="side-menu no-margin">
                <li><a href="<?= home_url() ?>"><span class="menu-icon icon-home" aria-hidden="true"></span>Ana Sayfa</a></li>
                <li><a href="<?= BASE_PATH ?>/topluluklar"><span class="menu-icon icon-users" aria-hidden="true"></span>Topluluklar</a></li>
                <li><a href="<?= BASE_PATH ?><?= use_clean_urls() ? '/etkinlikler' : '/events.php' ?>"><span class="menu-icon icon-calendar" aria-hidden="true"></span>Etkinlikler</a></li>
                <li><a href="<?= BASE_PATH ?>/tas-kagit-makas"><span class="menu-icon icon-rock-paper-scissors" aria-hidden="true"></span>Taş, Kâğıt, Makas</a></li>
                <li><a href="<?= $login_url ?>"><span class="menu-icon icon-star" aria-hidden="true"></span>Favoriler</a></li>
            </ul>
        </div>
        <div class="sidebar-section invite">
            <a href="<?= BASE_PATH ?>/davet-et" class="invite-btn">📩 Davet Et</a>
        </div>
    </aside>
    <main id="site-content" class="content-area" tabindex="-1">
        <div class="guest-landing">
            <div class="guest-inner">
                <div class="guest-copy">
                    <h1 class="guest-title">Mevzuat Raporu'na hoş geldiniz!</h1>
                    <p class="guest-text">Mevzuat Raporu kişisel verilerin gizliliğine özen gösteren, sizi izlemeyen , sadece içeriğe odaklı, rahat bir sosyal medya platformudur.</p>
                </div>
                <div class="join-actions">
                    <div class="join-actions-register">
                        <a href="<?= $register_url ?>" class="btn btn-post btn-post-landing">Kayıt Ol</a>
                    </div>
                    <div class="join-actions-login">
                        <a href="<?= $login_url ?>" class="btn btn-outline btn-outline-landing">Giriş Yap</a>
                    </div>
                </div>
            </div>
        </div>

        <div class="timeline-tabs">
            <div class="tab-links">
                <a href="<?= BASE_PATH ?>/" class="tab-link active" aria-current="page">Akış</a>
                <span class="tab-link muted">Kuyruk</span>
            </div>
        </div>

        <div class="posts-feed">
            <h2 class="sr-only">Akış gönderileri</h2>
            <?php if (empty($posts)): ?>
                <div class="empty-state">
                    <div class="empty-state-icon">📝</div>
                    <p>Henüz gönderi yok. İlk paylaşımları görmek için kayıt ol.</p>
                </div>
            <?php else: ?>
                <?php foreach ($posts as $item): ?>
                    <?php if (($item['type'] ?? 'post') === 'group_post') {
                        $gp = $item;
                        require __DIR__ . '/templates/group-post-card.php';
                    } else {
                        $post = $item;
                        require __DIR__ . '/templates/post-card.php';
                    } ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <?php if ($has_prev || $has_next): ?>
        <div class="footer-cta">
            <div class="footer-actions">
                <?php if ($has_prev && $first_id): ?>
                    <form method="GET" class="inline-form">
                        <input type="hidden" name="before" value="<?= htmlspecialchars($first_id) ?>">
                        <button type="submit" class="btn btn-join">‹ Önceki</button>
                    </form>
                <?php endif; ?>
                <?php if ($has_next && $last_id): ?>
                    <form method="GET" class="inline-form">
                        <input type="hidden" name="after" value="<?= htmlspecialchars($last_id) ?>">
                        <button type="submit" class="btn btn-join">Sonraki ›</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </main>

    <aside class="sidebar sidebar-right sidebar-card">
        <div class="sidebar-section new-users-section">
            <div class="sidebar-title">Yeniler</div>
            <?php if (!empty($newest_users)): ?>
                <div class="new-users-grid">
                    <?php foreach ($newest_users as $new_user): ?>
                        <a href="<?= htmlspecialchars(profile_url($new_user['username']), ENT_QUOTES, 'UTF-8') ?>" class="new-user-item" title="@<?= htmlspecialchars($new_user['username']) ?>">
                            <?= render_user_avatar($new_user, 40, 'new-user-avatar', false, true) ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="sidebar-note">Henüz yeni kullanıcı bulunmuyor.</div>
            <?php endif; ?>
        </div>

        <div class="sidebar-section">
            <div class="sidebar-title">Mevzuatlar</div>
            <?php if (!empty($trending_tags)): ?>
                <div class="tag-navigation">
                    <?php foreach ($trending_tags as $tag):
                        $tag_clean = ltrim($tag['tag'], '#');
                    ?>
                        <a href="<?= BASE_PATH ?>/ara?tag=<?= urlencode($tag_clean) ?>" class="tag-nav-item"><?= htmlspecialchars($tag_clean) ?></a>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="sidebar-note">Henüz popüler etiket yok. Kaydolup ilk #etiketini paylaş.</div>
            <?php endif; ?>
        </div>
    </aside>
</div>

<?php require_once __DIR__ . '/includes/footer.php';
