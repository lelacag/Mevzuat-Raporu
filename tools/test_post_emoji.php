<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../modules/post_emoji.php';
define('BASE_PATH', '');

function check_emoji($condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function require_csrf(): void {
    if (($_POST['csrf_token'] ?? '') !== 'valid') {
        throw new RuntimeException('Invalid CSRF token');
    }
}

function get_draft($user_id): string {
    return $GLOBALS['draft'] ?? '';
}

function save_draft($user_id, $content): void {
    $GLOBALS['draft'] = $content;
}

function home_emoji_request(array $post): array {
    $source = file_get_contents(__DIR__ . '/../index.php');
    $start = strpos($source, '$skip_create = false;');
    $end = strpos($source, '// Handle post creation', $start);
    check_emoji($start !== false && $end !== false, 'Home composer handler exists.');
    $_POST = $post;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $user_id = 1;
    $errors = [];
    eval(substr($source, $start, $end - $start));
    return [$skip_create, $show_schedule, $errors];
}

function new_post_emoji_request(array $post): array {
    $source = file_get_contents(__DIR__ . '/../post.php');
    $start = strpos($source, "if (\$_SERVER['REQUEST_METHOD'] === 'POST' && isset(\$_POST['insert_emoji']))");
    $end = strpos($source, "} elseif (\$_SERVER['REQUEST_METHOD'] === 'POST' && isset(\$_POST['action'])", $start);
    check_emoji($start !== false && $end !== false, 'New post emoji handler exists.');
    $_POST = $post;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $draft_content = '';
    $errors = [];
    eval(substr($source, $start, $end - $start) . '}');
    return [$draft_content, $errors];
}

check_emoji(post_append_emoji('', '😀') === '😀', 'An empty draft accepts an emoji.');
check_emoji(post_append_emoji("  Merhaba\n", '❤️') === "  Merhaba\n❤️", 'Existing whitespace and multi-codepoint emojis are preserved.');
check_emoji(post_append_emoji('Merhaba', '<script>') === null, 'Unknown values are rejected.');
check_emoji(post_append_emoji('Merhaba', ['😀']) === null, 'Non-string values are rejected.');

$request = ['csrf_token' => 'valid', 'content' => "  Merhaba\n", 'insert_emoji' => '😀', 'scheduled_at' => '2027-01-01T12:00'];
[$skip, $schedule, $errors] = home_emoji_request($request);
check_emoji($skip && $schedule && !$errors && $GLOBALS['draft'] === "  Merhaba\n😀", 'Home selection saves the draft without publishing and keeps scheduling open.');
check_emoji($_POST['scheduled_at'] === $request['scheduled_at'], 'Home selection keeps the scheduled time.');
[$content, $errors] = new_post_emoji_request($request);
check_emoji($content === "  Merhaba\n😀" && !$errors && $_POST['scheduled_at'] === $request['scheduled_at'], 'New post selection preserves draft and schedule.');
$request['insert_emoji'] = 'invalid';
[$skip, , $errors] = home_emoji_request($request);
check_emoji($skip && $errors && $_POST['content'] === "  Merhaba\n", 'Invalid home selection does not publish or alter text.');
[$content, $errors] = new_post_emoji_request($request);
check_emoji($errors && $content === "  Merhaba\n", 'Invalid new post selection preserves text.');
$request['csrf_token'] = 'invalid';
foreach (['home_emoji_request', 'new_post_emoji_request'] as $handler) {
    try {
        $handler($request);
        throw new LogicException('Missing CSRF rejection.');
    } catch (RuntimeException $error) {
        check_emoji($error->getMessage() === 'Invalid CSRF token', 'Emoji selections require CSRF.');
    }
}

$_POST = [];
ob_start();
require __DIR__ . '/../templates/post-emoji-picker.php';
$picker = ob_get_clean();
check_emoji(strpos($picker, '<details class="post-emoji-picker">') !== false, 'The picker starts closed.');
check_emoji(strpos($picker, 'name="insert_emoji" value="😀" formnovalidate') !== false, 'Emoji buttons submit without requiring text.');
check_emoji(strpos($picker, 'composer.svg?v=' . filemtime(__DIR__ . '/../assets/icons/composer.svg') . '#emoji') !== false, 'The picker uses a cache-busted composer icon.');
$_POST['insert_emoji'] = '😀';
ob_start();
require __DIR__ . '/../templates/post-emoji-picker.php';
$picker = ob_get_clean();
check_emoji(strpos($picker, '<details class="post-emoji-picker" open>') !== false, 'The picker remains open after selection.');
echo "Post emoji tests passed.\n";
