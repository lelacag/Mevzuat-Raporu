<?php
/** Run with php tools/test_external_reshares.php; uses only in-memory SQLite. */
namespace ExternalReshareTest;

use PDO;
use RuntimeException;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('ROOKIE_AUTO_APPROVE_POST_COUNT', 2);
define('BASE_PATH', '/app');
require_once __DIR__ . '/../modules/text.php';
$GLOBALS['db'] = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$GLOBALS['db']->sqliteCreateFunction('UTC_TIMESTAMP', fn() => gmdate('Y-m-d H:i:s'));
$GLOBALS['viewer'] = null;
$GLOBALS['admin'] = false;
$GLOBALS['premium'] = false;
$GLOBALS['notifications'] = [];

function db_connect(): PDO { return $GLOBALS['db']; }
function query($sql, $params = []) {
    $sql = str_replace(' FOR UPDATE', '', $sql);
    $stmt = db_connect()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}
function insert_id() { return db_connect()->lastInsertId(); }
function get_current_user_id() { return $GLOBALS['viewer']; }
function is_admin() { return $GLOBALS['admin']; }
function is_user_premium($id) { return $GLOBALS['premium']; }
function group_url($slug) { return "/g/$slug"; }
function group_post_url($slug, $id) { return "/g/$slug/post/$id"; }
function event_view_url($id, $title) { return "/event/$id"; }
function get_post_url($id, $username = null) { return "/post/$id"; }
function post_url($id) { return "/post/$id"; }
function profile_url($name) { return '/profile/' . rawurlencode($name); }
function get_user_top_level_post_count($id) {
    return (int)query('SELECT COUNT(*) FROM posts WHERE user_id = ? AND deleted_at IS NULL', [$id])->fetchColumn();
}
function create_notification(...$args) { $GLOBALS['notifications'][] = $args; }
eval('namespace {
    function db_connect(): \PDO { return \ExternalReshareTest\db_connect(); }
    function profile_url($name) { return \ExternalReshareTest\profile_url($name); }
    function get_post_url($id, $username = null) { return \ExternalReshareTest\get_post_url($id, $username); }
}');
function check(bool $result, string $label): void {
    if (!$result) throw new RuntimeException('FAIL: ' . $label);
    echo "PASS: $label\n";
}

$visibility = file_get_contents(__DIR__ . '/../includes/content_visibility.php');
$visibility = str_replace("require_once __DIR__ . '/auth.php';", '', $visibility, $count);
if ($count !== 1) throw new RuntimeException('Visibility fixture is out of date');
eval('namespace ExternalReshareTest; use PDO; ' . substr($visibility, 5));
$source = file_get_contents(__DIR__ . '/../modules/reshare_sources.php');
$source = str_replace("require_once __DIR__ . '/../includes/content_visibility.php';", '', $source, $count);
if ($count !== 1) throw new RuntimeException('Reshare fixture is out of date');
eval('namespace ExternalReshareTest; use PDO; use Throwable; ' . substr($source, 5));
$postsModule = file_get_contents(__DIR__ . '/../modules/posts.php');
eval('namespace ExternalReshareTest; use PDO; use Throwable; ' . substr($postsModule, 5));

