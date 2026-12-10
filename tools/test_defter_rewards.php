<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/test_defters.php';

function reward_invalid(callable $operation): void {
    try {
        $operation();
    } catch (InvalidArgumentException $expected) {
        return;
    }
    throw new RuntimeException('Invalid reward operation succeeded');
}
function reward_fixture(PDO $pdo, string $title): int {
    $id = defter_save($pdo, 0, ['title' => $title, 'description' => '', 'card_type' => 'film'], 1);
    defter_assign_card($pdo, $id, 7, 0, 1);
    defter_change_status($pdo, $id, 'published', 1);
    return $id;
}
function reward_review(PDO $pdo, int $user): void {
    $pdo->prepare("INSERT INTO group_posts (group_id, user_id, content) VALUES (1, ?, 'A qualifying reward review')")->execute([$user]);
    $post = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO community_card_posts (post_id, card_id, is_review) VALUES (?, 7, 1)')->execute([$post]);
    community_card_set_rating($pdo, 7, $user, 8);
}
function reward_input(string $codes = '', bool $enabled = true, string $title = 'Cinema gift'): array {
    return ['reward_title' => $title, 'reward_description' => 'Use this coupon once.',
        'reward_codes' => $codes, 'reward_enabled' => $enabled ? '1' : ''];
}

$_SERVER['REQUEST_METHOD'] = 'GET';
$pdo->exec("UPDATE users SET username = CONCAT('user', id)");
$gift = reward_fixture($pdo, 'Reward collection');
check_defter(defter_reward_claim($pdo, $gift, 2) === null, 'Unconfigured collections must not award gifts');
defter_reward_save($pdo, $gift, reward_input('', false), 1);
check_defter(defter_reward_claim($pdo, $gift, 2) === null, 'Disabled rewards must not award gifts');
reward_invalid(fn() => defter_reward_claim($pdo, $gift, 0));
reward_invalid(fn() => defter_reward_save($pdo, $gift, reward_input("DUPLICATE\nDUPLICATE"), 1));
reward_invalid(fn() => defter_reward_save($pdo, $gift, reward_input(str_repeat('x', 201)), 1));
reward_invalid(fn() => defter_reward_save($pdo, $gift, reward_input(implode("\n", range(1, 1001))), 1));
$ownerCode = 'OWNER-COUPON-<&>';
$visitorCode = 'OTHER-USER-COUPON';
defter_reward_save($pdo, $gift, reward_input($ownerCode . "\n" . $visitorCode), 1);
$html = defter_test_render($pdo, ['username' => 'reviewer', 'id' => $gift]);
check_defter(str_contains($html, 'Tebrikler! Defteri tamamladın') && str_contains($html, 'defter-confetti"')
    && str_contains($html, htmlspecialchars($ownerCode, ENT_QUOTES, 'UTF-8')), 'Previously completed owners receive a coupon and a first-visit CSS celebration');
$again = defter_reward_claim($pdo, $gift, 2);
check_defter(!$again['is_new'] && $again['code'] === $ownerCode, 'Repeated visits must return the original gift without a new celebration');
$html = defter_test_render($pdo, ['username' => 'reviewer', 'id' => $gift]);
check_defter(!str_contains($html, 'class="defter-confetti"'), 'Refreshing the real page must not replay celebration');
$stats = defter_reward_admin_data($pdo, $gift, 1);
check_defter($stats['assigned'] === 1 && $stats['available'] === 1, 'Refreshes must not consume extra codes');
reward_review($pdo, 1);
$other = defter_reward_claim($pdo, $gift, 1);
check_defter($other['code'] === $visitorCode && $other['is_new'], 'Different users must receive distinct codes');
$html = defter_test_render($pdo, ['username' => 'publisher', 'id' => $gift]);
check_defter(!str_contains($html, $visitorCode) && !str_contains($html, htmlspecialchars($ownerCode, ENT_QUOTES, 'UTF-8'))
    && !str_contains($html, 'class="defter-confetti"'), 'Viewing another profile must not reveal coupons or celebrate');
