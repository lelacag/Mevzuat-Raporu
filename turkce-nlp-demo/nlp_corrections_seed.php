<?php
/**
 * CLI: seed nlp_corrections from grammar-corrections*.txt and export.
 * Usage: php nlp_corrections_seed.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/nlp_corrections_lib.php';

nlp_corrections_ensure_table();
$seed = nlp_corrections_seed_from_files();
$export = nlp_corrections_export();
$counts = nlp_corrections_counts();

echo json_encode([
    'seed' => $seed,
    'export' => $export,
    'counts' => $counts,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";

exit(!empty($export['ok']) ? 0 : 1);
