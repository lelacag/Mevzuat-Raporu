<?php

function community_cards_enabled(): bool {
    return getenv('COMMUNITY_CARDS_ENABLED') === '1';
}

function community_card_slug(string $title): string {
    if (function_exists('generate_slug')) {
        return generate_slug($title);
    }
    $transliterated = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', trim($title));
    if ($transliterated === false) {
        throw new UnexpectedValueException('Kart başlığı URL biçimine dönüştürülemedi.');
    }
    $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($transliterated));
    return trim(substr($slug, 0, 200), '-') ?: 'item';
}

function community_cards_url(?string $groupSlug = null, ?string $cardTitle = null): string {
    $url = BASE_PATH . '/topluluk-kartlari';
    if ($groupSlug !== null && $groupSlug !== '') {
        $slug = preg_replace('/[^a-z0-9_-]+/i', '-', trim(strtolower($groupSlug)));
        $url .= '/' . rawurlencode(trim($slug, '-'));
    }
    if ($cardTitle !== null) {
        $url .= '/' . rawurlencode(community_card_slug($cardTitle));
    }
    return $url;
}

function community_card_image_url(int $cardId): string {
    return BASE_PATH . '/topluluk-kartlari/gorsel/' . $cardId;
}

function community_card_tag(string $title, int $id): string {
    $title = strtr($title, [
        'Ç' => 'c', 'ç' => 'c', 'Ğ' => 'g', 'ğ' => 'g', 'İ' => 'i', 'ı' => 'i',
        'Ö' => 'o', 'ö' => 'o', 'Ş' => 's', 'ş' => 's', 'Ü' => 'u', 'ü' => 'u',
    ]);
    $tag = trim(preg_replace('/[^\p{L}\p{N}]+/u', '_', mb_strtolower($title, 'UTF-8')), '_');
    return $tag === '' ? 'kart_' . $id : rtrim(mb_substr($tag, 0, 100, 'UTF-8'), '_');
}

function community_card_tag_url(array $card): string {
    return BASE_PATH . '/ara?tag=' . rawurlencode(community_card_tag($card['title'], (int)$card['id']));
}

function community_card_tag_activity(PDO $pdo, ?int $groupId = null, ?string $since = null): array {
    if (!community_cards_enabled()) return [];
    $visibility = $groupId === null ? 'g.is_private = 0' : 'g.id = ?';
    $params = $groupId === null ? [] : [$groupId];
    $postDate = $since === null ? '' : ' AND gp.created_at >= ?';
    $ratingDate = $since === null ? '' : ' AND r.updated_at >= ?';
    if ($since !== null) $params[] = $since;
    $stmt = $pdo->prepare("SELECT c.id AS card_id, c.title, gp.content, gp.created_at,
            (SELECT COUNT(*) FROM group_post_likes l WHERE l.post_id = gp.id) AS likes_count,
            (SELECT COUNT(*) FROM group_post_comments cm WHERE cm.post_id = gp.id) AS comments_count
        FROM community_card_posts cp
        JOIN community_cards c ON c.id = cp.card_id
        JOIN groups_table g ON g.id = c.group_id
        JOIN group_posts gp ON gp.id = cp.post_id AND gp.group_id = c.group_id
        JOIN users u ON u.id = gp.user_id
        WHERE $visibility AND c.moderation_status <> 'rejected' AND gp.deleted_at IS NULL AND u.deleted_at IS NULL
            AND (gp.scheduled_at IS NULL OR gp.scheduled_at <= UTC_TIMESTAMP()) $postDate");
    $stmt->execute($params);
    $activity = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $tag = community_card_tag($row['title'], (int)$row['card_id']);
        if (in_array($tag, extract_hashtags_from_text($row['content']), true)) continue;
        $row['content'] = '#' . $tag;
        $activity[] = $row;
    }
    $stmt = $pdo->prepare("SELECT c.id AS card_id, c.title, r.updated_at AS created_at
        FROM community_card_ratings r
        JOIN community_cards c ON c.id = r.card_id
        JOIN groups_table g ON g.id = c.group_id
        JOIN users u ON u.id = r.user_id
        WHERE $visibility AND c.moderation_status <> 'rejected' AND u.deleted_at IS NULL $ratingDate");
    $stmt->execute($params);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $row['content'] = '#' . community_card_tag($row['title'], (int)$row['card_id']);
        $row['likes_count'] = 0;
        $row['comments_count'] = 0;
        $activity[] = $row;
    }
    return $activity;
}

