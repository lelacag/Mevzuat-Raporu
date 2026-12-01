<?php
/** CLI-only journal draft regressions using an in-memory database. */
namespace ArticleDraftTest;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use PDO;
class PageExit extends \RuntimeException {}
define(__NAMESPACE__ . '\BASE_PATH', '');
define(__NAMESPACE__ . '\ARTICLE_TITLE_MAX', 160);
define(__NAMESPACE__ . '\ARTICLE_SUBTITLE_MAX', 240);
define(__NAMESPACE__ . '\ARTICLE_BODY_MAX', 20000);

function db_connect() { return $GLOBALS['db']; }
function get_current_user_id() { return $GLOBALS['user']; }
function is_admin() { return false; }
function is_user_creation_restricted($user) { return false; }
function ensure_articles_table() { return true; }
function get_article($id) { return null; }
function require_csrf() {
    if (($_POST['csrf_token'] ?? '') !== 'token') {
        http_response_code(403);
        throw new PageExit();
    }
}
function generate_csrf_token() { return 'token'; }
function header($value, ...$args) { $GLOBALS['redirect'] = $value; }
function http_response_code($status = null) {
    if ($status !== null) $GLOBALS['status'] = $status;
    return $GLOBALS['status'];
}
function format_time($time) { return $time; }
function article_append_marker($body, $type, $post) { return $body . ' [link]'; }
function render_rich_text($body) { return htmlspecialchars($body, ENT_QUOTES, 'UTF-8'); }
function mention_resolution_enabled() { return false; }
function article_normalize_fields($title, $subtitle, $body, $kind) {
    return ['title' => $title ?: 'Günlük', 'subtitle' => $subtitle, 'body' => $body,
        'errors' => trim($body) === '' ? ['Günlük metni gerekli.'] : []];
}
function article_store_uploaded_images($user, $files, $keep) { return ['ids' => $keep]; }
function article_excerpt($title, $body) { return $title . ' ' . $body; }
function create_post($user, $excerpt) { $GLOBALS['posts'][] = $excerpt; return ['id' => 42]; }
function create_article($user, $title, $subtitle, $body, $post, $groupPost, $images, $kind) {
    $GLOBALS['published'] = compact('user', 'title', 'body', 'post', 'groupPost', 'images');
    return ['id' => 50, 'slug' => 'published'];
}
function enqueue_group_post_emails($id) {}

