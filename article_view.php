<?php
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    http_response_code(404);
    echo '<div class="main-container"><main class="content-area">Günlük bulunamadı.</main></div>';
    require_once __DIR__ . '/includes/footer.php';
    exit;
}

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/content_visibility.php';
header('Cache-Control: private, no-store');

$article = function_exists('get_article') ? get_article($id) : null;
if (!$article || !can_view_article_content($article)) {
    http_response_code(404);
    echo '<div class="main-container"><main class="content-area">Günlük bulunamadı.</main></div>';
    require_once __DIR__ . '/includes/footer.php';
    exit;
}

$wanted_slug = isset($_GET['slug']) ? (string)$_GET['slug'] : '';
if ($wanted_slug !== '' && !hash_equals((string)$article['slug'], $wanted_slug)) {
    header('Location: ' . article_url($article), true, 301);
    exit;
}

$META_TITLE = ($article['title'] ?: 'Günlük') . ' — ' . SITE_NAME;
$meta_source = trim((string)($article['subtitle'] ?: $article['title']));
$META_DESCRIPTION = mb_substr($meta_source, 0, 160, 'UTF-8');
if (!empty($article['images'][0]['id'])) {
    $META_IMAGE_ID = (int)$article['images'][0]['id'];
    $META_IMAGE_ALT = $META_TITLE;
}
$CANONICAL_URL = full_url(article_url($article));

require_once __DIR__ . '/includes/header.php';

$viewer_id = get_current_user_id();
$is_owner = $viewer_id && (int)$viewer_id === (int)$article['user_id'];
$author = get_user((int)$article['user_id']);
$author_name = $author['username'] ?? 'kullanıcı';

$linked_post = null;
$comment_url = '';
if (!empty($article['post_id'])) {
    $linked_post = get_post((int)$article['post_id'], $viewer_id);
    if (!$linked_post) {
        http_response_code(404);
        echo '<div class="main-container"><main class="content-area">Günlük bulunamadı.</main></div>';
        require_once __DIR__ . '/includes/footer.php';
        exit;
    }
    if (isset($linked_post['approved']) && !(int)$linked_post['approved'] && !$is_owner && !(function_exists('is_admin') && is_admin())) {
        http_response_code(404);
        echo '<div class="main-container"><main class="content-area">Günlük bulunamadı.</main></div>';
        require_once __DIR__ . '/includes/footer.php';
        exit;
    }
    $comment_url = function_exists('get_post_url')
        ? get_post_url((int)$linked_post['id'], $linked_post['username'] ?? $author_name)
        : BASE_PATH . '/post/' . (int)$linked_post['id'];
} elseif (!empty($article['group_post_id'])) {
    $gp = $pdo->prepare('SELECT gp.id, gt.slug FROM group_posts gp JOIN groups_table gt ON gt.id = gp.group_id WHERE gp.id = ? LIMIT 1');
    $gp->execute([(int)$article['group_post_id']]);
    $grow = $gp->fetch(PDO::FETCH_ASSOC);
    if ($grow && function_exists('group_post_url')) {
        $comment_url = group_post_url($grow['slug'], (int)$grow['id']);
    }
}

if (!$is_owner && !(function_exists('is_admin') && is_admin())) {
    try {
        $pdo->prepare('UPDATE articles SET view_count = view_count + 1 WHERE id = ?')
            ->execute([(int)$article['id']]);
        $article['view_count'] = (int)($article['view_count'] ?? 0) + 1;
    } catch (Throwable $e) {
        error_log('article_view: failed to increment view count: ' . $e->getMessage());
    }
}

$seo_url = article_url($article);
?>
<div class="main-container">
    <main id="content" class="content-area narrow" role="main">
        <?php if (!empty($_SESSION['flash'])): ?>
            <div class="alert alert-success"><?= htmlspecialchars($_SESSION['flash']) ?></div>
            <?php unset($_SESSION['flash']); ?>
        <?php endif; ?>
        <article class="article-page card-box padded">
            <p class="muted small">Günlük</p>
            <h1 class="article-page-title"><?= htmlspecialchars($article['title'], ENT_QUOTES, 'UTF-8') ?></h1>
            <?php if (!empty($article['subtitle'])): ?>
                <p class="article-page-subtitle"><?= htmlspecialchars($article['subtitle'], ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
            <p class="article-page-meta">
                <a href="<?= htmlspecialchars(profile_url($author_name), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($author_name, ENT_QUOTES, 'UTF-8') ?></a>
                · <?= htmlspecialchars(format_time($article['created_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                <?php if ($is_owner || (function_exists('is_admin') && is_admin())): ?>
                    · <?= number_format((int)($article['view_count'] ?? 0)) ?> görüntülenme
                <?php endif; ?>
                <?php if ($is_owner || (function_exists('is_admin') && is_admin())): ?>
                    · <a href="<?= BASE_PATH ?>/gunluk/duzenle/<?= (int)$article['id'] ?>">Düzenle</a>
                <?php endif; ?>
            </p>

            <?php $cover_image = !empty($article['images']) ? $article['images'][0] : null; ?>
            <?php if ($cover_image): ?>
                <div class="article-page-images">
                    <figure>
                        <img src="<?= BASE_PATH ?>/photo_img.php?id=<?= (int)$cover_image['id'] ?>" alt="" loading="lazy">
                    </figure>
                </div>
            <?php endif; ?>

            <div class="article-page-body">
                <?= render_rich_text($article['body'] ?? '') ?>
            </div>

            <?php if ($comment_url !== ''): ?>
                <p class="article-page-comments">
                    <a href="<?= htmlspecialchars($comment_url, ENT_QUOTES, 'UTF-8') ?>">Yorumlar ve beğeniler →</a>
                </p>
            <?php endif; ?>
            <p class="muted small">Bağlantı: <a href="<?= htmlspecialchars($seo_url, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($seo_url, ENT_QUOTES, 'UTF-8') ?></a></p>
        </article>
    </main>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
