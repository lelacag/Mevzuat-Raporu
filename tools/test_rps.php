<?php
// CLI only. MySQL fixtures shadow application tables for this connection only.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../modules/rock_paper_scissors.php';
function send_email($to, $subject, $body): bool {
    $GLOBALS['rps_mails'][] = compact('to', 'subject', 'body');
    return $GLOBALS['rps_mail_ok'];
}
function full_url($path): string { return 'https://example.test' . $path; }
$GLOBALS['rps_mails'] = [];
$GLOBALS['rps_mail_ok'] = true;
$mysql = in_array('--mysql', $argv, true);
if ($mysql) {
    require_once __DIR__ . '/../includes/db.php';
    $pdo = db_connect();
    foreach (['0009_rock_paper_scissors', '0010_rps_email_invites', '0011_rps_email_notifications', '0012_rps_guest_moves'] as $migration) {
        $schema = file_get_contents(__DIR__ . '/../migrations/' . $migration . '.sql');
        $schema = preg_replace('/^--.*$/m', '', $schema);
        $schema = preg_replace('/ALTER TABLE users.*?;/s', '', $schema);
        $pdo->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $schema));
    }
    $pdo->exec('CREATE TEMPORARY TABLE users (id BIGINT PRIMARY KEY, username VARCHAR(100), email VARCHAR(254), email_verified INT DEFAULT 1, notify_by_email INT DEFAULT 0, notify_on_games INT DEFAULT 1, is_active INT DEFAULT 1, deleted_at DATETIME DEFAULT NULL, suspended_until DATETIME DEFAULT NULL) ENGINE=InnoDB');
    $pdo->exec('CREATE TEMPORARY TABLE notifications (user_id BIGINT, type VARCHAR(30), text TEXT, from_user_id BIGINT, target_url TEXT, read_at DATETIME DEFAULT NULL) ENGINE=InnoDB');
} else {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE rps_games (token TEXT PRIMARY KEY, challenger_id INTEGER, recipient_id INTEGER, challenger_move TEXT, recipient_move TEXT, status TEXT DEFAULT 'pending', created_at TEXT, completed_at TEXT);
        CREATE TABLE rps_email_invites (token TEXT PRIMARY KEY, claim_token TEXT UNIQUE, challenger_id INTEGER, email TEXT, challenger_move TEXT, recipient_move TEXT, created_at TEXT, expires_at TEXT, sent_at TEXT);
        CREATE TABLE rps_game_email_queue (user_id INTEGER, target_url TEXT, from_user_id INTEGER, message TEXT, available_at TEXT, attempts INTEGER DEFAULT 0, PRIMARY KEY (user_id, target_url));
        CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, email TEXT, email_verified INTEGER DEFAULT 1, notify_by_email INTEGER DEFAULT 0, notify_on_games INTEGER DEFAULT 1, is_active INTEGER DEFAULT 1, deleted_at TEXT, suspended_until TEXT);
        CREATE TABLE notifications (user_id INTEGER, type TEXT, text TEXT, from_user_id INTEGER, target_url TEXT, read_at TEXT)");
}
if (!defined('MAIL_ENABLED')) { define('MAIL_ENABLED', true); }
if (!defined('SITE_NAME')) { define('SITE_NAME', 'Test Site'); }
if (!MAIL_ENABLED) { throw new RuntimeException('These stubbed email tests require MAIL_ENABLED=true. No real mail is sent.'); }
$pdo->exec("INSERT INTO users (id, username) VALUES (1, 'alpha'), (2, 'beta'), (3, 'outsider'), (4, 'inactive'), (5, 'suspended')");
$pdo->exec("UPDATE users SET email = 'alpha@example.test' WHERE id = 1");
$pdo->exec("UPDATE users SET email = 'beta@example.test' WHERE id = 2");
$pdo->exec("UPDATE users SET is_active = 0 WHERE id = 4");
$pdo->exec("UPDATE users SET suspended_until = '2099-01-01 00:00:00' WHERE id = 5");

