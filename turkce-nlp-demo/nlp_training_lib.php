<?php
/**
 * Opt-in NLP suggestion review queue.
 * Stores short original→suggestion pairs (not full documents) for admin accept/reject.
 * Accepted pairs go through nlp_corrections_save() and the existing lexicon export.
 */

require_once __DIR__ . '/nlp_corrections_lib.php';
if (!function_exists('grammar_diff_tokenize')) {
    require_once __DIR__ . '/grammar_helper.php';
}

function nlp_training_pdo(): ?PDO {
    static $pdo = null;
    static $failed = false;
    if ($failed) {
        return null;
    }
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $config = dirname(__DIR__) . '/includes/config.php';
    if (!is_readable($config)) {
        $failed = true;
        return null;
    }
    try {
        require_once $config;
        if (!defined('DB_HOST') || !defined('DB_NAME') || !defined('DB_USER') || !defined('DB_PASS')) {
            $failed = true;
            return null;
        }
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        return $pdo;
    } catch (Throwable $e) {
        error_log('[nlp_training] pdo: ' . $e->getMessage());
        $failed = true;
        return null;
    }
}

function nlp_training_query(string $sql, array $params = []) {
    if (function_exists('query')) {
        return query($sql, $params);
    }
    $pdo = nlp_training_pdo();
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('NLP training DB not ready');
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function nlp_training_insert_id(): int {
    if (function_exists('insert_id')) {
        return (int) insert_id();
    }
    $pdo = nlp_training_pdo();
    return $pdo instanceof PDO ? (int) $pdo->lastInsertId() : 0;
}

function nlp_training_db_ready(): bool {
    if (function_exists('query')) {
        return true;
    }
    return nlp_training_pdo() instanceof PDO;
}

function nlp_training_ensure_tables(): void {
    static $done = false;
    if ($done) {
        return;
    }
    if (!nlp_training_db_ready()) {
        return;
    }
    if (function_exists('query')) {
        nlp_corrections_ensure_table();
    }
    nlp_training_query(
        "CREATE TABLE IF NOT EXISTS nlp_suggestion_runs (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT NULL,
            original_text VARCHAR(4000) NOT NULL DEFAULT '',
            suggestion_text VARCHAR(4000) NOT NULL DEFAULT '',
            consent TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_nlp_runs_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    nlp_training_query(
        "CREATE TABLE IF NOT EXISTS nlp_suggestion_candidates (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            run_id INT UNSIGNED NULL,
            from_text VARCHAR(255) NOT NULL,
            to_text VARCHAR(255) NOT NULL,
            from_norm VARCHAR(255) NOT NULL,
            snippet VARCHAR(240) NULL,
            hit_count INT UNSIGNED NOT NULL DEFAULT 1,
            status ENUM('pending','accepted','rejected') NOT NULL DEFAULT 'pending',
            reviewed_by INT NULL,
            reviewed_at DATETIME NULL,
            correction_id INT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_nlp_cand_from_norm (from_norm),
            KEY idx_nlp_cand_status (status, hit_count),
            KEY idx_nlp_cand_run (run_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    try {
        nlp_training_query(
            "ALTER TABLE nlp_suggestion_candidates
             MODIFY from_norm VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL"
        );
    } catch (Throwable $e) {
        error_log('[nlp_training] from_norm collation: ' . $e->getMessage());
    }
    nlp_training_prune();
    $done = true;
}

function nlp_training_prune(): void {
    try {
        nlp_training_query(
            "DELETE FROM nlp_suggestion_candidates
             WHERE status = 'rejected' AND COALESCE(reviewed_at, updated_at) < (NOW() - INTERVAL 30 DAY)"
        );
        nlp_training_query(
            "DELETE FROM nlp_suggestion_runs
             WHERE created_at < (NOW() - INTERVAL 90 DAY)
               AND NOT EXISTS (
                   SELECT 1 FROM nlp_suggestion_candidates c
                   WHERE c.run_id = nlp_suggestion_runs.id AND c.status = 'pending'
               )"
        );
    } catch (Throwable $e) {
        error_log('[nlp_training] prune: ' . $e->getMessage());
    }
}

function nlp_training_redact(string $text): string {
    $text = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', '[e-posta]', $text) ?? $text;
    $text = preg_replace('~https?://[^\s<>]+~iu', '[bağlantı]', $text) ?? $text;
    $text = preg_replace('~\bwww\.[^\s<>]+~iu', '[bağlantı]', $text) ?? $text;
    return $text;
}

function nlp_training_clip(string $text, int $max = 4000): string {
    if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > $max) {
        return mb_substr($text, 0, $max, 'UTF-8');
    }
    if (!function_exists('mb_strlen') && strlen($text) > $max) {
        return substr($text, 0, $max);
    }
    return $text;
}

function nlp_training_snippet(string $original, string $fromText): string {
    $original = nlp_training_redact($original);
    $fromText = trim($fromText);
    $pos = function_exists('mb_stripos') ? mb_stripos($original, $fromText, 0, 'UTF-8') : stripos($original, $fromText);
    if ($pos === false) {
        return nlp_training_clip($original, 240);
    }
    $start = max(0, (int) $pos - 80);
    $chunk = function_exists('mb_substr')
        ? mb_substr($original, $start, 240, 'UTF-8')
        : substr($original, $start, 240);
    return nlp_normalize_phrase($chunk);
}

function nlp_training_is_letter_token(?array $token): bool {
    return $token !== null && (($token['type'] ?? '') === 'word');
}

/**
 * @return list<array{from_text:string,to_text:string,from_norm:string,snippet:string}>
 */
function nlp_extract_training_pairs(string $original, string $suggestion): array {
    if (!function_exists('grammar_diff_tokenize') || !function_exists('grammar_diff_ops')) {
        return [];
    }
    $original = function_exists('grammar_normalize_display_text')
        ? grammar_normalize_display_text($original)
        : trim($original);
    $suggestion = function_exists('grammar_normalize_display_text')
        ? grammar_normalize_display_text($suggestion)
        : trim($suggestion);
    if ($original === '' || $suggestion === '' || $original === $suggestion) {
        return [];
    }

    $left = grammar_diff_tokenize($original);
    $right = grammar_diff_tokenize($suggestion);
    $ops = grammar_diff_refine(grammar_diff_ops($left, $right));

    $pairs = [];
    $runFrom = [];
    $runTo = [];

    $flushRun = static function () use (&$runFrom, &$runTo, &$pairs, $original): void {
        $n = count($runFrom);
        if ($n === 0) {
            return;
        }
        $add = static function (string $from, string $to) use (&$pairs, $original): void {
            $from = nlp_normalize_phrase($from);
            $to = nlp_normalize_phrase($to);
            if ($from === '' || $to === '' || $from === $to) {
                return;
            }
            if (nlp_tr_lower($from) === nlp_tr_lower($to)) {
                return;
            }
            // Skip tokenizer fragments (digit splits) and punctuation crumbs.
            if (!preg_match('/\p{L}{3,}/u', $from) || !preg_match('/\p{L}{3,}/u', $to)) {
                return;
            }
            if (nlp_validate_pair($from, $to) !== null) {
                return;
            }
            $norm = nlp_from_norm($from);
            if ($norm === '' || isset($pairs[$norm])) {
                return;
            }
            $pairs[$norm] = [
                'from_text' => $from,
                'to_text' => $to,
                'from_norm' => $norm,
                'snippet' => nlp_training_snippet($original, $from),
            ];
        };
        for ($i = 0; $i < $n; $i++) {
            $add($runFrom[$i], $runTo[$i]);
        }
        if ($n === 2) {
            $add(implode(' ', $runFrom), implode(' ', $runTo));
        }
        $runFrom = [];
        $runTo = [];
    };

    foreach ($ops as $op) {
        $kind = $op['op'] ?? '';
        if ($kind === 'equal' && (($op['left']['type'] ?? '') === 'space' || ($op['right']['type'] ?? '') === 'space')) {
            continue;
        }
        if ($kind === 'replace' && nlp_training_is_letter_token($op['left'] ?? null) && nlp_training_is_letter_token($op['right'] ?? null)) {
            $runFrom[] = (string) ($op['left']['text'] ?? '');
            $runTo[] = (string) ($op['right']['text'] ?? '');
            continue;
        }
        $flushRun();
    }
    $flushRun();

    return array_values($pairs);
}

function nlp_training_existing_norms(array $norms): array {
    if ($norms === [] || !nlp_training_db_ready()) {
        return [];
    }
    $found = [];
    $chunkSize = 100;
    $chunks = array_chunk(array_values($norms), $chunkSize);
    foreach ($chunks as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $rows = nlp_training_query(
            "SELECT from_norm FROM nlp_corrections WHERE from_norm IN ($placeholders)",
            $chunk
        )->fetchAll();
        foreach ($rows as $row) {
            $found[(string) $row['from_norm']] = true;
        }
    }
    return $found;
}

function nlp_training_current_user_id(): ?int {
    try {
        if (function_exists('get_current_user_id')) {
            $uid = get_current_user_id();
            return $uid ? (int) $uid : null;
        }
    } catch (Throwable $e) {
        return null;
    }
    return null;
}

/**
 * Persist an opt-in demo run. Never throws to the demo UI.
 *
 * @return array{ok:bool,run_id:?int,candidates:int,error?:string}
 */
function nlp_training_capture(string $original, string $suggestion, bool $consent, ?int $userId = null): array {
    if (!$consent) {
        return ['ok' => true, 'run_id' => null, 'candidates' => 0];
    }
    try {
        if (!nlp_training_db_ready()) {
            return ['ok' => false, 'run_id' => null, 'candidates' => 0, 'error' => 'db'];
        }
        nlp_training_ensure_tables();
        $original = nlp_training_clip(nlp_training_redact($original));
        $suggestion = nlp_training_clip(nlp_training_redact($suggestion));
        if ($original === '' || $suggestion === '' || $original === $suggestion) {
            return ['ok' => true, 'run_id' => null, 'candidates' => 0];
        }
        $pairs = nlp_extract_training_pairs($original, $suggestion);
        if ($pairs === []) {
            return ['ok' => true, 'run_id' => null, 'candidates' => 0];
        }
        $existing = nlp_training_existing_norms(array_column($pairs, 'from_norm'));
        $pairs = array_values(array_filter($pairs, static function ($p) use ($existing) {
            return empty($existing[$p['from_norm']]);
        }));
        if ($pairs === []) {
            return ['ok' => true, 'run_id' => null, 'candidates' => 0];
        }
        if ($userId === null) {
            $userId = nlp_training_current_user_id();
        }
        nlp_training_query(
            'INSERT INTO nlp_suggestion_runs (user_id, original_text, suggestion_text, consent)
             VALUES (?, ?, ?, 1)',
            [$userId, $original, $suggestion]
        );
        $runId = nlp_training_insert_id();
        $stored = 0;
        foreach ($pairs as $pair) {
            $snippet = nlp_training_clip((string) $pair['snippet'], 240);
            $row = nlp_training_query(
                'SELECT id, status FROM nlp_suggestion_candidates WHERE from_norm = ? LIMIT 1',
                [$pair['from_norm']]
            )->fetch();
            if ($row) {
                nlp_training_query(
                    'UPDATE nlp_suggestion_candidates
                     SET to_text = ?, snippet = ?, hit_count = hit_count + 1, run_id = ?, updated_at = NOW()
                     WHERE id = ?',
                    [$pair['to_text'], $snippet, $runId, (int) $row['id']]
                );
                $stored++;
                continue;
            }
            nlp_training_query(
                'INSERT INTO nlp_suggestion_candidates
                    (run_id, from_text, to_text, from_norm, snippet, hit_count, status)
                 VALUES (?, ?, ?, ?, ?, 1, \'pending\')',
                [$runId, $pair['from_text'], $pair['to_text'], $pair['from_norm'], $snippet]
            );
            $stored++;
        }
        return ['ok' => true, 'run_id' => $runId, 'candidates' => $stored];
    } catch (Throwable $e) {
        error_log('[nlp_training] capture: ' . $e->getMessage());
        return ['ok' => false, 'run_id' => null, 'candidates' => 0, 'error' => 'capture'];
    }
}

function nlp_training_pending_count(): int {
    if (!nlp_training_db_ready()) {
        return 0;
    }
    try {
        nlp_training_ensure_tables();
        $row = nlp_training_query(
            "SELECT COUNT(*) AS n FROM nlp_suggestion_candidates WHERE status = 'pending'"
        )->fetch();
        return (int) ($row['n'] ?? 0);
    } catch (Throwable $e) {
        return 0;
    }
}

function nlp_training_list(array $filters = []): array {
    nlp_training_ensure_tables();
    $sql = 'SELECT c.*, r.original_text AS run_original, r.suggestion_text AS run_suggestion
            FROM nlp_suggestion_candidates c
            LEFT JOIN nlp_suggestion_runs r ON r.id = c.run_id
            WHERE 1=1';
    $params = [];
    $status = (string) ($filters['status'] ?? 'pending');
    if (in_array($status, ['pending', 'accepted', 'rejected'], true)) {
        $sql .= ' AND c.status = ?';
        $params[] = $status;
    }
    if (!empty($filters['q'])) {
        $sql .= ' AND (c.from_text LIKE ? OR c.to_text LIKE ? OR c.snippet LIKE ?
                      OR r.original_text LIKE ? OR r.suggestion_text LIKE ?)';
        $like = '%' . $filters['q'] . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }
    $sql .= ' ORDER BY c.hit_count DESC, c.updated_at DESC LIMIT 500';
    return nlp_training_query($sql, $params)->fetchAll();
}

function nlp_training_get(int $id): ?array {
    nlp_training_ensure_tables();
    $row = nlp_training_query('SELECT * FROM nlp_suggestion_candidates WHERE id = ? LIMIT 1', [$id])->fetch();
    return $row ?: null;
}

function nlp_training_clear_run_text(?int $runId): void {
    if (!$runId) {
        return;
    }
    nlp_training_query(
        "UPDATE nlp_suggestion_runs SET original_text = '', suggestion_text = '' WHERE id = ?",
        [$runId]
    );
}

function nlp_training_accept(int $id, ?int $userId = null): array {
    nlp_training_ensure_tables();
    $row = nlp_training_get($id);
    if (!$row) {
        return ['ok' => false, 'error' => 'Aday bulunamadı.'];
    }
    if (($row['status'] ?? '') === 'accepted') {
        return ['ok' => true, 'message' => 'Zaten kabul edilmiş.'];
    }
    $save = nlp_corrections_save([
        'from_text' => (string) $row['from_text'],
        'to_text' => (string) $row['to_text'],
        'notes' => 'İnceleme kuyruğundan #' . $id,
        'enabled' => 1,
    ], $userId);
    $correctionId = null;
    if (!empty($save['ok'])) {
        $correctionId = (int) ($save['id'] ?? 0);
    } else {
        $dup = nlp_training_query(
            'SELECT id FROM nlp_corrections WHERE from_norm = ? LIMIT 1',
            [$row['from_norm']]
        )->fetch();
        if (!$dup) {
            return ['ok' => false, 'error' => $save['error'] ?? 'Sözlüğe eklenemedi.'];
        }
        $correctionId = (int) $dup['id'];
    }
    nlp_training_query(
        "UPDATE nlp_suggestion_candidates
         SET status = 'accepted', reviewed_by = ?, reviewed_at = NOW(), correction_id = ?
         WHERE id = ?",
        [$userId, $correctionId, $id]
    );
    nlp_training_clear_run_text(isset($row['run_id']) ? (int) $row['run_id'] : null);
    return ['ok' => true, 'correction_id' => $correctionId, 'message' => 'Sözlüğe eklendi ve dışa aktarıldı.'];
}

function nlp_training_reject(int $id, ?int $userId = null): array {
    nlp_training_ensure_tables();
    $row = nlp_training_get($id);
    if (!$row) {
        return ['ok' => false, 'error' => 'Aday bulunamadı.'];
    }
    nlp_training_query(
        "UPDATE nlp_suggestion_candidates
         SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW()
         WHERE id = ?",
        [$userId, $id]
    );
    return ['ok' => true, 'message' => 'Reddedildi.'];
}
