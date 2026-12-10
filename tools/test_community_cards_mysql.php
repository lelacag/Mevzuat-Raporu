<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$dsn = getenv('COMMUNITY_CARD_TEST_DSN');
if (!$dsn) {
    fwrite(STDERR, "Set COMMUNITY_CARD_TEST_DSN to an isolated MySQL test database with migration 0018 applied.\n");
    exit(1);
}
require_once __DIR__ . '/../modules/community_cards.php';
$pdo = new PDO($dsn, getenv('COMMUNITY_CARD_TEST_USER') ?: 'root', getenv('COMMUNITY_CARD_TEST_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec('CREATE TEMPORARY TABLE community_cards (id INT PRIMARY KEY, group_id INT, user_id INT, card_type VARCHAR(16), title VARCHAR(200), details TEXT, image_mime VARCHAR(32), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TEMPORARY TABLE community_card_settings (group_id INT PRIMARY KEY, card_type VARCHAR(16), enabled TINYINT)');
$pdo->exec('CREATE TEMPORARY TABLE community_card_ratings (card_id INT, user_id INT, score TINYINT, PRIMARY KEY (card_id, user_id))');
$pdo->exec('CREATE TEMPORARY TABLE community_card_posts (post_id INT PRIMARY KEY, card_id INT, is_review TINYINT DEFAULT 0, spoiler TINYINT DEFAULT 0)');
$pdo->exec('CREATE TEMPORARY TABLE groups_table (id INT PRIMARY KEY, name VARCHAR(100), slug VARCHAR(100), is_private INT)');
$pdo->exec('CREATE TEMPORARY TABLE group_members (group_id INT, user_id INT)');
$pdo->exec('CREATE TEMPORARY TABLE users (id INT PRIMARY KEY, deleted_at DATETIME NULL)');
$pdo->exec("INSERT INTO groups_table VALUES (1, 'Group', 'group', 1)");
$pdo->exec('INSERT INTO group_members VALUES (1, 5)');
$pdo->exec('INSERT INTO users VALUES (5, NULL)');
$pdo->exec("INSERT INTO community_cards (id, group_id, user_id, card_type, title, details) VALUES (1, 1, 5, 'film', 'Dune', '{}')");
$pdo->exec("INSERT INTO community_card_settings VALUES (1, 'film', 1)");
$pdo->exec('INSERT INTO community_card_posts (post_id, card_id) VALUES (1, 1)');
community_card_set_rating($pdo, 1, 5, 0);
$zero = community_card_get($pdo, 1, 5, false);
if (!$zero || (int)$zero['rating_count'] !== 1 || (float)$zero['avg_score'] !== 0.0) {
    throw new RuntimeException('Zero rating was not counted');
}
community_card_set_rating($pdo, 1, 5, 8);
$pdo->exec('UPDATE community_card_ratings SET score = 9 WHERE card_id = 1 AND user_id = 5');
$card = community_card_get($pdo, 1, 5, false);
if (!$card || (int)$card['rating_count'] !== 1 || (float)$card['avg_score'] !== 9.0) {
    throw new RuntimeException('Rating upsert or aggregation failed');
}
if (community_card_get($pdo, 1, 6, false) !== null) {
    throw new RuntimeException('Private card visible to non-member');
}
$pdo->beginTransaction();
community_cards_delete_group($pdo, 1);
$pdo->commit();
foreach (['community_cards', 'community_card_settings', 'community_card_ratings', 'community_card_posts'] as $table) {
    if ((int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn() !== 0) {
        throw new RuntimeException('Group deletion left card data in ' . $table);
    }
}
echo "PASS: MySQL ratings, privacy and group deletion\n";
