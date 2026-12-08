<?php
/**
 * Module: articles.php — long-form pieces (Günlük) linked to a feed post.
 *
 * The feed stores a short excerpt on posts/group_posts. The full body lives here
 * so the 500-character composer limit does not apply to the article.
 * Draft storage is initialized lazily; legacy group slugs are migrated to group IDs.
 */

if (!defined('ARTICLE_BODY_MAX')) {
    define('ARTICLE_BODY_MAX', 20000);
}
if (!defined('ARTICLE_TITLE_MAX')) {
    define('ARTICLE_TITLE_MAX', 160);
}
if (!defined('ARTICLE_SUBTITLE_MAX')) {
    define('ARTICLE_SUBTITLE_MAX', 240);
}
if (!defined('ARTICLE_EXCERPT_LEN')) {
    define('ARTICLE_EXCERPT_LEN', 240);
}
if (!defined('ARTICLE_IMAGE_MAX')) {
    define('ARTICLE_IMAGE_MAX', 8);
}
if (!defined('ARTICLE_KINDS')) {
    define('ARTICLE_KINDS', ['gunluk']);
}

if (!function_exists('ensure_article_drafts_table')) {
function ensure_article_drafts_table(): bool {
    static $done = false;
    if ($done) return true;
    $pdo = db_connect();
    try {
        if (!$pdo->query("SHOW TABLES LIKE 'article_drafts'")->fetch()) {
            if ($pdo->inTransaction()) {
                error_log('ensure_article_drafts_table: skipped DDL inside an open transaction');
                return false;
            }
            $pdo->exec("CREATE TABLE IF NOT EXISTS article_drafts (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id INT UNSIGNED NOT NULL,
                group_id INT UNSIGNED DEFAULT NULL,
                title VARCHAR(160) NOT NULL,
                subtitle VARCHAR(240) NOT NULL,
                body MEDIUMTEXT NOT NULL,
                image_ids TEXT NOT NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_article_drafts_user_updated (user_id, updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
        $columns = $pdo->query('SHOW COLUMNS FROM article_drafts')->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('group_id', $columns, true)) {
            if ($pdo->inTransaction()) {
                error_log('ensure_article_drafts_table: skipped migration inside an open transaction');
                return false;
            }
            $pdo->exec('ALTER TABLE article_drafts ADD COLUMN group_id INT UNSIGNED DEFAULT NULL AFTER user_id');
        }
        if (in_array('group_slug', $columns, true)) {
            $pdo->exec('UPDATE article_drafts d JOIN groups_table g ON g.slug = d.group_slug
                SET d.group_id = g.id WHERE d.group_id IS NULL AND d.group_slug IS NOT NULL');
        }
        $done = true;
        return true;
    } catch (Throwable $e) {
        error_log('ensure_article_drafts_table: ' . $e->getMessage());
        return false;
    }
}
}

if (!function_exists('ensure_articles_table')) {
function ensure_articles_table(): bool {
    static $done = false;
    if ($done) return true;
    $pdo = db_connect();
    try {
        // Probe with SHOW TABLES (not DDL) so the common case never touches DDL.
        $has_articles = (bool)$pdo->query("SHOW TABLES LIKE 'articles'")->fetch();
        $has_images = (bool)$pdo->query("SHOW TABLES LIKE 'article_images'")->fetch();
        if ($has_articles && $has_images) {
            $has_view_count = (bool)$pdo->query("SHOW COLUMNS FROM articles LIKE 'view_count'")->fetch();
            if (!$has_view_count) {
                if ($pdo->inTransaction()) {
                    error_log('ensure_articles_table: skipped view_count migration inside an open transaction');
                } else {
                    $pdo->exec('ALTER TABLE articles ADD COLUMN view_count BIGINT UNSIGNED NOT NULL DEFAULT 0');
                }
            }
            $done = true;
            return true;
        }
        // CREATE TABLE is DDL and causes an implicit commit in MySQL/MariaDB,
        // which would silently end any transaction opened by a caller
        // (e.g. create_post/toggle_like -> get_post -> get_article_for_post).
        if ($pdo->inTransaction()) {
            error_log('ensure_articles_table: skipped DDL inside an open transaction');
            return false;
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS articles (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            post_id INT UNSIGNED DEFAULT NULL,
            group_post_id INT UNSIGNED DEFAULT NULL,
            kind VARCHAR(32) NOT NULL DEFAULT 'gunluk',
            title VARCHAR(160) NOT NULL,
            subtitle VARCHAR(240) DEFAULT NULL,
            body MEDIUMTEXT NOT NULL,
            slug VARCHAR(180) NOT NULL,
            cover_image_id INT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT NULL,
            view_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uq_articles_kind_slug (kind, slug),
            KEY idx_articles_post (post_id),
            KEY idx_articles_group_post (group_post_id),
            KEY idx_articles_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS article_images (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            article_id INT UNSIGNED NOT NULL,
            image_id INT UNSIGNED NOT NULL,
            sort_order INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uq_article_image (article_id, image_id),
            KEY idx_article_images_article (article_id, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $done = true;
        return true;
    } catch (Throwable $e) {
        error_log('ensure_articles_table: ' . $e->getMessage());
        return false;
    }
}
}

if (!function_exists('article_kind_ok')) {
function article_kind_ok(string $kind): bool {
    return in_array($kind, ARTICLE_KINDS, true);
}
}

if (!function_exists('article_excerpt')) {
function article_excerpt(string $title, string $body): string {
    $visible = trim(preg_replace('/\s+/u', ' ', strip_tags($body)));
    if (function_exists('render_rich_text')) {
        $rendered = trim(strip_tags(render_rich_text($body)));
        if ($rendered !== '') {
            $visible = trim(preg_replace('/\s+/u', ' ', $rendered));
        }
    }
    $excerpt = $visible;
    if (mb_strlen($excerpt, 'UTF-8') > ARTICLE_EXCERPT_LEN) {
        $excerpt = rtrim(mb_substr($excerpt, 0, ARTICLE_EXCERPT_LEN, 'UTF-8')) . '…';
    }
    $title = trim($title);
    $line = $title !== '' ? $title : 'Günlük';
    if ($excerpt === '') {
        return $line;
    }
    return $line . "\n\n" . $excerpt;
}
}

if (!function_exists('article_url')) {
function article_url(array $article): string {
    $slug = $article['slug'] ?? ('gunluk-' . (int)($article['id'] ?? 0));
    return BASE_PATH . '/gunluk/' . rawurlencode($slug) . '/' . (int)$article['id'];
}
}

if (!function_exists('article_normalize_fields')) {
function article_normalize_fields(string $title, string $subtitle, string $body, string $kind = 'gunluk'): array {
    $title = trim($title);
    $subtitle = trim($subtitle);
    $body = str_replace("\0", '', trim($body));
    if (function_exists('censor_bad_words')) {
        $title = censor_bad_words($title)['clean'] ?? $title;
        if ($subtitle !== '') {
            $subtitle = censor_bad_words($subtitle)['clean'] ?? $subtitle;
        }
        $censored_body = censor_bad_words($body);
        $body = $censored_body['clean'] ?? $body;
    }
    $kind = $kind !== '' ? $kind : 'gunluk';
    $errors = [];
    if (!article_kind_ok($kind)) {
        $errors[] = 'Geçersiz yazı türü.';
    }
    if ($title === '') {
        $title_src = trim(preg_replace('/\s+/u', ' ', strip_tags($body)));
        $title = mb_substr($title_src, 0, 80, 'UTF-8');
        if ($title === '') {
            $title = 'Günlük';
        }
    }
    if (mb_strlen($title, 'UTF-8') > ARTICLE_TITLE_MAX) {
        $errors[] = 'Başlık en fazla ' . ARTICLE_TITLE_MAX . ' karakter olabilir.';
    }
    if (mb_strlen($subtitle, 'UTF-8') > ARTICLE_SUBTITLE_MAX) {
        $errors[] = 'Alt başlık en fazla ' . ARTICLE_SUBTITLE_MAX . ' karakter olabilir.';
    }
    if ($body === '') {
        $errors[] = 'Günlük metni gerekli.';
    } elseif (mb_strlen($body, 'UTF-8') > ARTICLE_BODY_MAX) {
        $errors[] = 'Günlük metni en fazla ' . ARTICLE_BODY_MAX . ' karakter olabilir.';
    }
    return [
        'title' => $title,
        'subtitle' => $subtitle !== '' ? $subtitle : null,
        'body' => $body,
        'kind' => $kind,
        'errors' => $errors,
    ];
}
}

if (!function_exists('_article_unique_slug')) {
function _article_unique_slug(PDO $pdo, string $kind, string $title, ?int $ignore_id = null): string {
    $base = function_exists('generate_slug') ? generate_slug($title) : '';
    if ($base === '') $base = 'gunluk';
    $base = mb_substr($base, 0, 140, 'UTF-8');
    $slug = $base;
    $n = 2;
    while (true) {
        if ($ignore_id) {
            $stmt = $pdo->prepare('SELECT id FROM articles WHERE kind = ? AND slug = ? AND id <> ? LIMIT 1');
            $stmt->execute([$kind, $slug, $ignore_id]);
        } else {
            $stmt = $pdo->prepare('SELECT id FROM articles WHERE kind = ? AND slug = ? LIMIT 1');
            $stmt->execute([$kind, $slug]);
        }
        if (!$stmt->fetch()) return $slug;
        $slug = $base . '-' . $n;
        $n++;
        if ($n > 50) {
            return $base . '-' . bin2hex(random_bytes(3));
        }
    }
}
}

if (!function_exists('article_strip_cover_image_from_body')) {
function article_strip_cover_image_from_body(string $body, ?int $cover_image_id): string {
    $cover_image_id = (int)($cover_image_id ?? 0);
    if ($cover_image_id <= 0) {
        return $body;
    }

    $variants = array_values(array_unique([
        (defined('BASE_PATH') ? BASE_PATH : '') . '/photo_img.php?id=' . $cover_image_id,
        '/photo_img.php?id=' . $cover_image_id,
        'photo_img.php?id=' . $cover_image_id,
    ]));

    $working = $body;
    foreach ($variants as $variant) {
        if ($variant === '') continue;
        $pattern = '/\s*\[img\]\s*(?:https?:\/\/[^\s\]]+)?' . preg_quote($variant, '/') . '(?:[^\s\]]*)?\s*\[\/img\]\s*/i';
        $new_body = preg_replace($pattern, "\n", $working);
        if ($new_body !== null && $new_body !== $working) {
            $working = $new_body;
        }

        $decoded = html_entity_decode($working, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $html_pattern = '/\s*<img\b[^>]*\bsrc\s*=\s*(?:["\']?)' . preg_quote($variant, '/') . '(?:["\']?)[^>]*>\s*/i';
        $decoded_new = preg_replace($html_pattern, "\n", $decoded);
        if ($decoded_new !== null && $decoded_new !== $decoded) {
            $working = $decoded_new;
        }
    }

    return $working;
}
}

if (!function_exists('_article_hydrate')) {
function _article_hydrate(?array $row): ?array {
    if (!$row) return null;
    $pdo = db_connect();
    $stmt = $pdo->prepare("
        SELECT ui.id, ui.user_id, ui.filename, ui.publish_date, ui.tags, ui.deleted_at, ai.sort_order
        FROM article_images ai
        JOIN user_images ui ON ui.id = ai.image_id
        WHERE ai.article_id = ? AND ui.deleted_at IS NULL
        ORDER BY ai.sort_order ASC, ai.id ASC
    ");
    $stmt->execute([(int)$row['id']]);
    $row['images'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $row['body'] = article_strip_cover_image_from_body((string)($row['body'] ?? ''), (int)($row['cover_image_id'] ?? 0));
    return $row;
}
}

if (!function_exists('get_article')) {
function get_article(int $id): ?array {
    if ($id <= 0) return null;
    if (!ensure_articles_table()) return null;
    $pdo = db_connect();
    $stmt = $pdo->prepare('SELECT * FROM articles WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? _article_hydrate($row) : null;
}
}

if (!function_exists('get_article_for_post')) {
function get_article_for_post($post_id): ?array {
    $post_id = (int)$post_id;
    if ($post_id <= 0) return null;
    if (!ensure_articles_table()) return null;
    $pdo = db_connect();
    try {
        $stmt = $pdo->prepare('SELECT * FROM articles WHERE post_id = ? LIMIT 1');
        $stmt->execute([$post_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        error_log('get_article_for_post: ' . $e->getMessage());
        return null;
    }
}
}

if (!function_exists('get_article_for_group_post')) {
function get_article_for_group_post($group_post_id): ?array {
    $group_post_id = (int)$group_post_id;
    if ($group_post_id <= 0) return null;
    if (!ensure_articles_table()) return null;
    $pdo = db_connect();
    try {
        $stmt = $pdo->prepare('SELECT * FROM articles WHERE group_post_id = ? LIMIT 1');
        $stmt->execute([$group_post_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        error_log('get_article_for_group_post: ' . $e->getMessage());
        return null;
    }
}
}

if (!function_exists('batch_get_articles_for_posts')) {
function batch_get_articles_for_posts(array $post_ids): array {
    $post_ids = array_values(array_filter(array_map('intval', $post_ids)));
    if (empty($post_ids)) return [];
    if (!ensure_articles_table()) return [];
    $pdo = db_connect();
    try {
        $ph = implode(',', array_fill(0, count($post_ids), '?'));
        $stmt = $pdo->prepare("SELECT * FROM articles WHERE post_id IN ($ph)");
        $stmt->execute($post_ids);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!empty($row['post_id'])) {
                $map[(int)$row['post_id']] = $row;
            }
        }
        return $map;
    } catch (Throwable $e) {
        error_log('batch_get_articles_for_posts: ' . $e->getMessage());
        return [];
    }
}
}

if (!function_exists('batch_get_articles_for_group_posts')) {
function batch_get_articles_for_group_posts(array $group_post_ids): array {
    $group_post_ids = array_values(array_filter(array_map('intval', $group_post_ids)));
    if (empty($group_post_ids)) return [];
    if (!ensure_articles_table()) return [];
    $pdo = db_connect();
    try {
        $ph = implode(',', array_fill(0, count($group_post_ids), '?'));
        $stmt = $pdo->prepare("SELECT * FROM articles WHERE group_post_id IN ($ph)");
        $stmt->execute($group_post_ids);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!empty($row['group_post_id'])) {
                $map[(int)$row['group_post_id']] = $row;
            }
        }
        return $map;
    } catch (Throwable $e) {
        error_log('batch_get_articles_for_group_posts: ' . $e->getMessage());
        return [];
    }
}
}

if (!function_exists('create_article')) {
/**
 * @param int[] $image_ids already-inserted user_images ids, first is the cover
 */
function create_article(int $user_id, string $title, string $subtitle, string $body, $post_id = null, $group_post_id = null, array $image_ids = [], string $kind = 'gunluk'): array {
    if (function_exists('is_user_creation_restricted') && is_user_creation_restricted($user_id)) {
        return ['error' => 'rookie_restricted'];
    }
    $fields = article_normalize_fields($title, $subtitle, $body, $kind);
    if (!empty($fields['errors'])) {
        return ['error' => 'invalid', 'message' => $fields['errors'][0], 'errors' => $fields['errors']];
    }
    if (!$post_id && !$group_post_id) {
        return ['error' => 'missing_post'];
    }
    if (!ensure_articles_table()) {
        return ['error' => 'db_error', 'message' => 'articles table unavailable'];
    }
    $image_ids = array_values(array_unique(array_filter(array_map('intval', $image_ids))));
    if (count($image_ids) > ARTICLE_IMAGE_MAX) {
        return ['error' => 'too_many_images'];
    }
    $fields['body'] = article_strip_cover_image_from_body($fields['body'], $image_ids[0] ?? null);
    $pdo = db_connect();
    $own_tx = !$pdo->inTransaction();
    try {
        if ($own_tx) $pdo->beginTransaction();
        $slug = _article_unique_slug($pdo, $fields['kind'], $fields['title']);
        $cover = $image_ids[0] ?? null;
        $stmt = $pdo->prepare("
            INSERT INTO articles (user_id, post_id, group_post_id, kind, title, subtitle, body, slug, cover_image_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $user_id,
            $post_id ? (int)$post_id : null,
            $group_post_id ? (int)$group_post_id : null,
            $fields['kind'],
            $fields['title'],
            $fields['subtitle'],
            $fields['body'],
            $slug,
            $cover,
        ]);
        $article_id = (int)$pdo->lastInsertId();
        if (!empty($image_ids)) {
            $link = $pdo->prepare('INSERT INTO article_images (article_id, image_id, sort_order) VALUES (?, ?, ?)');
            foreach ($image_ids as $i => $image_id) {
                $link->execute([$article_id, $image_id, $i]);
            }
        }
        if ($own_tx) $pdo->commit();
        return ['id' => $article_id, 'slug' => $slug];
    } catch (Throwable $e) {
        if ($own_tx && $pdo->inTransaction()) $pdo->rollBack();
        error_log('create_article: ' . $e->getMessage());
        return ['error' => 'db_error', 'message' => $e->getMessage()];
    }
}
}

if (!function_exists('update_article')) {
function update_article(int $user_id, int $article_id, string $title, string $subtitle, string $body, ?array $image_ids = null, ?array $mention_confirmation = null): array {
    if ($article_id <= 0) return ['error' => 'not_found'];
    if (!ensure_articles_table()) return ['error' => 'db_error'];
    $pdo = db_connect();
    $stmt = $pdo->prepare('SELECT * FROM articles WHERE id = ? LIMIT 1');
    $stmt->execute([$article_id]);
    $article = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$article) return ['error' => 'not_found'];
    $is_admin = function_exists('is_admin') && is_admin();
    if ((int)$article['user_id'] !== $user_id && !$is_admin) {
        return ['error' => 'forbidden'];
    }
    $fields = article_normalize_fields($title, $subtitle, $body, (string)$article['kind']);
    if (!empty($fields['errors'])) {
        return ['error' => 'invalid', 'message' => $fields['errors'][0], 'errors' => $fields['errors']];
    }
    if ($image_ids !== null) {
        $image_ids = array_values(array_unique(array_filter(array_map('intval', $image_ids))));
        if (count($image_ids) > ARTICLE_IMAGE_MAX) {
            return ['error' => 'too_many_images'];
        }
    }
    $cover = $article['cover_image_id'];
    if ($image_ids !== null) {
        $cover = $image_ids[0] ?? null;
    }
    $fields['body'] = article_strip_cover_image_from_body($fields['body'], $cover);
    $excerpt = article_excerpt($fields['title'], $fields['body']);
    if (function_exists('censor_bad_words')) {
        $excerpt = censor_bad_words($excerpt)['clean'];
    }
    if (mention_resolution_enabled() && $mention_confirmation === null) {
        error_log('update_article: mention confirmation was not supplied');
        return ['error' => 'mention_confirmation_required'];
    }
    if ($mention_confirmation !== null
        && (!isset($mention_confirmation['text'], $mention_confirmation['mentions'])
            || !is_array($mention_confirmation['mentions'])
            || $mention_confirmation['text'] !== $excerpt)) {
        error_log('update_article: content changed after mention confirmation');
        return ['error' => 'mention_confirmation_stale'];
    }
    $own_tx = !$pdo->inTransaction();
    try {
        if ($own_tx) $pdo->beginTransaction();
        $slug = _article_unique_slug($pdo, $fields['kind'], $fields['title'], $article_id);
        $cover = $article['cover_image_id'];
        if ($image_ids !== null) {
            $cover = $image_ids[0] ?? null;
        }
        $upd = $pdo->prepare('UPDATE articles SET title = ?, subtitle = ?, body = ?, slug = ?, cover_image_id = ?, updated_at = NOW() WHERE id = ?');
        $upd->execute([$fields['title'], $fields['subtitle'], $fields['body'], $slug, $cover, $article_id]);

        if (!empty($article['post_id'])) {
            $pdo->prepare('UPDATE posts SET content = ?, image_id = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$excerpt, $cover, (int)$article['post_id']]);
            if ($mention_confirmation !== null) {
                save_mention_resolution($pdo, 'post', (int)$article['post_id'], $excerpt, $mention_confirmation['mentions']);
            }
            $pdo->prepare('UPDATE user_images SET post_id = NULL WHERE post_id = ?')->execute([(int)$article['post_id']]);
            if ($cover) {
                $pdo->prepare('UPDATE user_images SET post_id = ? WHERE id = ?')->execute([(int)$article['post_id'], $cover]);
            }
        } elseif (!empty($article['group_post_id'])) {
            $pdo->prepare('UPDATE group_posts SET content = ?, image_id = ? WHERE id = ?')
                ->execute([$excerpt, $cover, (int)$article['group_post_id']]);
            if ($mention_confirmation !== null) {
                save_mention_resolution($pdo, 'group_post', (int)$article['group_post_id'], $excerpt, $mention_confirmation['mentions']);
            }
            $pdo->prepare('UPDATE user_images SET group_post_id = NULL WHERE group_post_id = ?')->execute([(int)$article['group_post_id']]);
            if ($cover) {
                $pdo->prepare('UPDATE user_images SET group_post_id = ? WHERE id = ?')->execute([(int)$article['group_post_id'], $cover]);
            }
        }
        if ($image_ids !== null) {
            $pdo->prepare('DELETE FROM article_images WHERE article_id = ?')->execute([$article_id]);
            if (!empty($image_ids)) {
                $link = $pdo->prepare('INSERT INTO article_images (article_id, image_id, sort_order) VALUES (?, ?, ?)');
                foreach ($image_ids as $i => $image_id) {
                    $link->execute([$article_id, $image_id, $i]);
                }
            }
        }
        if ($own_tx) $pdo->commit();
        return ['id' => $article_id, 'slug' => $slug];
    } catch (Throwable $e) {
        if ($own_tx && $pdo->inTransaction()) $pdo->rollBack();
        error_log('update_article: ' . $e->getMessage());
        return ['error' => 'db_error', 'message' => $e->getMessage()];
    }
}
}

if (!function_exists('article_store_uploaded_images')) {
/**
 * Validate and store uploaded article images using the same JPEG/PNG rules as photo upload.
 * Does not create a photo post. Returns ['ids' => int[]] or ['error' => ..., 'message' => ...].
 *
 * @param array $files a $_FILES entry with name="image[]" (or a single file entry)
 * @param int[] $keep_ids images already attached that should remain
 */
function article_store_uploaded_images(int $user_id, array $files, array $keep_ids = []): array {
    $keep_ids = array_values(array_unique(array_filter(array_map('intval', $keep_ids))));
    $items = _article_normalize_files($files);
    if (empty($items) && empty($keep_ids)) {
        return ['ids' => []];
    }
    if (count($keep_ids) + count($items) > ARTICLE_IMAGE_MAX) {
        return ['error' => 'too_many_images', 'message' => 'Bir günlüğe en fazla ' . ARTICLE_IMAGE_MAX . ' görsel eklenebilir.'];
    }

    $is_premium = function_exists('is_user_premium') && is_user_premium($user_id);
    $is_admin = function_exists('is_admin') && is_admin();
    $free_limit = 10;
    if (!$is_premium && !$is_admin && !empty($items)) {
        $pdo = db_connect();
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM user_images WHERE user_id = ? AND deleted_at IS NULL');
        $cnt->execute([$user_id]);
        $current = (int)$cnt->fetchColumn();
        if ($current + count($items) > $free_limit) {
            return ['error' => 'photo_limit', 'message' => $free_limit . ' fotoğraf limitine ulaştınız. Daha fazla yüklemek için premium üye olun.'];
        }
    }

    $stored = [];
    $ids = $keep_ids;
    try {
        foreach ($items as $item) {
            $saved = _article_save_one_image($user_id, $item);
            if (!empty($saved['error'])) {
                _article_rollback_saved_files($stored);
                return $saved;
            }
            $stored[] = $saved;
            $ids[] = (int)$saved['id'];
        }
        return ['ids' => $ids];
    } catch (Throwable $e) {
        _article_rollback_saved_files($stored);
        error_log('article_store_uploaded_images: ' . $e->getMessage());
        return ['error' => 'db_error', 'message' => 'Görseller kaydedilemedi.'];
    }
}
}

if (!function_exists('_article_normalize_files')) {
function _article_normalize_files(array $files): array {
    if (empty($files) || !isset($files['name'])) return [];
    $out = [];
    if (is_array($files['name'])) {
        $n = count($files['name']);
        for ($i = 0; $i < $n; $i++) {
            $err = (int)($files['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($err === UPLOAD_ERR_NO_FILE) continue;
            $out[] = [
                'name' => (string)($files['name'][$i] ?? ''),
                'type' => (string)($files['type'][$i] ?? ''),
                'tmp_name' => (string)($files['tmp_name'][$i] ?? ''),
                'error' => $err,
                'size' => (int)($files['size'][$i] ?? 0),
            ];
        }
        return $out;
    }
    $err = (int)($files['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) return [];
    return [[
        'name' => (string)($files['name'] ?? ''),
        'type' => (string)($files['type'] ?? ''),
        'tmp_name' => (string)($files['tmp_name'] ?? ''),
        'error' => $err,
        'size' => (int)($files['size'] ?? 0),
    ]];
}
}

if (!function_exists('_article_save_one_image')) {
function _article_save_one_image(int $user_id, array $file): array {
    $max_bytes = 8 * 1024 * 1024;
    $max_side = 10000;
    $max_pixels = 25000000;
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $err = (int)$file['error'];
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            return ['error' => 'too_large', 'message' => 'Dosya boyutu çok büyük (maksimum 8 MB).'];
        }
        return ['error' => 'upload', 'message' => 'Görsel yüklenemedi. Lütfen tekrar deneyin.'];
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    $orig = (string)($file['name'] ?? 'photo');
    $size = (int)($file['size'] ?? 0);
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['error' => 'upload', 'message' => 'Lütfen bir görsel dosyası seçin.'];
    }
    if ($size <= 0 || $size > $max_bytes) {
        return ['error' => 'too_large', 'message' => 'Dosya boyutu çok büyük (maksimum 8 MB).'];
    }
    if (function_exists('_photo_check_magic_bytes')) {
        $magic_ok = _photo_check_magic_bytes($tmp);
    } else {
        $magic_ok = _article_magic_ok($tmp);
    }
    if (!$magic_ok) {
        return ['error' => 'bad_image', 'message' => 'Bu dosya geçerli bir fotoğraf değildir.'];
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? (string)finfo_file($finfo, $tmp) : '';
    unset($finfo);
    if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
        return ['error' => 'bad_type', 'message' => 'Yalnızca JPEG veya PNG formatındaki görseller kabul edilir.'];
    }
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
        return ['error' => 'bad_ext', 'message' => 'Geçersiz dosya uzantısı. Yalnızca .jpg, .jpeg veya .png kabul edilir.'];
    }
    $ext = $mime === 'image/png' ? 'png' : 'jpg';
    $dim = @getimagesize($tmp);
    if (!$dim || empty($dim[0]) || empty($dim[1])) {
        return ['error' => 'bad_image', 'message' => 'Görsel boyutları okunamadı.'];
    }
    $w = (int)$dim[0];
    $h = (int)$dim[1];
    if ($w > $max_side || $h > $max_side || ($w * $h) > $max_pixels) {
        return ['error' => 'too_large', 'message' => 'Görsel çözünürlüğü çok yüksek.'];
    }
    if (function_exists('_photo_reencode')) {
        $re_ok = _photo_reencode($tmp, $mime);
    } else {
        $re_ok = _article_reencode($tmp, $mime);
    }
    if (!$re_ok) {
        return ['error' => 'reencode', 'message' => 'Görsel işlenemedi. Lütfen farklı bir JPEG veya PNG deneyin.'];
    }
    if (!function_exists('exec') && !function_exists('proc_open')) {
        return ['error' => 'scan', 'message' => 'Güvenlik taraması şu anda kullanılamıyor. Lütfen daha sonra tekrar deneyin.'];
    }
    $scan = function_exists('_photo_clamav_scan')
        ? _photo_clamav_scan($tmp)
        : _article_clamav_scan($tmp);
    if (!empty($scan['infected'])) {
        @unlink($tmp);
        return ['error' => 'scan', 'message' => 'Yüklenen dosya zararlı yazılım içerdiği için reddedildi.'];
    }
    if (!empty($scan['timed_out'])) {
        return ['error' => 'scan', 'message' => 'Güvenlik taraması zaman aşımına uğradı. Lütfen daha sonra tekrar deneyin.'];
    }
    if (empty($scan['scanned'])) {
        return ['error' => 'scan', 'message' => 'Güvenlik taraması şu anda kullanılamıyor. Lütfen daha sonra tekrar deneyin.'];
    }

    $user_hash = hash('sha256', 'mevzuat_photo_' . $user_id);
    $dir = dirname(__DIR__) . '/users/' . $user_hash . '/photos';
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        return ['error' => 'storage', 'message' => 'Görsel klasörü oluşturulamadı.'];
    }
    $safe = bin2hex(random_bytes(16)) . '.' . $ext;
    $dest = $dir . '/' . $safe;
    if (!move_uploaded_file($tmp, $dest)) {
        return ['error' => 'storage', 'message' => 'Görsel kaydedilemedi.'];
    }
    @chmod($dest, 0640);

    $pdo = db_connect();
    $ins = $pdo->prepare("
        INSERT INTO user_images (user_id, filename, original_filename, source_type, publish_date, tags, licence)
        VALUES (?, ?, ?, 'camera', ?, NULL, ?)
    ");
    $ins->execute([$user_id, $safe, mb_substr(basename($orig), 0, 180, 'UTF-8'), date('Y-m-d'), 'Mevzuat Raporu']);
    return ['id' => (int)$pdo->lastInsertId(), 'path' => $dest];
}
}

if (!function_exists('_article_magic_ok')) {
function _article_magic_ok(string $path): bool {
    $fh = @fopen($path, 'rb');
    if (!$fh) return false;
    $header = (string)fread($fh, 12);
    fclose($fh);
    return strncmp($header, "\xFF\xD8\xFF", 3) === 0 || strncmp($header, "\x89PNG\r\n\x1A\n", 8) === 0;
}
}

if (!function_exists('_article_reencode')) {
function _article_reencode(string $path, string $mime): bool {
    if (!extension_loaded('gd')) return false;
    if ($mime === 'image/jpeg') {
        $img = @imagecreatefromjpeg($path);
        if (!$img) return false;
        $ok = (bool)imagejpeg($img, $path, 92);
        imagedestroy($img);
        return $ok;
    }
    if ($mime === 'image/png') {
        $img = @imagecreatefrompng($path);
        if (!$img) return false;
        imagesavealpha($img, true);
        $ok = (bool)imagepng($img, $path, 6);
        imagedestroy($img);
        return $ok;
    }
    return false;
}
}

if (!function_exists('_article_exec_timeout')) {
function _article_exec_timeout(string $cmd, int $timeout_sec, array &$output, int &$rc): void {
    $output = [];
    $rc = -1;
    $timeout_sec = max(1, $timeout_sec);

    $timeout_bin = null;
    foreach (['/usr/bin/timeout', '/bin/timeout'] as $cand) {
        if (is_executable($cand)) {
            $timeout_bin = $cand;
            break;
        }
    }

    if ($timeout_bin !== null) {
        $full = escapeshellarg($timeout_bin) . ' ' . (int)$timeout_sec . ' ' . $cmd;
        exec($full . ' 2>&1', $output, $rc);
        return;
    }

    if (!function_exists('proc_open')) {
        exec($cmd . ' 2>&1', $output, $rc);
        return;
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = @proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($process)) return;

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $start = microtime(true);
    $timed_out = false;
    while (true) {
        $status = proc_get_status($process);
        $chunk1 = stream_get_contents($pipes[1]);
        $chunk2 = stream_get_contents($pipes[2]);
        if ($chunk1 !== false && $chunk1 !== '') $stdout .= $chunk1;
        if ($chunk2 !== false && $chunk2 !== '') $stdout .= $chunk2;
        if (!$status['running']) {
            $rc = (int)$status['exitcode'];
            break;
        }
        if ((microtime(true) - $start) >= $timeout_sec) {
            $timed_out = true;
            @proc_terminate($process, 9);
            $rc = 124;
            break;
        }
        usleep(100000);
    }

    $chunk1 = stream_get_contents($pipes[1]);
    $chunk2 = stream_get_contents($pipes[2]);
    if ($chunk1 !== false && $chunk1 !== '') $stdout .= $chunk1;
    if ($chunk2 !== false && $chunk2 !== '') $stdout .= $chunk2;
    fclose($pipes[1]);
    fclose($pipes[2]);
    $close_rc = proc_close($process);
    if (!$timed_out && $rc < 0) $rc = (int)$close_rc;

    $stdout = trim($stdout);
    if ($stdout === '') {
        $output = [];
    } else {
        $parts = preg_split("/\r\n|\n|\r/", $stdout);
        $output = is_array($parts) ? $parts : [$stdout];
    }
}
}

if (!function_exists('_article_clamav_scan')) {
function _article_clamav_scan(string $path): array {
    $result = [
        'scanned' => false,
        'infected' => false,
        'timed_out' => false,
        'rc' => -1,
        'engine' => '',
    ];
    if ($path === '' || !is_file($path)) return $result;

    $candidates = [];
    if (is_file('/usr/bin/clamdscan') && is_executable('/usr/bin/clamdscan')) {
        $candidates[] = [
            'bin' => '/usr/bin/clamdscan',
            'args' => '--fdpass --no-summary',
            'timeout' => 5,
            'engine' => 'clamdscan',
        ];
    }
    if (is_file('/usr/bin/clamscan') && is_executable('/usr/bin/clamscan')) {
        $candidates[] = [
            'bin' => '/usr/bin/clamscan',
            'args' => '--no-summary',
            'timeout' => 10,
            'engine' => 'clamscan',
        ];
    }

    foreach ($candidates as $cand) {
        $cmd = escapeshellarg($cand['bin']) . ' ' . $cand['args'] . ' ' . escapeshellarg($path);
        $out = [];
        $rc = -1;
        _article_exec_timeout($cmd, (int)$cand['timeout'], $out, $rc);
        $result['rc'] = $rc;
        $result['engine'] = $cand['engine'];

        if ($rc === 124) {
            $result['timed_out'] = true;
            if ($cand['engine'] === 'clamdscan') continue;
            return $result;
        }
        if ($rc === 0 || $rc === 1) {
            $result['scanned'] = true;
            $result['infected'] = ($rc === 1);
            return $result;
        }
    }
    return $result;
}
}

if (!function_exists('_article_rollback_saved_files')) {
function _article_rollback_saved_files(array $stored): void {
    if (empty($stored)) return;
    $pdo = db_connect();
    $del = $pdo->prepare('UPDATE user_images SET deleted_at = NOW() WHERE id = ?');
    foreach ($stored as $row) {
        if (!empty($row['id'])) {
            try { $del->execute([(int)$row['id']]); } catch (Throwable $e) {}
        }
        if (!empty($row['path']) && is_file($row['path'])) {
            @unlink($row['path']);
        }
    }
}
}

if (!function_exists('article_append_marker')) {
function article_append_marker(string $body, string $insert_type, array $fields = []): string {
    if ($insert_type === 'tag') {
        $term = trim((string)($fields['tag_term'] ?? 'etiket'));
        if ($term === '') $term = 'etiket';
        return function_exists('insert_tag_into_text')
            ? insert_tag_into_text($body, $term)
            : rtrim($body) . ' #' . ltrim($term, '#') . ' ';
    }
    if ($insert_type === 'heading') {
        return rtrim($body) . "\n[h2]Başlık[/h2]\n";
    }
    if ($insert_type === 'spoiler') {
        $inner = trim((string)($fields['spoiler_text'] ?? 'Gizli içerik'));
        if ($inner === '') $inner = 'Gizli içerik';
        return rtrim($body) . "\n[ekstra=Ekstra]" . $inner . "[/ekstra]\n";
    }
    if ($insert_type === 'kod') {
        $lang = preg_replace('/[^A-Za-z0-9_+-]/', '', (string)($fields['code_lang'] ?? ''));
        $code = (string)($fields['code_text'] ?? '...kod buraya...');
        return rtrim($body) . "\n[kod" . ($lang !== '' ? '=' . $lang : '') . ']' . $code . "[/kod]\n";
    }
    if ($insert_type === 'link') {
        $url = trim((string)($fields['link_url'] ?? 'https://example.com'));
        $text = trim((string)($fields['link_text'] ?? 'link metni'));
        if ($url === '') $url = 'https://example.com';
        return rtrim($body) . ' [link url="' . $url . '"]' . $text . '[/link] ';
    }
    return $body;
}
}
