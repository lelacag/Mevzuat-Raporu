<?php /* EN + TR comments used. */
/**
 * Group Edit Page - Admin panel for a single group
 * - Toggle private/public
 * - Set entry question
 * - Delete group (with single Save button if delete confirmed)
 */
require_once __DIR__ . '/includes/header.php';

$user_id = get_current_user_id();
$slug = $_GET['slug'] ?? '';

if (!$user_id || !$slug) {
    header('Location: ' . BASE_PATH . '/topluluklar');
    exit;
}

// Load group
$stmt = $pdo->prepare("SELECT * FROM groups_table WHERE slug = ?");
$stmt->execute([$slug]);
$group = $stmt->fetch();
if (!$group) {
    $_SESSION['flash'] = 'Grup bulunamadı.';
    header('Location: ' . BASE_PATH . '/topluluklar');
    exit;
}

// Determine role
$user_role = null;
$stmt = $pdo->prepare("SELECT role FROM group_members WHERE group_id = ? AND user_id = ?");
$stmt->execute([$group['id'], $user_id]);
$member = $stmt->fetch();
if ($member) {
    $user_role = $member['role'];
}

// Authorization: group admin or site admin
if ($user_role !== 'admin' && !is_admin()) {
    $_SESSION['flash'] = 'Bu sayfaya erişim yetkiniz yok.';
    header('Location: ' . BASE_PATH . '/g/' . urlencode($slug));
    exit;
}

