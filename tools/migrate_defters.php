<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (($argv[1] ?? '') !== '--apply') {
    fwrite(STDERR, "Usage: php tools/migrate_defters.php --apply\nApplies additive community-card/Defter schema changes; no activity is backfilled.\n");
    exit(1);
}
require_once __DIR__ . '/../includes/db.php';

try {
    foreach (['scheduled_at' => 'DATETIME DEFAULT NULL', 'deleted_at' => 'TIMESTAMP NULL DEFAULT NULL'] as $name => $definition) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'group_posts' AND column_name = ?");
        $stmt->execute([$name]);
        if (!(int)$stmt->fetchColumn()) {
            $pdo->exec('ALTER TABLE group_posts ADD COLUMN ' . $name . ' ' . $definition);
            echo 'Added group_posts.', $name, "\n";
        }
    }
    foreach (['0018_community_cards.sql', '0021_defters.sql'] as $file) {
        $sql = file_get_contents(__DIR__ . '/../migrations/' . $file);
        if ($sql === false) throw new RuntimeException('Cannot read migration: ' . $file);
        $sql = preg_replace('/^\s*--[^\n]*(?:\n|$)/m', '', $sql);
        foreach (explode(';', $sql) as $statement) {
            if (trim($statement) !== '') $pdo->exec($statement);
        }
        echo 'Applied ', $file, "\n";
    }
    echo "Defter schema ready. Run php tools/migrate_card_moderation.php --apply and php tools/migrate_defter_rewards.php --apply before enabling COMMUNITY_CARDS_ENABLED=1.\n";
} catch (Throwable $e) {
    error_log('Defter migration failed: ' . $e->getMessage());
    fwrite(STDERR, "Migration failed; check the PHP error log. Earlier additive DDL may already be applied; rerun after resolving the error.\n");
    exit(1);
}
