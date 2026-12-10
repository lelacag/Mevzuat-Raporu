<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function db_connect(): PDO {
    static $pdo;
    return $pdo ??= new PDO('sqlite::memory:');
}

require_once __DIR__ . '/../includes/functions_legacy.php';

function check_card_composer(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
}

$_SESSION = [];
save_draft(1, 'Existing group draft');
$text = insert_type_into_text('Card draft', 'link');
check_card_composer(str_contains($text, 'Card draft') && str_contains($text, '[link url="https://example.com"]'), 'Link is appended to the card draft');
check_card_composer(get_draft(1) === 'Existing group draft', 'Card formatting does not overwrite the regular composer draft');
$text = insert_type_into_text($text, 'spoiler');
check_card_composer(str_contains($text, '[ekstra=Ekstra]') && !str_contains($text, '[spoiler'), 'Extra uses the site’s existing extra markup');
$text = insert_type_into_text($text, 'kod');
check_card_composer(str_contains($text, '[kod]'), 'Code marker is appended');
insert_type_or_append_to_draft(1, 'link', ['content' => 'Regular draft']);
check_card_composer(str_contains(get_draft(1), 'Regular draft') && str_contains(get_draft(1), '[link url='), 'Existing composer still saves its formatted draft');
