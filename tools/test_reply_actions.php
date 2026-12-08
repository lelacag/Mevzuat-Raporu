<?php
/**
 * CLI-only reply action regressions; no production database or session is opened.
 * Run: php -n tools/test_reply_actions.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', '');
function get_current_user_id() { return $GLOBALS['viewer']; }
function is_admin() { return $GLOBALS['admin']; }
function admin_has_perm($id, $permission) {
    return $permission === 'moderate_content' && $GLOBALS['moderator'];
}
function is_liked($user, $post) { return false; }
function generate_csrf_token() { return 'fixture-token'; }
function get_external_reshare_meta($type, $id, $viewer) { return ['count' => 3, 'user_reshared' => false]; }
function format_time($time) { return 'now'; }
function profile_url($name) { return '/user/' . $name; }
function linkify_mentions($content) { return htmlspecialchars($content); }
function get_user($id) { return ['username' => 'author']; }
function render_user_avatar($user, $size, $class, $link) { return ''; }
function use_clean_urls() { return $GLOBALS['clean_urls'] ?? true; }
require_once __DIR__ . '/../modules/url_helpers.php';
function require_csrf() {
    $GLOBALS['calls'][] = ['csrf'];
    if (($_POST['csrf_token'] ?? '') !== 'fixture-token') {
        http_response_code(403);
        exit;
    }
}
function get_post($id) { return $GLOBALS['target']; }
function user_delete_post($user, $id) {
    $GLOBALS['calls'][] = ['user_delete', $user, $id];
    return $GLOBALS['result'];
}
function admin_delete_post($user, $id) {
    $GLOBALS['calls'][] = ['admin_delete', $user, $id];
    return $GLOBALS['result'];
}
function log_admin_action($action, $details, $user) {
    $GLOBALS['calls'][] = ['audit', $action, $details, $user];
}
function validate_referer($url, $fallback, $admin) { return $url; }
function t($key) { return '%s'; }

function check(bool $result, string $label): void {
    if (!$result) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

if (($argv[1] ?? '') === '--delete-case') {
    $case = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
    $GLOBALS['viewer'] = 9;
    $GLOBALS['moderator'] = $case['moderator'];
    $GLOBALS['target'] = $case['target'];
    $GLOBALS['result'] = $case['result'];
    $GLOBALS['calls'] = [];
    $_SESSION = [];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['post_id' => 42, 'csrf_token' => $case['csrf'], 'referer' => '/post/1'];
    register_shutdown_function(function () {
        echo json_encode(['session' => $_SESSION, 'calls' => $GLOBALS['calls'],
            'status' => http_response_code()]);
    });
    $source = file_get_contents(__DIR__ . '/../api/delete_post.php');
    $source = str_replace("require_once __DIR__ . '/../includes/header.php';", '', $source, $count);
    if ($count !== 1) {
        throw new RuntimeException('Delete endpoint fixture dependencies no longer match');
    }
    eval(substr($source, 5));
    exit;
}

function deletion(array $overrides = []): array {
    $case = array_replace([
        'moderator' => true, 'target' => ['user_id' => 7], 'result' => true,
        'csrf' => 'fixture-token',
    ], $overrides);
    $process = proc_open([PHP_BINARY, '-n', __FILE__, '--delete-case', json_encode($case)], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start isolated deletion test');
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit !== 0 || $errors !== '') {
        throw new RuntimeException('Deletion fixture failed: ' . $errors . $output);
    }
    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}

function card(array $overrides = []): string {
    $post = array_replace([
        'id' => 42, 'user_id' => 7, 'username' => 'author', 'content' => 'Reply',
        'created_at' => '2026-10-22', 'depth' => 0, 'replies' => [],
    ], $overrides);
    ob_start();
    require __DIR__ . '/../templates/reply-card.php';
    return ob_get_clean();
}

function group_comment_card(array $overrides = []): string {
    $comment = array_replace([
        'id' => 42, 'post_id' => 1, 'user_id' => 7, 'username' => 'author',
        'content' => 'Reply', 'created_at' => '2026-10-22', 'replies' => [],
    ], $overrides);
    ob_start();
    require __DIR__ . '/../templates/group-comment-card.php';
    return ob_get_clean();
}

$_GET['id'] = 1;
$_SERVER['REQUEST_URI'] = '/post/1';
foreach ([null, 9] as $viewer) {
    $GLOBALS['viewer'] = $viewer;
    $GLOBALS['admin'] = false;
    $GLOBALS['moderator'] = false;
    foreach ([0, 3] as $count) {
        foreach (['reply' => card(['likes_count' => $count]), 'group comment' => group_comment_card(['likes_count' => $count])] as $kind => $html) {
            $pattern = '~<(?:a|button)\b[^>]*title="Beğen: ' . $count . '"[^>]*aria-label="Beğen: ' . $count
                . '"[^>]*>(?:(?!</(?:a|button)>).)*<span class="post-action-count">' . $count . '</span>~s';
            check((bool)preg_match($pattern, $html), "$kind tooltip and accessible name match visible count for " . ($viewer ? 'member' : 'guest'));
        }
    }
    $html = group_comment_card();
    $like = strpos($html, '#heart');
    $reply = strpos($html, '#reply');
    $reshare = strpos($html, '#repost');
    $quote = strpos($html, '#quote');
    $report = strpos($html, '#report');
    check($like !== false && $reply !== false && $reshare !== false && $quote !== false && $report !== false
        && $like < $reply && $reply < $reshare && $reshare < $quote && $quote < $report,
        'Group comment buttons follow reply for ' . ($viewer ? 'member' : 'guest'));
    check(!str_contains(group_comment_card(['deleted_at' => '2026-01-01']), '#repost'),
        'Deleted group comments have no reshare button');
}
$GLOBALS['viewer'] = 9;
$GLOBALS['admin'] = true;
$GLOBALS['moderator'] = true;
$html = card();
check(str_contains($html, 'class="action-btn delete-btn"'), 'Admin can delete another author reply');
check(str_contains($html, 'class="action-btn report-btn"'), 'Admin can also report another author reply');
check(!str_contains($html, 'class="action-btn edit-btn"'), 'Admin is not offered unsupported editing of another author reply');
check(str_contains($html, 'name="target_type" value="reply"')
    && str_contains($html, 'name="target_id" value="42"')
    && str_contains($html, 'name="csrf_token" value="fixture-token"'),
    'Reply forms carry the correct target and CSRF token');
$GLOBALS['admin'] = false;
check(str_contains(card(), 'class="action-btn delete-btn"'), 'RBAC content moderator has a delete button');
$GLOBALS['moderator'] = false;
$html = card();
check(!str_contains($html, 'class="action-btn delete-btn"')
    && str_contains($html, 'class="action-btn report-btn"'), 'Non-owner member can report but cannot delete');
$GLOBALS['viewer'] = 7;
$html = card();
check(str_contains($html, 'class="action-btn delete-btn"')
    && str_contains($html, 'class="action-btn edit-btn"')
    && !str_contains($html, 'class="action-btn report-btn"'), 'Owner keeps edit/delete actions without self-reporting');
$GLOBALS['viewer'] = null;
check(substr_count(card(), 'href="/giris"') === 3, 'Guest actions lead to login');
$GLOBALS['viewer'] = 9;
$GLOBALS['admin'] = true;
$GLOBALS['moderator'] = true;
check(!str_contains(card(['deleted_at' => '2026-10-22']), 'class="action-btn'),
    'Deleted replies have no unusable action buttons');
check(!str_contains(card(['depth' => 5]), 'class="action-btn reply-btn"'), 'Reply depth limit is preserved');

$GLOBALS['viewer'] = 7;
foreach ([true, false] as $clean) {
    $GLOBALS['clean_urls'] = $clean;
    $_REQUEST['sid'] = 'fixture.session';
    $html = card();
    preg_match('~href="([^"]+)" class="action-btn reply-btn"~', $html, $match);
    $url = html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
    parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
    $mode = $clean ? 'Clean' : 'Legacy';
    check(($query['sid'] ?? '') === 'fixture.session' && substr_count($url, 'sid=') === 1,
        "$mode reply link carries a single valid URL session");
    check($clean ? parse_url($url, PHP_URL_PATH) === '/reply/1/42'
        : ($query['post_id'] ?? '') === '1' && ($query['parent_id'] ?? '') === '42',
        "$mode reply link preserves the root and parent");
    preg_match('~href="([^"]+)" class="action-btn edit-btn"~', $html, $match);
    $url = html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
    parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
    check(($query['return_id'] ?? '') === '1'
        && ($clean ? parse_url($url, PHP_URL_PATH) === '/post/42/edit' : ($query['id'] ?? '') === '42'),
        "$mode edit link preserves the target and return post");
}
unset($_REQUEST['sid']);
$GLOBALS['clean_urls'] = true;
$GLOBALS['viewer'] = 9;

$nested = ['id' => 44, 'user_id' => 8, 'username' => 'nested', 'content' => 'Nested',
    'created_at' => '2026-10-22', 'depth' => 2];
$html = card(['replies' => [
    ['id' => 43, 'user_id' => 8, 'username' => 'child', 'depth' => 1, 'replies' => [$nested]],
    ['id' => 45, 'user_id' => 8, 'username' => 'sibling', 'depth' => 1],
]]);
foreach ([42, 43, 44, 45] as $id) {
    check(substr_count($html, "delete_post_confirm.php?id=$id&return_id=1") === 1
        && substr_count($html, 'name="target_id" value="' . $id . '"') === 1,
        "Nested reply $id actions keep their own target and root");
}

$result = deletion();
check(in_array(['admin_delete', 9, 42], $result['calls'], true), 'Moderator submit uses moderation deletion');
check(count(array_filter($result['calls'], fn($call) => $call[0] === 'audit')) === 1,
    'Successful moderation deletion is audited');
check(isset($result['session']['flash']), 'Successful deletion shows a visible confirmation');
$result = deletion(['target' => ['user_id' => 9]]);
check(in_array(['user_delete', 9, 42], $result['calls'], true), 'Own deletion preserves the existing owner cleanup path');
$result = deletion(['moderator' => false, 'result' => ['error' => 'not_owner']]);
check(!in_array(['admin_delete', 9, 42], $result['calls'], true)
    && isset($result['session']['flash_error']), 'Unauthorized deletion remains blocked with visible feedback');
$result = deletion(['target' => null, 'result' => ['error' => 'not_found']]);
check(isset($result['session']['flash_error']) && !isset($result['session']['flash']),
    'Missing reply is an error, not a successful deletion');
$result = deletion(['result' => false]);
check(isset($result['session']['flash_error'])
    && count(array_filter($result['calls'], fn($call) => $call[0] === 'audit')) === 0,
    'Failed deletion is not audited as success');
$result = deletion(['csrf' => 'invalid']);
check($result['status'] === 403 && $result['calls'] === [['csrf']], 'Invalid CSRF blocks deletion before any mutation');
