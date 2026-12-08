<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', '');
define('SITE_URL', 'https://example.test');
function profile_url($username) {
    return '/user/' . rawurlencode($username);
}

require __DIR__ . '/../modules/drafts.php';
require __DIR__ . '/../modules/text.php';

function render_toolbar(string $action): string {
    $rich_text_toolbar_action = $action;
    ob_start();
    require __DIR__ . '/../templates/rich-text-toolbar.php';
    return (string)ob_get_clean();
}

function check(bool $result, string $label): void {
    if (!$result) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

$content = append_rich_text_marker('Existing text', 'link');
check(str_starts_with($content, 'Existing text '), 'Link action preserves existing text');
check(str_contains($content, '[link url="https://example.com"]link metni[/link]'), 'Link marker uses the shared rich-text format');

$content = append_rich_text_marker($content, 'spoiler');
check(str_contains($content, '[ekstra=Ekstra]Gizli içerik[/ekstra]'), 'Extra action uses the shared spoiler format');

$content = append_rich_text_marker($content, 'kod');
check(str_contains($content, '[kod]...kod buraya...[/kod]'), 'Code action uses the shared code format');
check(
    str_contains(render_rich_text($content), '<details class="spoiler">')
        && str_contains(render_rich_text($content), '<pre class="code-block">'),
    'Inserted extra and code markers render'
);
check(append_rich_text_marker($content, 'unsupported') === $content, 'Unsupported actions leave content unchanged');

$toolbar = render_toolbar('/edit/post');
check(
    str_contains($toolbar, 'value="link"')
        && str_contains($toolbar, 'value="spoiler"')
        && str_contains($toolbar, 'value="kod"')
        && substr_count($toolbar, 'formaction="/edit/post"') === 3,
    'Shared toolbar exposes all three server-side edit actions'
);
