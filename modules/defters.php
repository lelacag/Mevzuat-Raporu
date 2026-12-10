<?php

function defters_enabled(PDO $pdo): bool {
    if (!community_cards_enabled()) return false;
    static $installed = [];
    $key = spl_object_id($pdo);
    if (!array_key_exists($key, $installed)) {
        try {
            $pdo->query('SELECT id FROM defters LIMIT 0');
            $installed[$key] = true;
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') throw $e;
            $installed[$key] = false;
        }
    }
    return $installed[$key];
}

function defters_url(string $username, ?int $defterId = null): string {
    $params = ['username' => $username];
    if ($defterId !== null) $params['id'] = $defterId;
    return BASE_PATH . '/defterler?' . http_build_query($params);
}

function defter_card_url(array $card, string $username): string {
    return community_cards_url($card['slug'], $card['title']) . '?' . http_build_query([
        'defter_id' => $card['defter_id'], 'defter_username' => $username,
    ]);
}

function defter_validate(array $input): array {
    $title = trim((string)($input['title'] ?? ''));
    $description = trim((string)($input['description'] ?? ''));
    $type = (string)($input['card_type'] ?? '');
    if ($title === '' || mb_strlen($title, 'UTF-8') > 200) {
        throw new InvalidArgumentException('Defter adı 1–200 karakter olmalıdır.');
    }
    if (mb_strlen($description, 'UTF-8') > 5000) {
        throw new InvalidArgumentException('Açıklama en fazla 5000 karakter olabilir.');
    }
    if (!isset(community_card_types()[$type])) {
        throw new InvalidArgumentException('Geçerli bir kart türü seçin.');
    }
    return [$title, $description, $type];
}

function defter_audit(PDO $pdo, int $adminId, string $action, string $target): void {
    $pdo->prepare('INSERT INTO defter_audit_logs (admin_id, action, target) VALUES (?, ?, ?)')
        ->execute([$adminId, $action, $target]);
}

function defter_get(PDO $pdo, int $id, bool $admin = false): ?array {
    $stmt = $pdo->prepare("SELECT * FROM defters WHERE id = ?" . ($admin ? '' : " AND status <> 'draft'"));
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function defter_lock(PDO $pdo, int $id): array {
    $stmt = $pdo->prepare('SELECT * FROM defters WHERE id = ? FOR UPDATE');
    $stmt->execute([$id]);
    $defter = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$defter) throw new InvalidArgumentException('Defter bulunamadı.');
    return $defter;
}

