<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../modules/community_cards.php';
define('BASE_PATH', '/test');
function db_connect(): PDO { return $GLOBALS['card_test_pdo']; }
function get_current_user_id(): ?int { return $GLOBALS['card_test_viewer']; }
function is_admin(): bool { return false; }

function card_check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS: $message\n";
}
function card_invalid(string $type, array $input): void {
    try {
        community_card_validate($type, $input);
    } catch (InvalidArgumentException $e) {
        return;
    }
    throw new RuntimeException('Invalid card was accepted');
}

[$title, $details] = community_card_validate('film', ['title' => 'Dune', 'kind' => 'Film', 'year' => '2021']);
card_check($title === 'Dune' && $details['year'] === '2021', 'Film fields are retained');
foreach ([
    ['place', ['title' => 'Cafe', 'city' => 'Ankara']],
    ['car', ['title' => 'Car', 'brand' => 'A', 'model' => 'B', 'year' => '2022']],
    ['product', ['title' => 'Product', 'brand' => 'A', 'model' => 'B']],
    ['book', ['title' => 'Book', 'author' => 'Author']],
    ['athlete', ['title' => 'Athlete', 'sport' => 'Basketball', 'team' => 'Team']],
] as [$type, $input]) {
    card_check(community_card_validate($type, $input)[0] === $input['title'], $type . ' card is valid');
}
card_invalid('film', ['title' => 'Dune', 'kind' => 'Other', 'year' => '2021']);
card_invalid('car', ['title' => 'Car', 'brand' => 'A', 'model' => 'B', 'year' => 'abc']);
card_invalid('athlete', ['title' => 'Athlete', 'team' => 'Team']);
card_invalid('place', ['title' => 'Place', 'city' => 'City', 'latitude' => '91', 'longitude' => '12']);
card_invalid('place', ['title' => 'Place', 'city' => 'City', 'latitude' => '1']);
card_check(community_card_prepare_photo([]) === null, 'Photo is optional');
try {
    community_card_prepare_photo(['error' => UPLOAD_ERR_INI_SIZE]);
    throw new RuntimeException('Oversized upload accepted');
} catch (InvalidArgumentException $e) {
    card_check(true, 'Oversized upload is rejected');
}
try {
    community_card_set_rating(new PDO('sqlite::memory:'), 1, 1, 11);
    throw new RuntimeException('Invalid rating accepted');
} catch (InvalidArgumentException $e) {
    card_check(true, 'Out-of-range rating is rejected');
}
try {
    community_card_set_rating(new PDO('sqlite::memory:'), 1, 1, 7);
    throw new RuntimeException('New half-point rating accepted');
} catch (InvalidArgumentException $e) {
    card_check(true, 'New half-point ratings are rejected');
}
$icons = community_card_rating_icons(3.5);
card_check(substr_count($icons, '<svg ') === 5 && substr_count($icons, 'opacity="1"') === 4, 'Average uses five gavels and rounds only the visual indicator');

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE groups_table (id INTEGER PRIMARY KEY, name TEXT, slug TEXT, is_private INTEGER)');
$pdo->exec('CREATE TABLE group_members (group_id INTEGER, user_id INTEGER)');
$pdo->exec('CREATE TABLE users (id INTEGER, deleted_at TEXT)');
$pdo->exec('CREATE TABLE community_card_settings (group_id INTEGER, card_type TEXT, enabled INTEGER)');
$pdo->exec('CREATE TABLE community_cards (id INTEGER, group_id INTEGER, user_id INTEGER, card_type TEXT, title TEXT, details TEXT, image_mime TEXT, created_at TEXT)');
$pdo->exec("ALTER TABLE community_cards ADD COLUMN moderation_status TEXT DEFAULT 'approved'");
$pdo->exec('ALTER TABLE community_cards ADD COLUMN moderation_reason TEXT');
$pdo->exec('ALTER TABLE community_cards ADD COLUMN reviewed_by INTEGER');
$pdo->exec('ALTER TABLE community_cards ADD COLUMN reviewed_at TEXT');
$pdo->exec('ALTER TABLE community_cards ADD COLUMN revision INTEGER DEFAULT 1');
$pdo->exec('CREATE TABLE community_card_ratings (card_id INTEGER, user_id INTEGER, score INTEGER)');
$pdo->exec('CREATE TABLE community_card_posts (post_id INTEGER, card_id INTEGER)');
$pdo->exec("INSERT INTO groups_table VALUES (1, 'Private', 'private', 1)");
$pdo->exec("INSERT INTO community_cards (id, group_id, user_id, card_type, title, details, image_mime, created_at) VALUES (1, 1, 7, 'film', 'Dune', '{\"kind\":\"Film\",\"year\":\"2021\"}', NULL, '2026-01-01')");
$pdo->exec('INSERT INTO group_members VALUES (1, 7)');
$pdo->exec("INSERT INTO users VALUES (7, NULL), (8, '2026-01-01')");
$pdo->exec('INSERT INTO community_card_ratings VALUES (1, 7, 8), (1, 8, 2)');
$pdo->exec('INSERT INTO community_card_posts VALUES (10, 1)');
$GLOBALS['card_test_pdo'] = $pdo;
$GLOBALS['card_test_viewer'] = 7;
putenv('COMMUNITY_CARDS_ENABLED=0');
card_check(!community_cards_enabled(), 'Feature remains opt-in');
putenv('COMMUNITY_CARDS_ENABLED=1');
$communityPostId = 10;
ob_start();
require __DIR__ . '/../templates/community-card-preview.php';
$preview = ob_get_clean();
card_check(strpos($preview, 'Dune') !== false && strpos($preview, '2021') !== false, 'Group post renders card details');
card_check(
    str_contains($preview, 'href="/test/topluluk-kartlari/private/dune"')
        && !str_contains($preview, 'href="/test/topluluk-kartlari/private/1"'),
    'Timeline card preview links use the card title instead of its numeric ID'
);
card_check(
    str_contains($preview, 'class="community-card-preview"')
        && str_contains($preview, 'class="community-card-preview-type"')
        && str_contains($preview, 'class="community-card-preview-rating"')
        && str_contains($preview, 'class="community-card-preview-link"'),
    'Group post card preview renders the styled, structured card layout'
);
$GLOBALS['card_test_viewer'] = 8;
$communityPostId = 10;
ob_start();
require __DIR__ . '/../templates/community-card-preview.php';
$preview = ob_get_clean();
card_check(strpos($preview, 'Dune') === false, 'Private card preview is hidden from non-members');
card_check(community_card_get($pdo, 1, null, false) === null, 'Private card is hidden from guests');
card_check(community_card_get($pdo, 1, 8, false) === null, 'Private card is hidden from non-members');
$privateCard = community_card_get($pdo, 1, 7, false);
card_check($privateCard['title'] === 'Dune', 'Private card is visible to members');
card_check((int)$privateCard['rating_count'] === 1 && (float)$privateCard['avg_score'] === 8.0, 'Deleted users are excluded from ratings');
$pdo->exec('DELETE FROM group_members WHERE group_id = 1 AND user_id = 7');
card_check(community_card_get($pdo, 1, 7, false) === null, 'Revoked membership blocks the card');
$pdo->exec('UPDATE groups_table SET is_private = 0 WHERE id = 1');
card_check(community_card_get($pdo, 1, null, false)['title'] === 'Dune', 'Public card is visible to guests');