function community_card_search(PDO $pdo, string $term, ?int $viewer, bool $admin, bool $tagOnly = false): array {
    if (!community_cards_enabled() || trim($term) === '') return [];
    $needle = mb_strtolower(ltrim(trim($term), '#'), 'UTF-8');
    if ($needle === '') return [];
    $access = $admin ? '1 = 1' : 'g.is_private = 0 OR EXISTS (SELECT 1 FROM group_members m WHERE m.group_id = g.id AND m.user_id = ?)';
    $stmt = $pdo->prepare("SELECT c.id, c.title, c.card_type, c.image_mime, g.slug, g.name AS group_name
        FROM community_cards c JOIN groups_table g ON g.id = c.group_id
        WHERE ($access) AND c.moderation_status <> 'rejected' ORDER BY c.title, c.id");
    $stmt->execute($admin ? [] : [$viewer ?: 0]);
    $tag = community_card_tag($needle, 0);
    $matches = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $card) {
        $card['tag'] = community_card_tag($card['title'], (int)$card['id']);
        if ($card['tag'] === $tag || (!$tagOnly && mb_stripos($card['title'], $needle, 0, 'UTF-8') !== false)) {
            $matches[] = $card;
        }
    }
    return $matches;
}

function community_card_search_posts(PDO $pdo, array $cardIds, ?int $viewer, int $limit, int $offset, bool $admin = false): array {
    if (!$cardIds) return ['posts' => [], 'total' => 0];
    $placeholders = implode(',', array_fill(0, count($cardIds), '?'));
    $access = $admin ? '1 = 1' : '(g.is_private = 0 OR EXISTS (SELECT 1 FROM group_members m WHERE m.group_id = g.id AND m.user_id = ?))';
    $params = array_merge($cardIds, $admin ? [] : [$viewer ?: 0]);
    $from = "FROM community_card_posts cp
        JOIN community_cards c ON c.id = cp.card_id
        JOIN group_posts gp ON gp.id = cp.post_id AND gp.group_id = c.group_id
        JOIN groups_table g ON g.id = gp.group_id JOIN users u ON u.id = gp.user_id
        WHERE cp.card_id IN ($placeholders) AND c.moderation_status <> 'rejected' AND $access AND gp.deleted_at IS NULL AND u.deleted_at IS NULL
            AND (gp.scheduled_at IS NULL OR gp.scheduled_at <= UTC_TIMESTAMP())";
    $stmt = $pdo->prepare("SELECT COUNT(*) $from");
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT gp.*, u.username, g.slug, g.name AS group_name, g.is_private AS group_is_private,
            cp.is_review AS card_is_review, r.score AS card_review_score,
            (SELECT COUNT(*) FROM group_post_likes l WHERE l.post_id = gp.id) AS like_count,
            (SELECT COUNT(*) FROM group_post_likes l WHERE l.post_id = gp.id AND l.user_id = ?) AS user_has_liked,
            (SELECT COUNT(*) FROM group_post_comments cm WHERE cm.post_id = gp.id) AS comment_count,
            EXISTS (SELECT 1 FROM group_post_edits e WHERE e.post_id = gp.id) AS has_edits
        FROM community_card_posts cp
        JOIN community_cards c ON c.id = cp.card_id
        JOIN group_posts gp ON gp.id = cp.post_id AND gp.group_id = c.group_id
        JOIN groups_table g ON g.id = gp.group_id JOIN users u ON u.id = gp.user_id
        LEFT JOIN community_card_ratings r ON r.card_id = cp.card_id AND r.user_id = gp.user_id
        WHERE cp.card_id IN ($placeholders) AND c.moderation_status <> 'rejected' AND $access AND gp.deleted_at IS NULL AND u.deleted_at IS NULL
            AND (gp.scheduled_at IS NULL OR gp.scheduled_at <= UTC_TIMESTAMP())
        ORDER BY gp.created_at DESC, gp.id DESC LIMIT ? OFFSET ?");
    $stmt->execute(array_merge([$viewer ?: 0], $params, [$limit, $offset]));
    return ['posts' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
}

function community_card_types(): array {
    return [
        'film' => 'Film/Dizi',
        'place' => 'Mekân',
        'car' => 'Otomobil',
        'product' => 'Ürün',
        'book' => 'Kitap',
        'athlete' => 'Sporcu',
    ];
}

function community_card_fields(string $type): array {
    return [
        'film' => ['kind' => 'Film veya dizi', 'year' => 'Yıl'],
        'place' => ['city' => 'Şehir', 'address' => 'Adres', 'latitude' => 'Enlem', 'longitude' => 'Boylam'],
        'car' => ['brand' => 'Marka', 'model' => 'Model', 'year' => 'Yıl'],
        'product' => ['brand' => 'Marka', 'model' => 'Model'],
        'book' => ['author' => 'Yazar', 'year' => 'Yayın yılı'],
        'athlete' => ['sport' => 'Spor dalı', 'team' => 'Takım'],
    ][$type] ?? [];
}

function community_card_validate(string $type, array $input): array {
    if (!isset(community_card_types()[$type])) {
        throw new InvalidArgumentException('Geçersiz kart türü.');
    }
    $title = trim((string)($input['title'] ?? ''));
    if ($title === '' || mb_strlen($title, 'UTF-8') > 200) {
        throw new InvalidArgumentException('Başlık 1–200 karakter olmalıdır.');
    }
    $details = [];
    foreach (community_card_fields($type) as $key => $label) {
        $value = trim((string)($input[$key] ?? ''));
        if (mb_strlen($value, 'UTF-8') > 200) {
            throw new InvalidArgumentException($label . ' en fazla 200 karakter olabilir.');
        }
        $details[$key] = $value;
    }
    $required = [
        'film' => ['kind', 'year'], 'place' => ['city'], 'car' => ['brand', 'model', 'year'],
        'product' => ['brand', 'model'], 'book' => ['author'], 'athlete' => ['sport'],
    ][$type];
    foreach ($required as $key) {
        if ($details[$key] === '') {
            throw new InvalidArgumentException(community_card_fields($type)[$key] . ' gereklidir.');
        }
    }
    if ($type === 'film' && !in_array($details['kind'], ['Film', 'Dizi'], true)) {
        throw new InvalidArgumentException('Film veya dizi seçin.');
    }
    if (isset($details['year']) && $details['year'] !== ''
        && (!preg_match('/^\d{4}$/D', $details['year']) || (int)$details['year'] < 1000)) {
        throw new InvalidArgumentException('Geçerli dört haneli yıl girin.');
    }
    if ($type === 'place') {
        $lat = $details['latitude'];
        $lon = $details['longitude'];
        if (($lat === '') !== ($lon === '') || ($lat !== '' && (!is_numeric($lat) || !is_numeric($lon)
            || (float)$lat < -90 || (float)$lat > 90 || (float)$lon < -180 || (float)$lon > 180))) {
            throw new InvalidArgumentException('Geçerli enlem ve boylam birlikte girilmelidir.');
        }
    }
    return [$title, $details];
}

function community_card_group(PDO $pdo, int $groupId, ?int $viewer, bool $admin): ?array {
    $stmt = $pdo->prepare('SELECT g.*, s.enabled AS cards_enabled, s.card_type AS cards_type,
        (SELECT COUNT(*) FROM group_members m WHERE m.group_id = g.id AND m.user_id = ?) AS card_member
        FROM groups_table g LEFT JOIN community_card_settings s ON s.group_id = g.id WHERE g.id = ?');
    $stmt->execute([$viewer ?: 0, $groupId]);
    $group = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$group || (!empty($group['is_private']) && !$admin && empty($group['card_member']))) {
        return null;
    }
    return $group;
}

function community_card_get(PDO $pdo, int $id, ?int $viewer, bool $admin): ?array {
    $stmt = $pdo->prepare('SELECT c.id, c.group_id, c.user_id, c.card_type, c.title, c.details, c.image_mime, c.created_at,
        c.moderation_status, c.moderation_reason, c.reviewed_by, c.reviewed_at, c.revision,
        g.name AS group_name, g.slug, g.is_private,
        (SELECT AVG(r.score) FROM community_card_ratings r JOIN users u ON u.id = r.user_id AND u.deleted_at IS NULL WHERE r.card_id = c.id) AS avg_score,
        (SELECT COUNT(*) FROM community_card_ratings r JOIN users u ON u.id = r.user_id AND u.deleted_at IS NULL WHERE r.card_id = c.id) AS rating_count
        FROM community_cards c JOIN groups_table g ON g.id = c.group_id WHERE c.id = ?');
    $stmt->execute([$id]);
    $card = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$card || ($card['moderation_status'] === 'rejected' && !$admin && (int)$card['user_id'] !== $viewer)
        || !community_card_group($pdo, (int)$card['group_id'], $viewer, $admin)) {
        return null;
    }
    $details = json_decode($card['details'], true);
    if (!is_array($details)) {
        throw new UnexpectedValueException('Kart bilgileri okunamadı.');
    }
    $card['details'] = $details;
    return $card;
}

function community_card_moderation_labels(): array {
    return ['pending' => 'İnceleme bekliyor', 'approved' => 'Onaylandı', 'rejected' => 'Reddedildi'];
}

function community_card_moderate(PDO $pdo, int $id, int $actorId, int $revision, string $action, array $input, bool $admin, ?array $photo = null): void {
    if (!in_array($action, $admin ? ['approve', 'reject', 'save'] : ['resubmit'], true)) {
        throw new InvalidArgumentException('Bu kart işlemi için yetkiniz yok.');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id, group_id, user_id, card_type, title, details, image_mime,
            moderation_status, moderation_reason, reviewed_by, reviewed_at, revision
            FROM community_cards WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $before = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$before) throw new InvalidArgumentException('Kart bulunamadı.');
        if (!$admin && ((int)$before['user_id'] !== $actorId || $before['moderation_status'] !== 'rejected')) {
            throw new InvalidArgumentException('Yalnızca size ait reddedilmiş bir kartı yeniden gönderebilirsiniz.');
        }
        if ((int)$before['revision'] !== $revision) {
            throw new InvalidArgumentException('Kart başka bir işlemle değiştirildi. Sayfayı yenileyip tekrar deneyin.');
        }
        $after = $before;
        $imageUpdated = false;
        if (in_array($action, ['save', 'resubmit'], true)) {
            [$after['title'], $details] = community_card_validate($before['card_type'], $input);
            if ($photo !== null && !empty($input['remove_photo'])) {
                throw new InvalidArgumentException('Yeni fotoğraf yükleme veya mevcut fotoğrafı kaldırma işlemlerinden birini seçin.');
            }
            if ($action === 'resubmit' && $after['title'] === $before['title']
                && $details === json_decode($before['details'], true, 512, JSON_THROW_ON_ERROR)
                && (empty($input['remove_photo']) || empty($before['image_mime'])) && $photo === null) {
                throw new InvalidArgumentException('Yeniden göndermeden önce kart bilgilerini veya fotoğrafını düzeltin.');
            }
            $after['details'] = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $imageUpdated = $photo !== null || !empty($input['remove_photo']);
            if ($imageUpdated) $after['image_mime'] = $photo['mime'] ?? null;
        }
        if ($action === 'reject') {
            $reason = trim((string)($input['reason'] ?? ''));
            if ($reason === '' || mb_strlen($reason, 'UTF-8') > 500) {
                throw new InvalidArgumentException('Ret gerekçesi 1–500 karakter olmalıdır.');
            }
            $after['moderation_status'] = 'rejected';
            $after['moderation_reason'] = $reason;
        } elseif ($action === 'approve' || $action === 'resubmit') {
            $after['moderation_status'] = $action === 'approve' ? 'approved' : 'pending';
            $after['moderation_reason'] = '';
        }
        if ($action !== 'save') {
            $after['reviewed_by'] = $action === 'resubmit' ? null : $actorId;
            $after['reviewed_at'] = $action === 'resubmit' ? null : gmdate('Y-m-d H:i:s');
        }
        $after['revision'] = (int)$before['revision'] + 1;
        $stmt = $pdo->prepare('UPDATE community_cards SET title = ?, details = ?, image_mime = ?,
            image_data = CASE WHEN ? = 1 THEN ? ELSE image_data END,
            moderation_status = ?, moderation_reason = ?, reviewed_by = ?, reviewed_at = ?, revision = ? WHERE id = ?');
        $stmt->execute([$after['title'], $after['details'], $after['image_mime'],
            $imageUpdated ? 1 : 0, $photo['data'] ?? null,
            $after['moderation_status'], $after['moderation_reason'], $after['reviewed_by'], $after['reviewed_at'],
            $after['revision'], $id]);
        $pdo->prepare('INSERT INTO community_card_audit_logs (card_id, actor_id, action, before_data, after_data) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $actorId, $action, json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                json_encode(array_merge($after, ['image_updated' => $imageUpdated]), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function community_card_review_queue(PDO $pdo, string $status, string $term, int $page): array {
    if (!in_array($status, array_merge(['all'], array_keys(community_card_moderation_labels())), true) || $page < 1) {
        throw new InvalidArgumentException('Geçerli bir inceleme filtresi ve sayfa seçin.');
    }
    $where = $status === 'all' ? '1 = 1' : 'c.moderation_status = ?';
    $params = $status === 'all' ? [] : [$status];
    if ($term !== '') {
        $where .= ' AND (c.title LIKE ? OR u.username LIKE ? OR g.name LIKE ?)';
        $needle = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
        array_push($params, $needle, $needle, $needle);
    }
    $from = "FROM community_cards c JOIN groups_table g ON g.id = c.group_id
        JOIN users u ON u.id = c.user_id WHERE $where";
    $stmt = $pdo->prepare("SELECT COUNT(*) $from");
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT c.id, c.title, c.card_type, c.image_mime, c.moderation_status, c.created_at, c.revision,
        u.username, g.name AS group_name, g.slug $from ORDER BY c.id DESC LIMIT 24 OFFSET ?");
    $stmt->execute(array_merge($params, [($page - 1) * 24]));
    return ['cards' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
}

function community_card_set_rating(PDO $pdo, int $cardId, int $userId, int $score): void {
    if ($score < 0 || $score > 10 || $score % 2 !== 0) {
        throw new InvalidArgumentException('Geçerli bir puan seçin.');
    }
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        $active = $pdo->prepare("SELECT id FROM community_cards WHERE id = ? AND moderation_status <> 'rejected' FOR UPDATE");
        $active->execute([$cardId]);
        if (!$active->fetchColumn()) throw new InvalidArgumentException('Bu kart puanlanamıyor.');
        $stmt = $pdo->prepare('INSERT INTO community_card_ratings (card_id, user_id, score) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE score = VALUES(score)');
        $stmt->execute([$cardId, $userId, $score]);
        defter_record_rating($pdo, $cardId, $userId);
        if ($ownsTransaction) $pdo->commit();
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function community_card_remove_rating(PDO $pdo, int $cardId, int $userId): void {
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM community_card_ratings WHERE card_id = ? AND user_id = ?')->execute([$cardId, $userId]);
        defter_forget_rating($pdo, $cardId, $userId);
        if ($ownsTransaction) $pdo->commit();
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function community_card_rating_icons(float $score): string {
    $filled = max(0, min(5, (int)round($score)));
    $icon = htmlspecialchars(BASE_PATH . '/assets/icons/community-cards.svg?v=' . filemtime(__DIR__ . '/../assets/icons/community-cards.svg'), ENT_QUOTES, 'UTF-8');
    $html = '<span class="community-rating-icons" aria-hidden="true">';
    for ($i = 1; $i <= 5; $i++) {
        $html .= '<svg width="16" height="16" focusable="false" opacity="' . ($i <= $filled ? '1' : '0.3') . '"><use href="' . $icon . '#gavel"></use></svg>';
    }
    return $html . '</span>';
}

function community_cards_schema_installed(PDO $pdo): bool {
    $stmt = $pdo->query("SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = 'community_cards'");
    return (int)$stmt->fetchColumn() === 1;
}

function community_cards_delete_group(PDO $pdo, int $groupId): void {
    if (!community_cards_schema_installed($pdo)) return;
    $stmt = $pdo->prepare('DELETE FROM community_card_posts WHERE card_id IN (SELECT id FROM community_cards WHERE group_id = ?)');
    $stmt->execute([$groupId]);
    $stmt = $pdo->prepare('DELETE FROM community_card_ratings WHERE card_id IN (SELECT id FROM community_cards WHERE group_id = ?)');
    $stmt->execute([$groupId]);
    $stmt = $pdo->prepare('DELETE FROM community_cards WHERE group_id = ?');
    $stmt->execute([$groupId]);
    $stmt = $pdo->prepare('DELETE FROM community_card_settings WHERE group_id = ?');
    $stmt->execute([$groupId]);
}

function community_cards_delete_post(PDO $pdo, int $postId): void {
    if (!community_cards_schema_installed($pdo)) return;
    $stmt = $pdo->prepare('DELETE FROM community_card_posts WHERE post_id = ?');
    $stmt->execute([$postId]);
}

function community_card_prepare_photo(array $file): ?array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    require_once __DIR__ . '/image_upload_security.php';
    $path = (string)($file['tmp_name'] ?? '');
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($path)
        || (int)($file['size'] ?? 0) <= 0 || (int)$file['size'] > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('En fazla 2 MB büyüklüğünde bir fotoğraf seçin.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    $dimensions = @getimagesize($path);
    if (!in_array($mime, ['image/jpeg', 'image/png'], true) || !_article_magic_ok($path)
        || !$dimensions || $dimensions[0] > 10000 || $dimensions[1] > 10000
        || $dimensions[0] * $dimensions[1] > 25000000) {
        throw new InvalidArgumentException('Geçerli bir JPEG veya PNG fotoğraf seçin.');
    }
    if (!function_exists('exec') || (!function_exists('proc_open')
        && !is_executable('/usr/bin/timeout') && !is_executable('/bin/timeout'))) {
        throw new RuntimeException('Güvenlik taraması kullanılamıyor.');
    }
    for ($pass = 0; $pass < 2; $pass++) {
        if ($pass === 1 && !_article_reencode($path, $mime)) {
            throw new RuntimeException('Fotoğraf işlenemedi.');
        }
        $scan = _article_clamav_scan($path);
        if (!empty($scan['infected'])) {
            throw new InvalidArgumentException('Fotoğraf zararlı yazılım içerdiği için reddedildi.');
        }
        if (empty($scan['scanned']) || !empty($scan['timed_out'])) {
            error_log('Community card photo scan failed: ' . ($scan['engine'] ?? '') . ' rc=' . ($scan['rc'] ?? -1));
            throw new RuntimeException('Güvenlik taraması tamamlanamadı. Lütfen tekrar deneyin.');
        }
    }
    $data = file_get_contents($path);
    if ($data === false || strlen($data) === 0 || strlen($data) > 2 * 1024 * 1024) {
        throw new RuntimeException('Fotoğraf kaydedilemedi.');
    }
    return ['mime' => $mime, 'data' => $data];
}
