<?php
/** CLI-only sharing regressions; no production database or session is opened.
 * Run: php -n -d extension=pdo -d extension=pdo_sqlite tools/test_share_menus.php
 * Run only action label checks: php -n -d extension=pdo -d extension=pdo_sqlite tools/test_share_menus.php --action-labels
 * Run through tahlil indicator checks: php -n -d extension=pdo -d extension=pdo_sqlite tools/test_share_menus.php --tahlil-indicator
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', '/app');
define('SITE_URL', 'https://share.example');
define('USE_CLEAN_URLS', true);
putenv('COMMUNITY_CARDS_ENABLED=0');
require_once __DIR__ . '/../modules/community_cards.php';

$GLOBALS['viewer'] = null;
$GLOBALS['clean_urls'] = true;
$GLOBALS['author'] = ['username' => 'Author', 'is_approved' => 1, 'role' => 'member'];
$_GET = [];
$_REQUEST['sid'] = 'fixture-session-token';
$_SERVER['REQUEST_URI'] = '/app/feed?sid=fixture-session-token';

function get_current_user_id() { return $GLOBALS['viewer']; }
function use_clean_urls() { return $GLOBALS['clean_urls']; }
function get_user_slug($username) {
    $GLOBALS['slug_queries'] = ($GLOBALS['slug_queries'] ?? 0) + 1;
    return $username === 'Author' ? 'author-slug' : null;
}
function get_user($id) { return $GLOBALS['author']; }
function get_user_custom_badge($id) { return null; }
function render_user_avatar($user, $size, $class, $link) { return ''; }
function is_admin() { return false; }
function is_user_premium($id) { return false; }
function get_test_for_post($id) { $GLOBALS['post_test_queries'] = ($GLOBALS['post_test_queries'] ?? 0) + 1; return null; }
function get_test_for_group_post($id) { $GLOBALS['group_test_queries'] = ($GLOBALS['group_test_queries'] ?? 0) + 1; return null; }
function get_post_card_authors(array $ids): array {
    $result = [];
    foreach ($ids as $id) {
        $result[$id] = ['user' => get_user($id), 'rookie' => false, 'tier' => null, 'premium' => false, 'custom_badge' => null];
    }
    return $result;
}
function render_rich_text($text) { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function linkify_text($text) { return $text; }
function format_time($time) { return (string)$time; }
function generate_csrf_token() { return 'fixture-csrf'; }
function get_external_reshare_meta($type, $id, $viewer) { return ['count' => 3, 'user_reshared' => false]; }
function get_post_reshare_meta($id, $viewer) { return ['count' => 2, 'user_reshared' => false]; }
function generate_slug($text) { return 'fixture-event'; }
function get_user_test_result($test, $user_id) { return ['out' => null]; }
function db_connect(): PDO {
    static $pdo;
    if (!$pdo) {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE user_images (id INTEGER, post_id INTEGER, group_post_id INTEGER, user_id INTEGER, deleted_at TEXT, view_count INTEGER)');
    }
    return $pdo;
}

require_once __DIR__ . '/../modules/url_helpers.php';
require_once __DIR__ . '/../modules/groups.php';
require_once __DIR__ . '/../modules/schedule_post/schedule_post.php';
require_once __DIR__ . '/../modules/embed.php';

function check(bool $result, string $label): void {
    if (!$result) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

function menus(string $html): array {
    preg_match_all('~<details class="share-details">.*?</div>\s*</details>~s', $html, $matches);
    return $matches[0];
}

function check_menu(string $menu, string $expected_url, string $label, ?string $expected_embed_url = null): void {
    $valid = str_contains($menu, 'aria-label="Paylaş"')
        && str_contains($menu, 'post-actions.svg?v=3#share')
        && str_contains($menu, '<summary class="share-menu-action">')
        && str_contains($menu, 'composer.svg#link')
        && str_contains($menu, '<span>Bağlantıyı Kopyala</span>')
        && str_contains($menu, 'Bağlantıyı seçip kopyalayın')
        && !preg_match('~linkedin|twitter|facebook|>X</a>~i', $menu)
        && !str_contains($menu, 'fixture-session-token')
        && !preg_match('~<script\b|\bon(?:click|focus|load)\s*=~i', $menu);

    $found = preg_match('~<input type="url" readonly value="([^"]*)"~', $menu, $match);
    $valid = $valid && $found
        && html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') === $expected_url;
    $has_embed = preg_match('~<a class="share-menu-action share-embed-link" href="([^"]+)" target="_blank" rel="noopener noreferrer">.*?composer\.svg#code.*?<span>Bağlantıyı Yerleştir</span>\s*</a>~s', $menu, $embed_match);
    if ($expected_embed_url === null) {
        $valid = $valid && !str_contains($menu, 'share-embed-link');
    } else {
        $valid = $valid && $has_embed
            && html_entity_decode($embed_match[1], ENT_QUOTES, 'UTF-8') === $expected_embed_url;
    }
    check((bool)$valid, $label);
}

function post_card(array $overrides = []): string {
    $post = array_replace([
        'id' => 10, 'user_id' => 7, 'username' => 'Author',
        'content' => 'Post', 'created_at' => '2026-01-01 12:00:00', 'has_edits' => false,
        'approved' => 1, 'parent_id' => null, 'deleted_at' => null, 'scheduled_at' => null,
    ], $overrides);
    $csrf_token = 'fixture-csrf';
    ob_start();
    require __DIR__ . '/../templates/post-card.php';
    return ob_get_clean();
}

function group_card(array $overrides = [], bool $hide_community_card_preview = false): string {
    $gp = array_replace([
        'id' => 20, 'user_id' => 7, 'username' => 'Author', 'slug' => 'film',
        'group_name' => 'Film', 'content' => 'Group post',
        'created_at' => '2026-01-01 12:00:00', 'has_edits' => false,
        'group_is_private' => 0, 'deleted_at' => null, 'scheduled_at' => null,
    ], $overrides);
    $group = ['slug' => 'fallback', 'name' => 'Fallback'];
    $current_user_id = get_current_user_id();
    $csrf_token = 'fixture-csrf';
    ob_start();
    require __DIR__ . '/../templates/group-post-card.php';
    return ob_get_clean();
}

$review = group_card(['card_is_review' => 1, 'card_review_score' => 9, 'test' => null], true);
check(str_contains($review, 'community-rating-icons') && str_contains($review, '4,5 / 5'), 'Card reviews show the author’s current legacy half-point rating');
check(str_contains($review, 'class="community-card-review-label">Değerlendirme</span>') && str_contains($review, 'class="community-card-review-score"') && str_contains($review, 'aria-label="Yazarın değerlendirmesi"'), 'Review label and author rating have separate, accessible layout hooks');
$unrated = group_card(['card_is_review' => 1, 'card_review_score' => null, 'test' => null], true);
check(str_contains($unrated, 'Puan verilmedi') && !str_contains($unrated, 'community-rating-icons'), 'Unrated card reviews do not imply a rating');
check(!str_contains(group_card(['card_is_review' => 0, 'test' => null], true), 'community-card-review-rating'), 'Ordinary card posts are not presented as reviews');

function event_feed_card(array $overrides = []): string {
    $item = ['data' => array_replace([
        'id' => 30, 'event_id' => 40, 'event_title' => 'Fixture event',
        'user_id' => 7, 'username' => 'Author', 'content' => 'Event comment',
        'created_at' => '2026-01-01 12:00:00',
    ], $overrides)];
    ob_start();
    require __DIR__ . '/../templates/event-comment-post-card.php';
    return ob_get_clean();
}

$recent = gmdate('Y-m-d H:i:s', time() - 90);
foreach ([null, 9] as $viewer) {
    $GLOBALS['viewer'] = $viewer;
    check(str_contains(post_card(['review_status' => 'pending', 'test' => null]), 'Bu gönderi inceleme bekliyor; inceleme tamamlanana kadar yeniden paylaşılamaz.'),
        'Pending post displays its review and reshare status for ' . ($viewer ? 'members' : 'guests'));
    foreach ([null, 'approved', 'auto_approved'] as $status) {
        check(!str_contains(post_card(['review_status' => $status, 'test' => null]), 'Bu gönderi inceleme bekliyor'),
            'Non-pending post does not display a review notice');
    }
    check(!str_contains(post_card(['review_status' => 'pending', 'deleted_at' => '2026-01-01', 'test' => null]), 'Bu gönderi inceleme bekliyor'),
        'Deleted post does not display a review notice');
}
foreach ([
    'post' => [post_card(['created_at' => $recent, 'test' => null]), '/app/author-slug/p/10'],
    'group post' => [group_card(['created_at' => $recent, 'test' => null]), '/app/g/film/post/20'],
] as $kind => [$html, $url]) {
    check(str_contains($html, '<a class="post-card-sent" href="' . $url . '" aria-label="Gönderiyi ve yorumları görüntüle: 1 Dakika">1 Dakika</a>'), "$kind time links to the post and its comments");
}

foreach ([null, 9] as $viewer) {
    $GLOBALS['viewer'] = $viewer;
    $post_html = post_card(['test' => null]);
    check(str_contains($post_html, '<details class="reshare-details">')
        && ($viewer ? str_contains($post_html, 'name="post_id" value="10"')
            && str_contains($post_html, 'href="/app/post/10/alinti"')
            : substr_count($post_html, 'class="reshare-menu-item" href="/app/giris"') === 2),
        'Ordinary post renders the reshare menu for ' . ($viewer ? 'member' : 'guest'));
    foreach ([[0, 0], [1, 12]] as [$likes, $comments]) {
        foreach ([
            'post' => [post_card(['like_count' => $likes, 'comment_count' => $comments, 'test' => null]), true],
            'group post' => [group_card(['like_count' => $likes, 'comment_count' => $comments, 'test' => null]), true],
            'event feed comment' => [event_feed_card(['likes_count' => $likes, 'replies_count' => $comments]), true],
            'event detail comment' => [event_detail_card(['likes_count' => $likes]), false],
        ] as $kind => [$html, $has_comment_count]) {
            $actions = ['Beğen' => $likes];
            if ($has_comment_count) {
                $actions['Yorum'] = $comments;
            }
            foreach ($actions as $action => $count) {
                $pattern = '~<(?:a|button)\b[^>]*title="' . $action . ': ' . $count . '"[^>]*aria-label="' . $action . ': ' . $count
                    . '"[^>]*>(?:(?!</(?:a|button)>).)*<span class="post-action-count">' . $count . '</span>~s';
                check((bool)preg_match($pattern, $html), "$kind $action tooltip and accessible name match visible count for " . ($viewer ? 'member' : 'guest'));
            }
        }
        $html = group_card(['test' => null]);
        $like = strpos($html, '#heart');
        $comment = strpos($html, '#comment');
        $reshare = strpos($html, '#repost');
        $quote = strpos($html, '#quote');
        $report = strpos($html, '#report');
        check($like !== false && $comment !== false && $reshare !== false && $quote !== false && $report !== false
            && $like < $comment && $comment < $reshare && $reshare < $quote && $quote < $report,
            'Group feed buttons match main feed order for ' . ($viewer ? 'member' : 'guest'));
        check(!str_contains(group_card(['test' => null, 'scheduled_at' => '2999-01-01 00:00:00']), '#repost')
            && !str_contains(group_card(['test' => null, 'deleted_at' => '2026-01-01']), '#repost'),
            'Scheduled or deleted group posts have no reshare button');
    }
}
$GLOBALS['viewer'] = null;
if (($argv[1] ?? '') === '--action-labels') {
    exit;
}

set_error_handler(function($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});
$GLOBALS['slug_queries'] = 0;
post_card(['test' => null, 'content' => null]);
check($GLOBALS['slug_queries'] === 2, 'Post permalink is resolved once and reused across actions and sharing');
group_card(['test' => null, 'content' => null]);
check(empty($GLOBALS['post_test_queries']) && empty($GLOBALS['group_test_queries']), 'Preloaded null tests do not trigger database lookups');
post_card();
group_card();
check($GLOBALS['post_test_queries'] === 1 && $GLOBALS['group_test_queries'] === 1, 'Cards without preloaded test keys retain standalone lookups');
$nullable_test = [
    'id' => 1, 'title' => null,
    'questions' => [['id' => 1, 'question_text' => null, 'options' => [['id' => 1, 'label' => null]]]],
];
check(str_contains(post_card(['test' => $nullable_test]), 'class="test-form"'), 'Nullable test titles, results, questions and option labels render without warnings');
check(str_contains(group_card(['test' => $nullable_test]), 'class="test-form"'), 'Group test cards also render nullable text safely');
$group_indicator = ['name' => 'Yatırım & Co', 'slug' => 'yatirim'];
$group_test_html = post_card(['test' => $nullable_test, 'test_group' => $group_indicator]);
check(str_contains($group_test_html, '<a href="/app/g/yatirim" class="group-post-label">Yatırım &amp; Co</a>'),
    'Main feed test shows a linked, escaped group indicator');
check(!str_contains(post_card(['test' => null, 'test_group' => $group_indicator]), 'class="group-post-label"')
    && !str_contains(post_card(['test' => $nullable_test]), 'class="group-post-label"')
    && !str_contains(post_card(['test' => $nullable_test, 'test_group' => $group_indicator, 'deleted_at' => '2026-01-02']), 'class="group-post-label"'),
    'Non-test, ungrouped and deleted posts do not show a group indicator');
restore_error_handler();
if (($argv[1] ?? '') === '--tahlil-indicator') {
    exit;
}

$GLOBALS['viewer'] = 7;
$image_fixture = ['id' => 77, 'user_id' => 7, 'publish_date' => null];
foreach ([post_card(['image' => $image_fixture]), group_card(['image' => $image_fixture])] as $html) {
    check(str_contains($html, 'src="/app/photo_img.php?id=77&amp;w=720"'), 'Photo cards use the server-generated display image');
    check(str_contains($html, 'href="/app/photo_view.php?id=77&amp;download=1"'), 'Photo cards link to the protected full-resolution download');
}

function event_detail_card(array $overrides = []): string {
    $cm = array_replace([
        'id' => 30, 'event_id' => 40, 'user_id' => 7,
        'username' => 'Author', 'content' => 'Event comment',
        'created_at' => '2026-01-01 12:00:00', 'replies' => [],
    ], $overrides);
    $detail = ['id' => 40, 'title' => 'Fixture event'];
    ob_start();
    require __DIR__ . '/../templates/event-comment-card.php';
    return ob_get_clean();
}

foreach ([null, 7] as $viewer) {
    $GLOBALS['viewer'] = $viewer;
    $role = $viewer ? 'Member' : 'Guest';
    $post_menus = menus(post_card());
    check(count($post_menus) === 1, "$role sees one ordinary-post share menu");
    check_menu($post_menus[0], 'https://share.example/app/author-slug/p/10', "$role ordinary post offers its permalink and embed code",
        'https://share.example/app/embed.php?type=post&id=10&mode=code');

    $group_menus = menus(group_card());
    check(count($group_menus) === 1, "$role sees one group-post share menu");
    check_menu($group_menus[0], 'https://share.example/app/g/film/post/20', "$role public group post offers its permalink and embed code",
        'https://share.example/app/embed.php?type=group&id=20&mode=code');
    check(str_contains($group_menus[0], 'Özel topluluk gönderilerini'), "$role sees the private-group access notice");

    $event_menus = menus(event_feed_card());
    check(count($event_menus) === 1, "$role sees one event-comment share menu");
    check_menu($event_menus[0], 'https://share.example/app/etkinlik/fixture-event/40#comment-30', "$role event-comment links include the comment anchor");
    check(str_contains($event_menus[0], 'premium üyeler'), "$role sees the event access notice");

    $detail_menus = menus(event_detail_card());
    check(count($detail_menus) === 1, "$role sees the event-comment menu on its detail page");
    check_menu($detail_menus[0], 'https://share.example/app/etkinlik/fixture-event/40#comment-30', "$role event detail shares the same comment");
}

check(menus(post_card(['deleted_at' => '2026-01-02'])) === [], 'Deleted ordinary posts have no share menu');
check(menus(group_card(['deleted_at' => '2026-01-02'])) === [], 'Deleted group posts have no share menu');
check(menus(event_feed_card(['deleted_at' => '2026-01-02'])) === [], 'Deleted event comments have no feed share menu');
check(menus(event_detail_card(['deleted_at' => '2026-01-02'])) === [], 'Deleted event comments have no detail share menu');

$future = gmdate('Y-m-d H:i:s', time() + 3600);
foreach ([
    ['approved' => 0],
    ['parent_id' => 1],
    ['scheduled_at' => $future],
] as $overrides) {
    $menu = menus(post_card($overrides))[0];
    check_menu($menu, 'https://share.example/app/author-slug/p/10', 'Nonpublic ordinary post keeps manual copy but has no embed');
}
foreach ([
    ['group_is_private' => 1],
    ['group_is_private' => null],
    ['scheduled_at' => $future],
] as $overrides) {
    $menu = menus(group_card($overrides))[0];
    check_menu($menu, 'https://share.example/app/g/film/post/20', 'Private, unknown, or scheduled group post has no embed');
}

$GLOBALS['author'] = ['username' => 'Author', 'is_approved' => 0, 'role' => 'member'];
check_menu(menus(post_card())[0], 'https://share.example/app/author-slug/p/10', 'Post by an unapproved non-rookie has no embed');
$GLOBALS['author'] = null;
check_menu(menus(group_card())[0], 'https://share.example/app/g/film/post/20', 'Post by a deleted group author has no embed');
$GLOBALS['author'] = ['username' => 'Author', 'is_approved' => 1, 'role' => 'member'];

$group_detail = ['id' => 20, 'is_private' => 0, 'scheduled_at' => null, 'deleted_at' => null];
check(embed_share_url('group', $group_detail, $GLOBALS['author']) === '/app/embed.php?type=group&id=20&mode=code', 'Public group detail exposes the embed-code page');
$group_detail['is_private'] = 1;
check(embed_share_url('group', $group_detail, $GLOBALS['author']) === null, 'Private group detail does not expose the embed-code page');

$nested = event_detail_card(['replies' => [[
    'id' => 31, 'event_id' => 40, 'user_id' => 8, 'username' => 'Other',
    'content' => 'Nested', 'created_at' => '2026-01-01 12:00:00', 'replies' => [],
]]]);
$nested_menus = menus($nested);
check(count($nested_menus) === 2, 'Nested event comments each have a share menu');
check_menu($nested_menus[0], 'https://share.example/app/etkinlik/fixture-event/40#comment-30', 'Parent event comment keeps its own anchor');
check_menu($nested_menus[1], 'https://share.example/app/etkinlik/fixture-event/40#comment-31', 'Nested event comment uses its own anchor');

$GLOBALS['clean_urls'] = false;
$legacy_menus = menus(event_feed_card());
check_menu($legacy_menus[0], 'https://share.example/app/event_view.php?id=40#comment-30', 'Legacy event URL keeps its query and comment anchor');

$share = [
    'path' => '/app/post?id=1&text="quoted"#part',
    'embed_path' => '/app/embed.php?type=post&id=1&mode=code',
];
ob_start();
require __DIR__ . '/../templates/share-menu.php';
$escaped_menu = ob_get_clean();
check_menu($escaped_menu, 'https://share.example/app/post?id=1&text="quoted"#part', 'Query strings and quotes are safely escaped',
    'https://share.example/app/embed.php?type=post&id=1&mode=code');
check(str_contains($escaped_menu, '&amp;text=&quot;quoted&quot;'), 'Copy field escapes HTML-sensitive characters');
