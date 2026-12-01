<?php
/**
 * CLI regression tests for announcement email subject and optional greeting/sign-off.
 * Run: php tools/test_announcement_email_fields.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../modules/announcement_email.php';

function check_announcement_email(bool $result, string $label): void {
    if (!$result) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

$announcement = [
    'title' => 'Duyuru başlığı',
    'content' => 'Duyuru içeriği',
    'email_subject' => null,
    'email_greeting' => '',
    'email_signoff' => '',
];

check_announcement_email(
    announcement_email_subject($announcement) === 'Duyuru başlığı',
    'Email subject defaults to announcement title'
);

$body = announcement_email_body($announcement, 'https://example.com/duyuru');
check_announcement_email(
    $body === "Duyuru içeriği\n\n[link url=\"https://example.com/duyuru\"]Duyuruyu sitede oku[/link]",
    'Blank greeting and sign-off add no automatic text'
);
check_announcement_email(
    strpos($body, 'Merhaba') === false && strpos($body, 'İyi günler') === false,
    'Legacy greeting and sign-off are absent'
);

$announcement['email_subject'] = 'Özel konu';
$announcement['email_greeting'] = 'Sayın üyemiz,';
$announcement['email_signoff'] = 'Saygılarımızla';
$customBody = announcement_email_body($announcement, 'https://example.com/duyuru');
check_announcement_email(
    announcement_email_subject($announcement) === 'Özel konu',
    'Custom email subject is used'
);
check_announcement_email(
    str_starts_with($customBody, "Sayın üyemiz,\n\n")
        && str_ends_with($customBody, "\n\nSaygılarımızla"),
    'Custom greeting and sign-off surround announcement content'
);
