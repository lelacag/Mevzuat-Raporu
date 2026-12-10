<?php
$gridEscape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$gridType = community_card_types()[$gridCard['card_type']] ?? $gridCard['card_type'];
$gridHasCollection = isset($gridCard['collected']);
$gridUrl = $gridCard['url'] ?? community_cards_url($gridCard['slug'], $gridCard['title']);
?>
<article class="community-card-search-item<?= $gridHasCollection ? ($gridCard['collected'] ? ' is-collected' : ' is-missing') : '' ?>">
    <a class="community-card-search-link" href="<?= $gridEscape($gridUrl) ?>"<?php if ($gridHasCollection): ?> aria-label="<?= $gridEscape($gridCard['title'] . ' · ' . ($gridCard['collected'] ? 'Toplandı' : 'Eksik')) ?>"<?php endif; ?>>
        <span class="community-card-search-media">
            <?php if (!empty($gridCard['image_mime'])): ?>
                <img src="<?= $gridEscape(community_card_image_url((int)$gridCard['id'])) ?>" alt="" loading="lazy" decoding="async">
            <?php else: ?>
                <span class="community-card-search-placeholder"><?= $gridEscape($gridType) ?></span>
            <?php endif; ?>
        </span>
        <span class="community-card-search-copy">
            <span class="community-card-search-type"><?= $gridEscape($gridType) ?></span>
            <strong><?= $gridEscape($gridCard['title']) ?></strong>
            <?php if (isset($gridCard['group_name'])): ?><span class="community-card-search-type"><?= $gridEscape($gridCard['group_name']) ?></span><?php endif; ?>
            <?php if (isset($gridCard['collection_status'])): ?><span class="community-card-search-status"><?= $gridEscape($gridCard['collection_status']) ?></span><?php endif; ?>
        </span>
    </a>
    <?php if (isset($gridCard['tag'])): ?>
        <a class="community-card-search-tag" href="<?= $gridEscape(community_card_tag_url($gridCard)) ?>">#<?= $gridEscape($gridCard['tag']) ?></a>
    <?php endif; ?>
</article>
<?php unset($gridEscape, $gridType, $gridHasCollection, $gridUrl); ?>