class Database extends PDO {
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false {
        if ($query === "SHOW TABLES LIKE 'article_drafts'") {
            $query = "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'article_drafts'";
        } elseif ($query === 'SHOW COLUMNS FROM article_drafts') {
            $query = "SELECT name FROM pragma_table_info('article_drafts')";
        }
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
    public function exec(string $statement): int|false {
        if ($statement === 'ALTER TABLE article_drafts ADD COLUMN group_id INT UNSIGNED DEFAULT NULL AFTER user_id') {
            $statement = 'ALTER TABLE article_drafts ADD COLUMN group_id INTEGER DEFAULT NULL';
        } elseif (str_contains($statement, 'UPDATE article_drafts d JOIN groups_table')) {
            $statement = 'UPDATE article_drafts SET group_id = g.id FROM groups_table g
                WHERE g.slug = article_drafts.group_slug AND article_drafts.group_id IS NULL AND article_drafts.group_slug IS NOT NULL';
        }
        return parent::exec($statement);
    }
}
$db = new Database('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->sqliteCreateFunction('NOW', static fn() => '2026-01-01 12:00:00');
$db->exec('CREATE TABLE article_drafts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, group_slug TEXT, title TEXT, subtitle TEXT, body TEXT, image_ids TEXT, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE user_images (id INTEGER PRIMARY KEY, user_id INTEGER, filename TEXT, publish_date TEXT, deleted_at TEXT, post_id INTEGER, group_post_id INTEGER)');
$db->exec("INSERT INTO user_images (id, user_id, filename) VALUES (10, 7, 'cover.jpg'), (11, 7, 'other.jpg'), (12, 8, 'private.jpg')");
$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, image_id INTEGER)');
$db->exec('CREATE TABLE groups_table (id INTEGER PRIMARY KEY, slug TEXT, name TEXT)');
$db->exec("INSERT INTO groups_table VALUES (3, 'group', 'Group')");
$db->exec('CREATE TABLE group_members (group_id INTEGER, user_id INTEGER, role TEXT)');
$db->exec("INSERT INTO group_members VALUES (3, 7, 'member')");
$db->exec('CREATE TABLE group_posts (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER, user_id INTEGER, content TEXT, image_id INTEGER, scheduled_at TEXT)');

$module = file_get_contents(__DIR__ . '/../modules/articles.php');
$start = strpos($module, "if (!function_exists('ensure_article_drafts_table'))");
$end = strpos($module, "if (!function_exists('ensure_articles_table'))", $start);
eval('namespace ArticleDraftTest; use PDO; use Throwable; ' . substr($module, $start, $end - $start));
$db->exec("INSERT INTO article_drafts (user_id, group_slug, title, subtitle, body, image_ids)
    VALUES (7, 'group', 'Legacy draft', '', 'Preserved body', '[]')");
check(ensure_article_drafts_table(), 'Existing draft schema is upgraded');
$legacy = $db->query('SELECT * FROM article_drafts')->fetch(PDO::FETCH_ASSOC);
check((int)$legacy['group_id'] === 3 && $legacy['body'] === 'Preserved body', 'Migration preserves existing drafts and resolves group IDs');
$db->exec('DELETE FROM article_drafts');
$db->exec("DELETE FROM sqlite_sequence WHERE name = 'article_drafts'");

$source = file_get_contents(__DIR__ . '/../article_edit.php');
$source = preg_replace("~require_once __DIR__ \\. '/includes/(header|footer)\\.php';~", '', $source);
$source = str_replace('exit;', 'return;', $source);
$source = preg_replace("~exit\\('([^']*)'\\);~", 'return;', $source);
$controller = substr($source, 5);

function request(array $get = [], ?array $post = null): array {
    global $controller;
    $_GET = $get;
    $_POST = $post === null ? [] : $post + ['csrf_token' => 'token'];
    $_FILES = [];
    $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
    $GLOBALS['redirect'] = null;
    http_response_code(200);
    ob_start();
    try {
        eval('namespace ArticleDraftTest; use PDO; use Throwable; use RuntimeException; ' . $controller);
    } catch (PageExit $e) {
    }
    return ['html' => ob_get_clean(), 'redirect' => $GLOBALS['redirect'], 'status' => http_response_code()];
}
function check(bool $ok, string $label): void {
    if (!$ok) throw new \RuntimeException('FAIL: ' . $label);
    echo "PASS: $label\n";
}

$_SESSION = [];
$GLOBALS['user'] = 7;
$GLOBALS['posts'] = [];
$fields = ['title' => 'First draft', 'subtitle' => 'Subtitle', 'body' => '', 'keep_image' => [10, 11, 12]];
$r = request([], $fields + ['save_article_draft' => '1']);
check($r['redirect'] === 'Location: /gunluk/olustur?draft=1' && !$GLOBALS['posts'], 'Save incomplete draft without publishing');
$_SESSION = [];
$r = request(['draft' => 1]);
check(str_contains($r['html'], 'value="First draft"') && str_contains($r['html'], 'value="Subtitle"')
    && str_contains($r['html'], 'value="10"') && str_contains($r['html'], 'value="11"')
    && !str_contains($r['html'], 'value="12"'), 'Resume persisted fields and owned images in a new session');
$r = request(['draft' => 1], ['title' => 'Changed', 'subtitle' => '', 'body' => 'Content', 'keep_image' => [11], 'save_article_draft' => '1']);
check($r['redirect'] === 'Location: /gunluk/olustur?draft=1'
    && (int)$db->query('SELECT COUNT(*) FROM article_drafts')->fetchColumn() === 1, 'Saving again updates the same draft');
$r = request([], ['title' => '<Second>', 'body' => 'Text', 'save_article_draft' => '1']);
check($r['redirect'] === 'Location: /gunluk/olustur?draft=2', 'New draft is independent');
$r = request();
check(str_contains($r['html'], 'Changed') && str_contains($r['html'], '&lt;Second&gt;'), 'Sidebar lists and escapes owned drafts');
$_SESSION = [];
$r = request(['draft' => 2], ['title' => 'Toolbar change', 'body' => 'Working', 'insert_type' => 'link']);
$r = request(['draft' => 2]);
check(str_contains($r['html'], 'Toolbar change') && str_contains($r['html'], 'Working [link]'), 'Toolbar actions preserve unsaved changes for the selected draft');
$_SESSION = [];
$r = request(['draft' => 2], ['title' => 'Empty', 'body' => '', 'publish' => '1']);
check(str_contains($r['html'], 'Günlük metni gerekli.') && !$GLOBALS['posts'], 'Publishing still requires journal text');
$GLOBALS['user'] = 8;
$r = request(['draft' => 1]);
check($r['status'] === 404, 'Another user cannot open a draft');
$r = request();
check(!str_contains($r['html'], 'Changed'), 'Sidebar excludes other users drafts');
$GLOBALS['user'] = 7;
$_SESSION = [];
$r = request(['draft' => 1], ['title' => 'Changed', 'body' => 'Content', 'keep_image' => [11], 'publish' => '1']);
check($r['redirect'] === 'Location: /gunluk/published/50' && $GLOBALS['published']['images'] === [11]
    && (int)$db->query('SELECT COUNT(*) FROM article_drafts WHERE id = 1')->fetchColumn() === 0, 'Publishing removes only the published draft and preserves images');
$r = request(['slug' => 'group'], ['group_slug' => 'group', 'title' => 'Group draft', 'body' => 'Text', 'save_article_draft' => '1']);
check($r['redirect'] === 'Location: /gunluk/olustur?draft=3', 'Group draft saved');
$_SESSION = [];
$db->exec("UPDATE groups_table SET slug = 'renamed-group' WHERE id = 3");
$r = request(['draft' => 3]);
check(str_contains($r['html'], 'Gruba: Group') && str_contains($r['html'], 'value="renamed-group"'), 'Group context survives a new session and slug change');
$db->exec('DELETE FROM group_members');
$r = request(['draft' => 3], ['title' => 'Group draft', 'body' => 'Text', 'publish' => '1']);
check(str_contains($r['html'], 'üye olmalısınız') && (int)$db->query('SELECT COUNT(*) FROM article_drafts WHERE id = 3')->fetchColumn() === 1, 'Publishing rechecks group membership and retains draft');
$db->exec('DELETE FROM groups_table');
$_SESSION = [];
$r = request(['draft' => 3], ['title' => 'Recovered', 'body' => 'Text', 'save_article_draft' => '1']);
check($r['redirect'] === 'Location: /gunluk/olustur?draft=3', 'Draft remains editable when its group no longer exists');
$r = request(['draft' => 3], ['title' => 'Recovered', 'body' => 'Text', 'publish' => '1']);
check(str_contains($r['html'], 'Topluluğu bulunamayan taslak paylaşılamaz')
    && (int)$db->query('SELECT COUNT(*) FROM article_drafts WHERE id = 3')->fetchColumn() === 1, 'Missing group cannot redirect publication to the public feed');
$db->exec("UPDATE article_drafts SET group_id = NULL, group_slug = 'deleted-group' WHERE id = 3");
$_SESSION = [];
$r = request(['draft' => 3], ['title' => 'Legacy group', 'body' => 'Text', 'publish' => '1']);
check(str_contains($r['html'], 'Topluluğu bulunamayan taslak paylaşılamaz'),
    'Unresolved legacy group slug cannot become a public draft');

$_SESSION = [];
$r = request(['draft' => 2]);
check(str_contains($r['html'], 'name="delete_article_draft"'), 'Saved draft offers a delete button');
$r = request();
check(!str_contains($r['html'], 'name="delete_article_draft"'), 'Unsaved journal does not offer draft deletion');
$r = request(['draft' => 2], ['delete_article_draft' => '1', 'title' => '<Unsaved>', 'body' => 'Unsaved text']);
check(str_contains($r['html'], 'name="confirm_delete_article_draft"') && str_contains($r['html'], '&lt;Unsaved&gt;')
    && (int)$db->query('SELECT COUNT(*) FROM article_drafts WHERE id = 2')->fetchColumn() === 1, 'Delete request shows confirmation without deleting');
$r = request(['draft' => 2], ['cancel_delete_article_draft' => '1']);
check($r['redirect'] === 'Location: /gunluk/olustur?draft=2', 'Cancel returns to the selected draft');
$r = request(['draft' => 2]);
check(str_contains($r['html'], 'Unsaved text') && str_contains($r['html'], '&lt;Unsaved&gt;'), 'Cancel preserves unsaved editor changes');
$r = request(['draft' => 2], ['confirm_delete_article_draft' => '1', 'csrf_token' => 'invalid']);
check($r['status'] === 403 && (int)$db->query('SELECT COUNT(*) FROM article_drafts WHERE id = 2')->fetchColumn() === 1, 'Deletion requires valid CSRF');
$GLOBALS['user'] = 8;
$r = request(['draft' => 2], ['confirm_delete_article_draft' => '1']);
check($r['status'] === 404 && (int)$db->query('SELECT COUNT(*) FROM article_drafts WHERE id = 2')->fetchColumn() === 1, 'Another user cannot delete a draft');
$GLOBALS['user'] = 7;
$db->exec("CREATE TRIGGER reject_delete BEFORE DELETE ON article_drafts BEGIN SELECT RAISE(ABORT, 'fixture deletion failure'); END");
$r = request(['draft' => 2], ['confirm_delete_article_draft' => '1']);
check(str_contains($r['html'], 'Taslak silinemedi.') && str_contains($r['html'], 'name="confirm_delete_article_draft"')
    && (int)$db->query('SELECT COUNT(*) FROM article_drafts WHERE id = 2')->fetchColumn() === 1, 'Deletion failure is visible and can be retried');
$db->exec('DROP TRIGGER reject_delete');
$r = request(['draft' => 2], ['confirm_delete_article_draft' => '1']);
check($r['redirect'] === 'Location: /gunluk/olustur'
    && (int)$db->query('SELECT COUNT(*) FROM article_drafts WHERE id = 2')->fetchColumn() === 0
    && (int)$db->query('SELECT COUNT(*) FROM article_drafts WHERE id = 3')->fetchColumn() === 1
    && !isset($_SESSION['article_drafts']['d2'])
    && (int)$db->query('SELECT COUNT(*) FROM user_images WHERE deleted_at IS NULL')->fetchColumn() === 3,
    'Confirmed deletion removes only selected draft and its session state, not other drafts or images');
