<?php
/**
 * NLP correction lexicon: MySQL source of truth, exported to grammar-corrections*.txt
 * for ZemberekSuggest (file-based, no Java/MySQL).
 */

if (!function_exists('nlp_tr_lower')) {
    function nlp_tr_lower(string $text): string {
        $text = str_replace(['I', 'İ'], ['ı', 'i'], $text);
        return mb_strtolower($text, 'UTF-8');
    }
}

function nlp_corrections_demo_dir(): string {
    return __DIR__;
}

function nlp_normalize_phrase(string $text): string {
    $text = str_replace(["\r", "\n", "\t"], ' ', $text);
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    return trim($text);
}

function nlp_from_norm(string $fromText): string {
    return nlp_tr_lower(nlp_normalize_phrase($fromText));
}

function nlp_infer_kind(string $fromText, ?string $kind = null): string {
    if (strpos(nlp_normalize_phrase($fromText), ' ') !== false) {
        return 'multi';
    }
    if ($kind === 'multi' || $kind === 'single') {
        return $kind;
    }
    return 'single';
}

function nlp_validate_pair(string $fromText, string $toText): ?string {
    $fromText = nlp_normalize_phrase($fromText);
    $toText = nlp_normalize_phrase($toText);
    if ($fromText === '' || $toText === '') {
        return 'Kaynak ve hedef boş olamaz.';
    }
    if (mb_strlen($fromText, 'UTF-8') > 255 || mb_strlen($toText, 'UTF-8') > 255) {
        return 'Kaynak/hedef en fazla 255 karakter olabilir.';
    }
    if (strpos($toText, ',') !== false) {
        return 'Hedefte virgül olamaz (çok anlamlı eşlemeler atlanır).';
    }
    if (strpos($fromText, '=') !== false || strpos($toText, '=') !== false) {
        return 'Kaynak/hedef içinde = kullanılamaz.';
    }
    return null;
}

