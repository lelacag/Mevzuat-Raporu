<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/time_helper.php';
date_default_timezone_set('Europe/Istanbul');
$now = new DateTimeImmutable('2026-12-03 15:00:00', new DateTimeZone('UTC'));
$cases = [
    ['2026-12-03 15:00:00', '0 Sn'],
    ['2026-12-03 14:59:01', '59 Sn'],
    ['2026-12-03 14:59:00', '1 Dakika'],
    ['2026-12-03 14:00:01', '59 Dakika'],
    ['2026-12-03 14:00:00', '1 Saat'],
    ['2026-12-02 15:00:01', '23 Saat'],
    ['2026-12-02 15:00:00', '2 Aralık'],
    ['2025-12-02 15:00:00', '2 Aralık 2025'],
    ['2026-12-03 15:01:00', '3 Ara 2026 • 18:01'],
    [null, '—'],
];
foreach ($cases as [$timestamp, $expected]) {
    $actual = format_post_card_time($timestamp, $now);
    if ($actual !== $expected) {
        throw new RuntimeException("Expected $expected, got $actual");
    }
}

$newYear = new DateTimeImmutable('2026-12-31 22:00:00', new DateTimeZone('UTC'));
if (format_post_card_time('2026-12-30 22:00:00', $newYear) !== '31 Aralık 2026') {
    throw new RuntimeException('Calendar year must use the local timezone');
}
if (format_post_card_time(new DateTimeImmutable('2026-12-03 17:59:00', new DateTimeZone('Europe/Istanbul')), $now) !== '1 Dakika') {
    throw new RuntimeException('DateTime input must retain its timezone');
}
echo "Post card time tests passed\n";
