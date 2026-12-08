<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', '/app');
define('SITE_URL', 'https://example.test');
define('SITE_NAME', 'Test Site');

function full_url(string $path): string {
    return 'https://example.test' . $path;
}

function send_email_message($to, $subject, string $html, string $text): bool {
    $GLOBALS['sent_emails'][] = compact('to', 'subject', 'html', 'text');
    return $GLOBALS['test_mail_ok'];
}

require_once __DIR__ . '/../modules/email.php';

function check_verification_email(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    echo "PASS: $message\n";
}

$GLOBALS['sent_emails'] = [];
$GLOBALS['test_mail_ok'] = true;
$sent = send_verification_email('user@example.test', 'Jane & <Doe>', 'abc123');
$mail = $GLOBALS['sent_emails'][0] ?? [];

check_verification_email($sent, 'Verification email send result is returned');
check_verification_email(
    ($mail['subject'] ?? '') === '[Mevzuat Raporu] E-posta Doğrulama'
        && ($mail['to'] ?? '') === 'user@example.test',
    'Verification email uses the recipient and subject'
);
check_verification_email(
    strpos($mail['html'] ?? '', 'https://example.test/app/verify_email.php?token=abc123') !== false
        && strpos($mail['html'] ?? '', 'Jane &amp; &lt;Doe&gt;') !== false,
    'Verification email contains the activation link and escaped username'
);

$GLOBALS['test_mail_ok'] = false;
check_verification_email(
    !send_verification_email('user@example.test', 'Jane', 'def456'),
    'Email transport failure is reported'
);
