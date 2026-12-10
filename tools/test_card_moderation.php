<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!isset($pdo) || !$pdo instanceof PDO) require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../modules/community_cards.php';
require_once __DIR__ . '/../modules/defters.php';
putenv('COMMUNITY_CARDS_ENABLED=1');
if (!defined('BASE_PATH')) define('BASE_PATH', '');

function card_check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function card_invalid(callable $operation): void {
    try {
        $operation();
    } catch (InvalidArgumentException $expected) {
        return;
    }
    throw new RuntimeException('Invalid moderation operation succeeded');
}
function card_test_migration(PDO $pdo, string $file): void {
    $sql = file_get_contents(__DIR__ . '/../migrations/' . $file);
    if ($sql === false) throw new RuntimeException('Cannot read migration');
    $sql = preg_replace('/^\s*--[^\n]*(?:\n|$)/m', '', $sql);
    $sql = preg_replace('/^\s*FOREIGN KEY[^\n]*\n/m', '', $sql);
    $sql = preg_replace('/,\s*\)/', "\n)", $sql);
    $sql = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $sql);
    foreach (explode(';', $sql) as $statement) {
        if (trim($statement) !== '') $pdo->exec($statement);
    }
}

// All application tables used by these tests are shadowed for this connection.
$pdo->exec('CREATE TEMPORARY TABLE users (id INT PRIMARY KEY, username VARCHAR(100), deleted_at DATETIME NULL)');
$pdo->exec('CREATE TEMPORARY TABLE groups_table (id INT PRIMARY KEY, slug VARCHAR(100), name VARCHAR(100), is_private TINYINT DEFAULT 0)');
$pdo->exec('CREATE TEMPORARY TABLE group_members (group_id INT, user_id INT)');
$pdo->exec('CREATE TEMPORARY TABLE group_posts (id INT AUTO_INCREMENT PRIMARY KEY, group_id INT, user_id INT, content TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, scheduled_at DATETIME NULL, deleted_at DATETIME NULL)');
$pdo->exec('CREATE TEMPORARY TABLE group_post_likes (post_id INT, user_id INT)');
$pdo->exec('CREATE TEMPORARY TABLE group_post_comments (post_id INT)');
$pdo->exec('CREATE TEMPORARY TABLE group_post_edits (post_id INT)');
card_test_migration($pdo, '0018_community_cards.sql');
card_test_migration($pdo, '0021_defters.sql');
$pdo->exec("INSERT INTO users VALUES (1, 'admin', NULL), (2, 'author', NULL), (3, 'viewer', NULL)");
$pdo->exec("INSERT INTO groups_table VALUES (1, 'film', 'Film', 0), (2, 'private', 'Private', 1)");
$pdo->exec('INSERT INTO group_members VALUES (1, 2), (1, 3)');
$pdo->exec("INSERT INTO community_card_settings VALUES (1, 'film', 1)");
$pdo->exec("INSERT INTO community_cards (group_id, user_id, card_type, title, details)
    VALUES (1, 2, 'film', 'Legacy film', '{\"kind\":\"Film\",\"year\":\"1992\"}'),
        (2, 2, 'film', 'Private film', '{\"kind\":\"Film\",\"year\":\"1992\"}')");
card_test_migration($pdo, '0022_community_card_moderation.sql');
card_check($pdo->query('SELECT DISTINCT moderation_status FROM community_cards')->fetchAll(PDO::FETCH_COLUMN) === ['approved'], 'Migration must preserve existing cards as approved');
$pdo->exec("INSERT INTO community_cards (group_id, user_id, card_type, title, details, image_mime, image_data)
    VALUES (1, 2, 'film', 'Candidate', '{\"kind\":\"Film\",\"year\":\"1992\"}', 'image/jpeg', 'fixture')");
$id = (int)$pdo->lastInsertId();
$card = community_card_get($pdo, $id, null, false);
card_check($card['moderation_status'] === 'pending', 'New cards must be public and awaiting review');
card_check(count(community_card_search($pdo, 'Candidate', null, false)) === 1, 'Pending cards must appear in search');
card_check(community_card_get($pdo, 2, 2, false) === null && community_card_get($pdo, 2, 1, true) !== null, 'Moderation must preserve private group access rules');
card_check(community_card_review_queue($pdo, 'pending', '', 1)['total'] === 1, 'Queue must select only pending cards');
card_check(community_card_review_queue($pdo, 'all', 'author', 1)['total'] === 3, 'Admins can search by publisher');
card_check(community_card_review_queue($pdo, 'all', '%', 1)['total'] === 0, 'Search wildcards must be literal');

$defter = defter_save($pdo, 0, ['title' => 'Films', 'description' => '', 'card_type' => 'film'], 1);
defter_assign_card($pdo, $defter, $id, 0, 1);
defter_change_status($pdo, $defter, 'published', 1);
$pdo->exec("INSERT INTO group_posts (group_id, user_id, content) VALUES (1, 3, 'Review')");
$post = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO community_card_posts (post_id, card_id, is_review) VALUES (?, ?, 1)')->execute([$post, $id]);
community_card_set_rating($pdo, $id, 3, 8);
card_check(defter_user_cards($pdo, 3, $defter)[0]['collected'], 'Pending cards remain collectible');
card_invalid(fn() => community_card_moderate($pdo, $id, 1, 1, 'reject', ['reason' => ''], true));
card_invalid(fn() => community_card_moderate($pdo, $id, 2, 1, 'approve', [], false));
community_card_moderate($pdo, $id, 1, 1, 'approve', [], true);
card_invalid(fn() => community_card_moderate($pdo, $id, 1, 1, 'reject', ['reason' => 'Stale'], true));
card_invalid(fn() => community_card_moderate($pdo, $id, 1, 2, 'save', ['title' => 'Candidate', 'kind' => 'invalid', 'year' => '1993'], true));
community_card_moderate($pdo, $id, 1, 2, 'save', ['title' => 'Candidate', 'kind' => 'Film', 'year' => '1993'], true);
$card = community_card_get($pdo, $id, 1, true);
card_check($card['details']['year'] === '1993' && $card['moderation_status'] === 'approved', 'Admin corrections must preserve approval state');
community_card_moderate($pdo, $id, 1, 3, 'reject', ['reason' => 'Wrong <year>'], true);
card_check(community_card_get($pdo, $id, null, false) === null && community_card_get($pdo, $id, 3, false) === null, 'Rejected cards must be hidden from guests and other members');
card_check(community_card_get($pdo, $id, 2, false) !== null && community_card_get($pdo, $id, 1, true) !== null, 'Author and admin can still inspect rejection');
card_check(community_card_search($pdo, 'Candidate', 2, false) === [], 'Rejected cards must leave public search, even for the author');
card_check(community_card_search_posts($pdo, [$id], 3, 20, 0)['total'] === 0, 'Rejected cards must not leak via card-post search');
card_check(defter_user_cards($pdo, 3, $defter) === [], 'Rejected cards must disappear from Defter progress');
$newDefter = defter_save($pdo, 0, ['title' => 'More films', 'description' => '', 'card_type' => 'film'], 1);
card_invalid(fn() => defter_assign_card($pdo, $newDefter, $id, 0, 1));
card_invalid(fn() => community_card_set_rating($pdo, $id, 3, 6));
card_check((int)$pdo->query('SELECT COUNT(*) FROM community_card_ratings')->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM community_card_posts')->fetchColumn() === 1, 'Rejection must not delete existing ratings or reviews');

function get_current_user_id() { return 1; }
function get_user($id) { return ['id' => $id, 'username' => 'admin']; }
function is_admin() { return true; }
function is_user_creation_restricted($id) { return false; }
function extract_hashtags_from_text($content) { return []; }
card_check(community_card_tag_activity($pdo) === [], 'Rejected cards must not contribute card-tag activity');
function card_render_admin(PDO $pdo, array $params): string {
    $_GET = $params;
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $csrf_token = 'fixture-token';
    $source = file_get_contents(__DIR__ . '/../admin/community_cards.php');
    foreach (["require_once __DIR__ . '/../includes/auth.php';", "require_once __DIR__ . '/../includes/functions.php';",
        "require __DIR__ . '/_header.php';", "require __DIR__ . '/_nav.php';", "require __DIR__ . '/_footer.php';"] as $include) {
        $source = str_replace($include, '', $source);
    }
    $source = str_replace('__DIR__', var_export(dirname(__DIR__) . '/admin', true), $source);
    ob_start();
    try {
        eval('?>' . $source);
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}
$html = card_render_admin($pdo, ['status' => 'rejected', 'id' => $id]);
card_check(str_contains($html, 'Wrong &lt;year&gt;') && str_contains($html, 'name="csrf_token"')
    && str_contains($html, 'value="1993"') && str_contains($html, 'İşlem geçmişi')
    && str_contains($html, 'enctype="multipart/form-data"') && str_contains($html, 'name="photo"'),
    'Admin must see escaped reason, editable information, upload form, CSRF fields and audit history');
$card = community_card_get($pdo, $id, 2, false);
$group = community_card_group($pdo, 1, 2, false);
$cardId = $id;
$groupId = 1;
$viewer = 2;
$admin = false;
$csrf_token = 'fixture-token';
$e = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
ob_start();
require __DIR__ . '/../templates/community-card-moderation.php';
$html = ob_get_clean();
card_check(str_contains($html, 'value="resubmit"') && str_contains($html, 'Wrong &lt;year&gt;')
    && str_contains($html, 'enctype="multipart/form-data"') && str_contains($html, 'name="photo"'),
    'Author must see rejection and correction form with photo upload');
$card = null;
ob_start();
require __DIR__ . '/../templates/community-card-submissions.php';
$html = ob_get_clean();
card_check(str_contains($html, 'Candidate') && str_contains($html, 'Reddedildi'), 'Authors must be able to find rejected cards outside public search');
$correction = ['title' => 'Corrected candidate', 'kind' => 'Film', 'year' => '1994', 'remove_photo' => '1'];
card_invalid(fn() => community_card_moderate($pdo, $id, 3, 4, 'resubmit', $correction, false));
card_invalid(fn() => community_card_moderate($pdo, $id, 2, 4, 'resubmit', ['title' => 'Candidate', 'kind' => 'Film', 'year' => '1993'], false));
community_card_moderate($pdo, $id, 2, 4, 'resubmit', $correction, false);
$card = community_card_get($pdo, $id, null, false);
card_check($card['moderation_status'] === 'pending' && $card['moderation_reason'] === '' && $card['reviewed_by'] === null
    && $card['title'] === 'Corrected candidate' && $card['image_mime'] === null, 'Author corrections must republish as pending, clear rejection and remove bad artwork');
card_check($pdo->query("SELECT image_data FROM community_cards WHERE id = $id")->fetchColumn() === null, 'Removing artwork must clear the stored binary');
card_check(defter_user_cards($pdo, 3, $defter)[0]['collected'], 'Resubmission must restore existing qualifying progress without backfilling evidence');
card_invalid(fn() => community_card_moderate($pdo, $id, 2, 5, 'resubmit', $correction, false));
card_invalid(fn() => community_card_moderate($pdo, $id, 1, 4, 'approve', [], true));
community_card_moderate($pdo, $id, 1, 5, 'approve', [], true);
$audit = $pdo->query("SELECT action, before_data, after_data FROM community_card_audit_logs WHERE card_id = $id ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
card_check(array_column($audit, 'action') === ['approve', 'save', 'reject', 'resubmit', 'approve'], 'Only successful changes must be audited, including author resubmission');
card_check(json_decode($audit[3]['before_data'], true)['moderation_status'] === 'rejected'
    && json_decode($audit[3]['after_data'], true)['moderation_status'] === 'pending', 'History must preserve before/after state');
$pdo->exec('ALTER TABLE community_card_audit_logs ADD CONSTRAINT fixture_actor CHECK (actor_id <> 999)');
try {
    community_card_moderate($pdo, $id, 999, 6, 'reject', ['reason' => 'Must roll back'], true);
    throw new RuntimeException('Audit failure did not fail moderation');
} catch (PDOException $expected) {
}
card_check(community_card_get($pdo, $id, null, false)['moderation_status'] === 'approved', 'Audit failure must roll back card changes');
for ($i = 0; $i < 26; $i++) {
    $pdo->prepare("INSERT INTO community_cards (group_id, user_id, card_type, title, details) VALUES (1, 2, 'film', ?, '{}')")
        ->execute(['Queue ' . $i]);
}
$first = community_card_review_queue($pdo, 'pending', '', 1);
$second = community_card_review_queue($pdo, 'pending', '', 2);
$ids = array_merge(array_column($first['cards'], 'id'), array_column($second['cards'], 'id'));
card_check(count($ids) === 26 && count(array_unique($ids)) === 26 && $first['total'] === 26, 'Pagination must cover the queue without gaps or duplicate cards');
card_check(str_contains(card_render_admin($pdo, []), 'Sonraki'), 'Queue must expose navigation to further submissions');
$photoInput = ['title' => 'Corrected candidate', 'kind' => 'Film', 'year' => '1994'];
$firstPhoto = ['mime' => 'image/png', 'data' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0uoAAAAASUVORK5CYII=', true)];
$secondPhoto = ['mime' => 'image/png', 'data' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLttAAAAABJRU5ErkJggg==', true)];
community_card_moderate($pdo, $id, 1, 6, 'save', $photoInput, true, $firstPhoto);
card_check($pdo->query("SELECT image_data FROM community_cards WHERE id = $id")->fetchColumn() === $firstPhoto['data']
    && community_card_get($pdo, $id, null, false)['image_mime'] === 'image/png', 'Admin must be able to add artwork to a card without an image');
community_card_moderate($pdo, $id, 1, 7, 'save', $photoInput, true);
card_check($pdo->query("SELECT image_data FROM community_cards WHERE id = $id")->fetchColumn() === $firstPhoto['data'], 'An empty upload must preserve existing artwork');
card_invalid(fn() => community_card_moderate($pdo, $id, 1, 8, 'save', array_merge($photoInput, ['remove_photo' => '1']), true, $secondPhoto));
community_card_moderate($pdo, $id, 1, 8, 'save', $photoInput, true, $secondPhoto);
card_invalid(fn() => community_card_moderate($pdo, $id, 1, 8, 'save', $photoInput, true, $firstPhoto));
card_check($pdo->query("SELECT image_data FROM community_cards WHERE id = $id")->fetchColumn() === $secondPhoto['data'], 'Admin replacement must persist and stale photo forms must not overwrite it');
community_card_moderate($pdo, $id, 1, 9, 'reject', ['reason' => 'Incorrect photo'], true);
card_invalid(fn() => community_card_moderate($pdo, $id, 3, 10, 'resubmit', $photoInput, false, $firstPhoto));
community_card_moderate($pdo, $id, 2, 10, 'resubmit', $photoInput, false, $firstPhoto);
card_check(community_card_get($pdo, $id, null, false)['moderation_status'] === 'pending'
    && $pdo->query("SELECT image_data FROM community_cards WHERE id = $id")->fetchColumn() === $firstPhoto['data'],
    'The author must be able to correct only the photo and resubmit for review');
$lastAudit = json_decode($pdo->query("SELECT after_data FROM community_card_audit_logs WHERE card_id = $id ORDER BY id DESC LIMIT 1")->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
card_check($lastAudit['image_updated'], 'Photo changes must be recorded in moderation history');
try {
    community_card_moderate($pdo, $id, 999, 11, 'save', $photoInput, true, $secondPhoto);
    throw new RuntimeException('Photo update succeeded without an audit record');
} catch (PDOException $expected) {
}
card_check($pdo->query("SELECT image_data FROM community_cards WHERE id = $id")->fetchColumn() === $firstPhoto['data'], 'Failed moderation must roll back artwork replacement');
echo "PASS: Card moderation, visibility, Defters, audit rollback, review UI, admin artwork addition/replacement and author photo-only resubmission\n";