query('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, role TEXT, suspended_until TEXT, deleted_at TEXT)');
query('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, content TEXT, reshare_source_type TEXT, reshare_source_id INTEGER, approved INTEGER, review_status TEXT, scheduled_at TEXT, deleted_at TEXT)');
query('CREATE TABLE groups_table (id INTEGER PRIMARY KEY, name TEXT, slug TEXT, is_private INTEGER)');
query('CREATE TABLE group_members (group_id INTEGER, user_id INTEGER)');
query('CREATE TABLE group_posts (id INTEGER PRIMARY KEY, group_id INTEGER, user_id INTEGER, content TEXT, created_at TEXT, image_id INTEGER, scheduled_at TEXT, deleted_at TEXT)');
query('CREATE TABLE group_post_comments (id INTEGER PRIMARY KEY, post_id INTEGER, user_id INTEGER, content TEXT, created_at TEXT, deleted_at TEXT)');
query('CREATE TABLE user_images (id INTEGER PRIMARY KEY, user_id INTEGER, group_post_id INTEGER, post_id INTEGER, deleted_at TEXT)');
query('CREATE TABLE articles (id INTEGER PRIMARY KEY, user_id INTEGER, group_post_id INTEGER, post_id INTEGER)');
query('CREATE TABLE article_images (article_id INTEGER, image_id INTEGER)');
query('CREATE TABLE events (id INTEGER PRIMARY KEY, title TEXT, description TEXT, created_by INTEGER, created_at TEXT, cover_image TEXT)');
query('CREATE TABLE event_updates (id INTEGER PRIMARY KEY, event_id INTEGER, author_id INTEGER, content TEXT, created_at TEXT, image_path TEXT)');
query('CREATE TABLE events_comments (id INTEGER PRIMARY KEY, event_id INTEGER, user_id INTEGER, content TEXT, created_at TEXT, image_path TEXT, deleted_at TEXT)');
query("INSERT INTO users VALUES (1, 'author', 'member', NULL, NULL), (2, 'viewer', 'member', NULL, NULL), (3, 'rookie', 'rookie', NULL, NULL)");
query("INSERT INTO groups_table VALUES (1, 'Private group', 'private', 1)");
query("INSERT INTO group_posts VALUES (10, 1, 1, 'secret group text', '2026-01-01', 101, NULL, NULL)");
query("INSERT INTO group_post_comments VALUES (11, 10, 1, 'secret group comment', '2026-01-01', NULL)");
query("INSERT INTO user_images VALUES (101, 1, 10, NULL, NULL), (102, 1, 10, NULL, NULL), (103, 1, 10, NULL, '2026-01-01'), (104, 2, 10, NULL, NULL), (105, 1, NULL, 30, NULL)");
query('INSERT INTO group_members VALUES (1, 2)');
query("INSERT INTO events VALUES (20, 'Private event', 'secret event text', 1, '2026-01-01', NULL)");
query("INSERT INTO event_updates VALUES (21, 20, 1, 'secret update', '2026-01-01', NULL)");
query("INSERT INTO events_comments VALUES (22, 20, 1, 'secret comment', '2026-01-01', NULL, NULL)");

foreach (['group_post' => 10, 'group_comment' => 11, 'event' => 20, 'event_update' => 21, 'event_comment' => 22] as $type => $id) {
    check(get_reshare_source($type, $id) === null, "$type is hidden from guests");
}
$GLOBALS['viewer'] = 2;
check(get_reshare_source('group_post', 10)['content'] === 'secret group text', 'group members can see a private post');
check(can_view_image_content(101), 'group members can request a private group photo');
foreach (['group_post' => 10, 'group_comment' => 11] as $type => $id) {
    $source_preview = get_reshare_source($type, $id);
    ob_start();
    require __DIR__ . '/../templates/reshare-source-preview.php';
    $html = ob_get_clean();
    check(str_contains($html, 'href="/g/private">Private group</a>'), "$type links its group name");
    if ($type === 'group_post') {
        check(str_contains($html, '/photo_img.php?id=101&amp;w=720')
            && str_contains($html, '/photo_img.php?id=102&amp;w=720')
            && !str_contains($html, 'id=103&amp;') && !str_contains($html, 'id=104&amp;'),
            'group preview renders only the source owner’s live gallery photos');
    }
}
query("UPDATE user_images SET deleted_at = '2026-01-01' WHERE id IN (101, 102)");
$source_preview = get_reshare_source('group_post', 10);
ob_start();
require __DIR__ . '/../templates/reshare-source-preview.php';
$html = ob_get_clean();
check(!str_contains($html, '/photo_img.php'), 'deleted group photos are omitted from previews');
query('UPDATE user_images SET deleted_at = NULL WHERE id IN (101, 102)');
check(str_ends_with(get_reshare_source('group_comment', 11)['url'], '#group-comment-11'), 'group comment links to its parent and anchor');
check(get_reshare_source('event_comment', 22) === null, 'non-premium members cannot see event comments');
$GLOBALS['premium'] = true;
foreach (['event' => 20, 'event_update' => 21, 'event_comment' => 22] as $type => $id) {
    $source_preview = get_reshare_source($type, $id);
    check($source_preview !== null, "premium viewers can see $type");
    ob_start();
    require __DIR__ . '/../templates/reshare-source-preview.php';
    $html = ob_get_clean();
    check(str_contains($html, 'href="/event/20">Private event</a>'), "$type links its event title");
    check(str_contains($html, 'aria-label="Yeniden paylaşılan içerik"') && str_contains($html, 'post-actions.svg?v=4#repost'), "$type preview identifies the reshare");
}
check(str_ends_with(get_reshare_source('event_update', 21)['url'], '#update-21'), 'event update has a stable anchor');

