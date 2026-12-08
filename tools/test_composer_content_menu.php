<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', '');
define('COMPOSER_CREATE_MENU_ENABLED', true);

function render_content_menu(bool $enabled, bool $restricted = false): string {
    $composer_create_menu_enabled = $enabled;
    $composer_create_menu_restricted = $restricted;
    $composer_create_menu_urls = [
        'poll' => '/anket/olustur?slug=test',
        'quiz' => '/tahlil/olustur?slug=test',
        'journal' => '/gunluk/olustur?slug=test',
    ];
    ob_start();
    require __DIR__ . '/../templates/composer-content-menu.php';
    return (string)ob_get_clean();
}

function check(bool $result, string $label): void {
    if (!$result) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

$grouped = render_content_menu(true);
check(
    str_contains($grouped, '<details class="composer-create-menu">')
        && str_contains($grouped, '#content-types')
        && str_contains($grouped, 'href="/anket/olustur?slug=test"')
        && str_contains($grouped, 'href="/tahlil/olustur?slug=test"')
        && str_contains($grouped, 'href="/gunluk/olustur?slug=test"'),
    'Grouped creation menu retains all destinations and icons'
);

$legacy = render_content_menu(false);
check(
    !str_contains($legacy, '<details class="composer-create-menu">')
        && str_contains($legacy, 'title="Anket"')
        && str_contains($legacy, 'title="Tahlil"')
        && str_contains($legacy, 'title="Günlük"'),
    'Legacy standalone icon layout remains available'
);

$restricted = render_content_menu(true, true);
check(
    substr_count($restricted, '<button type="button" class="composer-create-menu-item" disabled') === 3
        && !str_contains($restricted, 'href="/anket/olustur'),
    'Restricted users see disabled items without creation links'
);
