<?php
/** CLI-only embed regressions; no production database or session is opened.
 * Run: php -n tools/test_embeds.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', '/app');
define('SITE_URL', 'https://share.example');
define('USE_CLEAN_URLS', true);

$_GET['sid'] = 'fixture-session-token';
$_COOKIE['PHPSESSID'] = 'fixture-session-token';
$_SERVER['REQUEST_URI'] = '/app/embed.php?sid=fixture-session-token';

function get_user_slug($username) { return 'author-slug'; }

class EmbedFixtureStatement {
    private array $rows;
    public function __construct(array $rows) { $this->rows = $rows; }
    public function fetch() { return array_shift($this->rows) ?: false; }
    public function fetchAll(): array { return $this->rows; }
}

function query($sql, $params = []) {
    $GLOBALS['embed_queries'][] = [$sql, $params];
    if (str_contains($sql, 'FROM posts p JOIN users u')) {
        $row = $GLOBALS['embed_post'];
    } elseif (str_contains($sql, 'FROM group_posts gp')) {
        $row = $GLOBALS['embed_group'];
    } elseif (str_contains($sql, 'FROM articles WHERE')) {
        $row = $GLOBALS['embed_article'];
    } elseif (str_contains($sql, 'FROM polls WHERE')) {
        $row = $GLOBALS['embed_poll'];
    } elseif (str_contains($sql, 'FROM post_tests pt')) {
        $row = $GLOBALS['embed_test'];
    } elseif (str_contains($sql, 'FROM poll_options WHERE')) {
        return new EmbedFixtureStatement($GLOBALS['embed_options']);
    } elseif (str_contains($sql, 'FROM test_questions WHERE')) {
        return new EmbedFixtureStatement($GLOBALS['embed_questions']);
    } elseif (str_contains($sql, 'FROM question_options')) {
        return new EmbedFixtureStatement($GLOBALS['embed_test_options']);
    } else {
        throw new RuntimeException('Unexpected fixture query: ' . $sql);
    }
    return new EmbedFixtureStatement($row === null ? [] : [$row]);
}

require_once __DIR__ . '/../modules/url_helpers.php';
require_once __DIR__ . '/../modules/text.php';
require_once __DIR__ . '/../includes/time_helper.php';
require_once __DIR__ . '/../modules/schedule_post/schedule_post.php';
require_once __DIR__ . '/../modules/embed.php';

function check_embed(bool $result, string $label): void {
    if (!$result) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

function throws_embed(callable $fn, string $exception): bool {
    try {
        $fn();
    } catch (Exception $e) {
        return $e instanceof $exception;
    }
    return false;
}

$post = [
    'id' => 10, 'user_id' => 7, 'username' => 'Author',
    'content' => 'Public <script>bad()</script>', 'created_at' => '2026-01-01 12:00:00',
    'image_id' => null, 'deleted_at' => null, 'author_deleted_at' => null,
    'scheduled_at' => null, 'parent_id' => null, 'approved' => 1,
    'author_is_approved' => 1, 'author_role' => 'member', 'author_post_number' => 1,
];
$group = [
    'id' => 20, 'user_id' => 7, 'username' => 'Author', 'content' => 'Group content',
    'created_at' => '2026-01-01 12:00:00', 'image_id' => null,
    'deleted_at' => null, 'author_deleted_at' => null, 'scheduled_at' => null,
    'group_is_private' => 0, 'group_slug' => 'film', 'group_name' => 'Film <&>',
];

check_embed(embed_row_is_public('post', $post), 'Approved public post is embeddable');
check_embed(embed_row_is_public('group', $group), 'Public group post is embeddable');
$future = gmdate('Y-m-d H:i:s', time() + 3600);
$past = gmdate('Y-m-d H:i:s', time() - 3600);
foreach ([
    ['deleted_at' => '2026-01-02 00:00:00'],
    ['author_deleted_at' => '2026-01-02 00:00:00'],
    ['scheduled_at' => $future],
    ['scheduled_at' => 'not-a-date'],
    ['approved' => 0],
    ['parent_id' => 8],
    ['author_is_approved' => 0, 'author_role' => 'member'],
    ['author_is_approved' => 0, 'author_role' => 'rookie', 'author_post_number' => 0],
    ['author_is_approved' => 0, 'author_role' => 'rookie', 'author_post_number' => 11],
] as $overrides) {
    check_embed(!embed_row_is_public('post', array_replace($post, $overrides)), 'Nonpublic ordinary post is rejected: ' . implode(', ', array_keys($overrides)));
}
foreach ([
    ['group_is_private' => 1],
    ['group_is_private' => null],
    ['group_is_private' => 'unknown'],
    ['deleted_at' => '2026-01-02 00:00:00'],
    ['author_deleted_at' => '2026-01-02 00:00:00'],
    ['scheduled_at' => $future],
] as $overrides) {
    check_embed(!embed_row_is_public('group', array_replace($group, $overrides)), 'Nonpublic group post is rejected: ' . implode(', ', array_keys($overrides)));
}
check_embed(embed_row_is_public('post', array_replace($post, ['scheduled_at' => $past])), 'A due scheduled post is public');
check_embed(embed_row_is_public('group', array_replace($group, ['group_is_private' => '0', 'scheduled_at' => $past])), 'A due public group post is public');
foreach ([1, 10] as $number) {
    check_embed(embed_row_is_public('post', array_replace($post, [
        'author_is_approved' => 0, 'author_role' => 'rookie', 'author_post_number' => $number,
    ])), "Rookie public-post boundary $number is allowed");
}
$missing = $group;
unset($missing['group_is_private']);
check_embed(throws_embed(fn() => embed_row_is_public('group', $missing), UnexpectedValueException::class), 'Missing privacy data fails closed explicitly');
check_embed(throws_embed(fn() => embed_url('event', 1), InvalidArgumentException::class), 'Unsupported embed type is rejected');
check_embed(throws_embed(fn() => embed_url('post', 0), InvalidArgumentException::class), 'Invalid embed ID is rejected');
check_embed(throws_embed(fn() => get_public_embed_post('group', -1), InvalidArgumentException::class), 'Invalid lookup ID is rejected');
check_embed(embed_url('post', 10, true) === '/app/embed.php?type=post&id=10&mode=code', 'Embed-code URL uses the configured base path');

$GLOBALS['embed_queries'] = [];
$GLOBALS['embed_post'] = $post;
$GLOBALS['embed_group'] = $group;
$GLOBALS['embed_article'] = null;
$GLOBALS['embed_poll'] = null;
$GLOBALS['embed_test'] = null;
$GLOBALS['embed_options'] = [];
$GLOBALS['embed_questions'] = [];
$GLOBALS['embed_test_options'] = [];

check_embed(get_public_embed_post('post', 10) === $post, 'Post lookup returns its public row');
check_embed(get_public_embed_post('group', 20) === $group, 'Group lookup returns its public row');
$GLOBALS['embed_group']['group_is_private'] = 1;
check_embed(get_public_embed_post('group', 20) === null, 'Previously public group post is denied after becoming private despite session cookies');
$GLOBALS['embed_group'] = null;
check_embed(get_public_embed_post('group', 20) === null, 'Missing group post returns no public row');
$GLOBALS['embed_group'] = $group;

$GLOBALS['embed_article'] = ['title' => 'Article <title>', 'subtitle' => 'Subtitle & text'];
$article = get_embed_content('post', 10);
check_embed($article['article'] === $GLOBALS['embed_article'] && $article['poll'] === null && $article['test'] === null, 'Article metadata uses the post association');
$GLOBALS['embed_article'] = null;
$GLOBALS['embed_poll'] = ['id' => 3, 'title' => 'Poll <title>'];
$GLOBALS['embed_options'] = [['text' => 'Yes <yes>'], ['text' => 'No & no']];
$poll = get_embed_content('group', 20);
check_embed($poll['poll']['options'] === $GLOBALS['embed_options'], 'Group poll includes its read-only options');
$GLOBALS['embed_poll'] = null;
$GLOBALS['embed_test'] = ['id' => 4, 'title' => 'Test <title>'];
$GLOBALS['embed_questions'] = [['id' => 41, 'question_text' => 'Question <one>'], ['id' => 42, 'question_text' => 'Question & two']];
$GLOBALS['embed_test_options'] = [
    ['question_id' => 41, 'label' => 'Choice <one>'],
    ['question_id' => 41, 'label' => 'Choice & two'],
    ['question_id' => 42, 'label' => 'Choice three'],
];
$test = get_embed_content('post', 10);
check_embed($test['test']['questions'] === [
    ['id' => 41, 'question_text' => 'Question <one>', 'options' => [['label' => 'Choice <one>'], ['label' => 'Choice & two']]],
    ['id' => 42, 'question_text' => 'Question & two', 'options' => [['label' => 'Choice three']]],
], 'Test includes its read-only questions and option labels');
$last_queries = array_slice($GLOBALS['embed_queries'], -5);
check_embed(str_contains($last_queries[0][0], 'post_id = ?')
    && str_contains($last_queries[2][0], 'pt.post_id = ?')
    && $last_queries[0][1] === [10]
    && str_contains($last_queries[3][0], 'LIMIT 3')
    && $last_queries[3][1] === [4]
    && str_contains($last_queries[4][0], 'question_id IN (?, ?)')
    && $last_queries[4][1] === [41, 42], 'Related content lookup is parameterized, limited, and uses the right post type');
check_embed(!array_filter($GLOBALS['embed_queries'], fn($entry) => !preg_match('/^\s*SELECT\b/i', $entry[0])), 'Embed database queries are read-only');

function render_embed_fixture(string $type, array $post, array $related, string $mode = 'view'): string {
    $id = (int)$post['id'];
    $permalink = 'https://share.example/app/post?x=1&name="quoted"';
    $iframe_preview_url = embed_url($type, $id);
    $iframe_code = embed_iframe_code($type, $id);
    ob_start();
    require __DIR__ . '/../templates/' . ($mode === 'code' ? 'embed-code.php' : 'embed-page.php');
    return ob_get_clean();
}

$empty = ['article' => null, 'poll' => null, 'test' => null];
$html = render_embed_fixture('post', $post, $empty);
check_embed(str_contains($html, '<article class="embed-card">')
    && str_contains($html, 'Public &lt;script&gt;bad()&lt;/script&gt;')
    && !preg_match('~<script\b|<form\b|fixture-session-token~i', $html), 'Text embed escapes content and has no script, form, or session token');
check_embed(str_contains($html, 'name=&quot;quoted&quot;'), 'Post permalink is escaped in the embed');

$html = render_embed_fixture('group', $group, $poll);
check_embed(str_contains($html, 'Film &lt;&amp;&gt;') && str_contains($html, 'Poll &lt;title&gt;')
    && str_contains($html, 'Yes &lt;yes&gt;') && str_contains($html, 'No &amp; no')
    && !str_contains($html, '<form'), 'Group poll embed displays escaped options without voting controls');
$html = render_embed_fixture('post', $post, $test);
check_embed(str_contains($html, 'Test &lt;title&gt;') && str_contains($html, 'Question &lt;one&gt;')
    && str_contains($html, 'Question &amp; two') && str_contains($html, 'Choice &lt;one&gt;')
    && str_contains($html, 'Choice &amp; two') && str_contains($html, 'Choice three')
    && str_contains($html, 'yanıtlar kaydedilmez') && !str_contains($html, '<form')
    && !str_contains($html, 'points') && !str_contains($html, 'question_id'), 'Test embed displays escaped question options without scores or interactive controls');
$html = render_embed_fixture('post', $post, $article);
check_embed(str_contains($html, 'Article &lt;title&gt;') && str_contains($html, 'Subtitle &amp; text'), 'Article embed displays its title and subtitle');
$html = render_embed_fixture('post', array_replace($post, ['image_id' => 99]), $empty);
check_embed(str_contains($html, 'src="/app/photo_img.php?id=99"'), 'Photo embed points to the protected image endpoint');

$html = render_embed_fixture('post', $post, $empty, 'code');
$found = preg_match('~<textarea readonly rows="4">(.*?)</textarea>~s', $html, $match);
$code = $found ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
$expected_code = '<iframe src="https://share.example/app/embed.php?type=post&amp;id=10" title="Mevzuat Raporu gönderisi" width="100%" height="400" loading="lazy"></iframe>';
check_embed($code === $expected_code && !str_contains($html, 'fixture-session-token'), 'Copyable iframe markup has the expected URL, size, and no session token');
check_embed(str_contains($html, 'class="embed-preview" src="/app/embed.php?type=post&amp;id=10"'), 'Code page previews the public iframe on the current origin');
check_embed(str_contains($html, '<div class="main-container">')
    && str_contains($html, '<main class="content-area">')
    && str_contains($html, '<div class="embed-code">')
    && str_contains($html, '<h1>Bağlantıyı Yerleştir</h1>'), 'Code page uses the standard site layout and requested label');
