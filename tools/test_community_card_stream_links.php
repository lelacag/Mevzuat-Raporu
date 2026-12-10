<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../modules/community_card_stream_links.php';

function stream_check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS: $message\n";
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE community_card_stream_links (id INTEGER PRIMARY KEY, card_id INTEGER, provider TEXT, url TEXT)');
community_card_stream_link_add($pdo, 1, ' Prime Video ', ' https://example.com/watch?a=1&b=2 ');
$links = community_card_stream_links($pdo, 1);
stream_check(count($links) === 1 && $links[0]['provider'] === 'Prime Video', 'Adds a link to the requested card');
stream_check(community_card_stream_links($pdo, 2) === [], 'Links are scoped to their card');
stream_check(community_card_stream_platform_icon('Apple TV+') === community_card_stream_platform_icon('Apple TV'), 'Existing platform aliases use the same icon');
stream_check(community_card_stream_platform_icon('Unknown platform') === 'U', 'Unknown platforms receive an initial icon');
foreach ([
    ['Test', 'javascript:alert(1)'],
    ['Test', 'https://user:pass@example.com/'],
    ['', 'https://example.com/'],
    ['Test', 'https://example.com/' . str_repeat('a', 2048)],
] as [$provider, $url]) {
    try {
        community_card_stream_link_add($pdo, 1, $provider, $url);
        throw new RuntimeException('Invalid link was accepted');
    } catch (InvalidArgumentException $ex) {
        stream_check(true, 'Invalid provider or URL rejected');
    }
}
try {
    community_card_stream_link_delete($pdo, 2, (int)$links[0]['id']);
    throw new RuntimeException('Deleted link from another card');
} catch (InvalidArgumentException $ex) {
    stream_check(count(community_card_stream_links($pdo, 1)) === 1, 'Cannot delete a different card’s link');
}
community_card_stream_link_delete($pdo, 1, (int)$links[0]['id']);
stream_check(community_card_stream_links($pdo, 1) === [], 'Deletes the selected card link');

$actions = realpath(__DIR__ . '/../includes/community-card-stream-actions.php');
$module = realpath(__DIR__ . '/../modules/community_card_stream_links.php');
$code = <<<'PHP'
require $argv[1];
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE community_card_stream_links (id INTEGER PRIMARY KEY, card_id INTEGER, provider TEXT, url TEXT)');
$_SERVER['REQUEST_METHOD'] = 'POST';
$action = 'add_stream_link';
$admin = $argv[3] === 'admin';
$card = ['card_type' => $argv[4]];
$cardId = 1;
$streamRedirect = '/card';
$_POST = ['provider' => $argv[5], 'provider_other' => $argv[6], 'stream_url' => 'https://example.com/'];
register_shutdown_function(function () use ($pdo) {
    echo "\nSTATUS:", http_response_code() ?: 200, " ROWS:", $pdo->query('SELECT COUNT(*) FROM community_card_stream_links')->fetchColumn();
    echo " PROVIDER:", $pdo->query('SELECT provider FROM community_card_stream_links')->fetchColumn() ?: '';
});
require $argv[2];
PHP;
foreach ([
    ['member', 'film', 'Netflix', '', 'STATUS:403 ROWS:0'],
    ['admin', 'book', 'Netflix', '', 'STATUS:403 ROWS:0'],
    ['admin', 'film', 'Netflix', '', 'STATUS:302 ROWS:1 PROVIDER:Netflix'],
    ['admin', 'film', '__other__', 'Local service', 'STATUS:302 ROWS:1 PROVIDER:Local service'],
] as [$role, $type, $provider, $other, $expected]) {
    $proc = proc_open([PHP_BINARY, '-r', $code, $module, $actions, $role, $type, $provider, $other], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Cannot start action fixture');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($proc) !== 0 || !str_contains($output, $expected)) {
        throw new RuntimeException("Action fixture failed: $role $type: $output $errors");
    }
    stream_check(true, "$role $type action authorization");
}