$embed_post = ['id' => 30, 'user_id' => 1, 'username' => 'author', 'content' => 'photo post', 'image' => ['id' => 105]];
ob_start();
require __DIR__ . '/../templates/post-embed.php';
$html = ob_get_clean();
check(str_contains($html, '/photo_img.php?id=105&amp;w=720'), 'ordinary quote previews display attached photos');
check(str_contains($html, 'aria-label="Yeniden paylaşılan gönderi"') && str_contains($html, 'post-actions.svg?v=4#repost'), 'quote preview identifies the reshare');
query("UPDATE user_images SET deleted_at = '2026-01-01' WHERE id = 105");
ob_start();
require __DIR__ . '/../templates/post-embed.php';
$html = ob_get_clean();
check(!str_contains($html, '/photo_img.php?id=105'), 'deleted photos are omitted from ordinary quote previews');

$embed_post = ['id' => 30, 'user_id' => 1, 'username' => 'author', 'content' => 'quoted post', 'created_at' => gmdate('Y-m-d H:i:s', time() - 7200)];
ob_start();
require __DIR__ . '/../templates/post-embed.php';
$html = ob_get_clean();
check(str_contains($html, '<span class="post-embed-time">2 Saat</span>'), 'quote previews use the post card relative time');
require_once __DIR__ . '/../modules/schedule_post/schedule_post.php';
$embed_post['scheduled_at'] = gmdate('Y-m-d H:i:s', time() - 3600);
ob_start();
require __DIR__ . '/../templates/post-embed.php';
$html = ob_get_clean();
check(str_contains($html, '<span class="post-embed-time">1 Saat</span>'), 'quote previews use the scheduled publication time');
unset($embed_post['scheduled_at']);
unset($embed_post['created_at']);
ob_start();
require __DIR__ . '/../templates/post-embed.php';
$html = ob_get_clean();
check(!str_contains($html, 'post-embed-time'), 'quote previews omit missing timestamps');

$embed_post['content'] = 'Önce [ekstra=Fotoğraf]gizli içerik[/ekstra] sonra';
ob_start();
require __DIR__ . '/../templates/post-embed.php';
$html = ob_get_clean();
check(str_contains($html, '<details class="spoiler"><summary>Fotoğraf</summary><div class="spoiler-content">gizli içerik</div></details>')
    && !str_contains($html, '[ekstra'), 'quote previews render a closed, interactive extra');
$embed_post['content'] = str_repeat('ü', 270) . '[spoiler=Gizli]' . str_repeat('x', 30) . '[/spoiler] sonrası';
ob_start();
require __DIR__ . '/../templates/post-embed.php';
$html = ob_get_clean();
check(str_contains($html, '<details class="spoiler"><summary>Gizli</summary>')
    && str_contains($html, '</details>…') && !str_contains($html, 'sonrası'),
    'truncation preserves a spoiler that crosses the preview limit');
check(render_reshare_preview_content(str_repeat('ü', 281)) === str_repeat('ü', 277) . '…',
    'ordinary preview text retains its existing length limit');
$embed_post['content'] = '[ekstra=Bir]ilk[/ekstra] [spoiler=İki][link url="javascript:alert(1)"]bağlantı[/link][/spoiler]';
ob_start();
require __DIR__ . '/../templates/post-embed.php';
$html = ob_get_clean();
check(substr_count($html, '<details class="spoiler">') === 2 && !str_contains($html, 'href="javascript:'),
    'multiple extras remain interactive without unsafe links');

