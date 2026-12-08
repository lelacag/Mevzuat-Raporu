<?php /* EN + TR comments used. */
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/functions.php';

$user_id = get_current_user_id();
if (!$user_id) {
    header("Location: " . BASE_PATH . "/giris");
    exit;
}

$post_id = $_GET['id'] ?? null;
$return_id = isset($_GET['return_id']) ? (int)$_GET['return_id'] : null;
if (!$post_id) {
    header("Location: " . home_url());
    exit;
}

// Get post with username
$stmt = query("SELECT p.*, u.username FROM posts p JOIN users u ON p.user_id = u.id WHERE p.id = ? AND p.deleted_at IS NULL", [$post_id]);
$post = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$post) {
    $_SESSION['flash_error'] = 'Gönderi bulunamadı';
    header("Location: " . home_url());
    exit;
}

// Check if user can edit
$user_info = get_user($user_id);
// Allow premium users even if they still have role 'rookie'
// Exception: owners may always edit their own future-scheduled posts
$is_future_scheduled = !empty($post['scheduled_at']) && ((function_exists('schedule_post_utc_timestamp') ? schedule_post_utc_timestamp($post['scheduled_at']) : strtotime($post['scheduled_at'])) > time());
if ($user_info && isset($user_info['role']) && $user_info['role'] === 'rookie' && !is_user_premium($user_id) && !$is_future_scheduled) {
    // Show green notification (Premium CTA) and redirect back to the post
    error_log("edit page blocked: rookie user={$user_id} post={$post_id} is_premium=" . (is_user_premium($user_id) ? '1' : '0'));
    $_SESSION['flash'] = sprintf(t('rookie_restricted_edit'), BASE_PATH . '/premium.php');
    header("Location: " . BASE_PATH . "/post.php?id=" . $post_id);
    exit;
}
if (!can_edit_post($user_id, $post_id)) {
    error_log("edit page blocked: can_edit_post returned false user={$user_id} post={$post_id}");
    $_SESSION['flash_error'] = 'Bu gönderiyi düzenleme yetkiniz yok';
    header("Location: " . BASE_PATH . "/post.php?id=" . $post_id);
    exit;
}

$edit_content = (string)$post['content'];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['insert_type'])) {
    require_csrf();
    if ((int)($_POST['post_id'] ?? 0) === (int)$post_id) {
        $edit_content = append_rich_text_marker(
            (string)($_POST['content'] ?? $edit_content),
            (string)$_POST['insert_type'],
            $_POST
        );
    }
}
$rich_text_toolbar_action = edit_post_url($post_id);
if ($return_id) {
    $rich_text_toolbar_action .= '?return_id=' . $return_id;
}
?>

