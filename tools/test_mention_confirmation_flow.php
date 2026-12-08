<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (($argv[1] ?? '') === '--fixture') {
    $case = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
    function get_user_by_username($name) {
        global $case;
        $users = [
            'user' => ['id' => 1, 'username' => 'user'],
            'user name' => ['id' => 2, 'username' => 'user name'],
            'other' => ['id' => 3, 'username' => 'other'],
            'other name' => ['id' => 4, 'username' => 'other name'],
        ];
        if ($case['removed'] && $name === 'user name') return false;
        return $users[$name] ?? false;
    }
    function get_user_by_slug($name) { return false; }
    function verify_csrf_token($token) { return $token === 'valid'; }
    function generate_csrf_token() { return 'valid'; }
    function t($key) { return $key; }

    $source = file_get_contents(__DIR__ . '/../modules/mentions.php');
    $source = str_replace("require_once __DIR__ . '/../includes/header.php';", '', $source, $headerCount);
    $source = str_replace("require __DIR__ . '/../includes/footer.php';", '', $source, $footerCount);
    if ($headerCount !== 1 || $footerCount !== 1) throw new RuntimeException('Fixture no longer matches confirmation dependencies');
    eval(substr($source, 5));

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = [
        'csrf_token' => 'valid', 'action' => 'create_post', 'content' => $case['text'],
        'mention_choice' => ['content' => $case['choices']],
    ];
    $_FILES = $case['upload'] ? ['image' => ['error' => UPLOAD_ERR_OK]] : [];
    echo json_encode(confirm_mention_request($case['text']));
    exit;
}

function confirm_request(string $text, array $choices = [], bool $removed = false, bool $upload = false): string {
    $case = ['text' => $text, 'choices' => $choices, 'removed' => $removed, 'upload' => $upload];
    $process = proc_open([PHP_BINARY, '-n', __FILE__, '--fixture', json_encode($case)],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Cannot start confirmation fixture');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $errors !== '') throw new RuntimeException($errors . $output);
    return $output;
}

$form = confirm_request('@user name', [], false, true);
if (!str_contains($form, 'value="full:2"') || !str_contains($form, 'value="first:1"')
    || !str_contains($form, 'name="image" required') || !str_contains($form, 'name="action" value="create_post"')) {
    throw new RuntimeException('Initial request did not render the confirmation form');
}
$result = json_decode(confirm_request('@user name', [0 => 'first:1']), true, 512, JSON_THROW_ON_ERROR);
if (($result[0]['user_id'] ?? null) !== 1 || $result[0]['length'] !== strlen('@user')) {
    throw new RuntimeException('Confirmed request did not preserve the selected account');
}
$form = confirm_request('@user name', [0 => 'full:2'], true);
if (str_contains($form, 'value="full:2"') || !str_contains($form, 'value="first:1"')
    || !str_contains($form, 'value="none"')) {
    throw new RuntimeException('Removed accounts must require a new selection');
}
$form = confirm_request('@user name and @other name', [0 => 'none'], true);
if (!str_contains($form, 'name="mention_choice[content][0]" value="none"')
    || !str_contains($form, 'value="full:4"')) {
    throw new RuntimeException('Unchanged choices must survive subsequent confirmation');
}
echo "PASS: server-rendered confirmation, upload reselection, account changes, and choice preservation\n";
