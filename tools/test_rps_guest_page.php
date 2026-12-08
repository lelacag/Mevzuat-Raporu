<?php
namespace RpsGuestPageTest;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use PDO;
use RuntimeException;
require_once __DIR__ . '/../modules/rock_paper_scissors.php';
require_once __DIR__ . '/../src/Router.php';
require __DIR__ . '/../src/routes.php';
define('BASE_PATH', '');
function get_current_user_id() { return $GLOBALS['fixture_user_id'] ?? 0; }
function is_admin() { return false; }
function db_connect() { return $GLOBALS['guest_pdo']; }
function verify_csrf_token($token) { return $token === 'fixture-csrf'; }
function check_rate_limit(...$args) { return true; }
function home_url() { return '/'; }
function search_url() { return '/ara'; }
function notification_url() { return '/bildirimler'; }
function favorites_url() { return '/favoriler'; }
function events_url() { return '/etkinlikler'; }
function profile_url($username) { return '/' . rawurlencode($username); }
function settings_url() { return '/profil/duzenle'; }
function use_clean_urls() { return true; }
function header($value, $replace = true, $status = null) { $GLOBALS['guest_headers'][] = [$value, $status]; }
function http_response_code($code = null) {
    if ($code !== null) { $GLOBALS['guest_status'] = $code; }
    return $GLOBALS['guest_status'] ?? 200;
}

$GLOBALS['guest_pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo = $GLOBALS['guest_pdo'];
$pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, email TEXT DEFAULT '', email_verified INTEGER DEFAULT 1, is_active INTEGER DEFAULT 1, deleted_at TEXT, suspended_until TEXT);
    CREATE TABLE rps_games (token TEXT PRIMARY KEY, challenger_id INTEGER, recipient_id INTEGER, challenger_move TEXT, recipient_move TEXT, status TEXT, created_at TEXT, completed_at TEXT);
    CREATE TABLE rps_email_invites (token TEXT PRIMARY KEY, claim_token TEXT UNIQUE, challenger_id INTEGER, email TEXT, challenger_move TEXT, recipient_move TEXT, created_at TEXT, expires_at TEXT, sent_at TEXT);
    CREATE TABLE notifications (user_id INTEGER, type TEXT, text TEXT, from_user_id INTEGER, target_url TEXT, read_at TEXT);
    INSERT INTO users (id, username) VALUES (1, 'friend')");
$manage = str_repeat('a', 64);
$secret = str_repeat('b', 64);
$stmt = $pdo->prepare('INSERT INTO rps_email_invites (token, claim_token, challenger_id, challenger_move, expires_at, sent_at) VALUES (?, ?, 1, ?, ?, ?)');
$stmt->execute([$manage, $secret, 'paper', gmdate('Y-m-d H:i:s', time() + 86400), gmdate('Y-m-d H:i:s')]);
$source = file_get_contents(__DIR__ . '/../rock_paper_scissors_test.php');
$source = str_replace([
    "require_once __DIR__ . '/includes/auth.php';",
    "require_once __DIR__ . '/modules/rock_paper_scissors.php';",
    "require __DIR__ . '/includes/header.php';",
    "require __DIR__ . '/includes/footer.php';",
], '', $source);
$source = str_replace('__DIR__', var_export(dirname(__DIR__), true), $source);
$source = str_replace('exit;', 'return;', $source);
$source = preg_replace('/^<\?php/', 'namespace RpsGuestPageTest; use \\DomainException; use \\Throwable; use \\PDO;', $source);