$html = defter_test_render($pdo, ['username' => 'reviewer', 'id' => $gift, 'preview' => 1]);
check_defter(!str_contains($html, htmlspecialchars($ownerCode, ENT_QUOTES, 'UTF-8')), 'Admin previews must not expose or claim owner gifts');
$unvisited = defter_save($pdo, 0, ['title' => 'Unvisited owner', 'description' => '', 'card_type' => 'film'], 1);
defter_assign_card($pdo, $unvisited, 1, 0, 1);
defter_change_status($pdo, $unvisited, 'published', 1);
defter_reward_save($pdo, $unvisited, reward_input('UNVISITED-CODE'), 1);
defter_test_render($pdo, ['username' => 'publisher', 'id' => $unvisited]);
check_defter(defter_reward_completion($pdo, $unvisited, 1) === null
    && defter_reward_admin_data($pdo, $unvisited, 1)['available'] === 1, 'Visiting someone elses completed Defter must not assign their reward');
$previewOnly = reward_fixture($pdo, 'Preview only');
defter_reward_save($pdo, $previewOnly, reward_input('PREVIEW-ONLY-CODE'), 1);
defter_test_render($pdo, ['username' => 'reviewer', 'id' => $previewOnly, 'preview' => 1]);
check_defter(defter_reward_completion($pdo, $previewOnly, 2) === null, 'Owner previews must not consume coupons');
$audit = implode("\n", $pdo->query('SELECT target FROM defter_audit_logs')->fetchAll(PDO::FETCH_COLUMN));
check_defter(!str_contains($audit, $ownerCode) && !str_contains($audit, $visitorCode), 'Audit targets must never contain coupon secrets');
$pdo->exec("UPDATE community_cards SET moderation_status = 'rejected' WHERE id = 7");
check_defter(defter_reward_claim($pdo, $gift, 2)['code'] === $ownerCode, 'Earned gifts must survive later moderation or progress loss');
$pdo->exec("UPDATE community_cards SET moderation_status = 'approved' WHERE id = 7");
defter_reward_save($pdo, $gift, reward_input('', false, 'Changed future gift'), 1);
check_defter(defter_reward_claim($pdo, $gift, 1)['reward_title'] === 'Cinema gift', 'Earned gifts retain their original terms even when disabled or renamed');

$blocked = reward_fixture($pdo, 'Blocked completion');
defter_assign_card($pdo, $blocked, 1, 1, 1);
defter_reward_save($pdo, $blocked, reward_input('BLOCKED-CODE'), 1);
$pdo->exec("UPDATE community_cards SET moderation_status = 'rejected' WHERE id = 1");
check_defter(count(defter_user_cards($pdo, 2, $blocked)) === 1 && defter_reward_claim($pdo, $blocked, 2) === null,
    'A hidden missing card must not shrink the target into a false completion');
$pdo->exec("UPDATE community_cards SET moderation_status = 'approved' WHERE id = 1");
check_defter(defter_reward_claim($pdo, $blocked, 2) === null, 'Incomplete reviews and ratings must not earn gifts');
$pdo->prepare('DELETE FROM defter_cards WHERE defter_id = ?')->execute([$blocked]);
check_defter(defter_reward_claim($pdo, $blocked, 2) === null, 'A published collection with no assignments is not complete');
$draft = defter_save($pdo, 0, ['title' => 'Draft reward', 'description' => '', 'card_type' => 'film'], 1);
defter_assign_card($pdo, $draft, 7, 0, 1);
defter_reward_save($pdo, $draft, reward_input('DRAFT-CODE'), 1);
check_defter(defter_reward_claim($pdo, $draft, 2) === null, 'Draft previews must never grant gifts');
defter_change_status($pdo, $draft, 'published', 1);
check_defter(defter_reward_claim($pdo, $draft, 2)['code'] === 'DRAFT-CODE', 'Publishing makes an already complete user eligible');

