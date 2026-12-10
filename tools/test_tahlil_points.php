<?php
/**
 * CLI-only tahlil display and no-JS form regressions; no production database or session is opened.
 * Run: php -n tools/test_tahlil_points.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', '');
function is_admin() { return false; }
function generate_csrf_token() { return 'fixture-token'; }
function get_current_user_id() { return $GLOBALS['fixture_user_id'] ?? null; }
function use_clean_urls() { return $GLOBALS['fixture_clean_urls'] ?? true; }
if (!class_exists('PDO')) {
    class PDO {
        const FETCH_ASSOC = 2;
    }
}
require_once __DIR__ . '/../modules/tests.php';

function db_connect() {
    return new class {
        public function prepare($sql) {
            if ($sql !== 'SELECT sum_points FROM test_attempts WHERE test_id = ? AND user_id = ? ORDER BY id DESC LIMIT 1') {
                throw new RuntimeException('Unexpected result lookup SQL');
            }
            return new class {
                private $args;
                public function execute($args) { $this->args = $args; }
                public function fetch($mode) {
                    $attempts = $GLOBALS['fixture_attempts'][$this->args[1]][$this->args[0]] ?? [];
                    return $attempts ? ['sum_points' => end($attempts)] : false;
                }
            };
        }
    };
}

function check(bool $result, string $label): void {
    if (!$result) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

function render_card(string $template, bool $with_result, bool $as_author, bool $landing = false, bool $guest = false, bool $fresh_session = false): string {
    $current_user_id = $guest ? null : ($as_author ? 7 : 9);
    $GLOBALS['fixture_user_id'] = $current_user_id;
    $test = [
        'id' => 42, 'user_id' => 7, 'title' => 'Sample tahlil',
        'slug' => 'sample-tahlil', 'author_name' => 'Author',
        'thresholds' => [['value' => 10000, 'out_text' => 'Result <text>']],
        'questions' => [[
            'id' => 11, 'question_text' => 'Sample question?',
            'options' => [
                ['id' => 21, 'label' => 'First <answer>', 'points' => 8765],
                ['id' => 22, 'label' => 'Second answer', 'points' => -6543],
            ],
        ]],
    ];
    $_SERVER['REQUEST_URI'] = '/tahlil/sample-tahlil/42';
    $_SESSION = $with_result && !$fresh_session
        ? ['test_results' => [42 => ['sum' => 9876, 'out' => 'Result <text>']]]
        : [];
    $GLOBALS['fixture_attempts'] = $with_result ? [$current_user_id => [42 => [9876]]] : [];
    ob_start();
    require __DIR__ . '/../templates/' . $template;
    return ob_get_clean();
}

foreach (['test-block.php', 'test-compact-block.php'] as $template) {
    foreach ([false, true] as $with_result) {
        foreach ([false, true] as $as_author) {
            $html = render_card($template, $with_result, $as_author);
            $label = "$template result=" . (int)$with_result . ' author=' . (int)$as_author;
            check(!preg_match('/puan|8765|6543|9876/i', $html), "$label hides points");
            check(strpos($html, 'Sample tahlil') !== false, "$label retains title");
            check((strpos($html, 'Result &lt;text&gt;') !== false) === $with_result,
                "$label retains escaped result only after submission");
            if ($template === 'test-block.php') {
                check(!preg_match('/\sstyle\s*=/i', $html),
                    "$label renders without CSP-blocked inline styles");
                check(strpos($html, 'First &lt;answer&gt;') !== false
                    && strpos($html, 'name="q_11" value="21"') !== false
                    && strpos($html, '/api/test_take.php') !== false,
                    "$label preserves answers and submission");
                check((strpos($html, '?stats=1') !== false) === $as_author
                    && (strpos($html, '/tahlil/duzenle/42') !== false) === $as_author,
                    "$label preserves author controls");
                check(strpos($html, 'post-test tahlil-card') !== false
                    && strpos($html, 'tahlil-card-badge') !== false,
                    "$label renders refreshed card");
                check(strpos($html, '<fieldset class="test-question">') !== false
                    && strpos($html, '<legend class="test-question-text">') !== false
                    && substr_count($html, '<fieldset ') === substr_count($html, '</fieldset>')
                    && preg_match('/<\/label>\s*<\/div>\s*<\/fieldset>/', $html) === 1
                    && preg_match('/<label>\s*<input type="radio"[^>]+>\s*<span>First &lt;answer&gt;<\/span>\s*<\/label>/', $html) === 1,
                    "$label groups questions and makes answer labels clickable");
                check(strpos($html, 'method="POST"') !== false
                    && strpos($html, 'name="csrf_token" value="fixture-token"') !== false
                    && strpos($html, 'name="test_id" value="42"') !== false
                    && strpos($html, 'name="take_test"') !== false
                    && stripos($html, '<script') === false,
                    "$label preserves no-JS form contract");
                check((strpos($html, 'tahlil-result-heading') !== false) === $with_result
                    && strpos($html, 'class="test-form"') !== false,
                    "$label styles results without hiding the form");
            }
        }
    }
}

foreach (['test-block.php', 'test-compact-block.php'] as $template) {
    $html = render_card($template, true, false, false, false, true);
    check($_SESSION === [] && strpos($html, 'Result &lt;text&gt;') !== false
        && !preg_match('/puan|9876/i', $html),
        "$template restores saved result after logout/login without displaying points");
}

$test = ['id' => 42, 'thresholds' => [
    ['value' => 0, 'out_text' => 'Low'],
    ['value' => 10, 'out_text' => 'High'],
]];
$GLOBALS['fixture_attempts'] = [9 => [42 => [0, 5]], 7 => [42 => [-2]], 8 => [43 => [4]]];
$_SESSION = [];
check(get_user_test_result($test, 9) === ['sum' => 5, 'out' => 'High'],
    'Latest saved result is restored after a new session');
check(get_user_test_result($test, 7) === ['sum' => -2, 'out' => 'Low'],
    'Results are isolated by signed-in account');
$_SESSION['test_results'][42] = ['sum' => 9, 'out' => 'Other browser result'];
check(get_user_test_result($test, 8) === null,
    'An account without an attempt never inherits another account or test result');
check(get_user_test_result($test, null) === $_SESSION['test_results'][42],
    'Guest session results remain available');
check(get_test_result_for_score($test, 0)['out'] === 'Low'
    && get_test_result_for_score($test, 10)['out'] === 'High'
    && get_test_result_for_score($test, 11)['out'] === 'High',
    'Threshold boundaries and last-result fallback are preserved');

foreach ([true, false] as $clean_urls) {
    $GLOBALS['fixture_clean_urls'] = $clean_urls;
    foreach ([[true, false], [false, true]] as [$landing, $guest]) {
        $html = render_card('test-block.php', false, false, $landing, $guest);
        check(strpos($html, '<button type="submit" name="take_test"') !== false,
            'Existing submission preserved: landing=' . (int)$landing . ' guest=' . (int)$guest);
    }
}

$source = file_get_contents(__DIR__ . '/../test_advanced_poll.php');
$preview_start = strpos($source, '<div class="tahlil-preview-panel">');
check($preview_start !== false, 'Preview panel exists');
$preview = substr($source, $preview_start);
check(stripos($preview, 'puan') === false
    && strpos($preview, "['points']") === false
    && strpos($preview, "['sum']") === false, 'Preview hides option and total points');
check(strpos($preview, "htmlspecialchars(\$r['out'])") !== false,
    'Preview retains escaped result');

require_once __DIR__ . '/../src/Router.php';
$router = new \App\Router();
require __DIR__ . '/../src/routes.php';
foreach ([
    '/tahlil/haftaya-nasil-baslarsiniz-karakter-testi-20/20/sonuc?ref=%2Fakis',
    '/tahlil/haftaya-nasil-baslarsiniz-karakter-testi-20/20/sonuc/?paylas=token',
] as $uri) {
    $_SERVER['REQUEST_URI'] = $uri;
    $match = $router->resolve(dirname(__DIR__));
    check($match['action'] === 'require'
        && basename($match['file']) === 'test_result_view.php'
        && $match['params'] === ['slug' => 'haftaya-nasil-baslarsiniz-karakter-testi-20', 'id' => '20'],
        "$uri resolves to the tahlil result page");
}
$_SERVER['REQUEST_URI'] = '/tahlil/haftaya-nasil-baslarsiniz-karakter-testi-20/20';
$match = $router->resolve(dirname(__DIR__));
check($match['action'] === 'require' && basename($match['file']) === 'test_view.php',
    'Tahlil page route remains unchanged');
