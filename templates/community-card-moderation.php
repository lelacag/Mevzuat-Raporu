<?php if ($card['moderation_status'] !== 'approved'): ?>
<section class="community-cards-panel" aria-label="Kart inceleme durumu">
    <strong><?= $e(community_card_moderation_labels()[$card['moderation_status']]) ?></strong>
    <?php if ($card['moderation_status'] === 'pending'): ?>
        <p>Kart yayında; yönetici incelemesi bekleniyor.</p>
    <?php else: ?>
        <p>Bu kart herkese açık listelerden ve defterlerden gizlendi. Mevcut değerlendirmeler ve puanlar korunur.</p>
        <p><strong>Ret gerekçesi:</strong> <?= $e($card['moderation_reason']) ?></p>
        <?php if ((int)$viewer === (int)$card['user_id'] && !empty($group['card_member']) && !empty($group['cards_enabled']) && !is_user_creation_restricted($viewer)): ?>
            <h3>Kartı düzelt ve yeniden gönder</h3>
            <p>Düzeltme gönderildiğinde kart yeniden yayınlanır ve inceleme sırasına alınır.</p>
            <form method="POST" enctype="multipart/form-data" class="community-cards-form">
                <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                <input type="hidden" name="id" value="<?= $cardId ?>">
                <input type="hidden" name="revision" value="<?= (int)($_POST['revision'] ?? $card['revision']) ?>">
                <input type="hidden" name="action" value="resubmit">
                <?php
                $cardEditType = $card['card_type'];
                $cardEditHasPhoto = !empty($card['image_mime']);
                $cardEditInput = ($_POST['action'] ?? '') === 'resubmit' ? $_POST : array_merge($card['details'], ['title' => $card['title']]);
                require __DIR__ . '/community-card-edit-fields.php';
                ?>
                <button type="submit">Düzelt ve yeniden incelemeye gönder</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php endif; ?>
