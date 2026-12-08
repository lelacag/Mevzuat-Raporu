<?php
/** Run with php -n tools/test_external_reshare_actions.php. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('BASE_PATH', '/app');
$GLOBALS['viewer'] = 7;
$GLOBALS['reshared'] = false;
$_SERVER['REQUEST_URI'] = '/app/g/example/post/12';
function get_current_user_id() { return $GLOBALS['viewer']; }
function generate_csrf_token() { return 'csrf-fixture'; }
function get_external_reshare_meta($type, $id, $viewer) {
    return ['count' => 3, 'user_reshared' => $GLOBALS['reshared']];
}
function check_action(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    echo "PASS: $message\n";
}
function render_actions(string $type, int $id): string {
    $reshare_type = $type;
    $reshare_id = $id;
    ob_start();
    require __DIR__ . '/../templates/reshare-source-actions.php';
    return ob_get_clean();
}
foreach ([false, true] as $reshared) {
    $GLOBALS['reshared'] = $reshared;
    foreach (['group_post', 'group_comment', 'event', 'event_update', 'event_comment'] as $type) {
        $html = render_actions($type, 12);
        check_action(str_contains($html, '<details class="reshare-details">')
            && str_contains($html, '<summary class="post-action action-btn reshare-btn reshare-trigger')
            && str_contains($html, 'name="source_type" value="' . $type . '"')
            && str_contains($html, 'name="source_id" value="12"')
            && str_contains($html, 'name="csrf_token" value="csrf-fixture"')
            && str_contains($html, $reshared ? '>Yeniden paylaşımı geri al</span>' : '>Yeniden Paylaş</span>')
            && str_contains($html, $reshared ? 'seçenekleri (paylaşıldı): 3' : 'seçenekleri: 3')
            && str_contains($html, '/quote_post.php?type=' . $type . '&amp;id=12')
            && !preg_match('/<script\b|\bon(?:click|load|submit)\s*=/i', $html),
            "$type menu supports " . ($reshared ? 'undo' : 'reshare') . ' and quote without JavaScript');
    }
}
$GLOBALS['viewer'] = null;
$GLOBALS['reshared'] = false;
$html = render_actions('event', 12);
check_action(str_contains($html, '<details class="reshare-details">')
    && substr_count($html, 'href="/app/giris"') === 2 && !str_contains($html, '<form'),
    'guests are directed to login for both actions');

foreach ([[null, false], [7, false], [7, true]] as [$viewer, $reshared]) {
    $reshare_action = [
        'viewer' => $viewer, 'meta' => ['count' => 4, 'user_reshared' => $reshared],
        'id' => 55, 'quote_url' => '/app/post/55/alinti',
    ];
    ob_start();
    require __DIR__ . '/../templates/reshare-menu.php';
    $html = ob_get_clean();
    check_action(str_contains($html, '<details class="reshare-details">')
        && str_contains($html, $reshared ? 'seçenekleri (paylaşıldı): 4' : 'seçenekleri: 4')
        && ($viewer
            ? str_contains($html, 'name="post_id" value="55"')
                && str_contains($html, 'name="csrf_token" value="csrf-fixture"')
                && str_contains($html, 'name="referer" value="/app/g/example/post/12"')
                && str_contains($html, $reshared ? '>Yeniden paylaşımı geri al</span>' : '>Yeniden Paylaş</span>')
                && str_contains($html, 'href="/app/post/55/alinti"')
            : substr_count($html, 'href="/app/giris"') === 2 && !str_contains($html, '<form')),
        'ordinary post menu uses correct ' . ($viewer ? ($reshared ? 'undo' : 'reshare') . ' POST and quote link' : 'guest login links'));
}