function nlp_corrections_ensure_table(): void {
    static $done = false;
    if ($done) {
        return;
    }
    query(
        "CREATE TABLE IF NOT EXISTS nlp_corrections (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            kind ENUM('single','multi') NOT NULL DEFAULT 'single',
            from_text VARCHAR(255) NOT NULL,
            to_text VARCHAR(255) NOT NULL,
            from_norm VARCHAR(255) NOT NULL,
            notes VARCHAR(500) NULL,
            enabled TINYINT(1) NOT NULL DEFAULT 1,
            created_by INT NULL,
            updated_by INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_nlp_from_norm (from_norm),
            KEY idx_nlp_enabled_kind (enabled, kind)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    // Keep from_norm binary so Turkish s/ş, i/ı, etc. are distinct unique keys.
    try {
        query(
            "ALTER TABLE nlp_corrections
             MODIFY from_norm VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL"
        );
    } catch (Throwable $e) {
        error_log('[nlp_corrections] from_norm collation: ' . $e->getMessage());
    }
    try {
        query(
            "INSERT IGNORE INTO permissions (`key`, name, description)
             VALUES ('manage_nlp_corrections', 'NLP Düzeltmeleri', 'Türkçe NLP sözlük düzeltmelerini yönet')"
        );
    } catch (Throwable $e) {
        error_log('[nlp_corrections] permission insert: ' . $e->getMessage());
    }
    $done = true;
}

function nlp_corrections_can_manage(): bool {
    $uid = function_exists('get_current_user_id') ? get_current_user_id() : null;
    if (!$uid) {
        return false;
    }
    if (function_exists('is_admin') && is_admin()) {
        return true;
    }
    return function_exists('admin_has_perm') && admin_has_perm($uid, 'manage_nlp_corrections');
}

function nlp_corrections_list(array $filters = []): array {
    nlp_corrections_ensure_table();
    $sql = 'SELECT * FROM nlp_corrections WHERE 1=1';
    $params = [];
    if (!empty($filters['q'])) {
        $sql .= ' AND (from_text LIKE ? OR to_text LIKE ? OR notes LIKE ?)';
        $like = '%' . $filters['q'] . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }
    if (!empty($filters['kind']) && in_array($filters['kind'], ['single', 'multi'], true)) {
        $sql .= ' AND kind = ?';
        $params[] = $filters['kind'];
    }
    if (isset($filters['enabled']) && $filters['enabled'] !== '' && $filters['enabled'] !== null) {
        $sql .= ' AND enabled = ?';
        $params[] = (int) $filters['enabled'];
    }
    $sql .= ' ORDER BY kind ASC, from_norm ASC LIMIT 2000';
    return query($sql, $params)->fetchAll();
}

function nlp_corrections_get(int $id): ?array {
    nlp_corrections_ensure_table();
    $row = query('SELECT * FROM nlp_corrections WHERE id = ? LIMIT 1', [$id])->fetch();
    return $row ?: null;
}

function nlp_corrections_save(array $data, ?int $userId = null, bool $exportNow = true): array {
    nlp_corrections_ensure_table();
    $fromText = nlp_normalize_phrase((string) ($data['from_text'] ?? ''));
    $toText = nlp_normalize_phrase((string) ($data['to_text'] ?? ''));
    $err = nlp_validate_pair($fromText, $toText);
    if ($err) {
        return ['ok' => false, 'error' => $err];
    }
    $kind = nlp_infer_kind($fromText, $data['kind'] ?? null);
    $fromNorm = nlp_from_norm($fromText);
    $notes = nlp_normalize_phrase((string) ($data['notes'] ?? ''));
    if ($notes === '') {
        $notes = null;
    } elseif (mb_strlen($notes, 'UTF-8') > 500) {
        $notes = mb_substr($notes, 0, 500, 'UTF-8');
    }
    $enabled = isset($data['enabled']) ? (int) !empty($data['enabled']) : 1;
    $id = isset($data['id']) ? (int) $data['id'] : 0;

    $dupSql = 'SELECT id FROM nlp_corrections WHERE from_norm = ?';
    $dupParams = [$fromNorm];
    if ($id > 0) {
        $dupSql .= ' AND id <> ?';
        $dupParams[] = $id;
    }
    $dup = query($dupSql, $dupParams)->fetch();
    if ($dup) {
        return ['ok' => false, 'error' => 'Bu kaynak zaten kayıtlı (#' . (int) $dup['id'] . ').'];
    }

    try {
        if ($id > 0) {
            query(
                'UPDATE nlp_corrections
                 SET kind = ?, from_text = ?, to_text = ?, from_norm = ?, notes = ?, enabled = ?, updated_by = ?
                 WHERE id = ?',
                [$kind, $fromText, $toText, $fromNorm, $notes, $enabled, $userId, $id]
            );
        } else {
            query(
                'INSERT INTO nlp_corrections
                    (kind, from_text, to_text, from_norm, notes, enabled, created_by, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$kind, $fromText, $toText, $fromNorm, $notes, $enabled, $userId, $userId]
            );
            $id = (int) insert_id();
        }
    } catch (Throwable $e) {
        error_log('[nlp_corrections] save: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Kayıt yazılamadı.'];
    }

    if ($exportNow) {
        $export = nlp_corrections_export();
        if (!$export['ok']) {
            return ['ok' => false, 'error' => 'Kaydedildi ama dosya dışa aktarılamadı: ' . $export['error']];
        }
    }
    return ['ok' => true, 'id' => $id, 'kind' => $kind];
}

function nlp_corrections_set_enabled(int $id, bool $enabled, ?int $userId = null): array {
    nlp_corrections_ensure_table();
    query(
        'UPDATE nlp_corrections SET enabled = ?, updated_by = ? WHERE id = ?',
        [$enabled ? 1 : 0, $userId, $id]
    );
    $export = nlp_corrections_export();
    if (!$export['ok']) {
        return ['ok' => false, 'error' => $export['error']];
    }
    return ['ok' => true];
}

function nlp_corrections_delete(int $id): array {
    nlp_corrections_ensure_table();
    query('DELETE FROM nlp_corrections WHERE id = ?', [$id]);
    $export = nlp_corrections_export();
    if (!$export['ok']) {
        return ['ok' => false, 'error' => $export['error']];
    }
    return ['ok' => true];
}

function nlp_corrections_parse_line(string $line): ?array {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#')) {
        return null;
    }
    $eq = strpos($line, '=');
    if ($eq === false || $eq === 0) {
        return null;
    }
    $from = nlp_normalize_phrase(substr($line, 0, $eq));
    $to = nlp_normalize_phrase(substr($line, $eq + 1));
    if ($from === '' || $to === '') {
        return null;
    }
    if (strpos($to, ',') !== false) {
        return null;
    }
    return [
        'from_text' => $from,
        'to_text' => $to,
        'kind' => nlp_infer_kind($from),
        'from_norm' => nlp_from_norm($from),
    ];
}

function nlp_corrections_parse_file(string $path): array {
    if (!is_readable($path)) {
        return [];
    }
    $out = [];
    $fh = fopen($path, 'r');
    if ($fh === false) {
        return [];
    }
    while (($line = fgets($fh)) !== false) {
        $parsed = nlp_corrections_parse_line($line);
        if ($parsed) {
            $out[$parsed['from_norm']] = $parsed;
        }
    }
    fclose($fh);
    return $out;
}