<div class="main-container post-editor-layout">
    <!-- Left Sidebar -->
    <aside class="sidebar sidebar-left">
        <div class="sidebar-section">
            <div class="sidebar-title">Navigasyon</div>
            <ul class="sidebar-list">
                <li><a href="<?= BASE_PATH ?>/index.php">← Ana Sayfa</a></li>
                <li><a href="<?= BASE_PATH ?>/post.php?id=<?= $return_id ?: $post_id ?>">← Gönderiye Dön</a></li>
                <li><a href="<?= profile_url($post['username']) ?>">Profilim</a></li>
            </ul>
        </div>
        
        <div class="sidebar-section">
            <div class="sidebar-title">Düzenleme Bilgisi</div>
            <div class="sidebar-note padded">
                <p class="muted mb-8"><strong>Gönderi #<?= $post_id ?></strong></p>
                <p class="muted mb-8">✏️ Gönderi düzenleme yalnızca <strong>Premium</strong> kullanıcılar içindir</p>
                <p class="muted mb-8">📝 Düzenleme geçmişi kaydedilir</p>
                <p class="muted">🔒 Kötü kelimeler otomatik sansürlenir</p>
            </div>
        </div>
    </aside>

    <main class="content-area narrow">
        <h1 class="section-title">✏️ Gönderiyi Düzenle</h1>

        <?php if (isset($_SESSION['flash_error'])): ?>
            <div class="alert alert-danger">
                <?= htmlspecialchars($_SESSION['flash_error']) ?>
            </div>
            <?php unset($_SESSION['flash_error']); ?>
        <?php endif; ?> 

        <?php if (isset($_SESSION['flash'])): ?>
            <div class="alert alert-success">
                <?= htmlspecialchars($_SESSION['flash']) ?>
            </div>
            <?php unset($_SESSION['flash']); ?>
        <?php endif; ?> 

        <div class="post-form-container">
            <a href="<?= BASE_PATH ?>/post.php?id=<?= $return_id ?: $post_id ?>" class="back-link">< Gönderiye Dön</a>
            
            <form method="POST" action="<?= BASE_PATH ?>/api/edit_post.php" class="post-form">
                <input type="hidden" name="post_id" value="<?= $post_id ?>">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                <?php if ($return_id): ?>
                    <input type="hidden" name="return_id" value="<?= $return_id ?>">
                <?php endif; ?>
                
                <div class="padded info-box" style="margin-bottom:15px;border:1px solid #e0e0e0;border-radius:3px;background:#f9f9f9;">
                    <div class="muted" style="margin-bottom:10px;font-size:12px;">
                        <span class="badge-pill color-2ecc71">#<?= $post_id ?></span>
                        <span class="ml-10">@<?= htmlspecialchars($post['username']) ?></span>
                    </div>
                    <?php if (!empty($post['scheduled_at'])): ?>
                    <?php $now = time(); $scheduled_ts = function_exists('schedule_post_utc_timestamp') ? schedule_post_utc_timestamp($post['scheduled_at']) : strtotime($post['scheduled_at']); ?>
                    <?php if ($scheduled_ts > $now): ?>
                        <div style="margin-top:8px; font-size:12px;">
                            <strong>Planlanmış Yayın Tarihi:</strong> <?= htmlspecialchars(format_time($post['scheduled_at'])) ?>
                        </div>
                    </div>

                    <div class="post-schedule-edit" style="margin-bottom: 12px; padding: 12px; border:1px solid #eee; border-radius:4px; background: #fff;">
                        <label for="scheduled_at" style="font-size:13px; font-weight:600;">Planlama Tarihi (düzenle)</label>
                        <input id="scheduled_at" type="datetime-local" name="scheduled_at" class="input-full" value="<?= htmlspecialchars($_POST['scheduled_at'] ?? (function_exists('schedule_post_local_datetime_value') ? schedule_post_local_datetime_value($post['scheduled_at']) : date('Y-m-d\TH:i', $scheduled_ts))) ?>" />
                        <small style="color:#666;">Boş bırakılırsa mevcut planlama korunur.</small>
                    </div>

                    <?php include __DIR__ . '/templates/rich-text-toolbar.php'; ?>
                    <textarea name="content" id="content" rows="8" required placeholder="Gönderinizi buraya yazın..." class="input-full textarea-large"><?= htmlspecialchars($edit_content) ?></textarea>
                    <?php goto edit_form_render; ?>
                    <?php elseif ($scheduled_ts <= $now): ?>
                        <div style="margin-top:8px; font-size:12px; padding:10px; border:1px solid #eee; border-radius:4px; background:#f9f9f9;">
                            <strong>Bu gönderi programlı olarak yayınlanmıştı.</strong><br>
                            Yayın tarihi: <?= htmlspecialchars(format_time($post['scheduled_at'])) ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

                <?php include __DIR__ . '/templates/rich-text-toolbar.php'; ?>
                <textarea name="content" id="content" rows="8" required placeholder="Gönderinizi buraya yazın..." class="input-full textarea-large"><?= htmlspecialchars($edit_content) ?></textarea>
                <?php edit_form_render: ?>
                
                <div class="post-form-actions">
                    <span class="char-count">
                        <?= mb_strlen($edit_content) ?> /
                        <?php 
                        $limit = get_user_post_limit($user_id);
                        if ($limit == 0): ?>
                            ∞ karakter
                        <?php else: ?>
                            <?= $limit ?> karakter
                        <?php endif; ?>
                    </span>
                    <div class="flex-row">
                        <a href="<?= BASE_PATH ?>/post.php?id=<?= $return_id ?: $post_id ?>" class="btn-cancel">İptal</a>
                        <button type="submit" class="btn-post">💾 Kaydet</button>
                    </div>
                </div>
            </form>
        </div>
    </main>

    <!-- Right Sidebar -->
    <aside class="sidebar sidebar-right">
        <div class="sidebar-section">
            <div class="sidebar-title">📌 Düzenleme Kuralları</div>
            <div class="sidebar-note padded">
                <ul style="margin:0;padding-left:20px;line-height:1.8;">
                    <li>Gönderi düzenleme yalnızca <strong>Premium</strong> kullanıcılar içindir</li>
                    <li>Düzenleme geçmişi sistem tarafından kaydedilir</li>
                    <li>Uygunsuz kelimeler otomatik olarak sansürlenir</li>
                    <li>Değişiklikler anında yayınlanır</li>
                </ul>
            </div>
        </div>
        
        <div class="sidebar-section">
            <div class="sidebar-title">ℹ️ Yardım</div>
            <div style="padding:10px;font-size:12px;color:#666;line-height:1.6;">
                <p><strong>Karakter Limiti:</strong></p>
                <p style="margin:5px 0;">
                    <?php if (get_user_post_limit($user_id) == 0): ?>
                        Sınırsız karakter kullanabilirsiniz
                    <?php else: ?>
                        En fazla <?= get_user_post_limit($user_id) ?> karakter
                    <?php endif; ?>
                </p>
            </div>
        </div>
    </aside>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>