<?php
require_once __DIR__ . '/../modules/event_recurrence.php';
$event_now = $event_now ?? new DateTimeImmutable();
$upcoming_events = [];
$past_events = [];
foreach (($events ?? []) as $event) {
    $event['event_date'] = event_next_occurrence($event['event_date'], $event['recurrence'] ?? null, $event_now)->format('Y-m-d H:i:s');
    if (new DateTimeImmutable($event['event_date']) < $event_now) {
        $past_events[] = $event;
    } else {
        $upcoming_events[] = $event;
    }
}
usort($upcoming_events, fn($first, $second) => strcmp($first['event_date'], $second['event_date']));
$past_events = array_reverse($past_events);
$show_past_events = !empty($show_past_events);
$visible_events = $show_past_events ? $past_events : $upcoming_events;
$events_heading_id = $show_past_events ? 'past-events' : 'upcoming-events';
$event_months = [1 => 'Ocak', 2 => 'Şubat', 3 => 'Mart', 4 => 'Nisan', 5 => 'Mayıs', 6 => 'Haziran', 7 => 'Temmuz', 8 => 'Ağustos', 9 => 'Eylül', 10 => 'Ekim', 11 => 'Kasım', 12 => 'Aralık'];
$event_month = $event_now->format('Y-m');
$has_month_events = false;
foreach ($upcoming_events as $event) {
    if ((new DateTimeImmutable($event['event_date']))->format('Y-m') === $event_month) {
        $has_month_events = true;
        break;
    }
}
$show_month_calendar = !$show_past_events && !$has_month_events;
?>
    <aside class="sidebar sidebar-left sidebar-card events-side-frame">
        <nav class="sidebar-section" aria-label="Gezinti">
            <div class="sidebar-section-title">Gezinti</div>
            <ul class="side-menu no-margin">
                <li><a href="<?= htmlspecialchars(home_url()) ?>"><span class="menu-icon icon-home" aria-hidden="true"></span>Ana Sayfa</a></li>
                <li><a href="<?= htmlspecialchars(search_url()) ?>"><span class="menu-icon icon-search" aria-hidden="true"></span>Ara</a></li>
                <li><a href="<?= htmlspecialchars(notification_url()) ?>"><span class="menu-icon icon-bell" aria-hidden="true"></span>Bildirimler</a></li>
                <li><a href="<?= BASE_PATH ?>/topluluklar"><span class="menu-icon icon-users" aria-hidden="true"></span>Topluluklar</a></li>
                <li><a href="<?= htmlspecialchars(events_url()) ?>" aria-current="page"><span class="menu-icon icon-calendar" aria-hidden="true"></span>Etkinlikler</a></li>
                <li><a href="<?= BASE_PATH ?>/tas-kagit-makas"><span class="menu-icon icon-rock-paper-scissors" aria-hidden="true"></span>Taş, Kâğıt, Makas</a><?php require __DIR__ . '/rps-navigation-badge.php'; ?></li>
                <li><a href="<?= htmlspecialchars(favorites_url()) ?>"><span class="menu-icon icon-star" aria-hidden="true"></span>Favoriler</a></li>
                <?php if (!empty($events_navigation_user['username'])): ?>
                    <li><a href="<?= htmlspecialchars(profile_url($events_navigation_user['username'])) ?>"><span class="menu-icon icon-user" aria-hidden="true"></span>Profil</a></li>
                <?php endif; ?>
                <li><a href="<?= htmlspecialchars(settings_url()) ?>"><span class="menu-icon icon-settings" aria-hidden="true"></span>Ayarlar</a></li>
            </ul>
        </nav>
    </aside>
    <main class="content-area events-main-column">
    <div class="events-container">
        <?php if (!empty($page_error)): ?>
            <div class="alert alert-error"><strong>Hata:</strong> <?= htmlspecialchars($page_error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
    <section class="events-section" aria-labelledby="<?= $events_heading_id ?>">
        <header class="events-title-row">
            <h1 id="<?= $events_heading_id ?>" class="section-title"><?= $show_past_events ? 'Geçmiş Etkinlikler' : 'Etkinlikler' ?></h1>
            <?php if ($show_past_events || $past_events): ?>
                <nav class="events-view-nav" aria-label="Etkinlik listeleri">
                    <?php if ($show_past_events): ?>
                        <a class="events-archive-link" href="<?= htmlspecialchars(events_url()) ?>">Etkinliklere dön</a>
                    <?php else: ?>
                        <a class="events-archive-link" href="<?= htmlspecialchars(events_url() . '?view=past') ?>">Geçmiş etkinlikler (<?= count($past_events) ?>)</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        </header>
        <?php if ($show_month_calendar): ?>
            <div class="events-empty-state">
                <time class="events-month-calendar" datetime="<?= $event_month ?>" aria-label="<?= $event_months[(int)$event_now->format('n')] . ' ' . $event_now->format('Y') ?>">
                    <svg class="events-month-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg?v=<?= filemtime(__DIR__ . '/../assets/icons/composer.svg') ?>#calendar-month"></use></svg>
                    <span class="events-calendar-month"><?= $event_months[(int)$event_now->format('n')] ?></span>
                    <span class="events-calendar-year"><?= $event_now->format('Y') ?></span>
                </time>
                <p class="events-empty-notice"><?= $visible_events ? 'Bu ay için planlanmış etkinlik yok.' : 'Şu anda planlanmış etkinlik yok.' ?></p>
            </div>
        <?php endif; ?>
        <?php if ($visible_events): ?>
        <div class="events-grid posts-feed">
            <?php foreach ($visible_events as $event): ?>
                <?php require __DIR__ . '/event-card.php'; ?>
            <?php endforeach; ?>
        </div>
        <?php elseif (!$show_month_calendar): ?>
            <div class="events-empty-state">
                <svg class="events-empty-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg?v=<?= filemtime(__DIR__ . '/../assets/icons/composer.svg') ?>#calendar"></use></svg>
                <p class="events-empty-notice"><?= $show_past_events ? 'Henüz geçmiş etkinlik yok.' : 'Şu anda planlanmış etkinlik yok.' ?></p>
            </div>
        <?php endif; ?>
    </section>
    </div>
    </main>