function rps_check(bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

function rps_reject(callable $work, string $label): void {
    try {
        $work();
    } catch (DomainException $e) {
        rps_check($e->getMessage() !== '', $label);
        return;
    }
    throw new RuntimeException('FAIL: ' . $label . ' was accepted');
}

function rps_test_render(array $game, int $user_id): string {
    $path = '/tas-kagit-makas';
    $csrf_token = 'fixture-csrf';
    $escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    ob_start();
    require __DIR__ . '/../templates/rock-paper-scissors-card.php';
    return ob_get_clean();
}

$path = '/tas-kagit-makas';
$token = bin2hex(random_bytes(32));
rps_reject(fn() => rps_create($pdo, 1, 'alpha', 'rock', $token, $path), 'Self challenges rejected');
rps_reject(fn() => rps_create($pdo, 1, 'missing', 'rock', $token, $path), 'Unknown members rejected');
rps_reject(fn() => rps_create($pdo, 1, 'inactive', 'rock', $token, $path), 'Inactive members rejected');
rps_reject(fn() => rps_create($pdo, 1, 'suspended', 'rock', $token, $path), 'Suspended members rejected');
rps_reject(fn() => rps_create($pdo, 1, 'beta', 'lizard', $token, $path), 'Invalid moves rejected');
rps_reject(fn() => rps_game($pdo, 1, '../invalid'), 'Malformed game links rejected');
rps_check(rps_create($pdo, 1, '@beta', 'rock', $token, $path) === $token, 'A hidden move creates a targeted game');
$notification = $pdo->query('SELECT * FROM notifications')->fetch(PDO::FETCH_ASSOC);
rps_check(rps_unread_count($pdo, 2, $path) === 1 && rps_unread_count($pdo, 3, $path) === 0,
    'Game navigation counts unread invitations only for their recipient');
$playable = rps_playable_games($pdo, 2);
rps_check($playable === [['token' => $token, 'challenger_name' => 'alpha']]
    && rps_playable_games($pdo, 1) === [] && rps_playable_games($pdo, 3) === [],
    'Playable games include only incoming pending invitations and never expose moves');
$rps_unread_count = rps_unread_count($pdo, 2, $path);
ob_start();
require __DIR__ . '/../templates/rps-navigation-badge.php';
$badge_html = ob_get_clean();
rps_check(str_contains($badge_html, 'class="badge rps-notification-badge"') && str_contains($badge_html, '1 okunmamış oyun bildirimi'),
    'Unread game notification renders an accessible distinct navigation badge');
$rps_unread_count = 0;
ob_start();
require __DIR__ . '/../templates/rps-navigation-badge.php';
rps_check(trim(ob_get_clean()) === '', 'No badge is rendered when all game notifications are read');
rps_check((int)$notification['user_id'] === 2 && $notification['target_url'] === $path . '?game=' . $token
    && !str_contains($notification['text'], 'rock'), 'Invitation notification links to game without revealing move');
rps_create($pdo, 1, 'beta', 'paper', $token, $path);
rps_check($pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn() == 1
    && rps_game($pdo, 1, $token)['challenger_move'] === 'rock', 'Repeated creation neither changes move nor repeats notification');
rps_reject(fn() => rps_create($pdo, 1, 'beta', 'paper', bin2hex(random_bytes(32)), $path), 'Duplicate pending challenges rejected');
rps_reject(fn() => rps_create($pdo, 2, 'alpha', 'paper', bin2hex(random_bytes(32)), $path), 'Opposite-direction pending challenges rejected');
rps_reject(fn() => rps_game($pdo, 3, $token), 'Unrelated members cannot read game');
rps_reject(fn() => rps_respond($pdo, 3, $token, 'paper', false, $path), 'Unrelated members cannot respond');
rps_reject(fn() => rps_respond($pdo, 1, $token, 'paper', false, $path), 'Challenger cannot supply second move');
rps_reject(fn() => rps_respond($pdo, 2, $token, 'invalid', false, $path), 'Invalid replies rejected');
$hidden_game = rps_game($pdo, 2, $token);
rps_check($hidden_game['challenger_move'] === null && $hidden_game['recipient_move'] === null,
    'Opponent receives no hidden move in view data');
$html = rps_test_render($hidden_game, 2);
rps_check(!str_contains($html, 'Senin hamlen:') && str_contains($html, 'name="csrf_token" value="fixture-csrf"')
    && str_contains($html, 'name="action" value="respond"') && str_contains($html, 'formnovalidate'),
    'Response form is CSRF-protected, hides first move and allows decline without selecting');
rps_check(!preg_match('/<script\b|\son[a-z]+\s*=|\sstyle\s*=/i', $html), 'Game controls contain no scripts, handlers or inline styles');
rps_check(str_contains(rps_test_render(rps_game($pdo, 1, $token), 1), 'Hamlen kilitlendi.'), 'First player sees waiting state');
rps_respond($pdo, 2, $token, 'paper', false, $path);
$finished = rps_game($pdo, 2, $token);
rps_check($finished['status'] === 'completed' && $finished['challenger_move'] === 'rock' && $finished['recipient_move'] === 'paper',
    'Both moves are immediately available after response');
rps_check(rps_playable_games($pdo, 2) === [], 'Completed games leave the playable invitations row');
rps_check(str_contains(rps_test_render($finished, 2), 'Sen kazandın!')
    && str_contains(rps_test_render(rps_game($pdo, 1, $token), 1), 'Bu tur arkadaşının!'),
    'Both players see correctly oriented results');
$result_html = rps_test_render($finished, 2);
rps_check(str_contains($result_html, 'rps-symbol-paper') && str_contains($result_html, 'rps-symbol-rock')
    && strpos($result_html, 'rps-symbol-paper') < strpos($result_html, 'rps-symbol-rock')
    && str_contains($result_html, 'class="rps-glyph rps-glyph-paper"')
    && str_contains($result_html, 'class="rps-glyph rps-glyph-rock"'),
    'Completed result shows each player’s move icon in the correct order');
rps_check(!preg_match('/[●▤✂✊🖐✌]/u', $html . $result_html)
    && str_contains($html, 'class="rps-glyph rps-glyph-scissors"'),
    'Selection, animation and results use the shared SVG icon set without mixed text symbols');
rps_check(!str_contains($html, 'rps-reveal'), 'Pending result does not reveal move icons');
rps_check($pdo->query('SELECT COUNT(*) FROM notifications WHERE user_id = 1')->fetchColumn() == 1, 'First player receives result notification');
rps_check(rps_unread_count($pdo, 1, $path) === 1, 'Completed reply appears in the game navigation count');
rps_mark_game_read($pdo, 3, $token, $path);
rps_check(rps_unread_count($pdo, 1, $path) === 1, 'Another user cannot clear a game notification');
rps_mark_game_read($pdo, 1, $token, $path);
rps_check(rps_unread_count($pdo, 1, $path) === 0 && rps_unread_count($pdo, 2, $path) === 1,
    'Reading a result clears only the viewers game notifications');
rps_reject(fn() => rps_respond($pdo, 2, $token, 'scissors', false, $path), 'Duplicate response cannot change completed move');
rps_check($pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn() == 2, 'Duplicate reply does not notify twice');

$expected = [
    'rock' => ['rock' => 0, 'paper' => -1, 'scissors' => 1],
    'paper' => ['rock' => 1, 'paper' => 0, 'scissors' => -1],
    'scissors' => ['rock' => -1, 'paper' => 1, 'scissors' => 0],
];
foreach ($expected as $first => $opponents) {
    foreach ($opponents as $second => $outcome) {
        $round = bin2hex(random_bytes(32));
        rps_create($pdo, 1, 'beta', $first, $round, $path);
        rps_respond($pdo, 2, $round, $second, false, $path);
        $result = rps_game($pdo, 2, $round);
        rps_check(rps_outcome($result['challenger_move'], $result['recipient_move']) === $outcome,
            "$first versus $second has correct outcome");
        if ($outcome === 0) {
            rps_check(str_contains(rps_test_render($result, 2), 'Berabere!'), 'Draw is rendered as a draw');
        }
    }
}
$declined = bin2hex(random_bytes(32));
rps_create($pdo, 1, 'beta', 'scissors', $declined, $path);
rps_respond($pdo, 2, $declined, '', true, $path);
$declined_game = rps_game($pdo, 2, $declined);
rps_check($declined_game['status'] === 'declined' && $declined_game['challenger_move'] === null
    && $declined_game['recipient_move'] === null && str_contains(rps_test_render($declined_game, 2), 'Hamleler gizli kaldı.'),
    'Declining closes game without exposing moves');
rps_reject(fn() => rps_respond($pdo, 2, $declined, 'rock', false, $path), 'Declined game cannot be reopened');
rps_check(rps_playable_games($pdo, 2) === [], 'Declined games do not appear as playable');

$email_token = bin2hex(random_bytes(32));
rps_reject(fn() => rps_create_email_invite($pdo, 1, 'invalid', 'rock', $email_token, $path), 'Invalid email invitations rejected');
rps_reject(fn() => rps_create_email_invite($pdo, 1, 'alpha@example.test', 'rock', $email_token, $path), 'Self email invitations rejected');
rps_create_email_invite($pdo, 1, ' NewPlayer@Example.test ', 'paper', $email_token, $path);
$email_row = $pdo->query("SELECT claim_token FROM rps_email_invites WHERE email = 'newplayer@example.test'")->fetch(PDO::FETCH_ASSOC);
$claim_token = $email_row['claim_token'];
rps_check(count($GLOBALS['rps_mails']) === 1 && $GLOBALS['rps_mails'][0]['to'] === 'newplayer@example.test'
    && $claim_token !== $email_token
    && str_contains($GLOBALS['rps_mails'][0]['body'], full_url($path . '?invite=' . $claim_token)),
    'Non-members receive a private invitation with normalized email and registration instructions');
rps_create_email_invite($pdo, 1, 'newplayer@example.test', 'rock', $email_token, $path);
rps_check(count($GLOBALS['rps_mails']) === 1, 'Repeated email form does not resend invitation');
rps_reject(fn() => rps_create_email_invite($pdo, 1, 'newplayer@example.test', 'rock', bin2hex(random_bytes(32)), $path), 'Duplicate pending email invitations rejected');
$pdo->exec("INSERT INTO users (id, username, email, email_verified, notify_by_email) VALUES (6, 'newplayer', 'newplayer@example.test', 0, 1)");
rps_reject(fn() => rps_email_invite($pdo, 3, $claim_token), 'Another signed-in account cannot claim email invitation');
rps_reject(fn() => rps_email_invite($pdo, 6, $claim_token), 'Unverified invited email cannot claim invitation');
$pdo->exec('UPDATE users SET email_verified = 1 WHERE id = 6');
$invitation = rps_email_invite($pdo, 6, $claim_token);
rps_check($invitation['challenger_move'] === null, 'Viewing an email invitation does not reveal the move');
rps_accept_email_invite($pdo, 6, $claim_token, $path);
rps_accept_email_invite($pdo, 6, $claim_token, $path);
$stmt = $pdo->prepare('SELECT COUNT(*) FROM rps_game_email_queue WHERE user_id = 6 AND target_url = ?');
$stmt->execute([$path . '?game=' . $email_token]);
rps_check(rps_game($pdo, 1, $email_token)['challenger_move'] === 'paper'
    && $stmt->fetchColumn() == 0,
    'Acceptance locks the original move and does not send a duplicate invitation email');
rps_respond($pdo, 6, $email_token, 'scissors', false, $path);
rps_check(rps_game($pdo, 6, $email_token)['status'] === 'completed', 'Registered email invitee can play normally');
$pdo->exec("UPDATE rps_email_invites SET expires_at = '2000-01-01 00:00:00'");
rps_check(rps_email_invite($pdo, 6, $claim_token)['game_token'] === $email_token, 'Accepted games remain accessible after invitation expiry');
$expired = bin2hex(random_bytes(32));
rps_create_email_invite($pdo, 1, 'expired@example.test', 'rock', $expired, $path);
$pdo->exec("UPDATE rps_email_invites SET expires_at = '2000-01-01 00:00:00' WHERE email = 'expired@example.test'");
rps_reject(fn() => rps_email_invite($pdo, 1, $expired), 'Unaccepted expired email invitations rejected');

$retry_token = bin2hex(random_bytes(32));
$GLOBALS['rps_mail_ok'] = false;
rps_reject(fn() => rps_create_email_invite($pdo, 1, 'retry@example.test', 'scissors', $retry_token, $path), 'Email transport failure reported explicitly');
$retry = rps_email_invite($pdo, 1, $retry_token);
rps_check($retry['sent_at'] === null && $retry['challenger_move'] === 'scissors', 'Failed delivery retains unsent invitation and original move');
$GLOBALS['rps_mail_ok'] = true;
rps_create_email_invite($pdo, 1, 'retry@example.test', 'paper', $retry_token, $path);
rps_check(rps_email_invite($pdo, 1, $retry_token)['challenger_move'] === 'scissors'
    && rps_email_invite($pdo, 1, $retry_token)['sent_at'] !== null, 'Retry succeeds without replacing locked move');

$guest_token = bin2hex(random_bytes(32));
rps_create_email_invite($pdo, 1, 'guest@example.test', 'paper', $guest_token, $path);
$stmt = $pdo->prepare('SELECT claim_token FROM rps_email_invites WHERE token = ?');
$stmt->execute([$guest_token]);
$guest_link = $stmt->fetchColumn();
rps_reject(fn() => rps_guest_invite($pdo, $guest_token), 'Sender management link cannot be used to play as guest');
rps_reject(fn() => rps_guest_move($pdo, $guest_token, 'scissors'), 'Sender management token cannot submit guest move');
$guest = rps_guest_invite($pdo, $guest_link);
rps_check(!array_key_exists('challenger_move', $guest) && !array_key_exists('email', $guest) && !$guest['accepted'],
    'Guest view reveals neither first move, result nor invited email');
rps_reject(fn() => rps_guest_move($pdo, $guest_link, 'invalid'), 'Invalid guest moves rejected');
rps_guest_move($pdo, $guest_link, 'scissors');
rps_guest_move($pdo, $guest_link, 'scissors');
rps_reject(fn() => rps_guest_move($pdo, $guest_link, 'rock'), 'Guest cannot change a locked move');
rps_check(rps_guest_invite($pdo, $guest_link)['recipient_move'] === 'scissors', 'Guest move persists before registration');
rps_reject(fn() => rps_game($pdo, 3, $guest_token), 'Locking a guest move does not expose a game result');
$pdo->exec("INSERT INTO users (id, username, email, email_verified) VALUES (8, 'guestplayer', 'guest@example.test', 0)");
rps_reject(fn() => rps_accept_email_invite($pdo, 8, $guest_link, $path), 'Guest result still requires verified registration');
$pdo->exec('UPDATE users SET email_verified = 1 WHERE id = 8');
rps_reject(fn() => rps_email_invite($pdo, 8, $guest_token), 'Registered recipient still must use their private email link');
$before_notifications = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
rps_accept_email_invite($pdo, 8, $guest_link, $path);
$guest_result = rps_game($pdo, 8, $guest_token);
rps_check($guest_result['status'] === 'completed' && $guest_result['recipient_move'] === 'scissors'
    && $guest_result['challenger_move'] === 'paper'
    && str_contains(rps_test_render($guest_result, 8), 'Sen kazandın!'),
    'Verified registration reveals result using the exact pre-registration move');
rps_accept_email_invite($pdo, 8, $guest_link, $path);
rps_check((int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn() === $before_notifications + 2,
    'Claiming a preplayed game twice does not duplicate notifications');
rps_reject(fn() => rps_guest_move($pdo, $guest_link, 'paper'), 'Guest submissions cannot overwrite a claimed game');

$before = count($GLOBALS['rps_mails']);
$pdo->exec('UPDATE users SET notify_on_games = 0 WHERE id = 2');
rps_reject(fn() => rps_create_email_invite($pdo, 1, 'beta@example.test', 'rock', bin2hex(random_bytes(32)), $path), 'Explicit email invitation respects game opt-out with general emails disabled');
$stmt = $pdo->prepare('SELECT token FROM rps_email_invites WHERE email = ?');
$stmt->execute(['beta@example.test']);
$blocked_token = $stmt->fetchColumn();
$pdo->exec('UPDATE users SET notify_by_email = 1, notify_on_games = 0 WHERE id = 2');
rps_reject(fn() => rps_create_email_invite($pdo, 1, 'beta@example.test', 'rock', $blocked_token, $path), 'Explicit email invitation respects game-specific opt-out');
rps_check(count($GLOBALS['rps_mails']) === $before, 'Opted-out member receives no explicit invitation email');
$pdo->exec('UPDATE users SET notify_by_email = 0, notify_on_games = 1 WHERE id = 2');
rps_create_email_invite($pdo, 1, 'beta@example.test', 'rock', $blocked_token, $path);
rps_check(count($GLOBALS['rps_mails']) === $before + 1
    && str_contains($GLOBALS['rps_mails'][$before]['body'], '/profil/duzenle/tab/bildirimler'),
    'Explicit game email works independently of general emails and links to opt-out settings');

$pdo->exec('DELETE FROM rps_game_email_queue');
$pdo->exec('UPDATE users SET notify_by_email = 1, notify_on_games = 1 WHERE id IN (1, 2)');
$mail_game = bin2hex(random_bytes(32));
rps_create($pdo, 1, 'beta', 'rock', $mail_game, $path);
$before = count($GLOBALS['rps_mails']);
rps_check($pdo->query('SELECT COUNT(*) FROM rps_game_email_queue')->fetchColumn() == 1, 'Member invitation atomically queues one email');
$stats = rps_deliver_game_emails($pdo, $path . '?game=' . $mail_game);
rps_check($stats['sent'] === 1 && count($GLOBALS['rps_mails']) === $before + 1
    && str_contains($GLOBALS['rps_mails'][$before]['body'], '/profil/duzenle/tab/bildirimler'),
    'Invitation email includes game and notification settings links');
rps_deliver_game_emails($pdo, $path . '?game=' . $mail_game);
rps_check(count($GLOBALS['rps_mails']) === $before + 1, 'Delivered notification is not sent again');
$GLOBALS['rps_mail_ok'] = false;
rps_respond($pdo, 2, $mail_game, 'paper', false, $path);
for ($attempt = 1; $attempt <= 3; $attempt++) {
    $pdo->exec("UPDATE rps_game_email_queue SET available_at = '2000-01-01 00:00:00'");
    $stats = rps_deliver_game_emails($pdo, $path . '?game=' . $mail_game);
    rps_check($stats['failed'] === 1 && rps_game($pdo, 1, $mail_game)['status'] === 'completed',
        "Failed result email attempt $attempt preserves completed game");
}
rps_check($pdo->query('SELECT COUNT(*) FROM rps_game_email_queue')->fetchColumn() == 0, 'Notification email retries stop after three failures');
$GLOBALS['rps_mail_ok'] = true;
$optout_game = bin2hex(random_bytes(32));
rps_create($pdo, 1, 'beta', 'rock', $optout_game, $path);
$pdo->exec('UPDATE users SET notify_on_games = 0 WHERE id = 2');
$stats = rps_deliver_game_emails($pdo, $path . '?game=' . $optout_game);
rps_check($stats['skipped'] === 1 && $stats['sent'] === 0, 'Disabling game emails cancels already queued delivery');
rps_respond($pdo, 2, $optout_game, 'rock', false, $path);
rps_deliver_game_emails($pdo, $path . '?game=' . $optout_game);
$pdo->exec('UPDATE users SET notify_by_email = 0, notify_on_games = 1 WHERE id = 2');
$master_game = bin2hex(random_bytes(32));
rps_create($pdo, 1, 'beta', 'paper', $master_game, $path);
$before = count($GLOBALS['rps_mails']);
$stats = rps_deliver_game_emails($pdo, $path . '?game=' . $master_game);
rps_check($stats['sent'] === 1 && count($GLOBALS['rps_mails']) === $before + 1,
    'Game invitations queue and deliver while general notification emails remain disabled');
$pdo->exec('UPDATE users SET notify_by_email = 0 WHERE id = 1');
rps_respond($pdo, 2, $master_game, 'paper', false, $path);
$stats = rps_deliver_game_emails($pdo, $path . '?game=' . $master_game);
rps_check($stats['sent'] === 1 && count($GLOBALS['rps_mails']) === $before + 2,
    'Game result email also works independently of general emails');

// Make notification insertion fail in fixtures, not in application tables.
$pdo->exec('ALTER TABLE notifications ADD COLUMN failure_guard INTEGER NOT NULL DEFAULT 1');
$pdo->exec('CREATE UNIQUE INDEX rps_test_notification_failure ON notifications (failure_guard, target_url, user_id)');
$rollback_token = bin2hex(random_bytes(32));
rps_notify($pdo, 2, 1, 'fixture', $path . '?game=' . $rollback_token);
try {
    rps_create($pdo, 1, 'beta', 'paper', $rollback_token, $path);
    throw new RuntimeException('FAIL: expected notification failure');
} catch (PDOException $e) {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM rps_games WHERE token = ?');
    $stmt->execute([$rollback_token]);
    rps_check($stmt->fetchColumn() == 0 && !$pdo->inTransaction(), 'Invitation notification failure rolls back game');
}
$reply_token = bin2hex(random_bytes(32));
rps_create($pdo, 1, 'beta', 'paper', $reply_token, $path);
rps_notify($pdo, 1, 2, 'fixture', $path . '?game=' . $reply_token);
try {
    rps_respond($pdo, 2, $reply_token, 'rock', false, $path);
    throw new RuntimeException('FAIL: expected result notification failure');
} catch (PDOException $e) {
    $pending = rps_game($pdo, 2, $reply_token);
    rps_check($pending['status'] === 'pending' && $pending['recipient_move'] === null && !$pdo->inTransaction(),
        'Result notification failure rolls back response');
}
$pdo->exec("INSERT INTO users (id, username) VALUES (9, 'pagination-one'), (10, 'pagination-two'), (11, 'pagination-other')");
$stmt = $pdo->prepare('INSERT INTO rps_games (token, challenger_id, recipient_id, challenger_move, status, created_at) VALUES (?, ?, ?, ?, ?, ?)');
for ($i = 1; $i <= 41; $i++) {
    $stmt->execute([str_pad(dechex($i), 64, '0', STR_PAD_LEFT), $i % 2 ? 9 : 10, $i % 2 ? 10 : 9, 'rock', 'completed', '2026-01-01 00:00:00']);
}
$stmt->execute([str_repeat('f', 64), 10, 11, 'rock', 'completed', '2027-01-01 00:00:00']);
$first_page = rps_games_page($pdo, 9, '1');
$second_page = rps_games_page($pdo, 9, '2');
$last_page = rps_games_page($pdo, 9, '999');
rps_check(count($first_page['games']) === 5 && count($second_page['games']) === 5
    && $first_page['page_count'] === 9 && $first_page['games'][0]['token'] === str_pad('1', 64, '0', STR_PAD_LEFT)
    && $second_page['games'][0]['token'] === str_pad('6', 64, '0', STR_PAD_LEFT),
    'Games are limited to five, ordered deterministically and scoped to the participant');
rps_check($last_page['page'] === 9 && count($last_page['games']) === 1
    && $last_page['games'][0]['token'] === str_pad(dechex(41), 64, '0', STR_PAD_LEFT),
    'Games beyond the old 30-game limit remain reachable and out-of-range pages clamp to the last page');
foreach (['0', '-1', '1x', '1000000000', ['2']] as $invalid_page) {
    rps_reject(fn() => rps_games_page($pdo, 9, $invalid_page), 'Malformed or excessive pagination input is rejected');
}
$empty_page = rps_games_page($pdo, 5, '2');
rps_check($empty_page['page'] === 1 && $empty_page['page_count'] === 1 && $empty_page['games'] === [],
    'Empty game histories remain on the first page');
echo 'PASS: all rock-paper-scissors tests (' . ($mysql ? 'MySQL temporary tables' : 'SQLite memory') . ")\n";
