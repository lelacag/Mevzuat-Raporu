<?php
// CLI only. --mysql uses temporary tables that shadow, never modify, application tables.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../modules/word_game_test.php';
$mysql = in_array('--mysql', $argv, true);
if ($mysql) {
    require_once __DIR__ . '/../includes/db.php';
    $pdo = db_connect();
    $schema = file_get_contents(__DIR__ . '/../migrations/0008_word_game_test.sql');
    $schema = preg_replace('/^--.*$/m', '', $schema);
    $schema = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $schema);
    foreach (explode(';', $schema) as $statement) {
        if (trim($statement) !== '') {
            $pdo->exec($statement);
        }
    }
    $pdo->exec('CREATE TEMPORARY TABLE notifications (user_id BIGINT PRIMARY KEY, type VARCHAR(30), text TEXT, from_user_id BIGINT, target_url TEXT) ENGINE=InnoDB');
} else {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE word_game_test_accounts (user_id INTEGER PRIMARY KEY, points INTEGER NOT NULL DEFAULT 0, referrer_id INTEGER, first_completed INTEGER NOT NULL DEFAULT 0, bonus_day TEXT, bonus_count INTEGER NOT NULL DEFAULT 0);
        CREATE TABLE word_game_test_games (user_id INTEGER, play_day TEXT, words_json TEXT, version INTEGER NOT NULL DEFAULT 0, finished INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (user_id, play_day));
        CREATE TABLE word_game_test_invites (token TEXT PRIMARY KEY, inviter_id INTEGER, recipient_id INTEGER, play_day TEXT);
        CREATE TABLE notifications (user_id INTEGER PRIMARY KEY, type TEXT, text TEXT, from_user_id INTEGER, target_url TEXT)');
}

