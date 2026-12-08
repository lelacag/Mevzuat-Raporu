<?php /* EN + TR comments used. */
// Quote reshare ("alıntılayarak paylaş") compose page: /post/{id}/alinti

$extra_stylesheets = ['post-card.css'];
require_once __DIR__ . '/includes/header.php';

$user_id = get_current_user_id();
if (!$user_id) {
    header('Location: ' . BASE_PATH . '/giris');
    exit;
}

// Recover id from the URI when the router/query string did not supply it.
if (empty($_GET['id'])) {
    $reqPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if ($reqPath && preg_match('#/post/([0-9]+)/alinti#', $reqPath, $m)) {
        $_GET['id'] = $m[1];
    }
}

$post_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$source_type = $_GET['type'] ?? '';
$external = is_string($source_type) && in_array($source_type, reshare_source_types(), true);
$target_id = $external ? $post_id : ($source_type === '' && $post_id > 0 ? resolve_reshare_target_id($post_id) : 0);
$target = $target_id ? ($external ? get_reshare_source($source_type, $target_id) : get_resharable_post($target_id)) : null;

if (!$target) {
    $_SESSION['flash'] = '<strong>⚠️</strong> Bu gönderi şu anda alıntılanamıyor.';
    header('Location: ' . BASE_PATH . '/index.php');
    exit;
}

$errors = [];
$draft_content = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $content = trim($_POST['content'] ?? '');
    $draft_content = $content;

    if ($content === '') {
        $errors[] = 'Alıntı içeriği boş olamaz.';
    } else {
        $mention_confirmation = prepare_post_mention_confirmation($content);
        $source = $external ? ['type' => $source_type, 'id' => $target_id] : null;
        $res = create_post($user_id, $content, null, null, $mention_confirmation, $source);
        if (isset($res['error'])) {
            if ($res['error'] === 'suspended') {
                $errors[] = 'Hesabınız geçici olarak yasaklıdır (süresince: ' . htmlspecialchars($res['until']) . ').';
            } else {
                $errors[] = 'Alıntı paylaşılamadı.';
            }
        } elseif (isset($res['id'])) {
            // Link the new post to the original it quotes.
            if (!$external) {
                query('UPDATE posts SET reshare_of = ? WHERE id = ?', [$target_id, (int)$res['id']]);
            }
            if ($external && !empty($target['user_id']) && (int)$target['user_id'] !== (int)$user_id && get_resharable_post((int)$res['id'])) {
                create_notification((int)$target['user_id'], 'reshare', (int)$user_id, (int)$res['id'], post_url((int)$res['id']));
            } elseif (!$external && !empty($res['approved'])) {
                notify_reshare((int)$target['user_id'], (int)$user_id, (int)$res['id']);
            }
            if (!empty($res['has_bad_words'])) {
                $_SESSION['flash'] = 'Alıntınız kötü sözcükler için filtrelendi.';
            } elseif (!empty($res['approved'])) {
                $_SESSION['flash'] = '<strong>🔁</strong> Alıntınız paylaşıldı.';
            } else {
                $_SESSION['flash'] = 'Alıntınız onay bekliyor; onaylandıktan sonra görünür.';
            }
            header('Location: ' . BASE_PATH . '/index.php');
            exit;
        } else {
            $errors[] = 'Alıntı paylaşılamadı.';
        }
    }
}

$embed_post = $external ? null : get_reshared_original($target_id, (int)$user_id);
$source_preview = $external ? $target : null;
$target_url = $external ? $target['url'] : get_post_url($target_id, $target['username'] ?? null);
?>
<div class="main-container">
    <!-- Left Sidebar -->
    <aside class="sidebar sidebar-left">
        <div class="sidebar-section">
            <div class="sidebar-title">Navigasyon</div>
            <ul class="sidebar-list">
                <li><a href="<?= BASE_PATH ?>/index.php">← Ana Sayfa</a></li>
                <li><a href="<?= htmlspecialchars($target_url, ENT_QUOTES, 'UTF-8') ?>">← Gönderiye Dön</a></li>
            </ul>
        </div>
    </aside>

    <main class="content-area form-centered">
        <h1 class="section-title">Alıntılayarak Paylaş</h1>

        <?php if (!empty($errors)): ?>
            <div class="form-alert form-alert-error">
                <?php foreach ($errors as $error): ?>
                    <div class="form-alert-item"><?= htmlspecialchars($error) ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="post-form-container">
            <form method="POST" class="post-form">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                <label for="quote-content" class="sr-only">Alıntı metni</label>
                <textarea id="quote-content" name="content" placeholder="Bu gönderi hakkında ne düşünüyorsun?" required autofocus><?= htmlspecialchars($draft_content, ENT_QUOTES, 'UTF-8') ?></textarea>
                <?php if ($external): ?>
                    <?php require __DIR__ . '/templates/reshare-source-preview.php'; ?>
                <?php else: ?>
                    <?php require __DIR__ . '/templates/post-embed.php'; ?>
                <?php endif; ?>
                <div class="post-form-actions">
                    <button type="submit" class="btn-post">Paylaş</button>
                </div>
            </form>
        </div>
    </main>

    <!-- Right Sidebar -->
    <aside class="sidebar sidebar-right">
        <div class="sidebar-help">
            <p class="sidebar-help-title">İpuçları:</p>
            <ul class="sidebar-help-list">
                <li>Alıntınız, orijinal gönderiyle birlikte akışta görünür</li>
                <li>Orijinal gönderinin sahibi bilgilendirilir</li>
                <li>Kötü sözcükler filtrelenir</li>
            </ul>
        </div>
    </aside>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
