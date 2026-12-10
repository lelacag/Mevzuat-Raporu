<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
header('Cache-Control: private, no-store');

$adminId = (int)get_current_user_id();
if (!$adminId) {
    header('Location: ' . BASE_PATH . '/giris');
    exit;
}
if (!is_admin()) {
    http_response_code(403);
    exit('Yetkiniz yok.');
}
if (!defters_enabled($pdo)) {
    http_response_code(503);
    exit('Defterler için önce 0021_defters.sql göçünü uygulayın ve topluluk kartlarını etkinleştirin.');
}
$current_user = get_user($adminId);
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$error = '';
$edit = $id ? defter_get($pdo, $id, true) : null;
if ($id && !$edit) {
    http_response_code(404);
    exit('Defter bulunamadı.');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save') {
            $id = defter_save($pdo, $id, $_POST, $adminId);
        } elseif ($action === 'reward_save' && $edit) {
            defter_reward_save($pdo, $id, $_POST, $adminId);
        } elseif ($action === 'assign' && $edit) {
            defter_assign_card($pdo, $id, (int)($_POST['card_id'] ?? 0), (int)($_POST['position'] ?? 0), $adminId);
        } elseif ($action === 'publish' && $edit) {
            defter_change_status($pdo, $id, 'published', $adminId);
        } elseif ($action === 'archive' && $edit) {
            if (!isset($_POST['confirm'])) throw new InvalidArgumentException('Arşivleme işlemini onaylayın.');
            defter_change_status($pdo, $id, 'archived', $adminId);
        } elseif (in_array($action, ['remove', 'position', 'revoke', 'restore'], true) && $edit) {
            $assignmentId = (int)($_POST['assignment_id'] ?? 0);
            $pdo->beginTransaction();
            defter_lock($pdo, $id);
            $stmt = $pdo->prepare('SELECT id FROM defter_cards WHERE id = ? AND defter_id = ? FOR UPDATE');
            $stmt->execute([$assignmentId, $id]);
            if (!$stmt->fetchColumn()) throw new InvalidArgumentException('Kart ataması bulunamadı.');
            if ($action === 'remove') {
                if (!isset($_POST['confirm'])) throw new InvalidArgumentException('Kart ve koleksiyon kayıtlarını kaldırmayı onaylayın.');
                $pdo->prepare('DELETE FROM defter_cards WHERE id = ?')->execute([$assignmentId]);
            } elseif ($action === 'position') {
                $pdo->prepare('UPDATE defter_cards SET position = ? WHERE id = ?')->execute([(int)($_POST['position'] ?? 0), $assignmentId]);
            } else {
                $userId = (int)($_POST['user_id'] ?? 0);
                $stmt = $pdo->prepare('SELECT id FROM users WHERE id = ? AND deleted_at IS NULL');
                $stmt->execute([$userId]);
                if (!$stmt->fetchColumn()) throw new InvalidArgumentException('Kullanıcı bulunamadı.');
                if ($action === 'restore') {
                    $pdo->prepare('DELETE FROM defter_revocations WHERE assignment_id = ? AND user_id = ?')->execute([$assignmentId, $userId]);
                } else {
                    $reason = trim((string)($_POST['reason'] ?? ''));
                    if ($reason === '' || mb_strlen($reason, 'UTF-8') > 500) {
                        throw new InvalidArgumentException('Gerekçe 1–500 karakter olmalıdır.');
                    }
                    $pdo->prepare('INSERT INTO defter_revocations (assignment_id, user_id, reason, revoked_by) VALUES (?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE reason = VALUES(reason), revoked_by = VALUES(revoked_by), revoked_at = CURRENT_TIMESTAMP')
                        ->execute([$assignmentId, $userId, $reason, $adminId]);
                }
            }
            defter_audit($pdo, $adminId, $action, 'defter:' . $id . ';assignment:' . $assignmentId . ';user:' . (int)($_POST['user_id'] ?? 0));
            $pdo->commit();
        } else {
            throw new InvalidArgumentException('Geçersiz işlem.');
        }
        $_SESSION['flash'] = 'Defter işlemi kaydedildi.';
        $redirect = BASE_PATH . '/admin/defters.php?id=' . $id;
        if ($action === 'assign') {
            $redirect .= '&' . http_build_query(['q' => trim((string)($_POST['q'] ?? ''))]) . '#card-picker';
        } elseif ($action === 'reward_save') {
            $redirect .= '#defter-rewards';
        }
        header('Location: ' . $redirect);
        exit;
    } catch (InvalidArgumentException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Defter admin: ' . $e->getMessage());
        $error = 'İşlem tamamlanamadı. Lütfen durumu kontrol edip tekrar deneyin.';
    }
    $edit = $id ? defter_get($pdo, $id, true) : null;
}
$all = $pdo->query('SELECT d.*, (SELECT COUNT(*) FROM defter_cards dc WHERE dc.defter_id = d.id) AS card_count FROM defters d ORDER BY d.id DESC')->fetchAll(PDO::FETCH_ASSOC);
$assignments = [];
$searchCards = [];
if ($edit) {
    $stmt = $pdo->prepare('SELECT dc.*, c.title, g.name AS group_name FROM defter_cards dc
        LEFT JOIN community_cards c ON c.id = dc.card_id LEFT JOIN groups_table g ON g.id = c.group_id
        WHERE dc.defter_id = ? ORDER BY dc.position, dc.id');
    $stmt->execute([$id]);
    $assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $term = trim((string)($_POST['q'] ?? $_GET['q'] ?? ''));
    if ($edit['status'] !== 'archived') {
        $stmt = $pdo->prepare('SELECT c.id, c.title, c.image_mime, g.slug, g.name AS group_name FROM community_cards c
            JOIN groups_table g ON g.id = c.group_id AND g.is_private = 0
            JOIN users u ON u.id = c.user_id AND u.deleted_at IS NULL
            WHERE c.card_type = ? AND c.moderation_status <> \'rejected\' AND c.title LIKE ? AND NOT EXISTS
                (SELECT 1 FROM defter_cards dc WHERE dc.defter_id = ? AND dc.card_id = c.id)
            ORDER BY c.title, c.id LIMIT 50');
        $stmt->execute([$edit['card_type'], '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%', $id]);
        $searchCards = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
$statuses = ['draft' => 'Taslak', 'published' => 'Yayında', 'archived' => 'Arşivlenmiş'];
$rewardPage = filter_var($_GET['reward_page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
if ($rewardPage === false) {
    http_response_code(400);
    exit('Geçerli bir hediye sayfası seçin.');
}
$rewardConfig = $edit ? defter_reward_config($pdo, $id) : null;
$rewardData = $edit ? defter_reward_admin_data($pdo, $id, $rewardPage) : null;
$inspectUser = null;
$inspectCards = [];
if ($edit && trim((string)($_GET['user'] ?? '')) !== '') {
    $inspectUser = get_user_by_username(trim((string)$_GET['user']));
    if (!$inspectUser) {
        $error = 'Kullanıcı bulunamadı.';
    } else {
        $inspectCards = defter_user_cards($pdo, (int)$inspectUser['id'], $id, null, true);
    }
}
$e = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$extra_head = '<link rel="stylesheet" href="' . $e(BASE_PATH . '/assets/css/defters.css?v=' . filemtime(__DIR__ . '/../assets/css/defters.css')) . '">';
require __DIR__ . '/_header.php';
require __DIR__ . '/_nav.php';
?>
<main id="defter-admin" class="defter-admin">
<header class="defter-admin-hero">
    <div class="defter-admin-heading">
        <span class="defter-admin-mark" aria-hidden="true"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="5" y="3" width="15" height="18" rx="2"/><path d="M9 3v18M3 7h4M3 12h4M3 17h4M12 8h5M12 12h5"/></svg></span>
        <div><p class="defter-admin-eyebrow">Koleksiyon yönetimi</p><h1>Defterler</h1><p>Kartları bir araya getir, koleksiyonları yayınla.</p></div>
    </div>
    <div class="defter-admin-actions">
        <a class="defter-button defter-button-secondary" href="<?= $e(BASE_PATH . '/defterler') ?>">Defterleri görüntüle</a>
        <a class="defter-button" href="<?= $e(BASE_PATH . '/admin/defters.php') ?>">+ Yeni defter</a>
    </div>
</header>
<?php if ($error !== ''): ?><p class="defter-admin-alert" role="alert"><?= $e($error) ?></p><?php endif; ?>
<div class="defter-admin-workspace">
<aside class="defter-admin-library" aria-labelledby="defter-library-title">
    <div class="defter-admin-library-heading"><h2 id="defter-library-title">Koleksiyonlar</h2><span class="defter-count"><?= count($all) ?></span></div>
    <nav aria-label="Düzenlenecek defter">
    <?php foreach ($all as $row): ?>
        <a class="defter-library-item<?= (int)$row['id'] === $id ? ' is-active' : '' ?>" href="?id=<?= (int)$row['id'] ?>"<?= (int)$row['id'] === $id ? ' aria-current="page"' : '' ?>>
            <strong><?= $e($row['title']) ?></strong>
            <span><span class="defter-status defter-status-<?= $e($row['status']) ?>"><?= $e($statuses[$row['status']]) ?></span><span><?= (int)$row['card_count'] ?> kart</span></span>
        </a>
    <?php endforeach; ?>
    </nav>
    <?php if (!$all): ?><p class="defter-admin-empty">Henüz defter yok. İlk koleksiyonunu oluşturarak başla.</p><?php endif; ?>
    <p class="defter-admin-library-note">Taslaklar yalnızca yöneticiler tarafından görülebilir.</p>
</aside>
<div class="defter-admin-editor">
<?php if ($edit): ?>
<nav class="defter-admin-steps" aria-label="Defter düzenleme bölümleri">
    <a href="#defter-settings"><span>01</span> Defter bilgileri</a>
    <a href="#defter-assigned"><span>02</span> Atanmış kartlar <b><?= count($assignments) ?></b></a>
    <?php if ($edit['status'] !== 'archived'): ?><a href="#card-picker"><span>03</span> Kart ekle</a><?php endif; ?>
    <a href="#defter-rewards"><span>04</span> Tamamlama hediyesi</a>
</nav>
<?php endif; ?>
<section id="defter-settings" class="defter-admin-panel" aria-labelledby="defter-settings-title">
<div class="defter-panel-heading">
    <div><p class="defter-admin-eyebrow">Temel bilgiler</p><h2 id="defter-settings-title"><?= $edit ? 'Defteri düzenle' : 'Yeni defter oluştur' ?></h2><p>Koleksiyonuna bir ad ver ve hangi kartları içereceğini seç.</p></div>
    <?php if ($edit): ?><a class="defter-button defter-button-secondary" href="<?= $e(defters_url($current_user['username'], $id) . '&preview=1') ?>">Önizle →</a><?php endif; ?>
</div>
<form method="post" class="defter-admin-form defter-editor-form">
    <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
    <input type="hidden" name="id" value="<?= $id ?>">
    <input type="hidden" name="action" value="save">
    <div class="defter-field">
        <label for="defter-title">Defter adı <span>Gerekli</span></label>
        <input id="defter-title" name="title" maxlength="200" required placeholder="Örn. Film Defteri" value="<?= $e($_POST['title'] ?? $edit['title'] ?? '') ?>">
    </div>
    <div class="defter-field">
        <label for="defter-type">Kart türü</label>
        <select id="defter-type" name="card_type" aria-describedby="defter-type-help">
            <?php foreach (community_card_types() as $type => $label): ?>
                <option value="<?= $type ?>" <?= ($_POST['card_type'] ?? $edit['card_type'] ?? '') === $type ? 'selected' : '' ?>><?= $e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <small id="defter-type-help">Kart atandıktan sonra tür değiştirilemez.</small>
    </div>
    <div class="defter-field defter-field-wide">
        <label for="defter-description">Açıklama <span>İsteğe bağlı</span></label>
        <textarea id="defter-description" name="description" maxlength="5000" placeholder="Bu defterin hikâyesi ne? Kullanıcıların neler keşfedeceğini anlat."><?= $e($_POST['description'] ?? $edit['description'] ?? '') ?></textarea>
    </div>
    <div class="defter-form-footer">
        <small><?= $edit ? 'Değişiklikler otomatik kaydedilmez.' : 'Yeni defter taslak olarak oluşturulur.' ?></small>
        <button type="submit"><?= $edit ? 'Değişiklikleri kaydet' : 'Defteri oluştur' ?></button>
    </div>
</form>
<?php if ($edit): ?>
<div class="defter-publish-panel">
    <div class="defter-panel-heading">
        <div><h3>Yayın durumu</h3><p><?= $edit['status'] === 'draft' ? 'Kartlarını ekle, önizle ve hazır olduğunda yayınla.' : ($edit['status'] === 'published' ? 'Defter yayında. Kullanıcılar kart toplamaya devam edebilir.' : 'Koleksiyon korunur; yeni kart kazanımı kapalıdır.') ?></p></div>
        <span class="defter-status defter-status-<?= $e($edit['status']) ?>"><?= $e($statuses[$edit['status']]) ?></span>
    </div>
    <?php if ($edit['status'] !== 'archived'): ?>
    <form method="post" class="defter-publish-form">
        <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
        <input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="action" value="<?= $edit['status'] === 'draft' ? 'publish' : 'archive' ?>">
        <?php if ($edit['status'] === 'published'): ?><label class="defter-checkbox"><input type="checkbox" name="confirm" required> Yeni kazanımların kapatılmasını onaylıyorum.</label><?php endif; ?>
        <button type="submit"<?= $edit['status'] === 'published' ? ' class="defter-button-secondary"' : '' ?>><?= $edit['status'] === 'draft' ? 'Defteri yayınla' : 'Defteri arşivle' ?></button>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>
</section>
<?php if ($edit): ?>
<section id="defter-assigned" class="defter-admin-panel" aria-labelledby="defter-assigned-title">
    <div class="defter-panel-heading">
        <div><p class="defter-admin-eyebrow">Koleksiyon içeriği</p><h2 id="defter-assigned-title">Atanmış kartlar <span class="defter-count"><?= count($assignments) ?></span></h2></div>
        <?php if ($edit['status'] !== 'archived'): ?><a class="defter-button defter-button-secondary" href="#card-picker">+ Kart ekle</a><?php endif; ?>
    </div>
    <p class="defter-admin-hint">Yayınlayan kartı otomatik kazanır. Diğer kullanıcılar, atama etkinleştikten sonra yeni değerlendirme ve puan paylaşmalıdır.</p>
    <?php if (!$assignments): ?><div class="defter-admin-empty"><strong>Bu defter henüz boş.</strong><p>Aşağıdaki kartlardan seçerek koleksiyonunu oluşturmaya başla.</p></div><?php endif; ?>
    <?php foreach ($assignments as $item): ?>
    <article class="defter-admin-item">
        <div class="defter-assignment-heading">
        <div><h3><?= $e($item['title'] ?? 'Silinmiş kart') ?></h3><p><?= $e($item['group_name']) ?></p></div>
        <form method="post" class="defter-position-form">
            <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="assignment_id" value="<?= (int)$item['id'] ?>">
            <label>Sıra <input type="number" name="position" value="<?= (int)$item['position'] ?>"></label>
            <button class="defter-button-secondary" name="action" value="position">Sırayı kaydet</button>
        </form>
        </div>
        <details class="defter-management-details"><summary>Kart yönetimi</summary>
        <form method="post" class="defter-admin-form defter-remove-form">
            <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="assignment_id" value="<?= (int)$item['id'] ?>">
            <label class="defter-checkbox"><input type="checkbox" name="confirm" required> Bu atamayı ve ona ait tüm kazanımları kaldır.</label>
            <button class="defter-button-danger" name="action" value="remove">Kartı defterden kaldır</button>
        </form>
        <details><summary>Kazanım yönetimi</summary>
            <form method="post" class="defter-admin-form">
                <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="assignment_id" value="<?= (int)$item['id'] ?>">
                <label>Kullanıcı numarası <input type="number" name="user_id" min="1" required></label>
                <label>Gerekçe <input name="reason" maxlength="500"></label>
                <button name="action" value="revoke">Kazanımı engelle</button>
                <button class="defter-button-secondary" name="action" value="restore">Engeli kaldır (koşullar yeniden kontrol edilir)</button>
            </form>
        </details>
        </details>
    </article>
    <?php endforeach; ?>
</section>
    <?php if ($edit['status'] !== 'archived'): ?>
    <section id="card-picker" class="defter-admin-panel" aria-labelledby="card-picker-title">
    <div class="defter-panel-heading">
        <div><p class="defter-admin-eyebrow">Kart kütüphanesi</p><h2 id="card-picker-title">Kart ekle</h2><p>Defterine uygun kartları keşfet ve tek tıkla ekle.</p></div>
        <span class="defter-status defter-status-neutral"><?= $e(community_card_types()[$edit['card_type']]) ?></span>
    </div>
    <form method="get" action="#card-picker" class="defter-picker-search">
        <input type="hidden" name="id" value="<?= $id ?>">
        <label for="card-search">Kart ara</label>
        <div><input id="card-search" name="q" value="<?= $e($term) ?>" maxlength="200" placeholder="Kart adına göre ara…"><button type="submit">Ara</button></div>
        <?php if ($term !== ''): ?><a href="?id=<?= $id ?>#card-picker">Aramayı temizle</a><?php endif; ?>
    </form>
    <p class="defter-admin-hint"><?= count($searchCards) ?> uygun kart gösteriliyor · En fazla 50 sonuç. Atanmış veya gizli topluluklardaki kartlar listelenmez.</p>
    <?php if (!$searchCards): ?><div class="defter-admin-empty"><?= $term !== '' ? 'Aramanızla eşleşen uygun kart bulunamadı.' : 'Eklenebilecek uygun kart yok.' ?></div><?php endif; ?>
    <div class="defter-grid defter-card-picker">
    <?php foreach ($searchCards as $item): ?>
    <article class="defter-tile">
        <div class="defter-card-artwork">
            <?php if ($item['image_mime']): ?>
                <img src="<?= $e(community_card_image_url((int)$item['id'])) ?>" alt="" loading="lazy" width="160" height="180">
            <?php else: ?><span><?= $e(community_card_types()[$edit['card_type']]) ?></span><?php endif; ?>
        </div>
        <h3><a href="<?= $e(community_cards_url($item['slug'], $item['title'])) ?>"><?= $e($item['title']) ?></a></h3>
        <p class="defter-card-community"><?= $e($item['group_name']) ?></p>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="card_id" value="<?= (int)$item['id'] ?>">
            <input type="hidden" name="q" value="<?= $e($term) ?>">
            <button type="submit" name="action" value="assign" aria-label="<?= $e($item['title'] . ' kartını deftere ekle') ?>"><span aria-hidden="true">+</span> Ekle</button>
        </form>
    </article>
    <?php endforeach; ?>
    </div>
    </section>
    <?php endif; ?>
<?php require __DIR__ . '/../templates/defter-reward-admin.php'; ?>
<details class="defter-admin-panel defter-inspector"<?= $inspectUser ? ' open' : '' ?>>
    <summary>Kullanıcı koleksiyonunu incele</summary>
    <p class="defter-admin-hint">Bir kullanıcının bu defterdeki kartlarını ve kazanım koşullarını kontrol et.</p>
    <form method="get" class="defter-admin-form">
        <input type="hidden" name="id" value="<?= $id ?>">
        <label for="inspect-user">Kullanıcı adı</label>
        <input id="inspect-user" name="user" placeholder="Kullanıcı adı gir" value="<?= $e($_GET['user'] ?? '') ?>" required>
        <button>Göster</button>
    </form>
    <?php if ($inspectUser): ?>
        <p>@<?= $e($inspectUser['username']) ?> · Kullanıcı numarası: <?= (int)$inspectUser['id'] ?></p>
        <?php foreach ($inspectCards as $inspectCard): ?><p><?= $e($inspectCard['title']) ?> · <?= $e(defter_card_status($inspectCard, true)) ?></p><?php endforeach; ?>
    <?php endif; ?>
</details>
<?php endif; ?>
<details class="defter-admin-panel defter-audit">
<summary>Son yönetim işlemleri</summary>
<p class="defter-admin-hint">Son 30 işlem gösterilir.</p>
<div class="defter-audit-scroll" role="region" aria-label="Yönetim işlem geçmişi" tabindex="0">
<table><thead><tr><th scope="col">Tarih</th><th scope="col">Yönetici</th><th scope="col">İşlem</th><th scope="col">Kayıt</th></tr></thead><tbody>
<?php foreach ($pdo->query('SELECT admin_id, action, target, created_at FROM defter_audit_logs ORDER BY id DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC) as $entry): ?>
    <tr><td><?= $e($entry['created_at']) ?></td><td>#<?= (int)$entry['admin_id'] ?></td><td><?= $e($entry['action']) ?></td><td><?= $e($entry['target']) ?></td></tr>
<?php endforeach; ?>
</tbody></table>
</div>
</details>
</div>
</div>
</main>
<?php require __DIR__ . '/_footer.php'; ?>