check(toggle_external_reshare(2, 'group_post', 10)['reshared'], 'a member can reshare a private group post');
check(count($GLOBALS['notifications']) === 1, 'source author receives one notification');
check(get_external_reshare_meta('group_post', 10, 2) === ['count' => 1, 'user_reshared' => true], 'count and active state reflect reshare');
query("INSERT INTO posts (user_id, content, reshare_source_type, reshare_source_id, approved) VALUES (1, 'quote', 'group_post', 10, 1)");
check(get_external_reshare_meta('group_post', 10, 2)['count'] === 2, 'quotes contribute to the count');
query("UPDATE posts SET approved = 0 WHERE user_id = 2 AND reshare_source_type = 'group_post'");
check(get_external_reshare_meta('group_post', 10, 2) === ['count' => 1, 'user_reshared' => true],
    'pending reshares are excluded from counts but can still be undone');
query('DELETE FROM group_members WHERE group_id = 1 AND user_id = 2');
check(get_reshare_source('group_post', 10) === null, 'revoked membership hides existing previews');
check(!can_view_image_content(101), 'revoked membership blocks direct photo requests');
$source_preview = get_reshare_source('group_post', 10);
ob_start();
require __DIR__ . '/../templates/reshare-source-preview.php';
$html = ob_get_clean();
check(!str_contains($html, 'Private group') && !str_contains($html, '/photo_img.php'),
    'revoked membership hides group links and photos in previews');
query("INSERT INTO posts (user_id, content, reshare_source_type, reshare_source_id, approved) VALUES (1, '', 'group_post', 10, 1)");
$plainId = (int)insert_id();
check(get_resharable_post($plainId) === null, 'a protected plain reshare cannot bypass the source access check');
check(toggle_external_reshare(2, 'group_post', 10)['reshared'] === false, 'a former member can undo their reshare');
check(isset(toggle_external_reshare(2, 'group_post', 10)['error']), 'a former member cannot create another reshare');
$GLOBALS['premium'] = false;
check(get_reshare_source('event', 20) === null, 'expired premium hides existing previews');
$GLOBALS['premium'] = true;
query("UPDATE events_comments SET deleted_at = '2026-01-01' WHERE id = 22");
check(get_reshare_source('event_comment', 22) === null, 'deleted event comments are unavailable');
$GLOBALS['admin'] = true;
$GLOBALS['premium'] = false;
check(get_reshare_source('event', 20) !== null && get_reshare_source('group_comment', 11) !== null,
    'administrators can view restricted sources');
$GLOBALS['admin'] = false;
$GLOBALS['premium'] = true;
query("UPDATE group_posts SET deleted_at = '2026-01-01' WHERE id = 10");
$GLOBALS['admin'] = true;
check(get_reshare_source('group_comment', 11) === null, 'deleted group parents hide their comments even from admins');
$GLOBALS['admin'] = false;
query("UPDATE users SET suspended_until = '2999-01-01' WHERE id = 2");
check(isset(toggle_external_reshare(2, 'event', 20)['error']), 'suspended users cannot reshare');
check(get_reshare_source('invalid', 20) === null, 'unknown source types are rejected');

$source_preview = null;
ob_start();
require __DIR__ . '/../templates/reshare-source-preview.php';
$html = ob_get_clean();
check(!str_contains($html, 'secret') && str_contains($html, 'görme yetkiniz yok'), 'unavailable preview contains no source data');
$source_preview = ['content' => '<script>alert(1)</script>', 'title' => '<title>', 'username' => '', 'url' => '/safe', 'title_url' => '/safe?x="quoted"'];
ob_start();
require __DIR__ . '/../templates/reshare-source-preview.php';
$html = ob_get_clean();
check(!str_contains($html, '<script>') && str_contains($html, '&lt;title&gt;')
    && str_contains($html, 'href="/safe?x=&quot;quoted&quot;"'), 'preview escapes title, link and content without JavaScript');
$source_preview['content'] = '[spoiler]gizli[/spoiler]';
ob_start();
require __DIR__ . '/../templates/reshare-source-preview.php';
$html = ob_get_clean();
check(str_contains($html, '<details class="spoiler"><summary>Ekstra</summary><div class="spoiler-content">gizli</div></details>'),
    'external source previews render spoilers');
