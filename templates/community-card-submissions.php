<?php if ($viewer && !$card):
    $stmt = $pdo->prepare("SELECT c.id, c.title, c.moderation_status FROM community_cards c
        JOIN groups_table g ON g.id = c.group_id
        WHERE c.user_id = ? AND c.moderation_status <> 'approved' AND (? = 0 OR c.group_id = ?)
        AND (g.is_private = 0 OR EXISTS (SELECT 1 FROM group_members m WHERE m.group_id = g.id AND m.user_id = ?))
        ORDER BY c.id DESC LIMIT 50");
    $stmt->execute([$viewer, $groupId, $groupId, $viewer]);
    $submissions = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($submissions): ?>
        <section class="community-cards-panel" aria-label="Kart başvurularım">
            <h2>Kart başvurularım</h2>
            <p>Son 50 inceleme bekleyen veya reddedilen kartınız. Reddedilen kartı açarak düzeltebilirsiniz.</p>
            <?php foreach ($submissions as $submission): ?>
                <a class="community-cards-list-item" href="<?= $e(BASE_PATH . '/community_cards.php?id=' . $submission['id']) ?>">
                    <strong><?= $e($submission['title']) ?></strong>
                    <span><?= $e(community_card_moderation_labels()[$submission['moderation_status']]) ?></span>
                </a>
            <?php endforeach; ?>
        </section>
    <?php endif;
endif; ?>
