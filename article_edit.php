<?php
/**
 * Günlük editor — no JavaScript.
 * GET  /gunluk/olustur              create
 * GET  /gunluk/duzenle/{id}         edit
 * POST insert_type                  append # / link / ekstra / kod / heading, PRG
 * POST preview                      render body, do not save
 * POST upload_embed                 upload one image and append [img] tag to body, PRG
 * POST remove_image                 drop an attached image from the draft, PRG
 * POST save_article_draft           save a private, resumable draft
 * POST delete_article_draft         confirm deletion; confirmed deletion removes only the draft
 * POST publish / update_article     store images, create or update the linked post
 */
require_once __DIR__ . '/includes/header.php';

$user_id = get_current_user_id();
if (!$user_id) {
    header('Location: ' . BASE_PATH . '/giris');
    exit;
}
header('Cache-Control: private, no-store');

$errors = [];
$preview_html = '';
$confirm_draft_delete = false;
$pdo = db_connect();
if (function_exists('ensure_articles_table')) {
    ensure_articles_table();
}

$drafts_available = ensure_article_drafts_table();
$draft_id = (int)($_GET['draft'] ?? 0);
$saved_draft = null;
if ($draft_id > 0) {
    if (!$drafts_available) {
        http_response_code(503);
        exit('Taslaklar şu anda kullanılamıyor.');
    }
    $stmt = $pdo->prepare('SELECT * FROM article_drafts WHERE id = ? AND user_id = ? LIMIT 1');
    $stmt->execute([$draft_id, $user_id]);
    $saved_draft = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$saved_draft || !empty($_GET['edit'])) {
        http_response_code(404);
        exit('Taslak bulunamadı.');
    }
}

$draft_group_id = $saved_draft ? (int)($saved_draft['group_id'] ?? 0) : 0;
$slug = $saved_draft
    ? ($draft_group_id ? null : ($saved_draft['group_slug'] ?? null))
    : ($_POST['group_slug'] ?? ($_GET['slug'] ?? null));
$group = null;
$is_member = false;
$draft_group_missing = false;
if ($slug || $draft_group_id) {
    $stmt = $pdo->prepare($draft_group_id
        ? 'SELECT * FROM groups_table WHERE id = ? LIMIT 1'
        : 'SELECT * FROM groups_table WHERE slug = ? LIMIT 1');
    $stmt->execute([$draft_group_id ?: $slug]);
    $group = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$group) {
        if ($saved_draft) {
            $draft_group_missing = true;
        } else {
            header('Location: ' . BASE_PATH . '/topluluklar');
            exit;
        }
    } else {
        $gm = $pdo->prepare('SELECT role FROM group_members WHERE group_id = ? AND user_id = ? LIMIT 1');
        $gm->execute([(int)$group['id'], $user_id]);
        $is_member = (bool)$gm->fetch();
    }
}

$edit_id = $draft_id ? 0 : (int)($_GET['edit'] ?? $_POST['article_id'] ?? 0);
$article = null;
if ($edit_id > 0) {
    $article = get_article($edit_id);
    if (!$article) {
        $errors[] = 'Günlük bulunamadı.';
        $edit_id = 0;
    } elseif ((int)$article['user_id'] !== (int)$user_id && !is_admin()) {
        $errors[] = 'Bu günlüğü düzenleme yetkiniz yok.';
        $article = null;
        $edit_id = 0;
    }
}

$rookie_restricted = is_user_creation_restricted($user_id);
$draft_key = $draft_id ? 'd' . $draft_id : 'a' . ($edit_id ?: 0) . 'g' . (int)($group['id'] ?? 0);
if (!isset($_SESSION['article_drafts']) || !is_array($_SESSION['article_drafts'])) {
    $_SESSION['article_drafts'] = [];
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['new']) && !$draft_id && !$edit_id) {
    unset($_SESSION['article_drafts'][$draft_key]);
}

$back_url = $edit_id
    ? BASE_PATH . '/gunluk/duzenle/' . $edit_id
    : BASE_PATH . '/gunluk/olustur' . ($draft_id ? '?draft=' . $draft_id : ($group ? '?slug=' . rawurlencode($group['slug']) : ''));

