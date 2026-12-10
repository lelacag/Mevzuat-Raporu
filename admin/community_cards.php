<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$adminId = (int)get_current_user_id();
if (!$adminId) {
    header('Location: ' . BASE_PATH . '/giris');
    exit;
}
if (!is_admin()) {
    http_response_code(403);
    exit('Yetkiniz yok.');
}
if (!community_cards_enabled()) {
    http_response_code(404);
    exit('Topluluk kartları etkin değil.');
}
$current_user = get_user($adminId);
$id = (int)($_GET['id'] ?? 0);
$status = (string)($_GET['status'] ?? 'pending');
$term = trim((string)($_GET['q'] ?? ''));
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
$labels = community_card_moderation_labels();
if ((!isset($labels[$status]) && $status !== 'all') || mb_strlen($term, 'UTF-8') > 200 || $page === false) {
    http_response_code(400);
    exit('Geçerli bir filtre, arama ve sayfa seçin.');
}
$edit = $id ? community_card_get($pdo, $id, $adminId, true) : null;
if ($id && !$edit) {
    http_response_code(404);
    exit('Kart bulunamadı.');
}
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    try {
        $photo = ($_POST['action'] ?? '') === 'save' ? community_card_prepare_photo($_FILES['photo'] ?? []) : null;
        community_card_moderate($pdo, (int)($_POST['card_id'] ?? 0), $adminId, (int)($_POST['revision'] ?? 0),
            (string)($_POST['action'] ?? ''), $_POST, true, $photo);
        $_SESSION['flash'] = 'Kart inceleme işlemi kaydedildi.';
        header('Location: ' . BASE_PATH . '/admin/community_cards.php?' . http_build_query([
            'status' => $status, 'q' => $term, 'page' => $page, 'id' => $id,
        ]));
        exit;
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log('Community card moderation: ' . $e->getMessage());
        $error = 'Kart işlemi tamamlanamadı. Durumu kontrol edip tekrar deneyin.';
    }
}
$queue = community_card_review_queue($pdo, $status, $term, $page);
$counts = $pdo->query('SELECT moderation_status, COUNT(*) AS total FROM community_cards GROUP BY moderation_status')->fetchAll(PDO::FETCH_KEY_PAIR);
$history = [];
if ($edit) {
    $stmt = $pdo->prepare('SELECT a.*, u.username FROM community_card_audit_logs a LEFT JOIN users u ON u.id = a.actor_id
        WHERE a.card_id = ? ORDER BY a.id DESC LIMIT 30');
    $stmt->execute([$id]);
    $history = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
$e = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$queueParams = ['status' => $status, 'q' => $term, 'page' => $page];
$extra_head = '<link rel="stylesheet" href="' . $e(BASE_PATH . '/assets/css/community-cards.css?v=' . filemtime(__DIR__ . '/../assets/css/community-cards.css')) . '">'
    . '<link rel="stylesheet" href="' . $e(BASE_PATH . '/assets/css/card-review.css?v=' . filemtime(__DIR__ . '/../assets/css/card-review.css')) . '">';
require __DIR__ . '/_header.php';
require __DIR__ . '/_nav.php';
?>
<main id="card-review" class="card-review">
    <header class="card-review-heading">
        <div><p class="card-review-eyebrow">İçerik kontrolü</p><h1>Kart inceleme</h1><p>Yeni kartlar hemen yayınlanır. Bilgilerini kontrol et, düzelt veya gerekçesiyle reddet.</p></div>
        <a class="card-review-button secondary" href="<?= $e(community_cards_url()) ?>">Topluluk kartları</a>
    </header>
    <?php if ($error !== ''): ?><p class="card-review-alert error" role="alert"><?= $e($error) ?></p><?php endif; ?>
    <?php if (isset($_SESSION['flash'])): ?><p class="card-review-alert" role="status"><?= $e($_SESSION['flash']) ?></p><?php unset($_SESSION['flash']); endif; ?>
    <nav class="card-review-tabs" aria-label="İnceleme durumu">
        <?php foreach (array_merge(['all' => 'Tüm kartlar'], $labels) as $key => $label): ?>
            <a href="?<?= $e(http_build_query(['status' => $key, 'q' => $term])) ?>" <?= $status === $key ? 'aria-current="page"' : '' ?>>
                <?= $e($label) ?><span><?= $key === 'all' ? array_sum($counts) : (int)($counts[$key] ?? 0) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
    <?php if ($edit): ?>
        <p><a href="?<?= $e(http_build_query($queueParams)) ?>">← Kart listesine dön</a></p>
        <section class="card-review-detail">
            <div class="card-review-preview">
                <?php if ($edit['image_mime']): ?><img src="<?= $e(community_card_image_url($id)) ?>" alt=""><?php endif; ?>
                <span class="card-review-badge <?= $e($edit['moderation_status']) ?>"><?= $e($labels[$edit['moderation_status']]) ?></span>
                <h2><?= $e($edit['title']) ?></h2>
                <p><?= $e($edit['group_name']) ?> · <?= $e(community_card_types()[$edit['card_type']]) ?></p>
                <p><a href="<?= $e(BASE_PATH . '/community_cards.php?id=' . $id) ?>">Kart sayfasını aç →</a></p>
                <?php if ($edit['moderation_reason'] !== ''): ?><p><strong>Ret gerekçesi:</strong> <?= $e($edit['moderation_reason']) ?></p><?php endif; ?>
                <form method="POST" class="community-cards-form">
                    <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                    <input type="hidden" name="card_id" value="<?= $id ?>">
                    <input type="hidden" name="revision" value="<?= (int)($_POST['revision'] ?? $edit['revision']) ?>">
                    <button class="card-review-button" name="action" value="approve">Kartı onayla</button>
                </form>
                <form method="POST" class="community-cards-form">
                    <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                    <input type="hidden" name="card_id" value="<?= $id ?>">
                    <input type="hidden" name="revision" value="<?= (int)($_POST['revision'] ?? $edit['revision']) ?>">
                    <label for="rejection-reason">Ret gerekçesi (kart sahibine gösterilir)</label>
                    <textarea id="rejection-reason" name="reason" maxlength="500" required><?= $e($_POST['reason'] ?? $edit['moderation_reason']) ?></textarea>
                    <p>Reddetmek kartı gizler; puanlar, gönderiler ve defter atamaları silinmez. Kart sahibinin yeniden gönderimi veya yönetici onayı sonrası yeniden görünür olur.</p>
                    <button class="card-review-button danger" name="action" value="reject">Gerekçeyle reddet</button>
                </form>
            </div>
            <div class="card-review-editor">
                <h2>Kart bilgilerini düzelt</h2>
                <p>Kaydetmek inceleme durumunu değiştirmez. Kontrolü bitirdiğinde ayrıca onaylayabilirsin.</p>
                <form method="POST" enctype="multipart/form-data" class="community-cards-form">
                    <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                    <input type="hidden" name="card_id" value="<?= $id ?>">
                    <input type="hidden" name="revision" value="<?= (int)($_POST['revision'] ?? $edit['revision']) ?>">
                    <?php
                    $cardEditType = $edit['card_type'];
                    $cardEditHasPhoto = !empty($edit['image_mime']);
                    $cardEditInput = ($_POST['action'] ?? '') === 'save' ? $_POST : array_merge($edit['details'], ['title' => $edit['title']]);
                    require __DIR__ . '/../templates/community-card-edit-fields.php';
                    ?>
                    <button class="card-review-button" name="action" value="save">Düzeltmeleri kaydet</button>
                </form>
            </div>
        </section>
        <section class="card-review-history">
            <h2>İşlem geçmişi</h2>
            <p>Son 30 işlem; önceki ve sonraki bilgiler kaydedilir.</p>
            <?php if (!$history): ?><p>Henüz inceleme işlemi yok.</p><?php endif; ?>
            <?php $actions = ['approve' => 'Onaylandı', 'reject' => 'Reddedildi', 'save' => 'Yönetici düzeltmesi', 'resubmit' => 'Düzeltilip yeniden gönderildi']; ?>
            <?php foreach ($history as $event): ?>
                <details>
                    <summary><?= $e($actions[$event['action']]) ?> · <?= $e($event['username'] ?? ('#' . $event['actor_id'])) ?> · <?= $e($event['created_at']) ?></summary>
                    <h3>Önce</h3><pre><?= $e(json_encode(json_decode($event['before_data'], true, 512, JSON_THROW_ON_ERROR), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) ?></pre>
                    <h3>Sonra</h3><pre><?= $e(json_encode(json_decode($event['after_data'], true, 512, JSON_THROW_ON_ERROR), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) ?></pre>
                </details>
            <?php endforeach; ?>
        </section>
    <?php else: ?>
        <form method="GET" class="card-review-search">
            <input type="hidden" name="status" value="<?= $e($status) ?>">
            <label for="review-search">Kart, kullanıcı veya topluluk ara</label>
            <div><input id="review-search" name="q" maxlength="200" value="<?= $e($term) ?>"><button class="card-review-button">Ara</button></div>
        </form>
        <p><?= $queue['total'] ?> kart · Sayfa <?= $page ?></p>
        <?php if (!$queue['cards']): ?><section class="card-review-empty"><h2>İncelenecek kart bulunamadı</h2><p>Diğer durumları seçebilir veya aramanı değiştirebilirsin.</p></section><?php endif; ?>
        <div class="card-review-grid">
        <?php foreach ($queue['cards'] as $item): ?>
            <article class="card-review-item">
                <a class="card-review-art" href="?<?= $e(http_build_query(array_merge($queueParams, ['id' => $item['id']]))) ?>" aria-label="<?= $e($item['title']) ?> kartını incele">
                    <?php if ($item['image_mime']): ?><img src="<?= $e(community_card_image_url((int)$item['id'])) ?>" alt="" loading="lazy"><?php else: ?><span><?= $e(community_card_types()[$item['card_type']]) ?></span><?php endif; ?>
                </a>
                <div class="card-review-item-body">
                    <span class="card-review-badge <?= $e($item['moderation_status']) ?>"><?= $e($labels[$item['moderation_status']]) ?></span>
                    <h2><a href="?<?= $e(http_build_query(array_merge($queueParams, ['id' => $item['id']]))) ?>"><?= $e($item['title']) ?></a></h2>
                    <p>@<?= $e($item['username']) ?><br><?= $e($item['group_name']) ?> · <?= $e(community_card_types()[$item['card_type']]) ?><br><?= $e($item['created_at']) ?></p>
                    <a class="card-review-button secondary" href="?<?= $e(http_build_query(array_merge($queueParams, ['id' => $item['id']]))) ?>">İncele ve düzenle</a>
                    <?php if ($item['moderation_status'] === 'pending'): ?>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                            <input type="hidden" name="card_id" value="<?= (int)$item['id'] ?>">
                            <input type="hidden" name="revision" value="<?= (int)$item['revision'] ?>">
                            <button class="card-review-button" name="action" value="approve">Onayla</button>
                        </form>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
        </div>
        <nav class="card-review-pagination" aria-label="İnceleme sayfaları">
            <?php if ($page > 1): ?><a href="?<?= $e(http_build_query(array_merge($queueParams, ['page' => $page - 1]))) ?>">← Önceki</a><?php endif; ?>
            <?php if ($page * 24 < $queue['total']): ?><a href="?<?= $e(http_build_query(array_merge($queueParams, ['page' => $page + 1]))) ?>">Sonraki →</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/_footer.php'; ?>