function nlp_corrections_seed_from_files(): array {
    nlp_corrections_ensure_table();
    $dir = nlp_corrections_demo_dir();
    $rows = [];
    foreach ([
        $dir . '/grammar-corrections.txt',
        $dir . '/zemberek-data/grammar-corrections.txt',
        $dir . '/grammar-corrections-multi.txt',
        $dir . '/zemberek-data/grammar-corrections-multi.txt',
    ] as $path) {
        foreach (nlp_corrections_parse_file($path) as $norm => $row) {
            $rows[$norm] = $row;
        }
    }
    $inserted = 0;
    $skipped = 0;
    foreach ($rows as $row) {
        try {
            $stmt = query(
                'INSERT IGNORE INTO nlp_corrections (kind, from_text, to_text, from_norm, enabled)
                 VALUES (?, ?, ?, ?, 1)',
                [$row['kind'], $row['from_text'], $row['to_text'], $row['from_norm']]
            );
            if ($stmt->rowCount() > 0) {
                $inserted++;
            } else {
                $skipped++;
            }
        } catch (Throwable $e) {
            $skipped++;
        }
    }
    return ['ok' => true, 'parsed' => count($rows), 'inserted' => $inserted, 'skipped' => $skipped];
}

function nlp_corrections_atomic_write(string $path, string $contents): bool {
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return false;
    }
    $tmp = $path . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $contents) === false) {
        return false;
    }
    @chmod($tmp, 0644);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function nlp_corrections_format_file(string $header, array $rows): string {
    $lines = [$header, ''];
    foreach ($rows as $row) {
        $lines[] = $row['from_text'] . ' = ' . $row['to_text'];
    }
    return implode("\n", $lines) . "\n";
}

function nlp_corrections_export(): array {
    nlp_corrections_ensure_table();
    $dir = nlp_corrections_demo_dir();
    $lockPath = $dir . '/.nlp_corrections_export.lock';
    $lock = @fopen($lockPath, 'c');
    if ($lock && !flock($lock, LOCK_EX)) {
        fclose($lock);
        return ['ok' => false, 'error' => 'Dışa aktarma kilidi alınamadı.'];
    }

    try {
        $all = query(
            'SELECT kind, from_text, to_text FROM nlp_corrections WHERE enabled = 1 ORDER BY from_norm ASC'
        )->fetchAll();
        $single = [];
        $multi = [];
        foreach ($all as $row) {
            $from = nlp_normalize_phrase((string) $row['from_text']);
            $to = nlp_normalize_phrase((string) $row['to_text']);
            if ($from === '' || $to === '') {
                continue;
            }
            $item = ['from_text' => $from, 'to_text' => $to];
            if (strpos($from, ' ') !== false) {
                $multi[] = $item;
            } else {
                $single[] = $item;
                // Glued token with a spaced target also belongs in the multi file
                // so Java's phrase pass can split inflected forms (varolsun).
                if (strpos($to, ' ') !== false) {
                    $multi[] = $item;
                }
            }
        }
        usort($multi, static function ($a, $b) {
            $d = mb_strlen($b['from_text'], 'UTF-8') - mb_strlen($a['from_text'], 'UTF-8');
            if ($d !== 0) {
                return $d;
            }
            return strcasecmp($a['from_text'], $b['from_text']);
        });

        $singleBody = nlp_corrections_format_file(
            "# Local single-word / glued-token grammar corrections (from = to).\n"
            . "# Generated from nlp_corrections. Do not edit by hand; use corrections-admin.php.",
            $single
        );
        $multiBody = nlp_corrections_format_file(
            "# Multi-word replacements (from = to). Longest match wins.\n"
            . "# Generated from nlp_corrections. Do not edit by hand; use corrections-admin.php.",
            $multi
        );

        $targets = [
            $dir . '/grammar-corrections.txt' => $singleBody,
            $dir . '/grammar-corrections-multi.txt' => $multiBody,
            $dir . '/zemberek-data/grammar-corrections.txt' => $singleBody,
            $dir . '/zemberek-data/grammar-corrections-multi.txt' => $multiBody,
        ];
        foreach ($targets as $path => $body) {
            if (!nlp_corrections_atomic_write($path, $body)) {
                return ['ok' => false, 'error' => 'Yazılamadı: ' . basename($path)];
            }
        }
        return [
            'ok' => true,
            'single' => count($single),
            'multi' => count($multi),
        ];
    } catch (Throwable $e) {
        error_log('[nlp_corrections] export: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Dışa aktarma hatası.'];
    } finally {
        if ($lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

function nlp_corrections_counts(): array {
    nlp_corrections_ensure_table();
    $row = query(
        "SELECT
            COUNT(*) AS total,
            SUM(kind = 'single') AS single_n,
            SUM(kind = 'multi') AS multi_n,
            SUM(enabled = 1) AS enabled_n
         FROM nlp_corrections"
    )->fetch();
    return [
        'total' => (int) ($row['total'] ?? 0),
        'single' => (int) ($row['single_n'] ?? 0),
        'multi' => (int) ($row['multi_n'] ?? 0),
        'enabled' => (int) ($row['enabled_n'] ?? 0),
    ];
}
