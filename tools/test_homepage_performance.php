<?php
/** Run: php -n -d extension=pdo tools/test_homepage_performance.php (no database or session). */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

set_error_handler(function($severity, $message, $file, $line) {
    if (error_reporting() & $severity) throw new ErrorException($message, 0, $severity, $file, $line);
    return false;
});

function check(bool $result, string $label): void {
    if (!$result) throw new RuntimeException('FAIL: ' . $label);
    echo "PASS: $label\n";
}

$queries = 0;
$expired = [];
function query($sql, $params = []) {
    $GLOBALS['queries']++;
    if (str_contains($sql, 'FROM users WHERE')) {
        check(str_contains($sql, 'is_online') && str_contains($sql, 'show_online_indicator'), 'Author presence and visibility are selected in the same batched query');
        $rows = [];
        foreach ($params as $id) {
            if ($id === 99) continue;
            $rows[] = [
                'id' => $id, 'username' => 'Author' . $id, 'profile_image' => null,
                'role' => $id === 3 ? 'admin' : ($id === 1 ? 'rookie' : 'member'),
                'is_approved' => $id === 1 || $id === 5 ? 0 : 1,
                'is_premium' => in_array($id, [2, 4, 6, 7]) ? 1 : 0,
                'premium_until' => $id === 4 ? '2000-01-01' : ($id === 6 ? '2099-01-01' : null),
            ];
        }
    } elseif (str_contains($sql, 'FROM user_badges')) {
        $rows = [
            ['user_id' => 2, 'slug' => 'high', 'name' => 'Highest', 'min_likes' => 100],
            ['user_id' => 2, 'slug' => 'low', 'name' => 'Lower', 'min_likes' => 1],
            ['user_id' => 5, 'slug' => 'yeni-gelen', 'name' => 'Rookie', 'min_likes' => 0],
        ];
        $rows = array_values(array_filter($rows, fn($row) => in_array($row['user_id'], $params)));
    } elseif (str_contains($sql, 'FROM user_custom_badges')) {
        check(!in_array(4, $params), 'Expired premium cannot receive a custom badge');
        $rows = [
            ['user_id' => 2, 'badge_text' => 'Latest', 'badge_color' => 'green'],
            ['user_id' => 2, 'badge_text' => 'Older', 'badge_color' => 'blue'],
        ];
        $rows = array_values(array_filter($rows, fn($row) => in_array($row['user_id'], $params)));
    } else {
        throw new RuntimeException('Unexpected query');
    }
    return new class($rows) {
        public function __construct(private array $rows) {}
        public function fetchAll($mode): array { return $this->rows; }
    };
}
function is_user_premium($id) { $GLOBALS['expired'][] = $id; return false; }

require __DIR__ . '/../modules/render.php';
$authors = get_post_card_authors(array_merge(range(1, 50), [2, 99]));
check($queries === 3, 'Fifty authors require only three batched queries');
check($authors[1]['rookie'] && $authors[5]['rookie'], 'Rookie roles and lifecycle badges are preserved');
check($authors[2]['tier']['name'] === 'Highest', 'Highest earned tier is displayed');
check($authors[2]['premium'] && $authors[3]['premium'] && $authors[6]['premium'], 'Lifetime, admin and dated premium remain active');
check(!$authors[4]['premium'] && $expired === [4], 'Expired premium keeps existing cleanup');
check($authors[2]['custom_badge']['badge_text'] === 'Latest', 'Most recent approved custom badge wins');
check($authors[99]['user'] === null && !$authors[99]['premium'], 'Deleted authors do not gain badges or premium');
get_post_card_authors([2, 4, 99]);
check($queries === 3 && $expired === [4], 'Repeated authors and missing users use request-local results');
get_post_card_authors([51]);
check($queries === 5, 'Only newly encountered authors are loaded');

// Isolate all disk-cache checks from the live application's cache.
$temp = tempnam('/tmp', 'homepage-cache-test-');
unlink($temp);
mkdir($temp, 0700);
putenv('TMPDIR=' . $temp);
check(sys_get_temp_dir() === $temp, 'Cache test uses an isolated temporary directory');
require __DIR__ . '/../modules/homepage_cache.php';
$dir = $temp . '/mevzuatraporu-homepage-' . substr(hash('sha256', realpath(__DIR__ . '/../modules')), 0, 16);
$keys = ['hit', 'empty', 'expire', 'failure'];
try {
    $calls = 0;
    $load = function() use (&$calls) { $calls++; return [['id' => 1, 'username' => '<Author>']]; };
    $first = remember_homepage_public_data('hit', $load);
    check(remember_homepage_public_data('hit', $load) === $first && $calls === 1, 'Warm cache preserves result shape without repeating the loader');
    $empty_calls = 0;
    $empty_load = function() use (&$empty_calls) { $empty_calls++; return []; };
    remember_homepage_public_data('empty', $empty_load);
    check(remember_homepage_public_data('empty', $empty_load) === [] && $empty_calls === 1, 'Empty results are cached');
    remember_homepage_public_data('expire', $load, 0);
    remember_homepage_public_data('expire', $load);
    check($calls === 3, 'Expired results are refreshed');
    try {
        remember_homepage_public_data('failure', function() { throw new RuntimeException('fixture query failure'); });
        throw new LogicException('Loader failure was swallowed');
    } catch (RuntimeException $e) {
        check($e->getMessage() === 'fixture query failure', 'Database errors propagate instead of being cached');
    }
    check(remember_homepage_public_data('failure', fn() => 42) === 42, 'Failed loaders leave the cache available for recovery');
} finally {
    foreach ($keys as $key) {
        $path = $dir . '/' . hash('sha256', $key) . '.json';
        if (is_file($path)) unlink($path);
    }
    if (is_dir($dir)) rmdir($dir);
    rmdir($temp);
}
