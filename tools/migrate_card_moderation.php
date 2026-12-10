<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (($argv[1] ?? '') !== '--apply') {
    fwrite(STDERR, "Usage: php tools/migrate_card_moderation.php --apply\nExisting cards stay approved; new cards are public while awaiting review.\n");
    exit(1);
}
require_once __DIR__ . '/../includes/db.php';

try {
    $sql = file_get_contents(__DIR__ . '/../migrations/0022_community_card_moderation.sql');
    if ($sql === false) throw new RuntimeException('Cannot read card moderation migration.');
    $sql = preg_replace('/^\s*--[^\n]*(?:\n|$)/m', '', $sql);
    foreach (explode(';', $sql) as $statement) {
        if (trim($statement) === '') continue;
        if (str_contains($statement, 'ADD COLUMN moderation_status')) {
            $installed = $pdo->query("SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = DATABASE() AND table_name = 'community_cards' AND column_name = 'moderation_status'");
            if ((int)$installed->fetchColumn()) continue;
        }
        $pdo->exec($statement);
    }
    echo "PASS: Card moderation schema ready. Existing cards preserved; new submissions default to pending.\n";
} catch (Throwable $e) {
    error_log('Card moderation migration: ' . $e->getMessage());
    fwrite(STDERR, "Card moderation migration failed. Check the PHP error log; rerun after resolving the error.\n");
    exit(1);
}
