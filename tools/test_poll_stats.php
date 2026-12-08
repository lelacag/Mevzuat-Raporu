<?php
/**
 * CLI-only poll stats rendering regressions; no database, session, or writes.
 * Run: php -n tools/test_poll_stats.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function check($condition, $message) {
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

function is_admin() { return $GLOBALS['admin']; }
if (!class_exists('PDO')) {
    class PDO { const FETCH_ASSOC = 2; }
}
function get_poll_stats($id) {
    $GLOBALS['stats_reads']++;
    return $GLOBALS['stats'];
}

$source = file_get_contents(__DIR__ . '/../poll_view.php');
$start = strpos($source, "?>\n<div class=\"main-container\">");
$end = strrpos($source, "\n<?php require_once");
check($start !== false && $end !== false, 'Stats page markup exists');
$markup = substr($source, $start + 2, $end - $start - 2);

function render_case($markup, $case) {
    $poll = ['id' => 23, 'user_id' => 7, 'title' => 'Question <title>', 'group_post_id' => null];
    $current_user_id = $case === 'guest' ? null : ($case === 'owner' || $case === 'empty' || $case === 'tie' ? 7 : 9);
    $GLOBALS['admin'] = $case === 'admin';
    $GLOBALS['stats_reads'] = 0;
    $GLOBALS['stats'] = [
        'total_votes' => $case === 'empty' ? 0 : 10,
        'options' => [
            ['text' => 'First <answer>', 'votes_count' => $case === 'empty' ? 0 : ($case === 'tie' ? 5 : 7), 'percent' => $case === 'empty' ? 0 : ($case === 'tie' ? 50 : 70)],
            ['text' => 'Second answer', 'votes_count' => $case === 'empty' ? 0 : ($case === 'tie' ? 5 : 3), 'percent' => $case === 'empty' ? 0 : ($case === 'tie' ? 50 : 30)],
        ],
        'group_member_count' => null, 'response_rate' => null,
    ];
    if (in_array($case, ['group-admin', 'group-member'])) {
        $poll['group_post_id'] = 4;
        $GLOBALS['stats']['group_member_count'] = 20;
        $GLOBALS['stats']['response_rate'] = 50;
    }
    $pdo = new class($case) {
        private $case;
        public function __construct($case) { $this->case = $case; }
        public function prepare($sql) {
            if ($sql === 'SELECT group_id FROM group_posts WHERE id = ? LIMIT 1') {
                $row = ['group_id' => 2];
            } elseif ($sql === 'SELECT role FROM group_members WHERE group_id = ? AND user_id = ? LIMIT 1') {
                $row = ['role' => $this->case === 'group-admin' ? 'admin' : 'member'];
            } else {
                throw new \RuntimeException('Unexpected SQL: ' . $sql);
            }
            return new class($row) {
                private $row;
                public function __construct($row) { $this->row = $row; }
                public function execute($args) {}
                public function fetch($mode) { return $this->row; }
            };
        }
    };
    $_GET = ['stats' => 1];
    $show_stats = true;
    $seo_url = '/anket/fixture/23?example="quoted"';
    $csp_nonce = 'fixture-nonce';
    ob_start();
    eval('?>' . $markup);
    return ob_get_clean();
}

if (isset($argv[1]) && strpos($argv[1], '--render=') === 0) {
    echo render_case($markup, substr($argv[1], 9));
    exit;
}

foreach (['owner', 'admin', 'group-admin', 'guest', 'visitor', 'group-member', 'empty', 'tie'] as $case) {
    $html = render_case($markup, $case);
    $authorized = !in_array($case, ['guest', 'visitor', 'group-member']);
    check(preg_match_all('/<div\b/', $html) === substr_count($html, '</div>'), "$case: balanced containers");
    check(strpos($html, '/anket/fixture/23?example=&quot;quoted&quot;') !== false, "$case: escaped return URL");
    check($GLOBALS['stats_reads'] === ($authorized ? 1 : 0), "$case: stats fetched only when authorized");
    if (!$authorized) {
        check(strpos($html, 'görüntüleme yetkiniz yok') !== false, "$case: permission feedback");
        check(strpos($html, 'First') === false && strpos($html, 'poll-stats-panel') === false, "$case: no private data");
        echo "PASS $case\n";
        continue;
    }
    check(substr_count($html, 'class="poll-stats-summary-card"') === 3, "$case: three summary cards");
    check(strpos($html, 'Question &lt;title&gt;') !== false && strpos($html, 'First &lt;answer&gt;') !== false, "$case: escaped poll and option text");
    check(strpos($html, 'nonce="fixture-nonce"') !== false && strpos($html, 'style=') === false, "$case: CSP-compatible bars");
    check((strpos($html, 'poll-stats-participation') !== false) === ($case === 'group-admin'), "$case: group participation only when known");
    $panel = strpos($html, 'class="poll-stats-panel"');
    $distribution = strpos($html, 'class="poll-stats-distribution"');
    $depth = 1;
    preg_match_all('/<div\b[^>]*>|<\/div>/', substr($html, strpos($html, '>', $panel) + 1, $distribution - strpos($html, '>', $panel) - 1), $tags);
    foreach ($tags[0] as $tag) { $depth += $tag === '</div>' ? -1 : 1; }
    check($depth === 1, "$case: distribution inside stats panel");
    preg_match('/<style[^>]*>(.*?)<\/style>/s', $html, $style);
    check(strpos($style[1], '<p') === false, "$case: no markup inside bar stylesheet");
    if ($case === 'empty') {
        check(strpos($html, 'Henüz oy yok') !== false && strpos($html, 'henüz oy verilmedi') !== false, 'Empty state is explicit');
        check(strpos($html, 'poll-stats-insight') === false, 'Zero votes do not imply a leading option');
        check(substr_count($html, 'width: 0%') === 2, 'Empty bars have zero width');
    } elseif ($case === 'tie') {
        check(strpos($html, 'net bir favoriye') === false, 'Tie does not claim a clear favorite');
    } else {
        check(strpos($html, '7 oy · 70.0%') !== false && strpos($html, 'width: 70%') !== false, "$case: counts and bar percentages retained");
        if ($case === 'group-admin') {
            check(strpos($html, 'Grup üyesi: <strong>20</strong>') !== false && strpos($html, '50.0%</strong>') !== false, 'Group participation retained');
        }
    }
    echo "PASS $case\n";
}
