<?php
$extra_stylesheets = ['post-card.css', 'community-cards.css'];
require_once __DIR__ . '/includes/header.php';

if (!community_cards_enabled()) {
    http_response_code(404);
    exit('Kartlar kullanılamıyor.');
}

$viewer = get_current_user_id();
$admin = is_admin();
$cardId = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$cardSlug = (string)($_GET['card_slug'] ?? '');
if ($cardSlug !== '' && ctype_digit($cardSlug)) {
    $cardId = (int)$cardSlug;
}
$groupId = (int)($_GET['group_id'] ?? $_POST['group_id'] ?? 0);
$groupSlug = (string)($_GET['group_slug'] ?? '');
if ($groupSlug !== '') {
    $stmt = $pdo->prepare('SELECT id FROM groups_table WHERE slug = ?');
    $stmt->execute([$groupSlug]);
    $groupId = (int)$stmt->fetchColumn();
    if (!$groupId) {
        http_response_code(404);
        exit('Topluluk bulunamadı.');
    }
}
if ($groupId && $cardSlug !== '' && !ctype_digit($cardSlug)) {
    $cardId = 0;
    $stmt = $pdo->prepare('SELECT id, title FROM community_cards WHERE group_id = ? ORDER BY id');
    $stmt->execute([$groupId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
        if (community_card_slug($candidate['title']) === strtolower($cardSlug)) {
            $cardId = (int)$candidate['id'];
            break;
        }
    }
    if (!$cardId) {
        http_response_code(404);
        exit('Kart bulunamadı.');
    }
}
$error = '';
$notice = '';
$action = (string)($_POST['action'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    if (!$viewer) {
        http_response_code(403);
        exit('Giriş yapmalısınız.');
    }
    if (isset($_POST['select_card'])) {
        $_SESSION['community_card_draft'] = (string)($_POST['content'] ?? '');
    }
}

$card = $cardId ? community_card_get($pdo, $cardId, $viewer, $admin) : null;
if ($cardId && !$card) {
    http_response_code(404);
    exit('Kart bulunamadı.');
}
if ($card) {
    $groupId = (int)$card['group_id'];
}
$group = $groupId ? community_card_group($pdo, $groupId, $viewer, $admin) : null;
if ($groupId && !$group) {
    http_response_code(404);
    exit('Topluluk bulunamadı.');
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !$card && !$group
    && $cardId === 0 && $groupId === 0
    && parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) === rtrim(BASE_PATH, '/') . '/community_cards.php') {
    header('Location: ' . community_cards_url(), true, 301);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $group && (
    $groupSlug === '' || $groupSlug !== trim(preg_replace('/[^a-z0-9_-]+/i', '-', strtolower($group['slug'])), '-')
    || ($card && $cardSlug !== community_card_slug($card['title']))
)) {
    $canonicalUrl = community_cards_url($group['slug'], $card ? $card['title'] : null);
    if (!$card && isset($_GET['q'])) {
        $canonicalUrl .= '?' . http_build_query(['q' => (string)$_GET['q']]);
    }
    header('Location: ' . $canonicalUrl, true, 301);
    exit;
}

$cardPostContent = (string)($_SESSION['community_card_draft'] ?? '');
$cardPostReview = false;
$cardPostPreview = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['insert_type']) || isset($_POST['preview']))) {
    if (!$card || $card['moderation_status'] === 'rejected' || !$viewer || empty($group['card_member']) || empty($group['cards_enabled'])) {
        http_response_code(403);
        exit('Bu işlem için kartları etkin bir topluluğun üyesi olmalısınız.');
    }
    $cardPostContent = (string)($_POST['content'] ?? '');
    $cardPostReview = isset($_POST['card_review']);
    if (isset($_POST['insert_type'])) {
        $insertType = (string)$_POST['insert_type'];
        if (!in_array($insertType, ['link', 'spoiler', 'kod'], true)) {
            http_response_code(400);
            exit('Geçersiz içerik türü.');
        }
        $cardPostContent = insert_type_into_text($cardPostContent, $insertType, $_POST);
    } elseif (trim($cardPostContent) === '') {
        $error = 'Önizlemek için içerik gerekli.';
    } else {
        $cardPostPreview = render_rich_text($cardPostContent);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['create_card', 'rate', 'remove_rating', 'resubmit'], true)) {
    if (!$group || empty($group['card_member']) || empty($group['cards_enabled'])) {
        http_response_code(403);
        exit('Bu işlem için kartları etkin bir topluluğun üyesi olmalısınız.');
    }
    try {
        if ($action === 'create_card') {
            if (empty($group['cards_enabled']) || is_user_creation_restricted($viewer)) {
                throw new InvalidArgumentException('Bu toplulukta kart oluşturamazsınız.');
            }
            $type = (string)$group['cards_type'];
            [$title, $details] = community_card_validate($type, $_POST);
            $photo = community_card_prepare_photo($_FILES['photo'] ?? []);
            $stmt = $pdo->prepare('INSERT INTO community_cards (group_id, user_id, card_type, title, details, image_mime, image_data) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$groupId, $viewer, $type, $title, json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $photo['mime'] ?? null, $photo['data'] ?? null]);
            $cardId = (int)$pdo->lastInsertId();
        } elseif (!$card) {
            throw new InvalidArgumentException('Kart bulunamadı.');
        } elseif ($action === 'resubmit') {
            if (is_user_creation_restricted($viewer)) throw new InvalidArgumentException('Şu anda kart gönderemezsiniz.');
            $photo = community_card_prepare_photo($_FILES['photo'] ?? []);
            community_card_moderate($pdo, $cardId, (int)$viewer, (int)($_POST['revision'] ?? 0), 'resubmit', $_POST, false, $photo);
        } elseif ($card['moderation_status'] === 'rejected' && $action !== 'remove_rating') {
            throw new InvalidArgumentException('Reddedilen kart puanlanamaz.');
        } elseif ($action === 'rate') {
            $rawScore = (string)($_POST['score'] ?? '');
            if (!ctype_digit($rawScore)) {
                throw new InvalidArgumentException('Geçerli bir puan seçin.');
            }
            community_card_set_rating($pdo, $cardId, (int)$viewer, (int)$rawScore);
        } else {
            community_card_remove_rating($pdo, $cardId, (int)$viewer);
        }
        $_SESSION['flash'] = in_array($action, ['create_card', 'resubmit'], true)
            ? 'Kart yayınlandı ve yönetici incelemesine gönderildi.' : 'İşlem kaydedildi.';
        $redirectCardTitle = in_array($action, ['create_card', 'resubmit'], true) ? (string)$_POST['title'] : $card['title'];
        header('Location: ' . community_cards_url($group['slug'], $redirectCardTitle));
        exit;
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log('Community cards: ' . $e->getMessage());
        $error = 'İşlem tamamlanamadı. Lütfen tekrar deneyin.';
    }
}

require_once __DIR__ . '/modules/community_card_stream_links.php';
$streamRedirect = $card ? community_cards_url($group['slug'], $card['title']) : '';
require __DIR__ . '/includes/community-card-stream-actions.php';
$e = static function ($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); };
$streamLinks = [];
$streamError = false;
if ($card && $card['card_type'] === 'film') {
    try {
        $streamLinks = community_card_stream_links($pdo, $cardId);
    } catch (Throwable $ex) {
        error_log('[COMMUNITY_STREAM_LINKS] Read failed: ' . $ex->getMessage());
        $streamError = true;
    }
}
?>
<div class="main-container single-column community-cards-layout">
<main class="content-area community-cards">
    <header class="community-cards-header">
        <?php if ($group && !$card): ?><a class="community-cards-back" href="<?= $e(group_url($group['slug'])) ?>">← <?= $e($group['name']) ?> topluluğuna dön</a><?php endif; ?>
        <?php if ($card): ?><a class="community-cards-back" href="<?= $e(community_cards_url($group['slug'])) ?>">← <?= $e($group['name']) ?> kartlarına dön</a><?php endif; ?>
        <h1>Topluluk kartları</h1>
        <p><?php if (!$group): ?>Bir topluluk seçin. Kartlı gönderiler seçilen toplulukta paylaşılır.<?php elseif (!$card): ?><?= $e($group['name']) ?> topluluğunun kartlarını keşfedin.<?php else: ?><?= $e($group['name']) ?> topluluğu<?php endif; ?></p>
    </header>
    <?php if ($error !== ''): ?><div class="community-cards-alert community-cards-alert-error" role="alert"><?= $e($error) ?></div><?php endif; ?>
    <?php if (isset($_SESSION['flash'])): ?><div class="community-cards-alert" role="status"><?= $e($_SESSION['flash']) ?></div><?php unset($_SESSION['flash']); endif; ?>
    <?php require __DIR__ . '/templates/community-card-submissions.php'; ?>
    <?php if (!$group): ?>
        <section class="community-cards-panel">
        <h2>Topluluk seç</h2>
        <?php if ($viewer):
            $stmt = $pdo->prepare('SELECT g.id, g.name, g.slug FROM groups_table g JOIN group_members m ON m.group_id = g.id
                JOIN community_card_settings s ON s.group_id = g.id AND s.enabled = 1 WHERE m.user_id = ? ORDER BY g.name');
            $stmt->execute([$viewer]);
            $groups = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!$groups): ?><p class="community-cards-empty">Kartları etkin olan bir topluluğa üye değilsiniz.</p><?php endif;
            foreach ($groups as $row): ?>
                <a class="community-cards-list-item" href="<?= $e(community_cards_url($row['slug'])) ?>"><strong><?= $e($row['name']) ?></strong><span> Kartları görüntüle →</span></a>
            <?php endforeach; ?>
        <?php else: ?><p class="community-cards-empty">Kart seçmek için giriş yapın.</p><?php endif; ?>
        </section>
    <?php elseif (!$card): ?>
        <section class="community-cards-panel">
        <h2>Kartlar</h2>
        <form class="community-cards-search" method="GET" action="<?= $e(community_cards_url($group['slug'])) ?>">
            <label for="card-search">Kart ara</label>
            <div class="community-cards-search-controls">
                <input id="card-search" name="q" value="<?= $e($_GET['q'] ?? '') ?>" maxlength="200" placeholder="Kart adı">
                <button type="submit">Ara</button>
            </div>
        </form>
        <?php
        $term = trim((string)($_GET['q'] ?? ''));
        $cards = [];
        if ($term !== '') {
            $stmt = $pdo->prepare("SELECT id, title, card_type, image_mime FROM community_cards WHERE group_id = ? AND moderation_status <> 'rejected' AND title LIKE ? ORDER BY title LIMIT 100");
            $stmt->execute([$groupId, '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%']);
            $cards = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        if (!$cards): ?><p class="community-cards-empty"><?= $term === '' ? 'Kart bulmak için adını arayın.' : 'Aramanızla eşleşen kart bulunamadı.' ?></p><?php endif; ?>
        <?php if ($cards): ?>
            <div class="community-card-search-grid">
                <?php foreach ($cards as $gridCard):
                    $gridCard['slug'] = $group['slug'];
                    require __DIR__ . '/templates/community-card-search-item.php';
                endforeach; unset($gridCard); ?>
            </div>
        <?php endif; ?>
        </section>
        <?php if ($viewer && !empty($group['card_member']) && !empty($group['cards_enabled']) && !is_user_creation_restricted($viewer)):
            $type = (string)$group['cards_type']; ?>
            <section class="community-cards-panel">
            <h2>Yeni <?= $e(community_card_types()[$type] ?? '') ?> kartı</h2>
            <form class="community-cards-form" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                <input type="hidden" name="group_id" value="<?= $groupId ?>">
                <input type="hidden" name="action" value="create_card">
                <div class="community-cards-field"><label for="card-title">Başlık</label> <input id="card-title" name="title" maxlength="200" required value="<?= $e($_POST['title'] ?? '') ?>"></div>
                <?php foreach (community_card_fields($type) as $key => $label): ?>
                    <div class="community-cards-field"><label for="card-<?= $e($key) ?>"><?= $e($label) ?></label>
                    <?php if ($key === 'kind'): ?>
                        <select id="card-kind" name="kind"><option <?= ($_POST['kind'] ?? '') === 'Film' ? 'selected' : '' ?>>Film</option><option <?= ($_POST['kind'] ?? '') === 'Dizi' ? 'selected' : '' ?>>Dizi</option></select>
                    <?php else: ?>
                        <input id="card-<?= $e($key) ?>" name="<?= $e($key) ?>" maxlength="200" value="<?= $e($_POST[$key] ?? '') ?>">
                    <?php endif; ?></div>
                <?php endforeach; ?>
                <div class="community-cards-field"><label for="card-photo">Fotoğraf (isteğe bağlı; JPEG/PNG, en fazla 2 MB)</label>
                    <input type="file" id="card-photo" name="photo" accept="image/jpeg,image/png"></div>
                <button type="submit">Kart oluştur</button>
            </form>
            </section>
        <?php endif; ?>
    <?php else: ?>
        <article class="community-cards-panel community-cards-detail">
            <div class="community-cards-detail-heading">
                <h2><?= $e($card['title']) ?></h2>
                <?php if ($admin): ?><a class="community-cards-edit" href="<?= $e(BASE_PATH . '/admin/community_cards.php?id=' . $cardId) ?>"><svg width="14" height="14" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/community-cards.svg?v=<?= filemtime(__DIR__ . '/assets/icons/community-cards.svg') ?>#pencil"></use></svg>Düzenle</a><?php endif; ?>
            </div>
            <?php require __DIR__ . '/templates/community-card-moderation.php'; ?>
            <p><a href="<?= $e(community_card_tag_url($card)) ?>">#<?= $e(community_card_tag($card['title'], $cardId)) ?></a></p>
            <p><?= $e(community_card_types()[$card['card_type']] ?? $card['card_type']) ?></p>
            <?php if ($card['image_mime']): ?><img class="community-cards-image" src="<?= $e(community_card_image_url($cardId)) ?>" alt="" width="160"><?php endif; ?>
            <?php foreach (community_card_fields($card['card_type']) as $key => $label):
                $value = $card['details'][$key] ?? '';
                if ($value === '') continue; ?>
                <p><?= $e($label) ?>: <?= $e($value) ?></p>
            <?php endforeach; ?>
            <?php require __DIR__ . '/templates/community-card-stream-links.php'; ?>
            <?php if ($card['card_type'] === 'place'):
                $lat = $card['details']['latitude'] ?? '';
                $lon = $card['details']['longitude'] ?? '';
                $address = trim(($card['details']['address'] ?? '') . ' ' . ($card['details']['city'] ?? ''));
                $map = $lat !== '' && $lon !== '' ? 'https://www.openstreetmap.org/?mlat=' . rawurlencode($lat) . '&mlon=' . rawurlencode($lon) . '#map=16/' . rawurlencode($lat) . '/' . rawurlencode($lon) : 'https://www.openstreetmap.org/search?query=' . rawurlencode($address); ?>
                <p><a href="<?= $e($map) ?>">Haritada aç</a></p>
            <?php endif; ?>
            <?php require __DIR__ . '/templates/defter-card-status.php'; ?>
            <section class="community-cards-rating-block" aria-label="Puanlar">
                <p class="community-cards-rating-summary">Topluluk puanı:
                    <?php if ($card['rating_count']): ?>
                        <?= $e(number_format((float)$card['avg_score'] / 2, 1, ',', '.')) ?> / 5
                    <?php else: ?>Henüz puan yok<?php endif; ?> · <?= (int)$card['rating_count'] ?> değerlendirme
                </p>
            <?php if ($card['moderation_status'] !== 'rejected' && $viewer && !empty($group['card_member']) && !empty($group['cards_enabled'])):
                $stmt = $pdo->prepare('SELECT score FROM community_card_ratings WHERE card_id = ? AND user_id = ?');
                $stmt->execute([$cardId, $viewer]);
                $score = $stmt->fetchColumn(); ?>
            <form class="community-cards-form community-cards-rating-form" method="POST">
                <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                <input type="hidden" name="id" value="<?= $cardId ?>">
                <input type="hidden" name="action" value="rate">
                <p class="community-cards-rating-note"><?= $score !== false ? 'Senin puanın: ' . $e(number_format((int)$score / 2, 1, ',', '.')) . ' / 5' : 'Senin puanın: henüz yok' ?></p>
                <div class="community-cards-rating-options" role="group" aria-label="Puan ver" aria-describedby="card-rating-help">
                    <?php for ($gavels = 5; $gavels >= 1; $gavels--): ?>
                        <button type="submit" class="community-cards-rating-gavel<?= $score !== false && $gavels <= (int)round((int)$score / 2) ? ' is-selected' : '' ?>" name="score" value="<?= $gavels * 2 ?>" aria-label="<?= $gavels ?> çekiç puan ver"<?= $score !== false && (int)$score === $gavels * 2 ? ' aria-current="true"' : '' ?>><svg width="18" height="18" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/community-cards.svg?v=<?= filemtime(__DIR__ . '/assets/icons/community-cards.svg') ?>#gavel"></use></svg></button>
                    <?php endfor; ?>
                    <button type="submit" class="community-cards-rating-zero<?= $score !== false && (int)$score === 0 ? ' is-selected' : '' ?>" name="score" value="0" aria-label="0 çekiç puan ver"<?= $score !== false && (int)$score === 0 ? ' aria-current="true"' : '' ?>>0</button>
                </div>
                <?php if ($score !== false && (int)$score % 2 !== 0): ?>
                    <p class="community-cards-rating-note community-cards-rating-legacy">Önceki yarım puanın korunuyor. Yeni puanını 0–5 arasında seçebilirsin.</p>
                <?php endif; ?>
                <p id="card-rating-help" class="community-cards-rating-note community-cards-rating-legacy">Puan seçince kaydedilir.</p>
                <?php if ($score !== false): ?><button type="submit" name="action" value="remove_rating">Puanımı kaldır</button><?php endif; ?>
            </form>
            <?php endif; ?>
            </section>
        </article>
        <?php if ($card['moderation_status'] !== 'rejected' && $viewer && !empty($group['card_member']) && !empty($group['cards_enabled'])): ?>
            <section class="community-cards-panel">
            <h2>Kartlı gönderi paylaş</h2>
            <form class="post-form community-card-composer" id="composer-form" method="POST" action="<?= $e(group_url($group['slug'])) ?>">
                <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                <input type="hidden" name="action" value="create_post">
                <input type="hidden" name="community_card_id" value="<?= $cardId ?>">
                <label for="card-post">Gönderin (<?= $e($group['name']) ?> topluluğunda paylaşılır)</label>
                <textarea id="card-post" name="content" required placeholder="Grupta bir şeyler paylaş..."><?= $e($cardPostContent) ?></textarea>
                <label class="community-cards-check"><input type="checkbox" name="card_review" value="1" <?= $cardPostReview ? 'checked' : '' ?>> Değerlendirme olarak paylaş</label>
                <?php if ($cardPostPreview !== null): ?><div class="post-preview"><?= $cardPostPreview ?></div><?php endif; ?>
                <div class="post-toolbar">
                    <div class="post-toolbar-group">
                        <button type="submit" name="insert_type" value="link" formaction="<?= $e(community_cards_url($group['slug'], $card['title'])) ?>" formnovalidate class="btn-small composer-tool" title="Link" aria-label="Link"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#link"></use></svg></button>
                        <button type="submit" name="insert_type" value="spoiler" formaction="<?= $e(community_cards_url($group['slug'], $card['title'])) ?>" formnovalidate class="btn-small composer-tool" title="Ekstra" aria-label="Ekstra"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#extra"></use></svg></button>
                        <button type="submit" name="insert_type" value="kod" formaction="<?= $e(community_cards_url($group['slug'], $card['title'])) ?>" formnovalidate class="btn-small composer-tool" title="Kod" aria-label="Kod"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#code"></use></svg></button>
                    </div>
                    <div class="composer-primary-actions">
                        <button type="submit" name="preview" value="1" formaction="<?= $e(community_cards_url($group['slug'], $card['title'])) ?>" formnovalidate class="btn-small composer-tool" title="Önizleme" aria-label="Önizleme"><svg class="composer-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                        <button type="submit" class="btn-post green-action-button">Paylaş</button>
                    </div>
                </div>
            </form>
            </section>
        <?php endif; ?>
        <section class="community-cards-reviews">
        <h2>Değerlendirmeler ve gönderiler</h2>
        <?php
        $stmt = $pdo->prepare('SELECT gp.*, u.username, cp.is_review AS card_is_review, r.score AS card_review_score,
            EXISTS(SELECT 1 FROM group_post_edits WHERE post_id = gp.id) AS has_edits,
            (SELECT COUNT(*) FROM group_post_likes WHERE post_id = gp.id) AS like_count,
            (SELECT COUNT(*) FROM group_post_likes WHERE post_id = gp.id AND user_id = ?) AS user_has_liked,
            (SELECT COUNT(*) FROM group_post_comments WHERE post_id = gp.id) AS comment_count
            FROM community_card_posts cp
            JOIN group_posts gp ON gp.id = cp.post_id AND gp.group_id = ? JOIN users u ON u.id = gp.user_id
            LEFT JOIN community_card_ratings r ON r.card_id = cp.card_id AND r.user_id = gp.user_id
            WHERE cp.card_id = ? AND gp.deleted_at IS NULL AND u.deleted_at IS NULL AND (gp.scheduled_at IS NULL OR gp.scheduled_at <= UTC_TIMESTAMP())
            ORDER BY gp.created_at DESC LIMIT 50');
        $stmt->execute([$viewer ?: 0, $groupId, $cardId]);
        $posts = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$posts): ?><p class="community-cards-empty">Henüz gönderi paylaşılmamış.</p><?php endif;
        $hide_community_card_preview = true;
        foreach ($posts as $gp) {
            $gp['slug'] = $group['slug'];
            $gp['group_is_private'] = (int)($group['is_private'] ?? 0);
            $gp['test'] = null;
            require __DIR__ . '/templates/group-post-card.php';
        }
        unset($hide_community_card_preview, $gp); ?>
        </section>
    <?php endif; ?>
</main>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
