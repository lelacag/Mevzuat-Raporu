<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../modules/text.php';
require_once __DIR__ . '/../includes/logo_decorations.php';

function check_decoration(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

check_decoration(logo_decoration_valid_date('2024-02-29'), 'Leap day should be accepted');
check_decoration(!logo_decoration_valid_date('2025-02-29'), 'Invalid dates should be rejected');
check_decoration(!logo_decoration_valid_date('2025-1-01'), 'Date must use the expected format');
check_decoration(!logo_decoration_valid_date('0001-01-01'), 'Dates outside MySQL DATE range should be rejected');
check_decoration(logo_decoration_valid_url('https://example.org/path?a=1&b=2'), 'HTTP(S) links should be accepted');
check_decoration(!logo_decoration_valid_url('javascript:alert(1)'), 'Script URLs must be rejected');
check_decoration(!logo_decoration_valid_url('//example.org'), 'Protocol-relative URLs must be rejected');
check_decoration(!logo_decoration_valid_url('https://example.org/' . str_repeat('a', 2049)), 'Overlong URLs must be rejected');
check_decoration(logo_decoration_size('16') === 16 && logo_decoration_size('64') === 64, 'Size limits should be inclusive');
foreach (['15', '65', '24.5', '', 'abc', ['24']] as $invalid_size) {
    check_decoration(logo_decoration_size($invalid_size) === null, 'Invalid sizes must be rejected');
}

$db = db_connect();
$db->exec('CREATE TEMPORARY TABLE logo_decorations (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, title VARCHAR(100) NOT NULL, image_path VARCHAR(255) NOT NULL, link_url VARCHAR(2048) NULL, size_px SMALLINT UNSIGNED NOT NULL DEFAULT 24, start_date DATE NULL, end_date DATE NULL, is_enabled TINYINT(1) NOT NULL)');
$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$yesterday = (new DateTimeImmutable('yesterday'))->format('Y-m-d');
$tomorrow = (new DateTimeImmutable('tomorrow'))->format('Y-m-d');
$insert = $db->prepare('INSERT INTO logo_decorations (title, image_path, start_date, end_date, is_enabled) VALUES (?, ?, ?, ?, ?)');
$insert->execute(['Manual', '/assets/icons/star.svg', null, null, 1]);
$insert->execute(['Today', '/assets/icons/calendar.svg', $today, $today, 1]);
$insert->execute(['Expired', '/assets/icons/star.svg', null, $yesterday, 1]);
$insert->execute(['Future', '/assets/icons/star.svg', $tomorrow, null, 1]);
$insert->execute(['Disabled', '/assets/icons/star.svg', null, null, 0]);
$db->exec("UPDATE logo_decorations SET link_url = 'https://example.org/', size_px = 48 WHERE title = 'Today'");
check_decoration(active_logo_decoration()['title'] === 'Today', 'Dates are inclusive and disabled or out-of-range entries are skipped');
check_decoration(active_logo_decoration()['link_url'] === 'https://example.org/', 'The saved destination is available to the header');
check_decoration((int)active_logo_decoration()['size_px'] === 48, 'The saved size is available to the header');
$db->exec("UPDATE logo_decorations SET is_enabled = 0 WHERE title = 'Today'");
check_decoration(active_logo_decoration()['title'] === 'Manual', 'Undated enabled decorations remain visible');
$db->exec('UPDATE logo_decorations SET is_enabled = 0');
check_decoration(active_logo_decoration() === null, 'No enabled decoration should render nothing');

ob_start();
render_logo_decoration(['title' => 'Day "one"', 'image_path' => '/announcement.php?serve=image&name=test.png', 'size_px' => 16]);
$html = ob_get_clean();
check_decoration(str_contains($html, 'alt="Day &quot;one&quot;"'), 'Image description must be escaped');
check_decoration(str_contains($html, 'title="Day &quot;one&quot;"'), 'Image description should be visible on hover');
check_decoration(str_contains($html, 'serve=image&amp;name=test.png'), 'Image URL must be escaped');
check_decoration(!str_contains($html, '<a '), 'An unlinked decoration must not be a link');
check_decoration(str_contains($html, 'width="16" height="16"'), 'The chosen size must be rendered');
ob_start();
render_logo_decoration(['title' => 'Day', 'image_path' => '/assets/icons/star.svg', 'link_url' => 'https://example.org/?a=1&b=2', 'size_px' => 64]);
$html = ob_get_clean();
check_decoration(str_contains($html, 'class="logo-decoration-link"'), 'A linked decoration must have its own link');
check_decoration(str_contains($html, '/outbound.php?u='), 'External links must use the outbound confirmation');
check_decoration(str_contains($html, rawurlencode('https://example.org/?a=1&b=2')), 'The link destination must be preserved');
check_decoration(str_contains($html, 'width="64" height="64"'), 'Linked decorations must also use the chosen size');
foreach (['header.php', 'landing_header.php'] as $header) {
    $source = file_get_contents(__DIR__ . '/../includes/' . $header);
    $decoration = strpos($source, 'render_logo_decoration($logo_decoration)');
    $name = strrpos(substr($source, 0, $decoration), 'class="logo-text"');
    check_decoration($decoration !== false && $name !== false && $name < $decoration, "$header must place the decoration after the site name");
    check_decoration(strpos(substr($source, $name, $decoration - $name), '</a>') !== false, "$header must close the home link before the decoration");
}
echo "PASS: logo decoration dates, scheduling and rendering\n";
