<?php
/** Run: php tools/test_profile_pagination.php. Uses only an in-memory SQLite fixture. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

set_error_handler(function($severity, $message, $file, $line) {
    if (error_reporting() & $severity) throw new ErrorException($message, 0, $severity, $file, $line);
    return false;
});

function check(bool $result, string $label): void {
    if (!$result) throw new RuntimeException('FAIL: ' . $label);
    echo "PASS: $label\n";
}

class ProfileFixturePDO extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $GLOBALS['queries'][] = $query;
        return parent::prepare($query, $options);
    }
}
$queries = [];
$pdo = new ProfileFixturePDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->sqliteCreateFunction('UTC_TIMESTAMP', fn() => '2026-11-16 00:00:00');
function db_connect() { return $GLOBALS['pdo']; }
function query($sql, $params = []) {
    $sql = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $sql);
    if (str_starts_with($sql, 'SHOW COLUMNS') || str_starts_with($sql, 'SHOW INDEX')) $sql = 'SELECT 1';
    $stmt = db_connect()->prepare($sql);
    foreach (array_values($params) as $index => $value) {
        $stmt->bindValue($index + 1, $value, is_int($value) ? PDO::PARAM_INT : ($value === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
    }
    $stmt->execute();
    return $stmt;
}
function get_user($id) { return query('SELECT * FROM users WHERE id = ?', [$id])->fetch(PDO::FETCH_ASSOC); }
function get_current_user_id() { return $GLOBALS['viewer'] ?? null; }
function is_admin() { return in_array(get_current_user_id(), [9, 10], true); }
function ensure_articles_table() { return true; }
function batch_get_images_for_posts(array $ids): array { return []; }
function favorites_table_exists() { return true; }
function get_test_by_id($id) { return ['id' => $id]; }

$schema = [
    'users (id INTEGER PRIMARY KEY, username TEXT, role TEXT, is_premium INTEGER DEFAULT 0, deleted_at TEXT)',
    'posts (id INTEGER PRIMARY KEY, user_id INTEGER, parent_id INTEGER, content TEXT, created_at TEXT, scheduled_at TEXT, deleted_at TEXT, updated_at TEXT)',
    'likes (post_id INTEGER, user_id INTEGER)',
    'post_edits (post_id INTEGER)',
    'groups_table (id INTEGER PRIMARY KEY, name TEXT, slug TEXT, is_private INTEGER)',
    'group_members (group_id INTEGER, user_id INTEGER)',
    'group_posts (id INTEGER PRIMARY KEY, group_id INTEGER, user_id INTEGER, content TEXT, created_at TEXT, scheduled_at TEXT, deleted_at TEXT, image_id INTEGER, updated_at TEXT)',
    'user_images (id INTEGER PRIMARY KEY, filename TEXT, publish_date TEXT, tags TEXT, user_id INTEGER)',
    'group_post_likes (post_id INTEGER, user_id INTEGER)',
    'group_post_comments (post_id INTEGER)',
    'group_post_edits (post_id INTEGER)',
    'events (id INTEGER PRIMARY KEY, title TEXT)',
    'events_comments (id INTEGER PRIMARY KEY, user_id INTEGER, event_id INTEGER, parent_id INTEGER, created_at TEXT, deleted_at TEXT)',
    'polls (id INTEGER PRIMARY KEY, post_id INTEGER, group_post_id INTEGER)',
    'poll_options (id INTEGER PRIMARY KEY, poll_id INTEGER, text TEXT, votes_count INTEGER)',
    'poll_votes (poll_id INTEGER, option_id INTEGER, user_id INTEGER)',
    'post_tests (post_id INTEGER, group_post_id INTEGER, test_id INTEGER)',
    'tests (id INTEGER PRIMARY KEY)',
    'articles (id INTEGER PRIMARY KEY, post_id INTEGER, group_post_id INTEGER)',
    'favorites (user_id INTEGER, post_id INTEGER)',
    'badges (id INTEGER PRIMARY KEY, name TEXT, slug TEXT UNIQUE, description TEXT, min_likes INTEGER)',
];
foreach ($schema as $table) $pdo->exec('CREATE TABLE ' . $table);
$pdo->exec("INSERT INTO users (id, username, role) VALUES (7, 'author', 'member'), (8, 'reader', 'member'), (9, 'admin', 'admin'), (10, 'rbac-admin', 'member')");
$pdo->exec("INSERT INTO groups_table VALUES (1, 'Public', 'public', 0), (2, 'Private', 'private', 1)");
$pdo->exec('INSERT INTO group_members VALUES (2, 7), (2, 8)');
$pdo->exec("INSERT INTO events VALUES (1, 'Event')");
for ($id = 1; $id <= 27; $id++) {
    $pdo->exec("INSERT INTO posts (id, user_id, content, created_at) VALUES ($id, 7, 'Post', '2026-01-01 12:00:00')");
}
for ($id = 1; $id <= 13; $id++) {
    $pdo->exec("INSERT INTO group_posts (id, group_id, user_id, content, created_at) VALUES ($id, 1, 7, 'Group post', '2026-01-01 12:00:00')");
}
for ($id = 1; $id <= 5; $id++) {
    $pdo->exec("INSERT INTO events_comments (id, user_id, event_id, created_at) VALUES ($id, 7, 1, '2026-01-01 12:00:00')");
}
$pdo->exec("INSERT INTO posts (id, user_id, created_at, scheduled_at) VALUES (100, 7, '2026-01-02', '2099-01-01')");
$pdo->exec("INSERT INTO posts (id, user_id, created_at, deleted_at) VALUES (101, 7, '2026-01-02', '2026-01-03')");
$pdo->exec("INSERT INTO posts (id, user_id, parent_id, created_at) VALUES (102, 7, 1, '2026-01-02')");
$pdo->exec("INSERT INTO posts (id, user_id, created_at) VALUES (103, 8, '2026-01-02')");
$pdo->exec("INSERT INTO group_posts (id, group_id, user_id, created_at, scheduled_at) VALUES (100, 1, 7, '2026-01-02', '2099-01-01'), (15, 2, 7, '2026-01-02', '2099-01-01')");
$pdo->exec("INSERT INTO group_posts (id, group_id, user_id, created_at) VALUES (14, 2, 7, '2026-01-02')");
$pdo->exec("INSERT INTO group_posts (id, group_id, user_id, created_at, deleted_at) VALUES (101, 1, 7, '2026-01-02', '2026-01-03')");
$pdo->exec('INSERT INTO polls VALUES (301, NULL, 1)');
$pdo->exec("INSERT INTO poll_options VALUES (901, 301, 'Answer', 2)");
$pdo->exec('INSERT INTO poll_votes VALUES (301, 901, 7)');
$pdo->exec('INSERT INTO tests VALUES (501), (502)');
$pdo->exec('INSERT INTO post_tests VALUES (1, NULL, 501), (NULL, 1, 502)');
$pdo->exec('INSERT INTO articles VALUES (601, 2, NULL), (602, NULL, 2)');
$pdo->exec('INSERT INTO favorites VALUES (7, 1)');
$pdo->exec('INSERT INTO post_edits VALUES (1)');
$pdo->exec('INSERT INTO group_post_edits VALUES (1)');
require __DIR__ . '/../modules/posts.php';
require __DIR__ . '/../modules/profile_feed.php';
require __DIR__ . '/../modules/articles.php';
require __DIR__ . '/../modules/badges.php';
require __DIR__ . '/../includes/functions_legacy.php';

function feed_keys(array $items): array { return array_map(fn($p) => $p['_type'] . ':' . $p['id'], $items); }
foreach ([null => 45, 7 => 49, 8 => 46, 9 => 49, 10 => 49] as $viewer => $expected_total) {
    $viewer = $viewer === '' ? null : (int)$viewer;
    $GLOBALS['viewer'] = $viewer;
    $seen = [];
    for ($page = 1; $page <= 3; $page++) {
        $result = get_profile_feed_paginated(7, $viewer, $page);
        check(count($result['posts']) <= 20 && $result['total'] === $expected_total, "Viewer " . ($viewer ?? 'guest') . " page $page is bounded with the correct visible total");
        check($result['has_prev'] === ($page > 1) && $result['has_next'] === ($page < 3), 'Pagination controls follow actual page boundaries');
        $seen = array_merge($seen, feed_keys($result['posts']));
    }
    check(count($seen) === $expected_total && count(array_unique($seen)) === $expected_total, 'Equal timestamps and colliding IDs across content types never skip or duplicate posts');
    check(!in_array('post:101', $seen) && !in_array('post:102', $seen) && !in_array('post:103', $seen) && !in_array('group_post:101', $seen), 'Deleted items, replies and other authors are excluded');
}
$GLOBALS['viewer'] = 7;
$page = get_profile_feed_paginated(7, 7, 2);
$last_page = get_profile_feed_paginated(7, 7, 3);
$cards = array_merge($page['posts'], $last_page['posts']);
$items = array_combine(feed_keys($cards), $cards);
check($items['post:1']['test']['id'] === 501 && $items['group_post:1']['test']['id'] === 502, 'Normal and group test associations stay separate');
check($items['post:1']['has_edits'] && $items['group_post:1']['has_edits'] && $items['post:1']['user_has_favorited'], 'Batched cards retain edit and favorite state');
check($items['group_post:1']['poll']['options'][0]['text'] === 'Answer' && $items['group_post:1']['poll']['user_vote'] === 901, 'Group poll options and current votes are preserved');
check($items['post:2']['article']['id'] === 601 && $items['group_post:2']['article']['id'] === 602, 'Articles remain associated with the right content type');
check(array_key_exists('test', $items['post:3']) && $items['post:3']['test'] === null, 'Absent tests are explicitly preloaded as null');
$queries = [];
get_user_group_posts(7, 50, 7, [4, 5]);
$small_count = count($queries);
$queries = [];
get_user_group_posts(7, 50, 7, range(4, 13));
check(count($queries) === $small_count && $small_count === 4, 'Group attachment query count stays constant as the feed grows');
check(get_profile_feed_paginated(7, null, PHP_INT_MAX)['page'] === 3, 'Oversized page requests clamp safely to the last page');
check(get_profile_feed_paginated(8, null)['total'] === 1, 'Small profiles do not load unrelated authors');
$pdo->exec('DELETE FROM posts WHERE user_id = 8');
$empty = get_profile_feed_paginated(8, null);
check($empty['posts'] === [] && !$empty['has_prev'] && !$empty['has_next'], 'Empty profiles do not issue unbounded hydration queries');

$queries = [];
ensure_user_profile_image_column();
ensure_user_slug_column();
for ($i = 0; $i < 20; $i++) {
    ensure_user_profile_image_column();
    ensure_user_slug_column();
}
check(count($queries) === 3, 'User column/index checks run only once per request');
seed_default_badges();
$queries = [];
seed_default_badges();
check(count($queries) === 1 && str_starts_with($queries[0], 'SELECT'), 'Existing default badges cause no bootstrap writes');
$pdo->exec("DELETE FROM badges WHERE slug = 'soz-ustasi'");
$queries = [];
seed_default_badges();
check(count($queries) === 2, 'Missing default badges are still seeded automatically');

$_GET = ['username' => 'name"<tag>', 'slug' => 'slug', 'sid' => 'token&value', 'unrelated' => 'discard'];
function render_pagination(array $profile_pagination): string {
    ob_start();
    require __DIR__ . '/../templates/profile-pagination.php';
    return ob_get_clean();
}
$html = render_pagination(['page' => 1, 'has_prev' => false, 'has_next' => true]);
check(str_contains($html, 'method="get"') && str_contains($html, 'action="#profile-posts"') && str_contains($html, 'name="page" value="2"'), 'Show more is a native GET submission for the next batch');
check(str_contains($html, 'name&quot;&lt;tag&gt;') && str_contains($html, 'token&amp;value') && !str_contains($html, 'unrelated'), 'Profile identity and URL sessions are preserved and escaped');
check(!preg_match('/<script|on(?:click|submit)=/i', $html), 'Pagination works without JavaScript');
check(!str_contains(render_pagination(['page' => 3, 'has_prev' => true, 'has_next' => false]), 'Daha fazla'), 'Last page offers Previous but no Show more');
check(render_pagination(['page' => 1, 'has_prev' => false, 'has_next' => false]) === '', 'Single-page profiles have no unnecessary controls');
