<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$mode = $argv[1] ?? '';
if (!in_array($mode, ['ci', 'binary', 'unknown'], true)) {
    throw new InvalidArgumentException('Expected ci, binary, or unknown');
}

function db_connect() {
    throw new RuntimeException('Database access is forbidden in this test');
}
function ensure_user_slug_column() {}
function ensure_user_profile_image_column() {}

class SlugLookupFixture {
    private $rows;
    public function __construct(array $rows) { $this->rows = $rows; }
    public function fetch($mode = null) { return array_shift($this->rows) ?: false; }
    public function fetchAll($mode = null) { return $this->rows; }
}

function query($sql, $params = []) {
    $GLOBALS['queries'][] = $sql;
    if (str_starts_with($sql, 'SHOW FULL COLUMNS')) {
        if ($GLOBALS['mode'] === 'unknown') {
            throw new PDOException('fixture metadata failure');
        }
        return new SlugLookupFixture([[
            'Collation' => $GLOBALS['mode'] === 'ci' ? 'utf8mb4_general_ci' : 'utf8mb4_bin',
        ]]);
    }
    if (str_contains($sql, 'LOWER(slug) = ?') && !str_contains($sql, 'WHERE slug = ?')) {
        throw new RuntimeException('Unindexed LOWER(slug) lookup: ' . $sql);
    }
    if (str_contains($sql, 'WHERE slug = ?')) {
        return new SlugLookupFixture($params[0] === 'mixed' ? [['id' => 1, 'username' => 'Mixed']] : []);
    }
    if (str_contains($sql, "WHERE (slug IS NULL OR slug = '') AND deleted_at IS NULL")) {
        return new SlugLookupFixture([['id' => 2, 'username' => 'Old User']]);
    }
    throw new RuntimeException('Unexpected fixture query: ' . $sql);
}

require __DIR__ . '/../includes/functions_legacy.php';

if (get_user_by_slug('MiXeD')['id'] !== 1 || get_user_by_slug('old-user')['id'] !== 2) {
    throw new RuntimeException('Slug lookup must preserve stored and legacy username matches');
}
$before = count($GLOBALS['queries']);
if (get_user_by_slug('user name') !== false || get_user_by_slug('-bad-') !== false
    || count(array_filter(array_slice($GLOBALS['queries'], $before), fn($sql) => str_contains($sql, 'slug IS NULL'))) !== 0) {
    throw new RuntimeException('Input that cannot be a generated slug must not reach the legacy fallback');
}
if (get_user_by_slug('missing') !== false) {
    throw new RuntimeException('Unknown slugs must not match');
}
$queries = $GLOBALS['queries'];
$indexed = array_filter($queries, fn($sql) => str_contains($sql, 'WHERE slug = ?'));
$with_lower = array_filter($indexed, fn($sql) => str_contains($sql, 'LOWER(slug)'));
if (count($indexed) !== 5 || count($with_lower) !== ($mode === 'ci' ? 5 : 0)
    || count(array_filter($queries, fn($sql) => str_starts_with($sql, 'SHOW FULL COLUMNS'))) !== 1) {
    throw new RuntimeException('Slug lookup must select the appropriate indexed comparison once per request');
}
echo "PASS: $mode slug lookup is indexed and limits the legacy fallback\n";