function wg_check(bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

function wg_reject(callable $work, string $label): void {
    try {
        $work();
    } catch (DomainException $e) {
        wg_check($e->getMessage() !== '', $label);
        return;
    }
    throw new RuntimeException('FAIL: ' . $label . ' was accepted');
}

function wg_path(string $day): array {
    $paths = [
        'KABAK' => 'KABAK KAPAK KAYAK KAYIK KATIK KATIR SATIR SATIM SATIN SAYIN YAYIN',
        'KAPAK' => 'KAPAK KAYAK KAYIK KATIK KATIR SATIR SATIM SATIN SAYIN YAYIN YALIN',
        'KAYAK' => 'KAYAK KAYIK KATIK KATIR SATIR SATIM SATIN SAYIN YAYIN YALIN KALIN',
    ];
    return explode(' ', $paths[word_game_test_seed($day)]);
}

function wg_complete(PDO $pdo, int $user_id, string $day): void {
    $game = word_game_test_game($pdo, $user_id, $day);
    $path = wg_path($day);
    for ($i = count($game['words']); $i <= 10; $i++) {
        word_game_test_play($pdo, $user_id, $day, $i - 1, $path[$i]);
    }
}

$day = '2026-12-03';
$tomorrow = '2026-12-04';
wg_check(word_game_test_normalize('  kilim  ') === 'KİLİM'
    && word_game_test_normalize('balık') === 'BALIK'
    && word_game_test_normalize('katil') !== word_game_test_normalize('katıl'),
    'Turkish dotted and dotless I are normalized distinctly');
wg_check(word_game_test_validate(['KATIL'], 'katil') === 'KATİL',
    'Changing Turkish I to İ counts as one letter');
wg_check(word_game_test_validate(['KABAK'], 'kavak') === 'KAVAK'
    && word_game_test_validate(['KABAK', 'KAVAK'], 'kavuk') === 'KAVUK',
    'New vocabulary allows multiple consecutive one-letter moves');
wg_check(word_game_test_validate(['DİLEK'], 'çilek') === 'ÇİLEK'
    && isset(word_game_test_dictionary()[word_game_test_normalize('köprü')]),
    'Turkish letters are handled in newly added words');
wg_check(word_game_test_validate(['KAPAN'], 'sapan') === 'SAPAN',
    'KAPAN to SAPAN is accepted');
wg_check(!isset(word_game_test_dictionary()['KASAN'])
    && word_game_test_validate(['KAPAN'], 'kasan') === 'KASAN',
    'Morphology accepts a valid inflected word absent from the curated list');
wg_check(!word_game_test_morphology_accepts('İZMİR'),
    'Morphology does not accept a proper name without a common-word analysis');
wg_reject(fn() => word_game_test_validate(['KALEM'], 'KELAM'), 'Rearranging letters is rejected');
wg_reject(fn() => word_game_test_validate(['KABAK'], 'KABAK'), 'Unchanged and repeated words are rejected');
wg_reject(fn() => word_game_test_validate(['KABAK'], 'KABAZ'), 'Unknown dictionary words are rejected');
wg_reject(fn() => word_game_test_validate(['KABAK'], 'KABA1'), 'Digits are rejected');
wg_reject(fn() => word_game_test_validate(['KABAK'], 'KABA'), 'Four-letter answers are rejected');
wg_reject(fn() => word_game_test_validate(['KABAK'], 'KABAKK'), 'Six-letter answers are rejected');
wg_reject(fn() => word_game_test_validate(['KABAK'], "\xFF"), 'Malformed UTF-8 is rejected explicitly');
if (class_exists('Normalizer')) {
    wg_check(word_game_test_normalize("c\u{0327}elik") === 'ÇELİK', 'Decomposed Turkish letters normalize to single letters');
}
foreach (array_keys(word_game_test_dictionary()) as $word) {
    if (!preg_match('/\A[ABCÇDEFGĞHIİJKLMNOÖPRSŞTUÜVYZ]{5}\z/u', $word)) {
        throw new RuntimeException('Invalid test vocabulary: ' . $word);
    }
}
$seeds = [];
for ($i = 1; $i <= 31; $i++) {
    $test_day = sprintf('2026-12-%02d', $i);
    $history = [word_game_test_seed($test_day)];
    if (isset($seeds[$history[0]])) {
        continue;
    }
    $seeds[$history[0]] = true;
    foreach (array_slice(wg_path($test_day), 1) as $word) {
        $history[] = word_game_test_validate($history, $word);
    }
    wg_check(count($history) === 11, $history[0] . ' has a playable ten-move chain');
}
wg_check(count($seeds) === 3, 'All three daily starting words were exercised');
wg_reject(fn() => word_game_test_start($pdo, 99, $day, false), 'Uninvited members cannot enroll');
wg_check(word_game_test_account($pdo, 99) === null, 'Rejected enrollment leaves no account');

foreach ([77 => 'SAPAN', 78 => 'KASAN'] as $fixture_user => $fixture_word) {
    word_game_test_start($pdo, $fixture_user, $day, true);
    $stmt = $pdo->prepare('UPDATE word_game_test_games SET words_json = ? WHERE user_id = ? AND play_day = ?');
    $stmt->execute([json_encode(['KAPAN'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $fixture_user, $day]);
    word_game_test_play($pdo, $fixture_user, $day, 0, $fixture_word);
    $fixture_game = word_game_test_game($pdo, $fixture_user, $day);
    wg_check($fixture_game['words'] === ['KAPAN', $fixture_word]
        && (int)word_game_test_account($pdo, $fixture_user)['points'] === 10,
        "$fixture_word is persisted and awarded exactly ten points");
    wg_reject(fn() => word_game_test_play($pdo, $fixture_user, $day, 0, $fixture_word),
        "$fixture_word cannot earn points twice from a stale submission");
}

word_game_test_start($pdo, 1, $day, true);
word_game_test_start($pdo, 1, $day, true);
$path = wg_path($day);
wg_check(word_game_test_game($pdo, 1, $day)['words'] === [$path[0]], 'Starting twice preserves the same daily game');
word_game_test_play($pdo, 1, $day, 0, $path[1]);
wg_reject(fn() => word_game_test_play($pdo, 1, $day, 0, $path[2]), 'Double submissions and stale tabs cannot award points');
wg_reject(fn() => word_game_test_play($pdo, 1, $day, 1, $path[0]), 'Earlier words cannot be reused');
wg_check((int)word_game_test_account($pdo, 1)['points'] === 10, 'Only accepted words award ten points');
wg_complete($pdo, 1, $day);
wg_check((int)word_game_test_account($pdo, 1)['points'] === 100
    && (int)word_game_test_game($pdo, 1, $day)['finished'] === 1,
    'Ten accepted words complete the game at exactly 100 points');
wg_reject(fn() => word_game_test_play($pdo, 1, $day, 10, 'YALIM'), 'Completed games cannot earn more points');
word_game_test_start($pdo, 1, $day, true);
wg_check(count(word_game_test_game($pdo, 1, $day)['words']) === 11, 'Starting again never resets a completed game');

$token = word_game_test_create_invite($pdo, 1, $day, null, '');
wg_check((bool)preg_match('/\A[a-f0-9]{64}\z/', $token), 'Share links use random 256-bit invitation tokens');
wg_reject(fn() => word_game_test_invite($pdo, $token, $day, 1), 'Self-invitations are rejected');
wg_reject(fn() => word_game_test_invite($pdo, $token, $tomorrow, 2), 'Yesterday’s invitations expire');
wg_reject(fn() => word_game_test_start($pdo, 2, $day, false, str_repeat('f', 64)), 'Forged invitation tokens are rejected');
word_game_test_invite($pdo, $token, $day, 2);
wg_check(word_game_test_account($pdo, 2) === null, 'Viewing an invitation does not enroll or award points');
word_game_test_start($pdo, 2, $day, false, $token);
wg_check(word_game_test_game($pdo, 2, $day)['words'][0] === $path[0], 'Invited players receive the same daily puzzle');
wg_complete($pdo, 2, $day);
wg_check((int)word_game_test_account($pdo, 1)['points'] === 120, 'First invited completion awards exactly twenty bonus points');
word_game_test_start($pdo, 2, $tomorrow, false);
wg_complete($pdo, 2, $tomorrow);
wg_check((int)word_game_test_account($pdo, 1)['points'] === 120, 'Later completions never repeat the invitation bonus');
wg_check((int)word_game_test_account($pdo, 2)['points'] === 200, 'Scores persist across daily games independently of sessions');

$targeted = word_game_test_create_invite($pdo, 1, $day, 300, '');
wg_check((int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn() === 1, 'Member invitations create an in-site notification');
wg_reject(fn() => word_game_test_start($pdo, 301, $day, false, $targeted), 'Targeted invitations cannot be claimed by another member');
word_game_test_start($pdo, 300, $day, false, $targeted);
$before = (int)$pdo->query('SELECT COUNT(*) FROM word_game_test_invites')->fetchColumn();
try {
    word_game_test_create_invite($pdo, 1, $day, 300, '');
    throw new RuntimeException('Expected notification insert failure');
} catch (PDOException $e) {
    wg_check((int)$pdo->query('SELECT COUNT(*) FROM word_game_test_invites')->fetchColumn() === $before
        && !$pdo->inTransaction(), 'Notification failure rolls back the invitation and releases the transaction');
}
word_game_test_start($pdo, 3, $day, false, $token);
word_game_test_play($pdo, 3, $day, 0, $path[1]);
word_game_test_play($pdo, 3, $day, 1, '', true);
wg_check((int)word_game_test_account($pdo, 3)['points'] === 10
    && (int)word_game_test_account($pdo, 1)['points'] === 120
    && (int)word_game_test_account($pdo, 3)['first_completed'] === 0,
    'Early finish preserves earned points without awarding a completion bonus');
wg_reject(fn() => word_game_test_play($pdo, 3, $day, 2, $path[2]), 'Early-finished games cannot resume');

word_game_test_start($pdo, 10, $day, true);
$other_token = word_game_test_create_invite($pdo, 10, $day, null, '');
word_game_test_start($pdo, 2, $day, false, $other_token);
wg_check((int)word_game_test_account($pdo, 2)['referrer_id'] === 1, 'Existing participants cannot replace their original referrer');
for ($id = 20; $id <= 25; $id++) {
    word_game_test_start($pdo, $id, $day, false, $other_token);
    wg_complete($pdo, $id, $day);
}
wg_check((int)word_game_test_account($pdo, 10)['points'] === 100
    && (int)word_game_test_account($pdo, 10)['bonus_count'] === 5,
    'Six invited completions award only five daily bonuses');
word_game_test_start($pdo, 25, $tomorrow, false);
wg_complete($pdo, 25, $tomorrow);
wg_check((int)word_game_test_account($pdo, 10)['points'] === 100, 'A capped first completion cannot be claimed on another day');
$new_token = word_game_test_create_invite($pdo, 10, $day, null, '');
word_game_test_start($pdo, 27, $day, false, $new_token);
word_game_test_start($pdo, 27, $tomorrow, false);
wg_complete($pdo, 27, $tomorrow);
wg_check((int)word_game_test_account($pdo, 10)['points'] === 120
    && (int)word_game_test_account($pdo, 10)['bonus_count'] === 1,
    'Daily bonus allowance resets using the completion day');
for ($i = 2; $i < 10; $i++) {
    word_game_test_create_invite($pdo, 10, $day, null, '');
}
wg_reject(fn() => word_game_test_create_invite($pdo, 10, $day, null, ''), 'Invitation creation is capped at ten per day');

$escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$csrf_token = 'fixture-token';
$form_path = '/word_game_test.php?invite=' . $other_token;
$path = '/word_game_test.php';
$invite = ['inviter_id' => 10];
foreach ([null, word_game_test_game($pdo, 10, $day), word_game_test_game($pdo, 1, $day)] as $game) {
    $account = word_game_test_account($pdo, 10);
    ob_start();
    require __DIR__ . '/../templates/word-game-test-card.php';
    $html = ob_get_clean();
    wg_check(!preg_match('/<script\b|\son[a-z]+\s*=|\sstyle\s*=/i', $html),
        'Start, active and completed cards contain no JavaScript or inline styles');
    if (!$game || !$game['finished']) {
        wg_check(str_contains($html, 'method="post"')
            && str_contains($html, 'name="csrf_token" value="fixture-token"'),
            'Interactive cards use CSRF-protected POST forms');
    } else {
        wg_check(!str_contains($html, 'value="play"') && str_contains($html, '100 oyun puanı.'),
            'Completed card displays earned points and removes the play action');
    }
    if ($game && !$game['finished']) {
        wg_check(str_contains($html, 'name="version" value="0"')
            && str_contains($html, 'value="play"') && str_contains($html, 'value="finish"'),
            'Active card exposes versioned play and explicit early-finish actions');
    }
}
echo 'PASS: all word-game tests (' . ($mysql ? 'MySQL temporary tables' : 'SQLite memory') . ")\n";