// Handle POST actions (save settings / approve / reject)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash'] = 'Geçersiz istek.';
        header('Location: ' . group_edit_url($slug));
        exit;
    }
    
    $action = $_POST['action'] ?? 'save';
    if ($action === 'save_community_cards' && community_cards_enabled()) {
        $type = (string)($_POST['card_type'] ?? '');
        if (!isset(community_card_types()[$type])) {
            $_SESSION['flash_error'] = 'Geçersiz kart türü.';
        } else {
            try {
                $stmt = $pdo->prepare('INSERT INTO community_card_settings (group_id, card_type, enabled) VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE card_type = VALUES(card_type), enabled = VALUES(enabled)');
                $stmt->execute([(int)$group['id'], $type, isset($_POST['cards_enabled']) ? 1 : 0]);
                $_SESSION['flash'] = 'Kart ayarları kaydedildi.';
            } catch (Throwable $e) {
                error_log('Community card settings: ' . $e->getMessage());
                $_SESSION['flash_error'] = 'Kart ayarları kaydedilemedi.';
            }
        }
        header('Location: ' . group_edit_url($slug) . '?tab=settings');
        exit;
    }
    if ($action === 'approve_request' || $action === 'reject_request') {
        $rid = intval($_POST['request_id'] ?? 0);
        try {
            $rq = $pdo->prepare("SELECT * FROM group_join_requests WHERE id = ? AND group_id = ? AND status = 'pending'");
            $rq->execute([$rid, $group['id']]);
            $req = $rq->fetch();
            if ($req) {
                if ($action === 'approve_request') {
                    // Add member if not exists
                    $chk = $pdo->prepare("SELECT id FROM group_members WHERE group_id = ? AND user_id = ?");
                    $chk->execute([$group['id'], $req['user_id']]);
                    if (!$chk->fetch()) {
                        $ins = $pdo->prepare("INSERT INTO group_members (group_id, user_id, role) VALUES (?, ?, 'member')");
                        $ins->execute([$group['id'], $req['user_id']]);
                    }
                    $up = $pdo->prepare("UPDATE group_join_requests SET status = 'approved' WHERE id = ?");
                    $up->execute([$rid]);
                    // Notify requester
                    try {
                        $text = "Grup başvurunuz onaylandı: " . $group['name'];
                        $stmtN = $pdo->prepare("INSERT INTO notifications (user_id, type, text, from_user_id, group_id, target_url, created_at) VALUES (?, 'system', ?, ?, ?, ?, NOW())");
                        $stmtN->execute([$req['user_id'], $text, $user_id, $group['id'], group_url($group['slug'])]);
                    } catch (PDOException $e) { /* ignore notif errors */ }
                    $_SESSION['flash'] = 'Başvuru onaylandı.';
                } else {
                    $up = $pdo->prepare("UPDATE group_join_requests SET status = 'rejected' WHERE id = ?");
                    $up->execute([$rid]);
                    // Notify requester
                    try {
                        $text = "Grup başvurunuz reddedildi: " . $group['name'];
                        $stmtN = $pdo->prepare("INSERT INTO notifications (user_id, type, text, from_user_id, group_id, target_url, created_at) VALUES (?, 'system', ?, ?, ?, ?, NOW())");
                        $stmtN->execute([$req['user_id'], $text, $user_id, $group['id'], group_url($group['slug'])]);
                    } catch (PDOException $e) { /* ignore notif errors */ }
                    $_SESSION['flash'] = 'Başvuru reddedildi.';
                }
            }
        } catch (PDOException $e) {
            error_log('Group edit approve/reject error: ' . $e->getMessage());
            $_SESSION['flash'] = 'İşlem sırasında bir hata oluştu.';
        }
        header('Location: ' . group_edit_url($slug) . '?tab=applications');
        exit;
    }

    if ($action === 'remove_member') {
        if (empty($_POST['confirm_remove_member'])) {
            $_SESSION['flash'] = 'Üyeyi çıkarmak için onay kutusunu işaretleyin.';
            header('Location: ' . group_edit_url($slug) . '?tab=members');
            exit;
        }
        $member_id = intval($_POST['member_id'] ?? 0);
        try {
            // Only remove if the user is currently a member (any role); prevent removing self to be safe
            if ($member_id && $member_id !== $user_id) {
                $chk = $pdo->prepare("SELECT role FROM group_members WHERE group_id = ? AND user_id = ?");
                $chk->execute([$group['id'], $member_id]);
                $row = $chk->fetch();
                if ($row) {
                    // Remove member
                    $del = $pdo->prepare("DELETE FROM group_members WHERE group_id = ? AND user_id = ?");
                    $del->execute([$group['id'], $member_id]);
                    // Optional: notify removed user
                    try {
                        $text = "'" . $group['name'] . "' grubundan çıkarıldınız.";
                        $stmtN = $pdo->prepare("INSERT INTO notifications (user_id, type, text, from_user_id, created_at) VALUES (?, 'system', ?, ?, NOW())");
                        $stmtN->execute([$member_id, $text, $user_id]);
                    } catch (PDOException $e) { /* ignore notif errors */ }
                    $_SESSION['flash'] = 'Üye gruptan çıkarıldı.';
                }
            }
        } catch (PDOException $e) {
            error_log('Remove member error: ' . $e->getMessage());
            $_SESSION['flash'] = 'Üye çıkarılırken bir hata oluştu.';
        }
        header('Location: ' . group_edit_url($slug) . '?tab=members');
        exit;
    }

    if ($action === 'send_group_invite') {
        $target_username = trim($_POST['target_username'] ?? '');
        $target_username = ltrim($target_username, '@');
        $target_email = trim(mb_strtolower($_POST['target_email'] ?? ''));
        $errors = [];

        if ($target_username === '' && $target_email === '') {
            $errors[] = 'Lütfen kullanıcı adı veya e-posta girin.';
        }
        if ($target_email !== '' && !filter_var($target_email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Geçerli bir e-posta adresi girin.';
        }

        $invited_user_id = null;
        if ($target_username !== '') {
            $target_user = get_user_by_username($target_username);
            if (!$target_user) {
                $errors[] = 'Kullanıcı bulunamadı.';
            } else {
                $invited_user_id = $target_user['id'];
            }
        }

        if (empty($errors)) {
            if ($invited_user_id && is_group_member($group['id'], $invited_user_id)) {
                $errors[] = 'Bu kullanıcı zaten grupta.';
            }
            if ($target_email !== '' && $invited_user_id === null) {
                $stmt = $pdo->prepare("SELECT u.id FROM users u JOIN group_members gm ON gm.user_id = u.id WHERE gm.group_id = ? AND LOWER(u.email) = ? LIMIT 1");
                $stmt->execute([$group['id'], $target_email]);
                if ($stmt->fetchColumn()) {
                    $errors[] = 'Bu e-posta gruba zaten kayıtlı.';
                }
            }
        }

        if (empty($errors)) {
            $invite_token = bin2hex(random_bytes(32));
            $expires_at = date('Y-m-d H:i:s', strtotime('+14 days'));
            $invite_email = $invited_user_id ? $target_user['email'] : $target_email;

            try {
                query("CREATE TABLE IF NOT EXISTS group_invites (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    group_id INT NOT NULL,
                    invited_by_user_id INT NOT NULL,
                    invited_user_id INT DEFAULT NULL,
                    invite_email VARCHAR(255) DEFAULT NULL,
                    invite_token VARCHAR(128) NOT NULL UNIQUE,
                    status ENUM('pending','accepted','expired','revoked') NOT NULL DEFAULT 'pending',
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    accepted_at DATETIME DEFAULT NULL,
                    expires_at DATETIME DEFAULT NULL,
                    INDEX idx_group_invites_group (group_id),
                    INDEX idx_group_invites_invited_user (invited_user_id),
                    INDEX idx_group_invites_email (invite_email)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            } catch (Exception $e) {
                error_log('Create group_invites table error: ' . $e->getMessage());
            }

            $dup_stmt = $pdo->prepare("SELECT 1 FROM group_invites WHERE group_id = ? AND status = 'pending' AND (invited_user_id = ? OR invite_email = ?) LIMIT 1");
            $dup_stmt->execute([$group['id'], $invited_user_id, $invite_email]);
            if ($dup_stmt->fetchColumn()) {
                $errors[] = 'Bu kullanıcıya veya e-postaya zaten bekleyen bir davet gönderilmiş.';
            } else {
                $stmt = $pdo->prepare("INSERT INTO group_invites (group_id, invited_by_user_id, invited_user_id, invite_email, invite_token, expires_at) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute([$group['id'], $user_id, $invited_user_id, $invite_email, $invite_token, $expires_at]);

                $invite_url = full_url(group_invite_url($group['slug'], $invite_token));
                if ($invited_user_id) {
                    send_group_invite_notification($invited_user_id, $user_id, $group, $invite_url);
                } else {
                    send_group_invite_email($invite_email, $group, $invite_url);
                }
                $_SESSION['flash'] = 'Davet gönderildi.';
            }
        }
        header('Location: ' . group_edit_url($slug) . '?tab=members');
        exit;
    }

    // Only delete files this page manages: group avatar dirs + per-group filename prefix.
    $public_root = realpath(__DIR__);
    $delete_managed_group_avatar = static function ($stored_path) use ($public_root, $group) {
        if (!$public_root || !is_string($stored_path) || $stored_path === '' || strpos($stored_path, "\0") !== false) {
            return;
        }
        $relative = ltrim(str_replace('\\', '/', $stored_path), '/');
        $candidate = $public_root . '/' . $relative;
        $path = realpath($candidate);
        if (!$path || is_link($candidate) || !is_file($path)) {
            return;
        }
        $dir = dirname($path);
        $allowed = [
            $public_root . '/uploads/group_avatars/' . (int)$group['id'],
            $public_root . '/uploads/group_avatars',
            $public_root . '/tmp/group_avatars/' . (int)$group['id'],
            $public_root . '/tmp/group_avatars',
        ];
        if (!in_array($dir, $allowed, true)
            || strpos(basename($path), 'g_' . (int)$group['id'] . '_') !== 0) {
            return;
        }
        if (!@unlink($path)) {
            error_log('Group avatar cleanup failed for group ' . (int)$group['id']);
        }
    };

    $doDelete = !empty($_POST['delete_confirm']);
    if ($doDelete) {
        // Delete group and related data
        try {
            $pdo->beginTransaction();
            community_cards_delete_group($pdo, (int)$group['id']);
            $stmt = $pdo->prepare("DELETE gpl FROM group_post_likes gpl INNER JOIN group_posts gp ON gpl.post_id = gp.id WHERE gp.group_id = ?");
            $stmt->execute([$group['id']]);
            $stmt = $pdo->prepare("DELETE gpc FROM group_post_comments gpc INNER JOIN group_posts gp ON gpc.post_id = gp.id WHERE gp.group_id = ?");
            $stmt->execute([$group['id']]);
            $stmt = $pdo->prepare("DELETE FROM group_posts WHERE group_id = ?");
            $stmt->execute([$group['id']]);
            $stmt = $pdo->prepare("DELETE FROM group_members WHERE group_id = ?");
            $stmt->execute([$group['id']]);
            // Optional: delete join requests if table exists
            try {
                $stmt = $pdo->prepare("DELETE FROM group_join_requests WHERE group_id = ?");
                $stmt->execute([$group['id']]);
            } catch (PDOException $e) {
                // ignore if table missing
            }
            $stmt = $pdo->prepare("DELETE FROM groups_table WHERE id = ?");
            $stmt->execute([$group['id']]);
            $pdo->commit();
            if (!empty($group['icon'])) {
                $delete_managed_group_avatar($group['icon']);
            }
            $_SESSION['flash'] = 'Grup başarıyla silindi.';
            header('Location: ' . BASE_PATH . '/topluluklar');
            exit;
        } catch (Exception $e) {
            $pdo->rollBack();
            error_log('Group delete in edit page error: ' . $e->getMessage());
            $_SESSION['flash'] = 'Grup silinirken bir hata oluştu.';
            header('Location: ' . group_edit_url($slug));
            exit;
        }
    } else {
        // Update group settings
        $is_private        = !empty($_POST['is_private']) ? 1 : 0;
        $entry_question    = trim($_POST['entry_question'] ?? '');
        $group_name        = trim($_POST['group_name'] ?? '');
        $group_description = trim($_POST['group_description'] ?? '');
        $new_slug_input    = trim($_POST['new_slug'] ?? '');

        if ($group_name === '') $group_name = $group['name'];

        // --- Group avatar upload / removal ---
        $remove_avatar  = !empty($_POST['remove_group_avatar']);
        $avatar_error   = null;
        $avatar_upload  = null;
        $avatar_ext     = null;
        if (!$remove_avatar && isset($_FILES['group_avatar']) && is_array($_FILES['group_avatar'])) {
            $file = $_FILES['group_avatar'];
            $has_file = (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) || (($file['name'] ?? '') !== '');
            if ($has_file) {
                $mime_by_extension = [
                    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
                    'webp' => 'image/webp', 'gif' => 'image/gif',
                ];
                $avatar_ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
                if (($file['error'] ?? -1) !== UPLOAD_ERR_OK) {
                    $avatar_error = 'Topluluk fotoğrafı yüklenemedi. En fazla 2 MB büyüklüğünde bir dosya seçin.';
                } elseif (!is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
                    $avatar_error = 'Geçersiz fotoğraf yüklemesi.';
                } elseif (!is_int($file['size'] ?? null) || $file['size'] <= 0 || $file['size'] > 2 * 1024 * 1024
                    || ($actual_size = filesize($file['tmp_name'])) === false
                    || $actual_size !== $file['size']) {
                    $avatar_error = 'Fotoğraf boyutu geçersiz veya 2 MB değerini aşıyor.';
                } else {
                    try {
                        $image_info = @getimagesize($file['tmp_name']);
                        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
                        if (!isset($mime_by_extension[$avatar_ext])
                            || $mime !== $mime_by_extension[$avatar_ext]
                            || !$image_info || ($image_info['mime'] ?? '') !== $mime
                            || $image_info[0] <= 0 || $image_info[1] <= 0) {
                            $avatar_error = 'Dosya içeriği ve uzantısı eşleşen geçerli bir JPG, PNG, WEBP veya GIF seçin.';
                        } else {
                            $avatar_upload = $file;
                        }
                    } catch (Throwable $e) {
                        error_log('Group avatar validation: ' . $e->getMessage());
                        $avatar_error = 'Fotoğraf doğrulanamadı. Lütfen tekrar deneyin.';
                    }
                }
            }
        }

        if ($avatar_error) {
            $_SESSION['flash_error'] = $avatar_error;
            header('Location: ' . group_edit_url($slug));
            exit;
        }

        // --- Slug rename logic ---
        $slug_error     = null;
        $active_slug    = $group['slug']; // will be updated if rename succeeds
        $do_slug_rename = false;

        if ($new_slug_input !== '' && $new_slug_input !== $group['slug']) {
            // Cooldown: once per 30 days per group
            $slug_updated_at = $group['slug_updated_at'] ?? null;
            if ($slug_updated_at) {
                $next_allowed = strtotime($slug_updated_at) + (30 * 24 * 3600);
                if (time() < $next_allowed) {
                    $slug_error = 'Grup URL\'si ayda bir kez değiştirilebilir. Tekrar değiştirebileceğiniz tarih: '
                                  . date('d.m.Y', $next_allowed) . '.';
                }
            }

            if (!$slug_error) {
                // Generate a clean slug from the input (handles Turkish chars)
                $candidate_slug = generate_slug($new_slug_input);
                if ($candidate_slug === '' || $candidate_slug === 'item') {
                    $slug_error = 'Geçerli bir grup URL\'si girin.';
                } else {
                    // Check uniqueness
                    $chkSlug = $pdo->prepare("SELECT id FROM groups_table WHERE slug = ? AND id != ?");
                    $chkSlug->execute([$candidate_slug, $group['id']]);
                    if ($chkSlug->fetch()) {
                        $slug_error = 'Bu URL zaten başka bir grup tarafından kullanılıyor: <strong>' . htmlspecialchars($candidate_slug) . '</strong>';
                    } else {
                        $do_slug_rename = true;
                        $active_slug    = $candidate_slug;
                    }
                }
            }
        }

        if ($slug_error) {
            $_SESSION['flash_error'] = $slug_error;
            header('Location: ' . group_edit_url($slug));
            exit;
        }

        try {
            // Stage the avatar file before the transaction (like profile_edit).
            $new_icon  = null;
            $old_icon  = (string)($group['icon'] ?? '');
            if ($avatar_upload !== null) {
                $avatar_dir = ensure_group_avatar_dir($group['id']);
                $avatar_dir = $avatar_dir === false ? false : realpath($avatar_dir);
                if (!$avatar_dir || !$public_root || strpos($avatar_dir, $public_root . '/') !== 0) {
                    throw new RuntimeException('Group avatar directory unavailable');
                }
                $filename = 'g_' . (int)$group['id'] . '_' . bin2hex(random_bytes(16)) . '.' . $avatar_ext;
                $destination = $avatar_dir . '/' . $filename;
                if (!@move_uploaded_file($avatar_upload['tmp_name'], $destination)) {
                    throw new RuntimeException('Group avatar staging failed');
                }
                $new_icon = substr($destination, strlen($public_root) + 1);
            }

            $icon_value   = $remove_avatar ? null : ($new_icon ?? ($old_icon !== '' ? $old_icon : null));
            $icon_changed = $remove_avatar ? ($old_icon !== '') : ($new_icon !== null);

            $pdo->beginTransaction();

            if ($do_slug_rename) {
                // Archive the old slug for 301 redirects
                $pdo->prepare(
                    "INSERT INTO group_slug_history (group_id, old_slug, changed_at) VALUES (?, ?, NOW())"
                )->execute([$group['id'], $group['slug']]);

                $pdo->prepare(
                    "UPDATE groups_table SET name = ?, description = ?, is_private = ?, entry_question = ?, icon = ?, slug = ?, slug_updated_at = NOW() WHERE id = ?"
                )->execute([
                    $group_name,
                    $group_description !== '' ? $group_description : null,
                    $is_private,
                    $entry_question !== '' ? $entry_question : null,
                    $icon_value,
                    $active_slug,
                    $group['id']
                ]);
            } else {
                $pdo->prepare(
                    "UPDATE groups_table SET name = ?, description = ?, is_private = ?, entry_question = ?, icon = ? WHERE id = ?"
                )->execute([
                    $group_name,
                    $group_description !== '' ? $group_description : null,
                    $is_private,
                    $entry_question !== '' ? $entry_question : null,
                    $icon_value,
                    $group['id']
                ]);
            }

            $pdo->commit();
            if ($icon_changed && $old_icon !== '' && $old_icon !== $new_icon) {
                $delete_managed_group_avatar($old_icon);
            }
            $_SESSION['flash'] = 'Değişiklikler kaydedildi.';
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (!empty($new_icon)) {
                $delete_managed_group_avatar($new_icon);
            }
            error_log('Group edit update error: ' . $e->getMessage());
            $_SESSION['flash_error'] = 'Kaydetme başarısız. Lütfen tekrar deneyin.';
            header('Location: ' . group_edit_url($slug));
            exit;
        }

        header('Location: ' . group_edit_url($active_slug) . '?tab=settings');
        exit;
    }
}

// Fetch data for all tabs before rendering HTML
// -- Requests (for applications tab) --
$pending_requests = $approved_requests = $rejected_requests = [];
try {
    $stmtP = $pdo->prepare("SELECT gjr.*, u.username FROM group_join_requests gjr JOIN users u ON u.id = gjr.user_id WHERE gjr.group_id = ? AND gjr.status = 'pending' ORDER BY gjr.created_at ASC LIMIT 200");
    $stmtP->execute([$group['id']]);
    $pending_requests = $stmtP->fetchAll();

    $stmtA = $pdo->prepare("SELECT gjr.*, u.username FROM group_join_requests gjr JOIN users u ON u.id = gjr.user_id WHERE gjr.group_id = ? AND gjr.status = 'approved' ORDER BY gjr.created_at DESC LIMIT 200");
    $stmtA->execute([$group['id']]);
    $approved_requests = $stmtA->fetchAll();

    $stmtR = $pdo->prepare("SELECT gjr.*, u.username FROM group_join_requests gjr JOIN users u ON u.id = gjr.user_id WHERE gjr.group_id = ? AND gjr.status = 'rejected' ORDER BY gjr.created_at DESC LIMIT 200");
    $stmtR->execute([$group['id']]);
    $rejected_requests = $stmtR->fetchAll();
} catch (PDOException $e) {
    if ($e->getCode() !== '42S02') {
        error_log('Requests fetch error (edit page): ' . $e->getMessage());
    }
}
$pending_count = count($pending_requests);

// -- Members (for members tab) --
$edit_members = [];
$pending_invites = [];
try {
    $ms = $pdo->prepare("SELECT gm.user_id, gm.role, gm.joined_at, u.username, u.profile_image, u.is_online, u.show_online_indicator FROM group_members gm JOIN users u ON u.id = gm.user_id WHERE gm.group_id = ? ORDER BY gm.role DESC, gm.joined_at DESC LIMIT 500");
    $ms->execute([$group['id']]);
    $edit_members = $ms->fetchAll();

    ensure_group_invites_table();
    $invStmt = $pdo->prepare("SELECT gi.*, u.username AS invited_username FROM group_invites gi LEFT JOIN users u ON gi.invited_user_id = u.id WHERE gi.group_id = ? ORDER BY gi.created_at DESC LIMIT 100");
    $invStmt->execute([$group['id']]);
    $pending_invites = $invStmt->fetchAll();
} catch (PDOException $e) {
    error_log('Members fetch error: ' . $e->getMessage());
}

// Active tab
$active_tab = $_GET['tab'] ?? 'settings';
if (!in_array($active_tab, ['settings', 'applications', 'members'])) $active_tab = 'settings';
?>

<?php $edit_url = group_edit_url($slug); ?>
<div class="main-container single-column">
    <main class="content-area form-centered profile-settings-container">

        <div class="profile-settings">
            <div class="settings-page-header">
                <a href="<?= htmlspecialchars(group_url($slug), ENT_QUOTES, 'UTF-8') ?>" class="back-link">← Topluluğa Dön</a>
                <div class="settings-header-copy">
                    <h1 class="section-title">Topluluğu Düzenle</h1>
                    <p class="settings-subtitle"><?= htmlspecialchars($group['name']) ?> topluluğunun ayarlarını, başvurularını ve üyelerini tek ekranda yönetin.</p>
                </div>
            </div>

            <nav class="settings-tabs" aria-label="Topluluk ayarları sekmeleri">
                <a href="<?= htmlspecialchars($edit_url . '?tab=settings', ENT_QUOTES, 'UTF-8') ?>"
                   class="settings-tab <?= $active_tab === 'settings' ? 'active' : '' ?>"
                   aria-current="<?= $active_tab === 'settings' ? 'page' : 'false' ?>">Ayarlar</a>
                <a href="<?= htmlspecialchars($edit_url . '?tab=applications', ENT_QUOTES, 'UTF-8') ?>"
                   class="settings-tab <?= $active_tab === 'applications' ? 'active' : '' ?>"
                   aria-current="<?= $active_tab === 'applications' ? 'page' : 'false' ?>">Başvurular<?php if ($pending_count > 0): ?> <span class="badge red"><?= $pending_count ?></span><?php endif; ?></a>
                <a href="<?= htmlspecialchars($edit_url . '?tab=members', ENT_QUOTES, 'UTF-8') ?>"
                   class="settings-tab <?= $active_tab === 'members' ? 'active' : '' ?>"
                   aria-current="<?= $active_tab === 'members' ? 'page' : 'false' ?>">Üyeler (<?= count($edit_members) ?>)</a>
            </nav>

            <?php if (isset($_SESSION['flash'])): ?>
            <div class="profile-settings-note" role="status">
                <?= $_SESSION['flash'] ?>
            </div>
            <?php unset($_SESSION['flash']); ?>
            <?php endif; ?>

            <?php if (isset($_SESSION['flash_error'])): ?>
            <div class="profile-settings-errors" role="alert">
                <?= $_SESSION['flash_error'] ?>
            </div>
            <?php unset($_SESSION['flash_error']); ?>
            <?php endif; ?>

        <!-- TAB: Settings -->
        <?php if ($active_tab === 'settings'): ?>
            <form method="POST" enctype="multipart/form-data" action="<?= htmlspecialchars($edit_url . '?tab=settings', ENT_QUOTES, 'UTF-8') ?>" class="profile-settings-form">
                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                <input type="hidden" name="action" value="save">

                <section class="settings-card">
                    <h2 class="settings-card-title">🖼️ Topluluk Fotoğrafı</h2>
                    <div class="form-row">
                        <label class="form-label" for="group_avatar">Fotoğraf yükle</label>
                        <div class="avatar-upload-box">
                            <?= render_group_avatar($group, 40, 'group-avatar profile-upload-preview') ?>
                            <input type="file" id="group_avatar" name="group_avatar" accept="image/png,image/jpeg,image/webp,image/gif" class="form-control" aria-describedby="group-avatar-hint">
                        </div>
                        <?php if (!empty($group['icon'])): ?>
                            <label class="checkbox-row mt-10">
                                <input type="checkbox" name="remove_group_avatar" value="1">
                                <span>Mevcut fotoğrafı kaldır</span>
                            </label>
                        <?php endif; ?>
                        <p id="group-avatar-hint" class="hint muted small mt-8">PNG, JPG, WEBP veya GIF. Maksimum 2 MB. Kaldırma seçiliyse yeni dosya yüklenmez.</p>
                    </div>
                </section>

                <section class="settings-card">
                    <h2 class="settings-card-title">ℹ️ Temel Bilgiler</h2>
                    <div class="form-row">
                        <label class="form-label" for="group_name">Topluluk Adı</label>
                        <input type="text" id="group_name" name="group_name" value="<?= htmlspecialchars($group['name']) ?>" class="full-width" maxlength="100" required>
                    </div>

                    <div class="form-row">
                        <label class="form-label" for="new_slug">Topluluk URL'si (Slug)</label>
                        <?php
                            $slug_updated_at_val = $group['slug_updated_at'] ?? null;
                            $can_rename_at = $slug_updated_at_val ? strtotime($slug_updated_at_val) + (30 * 24 * 3600) : null;
                            $slug_locked   = $can_rename_at && time() < $can_rename_at;
                        ?>
                        <?php if ($slug_locked): ?>
                            <input type="text" id="new_slug" class="full-width" value="<?= htmlspecialchars($group['slug']) ?>" disabled>
                            <input type="hidden" name="new_slug" value="<?= htmlspecialchars($group['slug']) ?>">
                            <p class="hint muted small mt-8">
                                ⏱ Topluluk URL'si <strong><?= date('d.m.Y', strtotime($slug_updated_at_val)) ?></strong> tarihinde değiştirildi.
                                Tekrar değiştirebileceğiniz tarih: <strong><?= date('d.m.Y', $can_rename_at) ?></strong>.
                            </p>
                        <?php else: ?>
                            <input type="text" id="new_slug" name="new_slug" value="<?= htmlspecialchars($group['slug']) ?>" class="full-width" maxlength="200" placeholder="topluluk-url-adi">
                            <p class="hint muted small mt-8">
                                Mevcut URL: <code><?= htmlspecialchars(group_url($group['slug'])) ?></code><br>
                                URL değiştirirseniz eski adres otomatik yönlendirilir (301). Ayda bir kez değiştirilebilir.
                            </p>
                        <?php endif; ?>
                    </div>

                    <div class="form-row">
                        <label class="form-label" for="group_description">Topluluk Açıklaması <span class="muted">(maks. 500 karakter)</span></label>
                        <textarea id="group_description" name="group_description" class="full-width textarea-small" maxlength="500" placeholder="Topluluk hakkında kısa açıklama..."><?= htmlspecialchars($group['description'] ?? '') ?></textarea>
                    </div>
                </section>

                <section class="settings-card">
                    <h2 class="settings-card-title">🔒 Gizlilik</h2>
                    <label class="checkbox-row">
                        <input type="checkbox" name="is_private" value="1" <?= !empty($group['is_private']) ? 'checked' : '' ?>>
                        <span>Özel topluluk (içerik üyelerle sınırlıdır)</span>
                    </label>

                    <div class="form-row mt-10">
                        <label class="form-label" for="entry_question">Giriş Sorusu <span class="muted">(isteğe bağlı)</span></label>
                        <textarea id="entry_question" name="entry_question" class="full-width textarea-small" placeholder="Bu topluluğa katılmak isteyenlere sorulacak soru..."><?php echo htmlspecialchars($group['entry_question'] ?? ''); ?></textarea>
                    </div>
                </section>

                <section class="settings-card danger-card">
                    <h2 class="settings-card-title">⚠️ Tehlikeli Bölge</h2>
                    <label class="checkbox-row">
                        <input type="checkbox" name="delete_confirm" value="1">
                        <span>Bu topluluğu kalıcı olarak silmeyi onaylıyorum</span>
                    </label>
                    <p class="hint muted small mt-8">Tüm gönderiler, yorumlar ve üyelikler geri alınamaz şekilde silinir.</p>
                </section>

                <div class="profile-settings-action-row">
                    <button type="submit" class="profile-settings-primary">Değişiklikleri Kaydet</button>
                    <a href="<?= htmlspecialchars(group_url($slug), ENT_QUOTES, 'UTF-8') ?>" class="profile-settings-secondary">Vazgeç</a>
                </div>
            </form>
            <?php if (community_cards_enabled()):
                $card_settings_stmt = $pdo->prepare('SELECT card_type, enabled FROM community_card_settings WHERE group_id = ?');
                $card_settings_stmt->execute([(int)$group['id']]);
                $card_settings = $card_settings_stmt->fetch() ?: [];
            ?>
            <form method="POST" action="<?= htmlspecialchars($edit_url . '?tab=settings', ENT_QUOTES, 'UTF-8') ?>" class="profile-settings-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_community_cards">
                <section class="settings-card">
                    <h2 class="settings-card-title">Topluluk kartları</h2>
                    <label class="checkbox-row"><input type="checkbox" name="cards_enabled" value="1" <?= !empty($card_settings['enabled']) ? 'checked' : '' ?>> Kartları etkinleştir</label>
                    <label for="card_type">Kart türü</label>
                    <select id="card_type" name="card_type">
                        <?php foreach (community_card_types() as $type => $label): ?>
                            <option value="<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>" <?= ($card_settings['card_type'] ?? '') === $type ? 'selected' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="hint">Tür değiştirilirse mevcut kartlar korunur; yeni kartlar seçilen türde oluşturulur.</p>
                    <button type="submit" class="profile-settings-primary">Kart ayarlarını kaydet</button>
                </section>
            </form>
            <?php endif; ?>
        <?php endif; ?>

        <!-- TAB: Applications -->
        <?php if ($active_tab === 'applications'): ?>
        <section class="settings-card">
            <h2 class="settings-card-title">📥 Bekleyen Başvurular (<?= $pending_count ?>)</h2>
            <?php if (empty($pending_requests)): ?> 
                <div class="empty-state"><p>Bekleyen başvuru yok.</p></div>
            <?php else: ?>
            <table class="table table-full">
                <thead>
                    <tr class="table-headers">
                        <th>Kullanıcı</th>
                        <th>Yanıt</th>
                        <th class="text-right">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pending_requests as $r): ?>
                    <tr class="table-row">
                        <td><a href="<?= profile_url($r['username']) ?>">@<?= htmlspecialchars($r['username']) ?></a></td>
                        <td class="td-muted td-wrap"><?= nl2br(htmlspecialchars($r['answer'])) ?></td>
                        <td class="text-right">
                            <form method="POST" class="form-inline">
                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                <input type="hidden" name="action" value="approve_request">
                                <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
                                <button type="submit" class="btn btn-join">Onayla</button>
                            </form>
                            <form method="POST" class="form-inline ml-6">
                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                <input type="hidden" name="action" value="reject_request">
                                <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
                                <button type="submit" class="btn btn-danger">Reddet</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </section>

        <section class="settings-card mt-20">
            <h2 class="settings-card-title">✅ Onaylanan Başvurular</h2>
            <?php if (empty($approved_requests)): ?>
                <div class="empty-state"><p>Onaylanan başvuru yok.</p></div>
            <?php else: ?>
            <table class="table table-full">
                <thead>
                    <tr class="table-headers">
                        <th>Kullanıcı</th>
                        <th>Yanıt</th>
                        <th class="text-right">Durum</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($approved_requests as $r): ?>
                    <tr class="table-row">
                        <td><a href="<?= profile_url($r['username']) ?>">@<?= htmlspecialchars($r['username']) ?></a></td>
                        <td class="td-muted td-wrap"><?= nl2br(htmlspecialchars($r['answer'])) ?></td>
                        <td class="text-right text-success font-weight-600">Onaylandı</td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </section>

        <section class="settings-card mt-20">
            <h2 class="settings-card-title">🚫 Reddedilen Başvurular</h2>
            <?php if (empty($rejected_requests)): ?>
                <div class="empty-state"><p>Reddedilen başvuru yok.</p></div>
            <?php else: ?>
            <table class="table table-full">
                <thead>
                    <tr class="table-headers">
                        <th>Kullanıcı</th>
                        <th>Yanıt</th>
                        <th class="text-right">Durum</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rejected_requests as $r): ?>
                    <tr class="table-row">
                        <td><a href="<?= profile_url($r['username']) ?>">@<?= htmlspecialchars($r['username']) ?></a></td>
                        <td class="td-muted td-wrap"><?= nl2br(htmlspecialchars($r['answer'])) ?></td>
                        <td class="text-right text-danger font-weight-600">Reddedildi</td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <!-- TAB: Members -->
        <?php if ($active_tab === 'members'): ?>
        <section class="settings-card">
            <h2 class="settings-card-title">👥 Üyeler (<?= count($edit_members) ?>)</h2>
            <?php if (empty($edit_members)): ?>
                <div class="empty-state"><p>Henüz üye yok.</p></div>
            <?php else: ?>
            <ul class="member-manage-list">
                <?php foreach ($edit_members as $m): ?>
                <li class="member-manage-row">
                    <a href="<?= profile_url($m['username']) ?>" class="member-manage-user">
                        <?= render_user_avatar($m, 40, 'user-avatar', false) ?>
                        <span class="member-manage-name">@<?= htmlspecialchars($m['username']) ?></span>
                        <?php if ($m['role'] === 'admin'): ?>
                            <span class="badge">yönetici</span>
                        <?php endif; ?>
                    </a>
                    <span class="member-manage-meta muted small"><?= htmlspecialchars(date('d.m.Y', strtotime($m['joined_at']))) ?></span>
                    <?php if ((int)$m['user_id'] !== (int)$user_id && $m['role'] !== 'admin'): ?>
                    <form method="POST" class="form-inline">
                        <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                        <input type="hidden" name="action" value="remove_member">
                        <input type="hidden" name="member_id" value="<?= (int)$m['user_id'] ?>">
                        <label><input type="checkbox" name="confirm_remove_member" value="1" required> Çıkarmayı onayla</label>
                        <button type="submit" class="btn btn-danger">Çıkar</button>
                    </form>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </section>

        <section class="settings-card mt-20">
            <h2 class="settings-card-title">✉️ Davet Gönder</h2>
            <form method="POST" class="profile-settings-form" action="<?= htmlspecialchars($edit_url . '?tab=members', ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                <input type="hidden" name="action" value="send_group_invite">
                <div class="form-row">
                    <label class="form-label" for="target_username">Kullanıcı adı</label>
                    <input type="text" id="target_username" name="target_username" class="full-width" placeholder="@kullaniciadi">
                </div>
                <div class="form-row">
                    <label class="form-label" for="target_email">Veya e-posta</label>
                    <input type="email" id="target_email" name="target_email" class="full-width" placeholder="ornek@ornek.com">
                </div>
                <div class="profile-settings-action-row">
                    <button type="submit" class="profile-settings-primary">Daveti Gönder</button>
                </div>
            </form>
        </section>

        <?php if (!empty($pending_invites)): ?>
        <section class="settings-card mt-20">
            <h2 class="settings-card-title">⏳ Bekleyen Davetler</h2>
            <table class="table table-full">
                <thead>
                    <tr class="table-headers">
                        <th>Kullanıcı / E-posta</th>
                        <th>Durum</th>
                        <th>Oluşturuldu</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pending_invites as $invite): ?>
                    <tr class="table-row">
                        <td>
                            <?php if (!empty($invite['invited_username'])): ?>
                                @<?= htmlspecialchars($invite['invited_username']) ?>
                            <?php else: ?>
                                <?= htmlspecialchars($invite['invite_email']) ?>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($invite['status']) ?></td>
                        <td><?= htmlspecialchars($invite['created_at']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </section>
        <?php endif; ?>
        <?php endif; ?>

        </div>

    </main>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