$title = '';
$subtitle = '';
$body = '';
$keep_ids = [];
if (!empty($_SESSION['article_drafts'][$draft_key]) && is_array($_SESSION['article_drafts'][$draft_key])) {
    $draft = $_SESSION['article_drafts'][$draft_key];
    $title = (string)($draft['title'] ?? '');
    $subtitle = (string)($draft['subtitle'] ?? '');
    $body = (string)($draft['body'] ?? '');
    $keep_ids = array_map('intval', (array)($draft['keep'] ?? []));
} elseif ($saved_draft) {
    $title = (string)$saved_draft['title'];
    $subtitle = (string)$saved_draft['subtitle'];
    $body = (string)$saved_draft['body'];
    $image_ids = json_decode((string)$saved_draft['image_ids'], true);
    if (!is_array($image_ids)) {
        error_log('Invalid image list for article draft ' . $draft_id);
        http_response_code(500);
        exit('Taslak görselleri yüklenemedi.');
    }
    $keep_ids = array_map('intval', $image_ids);
} elseif ($article) {
    $title = (string)$article['title'];
    $subtitle = (string)($article['subtitle'] ?? '');
    $body = (string)$article['body'];
    $keep_ids = array_map('intval', array_column($article['images'] ?? [], 'id'));
}

$save_draft = static function () use ($draft_key, &$title, &$subtitle, &$body, &$keep_ids): void {
    $_SESSION['article_drafts'][$draft_key] = [
        'title' => $title,
        'subtitle' => $subtitle,
        'body' => $body,
        'keep' => array_values($keep_ids),
    ];
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    if ($saved_draft && (isset($_POST['delete_article_draft']) || isset($_POST['confirm_delete_article_draft']) || isset($_POST['cancel_delete_article_draft']))) {
        if (isset($_POST['cancel_delete_article_draft'])) {
            header('Location: ' . $back_url);
            exit;
        }
        $confirm_draft_delete = true;
        if (isset($_POST['confirm_delete_article_draft'])) {
            try {
                $stmt = $pdo->prepare('DELETE FROM article_drafts WHERE id = ? AND user_id = ?');
                $stmt->execute([$draft_id, $user_id]);
                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException('Draft no longer exists');
                }
            } catch (Throwable $e) {
                error_log('Deleting article draft: ' . $e->getMessage());
                $errors[] = 'Taslak silinemedi. Lütfen tekrar deneyin.';
            }
            if (!$errors) {
                unset($_SESSION['article_drafts'][$draft_key]);
                $_SESSION['flash'] = 'Taslak silindi.';
                header('Location: ' . BASE_PATH . '/gunluk/olustur' . ($group ? '?slug=' . rawurlencode($group['slug']) : ''));
                exit;
            }
        } else {
            $title = trim((string)($_POST['title'] ?? $title));
            $subtitle = trim((string)($_POST['subtitle'] ?? $subtitle));
            $body = (string)($_POST['body'] ?? $body);
            $save_draft();
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$confirm_draft_delete) {
    if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $errors[] = 'Gönderi çok büyük. Görselleri küçültüp tekrar deneyin.';
    }

    $title = trim((string)($_POST['title'] ?? $title));
    $subtitle = trim((string)($_POST['subtitle'] ?? $subtitle));
    $body = (string)($_POST['body'] ?? $body);
    if (isset($_POST['keep_image']) && is_array($_POST['keep_image'])) {
        $keep_ids = array_values(array_unique(array_filter(array_map('intval', $_POST['keep_image']))));
    }

    if ($rookie_restricted && !$article) {
        $errors[] = 'Yeni hesaplar (rookie) günlük yazamaz. <a href="' . BASE_PATH . '/premium.php">Premium</a> olarak erişim kazanabilirsiniz.';
    }

    $owned_keep = [];
    if (empty($errors) && !empty($keep_ids)) {
        $ph = implode(',', array_fill(0, count($keep_ids), '?'));
        $own = $pdo->prepare("SELECT id FROM user_images WHERE id IN ($ph) AND user_id = ? AND deleted_at IS NULL");
        $own->execute(array_merge($keep_ids, [$user_id]));
        $owned_keep = array_map('intval', $own->fetchAll(PDO::FETCH_COLUMN));
        $keep_ids = array_values(array_intersect($keep_ids, $owned_keep));
    }

    if (empty($errors) && !empty($_POST['insert_type'])) {
        $body = article_append_marker($body, (string)$_POST['insert_type'], $_POST);
        $save_draft();
        header('Location: ' . $back_url);
        exit;
    }

    if (empty($errors) && isset($_POST['remove_image'])) {
        $drop = (int)$_POST['remove_image'];
        $keep_ids = array_values(array_filter($keep_ids, static function ($id) use ($drop) {
            return (int)$id !== $drop;
        }));
        $save_draft();
        header('Location: ' . $back_url);
        exit;
    }

    if (empty($errors) && isset($_POST['upload_embed'])) {
        $embed_error = (int)($_FILES['embed_image']['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($embed_error === UPLOAD_ERR_NO_FILE) {
            $errors[] = 'Önce bir görsel seçin.';
        } else {
            $stored = article_store_uploaded_images($user_id, $_FILES['embed_image'] ?? [], $keep_ids);
            if (!empty($stored['error'])) {
                $errors[] = $stored['message'] ?? 'Görsel kaydedilemedi.';
            } else {
                $before_count = count($keep_ids);
                $new_ids = array_values(array_unique(array_map('intval', $stored['ids'] ?? [])));
                $added = array_values(array_diff($new_ids, $keep_ids));
                $keep_ids = $new_ids;
                $cover_id = (int)($new_ids[0] ?? 0);
                if ($cover_id > 0) {
                    $body = article_strip_cover_image_from_body($body, $cover_id);
                }
                if (!empty($added) && $before_count > 0) {
                    $added_id = (int)$added[0];
                    $img_url = BASE_PATH . '/photo_img.php?id=' . $added_id;
                    $body = rtrim($body) . "\n[img]" . $img_url . "[/img]\n";
                }
                $save_draft();
                header('Location: ' . $back_url);
                exit;
            }
        }
    }

    if (empty($errors) && isset($_POST['preview'])) {
        if (trim($body) === '' && $title === '') {
            $errors[] = 'Önizlemek için başlık veya metin gerekli.';
        } else {
            $preview_html = '<h1>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>';
            if ($subtitle !== '') {
                $preview_html .= '<p class="article-subtitle">' . htmlspecialchars($subtitle, ENT_QUOTES, 'UTF-8') . '</p>';
            }
            $preview_html .= render_rich_text($body);
        }
        $save_draft();
    }

    if (empty($errors) && isset($_POST['save_article_draft']) && !$article) {
        if (!$drafts_available) {
            $errors[] = 'Taslaklar şu anda kaydedilemiyor. Lütfen tekrar deneyin.';
        } elseif ((int)($_FILES['embed_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $errors[] = 'Seçili görseli önce "Görseli Metne Ekle" ile ekleyin.';
        } elseif (mb_strlen($title, 'UTF-8') > ARTICLE_TITLE_MAX || mb_strlen($subtitle, 'UTF-8') > ARTICLE_SUBTITLE_MAX || mb_strlen($body, 'UTF-8') > ARTICLE_BODY_MAX) {
            $errors[] = 'Taslak alanları izin verilen uzunluğu aşıyor.';
        } else {
            try {
                $image_json = json_encode(array_values($keep_ids), JSON_THROW_ON_ERROR);
                if ($draft_id) {
                    $stmt = $pdo->prepare('UPDATE article_drafts SET title = ?, subtitle = ?, body = ?, image_ids = ?, updated_at = NOW() WHERE id = ? AND user_id = ?');
                    $stmt->execute([$title, $subtitle, $body, $image_json, $draft_id, $user_id]);
                    if ($stmt->rowCount() === 0) {
                        $check = $pdo->prepare('SELECT id FROM article_drafts WHERE id = ? AND user_id = ?');
                        $check->execute([$draft_id, $user_id]);
                        if (!$check->fetch()) {
                            throw new RuntimeException('Draft no longer exists');
                        }
                    }
                } else {
                    $stmt = $pdo->prepare('INSERT INTO article_drafts (user_id, group_id, title, subtitle, body, image_ids) VALUES (?, ?, ?, ?, ?, ?)');
                    $stmt->execute([$user_id, $group['id'] ?? null, $title, $subtitle, $body, $image_json]);
                    $draft_id = (int)$pdo->lastInsertId();
                }
                unset($_SESSION['article_drafts'][$draft_key]);
                $_SESSION['flash'] = 'Taslak kaydedildi.';
                header('Location: ' . BASE_PATH . '/gunluk/olustur?draft=' . $draft_id);
                exit;
            } catch (Throwable $e) {
                error_log('Saving article draft: ' . $e->getMessage());
                $errors[] = 'Taslak kaydedilemedi. Lütfen tekrar deneyin.';
            }
        }
        $save_draft();
    }

    $publishing = isset($_POST['publish']) || isset($_POST['update_article']);
    if (empty($errors) && $publishing) {
        $fields = article_normalize_fields($title, $subtitle, $body, 'gunluk');
        if (!empty($fields['errors'])) {
            $errors = array_merge($errors, $fields['errors']);
        }
    }

    if (empty($errors) && $publishing && $draft_group_missing) {
        $errors[] = 'Topluluğu bulunamayan taslak paylaşılamaz.';
    }

    if (empty($errors) && $publishing && $group && !$article) {
        if (!$is_member && !is_admin()) {
            $errors[] = 'Bu gruba günlük göndermek için üye olmalısınız.';
        }
    }

    if (empty($errors) && $publishing) {
        $embed_error = (int)($_FILES['embed_image']['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($embed_error !== UPLOAD_ERR_NO_FILE) {
            $errors[] = 'Seçili görseli önce "Görseli Metne Ekle" ile ekleyin.';
        }
    }

    if (empty($errors) && $publishing) {
        $excerpt_body = $fields['body'];
        if ($article) {
            $edit_cover = (int)$article['user_id'] === (int)$user_id
                ? ($keep_ids[0] ?? null) : ($article['cover_image_id'] ?? null);
            $excerpt_body = article_strip_cover_image_from_body($excerpt_body, $edit_cover === null ? null : (int)$edit_cover);
        }
        $excerpt = article_excerpt($fields['title'], $excerpt_body);
        if (function_exists('censor_bad_words')) {
            $excerpt = censor_bad_words($excerpt)['clean'] ?? $excerpt;
        }
        $mention_confirmation = mention_resolution_enabled()
            ? ['text' => $excerpt, 'mentions' => confirm_mention_request($excerpt, 'article_excerpt')]
            : null;

        $stored = article_store_uploaded_images($user_id, [], $keep_ids);
        if (!empty($stored['error'])) {
            $errors[] = $stored['message'] ?? 'Görseller kaydedilemedi.';
        } else {
            $image_ids = array_values(array_unique(array_map('intval', $stored['ids'] ?? [])));
            $cover = $image_ids[0] ?? null;
            if ($article) {
                $previous = array_map('intval', array_column($article['images'] ?? [], 'id'));
                $image_arg = ((int)$article['user_id'] === (int)$user_id) ? $image_ids : null;
                $res = update_article($user_id, (int)$article['id'], $fields['title'], (string)($fields['subtitle'] ?? ''), $fields['body'], $image_arg, $mention_confirmation);
                if (!empty($res['error'])) {
                    $errors[] = $res['message'] ?? 'Günlük güncellenemedi.';
                } else {
                    $removed = array_diff($previous, $image_ids);
                    if (!empty($removed)) {
                        $del = $pdo->prepare('UPDATE user_images SET deleted_at = NOW() WHERE id = ? AND user_id = ?');
                        foreach ($removed as $rid) {
                            $del->execute([(int)$rid, $user_id]);
                        }
                    }
                    unset($_SESSION['article_drafts'][$draft_key]);
                    $_SESSION['flash'] = 'Günlük güncellendi.';
                    header('Location: ' . BASE_PATH . '/gunluk/' . rawurlencode($res['slug']) . '/' . (int)$res['id']);
                    exit;
                }
            } else {
                $post_id = null;
                $group_post_id = null;
                if ($group) {
                    try {
                        if ($mention_confirmation !== null) $pdo->beginTransaction();
                        $ins = $pdo->prepare('INSERT INTO group_posts (group_id, user_id, content, image_id, scheduled_at) VALUES (?, ?, ?, ?, NULL)');
                        $ins->execute([(int)$group['id'], $user_id, $excerpt, $cover]);
                        $group_post_id = (int)$pdo->lastInsertId();
                        if ($mention_confirmation !== null) {
                            save_mention_resolution($pdo, 'group_post', $group_post_id, $excerpt, $mention_confirmation['mentions']);
                            $pdo->commit();
                        }
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        error_log('article group post: ' . $e->getMessage());
                        $group_post_id = null;
                        $errors[] = 'Günlük paylaşılamadı. Lütfen tekrar deneyin.';
                    }
                } else {
                    $created = create_post($user_id, $excerpt, null, null, $mention_confirmation);
                    if (!is_array($created) || isset($created['error'])) {
                        $code = is_array($created) ? ($created['error'] ?? '') : '';
                        if ($code === 'suspended') {
                            $errors[] = 'Hesabınız askıya alındığı için paylaşım yapılamıyor.';
                        } elseif ($code === 'limit_exceeded') {
                            $errors[] = $created['message'] ?? 'Gönderi çok uzun.';
                        } else {
                            $errors[] = 'Günlük paylaşılamadı. Lütfen tekrar deneyin.';
                        }
                    } else {
                        $post_id = (int)$created['id'];
                        if ($cover) {
                            $pdo->prepare('UPDATE posts SET image_id = ? WHERE id = ?')->execute([$cover, $post_id]);
                        }
                    }
                }

                if (empty($errors) && ($post_id || $group_post_id)) {
                    $res = create_article(
                        $user_id,
                        $fields['title'],
                        (string)($fields['subtitle'] ?? ''),
                        $fields['body'],
                        $post_id,
                        $group_post_id,
                        $image_ids,
                        'gunluk'
                    );
                    if (!empty($res['error'])) {
                        $errors[] = $res['message'] ?? 'Günlük kaydedilemedi.';
                        if ($post_id) {
                            $pdo->prepare('UPDATE posts SET deleted_at = NOW() WHERE id = ? AND user_id = ?')->execute([$post_id, $user_id]);
                        }
                        if ($group_post_id) {
                            try {
                                $pdo->prepare('UPDATE group_posts SET deleted_at = NOW() WHERE id = ? AND user_id = ?')->execute([$group_post_id, $user_id]);
                            } catch (Throwable $e) {
                                $pdo->prepare('DELETE FROM group_posts WHERE id = ? AND user_id = ?')->execute([$group_post_id, $user_id]);
                            }
                        }
                    } else {
                        if ($cover && $post_id) {
                            $pdo->prepare('UPDATE user_images SET post_id = ? WHERE id = ? AND user_id = ?')
                                ->execute([$post_id, (int)$cover, $user_id]);
                        }
                        if ($cover && $group_post_id) {
                            $pdo->prepare('UPDATE user_images SET group_post_id = ? WHERE id = ? AND user_id = ?')
                                ->execute([$group_post_id, (int)$cover, $user_id]);
                        }
                        if ($group_post_id) {
                            enqueue_group_post_emails($group_post_id);
                            if ($mention_confirmation !== null) {
                                try {
                                    notify_confirmed_mentions($mention_confirmation['mentions'], $user_id, 'group',
                                        group_post_url((string)$group['slug'], $group_post_id),
                                        (int)$group['id'], !empty($group['is_private']));
                                } catch (Throwable $e) {
                                    error_log('article mention notification: ' . $e->getMessage());
                                    $_SESSION['flash_error'] = 'Bahsetme bildirimi gönderilemedi.';
                                }
                            }
                        }
                        $draft_cleanup_failed = false;
                        if ($draft_id) {
                            try {
                                $pdo->prepare('DELETE FROM article_drafts WHERE id = ? AND user_id = ?')->execute([$draft_id, $user_id]);
                            } catch (Throwable $e) {
                                error_log('Removing published article draft: ' . $e->getMessage());
                                $draft_cleanup_failed = true;
                            }
                        }
                        unset($_SESSION['article_drafts'][$draft_key]);
                        $_SESSION['flash'] = $draft_cleanup_failed
                            ? 'Günlük paylaşıldı, ancak taslak silinemedi. Tekrar paylaşmadan önce kontrol edin.'
                            : 'Günlük paylaşıldı.';
                        header('Location: ' . BASE_PATH . '/gunluk/' . rawurlencode($res['slug']) . '/' . (int)$res['id']);
                        exit;
                    }
                }
            }
        }
        $save_draft();
    }
}

$drafts = [];
if ($drafts_available) {
    $stmt = $pdo->prepare('SELECT id, title, updated_at FROM article_drafts WHERE user_id = ? ORDER BY updated_at DESC, id DESC');
    $stmt->execute([$user_id]);
    $drafts = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$kept_images = [];
if (!empty($keep_ids)) {
    $ph = implode(',', array_fill(0, count($keep_ids), '?'));
    $imgStmt = $pdo->prepare("SELECT id, filename, publish_date FROM user_images WHERE id IN ($ph) AND user_id = ? AND deleted_at IS NULL");
    $imgStmt->execute(array_merge($keep_ids, [$user_id]));
    $by_id = [];
    foreach ($imgStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $by_id[(int)$row['id']] = $row;
    }
    foreach ($keep_ids as $kid) {
        if (isset($by_id[$kid])) $kept_images[] = $by_id[$kid];
    }
}

$page_heading = $article ? 'Günlüğü Düzenle' : ($saved_draft ? 'Taslağı Düzenle' : 'Yeni Günlük');
$body_len = mb_strlen($body, 'UTF-8');
$composer_sprite_path = __DIR__ . '/assets/icons/composer.svg';
$composer_sprite = BASE_PATH . '/assets/icons/composer.svg?v=' . (file_exists($composer_sprite_path) ? filemtime($composer_sprite_path) : 0);
?>
<div class="main-container single-column article-editor-layout">
    <aside class="article-draft-sidebar" aria-label="Günlük taslakları">
        <h2>Taslaklarım</h2>
        <a class="btn-post article-draft-new" href="<?= BASE_PATH ?>/gunluk/olustur?new=1<?= $group ? '&amp;slug=' . rawurlencode($group['slug']) : '' ?>"><svg class="article-draft-new-icon" aria-hidden="true" focusable="false"><use href="<?= htmlspecialchars($composer_sprite, ENT_QUOTES, 'UTF-8') ?>#journal"></use></svg>Yeni günlük</a>
        <?php if (!$drafts_available): ?>
            <p class="muted small">Taslaklar şu anda yüklenemiyor.</p>
        <?php elseif (!$drafts): ?>
            <p class="muted small">Henüz kaydedilmiş taslağınız yok.</p>
        <?php else: ?>
            <ul class="article-draft-list">
                <?php foreach ($drafts as $item): ?>
                    <li><a href="<?= BASE_PATH ?>/gunluk/olustur?draft=<?= (int)$item['id'] ?>"<?= (int)$item['id'] === $draft_id ? ' aria-current="page"' : '' ?>>
                        <strong><?= htmlspecialchars($item['title'] !== '' ? $item['title'] : 'Başlıksız günlük', ENT_QUOTES, 'UTF-8') ?></strong>
                        <span><?= htmlspecialchars(format_time($item['updated_at']), ENT_QUOTES, 'UTF-8') ?></span>
                    </a></li>
                <?php endforeach; ?>
            </ul>
            <p class="muted small">Başka bir taslağa geçmeden önce değişikliklerinizi kaydedin.</p>
        <?php endif; ?>
    </aside>
    <main class="content-area">
        <div class="tahlil-form-header">
            <span class="tahlil-form-icon" aria-hidden="true">✎</span>
            <h1 class="tahlil-form-title"><?= htmlspecialchars($page_heading) ?></h1>
        </div>

        <?php if (!empty($_SESSION['flash'])): ?>
            <div class="alert alert-success"><?= htmlspecialchars($_SESSION['flash'], ENT_QUOTES, 'UTF-8') ?></div>
            <?php unset($_SESSION['flash']); ?>
        <?php endif; ?>
        <?php if ($draft_group_missing): ?>
            <div class="alert alert-danger">Bu taslağın topluluğu bulunamadı. Taslağı düzenleyebilirsiniz, ancak paylaşamazsınız.</div>
        <?php endif; ?>
        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger">
                <?php foreach ($errors as $error): ?>
                    <div><?= $error ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($confirm_draft_delete): ?>
            <div class="card-box padded">
                <h2 class="danger-title">Taslağı Sil</h2>
                <p><strong><?= htmlspecialchars($title !== '' ? $title : 'Başlıksız günlük', ENT_QUOTES, 'UTF-8') ?></strong> taslağını silmek istediğinizden emin misiniz? Bu işlem geri alınamaz.</p>
                <p class="muted small">Yüklenen görseller silinmez.</p>
                <form method="POST" action="<?= htmlspecialchars($back_url, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? generate_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <div class="article-form-actions">
                        <button type="submit" name="confirm_delete_article_draft" value="1" class="btn-post article-draft-delete">Evet, Sil</button>
                        <button type="submit" name="cancel_delete_article_draft" value="1" class="btn-post article-draft-cancel">İptal</button>
                    </div>
                </form>
            </div>
        <?php elseif ($rookie_restricted && !$article): ?>
            <div class="card-box padded admin-note-error">
                <strong>Yeni kullanıcılar günlük yazamaz</strong>
                <p class="muted">Hesabınız <strong>rookie</strong> olduğu için bu özellik kapalı. <a href="<?= BASE_PATH ?>/premium.php">Premium</a> olarak erişim kazanabilirsiniz.</p>
            </div>
        <?php else: ?>
            <div class="post-form-container">
                <form method="POST" enctype="multipart/form-data" class="card-box padded" action="<?= htmlspecialchars($back_url, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? generate_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <?php if ($article): ?>
                        <input type="hidden" name="article_id" value="<?= (int)$article['id'] ?>">
                    <?php endif; ?>
                    <?php if ($group && !$article): ?>
                        <input type="hidden" name="group_slug" value="<?= htmlspecialchars($group['slug'], ENT_QUOTES, 'UTF-8') ?>">
                        <p class="muted">Gruba: <?= htmlspecialchars($group['name'], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>

                    <div class="tahlil-step">
                        <p class="tahlil-step-label">Başlık</p>
                        <label for="article-title"><strong>Başlık</strong> <span class="muted small">(isteğe bağlı)</span></label>
                        <input id="article-title" type="text" name="title" maxlength="<?= (int)ARTICLE_TITLE_MAX ?>" value="<?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?>" placeholder="Günün başlığı (opsiyonel)">
                        <label for="article-subtitle"><strong>Alt başlık</strong> <span class="muted small">(isteğe bağlı)</span></label>
                        <input id="article-subtitle" type="text" name="subtitle" maxlength="<?= (int)ARTICLE_SUBTITLE_MAX ?>" value="<?= htmlspecialchars($subtitle, ENT_QUOTES, 'UTF-8') ?>" placeholder="Kısa bir alt satır">
                    </div>

                    <div class="tahlil-step">
                        <p class="tahlil-step-label">Metin</p>
                        <div class="post-toolbar">
                            <div class="toolbar-actions">
                                <button type="submit" name="insert_type" value="link" class="btn-small composer-tool" title="Link" aria-label="Link"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#link"></use></svg></button>
                                <button type="submit" name="insert_type" value="spoiler" class="btn-small composer-tool" title="Ekstra (Spoiler / Referans)" aria-label="Ekstra (Spoiler / Referans)"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#extra"></use></svg></button>
                                <button type="submit" name="insert_type" value="kod" class="btn-small composer-tool" title="Kod" aria-label="Kod"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#code"></use></svg></button>
                                <button type="submit" name="insert_type" value="heading" class="btn-small composer-tool" title="Ara başlık" aria-label="Ara başlık"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#heading"></use></svg></button>
                            </div>
                        </div>
                        <label for="article-body"><strong>Günlük</strong></label>
                        <textarea id="article-body" name="body" rows="16" maxlength="<?= (int)ARTICLE_BODY_MAX ?>" placeholder="Yazmaya başlayın. Araç çubuğundaki düğmeler metnin sonuna işaret ekler."><?= htmlspecialchars($body, ENT_QUOTES, 'UTF-8') ?></textarea>
                        <p class="tahlil-step-hint"><?= (int)$body_len ?> / <?= (int)ARTICLE_BODY_MAX ?> karakter. Akışta yalnızca başlık ve kısa bir özet görünür.</p>
                    </div>

                    <div class="tahlil-step">
                        <p class="tahlil-step-label">Görsel</p>
                        <?php if (!empty($kept_images)): ?>
                            <ul class="article-kept-images">
                                <?php foreach ($kept_images as $img): ?>
                                    <li>
                                        <input type="hidden" name="keep_image[]" value="<?= (int)$img['id'] ?>">
                                        <img src="<?= BASE_PATH ?>/photo_img.php?id=<?= (int)$img['id'] ?>" alt="" width="96" height="96">
                                        <button type="submit" name="remove_image" value="<?= (int)$img['id'] ?>" class="btn-small">Kaldır</button>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                        <p class="tahlil-step-hint">JPEG veya PNG (maks. 8 MB). İlk görsel kapak olarak kullanılır; sonraki görseller metne eklenebilir.</p>
                        <?php if (!$article): ?>
                            <p class="tahlil-step-hint">Yüklenen görseller, günlük taslak olsa bile fotoğraf galerisinde görünebilir.</p>
                        <?php endif; ?>
                        <div class="article-file-row">
                            <label for="embed-image"><strong>Yeni görsel</strong></label>
                            <input id="embed-image" type="file" name="embed_image" accept="image/jpeg,image/png,.jpg,.jpeg,.png">
                        </div>
                        <div class="article-image-actions">
                            <button type="submit" name="upload_embed" value="1" class="btn-small">Görseli Metne Ekle</button>
                        </div>
                    </div>

                    <div class="article-form-actions">
                        <button type="submit" name="preview" value="1" class="btn-outline">Önizleme</button>
                        <?php if ($article): ?>
                            <button type="submit" name="update_article" value="1" class="btn-post">Güncelle</button>
                        <?php else: ?>
                            <button type="submit" name="save_article_draft" value="1" class="btn-outline">Taslak Kaydet</button>
                            <button type="submit" name="publish" value="1" class="btn-post">Paylaş</button>
                        <?php endif; ?>
                        <?php if ($saved_draft): ?>
                            <button type="submit" name="delete_article_draft" value="1" class="btn-post article-draft-delete" formnovalidate>Taslağı Sil</button>
                        <?php endif; ?>
                        <a href="<?= BASE_PATH ?>/anasayfa" class="btn-post article-draft-cancel">İptal</a>
                    </div>
                </form>
            </div>

            <?php if ($preview_html !== ''): ?>
                <div class="preview-box article-preview">
                    <div class="preview-title">Önizleme</div>
                    <div class="preview-html"><?= $preview_html ?></div>
                </div>
            <?php endif; ?>

            <div class="sidebar-help article-editor-help">
                <p class="sidebar-help-title">İpuçları:</p>
                <ul class="sidebar-help-list">
                    <li>Akışta başlık, alt başlık ve kısa bir özet görünür. Tam metin günlük sayfasındadır.</li>
                    <li>Araç çubuğundaki link, ekstra, kod ve ara başlık düğmeleri metnin sonuna işaret ekler.</li>
                    <li>İlk görsel kapak olarak kullanılır; metinde ikinci kez görünmez.</li>
                    <li>Ekstra görselleri el ile <code>[img]...[/img]</code> ekleyerek metne dahil edebilirsiniz.</li>
                </ul>
            </div>
        <?php endif; ?>
    </main>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