function defter_save(PDO $pdo, int $id, array $input, int $adminId): int {
    [$title, $description, $type] = defter_validate($input);
    $pdo->beginTransaction();
    try {
        if ($id) {
            $existing = defter_lock($pdo, $id);
            if ($existing['card_type'] !== $type) {
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM defter_cards WHERE defter_id = ?');
                $stmt->execute([$id]);
                if ($stmt->fetchColumn()) {
                    throw new InvalidArgumentException('Kart atanmış defterin türü değiştirilemez.');
                }
            }
            $pdo->prepare('UPDATE defters SET title = ?, description = ?, card_type = ? WHERE id = ?')
                ->execute([$title, $description, $type, $id]);
        } else {
            $pdo->prepare('INSERT INTO defters (title, description, card_type, created_by) VALUES (?, ?, ?, ?)')
                ->execute([$title, $description, $type, $adminId]);
            $id = (int)$pdo->lastInsertId();
        }
        defter_audit($pdo, $adminId, 'save', 'defter:' . $id);
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function defter_assign_card(PDO $pdo, int $defterId, int $cardId, int $position, int $adminId): void {
    $pdo->beginTransaction();
    try {
        $defter = defter_lock($pdo, $defterId);
        if ($defter['status'] === 'archived') {
            throw new InvalidArgumentException('Arşivlenmiş deftere kart eklenemez.');
        }
        $stmt = $pdo->prepare('SELECT c.card_type, g.is_private FROM community_cards c
            JOIN groups_table g ON g.id = c.group_id JOIN users u ON u.id = c.user_id AND u.deleted_at IS NULL
            WHERE c.id = ? AND c.moderation_status <> \'rejected\' FOR UPDATE');
        $stmt->execute([$cardId]);
        $card = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$card || $card['is_private'] || $card['card_type'] !== $defter['card_type']) {
            throw new InvalidArgumentException('Aynı türde, herkese açık bir topluluk kartı seçin.');
        }
        $stmt = $pdo->prepare('SELECT id FROM defter_cards WHERE defter_id = ? AND card_id = ?');
        $stmt->execute([$defterId, $cardId]);
        if ($stmt->fetchColumn()) throw new InvalidArgumentException('Bu kart zaten defterde.');
        $published = $defter['status'] === 'published';
        $cutoff = $published ? (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM group_posts')->fetchColumn() : 0;
        $stmt = $pdo->prepare('INSERT INTO defter_cards (defter_id, card_id, position, activated_at, review_after_id)
            VALUES (?, ?, ?, ' . ($published ? 'UTC_TIMESTAMP(6)' : 'NULL') . ', ?)');
        $stmt->execute([$defterId, $cardId, $position, $cutoff]);
        defter_audit($pdo, $adminId, 'assign', 'defter:' . $defterId . ';card:' . $cardId);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function defter_change_status(PDO $pdo, int $id, string $status, int $adminId): void {
    $pdo->beginTransaction();
    try {
        $defter = defter_lock($pdo, $id);
        if ($status === 'published' && $defter['status'] === 'draft') {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM defter_cards dc
                JOIN community_cards c ON c.id = dc.card_id JOIN groups_table g ON g.id = c.group_id
                JOIN users u ON u.id = c.user_id AND u.deleted_at IS NULL
                WHERE dc.defter_id = ? AND g.is_private = 0 AND c.moderation_status <> \'rejected\' AND c.card_type = ?');
            $stmt->execute([$id, $defter['card_type']]);
            if (!(int)$stmt->fetchColumn()) throw new InvalidArgumentException('Yayınlamadan önce geçerli bir kart ekleyin.');
            $cutoff = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM group_posts')->fetchColumn();
            $pdo->prepare('UPDATE defter_cards SET activated_at = UTC_TIMESTAMP(6), review_after_id = ? WHERE defter_id = ?')
                ->execute([$cutoff, $id]);
            $pdo->prepare("UPDATE defters SET status = 'published' WHERE id = ?")->execute([$id]);
        } elseif ($status === 'archived' && $defter['status'] === 'published') {
            $cutoff = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM group_posts')->fetchColumn();
            $pdo->prepare("UPDATE defters SET status = 'archived', archived_at = UTC_TIMESTAMP(6), archived_review_id = ? WHERE id = ?")->execute([$cutoff, $id]);
        } else {
            throw new InvalidArgumentException('Geçersiz durum değişikliği. Yayındaki defter yalnızca arşivlenebilir.');
        }
        defter_audit($pdo, $adminId, $status, 'defter:' . $id);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function defter_record_rating(PDO $pdo, int $cardId, int $userId): void {
    if (!defters_enabled($pdo)) return;
    // Lock assignments against publication/removal. Keep the first rating evidence until removal.
    $stmt = $pdo->prepare("SELECT dc.id FROM defter_cards dc JOIN defters d ON d.id = dc.defter_id
        JOIN community_cards c ON c.id = dc.card_id JOIN groups_table g ON g.id = c.group_id
        WHERE dc.card_id = ? AND c.moderation_status <> 'rejected' AND d.status = 'published' AND dc.activated_at IS NOT NULL AND g.is_private = 0
        ORDER BY dc.id FOR UPDATE");
    $stmt->execute([$cardId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $assignmentId) {
        $pdo->prepare('INSERT INTO defter_card_ratings (assignment_id, user_id, rated_at) VALUES (?, ?, UTC_TIMESTAMP(6))
            ON DUPLICATE KEY UPDATE user_id = VALUES(user_id)')->execute([$assignmentId, $userId]);
    }
}

function defter_forget_rating(PDO $pdo, int $cardId, int $userId): void {
    if (!defters_enabled($pdo)) return;
    $pdo->prepare('DELETE r FROM defter_card_ratings r JOIN defter_cards dc ON dc.id = r.assignment_id
        WHERE dc.card_id = ? AND r.user_id = ?')->execute([$cardId, $userId]);
}

function defter_user_cards(PDO $pdo, int $userId, ?int $defterId = null, ?int $cardId = null, bool $admin = false): array {
    $sql = "SELECT dc.id AS assignment_id, dc.defter_id, dc.activated_at, dc.position,
        d.title AS defter_title, d.status, c.id AS card_id, c.title, c.card_type, c.image_mime, c.user_id AS publisher_id,
        g.slug, g.name AS group_name, r.rated_at, x.reason AS revoked_reason,
        EXISTS (SELECT 1 FROM community_card_posts cp
            JOIN group_posts gp ON gp.id = cp.post_id AND gp.group_id = c.group_id
            WHERE cp.card_id = c.id AND cp.is_review = 1 AND gp.user_id = viewer.user_id
                AND gp.id > dc.review_after_id AND gp.deleted_at IS NULL AND TRIM(gp.content) <> ''
                AND (gp.scheduled_at IS NULL OR gp.scheduled_at <= UTC_TIMESTAMP())
                AND (d.archived_review_id IS NULL OR gp.id <= d.archived_review_id)
                AND (d.archived_at IS NULL OR COALESCE(gp.scheduled_at, gp.created_at) <= d.archived_at)
        ) AS review_done,
        EXISTS (SELECT 1 FROM community_card_ratings cr WHERE cr.card_id = c.id AND cr.user_id = viewer.user_id) AS has_rating
        FROM defter_cards dc JOIN defters d ON d.id = dc.defter_id
        JOIN community_cards c ON c.id = dc.card_id AND c.card_type = d.card_type AND c.moderation_status <> 'rejected'
        JOIN groups_table g ON g.id = c.group_id AND g.is_private = 0
        JOIN users publisher ON publisher.id = c.user_id AND publisher.deleted_at IS NULL
        CROSS JOIN (SELECT ? AS user_id) viewer
        LEFT JOIN defter_card_ratings r ON r.assignment_id = dc.id AND r.user_id = viewer.user_id
        LEFT JOIN defter_revocations x ON x.assignment_id = dc.id AND x.user_id = viewer.user_id
        WHERE " . ($admin ? '1 = 1' : "d.status <> 'draft'");
    $params = [$userId];
    if ($defterId !== null) { $sql .= ' AND dc.defter_id = ?'; $params[] = $defterId; }
    if ($cardId !== null) { $sql .= ' AND dc.card_id = ?'; $params[] = $cardId; }
    $stmt = $pdo->prepare($sql . ' ORDER BY dc.position, c.title, dc.id');
    $stmt->execute($params);
    $cards = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($cards as &$card) {
        $card['rating_done'] = $card['has_rating'] && $card['rated_at'] !== null;
        $card['source'] = (int)$card['publisher_id'] === $userId ? 'publisher' : 'reviewer';
        $card['collected'] = $userId > 0 && $card['activated_at'] !== null && $card['revoked_reason'] === null
            && ($card['source'] === 'publisher' || ($card['rating_done'] && $card['review_done']));
    }
    unset($card);
    return $cards;
}

function defter_card_status(array $card, bool $owner): string {
    if ($card['collected']) return $card['source'] === 'publisher' ? 'Toplandı · Yayınlayan' : 'Toplandı · Değerlendiren';
    if (!$owner) return 'Eksik';
    if ($card['revoked_reason'] !== null) return 'Kazanım yönetici tarafından kaldırıldı.';
    if ($card['status'] === 'archived') return 'Eksik · Yeni kart kazanımı kapalı';
    if ($card['rating_done'] && $card['review_done']) return 'Eksik';
    if ($card['review_done']) return 'Puan gerekli';
    if ($card['rating_done']) return 'Değerlendirme gerekli';
    return 'Yeni değerlendirme ve puan gerekli';
}

require_once __DIR__ . '/defter_rewards.php';
