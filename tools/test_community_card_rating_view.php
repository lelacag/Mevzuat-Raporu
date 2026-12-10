<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/community-card-view-' . bin2hex(random_bytes(8));
mkdir($tmp);
mkdir($tmp . '/includes');
copy($root . '/community_cards.php', $tmp . '/community_cards.php');
symlink($root . '/assets', $tmp . '/assets');
symlink($root . '/modules', $tmp . '/modules');
symlink($root . '/templates', $tmp . '/templates');
symlink($root . '/includes/community-card-stream-actions.php', $tmp . '/includes/community-card-stream-actions.php');
$header = <<<'PHP'
<?php
define('BASE_PATH', '');
putenv('COMMUNITY_CARDS_ENABLED=1');
$case = $argv[1];
$_SESSION = [];
$_GET = ['group_slug' => 'film', 'id' => 1, 'card_slug' => 'fixture'];
$_POST = [];
$_SERVER['REQUEST_METHOD'] = 'GET';
$csrf_token = 'fixture';
$current_user_id = $case === 'guest' ? null : 1;
function get_current_user_id() { global $current_user_id; return $current_user_id; }
function is_admin() { global $case; return $case === 'streaming_admin'; }
function generate_slug($title) { return strtolower($title); }
function group_url($slug) { return '/g/' . $slug; }
function is_user_creation_restricted($user) { return false; }
function defters_enabled($pdo) { return false; }
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->sqliteCreateFunction('UTC_TIMESTAMP', fn() => '2026-12-08 14:00:00');
$pdo->exec("CREATE TABLE groups_table(id INTEGER, name TEXT, slug TEXT, is_private INTEGER);
    CREATE TABLE group_members(group_id INTEGER, user_id INTEGER);
    CREATE TABLE community_card_settings(group_id INTEGER, card_type TEXT, enabled INTEGER);
    CREATE TABLE community_cards(id INTEGER, group_id INTEGER, user_id INTEGER, card_type TEXT, title TEXT, details TEXT, image_mime TEXT, created_at TEXT);
    CREATE TABLE users(id INTEGER, username TEXT, deleted_at TEXT);
    CREATE TABLE community_card_ratings(card_id INTEGER, user_id INTEGER, score INTEGER);
    CREATE TABLE community_card_stream_links(id INTEGER PRIMARY KEY, card_id INTEGER, provider TEXT, url TEXT);
    CREATE TABLE community_card_posts(post_id INTEGER, card_id INTEGER, is_review INTEGER);
    CREATE TABLE group_posts(id INTEGER, group_id INTEGER, user_id INTEGER, content TEXT, created_at TEXT, scheduled_at TEXT, deleted_at TEXT);
    CREATE TABLE group_post_edits(post_id INTEGER);
    CREATE TABLE group_post_likes(post_id INTEGER, user_id INTEGER);
    CREATE TABLE group_post_comments(post_id INTEGER);
    INSERT INTO groups_table VALUES(1, 'Film', 'film', 0);
    INSERT INTO group_members VALUES(1, 1);
    INSERT INTO community_card_settings VALUES(1, 'film', 1);
    ALTER TABLE community_cards ADD COLUMN moderation_status TEXT DEFAULT 'approved';
    ALTER TABLE community_cards ADD COLUMN moderation_reason TEXT;
    ALTER TABLE community_cards ADD COLUMN reviewed_by INTEGER;
    ALTER TABLE community_cards ADD COLUMN reviewed_at TEXT;
    ALTER TABLE community_cards ADD COLUMN revision INTEGER DEFAULT 1;
    INSERT INTO community_cards (id, group_id, user_id, card_type, title, details, image_mime, created_at) VALUES(1, 1, 1, 'film', 'Fixture', '{\"kind\":\"Film\",\"year\":\"2021\"}', NULL, '2026-12-01');
    INSERT INTO users VALUES(1, 'tester', NULL);");
if ($case !== 'unrated') {
    $stmt = $pdo->prepare('INSERT INTO community_card_ratings VALUES(1, 1, ?)');
    $stmt->execute([$case === 'half' ? 9 : 0]);
}
require CARD_TEST_ROOT . '/modules/community_cards.php';
if (in_array($case, ['streaming', 'streaming_admin'], true)) {
    $stmt = $pdo->prepare('INSERT INTO community_card_stream_links VALUES(1, 1, ?, ?)');
    $stmt->execute(['Apple TV', 'https://example.com/watch?a=1&b=2']);
}
PHP;
file_put_contents($tmp . '/includes/header.php', "<?php define('CARD_TEST_ROOT', " . var_export($root, true) . "); ?>\n" . $header);
file_put_contents($tmp . '/includes/footer.php', '<?php');

try {
    foreach (['zero', 'unrated', 'half', 'guest', 'streaming', 'streaming_admin'] as $case) {
        $process = proc_open([PHP_BINARY, $tmp . '/community_cards.php', $case], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start rating view fixture');
        }
        fclose($pipes[0]);
        $html = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException("Rating view fixture failed: $errors");
        }
        $doc = new DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new DOMXPath($doc);
        $block = $xpath->query('//section[contains(@class, "community-cards-rating-block")]')->item(0);
        if (!$block || $xpath->query('.//*[contains(@class, "community-rating-icons")]', $block)->length !== 0) {
            throw new RuntimeException("$case: community average should not have a second set of gavels");
        }
        $buttons = $xpath->query('.//button[@name="score"]', $block)->length;
        if ($buttons !== ($case === 'guest' ? 0 : 6)) {
            throw new RuntimeException("$case: incorrect rating controls");
        }
        $text = preg_replace('/\s+/u', ' ', $block->textContent);
        if ($case === 'zero' && (!str_contains($text, '0,0 / 5') || $xpath->query('.//button[@value="0" and @aria-current="true"]', $block)->length !== 1)) {
            throw new RuntimeException('Zero must be displayed and selected as a rating');
        }
        if ($case === 'unrated' && (!str_contains($text, 'Henüz puan yok') || !str_contains($text, 'Senin puanın: henüz yok'))) {
            throw new RuntimeException('Unrated state must be distinct from zero');
        }
        if ($case === 'half' && (!str_contains($text, '4,5 / 5') || !str_contains($text, 'Önceki yarım puanın korunuyor'))) {
            throw new RuntimeException('Existing half-point rating must remain visible');
        }
        if ($case !== 'guest' && !str_contains($text, 'Puan seçince kaydedilir.')) {
            throw new RuntimeException("$case: missing direct-submit explanation");
        }
        if (in_array($case, ['streaming', 'streaming_admin'], true)) {
            $streaming = $xpath->query('//section[contains(@class, "community-cards-streaming")]')->item(0);
            if (!$streaming || $xpath->query('.//a[@href="https://example.com/watch?a=1&b=2" and @rel="noopener noreferrer"]', $streaming)->length !== 1
                || !str_contains($streaming->textContent, 'Apple TV')
                || $xpath->query('.//a//span[contains(@class, "community-stream-icon") and text()="TV"]', $streaming)->length !== 1) {
                throw new RuntimeException('Manual streaming links should be rendered safely');
            }
            $forms = $xpath->query('.//form', $streaming)->length;
            if ($forms !== ($case === 'streaming_admin' ? 2 : 0)) {
                throw new RuntimeException('Only admins may see streaming link forms');
            }
            if ($case === 'streaming_admin'
                && ($xpath->query('.//input[@name="provider" and @value="Netflix"]', $streaming)->length !== 1
                    || $xpath->query('.//input[@name="provider" and @value="__other__"]', $streaming)->length !== 1
                    || $xpath->query('.//input[@name="provider_other"]', $streaming)->length !== 1)) {
                throw new RuntimeException('Admins can select a platform or enter another');
            }
        }
        echo "PASS: $case rating view\n";
    }
} finally {
    unlink($tmp . '/community_cards.php');
    unlink($tmp . '/assets');
    unlink($tmp . '/modules');
    unlink($tmp . '/templates');
    unlink($tmp . '/includes/community-card-stream-actions.php');
    unlink($tmp . '/includes/header.php');
    unlink($tmp . '/includes/footer.php');
    rmdir($tmp . '/includes');
    rmdir($tmp);
}
