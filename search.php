<?php
$extra_stylesheets = ['community-cards.css'];
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/functions.php';

$user_id = get_current_user_id();

// Get search parameters
$tag = $_GET['tag'] ?? '';
$query = $_GET['q'] ?? '';
$search_query = trim((string)$query);
$search_query = ltrim($search_query, '@');
$view = $_GET['view'] ?? '';
$user_content_views = [
    'gonderiler' => 'user_posts',
    'anketler' => 'user_polls',
    'gunlukler' => 'user_articles',
];
if (isset($_GET['user_content_slug'], $user_content_views[$_GET['user_content_slug']])) {
    $view = $user_content_views[$_GET['user_content_slug']];
} elseif (isset($_GET['view'], $_GET['username']) && in_array($view, ['user_posts', 'user_polls', 'user_articles'], true) && use_clean_urls()) {
    header('Location: ' . user_content_search_url($_GET['username'], $view, $_GET['page'] ?? 1), true, 301);
    exit;
}
$page = max(1, (int)($_GET['page'] ?? 1));
// Tabs (no JS): posts | tags | users | groups
$tab = $_GET['tab'] ?? 'posts';
if ($tab === 'kullanici') {
    $tab = 'users';
}
$render_tab = ($tab === 'users') ? 'kullanici' : $tab;
$is_user_view = $tab === 'users' || in_array($view, ['newest_users', 'active_users'], true);
if ($is_user_view) {
    ensure_user_profile_image_column();
}

// Pagination settings
$items_per_page = 40;
$offset = ($page - 1) * $items_per_page;

// Prepare search query
$search_results = [];
$search_polls = [];
$search_articles = [];
$poll_options = [];
$user_results = [];
$group_results = [];
$card_results = [];
$card_post_results = [];
$card_post_total = 0;
$search_title = '';
$total_pages = 1;

