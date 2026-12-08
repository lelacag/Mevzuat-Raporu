<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', '');
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->sqliteCreateFunction('NOW', static fn() => '2026-01-01');
$db->exec("CREATE TABLE articles (id INTEGER PRIMARY KEY, user_id INTEGER, post_id INTEGER, group_post_id INTEGER, kind TEXT, title TEXT, subtitle TEXT, body TEXT, slug TEXT, cover_image_id INTEGER, updated_at TEXT);
    CREATE TABLE posts (id INTEGER PRIMARY KEY, content TEXT, image_id INTEGER, updated_at TEXT);
    CREATE TABLE group_posts (id INTEGER PRIMARY KEY, content TEXT, image_id INTEGER);
    CREATE TABLE user_images (id INTEGER PRIMARY KEY, post_id INTEGER, group_post_id INTEGER);
    CREATE TABLE article_images (article_id INTEGER, image_id INTEGER, sort_order INTEGER);
    CREATE TABLE mention_resolutions (content_type TEXT, content_id INTEGER, content_sha256 TEXT, PRIMARY KEY (content_type, content_id));
    CREATE TABLE mention_resolution_targets (content_type TEXT, content_id INTEGER, byte_offset INTEGER, byte_length INTEGER, user_id INTEGER, PRIMARY KEY (content_type, content_id, byte_offset));
    INSERT INTO articles VALUES (1, 8, 10, NULL, 'gunluk', 'Old', '', 'Old body', 'old', 4, NULL),
        (2, 8, NULL, 11, 'gunluk', 'Old', '', 'Old body', 'old-group', 4, NULL);
    INSERT INTO posts VALUES (10, 'old post', 4, NULL);
    INSERT INTO group_posts VALUES (11, 'old group post', 4);
    INSERT INTO user_images (id, post_id, group_post_id) VALUES (4, 10, 11)");

function db_connect() { return $GLOBALS['db']; }
function ensure_articles_table() { return true; }
function is_admin() { return false; }
function _article_unique_slug($pdo, $kind, $title, $id) { return 'updated-' . $id; }
function censor_bad_words($text) { return ['clean' => str_replace('bad', '***', $text)]; }
require __DIR__ . '/../modules/mentions.php';
require __DIR__ . '/../modules/articles.php';
putenv('MENTION_CONFIRMATION_ENABLED=1');

$body = "bad @user name\n[img]/photo_img.php?id=4[/img]";
$normalized = article_normalize_fields('Title', '', $body);
$excerpt = article_excerpt($normalized['title'], article_strip_cover_image_from_body($normalized['body'], 4));
$excerpt = censor_bad_words($excerpt)['clean'];
$offset = strpos($excerpt, '@user');
$confirmation = ['text' => $excerpt, 'mentions' => [['offset' => $offset, 'length' => 5, 'user_id' => 1]]];

foreach (['post' => [1, 10], 'group_post' => [2, 11]] as $type => [$articleId, $postId]) {
    $stale = update_article(8, $articleId, 'Title', '', $body, [4], ['text' => 'stale', 'mentions' => []]);
    if (($stale['error'] ?? null) !== 'mention_confirmation_stale') {
        throw new RuntimeException('Stale article confirmation was accepted');
    }
    $result = update_article(8, $articleId, 'Title', '', $body, [4], $confirmation);
    $table = $type === 'post' ? 'posts' : 'group_posts';
    $content = $db->query("SELECT content FROM $table WHERE id = $postId")->fetchColumn();
    $mentions = load_mention_resolution($db, $type, $postId, $content);
    if (!empty($result['error']) || $content !== $excerpt || ($mentions[0]['user_id'] ?? null) !== 1) {
        throw new RuntimeException('Article edit did not save its confirmed excerpt');
    }
    echo "PASS: $type article edit stores confirmed excerpt and rejects stale choices\n";
}

$db->exec("CREATE TRIGGER reject_resolution BEFORE UPDATE ON mention_resolutions BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
$changed = ['text' => "Another\n\n*** @user name", 'mentions' => [['offset' => 13, 'length' => 5, 'user_id' => 1]]];
$result = update_article(8, 1, 'Another', '', $body, [4], $changed);
if (($result['error'] ?? null) !== 'db_error'
    || $db->query('SELECT content FROM posts WHERE id = 10')->fetchColumn() !== $excerpt
    || $db->query('SELECT title FROM articles WHERE id = 1')->fetchColumn() !== 'Title') {
    throw new RuntimeException('Article edit did not roll back after a metadata failure');
}
echo "PASS: article and post roll back together on metadata failure\n";
