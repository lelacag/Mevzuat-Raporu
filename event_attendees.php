<?php
require_once __DIR__ . '/includes/header.php';
$current_user_id = get_current_user_id();

if (!is_admin() && !is_user_premium($current_user_id)) {
    $events_css_path = __DIR__ . '/assets/css/events.css';
    $events_ver = file_exists($events_css_path) ? filemtime($events_css_path) : time();
    ?>
    <link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/events.css?v=<?= $events_ver ?>">
    <div class="main-container single-column page-events">
        <main class="content-area form-centered">
            <div class="events-container">
                <header class="events-header">
                    <h1 class="section-title">📅 Etkinlikler</h1>
                </header>
                <div class="premium-prompt">
                    <h2>⭐ Premium Özellik</h2>
                    <p>Etkinlikleri görmek için premium üye olmalısınız!</p>
                    <a href="<?= premium_url() ?>">Premium'a Geçin</a>
                </div>
            </div>
        </main>
    </div>
    <?php
    require_once __DIR__ . '/includes/footer.php';
    exit;
}

if (empty($_GET['id'])) {
    header('Location: ' . events_url());
    exit;
}
$eid = (int)$_GET['id'];

try {
    $db = db_connect();
    $stmt = $db->prepare("SELECT e.id, e.title, e.event_date, u.username AS creator_username FROM events e LEFT JOIN users u ON e.created_by = u.id WHERE e.id = ? LIMIT 1");
    $stmt->execute([$eid]);
    $event = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $event = null;
}

if (!$event) {
    http_response_code(404);
    echo '<div class="main-container single-column"><main class="content-area"><div class="card-box padded"><h1>Etkinlik bulunamadı</h1><p>Belirttiğiniz etkinlik mevcut değil.</p><p><a href="' . events_url() . '">Etkinlik listesine dön</a></p></div></main></div>';
    require_once __DIR__ . '/includes/footer.php';
    exit;
}

// 301 redirect legacy ?id= URLs to canonical clean URL
if (empty($_GET['slug']) && function_exists('use_clean_urls') && use_clean_urls() && function_exists('event_attendees_url')) {
    header('Location: ' . event_attendees_url($eid, $event['title'] ?? ''), true, 301);
    exit;
}

$attendees = [];
$attendees_count = 0;
try {
    $c = $db->prepare("SELECT COUNT(*) FROM events_attendees WHERE event_id = ?");
    $c->execute([$eid]);
    $attendees_count = (int)$c->fetchColumn();

    $q = $db->prepare("SELECT u.username FROM events_attendees ea JOIN users u ON ea.user_id = u.id WHERE ea.event_id = ? ORDER BY ea.created_at ASC LIMIT 1000");
    $q->execute([$eid]);
    $attendees = $q->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $attendees = [];
    $attendees_count = 0;
}

$view_css_path = __DIR__ . '/assets/css/event-view.css';
$view_ver = file_exists($view_css_path) ? filemtime($view_css_path) : time();
?>
<link rel="stylesheet" href="<?= BASE_PATH ?>/assets/css/event-view.css?v=<?= $view_ver ?>">
<div class="main-container single-column page-event-attendees">
    <main class="content-area form-centered">
        <article class="event-card detail attendees-card">
            <div class="event-header">
                <h1 class="event-title">Katılanlar (<?= $attendees_count ?>)</h1>
                <?php if (!empty($event['event_date'])): ?>
                    <div class="event-date">📅 <?= date('d.m.Y H:i', strtotime($event['event_date'])) ?></div>
                <?php endif; ?>
            </div>

            <div class="event-meta">
                <span>Etkinlik: <strong><?= htmlspecialchars($event['title']) ?></strong></span>
                <?php if (!empty($event['creator_username'])): ?>
                    <span>Oluşturan: @<?= htmlspecialchars($event['creator_username']) ?></span>
                <?php endif; ?>
            </div>

            <?php if ($attendees_count === 0): ?>
                <div class="empty-state">Henüz katılımcı yok.</div>
            <?php else: ?>
                <ul class="attendee-list">
                    <?php foreach ($attendees as $a): ?>
                        <li class="attendee-row">
                            <a href="<?= htmlspecialchars(function_exists('profile_url') ? profile_url($a['username']) : (BASE_PATH . '/profile.php?u=' . rawurlencode($a['username']))) ?>">@<?= htmlspecialchars($a['username']) ?></a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <div class="back-link">
                <a href="<?= htmlspecialchars(event_view_url($event['id'], $event['title'] ?? '')) ?>">← Etkinlik detayına dön</a>
            </div>
        </article>
    </main>
</div>
<?php require_once __DIR__ . '/includes/footer.php';
