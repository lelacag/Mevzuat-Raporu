<?php
$gridEscape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$gridType = community_card_types()[$gridCard['card_type']] ?? $gridCard['card_type'];
?>
<article class="community-card-search-item">
    <a class="community-card-search-link" href="<?= $gridEscape(community_cards_url($gridCard['slug'], $gridCard['title'])) ?>">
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
        </span>
    </a>
    <?php if (isset($gridCard['tag'])): ?>
        <a class="community-card-search-tag" href="<?= $gridEscape(community_card_tag_url($gridCard)) ?>">#<?= $gridEscape($gridCard['tag']) ?></a>
    <?php endif; ?>
</article>
<?php unset($gridEscape, $gridType); ?>
