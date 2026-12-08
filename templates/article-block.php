<?php
/**
 * Short Günlük card for the feed. Full text lives on /gunluk/{slug}/{id}.
 * Expects $article (articles row). Does not hydrate images; the post cover is separate.
 */
if (empty($article) || !is_array($article)) {
    return;
}
$article_href = function_exists('article_url')
    ? article_url($article)
    : BASE_PATH . '/gunluk/' . rawurlencode($article['slug'] ?? ('gunluk-' . (int)$article['id'])) . '/' . (int)$article['id'];
$article_title = trim((string)($article['title'] ?? 'Günlük'));
$article_sub = trim((string)($article['subtitle'] ?? ''));
?>
<div class="post-article">
    <div class="block-header">
        <strong>Günlük</strong>
    </div>
    <h3 class="article-card-title">
        <a href="<?= htmlspecialchars($article_href, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($article_title, ENT_QUOTES, 'UTF-8') ?></a>
    </h3>
    <?php if ($article_sub !== ''): ?>
        <p class="article-card-subtitle"><?= htmlspecialchars($article_sub, ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>
    <p class="article-card-more">
        <a href="<?= htmlspecialchars($article_href, ENT_QUOTES, 'UTF-8') ?>">Günlüğü oku →</a>
    </p>
</div>
