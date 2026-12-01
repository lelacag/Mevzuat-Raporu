<?php
/**
 * CLI-only output-encoding regressions, without a production database or session.
 * Run: php tools/test_rich_text_escaping.php [module|legacy]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$mode = $argv[1] ?? 'module';
if (!in_array($mode, ['module', 'legacy'], true)) {
    throw new InvalidArgumentException('Expected module or legacy');
}

define('BASE_PATH', '');
define('SITE_URL', 'https://example.test');
function profile_url($username) {
    return '/user/' . rawurlencode($username);
}

if ($mode === 'legacy') {
    function db_connect() {
        throw new RuntimeException('Database access is forbidden in this test');
    }
    require __DIR__ . '/../includes/functions_legacy.php';
} else {
    require __DIR__ . '/../modules/text.php';
}

function check(bool $result, string $label): void {
    if (!$result) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

$html = render_rich_text('[img]/http://images.test/photo.png[/img]');
check(str_contains($html, 'src="/http://images.test/photo.png"'), 'Image URL attributes remain intact');
check(!str_contains($html, '<a '), 'Image attributes never receive anchor markup');

$html = render_rich_text('[img]https://images.test/proxy/https://other.test/photo.png[/img]');
check(str_contains($html, 'src="https://images.test/proxy/https://other.test/photo.png"'), 'Embedded HTTP URLs cannot corrupt image attributes');
check(!str_contains($html, '<a '), 'Embedded image URLs are not linkified');

$html = render_rich_text('[link url="https://example.test/path/https://other.test"]https://label.test[/link]');
check(substr_count($html, '<a ') === 1, 'Explicit links never contain nested anchors');
check(str_contains($html, 'href="https://example.test/path/https://other.test"'), 'Explicit link attributes remain intact');
check(str_contains($html, '>https://label.test</a>'), 'Explicit link labels remain text');

$html = render_rich_text('[code]https://example.test/code' . "\n" . 'second line[/code]');
check(!str_contains($html, '<a '), 'Code URLs are not linkified');
check(str_contains($html, "https://example.test/code\nsecond line"), 'Code newlines remain intact');

$html = render_rich_text('Visit https://external.test/path');
check(str_contains($html, 'href="/outbound.php?u=https%3A%2F%2Fexternal.test%2Fpath"'), 'Plain external URLs retain outbound confirmation');
check(str_contains($html, 'rel="noopener noreferrer nofollow"'), 'External link protections remain enabled');

$html = render_rich_text('Visit https://example.test/path');
check(str_contains($html, 'href="https://example.test/path"'), 'Plain internal URLs remain direct links');

$html = render_rich_text('<script>alert(1)</script><img src=x onerror=alert(1)>');
check(!preg_match('/<(?:script|img)\b/i', $html), 'Raw executable HTML is not emitted');

foreach (['javascript:alert(1)', 'data:text/html,test', 'vbscript:msgbox(1)'] as $url) {
    $html = render_rich_text('[link url="' . $url . '"]label[/link]');
    check(!str_contains($html, '<a '), 'Unsafe link scheme is not emitted: ' . strtok($url, ':'));
    $html = render_rich_text('[img]' . $url . '[/img]');
    check(!str_contains($html, '<img '), 'Unsafe image scheme is not emitted: ' . strtok($url, ':'));
}

$html = render_rich_text('[link url="https://example.test/?q=&quot; onmouseover=&quot;alert(1)"]label[/link]');
check(str_contains($html, '&quot; onmouseover=&quot;'), 'Quotes in link destinations remain attribute-encoded');
check(!str_contains($html, '" onmouseover="'), 'Link destinations cannot create event-handler attributes');

$html = render_rich_text('[b]bold[/b] [i]italic[/i] @alice');
check(str_contains($html, '<strong>bold</strong>'), 'Bold formatting is preserved');
check(str_contains($html, '<em>italic</em>'), 'Italic formatting is preserved');
check(str_contains($html, '<a href="/user/alice">@alice</a>'), 'Mention links are preserved');
