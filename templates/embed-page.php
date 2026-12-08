<?php
$article = $related['article'];
$poll = $related['poll'];
$test = $related['test'];
$title = $article['title'] ?? ($poll['title'] ?? ($test['title'] ?? ''));
$raw_content = (string)$post['content'];
$content = trim($raw_content);
$content_mentions = content_mention_resolution($type === 'group' ? 'group_post' : 'post', $post['id'], $raw_content);
?>
<!doctype html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <base target="_blank">
    <title>Mevzuat Raporu gönderisi</title>
    <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/embed.css?v=<?= filemtime(__DIR__ . '/../assets/css/embed.css') ?>">
</head>
<body class="embed-view">
    <article class="embed-card">
        <header class="embed-header">
            <a href="<?= htmlspecialchars(full_url(profile_url($post['username'])), ENT_QUOTES, 'UTF-8') ?>" rel="noopener noreferrer">@<?= htmlspecialchars($post['username'], ENT_QUOTES, 'UTF-8') ?></a>
            <?php if ($type === 'group'): ?>
                <span>· <?= htmlspecialchars($post['group_name'], ENT_QUOTES, 'UTF-8') ?></span>
            <?php endif; ?>
            <time><?= htmlspecialchars(format_time($post['created_at']), ENT_QUOTES, 'UTF-8') ?></time>
        </header>
        <?php if ($title !== ''): ?>
            <h1 class="embed-title"><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></h1>
        <?php endif; ?>
        <?php if (!empty($article['subtitle'])): ?>
            <p><?= htmlspecialchars($article['subtitle'], ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <?php if ($content !== '' && $content !== trim((string)$title)): ?>
            <div class="embed-content"><?= render_rich_text($content_mentions === null ? $content : $raw_content, $content_mentions) ?></div>
        <?php endif; ?>
        <?php if ($poll && !empty($poll['options'])): ?>
            <ul class="embed-options">
                <?php foreach ($poll['options'] as $option): ?>
                    <li><?= htmlspecialchars($option['text'], ENT_QUOTES, 'UTF-8') ?></li>
                <?php endforeach; ?>
            </ul>
        <?php elseif ($test && !empty($test['questions'])): ?>
            <ol class="embed-test-questions">
                <?php foreach ($test['questions'] as $question): ?>
                    <li>
                        <div><?= htmlspecialchars($question['question_text'], ENT_QUOTES, 'UTF-8') ?></div>
                        <?php if (!empty($question['options'])): ?>
                            <ul class="embed-test-options">
                                <?php foreach ($question['options'] as $option): ?>
                                    <li><?= htmlspecialchars($option['label'], ENT_QUOTES, 'UTF-8') ?></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
            <p class="embed-test-note">Bu önizlemede yanıtlar kaydedilmez. Tahlili yanıtlamak için gönderiyi Mevzuat Raporu'nda açın.</p>
        <?php endif; ?>
        <?php if (!empty($post['image_id'])): ?>
            <img class="embed-image" src="<?= BASE_PATH ?>/photo_img.php?id=<?= (int)$post['image_id'] ?>" alt="Gönderi görseli" loading="lazy">
        <?php endif; ?>
        <footer><a href="<?= htmlspecialchars($permalink, ENT_QUOTES, 'UTF-8') ?>" rel="noopener noreferrer">Gönderiyi Mevzuat Raporu'nda görüntüle →</a></footer>
    </article>
</body>
</html>