if ($view === 'user_posts') {
    // Show all posts for a specific user
    $username = $_GET['username'] ?? '';
    if (empty($username)) {
        header('Location: ' . BASE_PATH . '/');
        exit;
    }
    
    $target_user = get_user_by_username($username);
    if (!$target_user) {
        $search_title = 'Kullanici Bulunamadi';
        $search_results = [];
    } else {
        $search_title = '@' . htmlspecialchars($username) . '\'nin Gonderileri';
        $pdo = db_connect();
        
        // Get total count
        $count_stmt = $pdo->prepare("
            SELECT COUNT(*) as total
            FROM posts
            WHERE user_id = ? AND deleted_at IS NULL AND parent_id IS NULL
              AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
        ");
        $count_stmt->execute([$target_user['id']]);
        $total_count = $count_stmt->fetch()['total'];
        $total_pages = ceil($total_count / $items_per_page);
        
        // Get paginated posts
        $stmt = $pdo->prepare("
            SELECT p.*, u.username, u.is_premium,
                    COUNT(DISTINCT l.id) as like_count,
                    COUNT(DISTINCT r.id) as comment_count,
                    CASE WHEN ul.post_id IS NOT NULL THEN 1 ELSE 0 END as user_has_liked
             FROM posts p
             JOIN users u ON p.user_id = u.id
             LEFT JOIN likes l ON p.id = l.post_id
             LEFT JOIN posts r ON p.id = r.parent_id AND r.deleted_at IS NULL
             LEFT JOIN likes ul ON p.id = ul.post_id AND ul.user_id = ?
             WHERE p.user_id = ? AND p.deleted_at IS NULL AND p.parent_id IS NULL
               AND (p.scheduled_at IS NULL OR p.scheduled_at <= UTC_TIMESTAMP())
             GROUP BY p.id
             ORDER BY p.created_at DESC
             LIMIT ? OFFSET ?
        ");
        $stmt->execute([$user_id ?: 0, $target_user['id'], $items_per_page, $offset]);
        $search_results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} elseif ($view === 'newest_users') {
    $search_title = 'Yeni Üyeler';
    $stmt = query(
        "SELECT id, username, profile_image, bio, created_at, is_online, show_online_indicator FROM users WHERE deleted_at IS NULL AND email_verified = 1 ORDER BY created_at DESC LIMIT 50"
    );
    $user_results = $stmt->fetchAll(PDO::FETCH_ASSOC);
} elseif ($view === 'active_users') {
    $search_title = 'Aktif Üyeler';
    $pdo = db_connect();
    
    // Get total count
    $count_stmt = $pdo->query("
        SELECT COUNT(DISTINCT u.id) as total
        FROM users u
        JOIN posts p ON u.id = p.user_id
        WHERE u.is_online = 1 AND u.email_verified = 1 AND p.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
    ");
    $total_count = $count_stmt->fetch()['total'];
    $total_pages = ceil($total_count / $items_per_page);
    
    // Get paginated results
    $stmt = $pdo->prepare("
        SELECT DISTINCT u.id, u.username, u.profile_image, u.bio, u.created_at, u.is_online, u.show_online_indicator, u.last_activity, COUNT(p.id) as post_count
        FROM users u
        JOIN posts p ON u.id = p.user_id
        WHERE u.is_online = 1 AND u.email_verified = 1 AND p.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
        GROUP BY u.id
        ORDER BY post_count DESC
        LIMIT ? OFFSET ?
    ");
    $stmt->execute([$items_per_page, $offset]);
    $user_results = $stmt->fetchAll(PDO::FETCH_ASSOC);
} elseif ($tab === 'tags' || $tag) {
    // Tag search with relevancy sorting
    $active_tag = $tag ?: ltrim($query, '#');
    if ($active_tag) { record_tag_click($active_tag); }
    $search_title = '#' . htmlspecialchars($active_tag);
    $pdo = db_connect();
    
    // Get total count for pagination
    $count_stmt = $pdo->prepare("
        SELECT COUNT(*) as total
        FROM posts p
        WHERE p.deleted_at IS NULL 
          AND p.parent_id IS NULL
          AND (p.scheduled_at IS NULL OR p.scheduled_at <= UTC_TIMESTAMP())
          AND p.content LIKE ?
    ");
    $count_stmt->execute(['%#' . $active_tag . '%']);
    $total_count = $count_stmt->fetch()['total'];
    $total_pages = ceil($total_count / $items_per_page);
    
    // Get posts sorted by relevancy: likes + comments (engagement), then recency
    $stmt = $pdo->prepare("
        SELECT p.*, u.username, u.is_premium,
                COUNT(DISTINCT l.id) as like_count,
                COUNT(DISTINCT r.id) as comment_count,
                CASE WHEN ul.post_id IS NOT NULL THEN 1 ELSE 0 END as user_has_liked,
                (COUNT(DISTINCT l.id) * 0.5 + COUNT(DISTINCT r.id) * 1.0 - DATEDIFF(NOW(), p.created_at) * 0.1) as relevance_score
         FROM posts p
         JOIN users u ON p.user_id = u.id
         LEFT JOIN likes l ON p.id = l.post_id
         LEFT JOIN posts r ON p.id = r.parent_id AND r.deleted_at IS NULL
         LEFT JOIN likes ul ON p.id = ul.post_id AND ul.user_id = ?
         WHERE p.deleted_at IS NULL 
           AND p.parent_id IS NULL
           AND (p.scheduled_at IS NULL OR p.scheduled_at <= UTC_TIMESTAMP())
           AND p.content LIKE ?
         GROUP BY p.id
         ORDER BY relevance_score DESC, p.created_at DESC
         LIMIT ? OFFSET ?
    ");
    $stmt->execute([$user_id ?: 0, '%#' . $active_tag . '%', $items_per_page, $offset]);
    $search_results = $stmt->fetchAll(PDO::FETCH_ASSOC);
} elseif ($view === 'user_articles') {
    $username = $_GET['username'] ?? '';
    if (empty($username)) {
        header('Location: ' . BASE_PATH . '/');
        exit;
    }
    $target_user = get_user_by_username($username);
    if (!$target_user) {
        $search_title = 'Kullanıcı Bulunamadı';
    } else {
        $search_title = '@' . htmlspecialchars($target_user['username']) . ' · Günlükler';
        require_once __DIR__ . '/includes/content_visibility.php';
        try {
            $pdo = db_connect();
            $stmt = $pdo->prepare("SELECT id, user_id, post_id, group_post_id, title, subtitle, body, slug, created_at
                FROM articles
                WHERE user_id = ? AND kind = 'gunluk'
                ORDER BY created_at DESC, id DESC");
            $stmt->execute([(int)$target_user['id']]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $article) {
                if (can_view_article_content($article)) {
                    $search_articles[] = $article;
                }
            }
        } catch (Throwable $e) {
            error_log('user articles search error: ' . $e->getMessage());
        }
        $total_count = count($search_articles);
        $total_pages = max(1, (int)ceil($total_count / $items_per_page));
        $page = min($page, $total_pages);
        $offset = ($page - 1) * $items_per_page;
        $search_articles = array_slice($search_articles, $offset, $items_per_page);
        foreach ($search_articles as &$article) {
            if (!empty($article['post_id'])) {
                $feed_post = get_post((int)$article['post_id'], $user_id);
                if ($feed_post && (int)$feed_post['user_id'] === (int)$target_user['id']) {
                    $feed_post['article'] = $article;
                    $article['feed_post'] = $feed_post;
                }
            } elseif (!empty($article['group_post_id'])) {
                try {
                    $group_stmt = $pdo->prepare("SELECT gp.*, u.username, gt.name AS group_name, gt.slug,
                            ui.id AS image_id, ui.filename AS image_filename,
                            ui.publish_date AS image_publish_date, ui.tags AS image_tags, ui.user_id AS image_user_id,
                            (SELECT COUNT(*) FROM group_post_likes WHERE post_id = gp.id) AS like_count,
                            (SELECT COUNT(*) FROM group_post_likes WHERE post_id = gp.id AND user_id = ?) AS user_has_liked,
                            (SELECT COUNT(*) FROM group_post_comments WHERE post_id = gp.id) AS comment_count
                        FROM group_posts gp
                        JOIN users u ON u.id = gp.user_id
                        JOIN groups_table gt ON gt.id = gp.group_id
                        LEFT JOIN user_images ui ON ui.id = gp.image_id AND ui.deleted_at IS NULL
                        WHERE gp.id = ? AND gp.user_id = ? AND gp.deleted_at IS NULL
                        LIMIT 1");
                    $group_stmt->execute([$user_id ?: 0, (int)$article['group_post_id'], (int)$target_user['id']]);
                    $group_post = $group_stmt->fetch(PDO::FETCH_ASSOC);
                    if ($group_post) {
                        $group_post['article'] = $article;
                        $group_post['poll'] = null;
                        $group_post['test'] = null;
                        $group_post['image'] = !empty($group_post['image_id']) ? [
                            'id' => $group_post['image_id'],
                            'filename' => $group_post['image_filename'],
                            'publish_date' => $group_post['image_publish_date'],
                            'tags' => $group_post['image_tags'],
                            'user_id' => $group_post['image_user_id'],
                        ] : null;
                        $article['feed_group_post'] = $group_post;
                    }
                } catch (Throwable $e) {
                    error_log('user group journal card error: ' . $e->getMessage());
                }
            }
        }
        unset($article);
    }
} elseif ($view === 'user_polls') {
    $username = $_GET['username'] ?? '';
    if (empty($username)) {
        header('Location: ' . BASE_PATH . '/');
        exit;
    }
    $target_user = get_user_by_username($username);
    if (!$target_user) {
        $search_title = 'Kullanıcı Bulunamadı';
        $search_results = [];
    } else {
        $search_title = '@' . htmlspecialchars($username) . ' · Anketler';
        $pdo = db_connect();
        $count_stmt = $pdo->prepare("SELECT COUNT(*) as total FROM polls WHERE user_id = ?");
        $count_stmt->execute([$target_user['id']]);
        $total_count = $count_stmt->fetch()['total'];
        $total_pages = max(1, (int)ceil($total_count / $items_per_page));
        $page = min($page, $total_pages);
        $offset = ($page - 1) * $items_per_page;

        $stmt = $pdo->prepare("SELECT pol.*, p.content as post_content, p.id as post_id, gp.content as gp_content, gp.id as group_post_id, g.slug as group_slug
            FROM polls pol
            LEFT JOIN posts p ON pol.post_id = p.id
            LEFT JOIN group_posts gp ON pol.group_post_id = gp.id
            LEFT JOIN groups_table g ON gp.group_id = g.id
            WHERE pol.user_id = ?
            ORDER BY pol.created_at DESC
            LIMIT ? OFFSET ?");
        $stmt->execute([$target_user['id'], $items_per_page, $offset]);
        $search_polls = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($search_polls) {
            $poll_ids = array_column($search_polls, 'id');
            $placeholders = implode(',', array_fill(0, count($poll_ids), '?'));
            $opts = $pdo->prepare("SELECT poll_id, id, text, votes_count FROM poll_options WHERE poll_id IN ($placeholders) ORDER BY id ASC");
            $opts->execute($poll_ids);
            foreach ($opts->fetchAll(PDO::FETCH_ASSOC) as $option) {
                $poll_options[$option['poll_id']][] = $option;
            }
        }
    }
} elseif ($tab === 'users' && $search_query) {
    // User search
    $search_title = 'Kullanıcılar: "' . htmlspecialchars($search_query) . '"';
    $stmt = query(
        "SELECT id, username, profile_image, bio, created_at, is_online, show_online_indicator
         FROM users
         WHERE deleted_at IS NULL
           AND email_verified = 1
           AND username LIKE ?
         ORDER BY username ASC
         LIMIT 50",
        ['%' . $search_query . '%']
    );
    $user_results = $stmt->fetchAll(PDO::FETCH_ASSOC);
} elseif ($tab === 'groups' && $query) {
    // Groups search
    $search_title = 'Topluluklar: "' . htmlspecialchars($query) . '"';
    $stmt = query(
        "SELECT 
            g.id, g.name, g.slug, g.description,
            (SELECT COUNT(*) FROM group_members gm WHERE gm.group_id = g.id) as member_count,
            (SELECT COUNT(*) FROM group_posts gp WHERE gp.group_id = g.id) as post_count
         FROM groups_table g
         WHERE g.name LIKE ? OR g.description LIKE ?
         ORDER BY member_count DESC, g.name ASC
         LIMIT 50",
        ['%' . $query . '%', '%' . $query . '%']
    );
    $group_results = $stmt->fetchAll(PDO::FETCH_ASSOC);
} elseif ($query) {
    // Text search
    $search_title = 'Gönderiler: "' . htmlspecialchars($query) . '"';
    $stmt = query(
        "SELECT p.*, u.username, u.is_premium,
                COUNT(DISTINCT l.id) as like_count,
                COUNT(DISTINCT r.id) as comment_count,
                CASE WHEN ul.post_id IS NOT NULL THEN 1 ELSE 0 END as user_has_liked
         FROM posts p
         JOIN users u ON p.user_id = u.id
         LEFT JOIN likes l ON p.id = l.post_id
         LEFT JOIN posts r ON p.id = r.parent_id AND r.deleted_at IS NULL
         LEFT JOIN likes ul ON p.id = ul.post_id AND ul.user_id = ?
         WHERE p.deleted_at IS NULL 
           AND p.parent_id IS NULL
           AND (p.scheduled_at IS NULL OR p.scheduled_at <= UTC_TIMESTAMP())
           AND (p.content LIKE ?)
         GROUP BY p.id
         ORDER BY p.created_at DESC
         LIMIT 50",
        [$user_id ?: 0, '%' . $query . '%']
    );
    $search_results = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

if ($view === '' && in_array($tab, ['posts', 'tags'], true) && ($tag !== '' || trim($query) !== '') && community_cards_enabled()) {
    try {
        $pdo = db_connect();
        $card_results = community_card_search($pdo, $tag ?: $query, $user_id, is_admin(), $tab === 'tags' || $tag !== '');
        $card_posts = community_card_search_posts($pdo, array_column($card_results, 'id'), $user_id, $items_per_page, $offset, is_admin());
        $card_post_results = $card_posts['posts'];
        $card_post_total = $card_posts['total'];
        $total_pages = max($total_pages, (int)ceil($card_post_total / $items_per_page));
    } catch (Throwable $e) {
        error_log('Community card search: ' . $e->getMessage());
        $card_search_error = 'Kart araması tamamlanamadı. Lütfen tekrar deneyin.';
    }
}

if (!empty($search_results) && isset($search_results[0]['content'])) {
    $search_ids = array_column($search_results, 'id');
    $search_articles = function_exists('batch_get_articles_for_posts') ? batch_get_articles_for_posts($search_ids) : [];
    $search_images = function_exists('batch_get_images_for_posts') ? batch_get_images_for_posts($search_ids) : [];
    foreach ($search_results as &$search_post) {
        $search_post['article'] = $search_articles[$search_post['id']] ?? null;
        if (!isset($search_post['image'])) {
            $search_post['image'] = $search_images[$search_post['id']] ?? null;
        }
    }
    unset($search_post);
}

$csrf_token = generate_csrf_token();
?>

<div class="main-container search-layout">
    <!-- Left Sidebar -->
    <aside class="sidebar sidebar-left">
        <div class="sidebar-section">
            <div class="sidebar-title">Navigasyon</div>
            <ul class="sidebar-list">
                <li><a href="<?= home_url() ?>">← Ana Sayfa</a></li>
                <li><a href="<?= search_url() ?>"><span class="menu-icon icon-search" aria-hidden="true"></span>Arama</a></li>
            </ul>
        </div>
        
    </aside>

    <main id="site-content" class="content-area" tabindex="-1">
        <h1 class="section-title">🔍 Arama</h1>

          <!-- Tabs (no JS) -->
          <div class="tabs">
            <?php 
                $base = search_url();
                $qparam = $query ? ('&q=' . urlencode($query)) : '';
            ?>
                <a href="<?= $base ?>?tab=posts<?= $qparam ?>" 
                    class="tab <?= $tab==='posts' && !$is_user_view && !in_array($view, ['user_polls', 'user_articles'], true) ? 'tab-active' : '' ?>">
                Gönderiler
            </a>
                <a href="<?= $base ?>?tab=tags<?= $qparam ?>" 
                    class="tab <?= $tab==='tags' ? 'tab-active' : '' ?>">
                Etiketler
            </a>
                <a href="<?= $base ?>?tab=kullanici<?= $qparam ?>" 
                    class="tab <?= $is_user_view ? 'tab-active' : '' ?>">
                Kullanıcılar
            </a>
                <a href="<?= $base ?>?tab=groups<?= $qparam ?>" 
                    class="tab <?= $tab==='groups' ? 'tab-active' : '' ?>">
                Topluluklar
            </a>
            <?php if ($view === 'user_polls'): ?>
                <a href="<?= htmlspecialchars(user_content_search_url($username, 'user_polls'), ENT_QUOTES, 'UTF-8') ?>" class="tab tab-active" aria-current="page">Anketler</a>
            <?php elseif ($view === 'user_articles'): ?>
                <a href="<?= htmlspecialchars(user_content_search_url($username, 'user_articles'), ENT_QUOTES, 'UTF-8') ?>" class="tab tab-active" aria-current="page">Günlükler</a>
            <?php endif; ?>
        </div>
        
        <!-- Search Form -->
        <div class="post-form-container mb-20">
            <form method="GET" action="<?= search_url() ?>" class="form-padded search-form" role="search">
                <input type="hidden" name="tab" value="<?= htmlspecialchars($render_tab) ?>">
                <label for="search-query" class="sr-only">Arama</label>
                <input 
                    type="search"
                    id="search-query"
                    name="q" 
                    placeholder="<?= $tab==='tags' ? 'Etiket ara (# ile veya # olmadan)' : ($tab==='users' ? 'Kullanıcı ara' : ($tab==='groups' ? 'Grup ara' : 'Gönderi ara')) ?>" 
                    value="<?= htmlspecialchars($query) ?>"
                    class="input-full"
                >
                <button type="submit" class="btn-post">Ara</button>
            </form>
        </div>

        <?php if ($search_title): ?>
            <h2 class="results-header">
                <?php if ($view === 'user_polls'): ?>
                    <?= $search_title ?> (<?= (int)($total_count ?? 0) ?> anket)
                <?php elseif ($view === 'user_articles'): ?>
                    <?= $search_title ?> (<?= (int)($total_count ?? 0) ?> günlük)
                <?php elseif ($is_user_view): ?>
                    <?= $search_title ?> (<?= count($user_results) ?> kullanıcı)
                <?php elseif ($tab === 'groups'): ?>
                    <?= $search_title ?> (<?= count($group_results) ?> grup)
                <?php else: ?>
                    Arama Sonuçları: <?= $search_title ?> (<?= count($search_results) + count($card_results) + count($card_post_results) ?> sonuç)
                <?php endif; ?>
            </h2>
        <?php endif; ?>

        <!-- Search Results -->
        <div class="posts-feed">
            <?php if (isset($card_search_error)): ?><p role="alert"><?= htmlspecialchars($card_search_error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <?php if ($card_results): ?>
                <section class="sidebar-section" aria-label="Topluluk kartları">
                    <h2 class="sidebar-title">Topluluk kartları</h2>
                    <div class="community-card-search-grid">
                        <?php foreach ($card_results as $gridCard):
                            require __DIR__ . '/templates/community-card-search-item.php';
                        endforeach; unset($gridCard); ?>
                    </div>
                </section>
            <?php endif; ?>
            <?php foreach ($card_post_results as $gp):
                $current_user_id = $user_id;
                require __DIR__ . '/templates/group-post-card.php';
            endforeach; unset($gp); ?>
            <?php if ($is_user_view): ?>
                <?php if (empty($user_results)): ?>
                    <div class="empty-state">
                        <?php if ($search_query): ?>
                            <p>Aramanızla eşleşen kullanıcı bulunamadı.</p>
                            <a href="<?= search_url() ?>?tab=kullanici">Aramayı temizle</a>
                        <?php elseif ($view === 'newest_users' || $view === 'active_users'): ?>
                            <p>Henüz kullanıcı bulunamadı.</p>
                        <?php else: ?>
                            <p>Kullanıcı bulmak için kullanıcı adıyla arama yapın.</p>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <ul class="search-user-list">
                            <?php foreach ($user_results as $u): ?>
                                <li class="search-user-result">
                                    <a href="<?= htmlspecialchars(profile_url($u['username']), ENT_QUOTES, 'UTF-8') ?>" class="search-user-link">
                                        <?= render_user_avatar($u, 48, 'search-user-avatar', false) ?>
                                        <span class="search-user-info">
                                            <span class="search-user-name">@<?= htmlspecialchars($u['username']) ?></span>
                                            <?php if (!empty(trim($u['bio'] ?? ''))): ?>
                                                <span class="search-user-bio"><?= htmlspecialchars(mb_strimwidth($u['bio'], 0, 160, '…')) ?></span>
                                            <?php endif; ?>
                                            <span class="search-user-meta">
                                                <?php if (!empty($u['is_online'])): ?>
                                                    <span class="search-user-online"><span class="status-dot online" aria-hidden="true"></span>Çevrimiçi</span>
                                                <?php endif; ?>
                                                <?php if ($view === 'active_users'): ?>
                                                    <span><?= (int)$u['post_count'] ?> gönderi</span>
                                                <?php else: ?>
                                                    <span>Katılım: <?= date('d.m.Y', strtotime($u['created_at'])) ?></span>
                                                <?php endif; ?>
                                            </span>
                                        </span>
                                        <span class="search-user-arrow" aria-hidden="true">→</span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                    </ul>
                    
                    <!-- Pagination for Active Users -->
                    <?php if ($view === 'active_users' && $total_pages > 1): ?>
                    <div style="padding:15px;text-align:center;border-top:1px solid #eee;">
                        <div style="display:flex;gap:5px;justify-content:center;flex-wrap:wrap;margin-bottom:10px;">
                            <?php if ($page > 1): ?>
                                <a href="?view=active_users&page=1" class="pagination-link" style="padding:6px 10px;border:1px solid #ddd;border-radius:3px;text-decoration:none;color:#666;">« İlk</a>
                                <a href="?view=active_users&page=<?= $page - 1 ?>" class="pagination-link" style="padding:6px 10px;border:1px solid #ddd;border-radius:3px;text-decoration:none;color:#666;">‹ Önceki</a>
                            <?php endif; ?>
                            
                            <?php
                            // Show page numbers
                            $start_page = max(1, $page - 2);
                            $end_page = min($total_pages, $page + 2);
                            
                            if ($start_page > 1) echo '<span style="padding:6px 10px;">...</span>';
                            
                            for ($i = $start_page; $i <= $end_page; $i++) {
                                if ($i == $page) {
                                    echo '<span style="padding:6px 10px;background:#407b28;color:#fff;border-radius:3px;font-weight:bold;">' . $i . '</span>';
                                } else {
                                    echo '<a href="?view=active_users&page=' . $i . '" style="padding:6px 10px;border:1px solid #ddd;border-radius:3px;text-decoration:none;color:#666;">' . $i . '</a>';
                                }
                            }
                            
                            if ($end_page < $total_pages) echo '<span style="padding:6px 10px;">...</span>';
                            ?>
                            
                            <?php if ($page < $total_pages): ?>
                                <a href="?view=active_users&page=<?= $page + 1 ?>" class="pagination-link" style="padding:6px 10px;border:1px solid #ddd;border-radius:3px;text-decoration:none;color:#666;">Sonraki ›</a>
                                <a href="?view=active_users&page=<?= $total_pages ?>" class="pagination-link" style="padding:6px 10px;border:1px solid #ddd;border-radius:3px;text-decoration:none;color:#666;">Son »</a>
                            <?php endif; ?>
                        </div>
                        <div style="font-size:12px;color:#999;">
                            Sayfa <?= $page ?> / <?= $total_pages ?> (Toplam: <?= $total_count ?? 0 ?> üye)
                        </div>
                    </div>
                    <?php endif; ?>
                <?php endif; ?>
            <?php elseif ($view === 'user_articles'): ?>
                <?php if ($target_user): ?>
                    <div class="search-poll-author">
                        <?= render_user_avatar($target_user, 40, 'search-poll-avatar') ?>
                        <div class="search-poll-author-info">
                            <a href="<?= htmlspecialchars(profile_url($target_user['username']), ENT_QUOTES, 'UTF-8') ?>" class="search-user-name">@<?= htmlspecialchars($target_user['username']) ?></a>
                            <span class="muted small">Yayınlanan günlükler</span>
                        </div>
                        <a href="<?= htmlspecialchars(profile_url($target_user['username']), ENT_QUOTES, 'UTF-8') ?>" class="btn-outline">Profili Gör</a>
                    </div>
                <?php endif; ?>
                <?php if (empty($search_articles)): ?>
                    <div class="empty-state">
                        <p><?= $target_user ? 'Bu kullanıcıya ait görüntülenebilir günlük bulunamadı.' : 'Kullanıcı bulunamadı.' ?></p>
                        <a href="<?= search_url() ?>?tab=kullanici">Kullanıcı ara</a>
                    </div>
                <?php else: ?>
                    <?php foreach ($search_articles as $article): ?>
                        <?php if (!empty($article['feed_post'])): ?>
                            <?php $post = $article['feed_post']; require __DIR__ . '/templates/post-card.php'; ?>
                        <?php elseif (!empty($article['feed_group_post'])): ?>
                            <?php $gp = $article['feed_group_post']; $hide_comment_form = true; require __DIR__ . '/templates/group-post-card.php'; unset($hide_comment_form); ?>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <?php if ($total_pages > 1): ?>
                        <nav class="search-poll-pagination" aria-label="Günlük sayfaları">
                            <?php if ($page > 1): ?>
                                <a href="<?= htmlspecialchars(user_content_search_url($target_user['username'], 'user_articles', $page - 1), ENT_QUOTES, 'UTF-8') ?>" class="btn-outline" rel="prev">← Önceki</a>
                            <?php endif; ?>
                            <span class="muted small">Sayfa <?= $page ?> / <?= $total_pages ?></span>
                            <?php if ($page < $total_pages): ?>
                                <a href="<?= htmlspecialchars(user_content_search_url($target_user['username'], 'user_articles', $page + 1), ENT_QUOTES, 'UTF-8') ?>" class="btn-outline" rel="next">Sonraki →</a>
                            <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            <?php elseif ($view === 'user_polls'): ?>
                <?php if ($target_user): ?>
                    <div class="search-poll-author">
                        <?= render_user_avatar($target_user, 40, 'search-poll-avatar') ?>
                        <div class="search-poll-author-info">
                            <a href="<?= htmlspecialchars(profile_url($target_user['username']), ENT_QUOTES, 'UTF-8') ?>" class="search-user-name">@<?= htmlspecialchars($target_user['username']) ?></a>
                            <span class="muted small">En yeni anketlerden başlayarak</span>
                        </div>
                        <a href="<?= htmlspecialchars(profile_url($target_user['username']), ENT_QUOTES, 'UTF-8') ?>" class="btn-outline">Profili Gör</a>
                    </div>
                <?php endif; ?>
                <?php if (empty($search_polls)): ?>
                    <div class="empty-state">
                        <p><?= $target_user ? 'Bu kullanıcıya ait anket bulunamadı.' : 'Kullanıcı bulunamadı.' ?></p>
                        <a href="<?= search_url() ?>?tab=kullanici">Kullanıcı ara</a>
                    </div>
                <?php else: ?>
                    <div class="search-poll-list">
                    <?php foreach ($search_polls as $pol): ?>
                        <?php
                            $opt_rows = $poll_options[$pol['id']] ?? [];
                            $total_votes = (int)array_sum(array_column($opt_rows, 'votes_count'));
                            $poll_title = trim($pol['title'] ?? '');
                            $poll_content = trim(strip_tags($pol['post_content'] ?? $pol['gp_content'] ?? ''));
                            $poll_title = $poll_title !== '' ? $poll_title : ($poll_content !== '' ? $poll_content : 'Anket');
                            $poll_slug = ($pol['slug'] ?? '') ?: (generate_slug($poll_title) . '-' . (int)$pol['id']);
                            $poll_url = BASE_PATH . '/anket/' . rawurlencode($poll_slug) . '/' . (int)$pol['id'];
                        ?>
                        <article class="search-poll-card" aria-labelledby="search-poll-title-<?= (int)$pol['id'] ?>">
                            <header class="search-poll-card-header">
                                <span class="search-poll-label">Anket</span>
                                <time class="muted small" datetime="<?= htmlspecialchars(date('c', strtotime($pol['created_at'])), ENT_QUOTES, 'UTF-8') ?>"><?= format_time($pol['created_at']) ?></time>
                            </header>
                            <h3 class="search-poll-title" id="search-poll-title-<?= (int)$pol['id'] ?>">
                                <a href="<?= htmlspecialchars($poll_url, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($poll_title) ?></a>
                            </h3>
                            <?php if ($poll_content !== '' && $poll_content !== $poll_title): ?>
                                <p class="search-poll-description"><?= htmlspecialchars(mb_strimwidth($poll_content, 0, 240, '…')) ?></p>
                            <?php endif; ?>
                            <?php if ($opt_rows): ?>
                                <style nonce="<?= htmlspecialchars($csp_nonce, ENT_QUOTES, 'UTF-8') ?>">
                                <?php foreach ($opt_rows as $o): ?>
                                    .search-poll-fill-<?= (int)$o['id'] ?> { width: <?= $total_votes ? round((int)$o['votes_count'] / $total_votes * 100, 1) : 0 ?>%; }
                                <?php endforeach; ?>
                                </style>
                                <div class="search-poll-options">
                                    <?php foreach ($opt_rows as $o): ?>
                                        <?php $percentage = $total_votes ? round((int)$o['votes_count'] / $total_votes * 100, 1) : 0; ?>
                                        <div class="poll-result-row">
                                            <div class="poll-result-header">
                                                <span class="poll-result-text"><?= htmlspecialchars($o['text']) ?></span>
                                                <span class="poll-result-stats"><?= $percentage ?>% · <?= (int)$o['votes_count'] ?> oy</span>
                                            </div>
                                            <div class="poll-bar" aria-hidden="true">
                                                <div class="poll-bar-fill search-poll-fill-<?= (int)$o['id'] ?>"></div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <p class="muted small">Bu anketin seçenekleri bulunamadı.</p>
                            <?php endif; ?>
                            <footer class="search-poll-card-footer">
                                <span class="search-poll-total"><?= $total_votes ?> oy · <?= count($opt_rows) ?> seçenek</span>
                                <div class="search-poll-actions">
                                    <?php if (!empty($pol['post_id'])): ?>
                                        <a href="<?= htmlspecialchars(get_post_url($pol['post_id'], $target_user['username']), ENT_QUOTES, 'UTF-8') ?>" class="btn-outline">Gönderiyi Gör</a>
                                    <?php elseif (!empty($pol['group_post_id'])): ?>
                                        <a href="<?= htmlspecialchars(group_post_url($pol['group_slug'] ?? '', $pol['group_post_id']), ENT_QUOTES, 'UTF-8') ?>" class="btn-outline">Grup Gönderisini Gör</a>
                                    <?php endif; ?>
                                    <a href="<?= htmlspecialchars($poll_url, ENT_QUOTES, 'UTF-8') ?>" class="btn-post">Anketi Gör →</a>
                                </div>
                            </footer>
                        </article>
                    <?php endforeach; ?>
                    </div>
                    <?php if ($total_pages > 1): ?>
                        <nav class="search-poll-pagination" aria-label="Anket sayfaları">
                            <?php if ($page > 1): ?>
                                <a href="<?= htmlspecialchars(user_content_search_url($username, 'user_polls', $page - 1), ENT_QUOTES, 'UTF-8') ?>" class="btn-outline" rel="prev">← Önceki</a>
                            <?php endif; ?>
                            <span class="muted small">Sayfa <?= $page ?> / <?= $total_pages ?></span>
                            <?php if ($page < $total_pages): ?>
                                <a href="<?= htmlspecialchars(user_content_search_url($username, 'user_polls', $page + 1), ENT_QUOTES, 'UTF-8') ?>" class="btn-outline" rel="next">Sonraki →</a>
                            <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            <?php elseif ($tab === 'groups'): ?>
                <?php if (empty($group_results) && $query): ?>
                    <div class="empty-state">
                        <p>Aramanızla eşleşen grup bulunamadı.</p>
                        <a href="<?= search_url() ?>?tab=groups" style="color:#407b28;">← Aramayı temizle</a>
                    </div>
                <?php elseif (empty($group_results)): ?>
                    <div class="empty-state">
                        <p>Grup aramak için yukarıdaki formu kullanın.</p>
                    </div>
                <?php else: ?>
                    <div style="padding:10px 15px;">
                        <ul class="sidebar-list">
                            <?php foreach ($group_results as $g): ?>
                                <li>
                                    <a href="<?= group_url($g['slug']) ?>">
                                        <span style="font-weight:600;"><?= htmlspecialchars($g['name']) ?></span>
                                        <span class="text-muted" style="margin-left:6px;font-size:11px;">(<?= (int)$g['member_count'] ?> üye · <?= (int)$g['post_count'] ?> gönderi)</span>
                                    </a>
                                    <?php if (!empty($g['description'])): ?>
                                        <div style="font-size:11px;color:#666;margin-top:3px;">
                                            <?= htmlspecialchars(mb_strimwidth($g['description'], 0, 80, '…')) ?>
                                        </div>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <?php if (empty($search_results) && !$card_results && !$card_post_results && ($tag || $query)): ?>
                    <div class="empty-state">
                        <p>Aramanızla eşleşen gönderi bulunamadı.</p>
                        <a href="<?= search_url() ?>" style="color:#407b28;">← Aramayı temizle</a>
                    </div>
                <?php elseif (empty($search_results) && !$card_results && !$card_post_results): ?>
                    <div class="empty-state">
                        <p>Arama yapmak için yukarıdaki formu kullanın veya etiketlere tıklayın.</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($search_results as $post): ?>
                        <?php 
                        $current_user_id = $user_id;
                        require __DIR__ . '/templates/post-card.php'; 
                        ?>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($card_post_total > $items_per_page): ?>
                <nav class="search-poll-pagination" aria-label="Kartlı gönderi sayfaları">
                    <?php if ($page > 1): ?>
                        <a href="?<?= htmlspecialchars(http_build_query(['tab' => $tab, 'q' => $query, 'tag' => $tag, 'page' => $page - 1]), ENT_QUOTES, 'UTF-8') ?>">‹ Önceki</a>
                    <?php endif; ?>
                    <span class="muted small">Sayfa <?= $page ?> / <?= (int)ceil($card_post_total / $items_per_page) ?></span>
                    <?php if ($page < (int)ceil($card_post_total / $items_per_page)): ?>
                        <a href="?<?= htmlspecialchars(http_build_query(['tab' => $tab, 'q' => $query, 'tag' => $tag, 'page' => $page + 1]), ENT_QUOTES, 'UTF-8') ?>">Sonraki ›</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        </div>
    </main>

    <!-- Right Sidebar -->
    <aside class="sidebar sidebar-right">
        <div class="sidebar-section">
            <div class="sidebar-title">Mevzuatlar</div>
            <div class="tag-cloud">
                <?php $top_tags = get_top_tags(12); ?>
                <?php if (empty($top_tags)): ?>
                    <div class="muted small">Henüz etiket verisi yok.</div>
                <?php else: ?>
                    <?php foreach ($top_tags as $t): ?>
                        <a href="<?= search_url() ?>?tab=tags&q=<?= urlencode($t['tag']) ?>" class="post-tag tag-inline">#<?= htmlspecialchars($t['tag']) ?></a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </aside>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