function run_guest_page(string $source, array $get, ?array $post = null, string $uri = '/tas-kagit-makas', int $user_id = 0): array {
    $_GET = $get;
    $_POST = $post ?? [];
    $_REQUEST = $_GET + $_POST;
    $_SESSION = [];
    $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
    $_SERVER['REQUEST_URI'] = $uri;
    $GLOBALS['guest_headers'] = [];
    $GLOBALS['fixture_user_id'] = $user_id;
    $current_user = $user_id ? ['username' => 'fixture'] : null;
    $csrf_token = 'fixture-csrf';
    http_response_code(200);
    ob_start();
    eval($source);
    $html = ob_get_clean();
    return ['html' => $html, 'headers' => $GLOBALS['guest_headers'], 'status' => http_response_code()];
}
function check(bool $value, string $label): void {
    if (!$value) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

if (($argv[1] ?? '') === '--render') {
    echo run_guest_page($source, ['invite' => $secret])['html'];
    exit;
}
$_SERVER['REQUEST_URI'] = '/tas-kagit-makas';
$route = $router->resolve(dirname(__DIR__));
check($route['action'] === 'require' && $route['file'] === dirname(__DIR__) . '/rock_paper_scissors_test.php',
    'Turkish game URL resolves to the game handler');
$pdo->exec("INSERT INTO users (id, username) VALUES (3, 'new-member'), (4, 'new-opponent')");
$page = run_guest_page($source, [], user_id: 3);
check($page['status'] === 200 && str_contains($page['html'], 'id="rps-new-title"')
    && !str_contains($page['html'], 'Kapalı test'),
    'An ordinary member without past games can open the game and invite others');
check(!str_contains($page['html'], 'id="rps-playable-title"')
    && str_contains($page['html'], 'id="rps-new-title"'),
    'Empty playable section is hidden without hiding the send form');
$dom = new \DOMDocument();
@$dom->loadHTML('<?xml encoding="UTF-8">' . $page['html']);
$xpath = new \DOMXPath($dom);
check($xpath->query('//label[@for="rps-opponent" and text()="Kullanıcı adı veya e-posta (E-posta daveti 14 gün geçerlidir)"]')->length === 1
    && $xpath->query('//input[@id="rps-opponent" and not(@aria-describedby)]')->length === 1
    && !str_contains($page['html'], 'Bir hamle yap. Bir arkadaşını dürt.')
    && !str_contains($page['html'], 'Aynı anda çevrimiçi olmanız gerekmez.')
    && !str_contains($page['html'], 'Üye olmayanlar e-postadaki bağlantıyla hamlesini seçebilir.'),
    'Compact heading and opponent label retain the invitation expiry without redundant text');
check($xpath->query('//fieldset[@class="rps-choices"]/div[1][@class="rps-arena rps-arena-select" and @aria-hidden="true"]')->length === 1
    && $xpath->query('//fieldset[@class="rps-choices"]//span[contains(@class,"rps-preview-move")]')->length === 3,
    'Animated selection arena is above the move controls with previews for all three choices');
check($xpath->query('//main[@id="site-content"]/div[@class="rps-content"]//*[@id="rps-new-title"]')->length === 1
    && $xpath->query('//main[@id="site-content"]/aside[@aria-labelledby="rps-rules-title"]//a[@href="/profil/duzenle/tab/bildirimler"]')->length === 1,
    'Game remains in the main content and rules with notification settings are in a separate sidebar');
check($xpath->query('//aside[contains(@class,"rps-nav")]/nav[@aria-label="Gezinti"]//a[@href="/tas-kagit-makas" and @aria-current="page"]')->length === 1
    && $xpath->query('//aside[contains(@class,"rps-nav")]//a[@href="/bildirimler"]')->length === 1
    && $xpath->query('//aside[contains(@class,"rps-nav")]//a[@href="/fixture"]')->length === 1,
    'Signed-in game page has the standard navigation with the game marked current');
$new_game = str_repeat('c', 64);
$post = ['action' => 'create', 'opponent' => 'new-opponent', 'game' => $new_game, 'move' => 'rock', 'csrf_token' => 'fixture-csrf'];
$page = run_guest_page($source, [], $post, user_id: 3);
check(in_array(['Location: /tas-kagit-makas?game=' . $new_game, 303], $page['headers'], true)
    && $pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = 4")->fetchColumn() == 1,
    'Ordinary member creates an invitation with a hidden move and site notification');
$page = run_guest_page($source, ['invite' => $secret, 'sid' => 'session.token', 'opponent' => 'Çağrı & Co'], null, '/rock_paper_scissors_test.php');
check(in_array(['Location: /tas-kagit-makas?invite=' . $secret . '&sid=session.token&opponent=%C3%87a%C4%9Fr%C4%B1%20%26%20Co', 302], $page['headers'], true)
    && in_array(['Referrer-Policy: no-referrer', null], $page['headers'], true),
    'Old invitation links redirect safely with query parameters and no referrer leakage');
$page = run_guest_page($source, ['invite' => $secret]);
check(str_contains($page['html'], 'value="guest_move"') && str_contains($page['html'], 'value="fixture-csrf"'),
    'Private email link offers a CSRF-protected move before registration');
check(!str_contains($page['html'], 'href="/bildirimler"') && str_contains($page['html'], 'href="/giris"'),
    'Guest navigation links to sign-in without showing authenticated links');
check(!str_contains($page['html'], $manage) && !str_contains($page['html'], 'class="rps-result"'),
    'Guest HTML contains neither management token nor result');
foreach (['wrong', ['invalid']] as $csrf) {
    $page = run_guest_page($source, [], ['invite' => $secret, 'action' => 'guest_move', 'move' => 'rock', 'csrf_token' => $csrf]);
    check($page['status'] === 403 && $GLOBALS['guest_pdo']->query('SELECT recipient_move FROM rps_email_invites')->fetchColumn() === null,
        'Invalid guest CSRF does not lock a move');
}
$page = run_guest_page($source, [], ['invite' => $secret, 'action' => 'guest_move', 'move' => 'rock', 'csrf_token' => 'fixture-csrf'], '/rock_paper_scissors_test.php');
check(in_array(['Location: /tas-kagit-makas?invite=' . $secret, 303], $page['headers'], true),
    'Old form POST is processed before redirecting to the Turkish private invitation');
$page = run_guest_page($source, ['invite' => $secret]);
check(str_contains($page['html'], 'Hamlen kilitlendi.') && !str_contains($page['html'], 'value="guest_move"')
    && str_contains($page['html'], 'href="/kayit"') && str_contains($page['html'], 'href="/giris"'),
    'Locked guest move offers registration and login instead of another selection');
check(!str_contains($page['html'], 'class="rps-result"') && !str_contains($page['html'], 'Sen kazandın!'),
    'Result remains hidden after guest move submission');
$page = run_guest_page($source, ['invite' => $manage]);
check(!str_contains($page['html'], 'value="guest_move"'), 'Sender link cannot open guest controls');
$page = run_guest_page($source, [], ['action' => 'create', 'move' => 'rock']);
check($page['status'] === 403, 'Guest cannot create an unrelated game');
$pdo->exec("INSERT INTO users (id, username) VALUES (2, 'other')");
$stmt = $pdo->prepare("INSERT INTO rps_games (token, challenger_id, recipient_id, challenger_move, status, created_at) VALUES (?, 1, 2, 'rock', 'pending', '2026-01-01 00:00:00')");
for ($i = 1; $i <= 7; $i++) {
    $stmt->execute([str_pad(dechex($i), 64, '0', STR_PAD_LEFT)]);
}
$selected_game = str_pad('1', 64, '0', STR_PAD_LEFT);
$stmt = $pdo->prepare('INSERT INTO notifications (user_id, target_url) VALUES (?, ?)');
$stmt->execute([1, '/tas-kagit-makas?game=' . $selected_game]);
$stmt->execute([1, '/tas-kagit-makas?game=' . str_pad('2', 64, '0', STR_PAD_LEFT)]);
$page = run_guest_page($source, [], user_id: 1);
check(rps_unread_count($pdo, 1, '/tas-kagit-makas') === 2, 'Visiting the game list leaves unread game notifications intact');
$page = run_guest_page($source, ['game' => $selected_game, 'opponent' => 'A & B', 'oyun-sayfa' => '2'], user_id: 1);
check(rps_unread_count($pdo, 1, '/tas-kagit-makas') === 1, 'Opening an individual game clears only its notifications');
check(str_contains($page['html'], 'Hamlen kilitlendi.')
    && !str_contains($page['html'], 'id="rps-new-title"')
    && !str_contains($page['html'], 'id="rps-games-title"')
    && !str_contains($page['html'], 'class="rps-showdown"')
    && str_contains($page['html'], 'href="/tas-kagit-makas?oyun-sayfa=2">Oyunlara dön</a>'),
    'Pending individual game hides creation and history with a link back to its list page');
$update_move = $pdo->prepare('UPDATE rps_games SET challenger_move = ? WHERE token = ?');
foreach (rps_moves() as $move => $label) {
    $update_move->execute([$move, $selected_game]);
    $page = run_guest_page($source, ['game' => $selected_game], user_id: 1);
    check(str_contains($page['html'], 'class="rps-locked-move"')
        && str_contains($page['html'], 'class="rps-arena rps-arena-waiting"')
        && str_contains($page['html'], 'class="rps-symbol rps-symbol-' . $move . '" aria-hidden="true"><span class="rps-glyph rps-glyph-' . $move . '">')
        && preg_match('/class="rps-hand rps-hand-own">\s*<span class="rps-glyph rps-glyph-' . $move . '"><\/span>/', $page['html'])
        && str_contains($page['html'], '<strong>' . $label . '</strong>'),
        'Waiting challenger sees the matching move icon and accessible label for ' . $move);
    $page = run_guest_page($source, ['game' => $selected_game], user_id: 2);
    check(!str_contains($page['html'], 'class="rps-locked-move"')
        && !str_contains($page['html'], 'class="rps-arena rps-arena-waiting"')
        && str_contains($page['html'], 'class="rps-arena rps-arena-select"'),
        'Waiting move indicator is not revealed to the recipient for ' . $move);
}
$update_move->execute(['rock', $selected_game]);
$page = run_guest_page($source, ['oyun-sayfa' => '2', 'opponent' => 'A & B'], user_id: 1);
preg_match('/<ul class="rps-games">(.*?)<\/ul>/s', $page['html'], $games_list);
check(substr_count($games_list[1] ?? '', '<li>') === 2 && str_contains($page['html'], '2 / 2')
    && str_contains($page['html'], 'rel="prev"') && !str_contains($page['html'], 'rel="next"'),
    'Second page renders only remaining games and a previous link');
check(str_contains($page['html'], 'opponent=A%20%26%20B&amp;oyun-sayfa=1'),
    'List pagination preserves the safely encoded opponent');
$page = run_guest_page($source, ['oyun-sayfa' => '1'], user_id: 1);
preg_match('/<ul class="rps-games">(.*?)<\/ul>/s', $page['html'], $games_list);
check(substr_count($games_list[1] ?? '', '<li>') === 5 && str_contains($page['html'], 'rel="next"')
    && !str_contains($page['html'], 'rel="prev"'), 'First page shows five games and a next link');
$pdo->exec("UPDATE rps_email_invites SET email = 'friend@example.test'");
$page = run_guest_page($source, ['oyun-sayfa' => '1'], user_id: 1);
check(str_contains($page['html'], 'class="rps-history rps-history-with-invites"')
    && str_contains($page['html'], 'href="/tas-kagit-makas?invite=' . $manage . '"')
    && str_contains($page['html'], 'friend@example.test') && str_contains($page['html'], 'Kabul bekleniyor'),
    'Compact history preserves email invitation links and status alongside games');
$pdo->exec("UPDATE users SET username = 'friend<test>&' WHERE id = 1");
$page = run_guest_page($source, ['oyun-sayfa' => '2'], user_id: 2);
$dom = new \DOMDocument();
@$dom->loadHTML('<?xml encoding="UTF-8">' . $page['html']);
$xpath = new \DOMXPath($dom);
check($xpath->query('//ul[@class="rps-playable-list"]/li')->length === 7
    && $xpath->query('//ul[@class="rps-playable-list"]//a[contains(@href,"oyun-sayfa=2")]')->length === 7
    && str_contains($page['html'], '@friend&lt;test&gt;&amp;')
    && strpos($page['html'], 'id="rps-playable-title"') < strpos($page['html'], 'id="rps-new-title"'),
    'Horizontal playable row includes all incoming games across history pages with escaped names and play links');
$page = run_guest_page($source, ['game' => $selected_game], user_id: 2);
check(str_contains($page['html'], 'aria-current="true"')
    && str_contains($page['html'], 'name="action" value="respond"')
    && !str_contains($page['html'], 'id="rps-new-title"')
    && !str_contains($page['html'], 'id="rps-games-title"')
    && !str_contains($page['html'], 'rps-reveal'),
    'Selecting a playable game highlights it and opens the existing hidden-move response form');
$stmt = $pdo->prepare("UPDATE rps_games SET status = 'completed', recipient_move = 'scissors', completed_at = ? WHERE token = ?");
$stmt->execute([gmdate('Y-m-d H:i:s'), $selected_game]);
foreach ([1, 2] as $viewer_id) {
    $page = run_guest_page($source, ['game' => $selected_game], user_id: $viewer_id);
    check(str_contains($page['html'], 'class="rps-reveal"')
        && str_contains($page['html'], 'class="rps-showdown" aria-hidden="true"')
        && substr_count($page['html'], 'class="rps-showdown-hand"') === 2
        && str_contains($page['html'], 'class="rps-result-content"')
        && str_contains($page['html'], 'Bir daha oyna')
        && !str_contains($page['html'], 'id="rps-new-title"')
        && !str_contains($page['html'], 'id="rps-games-title"')
        && !str_contains($page['html'], 'value="create"'),
        'Completed game shows results and replay without the redundant send form for viewer ' . $viewer_id);
}
$stmt = $pdo->prepare("UPDATE rps_games SET status = 'declined' WHERE token = ?");
$stmt->execute([$selected_game]);
$page = run_guest_page($source, ['game' => $selected_game], user_id: 1);
check(str_contains($page['html'], 'Bu oyun pas geçildi.')
    && !str_contains($page['html'], 'id="rps-new-title"')
    && !str_contains($page['html'], 'id="rps-games-title"'),
    'Declined individual game also hides creation and history');
$page = run_guest_page($source, ['opponent' => 'other'], user_id: 1);
check(str_contains($page['html'], 'id="rps-new-title"')
    && str_contains($page['html'], 'name="opponent" value="other"'),
    'Replay link opens the send form with the opponent prefilled');
$pdo->exec("INSERT INTO users (id, username) VALUES (10, 'result-viewer'), (11, 'result-friend'), (12, 'other-viewer')");
$insert_result = $pdo->prepare("INSERT INTO rps_games (token, challenger_id, recipient_id, challenger_move, recipient_move, status, created_at, completed_at) VALUES (?, 10, 11, 'rock', 'paper', ?, '2026-02-01 00:00:00', '2026-02-01 00:01:00')");
$result_tokens = [];
for ($i = 1; $i <= 7; $i++) {
    $result_tokens[$i] = str_pad('a' . $i, 64, 'd');
    $insert_result->execute([$result_tokens[$i], $i === 7 ? 'pending' : 'completed']);
}
$insert_notification = $pdo->prepare('INSERT INTO notifications (user_id, target_url, read_at) VALUES (?, ?, ?)');
foreach ([[10, 1, null], [10, 1, null], [10, 6, null], [10, 3, '2026-02-02 00:00:00'], [10, 7, null], [11, 2, null], [12, 4, null]] as [$viewer, $number, $read_at]) {
    $insert_notification->execute([$viewer, '/tas-kagit-makas?game=' . $result_tokens[$number], $read_at]);
}
$has_result_badge = static function (string $html, string $token): bool {
    $dom = new \DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xpath = new \DOMXPath($dom);
    return $xpath->query('//ul[@class="rps-games"]/li[a[contains(@href, "game=' . $token . '")]]/span[@class="rps-result-unread" and text()="Yeni sonuç"]')->length === 1;
};
$page = run_guest_page($source, [], user_id: 10);
check($has_result_badge($page['html'], $result_tokens[1])
    && !$has_result_badge($page['html'], $result_tokens[2])
    && !$has_result_badge($page['html'], $result_tokens[3])
    && !$has_result_badge($page['html'], $result_tokens[4])
    && substr_count($page['html'], 'class="rps-result-unread"') === 1
    && rps_unread_count($pdo, 10, '/tas-kagit-makas') === 4,
    'Only completed games with this viewer’s unread notification show one result marker');
$page = run_guest_page($source, ['oyun-sayfa' => '2'], user_id: 10);
check($has_result_badge($page['html'], $result_tokens[6])
    && !$has_result_badge($page['html'], $result_tokens[7]),
    'Unread results remain marked on later pages without marking pending invitations as results');
run_guest_page($source, ['game' => $result_tokens[1]], user_id: 10);
$page = run_guest_page($source, [], user_id: 10);
check(!$has_result_badge($page['html'], $result_tokens[1])
    && rps_unread_count($pdo, 10, '/tas-kagit-makas') === 2,
    'Opening a result clears its marker and the same notifications counted in navigation');
$mark_read = $pdo->prepare('UPDATE notifications SET read_at = ? WHERE user_id = ? AND target_url = ?');
$mark_read->execute(['2026-02-02 00:00:00', 10, '/tas-kagit-makas?game=' . $result_tokens[6]]);
$page = run_guest_page($source, ['oyun-sayfa' => '2'], user_id: 10);
check(!$has_result_badge($page['html'], $result_tokens[6])
    && rps_unread_count($pdo, 10, '/tas-kagit-makas') === 1,
    'Marking the notification read elsewhere also clears its result marker');
$page = run_guest_page($source, ['oyun-sayfa' => ['invalid']], user_id: 1);
check($page['status'] === 400 && str_contains($page['html'], 'Oyun sayfası geçersiz.'),
    'Invalid pagination input receives an explicit error');
echo "PASS: isolated guest page checks; no live database or mail used.\n";
