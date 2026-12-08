<?php
/**
 * Groups Page - List all groups
 */
require_once __DIR__ . '/includes/header.php';

$user_id = get_current_user_id();
$tab = $_GET['tab'] ?? 'all'; // 'all' or 'my'
$category = $_GET['category'] ?? 'all';

// Get all groups with member counts and recent activity
$groups = $pdo->query("
    SELECT 
        g.*,
        u.username as creator_name,
        COUNT(DISTINCT gm.user_id) as member_count,
        COUNT(DISTINCT gp.id) as post_count,
        MAX(gp.created_at) as last_posted_at
    FROM groups_table g
    LEFT JOIN users u ON g.created_by = u.id
    LEFT JOIN group_members gm ON g.id = gm.group_id
    LEFT JOIN group_posts gp ON g.id = gp.group_id
    GROUP BY g.id
    ORDER BY last_posted_at DESC, member_count DESC, g.name ASC
")->fetchAll();

// Get user's groups if logged in
$user_groups = [];
$user_group_joined_at = [];
$my_groups = [];
if ($user_id) {
    $stmt = $pdo->prepare("
        SELECT group_id 
        FROM group_members 
        WHERE user_id = ?
    ");
    $stmt->execute([$user_id]);
    $user_groups = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'group_id');

    $stmtJoined = $pdo->prepare("SELECT group_id, joined_at FROM group_members WHERE user_id = ?");
    $stmtJoined->execute([$user_id]);
    foreach ($stmtJoined->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $user_group_joined_at[$row['group_id']] = $row['joined_at'];
    }
    
    // Detailed list of user's groups with stats
    if (!empty($user_groups)) {
        $placeholders = implode(',', array_fill(0, count($user_groups), '?'));
        $stmtMy = $pdo->prepare("
            SELECT 
                g.*,
                u.username as creator_name,
                COUNT(DISTINCT gm2.user_id) as member_count,
                COUNT(DISTINCT gp.id) as post_count,
                MAX(gp.created_at) as last_posted_at
            FROM groups_table g
            LEFT JOIN users u ON g.created_by = u.id
            LEFT JOIN group_members gm2 ON g.id = gm2.group_id
            LEFT JOIN group_posts gp ON g.id = gp.group_id
            WHERE g.id IN ($placeholders)
            GROUP BY g.id
            ORDER BY last_posted_at DESC, g.name ASC
        ");
        $stmtMy->execute($user_groups);
        $my_groups = $stmtMy->fetchAll();
    }
}
?>

<div class="main-container groups-layout">
    <!-- Left Sidebar -->
    <aside class="sidebar sidebar-left sidebar-card">
        <div class="sidebar-section mb-12">
            <div class="sidebar-section-title">Gezinti</div>
            <?php
                $groups_link = BASE_PATH . (use_clean_urls() ? '/topluluklar' : '/groups.php');
                $events_link = events_url();
                $unread_notif_count = $user_id ? get_unread_count($user_id) : 0;
            ?>
            <ul class="side-menu no-margin">
                <?php if ($user_id): ?>
                    <li><a href="<?= home_url() ?>"><span class="menu-icon icon-home" aria-hidden="true"></span>Ana Sayfa</a></li>
                    <li><a href="<?= search_url() ?>"><span class="menu-icon icon-search" aria-hidden="true"></span>Ara</a></li>
                    <li>
                        <a href="<?= notification_url() ?>"><span class="menu-icon icon-bell" aria-hidden="true"></span>Bildirimler</a>
                        <?php if ($unread_notif_count > 0): ?>
                            <span class="badge red"><?= $unread_notif_count ?></span>
                        <?php endif; ?>
                    </li>
                    <li><a href="<?= $groups_link ?>"><span class="menu-icon icon-users" aria-hidden="true"></span>Topluluklar</a></li>
                    <li><a href="<?= $events_link ?>"><span class="menu-icon icon-calendar" aria-hidden="true"></span>Etkinlikler</a></li>
                    <li><a href="<?= BASE_PATH ?>/tas-kagit-makas"><span class="menu-icon icon-rock-paper-scissors" aria-hidden="true"></span>Taş, Kâğıt, Makas</a><?php require __DIR__ . '/templates/rps-navigation-badge.php'; ?></li>
                    <li><a href="<?= favorites_url() ?>"><span class="menu-icon icon-star" aria-hidden="true"></span>Favoriler</a></li>
                    <li><a href="<?= profile_url($current_user['username']) ?>"><span class="menu-icon icon-user" aria-hidden="true"></span>Profil</a></li>
                    <li><a href="<?= settings_url() ?>"><span class="menu-icon icon-settings" aria-hidden="true"></span>Ayarlar</a></li>
                <?php else: ?>
                    <li><a href="<?= home_url() ?>"><span class="menu-icon icon-home" aria-hidden="true"></span>Ana Sayfa</a></li>
                    <li><a href="<?= $groups_link ?>"><span class="menu-icon icon-users" aria-hidden="true"></span>Topluluklar</a></li>
                    <li><a href="<?= $events_link ?>"><span class="menu-icon icon-calendar" aria-hidden="true"></span>Etkinlikler</a></li>
                    <li><a href="<?= BASE_PATH ?>/tas-kagit-makas"><span class="menu-icon icon-rock-paper-scissors" aria-hidden="true"></span>Taş, Kâğıt, Makas</a></li>
                    <li><a href="<?= BASE_PATH ?>/giris"><span class="menu-icon icon-star" aria-hidden="true"></span>Favoriler</a></li>
                <?php endif; ?>
            </ul>
        </div>
        <div class="sidebar-section invite">
            <div class="sidebar-section-title">Davet</div>
            <div class="sidebar-note padded">
                Arkadaşlarını davet ederek topluluğu büyütebilirsin.
            </div>
            <a href="<?= BASE_PATH ?>/davet-et" class="invite-btn">📩 Davet Et</a>
        </div>
    </aside>

    <!-- Main Content -->
    <main class="content-area narrow">
        <div class="page-header groups-page-header">
            <div>
                <h1 class="page-title">Topluluklar</h1>
                <p class="muted">İlgilendiğin konulardaki topluluğa katıl</p>
            </div>
            <?php if ($user_id): ?>
            <a href="<?= BASE_PATH ?>/groups_create.php" class="btn-join-group groups-create-button">
                + Topluluk Oluştur
            </a>
            <?php endif; ?>
        </div>

        <!-- Tab Navigation -->
        <div class="tabs">
            <a href="?tab=all" class="tab <?= $tab === 'all' ? 'tab-active' : '' ?>">Tüm Topluluklar</a>
            <?php if ($user_id): ?>
            <a href="?tab=my" class="tab <?= $tab === 'my' ? 'tab-active' : '' ?>">Topluluklarım</a>
            <?php endif; ?>
        </div>

        <?php if (!$user_id): ?>
        <div class="notice notice-info text-center">
            <p class="muted mb-12">Topluluklara katılmak için giriş yapın</p>
            <a href="<?= BASE_PATH ?>/giris" class="btn-join-group">Giriş Yap</a>
        </div>
        <?php endif; ?> 

        <!-- All Groups Tab -->
        <?php if ($tab === 'all'): ?>
        <div class="groups-grid padded">
            <?php foreach ($groups as $group): ?>
            <?php
                $group_joined_at = $user_group_joined_at[$group['id']] ?? null;
                $group_viewed_at = get_group_viewed_at($user_id, $group['id']);
                $group_is_new = false;
                if (!empty($user_id) && !empty($group['last_posted_at'])) {
                    $posted_ts = strtotime($group['last_posted_at']);
                    if (!empty($group_viewed_at) && $posted_ts > strtotime($group_viewed_at)) {
                        $group_is_new = true;
                    } elseif (empty($group_viewed_at) && !empty($group_joined_at) && $posted_ts > strtotime($group_joined_at)) {
                        $group_is_new = true;
                    }
                }
            ?>
            <article class="group-card<?= $group_is_new ? ' group-card-new' : '' ?>">
                <!-- Header with name and button -->
                <div class="group-card-header">
                    <div class="group-card-title">
                        <?= render_group_avatar($group, 40, 'group-avatar group-card-avatar', true) ?>
                        <a href="<?= group_url($group['slug']) ?>" class="group-link"><?= htmlspecialchars($group['name']) ?></a>
                        <?php if ($group_is_new): ?>
                            <span class="badge badge-primary" style="margin-left:10px;">Yeni</span>
                        <?php endif; ?>
                    </div>
                    <div class="group-card-actions">
                        <?php if ($user_id): ?>
                            <?php if (in_array($group['id'], $user_groups)): ?>
                            <form method="POST" action="<?= BASE_PATH ?>/groups_leave.php" class="form-inline">
                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                <input type="hidden" name="group_id" value="<?= $group['id'] ?>">
                                <button type="submit" class="btn btn-leave">Ayrıl</button>
                            </form>
                            <?php else: ?>
                            <form method="POST" action="<?= BASE_PATH ?>/groups_join.php" class="form-inline">
                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                <input type="hidden" name="group_id" value="<?= $group['id'] ?>">
                                <button type="submit" class="btn btn-join">Katıl</button>
                            </form>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
                
                <!-- Description -->
                <div class="group-desc">
                    <?= htmlspecialchars($group['description']) ?>
                </div>
                
                <!-- Footer with stats -->
                <div class="group-footer">
                    <table class="group-stats">
                        <tr>
                            <td>👥 <?= $group['member_count'] ?> üye</td>
                            <td class="text-right">📝 <?= $group['post_count'] ?> gönderi</td>
                        </tr>
                    </table>
                </div>
            </article>
            <?php endforeach; ?>
        </div>

        <!-- My Groups Tab -->
        <?php elseif ($tab === 'my' && $user_id): ?>
        <?php if (empty($my_groups)): ?>
        <div class="empty-state padded text-center">
            <p class="muted">Henüz hiçbir topluluğa katılmadınız.</p>
            <a href="?tab=all" class="link-strong">Toplulukları keşfet →</a>
        </div>
        <?php else: ?> 
        <div class="groups-grid padded">
            <?php foreach ($my_groups as $group): ?>
            <?php
                $group_joined_at = $user_group_joined_at[$group['id']] ?? null;
                $group_viewed_at = get_group_viewed_at($user_id, $group['id']);
                $group_is_new = false;
                if (!empty($user_id) && !empty($group['last_posted_at'])) {
                    $posted_ts = strtotime($group['last_posted_at']);
                    if (!empty($group_viewed_at) && $posted_ts > strtotime($group_viewed_at)) {
                        $group_is_new = true;
                    } elseif (empty($group_viewed_at) && !empty($group_joined_at) && $posted_ts > strtotime($group_joined_at)) {
                        $group_is_new = true;
                    }
                }
            ?>
            <article class="group-card<?= $group_is_new ? ' group-card-new' : '' ?>">
                <div class="group-card-header">
                    <div class="group-card-title">
                        <?= render_group_avatar($group, 40, 'group-avatar group-card-avatar', true) ?>
                        <a href="<?= group_url($group['slug']) ?>" class="group-link"><?= htmlspecialchars($group['name']) ?></a>
                        <?php if ($group_is_new): ?>
                            <span class="badge badge-primary" style="margin-left:10px;">Yeni</span>
                        <?php endif; ?>
                    </div>
                    <div class="group-card-actions">
                        <form method="POST" action="<?= BASE_PATH ?>/groups_leave.php" class="form-inline">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                            <input type="hidden" name="group_id" value="<?= $group['id'] ?>">
                            <button type="submit" class="btn btn-leave">Ayrıl</button>
                        </form>
                    </div>
                </div>
                <div class="group-desc"><?= htmlspecialchars($group['description']) ?></div>
                <div class="group-footer">
                    <table class="group-stats">
                        <tr>
                            <td>👥 <?= $group['member_count'] ?> üye</td>
                            <td class="text-right">📝 <?= $group['post_count'] ?> gönderi</td>
                        </tr>
                    </table>
                </div>
            </article>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </main>

    <!-- Right Sidebar -->
    <aside class="sidebar sidebar-right">
        <div class="sidebar-section">
            <div class="sidebar-title">İstatistikler</div>
            <p class="sidebar-note">
                Toplam <?= count($groups) ?> topluluk<br>
                <?php
                $total_members = array_sum(array_column($groups, 'member_count'));
                $total_posts = array_sum(array_column($groups, 'post_count'));
                ?>
                <?= $total_members ?> toplam üyelik<br>
                <?= $total_posts ?> toplam gönderi
            </p>
        </div>

        <div class="sidebar-section">
            <div class="sidebar-title">Bilgi</div>
            <p class="sidebar-note">
                Topluluklar ilgi alanlarına göre organize edilmiş topluluklar oluşturmanızı sağlar.
            </p>
        </div>
    </aside>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
