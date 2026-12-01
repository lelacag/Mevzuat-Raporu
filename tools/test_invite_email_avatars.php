<?php
/** Run: php tools/test_invite_email_avatars.php. No database or email transport is used. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BASE_PATH', '/app');
define('SITE_URL', 'https://example.test');
define('SITE_NAME', 'Test Site');
define('MAIL_ENABLED', true);

function db_connect() { return new stdClass(); }
function get_user($id) { return $GLOBALS['users'][$id] ?? false; }
function send_email_message($to, $subject, string $html, string $text): bool {
    $GLOBALS['mail'] = compact('to', 'subject', 'html', 'text');
    return $GLOBALS['mail_ok'];
}

require_once __DIR__ . '/../modules/email.php';
require_once __DIR__ . '/../includes/functions_legacy.php';

function check_invite_avatar(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    echo "PASS: $message\n";
}

$GLOBALS['users'] = [
    1 => ['username' => 'Jane & "Doe"', 'profile_image' => 'uploads/avatars/jane.png'],
    2 => ['username' => 'No photo', 'profile_image' => ''],
];
$GLOBALS['mail_ok'] = true;

foreach (['send_invite_email', 'send_invite_reminder_email'] as $send) {
    check_invite_avatar($send('recipient@example.test', 'abc123', 1), "$send returns transport success");
    $html = $GLOBALS['mail']['html'];
    check_invite_avatar(
        str_contains($html, 'src="https://example.test/app/uploads/avatars/jane.png"')
            && str_contains($html, 'alt="Jane &amp; &quot;Doe&quot;"'),
        "$send includes the inviter's absolute avatar URL and escaped name"
    );
    check_invite_avatar(
        str_contains($html, full_url(invite_url('abc123')))
            && str_contains($GLOBALS['mail']['text'], full_url(invite_url('abc123'))),
        "$send preserves the invitation link in HTML and plain text"
    );

    foreach ([2, 999, null] as $sender_id) {
        $send('recipient@example.test', 'abc123', $sender_id);
        check_invite_avatar(
            substr_count($GLOBALS['mail']['html'], '<img ') === 1
                && !str_contains($GLOBALS['mail']['html'], '{{avatar_html}}'),
            "$send omits the avatar when no sender photo is available"
        );
    }
}

$group = ['name' => 'Group & "Friends"', 'created_by' => 1, 'icon' => 'uploads/group_avatars/3/icon.png'];
$invite_url = 'https://example.test/app/group-invite?token=abc123&group=3';
check_invite_avatar(
    send_group_invite_email('recipient@example.test', $group, $invite_url),
    'Group invitation returns transport success'
);
check_invite_avatar(
    str_contains($GLOBALS['mail']['html'], 'src="https://example.test/app/uploads/group_avatars/3/icon.png"')
        && str_contains($GLOBALS['mail']['html'], 'alt="Group &amp; &quot;Friends&quot;"')
        && !str_contains($GLOBALS['mail']['html'], 'uploads/avatars/jane.png')
        && str_contains($GLOBALS['mail']['html'], htmlspecialchars($invite_url, ENT_QUOTES, 'UTF-8')),
    'Group invitation uses the group avatar, not the sender avatar, and preserves its link'
);

$group['icon'] = 'https://images.example.test/group.png?a=1&b=2';
send_group_invite_email('recipient@example.test', $group, $invite_url);
check_invite_avatar(
    str_contains($GLOBALS['mail']['html'], 'src="https://images.example.test/group.png?a=1&amp;b=2"'),
    'External avatar URLs are preserved and HTML-escaped'
);

foreach (['', null, '   '] as $icon) {
    $group['icon'] = $icon;
    send_group_invite_email('recipient@example.test', $group, $invite_url);
    check_invite_avatar(
        substr_count($GLOBALS['mail']['html'], '<img ') === 1
            && !str_contains($GLOBALS['mail']['html'], '{{avatar_html}}'),
        'Group invitation without a photo retains only the site logo'
    );
}

$GLOBALS['mail_ok'] = false;
check_invite_avatar(
    !send_invite_email('recipient@example.test', 'abc123', 1)
        && !send_invite_reminder_email('recipient@example.test', 'abc123', 1)
        && !send_group_invite_email('recipient@example.test', $group, $invite_url),
    'Invitation emails propagate transport failures'
);