$waiting = reward_fixture($pdo, 'Waiting gifts');
defter_reward_save($pdo, $waiting, reward_input(), 1);
$pending = defter_reward_claim($pdo, $waiting, 2);
check_defter($pending['code'] === null && $pending['is_new'], 'Empty stock must create a durable waiting entitlement');
reward_review($pdo, 3);
$pendingOther = defter_reward_claim($pdo, $waiting, 3);
check_defter($pendingOther['code'] === null, 'Additional completions wait without receiving another users code');
$pdo->prepare("UPDATE defter_completions SET completed_at = '2026-01-01 00:00:00' WHERE defter_id = ? AND user_id = 2")->execute([$waiting]);
$html = defter_test_render($pdo, ['username' => 'reviewer', 'id' => $waiting]);
check_defter(str_contains($html, 'Hediyen hazırlanıyor') && !str_contains($html, 'class="defter-confetti"'), 'Waiting gifts are visible without repeated animation');
community_card_remove_rating($pdo, 7, 3);
defter_reward_save($pdo, $waiting, reward_input("FIRST-IN-LINE\n0", false, 'New gift terms'), 1);
check_defter(defter_reward_completion($pdo, $waiting, 2)['code'] === 'FIRST-IN-LINE'
    && defter_reward_completion($pdo, $waiting, 3)['code'] === '0', 'Refilling stock must serve existing waiting gifts in order, even after progress loss or disabling rewards');
check_defter(defter_reward_completion($pdo, $waiting, 3)['reward_title'] === 'Cinema gift', 'Waiting entitlements retain original gift terms');
$rendered = defter_test_render_admin($pdo, ['id' => $waiting]);
check_defter(str_contains($rendered, 'Tamamlama Hediyesi') && str_contains($rendered, 'FIRST-IN-LINE')
    && str_contains($rendered, 'user3'), 'Admin workspace must expose configuration, stock and recipient codes');
reward_invalid(fn() => defter_reward_save($pdo, $waiting, reward_input("NEW-BUT-ROLLBACK\n" . $ownerCode), 1));
check_defter(defter_reward_config($pdo, $waiting)['title'] === 'New gift terms'
    && defter_reward_admin_data($pdo, $waiting, 1)['available'] === 0, 'Duplicate pool imports must roll back config and every preceding code');

$pdo->exec('ALTER TABLE defter_audit_logs ADD CONSTRAINT fixture_reward_admin CHECK (admin_id <> 999)');
try {
    defter_reward_save($pdo, $waiting, reward_input('AUDIT-FAILURE-CODE'), 999);
    throw new RuntimeException('Stock import succeeded without an audit record');
} catch (PDOException $expected) {
}
check_defter(defter_reward_admin_data($pdo, $waiting, 1)['available'] === 0, 'Audit failure must roll back coupon imports');

$atomic = reward_fixture($pdo, 'Atomic gifts');
reward_review($pdo, 5);
defter_reward_save($pdo, $atomic, reward_input('ATOMIC-CODE'), 1);
$pdo->exec('ALTER TABLE defter_completions ADD CONSTRAINT fixture_reward_assignment CHECK (user_id <> 5 OR code_id IS NULL)');
try {
    defter_reward_claim($pdo, $atomic, 5);
    throw new RuntimeException('Assignment constraint did not fail');
} catch (PDOException $expected) {
}
check_defter(defter_reward_completion($pdo, $atomic, 5) === null
    && defter_reward_admin_data($pdo, $atomic, 1)['available'] === 1, 'A failed assignment must roll back completion and leave the coupon available');
check_defter(defter_reward_claim($pdo, $atomic, 2)['code'] === 'ATOMIC-CODE', 'A rolled-back code must remain claimable by another eligible user');
try {
    $pdo->prepare('INSERT INTO defter_completions (defter_id, user_id, reward_title, reward_description) VALUES (?, 2, ?, ?)')
        ->execute([$atomic, 'Duplicate', '']);
    throw new RuntimeException('Duplicate completion was accepted');
} catch (PDOException $expected) {
}
echo "PASS: Defter rewards, one-time coupons, owner privacy, moderation/empty/draft guards, stock refill, retained gifts, snapshots, rollback and CSS celebration rendering\n";
