<?php
if (empty($event) || !is_array($event)) return;
require_once __DIR__ . '/../modules/event_map.php';
require_once __DIR__ . '/../modules/event_recurrence.php';
$event_date = event_next_occurrence($event['event_date'], $event['recurrence'] ?? null, $event_now ?? null);
$recurrence_labels = ['weekly' => 'Her hafta', 'monthly' => 'Her ay', 'yearly' => 'Her yıl'];
$current_user_id = get_current_user_id();
$event_id = (int)$event['id'];
$event_url = event_view_url($event_id, $event['title']);
$event_stats = $event_card_stats[$event_id] ?? [];
$event_liked = !empty($event_stats['liked']);
$event_like_count = (int)($event_stats['likes'] ?? 0);
$event_comment_count = (int)($event_stats['comments'] ?? 0);
$event_creator = ['username' => $event['creator_username'] ?? '', 'profile_image' => $event['creator_profile_image'] ?? null];
?>
<article id="event-<?= $event_id ?>" class="post-card post-card-legacy event-post-card">
    <header class="post-card-header">
        <div class="post-card-meta">
            <div class="post-card-author-row">
                <?= render_user_avatar($event_creator, 40, 'post-card-avatar', false) ?>
                <a class="post-card-username" href="<?= htmlspecialchars(profile_url($event_creator['username'])) ?>"><?= htmlspecialchars($event_creator['username']) ?></a>
            </div>
        </div>
    </header>
    <?php if (!empty($event['cover_image'])):
        $event_cover = $event['cover_image'][0] === '/' ? $event['cover_image'] : BASE_PATH . '/event_img.php?event=' . $event_id . '&type=header&file=' . rawurlencode($event['cover_image']); ?>
        <div class="event-cover"><a href="<?= htmlspecialchars($event_url) ?>"><img src="<?= htmlspecialchars($event_cover) ?>" alt="<?= htmlspecialchars($event['title']) ?>" loading="lazy"></a></div>
    <?php endif; ?>
    <div class="post-card-content">
        <div class="event-title-row">
            <h2 class="event-title"><a href="<?= htmlspecialchars($event_url) ?>"><?= htmlspecialchars($event['title']) ?></a></h2>
            <?php if (!empty($event_detail)): ?>
                <div class="event-actions">
                    <?php if ($current_user_id): ?>
                        <form method="POST" action="<?= BASE_PATH ?>/api/event_attend.php" class="inline-form">
                            <input type="hidden" name="event_id" value="<?= $event_id ?>">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generate_csrf_token()) ?>">
                            <input type="hidden" name="referer" value="<?= htmlspecialchars($event_url) ?>">
                            <button type="submit" class="event-attendance-button" aria-pressed="<?= !empty($user_attending) ? 'true' : 'false' ?>"><?= !empty($user_attending) ? 'Katılmayacağım' : 'Katılacağım' ?></button>
                        </form>
                        <a class="event-attendance-button btn-attendees" href="<?= htmlspecialchars(event_attendees_url($event_id, $event['title'])) ?>">Katılanlar (<?= (int)($attendees_count ?? 0) ?>)</a>
                    <?php else: ?>
                        <a href="<?= BASE_PATH ?>/giris" class="event-attendance-button">Giriş yap ve katıl</a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <dl class="event-facts">
            <div><dt>Tarih</dt><dd><time datetime="<?= $event_date->format('Y-m-d') ?>"><?= $event_date->format('d.m.Y') ?></time></dd></div>
            <div><dt>Saat</dt><dd><?= $event_date->format('H:i') ?></dd></div>
            <?php if (isset($recurrence_labels[$event['recurrence'] ?? ''])): ?><div><dt>Tekrar</dt><dd><?= $recurrence_labels[$event['recurrence']] ?></dd></div><?php endif; ?>
            <?php if (!empty($event['location'])): ?><div class="event-fact-location"><dt>Yer</dt><dd><?= htmlspecialchars($event['location']) ?></dd></div><?php endif; ?>
            <?php if (!empty($event['max_attendees'])): ?><div><dt>Katılımcı sınırı</dt><dd><?= (int)$event['max_attendees'] ?> kişi</dd></div><?php endif; ?>
        </dl>
        <?php $event_map = !empty($event_detail) ? event_map_urls($event) : null; ?>
        <?php if ($event_map !== null): ?>
            <section class="event-location-map" aria-label="Etkinlik konumu">
                <iframe src="<?= htmlspecialchars($event_map['embed'], ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars($event['title'] . ' konum haritası', ENT_QUOTES, 'UTF-8') ?>" width="560" height="240" loading="lazy" referrerpolicy="no-referrer" sandbox="allow-scripts allow-same-origin allow-popups"></iframe>
                <a href="<?= htmlspecialchars($event_map['link'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer">OpenStreetMap'te aç</a>
            </section>
        <?php endif; ?>
        <div class="event-description">
            <?php foreach (preg_split('/(?:\r?\n[\t ]*){2,}/', trim((string)$event['description'])) as $event_paragraph): ?>
                <p><?= nl2br(linkify_text($event_paragraph)) ?></p>
            <?php endforeach; ?>
        </div>
        <?php if (!empty($event['creator_event_code']) && ((int)$current_user_id === (int)$event['created_by'] || is_admin())): ?><p class="event-capacity">Kod: <code><?= htmlspecialchars($event['creator_event_code']) ?></code></p><?php endif; ?>
    </div>
    <div class="post-card-actions">
        <?php if ($current_user_id): ?>
            <form method="POST" action="<?= BASE_PATH ?>/api/event_like.php" class="action-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generate_csrf_token()) ?>">
                <input type="hidden" name="event_id" value="<?= $event_id ?>">
                <input type="hidden" name="return_to" value="<?= !empty($event_detail) ? 'detail' : 'list' ?>">
                <button type="submit" class="post-action like-btn<?= $event_liked ? ' liked' : '' ?>" title="<?= $event_liked ? 'Beğeniyi kaldır' : 'Beğen' ?>: <?= $event_like_count ?>" aria-label="<?= $event_liked ? 'Beğeniyi kaldır' : 'Beğen' ?>: <?= $event_like_count ?>" aria-pressed="<?= $event_liked ? 'true' : 'false' ?>"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#heart"></use></svg><span class="post-action-count"><?= $event_like_count ?></span></button>
            </form>
        <?php else: ?>
            <a class="post-action" href="<?= BASE_PATH ?>/giris" title="Beğen: <?= $event_like_count ?>" aria-label="Beğen: <?= $event_like_count ?>"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#heart"></use></svg><span class="post-action-count"><?= $event_like_count ?></span></a>
        <?php endif; ?>
        <a class="post-action" href="<?= htmlspecialchars($event_url) ?>#comments" title="Yorum: <?= $event_comment_count ?>" aria-label="Yorum: <?= $event_comment_count ?>"><svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg#comment"></use></svg><span class="post-action-count"><?= $event_comment_count ?></span></a>
        <?php $reshare_type = 'event'; $reshare_id = $event_id; require __DIR__ . '/reshare-source-actions.php'; ?>
        <?php $share = ['path' => $event_url, 'notice' => 'Etkinlikleri yalnızca premium üyeler ve yöneticiler görebilir.']; require __DIR__ . '/share-menu.php'; unset($share); ?>
    </div>
</article>