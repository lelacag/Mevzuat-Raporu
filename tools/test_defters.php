<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!isset($pdo) || !$pdo instanceof PDO) {
    require_once __DIR__ . '/../includes/db.php';
}
require_once __DIR__ . '/../modules/community_cards.php';
require_once __DIR__ . '/../modules/defters.php';
putenv('COMMUNITY_CARDS_ENABLED=1');

function check_defter(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function defter_test_state(PDO $pdo, int $user, int $defter): array {
    return defter_user_cards($pdo, $user, $defter)[0];
}
function defter_test_review(PDO $pdo, int $user, ?string $scheduled = null): int {
    $pdo->prepare('INSERT INTO group_posts (group_id, user_id, content, scheduled_at) VALUES (1, ?, ?, ?)')
        ->execute([$user, 'A new review', $scheduled]);
    $id = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO community_card_posts (post_id, card_id, is_review) VALUES (?, 1, 1)')->execute([$id]);
    return $id;
}

// Every table used below shadows the real table for this connection only.
$pdo->exec('CREATE TEMPORARY TABLE users (id INT PRIMARY KEY, deleted_at DATETIME NULL, username VARCHAR(100) NULL)');
$pdo->exec('CREATE TEMPORARY TABLE groups_table (id INT PRIMARY KEY, slug VARCHAR(100), name VARCHAR(100), is_private TINYINT NOT NULL DEFAULT 0)');
$pdo->exec('CREATE TEMPORARY TABLE group_posts (id INT AUTO_INCREMENT PRIMARY KEY, group_id INT, user_id INT, content TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, scheduled_at DATETIME NULL, deleted_at DATETIME NULL)');
foreach (['0018_community_cards.sql', '0021_defters.sql', '0022_community_card_moderation.sql', '0023_defter_rewards.sql'] as $migration) {
    $sql = file_get_contents(__DIR__ . '/../migrations/' . $migration);
    check_defter(is_string($sql), 'Migration must be readable');
    $sql = preg_replace('/^\s*--[^\n]*(?:\n|$)/m', '', $sql);
    $sql = preg_replace('/^\s*FOREIGN KEY[^\n]*\n/m', '', $sql);
    $sql = preg_replace('/,\s*\)/', "\n)", $sql);
    $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $sql);
    foreach (explode(';', $sql) as $statement) {
        if (trim($statement) !== '') $pdo->exec($statement);
    }
}
$pdo->exec("INSERT INTO users (id, deleted_at) VALUES (1, NULL), (2, NULL), (3, NULL), (4, NULL), (5, NULL)");
$pdo->exec("INSERT INTO groups_table VALUES (1, 'film', 'Film', 0), (2, 'private', 'Private', 1)");
$pdo->exec("INSERT INTO community_cards (group_id, user_id, card_type, title, details)
    VALUES (1, 1, 'film', 'Sneakers', '{}'), (2, 1, 'film', 'Private film', '{}'), (1, 1, 'book', 'Book', '{}')");
$oldReview = defter_test_review($pdo, 2);
community_card_set_rating($pdo, 1, 2, 8);
$id = defter_save($pdo, 0, ['title' => 'Film Defteri', 'description' => '', 'card_type' => 'film'], 1);
defter_assign_card($pdo, $id, 1, 0, 1);
check_defter(defter_get($pdo, $id) === null, 'Draft must not be public');
check_defter(defter_user_cards($pdo, 1, $id) === [], 'Draft cards must not be public');
foreach ([2, 3] as $invalidCard) {
    try {
        defter_assign_card($pdo, $id, $invalidCard, 0, 1);
        throw new RuntimeException('Private or mismatched card was assigned');
    } catch (InvalidArgumentException $expected) {
    }
}
try {
    defter_assign_card($pdo, $id, 1, 0, 1);
    throw new RuntimeException('Duplicate assignment was accepted');
} catch (InvalidArgumentException $expected) {
}
defter_change_status($pdo, $id, 'published', 1);
check_defter(defter_test_state($pdo, 1, $id)['collected'], 'Existing publisher earns on publication');
check_defter(!defter_test_state($pdo, 2, $id)['collected'], 'Existing review/rating must not count');
$pdo->prepare('UPDATE group_posts SET content = ? WHERE id = ?')->execute(['Edited historical review', $oldReview]);
community_card_set_rating($pdo, 1, 2, 8);
check_defter(!defter_test_state($pdo, 2, $id)['collected'], 'Editing old review must not qualify, even with new rating');
$review = defter_test_review($pdo, 2);
check_defter(defter_test_state($pdo, 2, $id)['collected'], 'Rating followed by new review earns the card');
community_card_set_rating($pdo, 1, 2, 0);
check_defter(defter_test_state($pdo, 2, $id)['collected'], 'Zero is a valid qualifying rating');
check_defter((int)$pdo->query('SELECT COUNT(*) FROM defter_card_ratings')->fetchColumn() === 1, 'Repeated rating creates no duplicate evidence');
$pdo->prepare('UPDATE group_posts SET deleted_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$review]);
check_defter(!defter_test_state($pdo, 2, $id)['collected'], 'Soft-deleting review removes eligibility');
$secondReview = defter_test_review($pdo, 2);
check_defter(defter_test_state($pdo, 2, $id)['collected'], 'Another valid review retains eligibility');
community_card_remove_rating($pdo, 1, 2);
check_defter(!defter_test_state($pdo, 2, $id)['collected'], 'Removing rating removes eligibility');
community_card_set_rating($pdo, 1, 2, 4);
check_defter(defter_test_state($pdo, 2, $id)['collected'], 'Re-rating while published restores eligibility');
$future = gmdate('Y-m-d H:i:s', time() + 3600);
$scheduled = defter_test_review($pdo, 3, $future);
community_card_set_rating($pdo, 1, 3, 10);
check_defter(!defter_test_state($pdo, 3, $id)['collected'], 'Scheduled review does not earn early');
$pdo->prepare('UPDATE group_posts SET scheduled_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE id = ?')->execute([$scheduled]);
check_defter(defter_test_state($pdo, 3, $id)['collected'], 'Published scheduled review earns without a background job');
$pdo->exec('INSERT INTO defter_revocations (assignment_id, user_id, reason, revoked_by) SELECT id, 2, \'Abuse\', 1 FROM defter_cards');
check_defter(!defter_test_state($pdo, 2, $id)['collected'], 'Admin revocation blocks eligibility');
$pdo->exec('DELETE FROM defter_revocations');
check_defter(defter_test_state($pdo, 2, $id)['collected'], 'Removing revocation re-evaluates eligibility');
$pdo->exec('UPDATE groups_table SET is_private = 1 WHERE id = 1');
check_defter(defter_user_cards($pdo, 1, $id) === [], 'A newly private group must not leak its cards');
$pdo->exec('UPDATE groups_table SET is_private = 0 WHERE id = 1');
$pdo->exec('UPDATE users SET deleted_at = UTC_TIMESTAMP() WHERE id = 1');
check_defter(defter_user_cards($pdo, 2, $id) === [], 'Deleted publishers are excluded');
$pdo->exec('UPDATE users SET deleted_at = NULL WHERE id = 1');
check_defter(defter_card_status(defter_test_state($pdo, 2, $id), false) === 'Toplandı · Değerlendiren', 'Visitors see collected status without incomplete-action details');
check_defter(defter_card_status(defter_test_state($pdo, 4, $id), false) === 'Eksik', 'Visitors do not see missing review/rating details');

$other = defter_save($pdo, 0, ['title' => 'Other', 'description' => '', 'card_type' => 'film'], 1);
defter_assign_card($pdo, $other, 1, 0, 1);
defter_change_status($pdo, $other, 'published', 1);
check_defter(!defter_test_state($pdo, 2, $other)['collected'], 'Same card has independent requirements for each Defter');
community_card_set_rating($pdo, 1, 4, 6);
$pendingAtArchive = defter_test_review($pdo, 5, $future);
community_card_set_rating($pdo, 1, 5, 6);
defter_change_status($pdo, $id, 'archived', 1);
community_card_set_rating($pdo, 1, 2, 6);
check_defter(defter_test_state($pdo, 2, $id)['collected'], 'Updating a retained rating after archive keeps the card');
defter_test_review($pdo, 4);
check_defter(!defter_test_state($pdo, 4, $id)['collected'], 'New review after archive cannot earn, even in the same second');
check_defter(!defter_test_state($pdo, 5, $id)['collected'], 'Scheduled review publishing after archive cannot earn');
community_card_remove_rating($pdo, 1, 2);
community_card_set_rating($pdo, 1, 2, 6);
check_defter(!defter_test_state($pdo, 2, $id)['collected'], 'Removing and re-adding a rating after archive cannot restore eligibility');
$pdo->prepare('DELETE FROM group_posts WHERE id = ?')->execute([$scheduled]);
check_defter(!defter_test_state($pdo, 3, $id)['collected'], 'Hard-deleting review removes archived eligibility');
check_defter(defter_test_state($pdo, 4, $other)['collected'], 'Review and rating qualify independently in a still-published Defter');
$pdo->prepare('DELETE FROM defter_cards WHERE defter_id = ?')->execute([$other]);
defter_assign_card($pdo, $other, 1, 0, 1);
check_defter(!defter_test_state($pdo, 4, $other)['collected'], 'Reassignment resets review and rating eligibility');
check_defter(defter_test_state($pdo, 1, $other)['collected'], 'Publisher earns immediately on assignment to a published Defter');
defter_test_review($pdo, 4);
check_defter(!defter_test_state($pdo, 4, $other)['collected'], 'Review alone cannot earn after reassignment');
community_card_set_rating($pdo, 1, 4, 6);
check_defter(defter_test_state($pdo, 4, $other)['collected'], 'New review followed by new rating earns after reassignment');
check_defter((int)$pdo->query('SELECT COUNT(*) FROM defter_audit_logs')->fetchColumn() >= 7, 'Management actions are audited');
$pdo->exec("INSERT INTO community_cards (id, group_id, user_id, card_type, title, details)
    VALUES (7, 1, 2, 'film', 'Collected Film', '{}')");
defter_assign_card($pdo, $other, 7, 1, 1);

// Render the real user page against the same temporary fixtures, without application bootstrap.
function get_current_user_id() { return 2; }
function get_user($id) { return ['id' => $id, 'username' => 'reviewer', 'is_active' => 1]; }
function get_user_by_username($username) { return $username === 'reviewer' ? get_user(2) : ['id' => 1, 'username' => $username, 'is_active' => 1]; }
function is_admin() { return !empty($GLOBALS['defter_test_admin']); }
function profile_url($username) { return '/profile/' . rawurlencode($username); }
if (!defined('BASE_PATH')) define('BASE_PATH', '');
function defter_test_render(PDO $pdo, array $params): string {
    $_GET = $params;
    $source = file_get_contents(__DIR__ . '/../defters.php');
    $source = str_replace("require_once __DIR__ . '/includes/header.php';", '', $source);
    $source = str_replace("require __DIR__ . '/includes/footer.php';", '', $source);
    $source = str_replace('__DIR__', var_export(dirname(__DIR__), true), $source);
    ob_start();
    try {
        eval('?>' . $source);
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}
$html = defter_test_render($pdo, ['username' => 'reviewer']);
check_defter(str_contains($html, 'Film Defteri') && str_contains($html, 'Other') && str_contains($html, 'Defterlerim'), 'User page lists all published and archived Defters');
$html = defter_test_render($pdo, ['username' => 'reviewer', 'id' => $id]);
check_defter(str_contains($html, 'Sneakers') && str_contains($html, 'Yeni kart kazanımı kapalı'), 'Defter page renders assigned cards and archive status');
check_defter(str_contains($html, 'defter_id=') && str_contains($html, 'defter_username=reviewer'), 'Card links preserve collection navigation context');
$html = defter_test_render($pdo, ['username' => 'reviewer', 'id' => $other, 'filter' => 'collected', 'q' => 'No matching film']);
check_defter(str_contains($html, 'Sneakers') && str_contains($html, 'Collected Film'), 'All assigned cards remain visible, including with old display-filter URLs');
check_defter(str_contains($html, 'is-collected') && str_contains($html, 'is-missing'), 'Collected and missing cards are rendered together with distinct states');
check_defter(str_contains($html, 'Collected Film · Toplandı') && str_contains($html, 'Sneakers · Eksik'), 'Collection state is accessible without relying on colour');
check_defter(!str_contains($html, 'name="filter"') && !str_contains($html, '>Göster<') && !str_contains($html, 'name="q"'), 'Collection page has no display-filter section');
$html = defter_test_render($pdo, ['username' => 'publisher', 'id' => $id]);
check_defter(str_contains($html, 'Toplandı · Yayınlayan') && !str_contains($html, 'Kartı kazan</a>'), 'Visitor sees profile owner collection, not viewer collection');
function defter_test_render_search_card(array $gridCard): string {
    ob_start();
    try {
        require __DIR__ . '/../templates/community-card-search-item.php';
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}
$html = defter_test_render_search_card([
    'id' => 1, 'title' => 'Normal <card>', 'card_type' => 'film', 'slug' => 'film',
    'group_name' => 'Film', 'image_mime' => 'image/jpeg', 'tag' => 'normal_card',
]);
check_defter(str_contains($html, 'Normal &lt;card&gt;') && str_contains($html, 'community-card-search-tag') && str_contains($html, 'loading="lazy"'), 'Shared search cards retain escaped titles, artwork and tag links');
check_defter(!str_contains($html, 'is-collected') && !str_contains($html, 'is-missing') && !str_contains($html, 'community-card-search-status'), 'Search results do not gain collection-specific presentation');

$GLOBALS['defter_test_admin'] = true;
function defter_test_render_admin(PDO $pdo, array $params): string {
    $_GET = $params;
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $csrf_token = 'fixture-token';
    $adminSource = file_get_contents(__DIR__ . '/../admin/defters.php');
    foreach ([
        "require_once __DIR__ . '/../includes/auth.php';",
        "require_once __DIR__ . '/../includes/functions.php';",
        "require __DIR__ . '/_header.php';",
        "require __DIR__ . '/_nav.php';",
        "require __DIR__ . '/_footer.php';",
    ] as $include) {
        $adminSource = str_replace($include, '', $adminSource);
    }
    $adminSource = str_replace('__DIR__', var_export(dirname(__DIR__) . '/admin', true), $adminSource);
    ob_start();
    try {
        eval('?>' . $adminSource);
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}
$html = defter_test_render_admin($pdo, ['id' => $other, 'q' => 'Sneakers', 'user' => 'reviewer']);
check_defter(str_contains($html, 'Atanmış kartlar') && str_contains($html, 'Sneakers'), 'Admin can inspect assignments');
check_defter(str_contains($html, 'Kazanım yönetimi') && str_contains($html, 'Son yönetim işlemleri'), 'Admin sees revocation controls and audit history');
check_defter(str_contains($html, 'Kullanıcı numarası: 2'), 'Admin can inspect a user collection');
$pdo->exec('INSERT INTO users (id, deleted_at) VALUES (6, UTC_TIMESTAMP())');
$pdo->exec("INSERT INTO community_cards (id, group_id, user_id, card_type, title, details, image_mime) VALUES
    (4, 1, 1, 'film', 'Apollo 13', '{}', 'image/jpeg'),
    (5, 1, 1, 'film', 'Alien & <crew>', '{}', NULL),
    (6, 1, 6, 'film', 'Deleted publisher film', '{}', NULL)");
$html = defter_test_render_admin($pdo, ['id' => $other]);
$picker = substr($html, strpos($html, '<section id="card-picker"'));
check_defter(str_contains($picker, 'Apollo 13') && str_contains($picker, 'Alien &amp; &lt;crew&gt;'), 'Eligible cards appear without a search and their titles are escaped');
check_defter(str_contains($picker, 'defter-grid defter-card-picker') && str_contains($picker, 'loading="lazy"'), 'Picker renders a grid with card artwork');
check_defter(substr_count($picker, 'name="action" value="assign"') === 2, 'Each eligible card has its own add form');
foreach (['Sneakers', 'Private film', 'Deleted publisher film', 'name="card_id" value="3"'] as $excluded) {
    check_defter(!str_contains($picker, $excluded), 'Assigned, private, mismatched and deleted-publisher cards are excluded');
}
$html = defter_test_render_admin($pdo, ['id' => $other, 'q' => 'Apollo']);
$picker = substr($html, strpos($html, '<section id="card-picker"'));
check_defter(str_contains($picker, 'Apollo 13') && !str_contains($picker, 'Alien &amp;'), 'Search filters the eligible grid by title');
check_defter(str_contains($picker, 'name="q" value="Apollo"') && str_contains($picker, 'Aramayı temizle'), 'Add form retains search and provides a clear-search link');
$html = defter_test_render_admin($pdo, ['id' => $other, 'q' => 'No matching film']);
check_defter(str_contains($html, 'Aramanızla eşleşen uygun kart bulunamadı.'), 'Unmatched search has an explicit empty state');
$html = defter_test_render_admin($pdo, ['id' => $id]);
check_defter(!str_contains($html, '<section id="card-picker"'), 'Archived Defters do not offer card assignment');
echo "PASS: Defter publication, assignments, publisher/reviewer collection, chronology, deletion, privacy, archive, revocation and audit\n";
