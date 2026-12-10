<?php

function defter_reward_config(PDO $pdo, int $defterId): ?array {
    $stmt = $pdo->prepare('SELECT title, description, enabled FROM defter_rewards WHERE defter_id = ?');
    $stmt->execute([$defterId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function defter_reward_completion(PDO $pdo, int $defterId, int $userId): ?array {
    $stmt = $pdo->prepare('SELECT c.*, rc.code FROM defter_completions c
        LEFT JOIN defter_reward_codes rc ON rc.id = c.code_id AND rc.defter_id = c.defter_id
        WHERE c.defter_id = ? AND c.user_id = ?');
    $stmt->execute([$defterId, $userId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Call while holding the parent Defter lock, so claims and stock refills serialize.
function defter_reward_allocate(PDO $pdo, int $defterId): void {
    while (true) {
        $stmt = $pdo->prepare('SELECT user_id FROM defter_completions WHERE defter_id = ? AND code_id IS NULL
            ORDER BY completed_at, user_id LIMIT 1 FOR UPDATE');
        $stmt->execute([$defterId]);
        $userId = $stmt->fetchColumn();
        if ($userId === false) return;
        $stmt = $pdo->prepare('SELECT rc.id FROM defter_reward_codes rc WHERE rc.defter_id = ?
            AND NOT EXISTS (SELECT 1 FROM defter_completions c WHERE c.code_id = rc.id)
            ORDER BY rc.id LIMIT 1 FOR UPDATE');
        $stmt->execute([$defterId]);
        $codeId = $stmt->fetchColumn();
        if ($codeId === false) return;
        $pdo->prepare('UPDATE defter_completions SET code_id = ?, assigned_at = UTC_TIMESTAMP(6)
            WHERE defter_id = ? AND user_id = ? AND code_id IS NULL')->execute([$codeId, $defterId, $userId]);
    }
}

function defter_reward_save(PDO $pdo, int $defterId, array $input, int $adminId): void {
    $title = trim((string)($input['reward_title'] ?? ''));
    $description = trim((string)($input['reward_description'] ?? ''));
    if ($title === '' || mb_strlen($title, 'UTF-8') > 200 || mb_strlen($description, 'UTF-8') > 5000) {
        throw new InvalidArgumentException('Hediye adı 1–200, açıklaması en fazla 5000 karakter olmalıdır.');
    }
    $rawCodes = (string)($input['reward_codes'] ?? '');
    if (strlen($rawCodes) > 805000) throw new InvalidArgumentException('Bir işlemde en fazla 1000 kod ekleyin.');
    $codes = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $rawCodes)), static fn($code) => $code !== ''));
    if (count($codes) > 1000) throw new InvalidArgumentException('Bir işlemde en fazla 1000 kod ekleyin.');
    foreach ($codes as $code) {
        if (mb_strlen($code, 'UTF-8') > 200 || preg_match('/[\x00-\x1f\x7f]/', $code)) {
            throw new InvalidArgumentException('Her kod, kontrol karakteri içermeyen 1–200 karakter olmalıdır.');
        }
    }
    if (count(array_unique($codes)) !== count($codes)) throw new InvalidArgumentException('Aynı kodu birden fazla kez eklemeyin.');
    $pdo->beginTransaction();
    try {
        defter_lock($pdo, $defterId);
        $pdo->prepare('INSERT INTO defter_rewards (defter_id, title, description, enabled) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE title = VALUES(title), description = VALUES(description), enabled = VALUES(enabled)')
            ->execute([$defterId, $title, $description, !empty($input['reward_enabled']) ? 1 : 0]);
        $insert = $pdo->prepare('INSERT INTO defter_reward_codes (defter_id, code, code_hash) VALUES (?, ?, ?)');
        foreach ($codes as $code) {
            try {
                $insert->execute([$defterId, $code, hash('sha256', $code)]);
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? null) !== 1062) throw $e;
                throw new InvalidArgumentException('Bu kodlardan biri zaten bir hediye havuzunda. Hiçbir değişiklik kaydedilmedi.');
            }
        }
        defter_reward_allocate($pdo, $defterId);
        defter_audit($pdo, $adminId, 'reward_save', 'defter:' . $defterId . ';codes_added:' . count($codes));
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function defter_reward_claim(PDO $pdo, int $defterId, int $userId): ?array {
    if ($userId < 1) throw new InvalidArgumentException('Hediye için giriş yapmalısınız.');
    $pdo->beginTransaction();
    try {
        $defter = defter_lock($pdo, $defterId);
        $stmt = $pdo->prepare('SELECT id FROM users WHERE id = ? AND deleted_at IS NULL');
        $stmt->execute([$userId]);
        if (!$stmt->fetchColumn()) throw new InvalidArgumentException('Kullanıcı bulunamadı.');
        $completion = defter_reward_completion($pdo, $defterId, $userId);
        $isNew = false;
        if (!$completion) {
            $reward = defter_reward_config($pdo, $defterId);
            if (!$reward || !$reward['enabled'] || $defter['status'] === 'draft') {
                $pdo->commit();
                return null;
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM defter_cards WHERE defter_id = ?');
            $stmt->execute([$defterId]);
            $required = (int)$stmt->fetchColumn();
            $cards = defter_user_cards($pdo, $userId, $defterId);
            // Count all assignments, not just visible cards: moderation must not reduce the reward target.
            if ($required === 0 || count($cards) !== $required || in_array(false, array_column($cards, 'collected'), true)) {
                $pdo->commit();
                return null;
            }
            $pdo->prepare('INSERT INTO defter_completions (defter_id, user_id, reward_title, reward_description) VALUES (?, ?, ?, ?)')
                ->execute([$defterId, $userId, $reward['title'], $reward['description']]);
            $isNew = true;
        }
        defter_reward_allocate($pdo, $defterId);
        $completion = defter_reward_completion($pdo, $defterId, $userId);
        $pdo->commit();
        $completion['is_new'] = $isNew;
        return $completion;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function defter_reward_admin_data(PDO $pdo, int $defterId, int $page): array {
    $stmt = $pdo->prepare('SELECT COUNT(*) AS total, COALESCE(SUM(code_id IS NULL), 0) AS waiting
        FROM defter_completions WHERE defter_id = ?');
    $stmt->execute([$defterId]);
    $stats = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM defter_reward_codes WHERE defter_id = ?');
    $stmt->execute([$defterId]);
    $assigned = (int)$stats['total'] - (int)$stats['waiting'];
    $available = (int)$stmt->fetchColumn() - $assigned;
    $stmt = $pdo->prepare('SELECT c.user_id, c.reward_title, c.completed_at, c.assigned_at, rc.code, u.username
        FROM defter_completions c LEFT JOIN users u ON u.id = c.user_id
        LEFT JOIN defter_reward_codes rc ON rc.id = c.code_id AND rc.defter_id = c.defter_id
        WHERE c.defter_id = ? ORDER BY c.completed_at DESC, c.user_id LIMIT 30 OFFSET ?');
    $stmt->execute([$defterId, ($page - 1) * 30]);
    return ['available' => $available, 'assigned' => $assigned, 'waiting' => (int)$stats['waiting'],
        'total' => (int)$stats['total'], 'recipients' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}
