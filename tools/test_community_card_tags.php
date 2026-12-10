<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../modules/community_cards.php';
require_once __DIR__ . '/../modules/tags.php';
define('BASE_PATH', '');
putenv('COMMUNITY_CARDS_ENABLED=1');

function db_connect(): PDO { return $GLOBALS['tag_pdo']; }
function query($sql, $params = []) {
    $stmt = db_connect()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}
function tag_check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS: $message\n";
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$GLOBALS['tag_pdo'] = $pdo;
$pdo->sqliteCreateFunction('UTC_TIMESTAMP', fn() => '2026-12-09 15:00:00');
$pdo->exec("
    CREATE TABLE groups_table(id INTEGER, name TEXT, slug TEXT, is_private INTEGER);
    CREATE TABLE group_members(group_id INTEGER, user_id INTEGER);
    CREATE TABLE users(id INTEGER, username TEXT, deleted_at TEXT);
    CREATE TABLE community_cards(id INTEGER, group_id INTEGER, title TEXT, card_type TEXT, image_mime TEXT);
    CREATE TABLE community_card_posts(post_id INTEGER, card_id INTEGER, is_review INTEGER);
    CREATE TABLE community_card_ratings(card_id INTEGER, user_id INTEGER, score INTEGER, updated_at TEXT, PRIMARY KEY(card_id, user_id));
    CREATE TABLE group_posts(id INTEGER, group_id INTEGER, user_id INTEGER, content TEXT, created_at TEXT, scheduled_at TEXT, deleted_at TEXT);
    CREATE TABLE group_post_likes(post_id INTEGER, user_id INTEGER);
    CREATE TABLE group_post_comments(post_id INTEGER);
    CREATE TABLE group_post_edits(post_id INTEGER);
    CREATE TABLE posts(content TEXT, created_at TEXT, deleted_at TEXT);
    CREATE TABLE tag_clicks(tag TEXT, click_count INTEGER);
    INSERT INTO groups_table VALUES(1, 'Public', 'public', 0), (2, 'Private', 'private', 1);
    INSERT INTO group_members VALUES(2, 7);
    INSERT INTO users VALUES(7, 'member', NULL), (8, 'deleted', '2026-12-01');
    ALTER TABLE community_cards ADD COLUMN moderation_status TEXT DEFAULT 'approved';
    INSERT INTO community_cards (id, group_id, title, card_type, image_mime) VALUES
        (1, 1, 'Çılgın Türkler', 'book', 'image/jpeg'),
        (2, 2, 'Secret Card', 'book', NULL),
        (3, 1, 'Rating Only', 'film', NULL),
        (4, 1, 'Unused', 'film', NULL),
        (5, 1, 'Future Card', 'film', NULL),
        (6, 1, 'Deleted Author', 'film', NULL),
        (7, 1, 'Deleted Post', 'film', NULL),
        (8, 2, 'Secret Unrated', 'film', NULL);
    INSERT INTO group_posts VALUES
        (10, 1, 7, 'A review without a typed hashtag', '2026-12-09 12:00:00', NULL, NULL),
        (11, 2, 7, 'Secret review', '2026-12-09 12:00:00', NULL, NULL),
        (12, 1, 7, 'Duplicate #cilgin_turkler', '2026-12-09 12:00:00', NULL, NULL),
        (13, 1, 7, 'Future', '2026-12-09 12:00:00', '2027-01-01', NULL),
        (14, 1, 8, 'Deleted author', '2026-12-09 12:00:00', NULL, NULL),
        (15, 1, 7, 'Deleted post', '2026-12-09 12:00:00', NULL, '2026-12-09');
    INSERT INTO community_card_posts VALUES(10, 1, 1), (11, 2, 1), (12, 1, 0), (13, 5, 0), (14, 6, 0), (15, 7, 0);
    INSERT INTO community_card_ratings VALUES
        (1, 7, 0, '2026-12-09 12:00:00'),
        (2, 7, 8, '2026-12-09 12:00:00'),
        (3, 7, 10, '2026-12-09 12:00:00'),
        (6, 8, 8, '2026-12-09 12:00:00');
    INSERT INTO group_post_likes VALUES(10, 7);
");

tag_check(community_card_tag('Çılgın Türkler', 1) === 'cilgin_turkler', 'Turkish multiword titles have searchable, space-free tags');
tag_check(community_card_tag('The Shawshank Redemption!', 1) === 'the_shawshank_redemption', 'Spaces and punctuation normalize consistently');
tag_check(community_card_tag('!!!', 4) === 'kart_4', 'Punctuation-only titles retain a usable tag');
tag_check(mb_strlen(community_card_tag(str_repeat('a', 200), 1)) === 100, 'Labels fit the existing tag storage limit');

$cards = community_card_search($pdo, '#cilgin_turkler', null, false, true);
tag_check(array_column($cards, 'id') === [1], 'A canonical hashtag finds its card without rewriting the title');
tag_check($cards[0]['image_mime'] === 'image/jpeg', 'Card search returns image metadata for the results grid');
$gridCard = $cards[0];
ob_start();
require __DIR__ . '/../templates/community-card-search-item.php';
$gridHtml = ob_get_clean();
tag_check(str_contains($gridHtml, 'src="/topluluk-kartlari/gorsel/1"')
    && str_contains($gridHtml, 'href="/topluluk-kartlari/public/cilgin-turkler"')
    && str_contains($gridHtml, 'href="/ara?tag=cilgin_turkler"')
    && str_contains($gridHtml, 'Public'), 'Search grid retains card, image, group and tag links');
$gridCard = community_card_search($pdo, 'rating_only', null, false, true)[0];
ob_start();
require __DIR__ . '/../templates/community-card-search-item.php';
$gridHtml = ob_get_clean();
tag_check(str_contains($gridHtml, 'community-card-search-placeholder') && !str_contains($gridHtml, '<img'), 'Cards without images render a placeholder');
tag_check(count(community_card_search($pdo, 'Çılgın Türkler', null, false)) === 1, 'The original title remains searchable');
tag_check(count(community_card_search($pdo, '#rating_only', null, false, true)) === 1, 'Rating alone makes a card discoverable');
tag_check(community_card_search($pdo, 'secret_card', null, false, true) === [], 'Private cards remain excluded from public search');
foreach (['unused', 'future_card', 'deleted_author', 'deleted_post'] as $label) {
    tag_check(count(community_card_search($pdo, $label, null, false, true)) === 1, "$label card is searchable without public activity");
}
tag_check(array_column(community_card_search($pdo, 'Unus', null, false), 'id') === [4], 'Unrated cards are searchable by partial title');
tag_check(community_card_search($pdo, '#', null, false) === [], 'An empty hashtag does not match every card');
tag_check(community_card_search($pdo, 'Secret Unrated', null, false) === [], 'Unrated private cards remain hidden from guests');
tag_check(array_column(community_card_search($pdo, 'Secret Unrated', 7, false), 'id') === [8], 'Members can find unrated private cards');
tag_check(count(community_card_search($pdo, 'secret_card', 7, false, true)) === 1, 'Private card is searchable by its member');
tag_check(count(community_card_search($pdo, 'secret_card', null, true, true)) === 1, 'Administrators retain private card access');

$posts = community_card_search_posts($pdo, [1], null, 1, 0);
tag_check($posts['total'] === 2 && count($posts['posts']) === 1 && (int)$posts['posts'][0]['id'] === 12, 'Linked posts have stable pagination');
$posts = community_card_search_posts($pdo, [1], null, 1, 1);
tag_check((int)$posts['posts'][0]['id'] === 10 && (int)$posts['posts'][0]['card_review_score'] === 0, 'Reviews retain zero ratings in search');
tag_check(community_card_search_posts($pdo, [2], null, 40, 0)['total'] === 0, 'Post lookup independently enforces private-community access');
tag_check(community_card_search_posts($pdo, [2], 7, 40, 0)['total'] === 1, 'Members can find private linked posts');
tag_check(community_card_search_posts($pdo, [5, 6, 7], null, 40, 0)['total'] === 0, 'Search excludes scheduled and deleted content');

$activity = community_card_tag_activity($pdo);
$labels = array_column($activity, 'content');
tag_check(count($activity) === 3 && !in_array('#secret_card', $labels, true), 'Public activity includes shares and zero ratings without private activity');
tag_check(count(array_filter($labels, fn($tag) => $tag === '#cilgin_turkler')) === 2, 'An already typed hashtag is not counted twice for the same post');
tag_check((int)$activity[0]['likes_count'] === 1, 'Card-label shares retain post engagement for trending');
tag_check(count(community_card_tag_activity($pdo, 2)) === 2, 'Private group activity remains available to group-local trends');
tag_check(community_card_tag_activity($pdo, null, '2026-12-10') === [], 'Activity respects the trending date cutoff');
record_tag_click('secret_card');
tag_check((int)$pdo->query('SELECT COUNT(*) FROM tag_clicks')->fetchColumn() === 0, 'Private card searches do not leak labels into public click rankings');
$top = array_column(get_top_tags(20), null, 'tag');
tag_check($top['cilgin_turkler']['post_count'] === 3 && isset($top['rating_only']) && !isset($top['secret_card']), 'Top tags merge card activity with written hashtags');
$trending = array_column(get_trending_tags_for_group(1, 20), null, 'tag');
tag_check(isset($trending['#rating_only']) && $trending['#cilgin_turkler']['post_count'] === 3, 'Group trending includes rating-only labels and does not double count shares');

$pdo->exec("UPDATE community_card_ratings SET score = 8 WHERE card_id = 3 AND user_id = 7");
tag_check(count(community_card_tag_activity($pdo)) === 3, 'Changing an existing rating does not add another activity record');
$pdo->exec("DELETE FROM community_card_ratings WHERE card_id = 3");
tag_check(count(community_card_search($pdo, 'rating_only', null, false, true)) === 1, 'Removing the sole rating does not hide the card');
putenv('COMMUNITY_CARDS_ENABLED=0');
tag_check(community_card_tag_activity($pdo) === [] && community_card_search($pdo, 'cilgin_turkler', null, false) === [], 'Feature flag disables card discovery and trending');
