<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function db_connect() { throw new RuntimeException('Database access is forbidden in this test'); }
function ensure_user_slug_column() {}
function query($sql, $params = []) {
    if ($sql !== 'UPDATE users SET slug = ? WHERE id = ?') {
        throw new RuntimeException('Unexpected query');
    }
    $GLOBALS['attempts'][] = $params;
    if ($GLOBALS['error_code'] !== 0) {
        $e = new PDOException('Fixture database error');
        $e->errorInfo = ['23000', $GLOBALS['error_code'], 'fixture'];
        throw $e;
    }
    if (count($GLOBALS['attempts']) <= 7) {
        $e = new PDOException('Fixture duplicate');
        $e->errorInfo = ['23000', 1062, 'duplicate'];
        throw $e;
    }
    return true;
}

require __DIR__ . '/../includes/functions_legacy.php';

$GLOBALS['attempts'] = [];
$GLOBALS['error_code'] = 0;
$slug = update_user_slug(42, 'Existing');
if ($slug !== 'existing-42-7' || count($GLOBALS['attempts']) !== 8) {
    throw new RuntimeException('Slug assignment must handle more than five collisions');
}

$GLOBALS['attempts'] = [];
$GLOBALS['error_code'] = 1045;
try {
    update_user_slug(42, 'Existing');
    throw new RuntimeException('Expected database failure');
} catch (PDOException $e) {
    if ($e->errorInfo[1] !== 1045 || count($GLOBALS['attempts']) !== 1) {
        throw $e;
    }
}
echo "PASS: collision-safe slug assignment and database failure handling\n";
