<?php
$extra_stylesheets = ['community-cards.css', 'defters.css'];
require_once __DIR__ . '/includes/header.php';
header('Cache-Control: private, no-store');
if (!defters_enabled($pdo)) {
    http_response_code(404);
    exit('Defterler kullanılamıyor.');
}

$viewer = (int)get_current_user_id();
$username = trim((string)($_GET['username'] ?? ''));
$profileUser = $username !== '' ? get_user_by_username($username) : ($viewer ? get_user($viewer) : null);
if ($username !== '' && (!$profileUser || !empty($profileUser['deleted_at'])
    || ((int)$profileUser['id'] !== $viewer && isset($profileUser['is_active']) && !$profileUser['is_active']))) {
    http_response_code(404);
    exit('Kullanıcı bulunamadı.');
}
$ownerId = (int)($profileUser['id'] ?? 0);
$own = $viewer > 0 && $viewer === $ownerId;
$defterId = (int)($_GET['id'] ?? 0);
$preview = is_admin() && isset($_GET['preview']);
$defter = $defterId ? defter_get($pdo, $defterId, $preview) : null;
if ($defterId && !$defter) {
    http_response_code(404);
    exit('Defter bulunamadı.');
}
$reward = $defter ? defter_reward_config($pdo, $defterId) : null;
$completion = null;
$rewardError = '';
if ($own && $defter && !$preview) {
    try {
        $completion = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
            ? defter_reward_claim($pdo, $defterId, $viewer)
            : defter_reward_completion($pdo, $defterId, $viewer);
    } catch (Throwable $ex) {
        error_log('Defter reward claim: ' . get_class($ex) . ' ' . $ex->getCode() . ';defter:' . $defterId);
        $rewardError = 'Hediye durumu kontrol edilemedi. Lütfen sayfayı yenileyip tekrar deneyin.';
    }
}
$cards = defter_user_cards($pdo, $ownerId, $defterId ?: null, null, $preview);
$totals = [];
foreach ($cards as $item) {
    $id = (int)$item['defter_id'];
    $totals[$id]['total'] = ($totals[$id]['total'] ?? 0) + 1;
    $totals[$id]['collected'] = ($totals[$id]['collected'] ?? 0) + (int)$item['collected'];
}
$e = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$listUrl = defters_url($profileUser['username'] ?? '');
?>
<div class="main-container single-column defters-layout">
<main class="content-area defters-page">
    <header>
        <?php if ($defter): ?><a href="<?= $e($listUrl) ?>">← Defterler</a>
        <?php elseif ($profileUser): ?><a href="<?= $e(profile_url($profileUser['username'])) ?>">← @<?= $e($profileUser['username']) ?></a><?php endif; ?>
        <h1><?= $e($defter['title'] ?? ($own ? 'Defterlerim' : ($profileUser ? '@' . $profileUser['username'] . ' · Defterler' : 'Defterler'))) ?></h1>
        <?php if ($profileUser && $defter): ?><p>@<?= $e($profileUser['username']) ?> kullanıcısının koleksiyonu</p><?php endif; ?>
        <?php if ($defter): ?>
            <p><?= nl2br($e($defter['description'])) ?></p>
            <p><?= $e(community_card_types()[$defter['card_type']]) ?> · <?= (int)($totals[$defterId]['collected'] ?? 0) ?> / <?= (int)($totals[$defterId]['total'] ?? 0) ?> kart</p>
            <?php if ($defter['status'] === 'archived'): ?><p role="status">Arşivlenmiş defter · Yeni kart kazanımı kapalı.</p><?php endif; ?>
            <?php if ($defter['status'] === 'draft'): ?><p role="status">Taslak önizlemesi · Henüz kart kazanılamaz.</p><?php endif; ?>
        <?php else: ?>
            <p>Defterleri keşfet. Kartı yayınlayan otomatik kazanır; diğer kullanıcılar yeni bir değerlendirme ve puan paylaşarak toplar.</p>
        <?php endif; ?>
        <?php if (!$viewer): ?><p><a href="<?= $e(BASE_PATH . '/giris') ?>">Giriş yap ve toplamaya başla</a></p>
        <?php elseif (!$own): ?><p><a href="<?= $e(defters_url(get_user($viewer)['username'], $defterId ?: null)) ?>">Benim defterlerim</a></p><?php endif; ?>
    </header>
    <?php if ($defter): require __DIR__ . '/templates/defter-reward.php'; endif; ?>
    <?php if (!$defter):
        $defters = $pdo->query("SELECT * FROM defters WHERE status <> 'draft' ORDER BY status = 'archived', title, id")->fetchAll(PDO::FETCH_ASSOC);
        if (!$defters): ?><p>Henüz yayınlanmış defter yok.</p><?php endif; ?>
        <div class="defter-grid">
        <?php foreach ($defters as $item):
            $counts = $totals[(int)$item['id']] ?? ['total' => 0, 'collected' => 0]; ?>
            <article class="defter-tile">
                <h2><a href="<?= $e(defters_url($profileUser['username'] ?? '', (int)$item['id'])) ?>"><?= $e($item['title']) ?></a></h2>
                <p><?= $e(community_card_types()[$item['card_type']]) ?></p>
                <p><?= $counts['collected'] ?> / <?= $counts['total'] ?> kart<?= $counts['total'] > 0 && $counts['collected'] === $counts['total'] ? ' · Tamamlandı' : '' ?></p>
                <progress value="<?= $counts['collected'] ?>" max="<?= max(1, $counts['total']) ?>" aria-label="<?= $e($item['title'] . ' koleksiyon ilerlemesi') ?>"></progress>
                <?php if ($item['status'] === 'archived'): ?><p>Arşivlenmiş</p><?php endif; ?>
            </article>
        <?php endforeach; ?>
        </div>
    <?php else: ?>
        <?php if (!$cards): ?><p>Gösterilecek kart yok.</p><?php endif; ?>
        <div class="community-card-search-grid defter-card-grid" aria-label="Defter kartları">
        <?php foreach ($cards as $item):
            $gridCard = $item;
            $gridCard['id'] = $item['card_id'];
            $gridCard['url'] = defter_card_url($item, $profileUser['username'] ?? '');
            $gridCard['collection_status'] = defter_card_status($item, $own);
            require __DIR__ . '/templates/community-card-search-item.php';
        endforeach;
        unset($gridCard); ?>
        </div>
        <?php if ($own): ?><p>Kartı kazanmak için deftere eklenmesinden sonra yeni bir değerlendirme ve puan paylaş. Değerlendirme veya puan kaldırılırsa kart da koleksiyonundan çıkarılır.</p><?php endif; ?>
    <?php endif; ?>
</main>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
