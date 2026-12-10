<?php /* EN + TR comments used. */
/**
 * Single Group Page - View group details and posts
 */
require_once __DIR__ . '/includes/header.php';

$user_id = get_current_user_id();
$slug = $_GET['slug'] ?? '';

if (!$slug) {
    header('Location: ' . BASE_PATH . '/topluluklar');
    exit;
}

if (USE_CLEAN_URLS && !empty($slug) && strpos($_SERVER['REQUEST_URI'], '/group.php') !== false) {
    header('HTTP/1.1 301 Moved Permanently');
    header('Location: ' . group_url($slug));
    exit;
}

// Get group details
$stmt = $pdo->prepare("
    SELECT g.*, u.username as creator_name
    FROM groups_table g
    LEFT JOIN users u ON g.created_by = u.id
    WHERE g.slug = ?
");
$stmt->execute([$slug]);
$group = $stmt->fetch();

if (!$group) {
    // Try canonical slug fallback (normalize unicode/diacritics)
    $canon_slug = generate_slug($slug);
    if ($canon_slug !== $slug) {
        $alt_stmt = $pdo->prepare("SELECT g.*, u.username as creator_name FROM groups_table g LEFT JOIN users u ON g.created_by = u.id WHERE g.slug = ?");
        $alt_stmt->execute([$canon_slug]);
        $alt_group = $alt_stmt->fetch();
        if ($alt_group) {
            header('HTTP/1.1 301 Moved Permanently');
            header('Location: ' . group_url($canon_slug));
            exit;
        }
    }

    // Check if this is a renamed slug — redirect to current slug (301)
    try {
        $histStmt = $pdo->prepare(
            "SELECT gt.slug FROM group_slug_history h
             JOIN groups_table gt ON gt.id = h.group_id
             WHERE h.old_slug = ?
             ORDER BY h.changed_at DESC
             LIMIT 1"
        );
        $histStmt->execute([$slug]);
        $current_slug = $histStmt->fetchColumn();
        if ($current_slug) {
            header('HTTP/1.1 301 Moved Permanently');
            header('Location: ' . group_url($current_slug));
            exit;
        }
    } catch (PDOException $e) {
        // table may not exist yet — fall through
    }

    header('Location: ' . BASE_PATH . '/topluluklar');
    exit;
}

// Check if user is member
$is_member = false;
$user_role = null;
if ($user_id) {
    $stmt = $pdo->prepare("
        SELECT role FROM group_members 
        WHERE group_id = ? AND user_id = ?
    ");
    $stmt->execute([$group['id'], $user_id]);
    $member = $stmt->fetch();
    if ($member) {
        $is_member = true;
        $user_role = $member['role'];
        set_group_viewed_at($user_id, $group['id']);
    }
}

// Handle admin privacy toggle
if ($user_id && $user_role === 'admin' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'toggle_privacy') {
    require_csrf();
    $new_priv = isset($_POST['is_private']) ? 1 : 0;
    $upd = $pdo->prepare("UPDATE groups_table SET is_private = ? WHERE id = ?");
    $upd->execute([$new_priv, $group['id']]);
    $_SESSION['flash'] = $new_priv ? 'Grup özel yapıldı.' : 'Grup herkese açık yapıldı.';
    header('Location: ' . BASE_PATH . '/g/' . urlencode($slug));
    exit;
}

// Handle admin save entry question
if ($user_id && $user_role === 'admin' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_entry_question') {
    require_csrf();
    $q = trim($_POST['entry_question'] ?? '');
    $upd = $pdo->prepare("UPDATE groups_table SET entry_question = ? WHERE id = ?");
    $upd->execute([$q !== '' ? $q : null, $group['id']]);
    $_SESSION['flash'] = 'Giriş sorusu güncellendi.';
    header('Location: ' . BASE_PATH . '/g/' . urlencode($slug));
    exit;
}


// Handle tag insert / preview / and post creation for the group (no-JS friendly)
$skip_create = false;
$show_schedule = false;
if ($user_id && $is_member && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    // Schedule mode toggles
    if (isset($_POST['schedule_cancel'])) {
        $show_schedule = false;
        $_POST['scheduled_at'] = '';
    } elseif (isset($_POST['schedule_mode'])) {
        $show_schedule = true;
    }

    // Insert tag button
    if (isset($_POST['insert_tag'])) {
        $draft = $_POST['content'] ?? get_draft($user_id);
        $term = trim($_POST['insert_tag'] ?? 'etiket');
        $tagtext = '#' . ltrim($term, '#');
        $draft = insert_tag_into_text($draft, $tagtext);
        save_draft($user_id, $draft);
        header('Location: ' . BASE_PATH . '/g/' . urlencode($slug));
        exit;
    }

    // Insert type helpers (Link/Ekstra/Kod)
    if (isset($_POST['insert_type'])) {
        insert_type_or_append_to_draft($user_id, $_POST['insert_type'], $_POST);
        header('Location: ' . BASE_PATH . '/g/' . urlencode($slug));
        exit;
    }

    // Preview request
    if (isset($_POST['preview'])) {
        $preview_content = $_POST['content'] ?? get_draft($user_id);
        if (trim($preview_content) === '') {
            $preview_error = 'Önizlemek için içerik gerekli.';
        } else {
            $group_preview_html = render_rich_text($preview_content);
        }
        save_draft($user_id, $preview_content);
        $skip_create = true;
    }

    if (!$skip_create && isset($_POST['action']) && $_POST['action'] === 'create_post') {
        $content = trim($_POST['content'] ?? '');
        $card_id = community_cards_enabled() ? (int)($_POST['community_card_id'] ?? 0) : 0;
        if ($card_id) {
            $selected_card = community_card_get($pdo, $card_id, (int)$user_id, is_admin());
            $card_group = community_card_group($pdo, (int)$group['id'], (int)$user_id, is_admin());
            if (!$selected_card || $selected_card['moderation_status'] === 'rejected' || (int)$selected_card['group_id'] !== (int)$group['id']
                || empty($card_group['cards_enabled'])) {
                $preview_error = 'Kart bu toplulukta paylaşılamıyor.';
                $skip_create = true;
            }
        }
        if (trim($content) === '') {
            $content = get_draft($user_id);
        }

        $scheduled_at = trim($_POST['scheduled_at'] ?? '');
        $scheduled_at_sql = null;

        if ($scheduled_at !== '') {
            if (function_exists('schedule_post_validate')) {
                $schedule_validate = schedule_post_validate($user_id, $scheduled_at);
                if (!$schedule_validate['success']) {
                    $skip_create = true;
                    $show_schedule = true;
                    switch ($schedule_validate['error']) {
                        case 'scheduled_at_invalid':
                            $preview_error = 'Geçersiz zamanlanmış tarih/saat.';
                            break;
                        case 'scheduled_at_past':
                            $preview_error = 'Zamanlanmış zaman geçmiş olamaz.';
                            break;
                        case 'scheduled_at_too_far':
                            $preview_error = 'Zamanlanmış zaman çok uzakta (en fazla 1 yıl).';
                            break;
                        default:
                            $preview_error = 'Zamanlama bilgisi geçersiz.';
                    }
                } else {
                    $scheduled_at_sql = $schedule_validate['scheduled_at_sql'];
                }
            }
        }

        if (!$skip_create && !empty($content)) {
            // Enforce same post-length policy as main timeline (premium = unlimited)
            $user_limit = function_exists('get_user_post_limit') ? get_user_post_limit($user_id) : MAX_POST_LENGTH;
            $visible_content = trim(strip_tags(function_exists('render_rich_text') ? render_rich_text($content) : $content));
            if ($user_limit > 0 && mb_strlen($visible_content, 'UTF-8') > $user_limit) {
                $premium_url = BASE_PATH . '/premium.php';
                $preview_error = function_exists('t')
                    ? sprintf(t('post_length_error_premium'), $user_limit, $user_limit, $premium_url)
                    : ('Gönderi ' . $user_limit . ' karakterden uzun olamaz.');
                save_draft($user_id, $content);
                $skip_create = true;
            } else {
                // Censor bad words
                if ($card_id && isset($_POST['card_review']) && isset($_POST['card_spoiler'])) {
                    $content = "[spoiler=Spoiler]\n" . $content . "\n[/spoiler]";
                }
                $censored = censor_bad_words($content);
                $filtered_content = $censored['clean'];
                if (mention_resolution_enabled()) {
                    $_POST['content'] = $content;
                    $mentions = confirm_mention_request($filtered_content);
                } else {
                    $mentions = null;
                }
                $defterCollected = false;
                try {
                    if ($mentions !== null || $card_id) {
                        $pdo->beginTransaction();
                    }
                    $stmt = $pdo->prepare("
                        INSERT INTO group_posts (group_id, user_id, content, scheduled_at)
                        VALUES (?, ?, ?, ?)
                    ");
                    $stmt->execute([$group['id'], $user_id, $filtered_content, $scheduled_at_sql]);
                    $newPostId = (int)$pdo->lastInsertId();
                    if ($card_id) {
                        $card_link = $pdo->prepare('INSERT INTO community_card_posts (post_id, card_id, is_review) VALUES (?, ?, ?)');
                        $card_link->execute([$newPostId, $card_id, isset($_POST['card_review']) ? 1 : 0]);
                        if ($scheduled_at_sql === null && defters_enabled($pdo)) {
                            foreach (defter_user_cards($pdo, (int)$user_id, null, $card_id) as $defterCard) {
                                if ($defterCard['collected']) $defterCollected = true;
                            }
                        }
                    }
                    if ($mentions !== null) {
                        save_mention_resolution($pdo, 'group_post', $newPostId, $filtered_content, $mentions);
                        if ($scheduled_at_sql !== null) {
                            queue_mention_delivery($pdo, 'group_post', $newPostId);
                        }
                    }
                    if ($pdo->inTransaction()) $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('group post creation: ' . $e->getMessage());
                    $_SESSION['flash_error'] = 'Gönderi oluşturulamadı';
                    header('Location: ' . BASE_PATH . '/g/' . urlencode($slug));
                    exit;
                }
                if ($mentions !== null && $scheduled_at_sql === null) {
                    try {
                        notify_confirmed_mentions($mentions, $user_id, 'group',
                            group_post_url($slug, $newPostId), $group['id'], !empty($group['is_private']));
                    } catch (Throwable $e) {
                        error_log('group post mention notification: ' . $e->getMessage());
                        $_SESSION['flash_error'] = 'Bahsetme bildirimi gönderilemedi.';
                    }
                }
                enqueue_group_post_emails($newPostId);
                save_draft($user_id, '');
                if ($card_id) unset($_SESSION['community_card_draft']);
                $_SESSION['flash'] = (!empty($scheduled_at_sql) ? 'Gönderi zamanlandı' : 'Gönderi paylaşıldı');
                if ($defterCollected) $_SESSION['flash'] .= ' Bu kart defter koleksiyonunda; profilindeki Defterler bağlantısından görebilirsin.';
                header('Location: ' . BASE_PATH . '/g/' . urlencode($slug));
                exit;
            }
        }
    }
}

// Get group posts with like counts and comment counts
// Access control: private groups visible only to members or admins
$can_view = empty($group['is_private']) || $is_member || is_admin();

$posts = [];
if (function_exists('schedule_post_publish_due')) { schedule_post_publish_due(); }
if ($can_view) {
    $ps = $pdo->prepare("
        SELECT
    gp.*,
    u.username,
    u.is_premium,
    ui.id as image_id,
    ui.filename as image_filename,
    ui.publish_date as image_publish_date,
    ui.tags as image_tags,
    ui.user_id as image_user_id,
    EXISTS(SELECT 1 FROM group_post_edits WHERE post_id = gp.id) AS has_edits,
    (SELECT COUNT(*) FROM group_post_likes WHERE post_id = gp.id) as like_count,
    (SELECT COUNT(*) FROM group_post_likes WHERE post_id = gp.id AND user_id = ?) as user_liked,
    (SELECT COUNT(*) FROM group_post_comments WHERE post_id = gp.id) as comment_count
FROM group_posts gp
JOIN users u ON gp.user_id = u.id
LEFT JOIN user_images ui ON gp.image_id = ui.id
        WHERE gp.group_id = ?
          AND (gp.scheduled_at IS NULL OR gp.scheduled_at <= UTC_TIMESTAMP() OR gp.user_id = ? OR ? = 1)
        ORDER BY CASE WHEN gp.scheduled_at IS NOT NULL AND gp.scheduled_at <= UTC_TIMESTAMP() THEN gp.scheduled_at ELSE gp.created_at END DESC, gp.id DESC
        LIMIT 50
    ");
    $ps->execute([$user_id ?: 0, $group['id'], $user_id ?: 0, is_admin() ? 1 : 0]);
    $posts = $ps->fetchAll();
   foreach ($posts as &$post) {
    $post['poll'] = get_poll_for_group_post($post['id']);
    $post['article'] = function_exists('get_article_for_group_post') ? get_article_for_group_post($post['id']) : null;
    $post['slug'] = $group['slug'];
    $post['group_is_private'] = (int)($group['is_private'] ?? 0);
    if (!empty($post['image_id'])) {
        $post['image'] = [
            'id' => $post['image_id'],
            'filename' => $post['filename'] ?? null,
            'publish_date' => $post['publish_date'] ?? null,
            'tags' => $post['tags'] ?? null,
            'user_id' => $post['user_id'] ?? null
        ];
    }
}
unset($post);  // Fixed variable name
    }
 

// Get members
$members = [];
$ms = $pdo->prepare("
    SELECT
        gm.*,
        u.username,
        u.profile_image,
        u.is_online,
        u.show_online_indicator
    FROM group_members gm
    JOIN users u ON gm.user_id = u.id
    WHERE gm.group_id = ?
    ORDER BY gm.joined_at DESC
    LIMIT 12
");
$ms->execute([$group['id']]);
$members = $ms->fetchAll();

$group_stats_stmt = $pdo->prepare("
    SELECT
        (SELECT COUNT(*) FROM group_members WHERE group_id = ?) AS member_count,
        (SELECT COUNT(*) FROM group_posts
         WHERE group_id = ? AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())) AS post_count
");
$group_stats_stmt->execute([$group['id'], $group['id']]);
$group_stats = $group_stats_stmt->fetch(PDO::FETCH_ASSOC);
$group_member_count = (int)$group_stats['member_count'];
$group_post_count = (int)$group_stats['post_count'];

// Fetch pending application count for admin badge
$pending_app_count = 0;
if ($user_role === 'admin') {
    try {
        $pac = $pdo->prepare("SELECT COUNT(*) FROM group_join_requests WHERE group_id = ? AND status = 'pending'");
        $pac->execute([$group['id']]);
        $pending_app_count = (int)$pac->fetchColumn();
    } catch (PDOException $e) { /* table may not exist */ }
}

$pending_status = null;
if ($user_id && !empty($group['is_private']) && !$is_member) {
    try {
        $rq = $pdo->prepare("SELECT status FROM group_join_requests WHERE group_id = ? AND user_id = ? ORDER BY created_at DESC LIMIT 1");
        $rq->execute([$group['id'], $user_id]);
        $row = $rq->fetch();
        $pending_status = $row ? $row['status'] : null;
    } catch (PDOException $e) {
        // The request table may not exist yet.
    }
}
?>

<div class="main-container">
    <!-- Left Sidebar -->
    <aside class="sidebar sidebar-left">
        <div class="sidebar-section">
            <div class="sidebar-title">Üyeler</div>
            <div class="member-avatar-grid group-member-preview">
                <?php foreach ($members as $member): ?>
                <a href="<?= profile_url($member['username']) ?>"
                   class="member-avatar-item<?= $member['role'] === 'admin' ? ' is-admin' : '' ?>"
                   aria-label="@<?= htmlspecialchars($member['username'], ENT_QUOTES, 'UTF-8') ?>"
                   title="@<?= htmlspecialchars($member['username'], ENT_QUOTES, 'UTF-8') ?><?= $member['role'] === 'admin' ? ' · yönetici' : '' ?>">
                    <?= render_user_avatar($member, 40, 'user-avatar', false) ?>
                </a>
                <?php endforeach; ?>
            </div>
            <?php if (empty($members)): ?>
            <p class="group-members-empty">Henüz üye yok.</p>
            <?php elseif ($group_member_count > 12): ?>
            <a href="<?= group_members_url($slug) ?>" class="view-all-link group-member-view-all">Herkesi Gör »</a>
            <?php endif; ?>
        </div>
    </aside>

    <!-- Main Content -->
    <main id="site-content" class="content-area form-centered" tabindex="-1">
        <!-- Group Header -->
        <div class="group-header">
            <div class="group-header-inner">
                <div class="group-header-main group-header-with-avatar">
                    <?= render_group_avatar($group, 64, 'group-avatar group-header-avatar') ?>
                    <div class="group-header-copy">
                        <div class="group-heading">
                            <h1 class="group-title">
                                <?= htmlspecialchars($group['name']) ?>
                                <?php if (!empty($group['is_private'])): ?>
                                    <span class="lock-badge">🔒 Özel</span>
                                <?php endif; ?>
                            </h1>
                            <a class="group-rss-link btn-compact btn-outline" href="<?= BASE_PATH ?>/g/<?= rawurlencode($slug) ?>/rss.xml" rel="alternate" type="application/rss+xml" title="<?= htmlspecialchars($group['name'] . ' — RSS', ENT_QUOTES, 'UTF-8') ?>">RSS</a>
                        </div>
                        <p class="group-description">
                            <?= htmlspecialchars($group['description'] ?? '') ?>
                        </p>
                        <p class="group-meta">
                            <?= $group_member_count ?> üye · <?= $group_post_count ?> gönderi
                        </p>
                    </div>
                </div>
                <?php if ($user_id): ?>
                    <?php if ($is_member): ?>
                        <div class="group-actions">
                            <?php if ($user_role !== 'admin'): ?>
                            <form method="POST" action="<?= BASE_PATH ?>/groups_leave.php">
                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                <input type="hidden" name="group_id" value="<?= $group['id'] ?>">
                                <input type="hidden" name="redirect" value="group.php?slug=<?= urlencode($slug) ?>">
                                <button type="submit" class="btn-join-group btn-leave-group">Ayrıl</button>
                            </form>
                            <?php endif; ?>
                            <a href="<?= group_invite_url($slug) ?>" class="green-action-button">Davet Et</a>
                            <?php if ($user_role === 'admin'): ?>
                            <a href="<?= group_edit_url($slug) ?>?tab=applications" class="green-action-button">Başvurular<?php if ($pending_app_count > 0): ?> <span class="badge red"><?= $pending_app_count ?></span><?php endif; ?></a>
                            <a href="<?= group_edit_url($slug) ?>" class="green-action-button">Grubu Düzenle</a>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <?php if (empty($group['is_private'])): ?>
                            <form method="POST" action="<?= BASE_PATH ?>/groups_join.php">
                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                <input type="hidden" name="group_id" value="<?= $group['id'] ?>">
                                <input type="hidden" name="redirect" value="group.php?slug=<?= urlencode($slug) ?>">
                                <button type="submit" class="btn-join-group">Katıl</button>
                            </form>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <?php if (isset($_SESSION['flash'])): ?>
        <div class="group-info">
            <?= $_SESSION['flash'] ?>
        </div>
        <?php unset($_SESSION['flash']); ?>
        <?php endif; ?>

        <?php if (!empty($group['is_private']) && !$can_view): ?>
        <section class="private-group-access" aria-labelledby="private-group-access-title">
            <div class="private-group-access-icon" aria-hidden="true">🔒</div>
            <div class="private-group-access-content">
                <p class="private-group-eyebrow">ÖZEL TOPLULUK</p>
                <h2 id="private-group-access-title">Bu topluluk üyelere özel</h2>
                <p class="private-group-access-copy">Paylaşımları görmek için katılma isteği gönderin. Yöneticiler isteğinizi inceledikten sonra size bildirim gönderilir.</p>
                <?php if (!$user_id): ?>
                    <div class="private-group-access-actions">
                        <a class="private-group-button" href="<?= BASE_PATH ?>/giris">Giriş yap</a>
                        <a class="private-group-secondary" href="<?= BASE_PATH ?>/kayit">Hesap oluştur</a>
                    </div>
                    <p class="private-group-access-note">Katılma isteği göndermek için önce hesabınıza giriş yapın.</p>
                <?php elseif ($pending_status === 'pending'): ?>
                    <div class="private-group-request-status" role="status">
                        <span aria-hidden="true">✓</span>
                        <span><strong>İsteğiniz iletildi</strong><br>Yönetici onayladığında topluluk içeriklerini görebileceksiniz.</span>
                    </div>
                <?php else: ?>
                    <form method="POST" action="<?= BASE_PATH ?>/groups_join.php" class="private-group-request-form">
                        <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                        <input type="hidden" name="group_id" value="<?= $group['id'] ?>">
                        <input type="hidden" name="redirect" value="group.php?slug=<?= urlencode($slug) ?>">
                        <?php if (!empty($group['entry_question'])): ?>
                            <label class="private-group-question-label" for="private-group-answer">Yöneticinin sorusu</label>
                            <p class="private-group-question"><?= htmlspecialchars($group['entry_question']) ?></p>
                            <div class="private-group-answer-field">
                                <label class="private-group-answer-label" for="private-group-answer">
                                    <span>Yanıtınız</span>
                                    <span class="private-group-required">Gerekli</span>
                                </label>
                                <textarea id="private-group-answer" name="entry_answer" rows="4" placeholder="Yanıtınızı yazın" class="private-group-entry-textarea" aria-describedby="private-group-answer-help" required></textarea>
                                <p class="private-group-answer-help" id="private-group-answer-help">Yanıtınız yalnızca grup yöneticileri tarafından görülür.</p>
                            </div>
                        <?php else: ?>
                            <p class="private-group-access-note">Katılma isteğiniz grup yöneticileri tarafından değerlendirilecektir.</p>
                        <?php endif; ?>
                        <button type="submit" class="private-group-button">Katılma isteği gönder</button>
                    </form>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($is_member && $can_view): ?>
        <?php if (community_cards_enabled()):
            $card_group = community_card_group($pdo, (int)$group['id'], (int)$user_id, is_admin());
        endif; ?>
        <!-- Post Form -->
        <div class="post-form-container">
            <?php $group_trending = get_trending_tags_for_group($group['id'], 8);
            // Fall back to global trending tags if this group doesn't have enough activity
            if (empty($group_trending)) {
                $group_trending = get_trending_tags(8);
            }
            ?>
            <?php if (!empty($group_trending)): ?>
                <div class="tag-navigation">
                    <span class="tag-label">Revaçtaki Mevzuatlar:</span>
                    <?php foreach ($group_trending as $tag):
                        $tag_clean = ltrim($tag['tag'], '#');
                    ?>

                        <span class="tag-item">
                            <?php if ($user_id): ?>
                                <button type="submit" class="insert-tag" form="composer-form" name="insert_tag" value="<?= htmlspecialchars($tag_clean) ?>" aria-label="#<?= htmlspecialchars($tag_clean) ?> etiketini gönderiye ekle" title="#<?= htmlspecialchars($tag_clean) ?> etiketini gönderiye ekle">+</button>
                            <?php endif; ?>
                            <a href="<?= BASE_PATH ?>/ara?tag=<?= urlencode($tag_clean) ?>" class="tag-nav-item" data-tag="<?= htmlspecialchars($tag_clean) ?>">
                                <?= htmlspecialchars($tag_clean) ?>
                            </a>
                        </span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- insert-helpers removed: helper mini-forms were intentionally removed to simplify composer UI -->

            <form method="POST" class="post-form" id="composer-form">
                <input type="hidden" name="action" value="create_post">
                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                <?php if (!empty($selected_card) && (int)$selected_card['group_id'] === (int)$group['id']): ?>
                    <input type="hidden" name="community_card_id" value="<?= (int)$selected_card['id'] ?>">
                    <?php if (isset($_POST['card_review'])): ?><input type="hidden" name="card_review" value="1"><?php endif; ?>
                    <?php if (isset($_POST['card_spoiler'])): ?><input type="hidden" name="card_spoiler" value="1"><?php endif; ?>
                    <p>Kart: <?= htmlspecialchars($selected_card['title'], ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
                <?php
                    $group_post_limit = function_exists('get_user_post_limit') ? get_user_post_limit($user_id) : MAX_POST_LENGTH;
                    $group_textarea_attrs = $group_post_limit > 0 ? ' maxlength="' . (int)$group_post_limit . '"' : '';
                ?>
                <textarea name="content" placeholder="Grupta bir şeyler paylaş..."<?= $group_textarea_attrs ?>><?= sanitize_input($_POST['content'] ?? get_draft($user_id)) ?></textarea>

                <?php if ((is_user_premium($user_id) || is_admin()) && ($show_schedule || !empty($_POST['scheduled_at']))): ?>
                    <div class="post-schedule-row">
                        <label for="scheduled_at">⏰ Zamanla:</label>
                        <input id="scheduled_at" type="datetime-local" name="scheduled_at" value="<?= htmlspecialchars($_POST['scheduled_at'] ?? '') ?>" />
                        <button type="submit" name="schedule_submit" value="1" class="btn-post">Kaydet</button>
                        <button type="submit" name="schedule_cancel" value="1" class="btn-outline">İptal</button>
                    </div>
                <?php endif; ?>

                <?php if (!empty($preview_error)): ?>
                    <div class="preview-error"><?= $preview_error ?></div>
                <?php endif; ?>

                <?php if (!empty($group_preview_html)): ?>
                    <div class="post-preview"><?= $group_preview_html ?></div>
                <?php endif; ?>
                <div class="post-toolbar">
                    <div class="post-toolbar-group">
                        <button type="submit" name="insert_type" value="link" class="btn-small composer-tool" title="Link" aria-label="Link"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#link"></use></svg></button>
                        <button type="submit" name="insert_type" value="spoiler" class="btn-small composer-tool" title="Ekstra (Spoiler / Referans)" aria-label="Ekstra (Spoiler / Referans)"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#extra"></use></svg></button>
                        <button type="submit" name="insert_type" value="kod" class="btn-small composer-tool" title="Kod" aria-label="Kod"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#code"></use></svg></button>
                        <?php
                            $composer_create_menu_urls = [
                                'poll' => BASE_PATH . '/anket/olustur?slug=' . urlencode($slug),
                                'quiz' => BASE_PATH . '/tahlil/olustur?slug=' . urlencode($slug),
                                'journal' => BASE_PATH . '/gunluk/olustur?slug=' . urlencode($slug),
                            ];
                            $composer_create_menu_restricted = is_user_creation_restricted($user_id);
                            $composer_card_action = community_cards_enabled() && !empty($card_group['cards_enabled'])
                                ? community_cards_url($group['slug']) : null;
                            include __DIR__ . '/templates/composer-content-menu.php';
                        ?>
                        <?php if (!is_user_creation_restricted($user_id)): ?>
                            <a href="<?= BASE_PATH ?>/fotograf-yukle?context=group&group_id=<?= (int)$group['id'] ?>" class="btn-small composer-tool" title="Fotoğraf" aria-label="Fotoğraf"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#photo"></use></svg></a>
                        <?php endif; ?>
                    </div>
                    <div class="composer-primary-actions">
                        <button type="submit" name="preview" value="1" class="btn-small composer-tool" title="Önizleme" aria-label="Önizleme"><svg class="composer-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                        <?php if (is_user_premium($user_id) || is_admin()): ?>
                            <button type="submit" name="schedule_mode" value="1" class="btn-small composer-tool" title="Zamanla" aria-label="Zamanla"><svg class="composer-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></button>
                        <?php endif; ?>
                        <button type="submit" class="btn-post green-action-button">Paylaş</button>
                    </div>
                </div>

                <?php if ($group_post_limit != 0): ?>
                    <div class="composer-limit">
                        <span class="char-count">En fazla <?= (int)$group_post_limit ?> karakter</span>
                    </div>
                <?php endif; ?>
            </form>
        </div>
        <?php elseif ($user_id && empty($group['is_private'])): ?>
        <div class="group-callout">
            <p class="group-callout-text">Gönderi paylaşmak için gruba katılın</p>
        </div>
        <?php endif; ?>

        <?php if ($can_view): ?>
            <?php $current_user_id = $user_id; ?>
            <!-- Posts Feed -->
            <div class="posts-feed">
                <?php if (empty($posts)): ?>
                    <div class="empty-state">
                        <div class="empty-state-icon">📝</div>
                        <p>Henüz gönderi yok. İlk gönderen sen ol!</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($posts as $post): ?>
                        <?php $gp = $post; require __DIR__ . '/templates/group-post-card.php'; ?>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </main>

    <!-- Right Sidebar -->
    <aside class="sidebar sidebar-right">
        <div class="sidebar-section">
            <div class="sidebar-title">Topluluk Bilgisi</div>
            <div class="sidebar-meta">
                <p class="meta-row"><strong>Oluşturan:</strong><br>
                <a href="<?= profile_url($group['creator_name']) ?>"><?= htmlspecialchars($group['creator_name']) ?></a></p>
                <p class="meta-row"><strong>Oluşturulma:</strong><br>
                <?= date('d.m.Y', strtotime($group['created_at'])) ?></p>
            </div>
        <div class="sidebar-section">
            <div class="sidebar-title">Diğer Topluluklar</div>
            <ul class="sidebar-list">
                <li><a href="<?= BASE_PATH ?>/topluluklar">Tüm topluluklar »</a></li>
            </ul>
        </div>
    </aside>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
