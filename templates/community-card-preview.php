<?php
if (function_exists('community_cards_enabled') && community_cards_enabled()) {
    $communityPostId = (int)($communityPostId ?? 0);
    $communityStmt = db_connect()->prepare('SELECT card_id FROM community_card_posts WHERE post_id = ?');
    $communityStmt->execute([$communityPostId]);
    $communityCardId = (int)$communityStmt->fetchColumn();
    $communityCard = $communityCardId
        ? community_card_get(db_connect(), $communityCardId, get_current_user_id(), is_admin())
        : null;
    if ($communityCard):
        $communityCardUrl = community_cards_url($communityCard['slug'], $communityCard['title']);
        $communityCardType = community_card_types()[$communityCard['card_type']] ?? $communityCard['card_type']; ?>
        <article class="community-card-preview">
            <?php if (!empty($communityCard['image_mime'])): ?>
                <a class="community-card-preview-media" href="<?= htmlspecialchars($communityCardUrl, ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars($communityCard['title'] . ' kartını görüntüle', ENT_QUOTES, 'UTF-8') ?>">
                    <img class="community-card-preview-image" src="<?= htmlspecialchars(community_card_image_url($communityCardId), ENT_QUOTES, 'UTF-8') ?>" alt="">
                </a>
            <?php endif; ?>
            <div class="community-card-preview-body">
                <span class="community-card-preview-type"><?= htmlspecialchars($communityCardType, ENT_QUOTES, 'UTF-8') ?></span>
                <h3 class="community-card-preview-title"><?= htmlspecialchars($communityCard['title'], ENT_QUOTES, 'UTF-8') ?></h3>
            <?php
            $previewFields = [
                'film' => ['kind', 'year'], 'place' => ['city'],
                'car' => ['brand', 'model', 'year'], 'product' => ['brand', 'model'], 'book' => ['author', 'year'],
                'athlete' => ['sport', 'team'],
            ][$communityCard['card_type']] ?? [];
            $previewValues = [];
            foreach ($previewFields as $field) {
                if (!empty($communityCard['details'][$field])) $previewValues[] = $communityCard['details'][$field];
            }
            if ($previewValues): ?>
                <p class="community-card-preview-details"><?= htmlspecialchars(implode(' · ', $previewValues), ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
                <a class="community-card-preview-details" href="<?= htmlspecialchars(community_card_tag_url($communityCard), ENT_QUOTES, 'UTF-8') ?>">#<?= htmlspecialchars(community_card_tag($communityCard['title'], $communityCardId), ENT_QUOTES, 'UTF-8') ?></a>
                <div class="community-card-preview-rating">
                    <?php if ($communityCard['rating_count']): ?>
                        <?= community_card_rating_icons((float)$communityCard['avg_score'] / 2) ?>
                        <strong><?= htmlspecialchars(number_format((float)$communityCard['avg_score'] / 2, 1, ',', '.'), ENT_QUOTES, 'UTF-8') ?> / 5</strong>
                        <span><?= (int)$communityCard['rating_count'] ?> değerlendirme</span>
                    <?php else: ?>
                        <span>Henüz puan yok</span>
                    <?php endif; ?>
                </div>
                <a class="community-card-preview-link" href="<?= htmlspecialchars($communityCardUrl, ENT_QUOTES, 'UTF-8') ?>">Kartı görüntüle <span aria-hidden="true">→</span></a>
            </div>
        </article>
    <?php endif;
    unset($communityCard, $communityCardId, $communityCardUrl, $communityCardType, $communityStmt, $communityPostId, $previewFields, $previewValues, $field);
}
