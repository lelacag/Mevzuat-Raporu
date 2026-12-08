<?php
/** CLI-only creation-flow regressions; no production database or session is opened.
 * Run: php -n tools/test_tahlil_drafts.php
 */
namespace TahlilDraftTest;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

class PageExit extends \RuntimeException {}
function get_current_user_id() { return 7; }
function is_user_creation_restricted($user_id) { return false; }
function header($value) { $GLOBALS['draft_redirect'] = $value; }
define(__NAMESPACE__ . '\BASE_PATH', '');

$source = file_get_contents(__DIR__ . '/../test_advanced_poll.php');
$source = preg_replace("~require_once __DIR__ \\. '/includes/(header|footer)\\.php';~", '', $source);
$controller_start = strpos($source, '$user_id = get_current_user_id();');
eval('namespace TahlilDraftTest; ?>' . substr($source, 0, $controller_start));
$controller = str_replace('exit;', 'throw new \\TahlilDraftTest\\PageExit();', substr($source, $controller_start));

function request(string $controller, array $get = [], ?array $post = null): array {
    $_GET = $get;
    $_POST = $post ?? [];
    $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
    $GLOBALS['draft_redirect'] = null;
    $csrf_token = 'fixture-token';
    ob_start();
    try {
        eval('namespace TahlilDraftTest; ' . $controller);
    } catch (PageExit $e) {
    }
    $html = ob_get_clean();
    return ['html' => $html, 'redirect' => $GLOBALS['draft_redirect']];
}

function check(bool $result, string $label): void {
    if (!$result) {
        throw new \RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

$_SESSION = [];
$r = request($controller);
check(str_contains($r['html'], 'name="add_option"')
    && !str_contains($r['html'], 'name="start_new"'), 'First visit opens an empty editor');

$fields = [
    'title' => 'New tahlil',
    'question_text_1' => 'First question',
    'opt_points_1_1' => '0',
    'opt_label_1_1' => 'First answer',
    'th_value_1' => '10',
    'th_out_1' => 'Result',
];
foreach (['add_option' => '1', 'add_question' => '', 'add_threshold' => ''] as $action => $value) {
    $_SESSION = [];
    $r = request($controller, [], $fields + [$action => $value]);
    check($r['redirect'] === 'Location: /tahlil/olustur?resume=1', "$action continues a newly started draft");
    parse_str(parse_url(substr($r['redirect'], strlen('Location: ')), PHP_URL_QUERY), $query);
    $r = request($controller, $query);
    check(str_contains($r['html'], 'value="First answer"')
        && str_contains($r['html'], 'value="New tahlil"')
        && !str_contains($r['html'], 'name="start_new"'), "$action redirect preserves entered fields without a draft prompt");
    $expected_field = match ($action) {
        'add_option' => 'opt_label_1_3',
        'add_question' => 'question_text_2',
        'add_threshold' => 'th_value_2',
    };
    check(str_contains($r['html'], 'name="' . $expected_field . '"'), "$action renders the added field");
}

$r = request($controller);
check(str_contains($r['html'], 'name="start_new"'), 'Returning separately still offers the existing draft');
$r = request($controller, [], ['resume' => '1']);
check($r['redirect'] === 'Location: /tahlil/olustur?resume=1', 'Explicit resume still opens the draft');

foreach (['cancel_delete_question' => '', 'confirm_delete_question' => '1'] as $action => $value) {
    request($controller, [], $fields + ['delete_question' => '1']);
    $r = request($controller, [], $fields + [$action => $value]);
    check($r['redirect'] === 'Location: /tahlil/olustur?resume=1', "$action stays in the editor");
}

$r = request($controller, [], $fields + ['add_option' => '1', 'edit_test_id' => '42']);
check($r['redirect'] === 'Location: /tahlil/duzenle/42', 'Existing-test actions keep the edit route');
$r = request($controller, ['slug' => 'test-group'], ['start_new' => '1', 'slug' => 'test-group']);
check($r['redirect'] === 'Location: /tahlil/olustur?slug=test-group'
    && !isset($_SESSION['test_anket']), 'Start new clears the draft and preserves group context');
$r = request($controller, ['slug' => 'test-group']);
check(!str_contains($r['html'], 'name="start_new"')
    && str_contains($r['html'], 'name="group_slug" value="test-group"'), 'Start new opens a fresh group editor');
