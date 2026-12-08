<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('BASE_PATH', 'https://www.mevzuatraporu.com');
require_once __DIR__ . '/../modules/event_map.php';
require_once __DIR__ . '/../modules/event_recurrence.php';
$GLOBALS['viewer'] = 7;
function get_current_user_id() { return $GLOBALS['viewer']; }
function generate_csrf_token() { return 'csrf-fixture'; }
function is_admin() { return false; }
function event_view_url($id, $title = '') { return BASE_PATH . '/etkinlik/' . $id; }
function events_url() { return BASE_PATH . '/etkinlikler'; }
function home_url() { return BASE_PATH . '/'; }
function search_url() { return BASE_PATH . '/ara'; }
function notification_url() { return BASE_PATH . '/bildirimler'; }
function favorites_url() { return BASE_PATH . '/favoriler'; }
function settings_url() { return BASE_PATH . '/ayarlar'; }
function event_attendees_url($id, $title = '') { return BASE_PATH . '/etkinlik/' . $id . '/katilanlar'; }
function profile_url($username) { return BASE_PATH . '/' . rawurlencode($username); }
function full_url($path) { return $path; }
function format_time($time) { return '3 Ara 2026'; }
function linkify_text($text) { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function render_user_avatar($user, $size, $class, $link) {
    return '<img class="' . $class . '" width="40" height="40" src="' . htmlspecialchars($user['profile_image'] ?? '') . '" alt="avatar">';
}
function get_external_reshare_meta($type, $id, $viewer) { return ['count' => 3, 'user_reshared' => false]; }
function event_check($condition, $message) {
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    if (!in_array('--html', $GLOBALS['argv'], true)) echo "PASS: $message\n";
}
foreach ([
    ['2026-12-01 13:30:00', 'weekly', '2026-12-03 12:00:00', '2026-12-08 13:30:00'],
    ['2026-12-01 13:30:00', 'weekly', '2026-12-08 13:30:00', '2026-12-08 13:30:00'],
    ['2026-01-31 13:30:00', 'monthly', '2026-02-01 12:00:00', '2026-03-31 13:30:00'],
    ['2024-02-29 13:30:00', 'yearly', '2025-03-01 12:00:00', '2028-02-29 13:30:00'],
    ['2026-12-12 13:30:00', 'yearly', '2026-12-03 12:00:00', '2026-12-12 13:30:00'],
    ['2026-01-01 13:30:00', null, '2026-12-03 12:00:00', '2026-01-01 13:30:00'],
] as [$start, $recurrence, $now, $expected]) {
    event_check(event_next_occurrence($start, $recurrence, new DateTimeImmutable($now))->format('Y-m-d H:i:s') === $expected, 'Next occurrence for ' . ($recurrence ?? 'one-time') . ' event starting ' . $start);
}
function event_fixture($detail = false, array $overrides = []) {
    $event = [
        'id' => 12, 'title' => 'Mevzuat Raporu Bulusmasi 1',
        'description' => 'Mekan Beylikduzu Piny Cafe. Uyelerin ilk kahvesi Mevzuat Raporu ikramidir.',
        'event_date' => '2026-12-12 13:30:00', 'location' => 'Piny Cafe Beylikduzu',
        'created_by' => 7, 'creator_username' => 'fixture',
        'creator_profile_image' => BASE_PATH . '/assets/images/logo.png',
    ];
    $event = array_replace($event, $overrides);
    $event_card_stats = [12 => ['likes' => 5, 'comments' => 2, 'liked' => true]];
    $event_detail = $detail;
    $user_attending = false;
    $attendees_count = 2;
    ob_start();
    require __DIR__ . '/../templates/event-card.php';
    return ob_get_clean();
}
event_check(event_map_coordinates('', '') === null && event_map_coordinates(null, null) === null, 'Map coordinates are optional');
event_check(event_map_coordinates('0', '0') === ['latitude' => 0.0, 'longitude' => 0.0], 'Zero coordinates are valid');
foreach ([['91', '29'], ['41', '181'], ['41', ''], ['', '29'], ['not-a-number', '29'], [['41'], '29']] as [$latitude, $longitude]) {
    $rejected = false;
    try {
        event_map_coordinates($latitude, $longitude);
    } catch (InvalidArgumentException $error) {
        $rejected = true;
    }
    event_check($rejected, 'Invalid or incomplete map coordinates are rejected');
}
$map_urls = event_map_urls(['latitude' => '41.0082', 'longitude' => '28.9784']);
parse_str(parse_url($map_urls['embed'], PHP_URL_QUERY), $map_query);
event_check(parse_url($map_urls['embed'], PHP_URL_HOST) === 'www.openstreetmap.org' && $map_query['marker'] === '41.0082000,28.9784000' && count(explode(',', $map_query['bbox'])) === 4, 'Map URLs use the fixed OpenStreetMap host with a marker and bounds');
event_check(event_map_urls([]) === null && event_map_urls(['latitude' => 'invalid', 'longitude' => '29']) === null, 'Events without valid coordinates have no map');
function comment_fixture(array $comment) {
    $cm = $comment;
    $detail = ['id' => 12, 'title' => 'Fixture'];
    ob_start();
    require __DIR__ . '/../templates/event-comment-card.php';
    return ob_get_clean();
}
function event_list_fixture(array $events, bool $show_past_events = false, ?DateTimeImmutable $event_now = null) {
    $event_now = $event_now ?? new DateTimeImmutable('2026-12-03 12:00:00');
    $event_card_stats = [];
    $events_navigation_user = ['username' => 'fixture'];
    ob_start();
    require __DIR__ . '/../templates/events-list.php';
    return ob_get_clean();
}
$list_event = ['id' => 1, 'title' => 'Event', 'description' => 'Description', 'event_date' => '2026-09-12 13:30:00', 'creator_username' => 'fixture'];
$past_list = event_list_fixture([$list_event, array_replace($list_event, ['id' => 2, 'event_date' => '2026-10-12 13:30:00'])]);
event_check(str_contains($past_list, 'Şu anda planlanmış etkinlik yok.') && str_contains($past_list, 'href="' . BASE_PATH . '/etkinlikler?view=past"') && !str_contains($past_list, '<article'), 'Past-only lists show a current-events notice and an archive-page link without past event cards');
event_check(str_contains($past_list, '<aside class="sidebar sidebar-left sidebar-card events-side-frame">') && strpos($past_list, '</aside>') < strpos($past_list, '<main class="content-area events-main-column">') && str_contains($past_list, 'aria-label="Gezinti"'), 'Gezinti uses the homepage sidebar classes alongside the standard content column');
event_check(strpos($past_list, 'class="events-title-row"') < strpos($past_list, 'class="events-view-nav"') && strpos($past_list, 'class="events-view-nav"') < strpos($past_list, '</header>') && strpos($past_list, '</aside>') < strpos($past_list, 'class="events-view-nav"'), 'Archive navigation renders beside the events heading instead of in the sidebar');
foreach (['Ana Sayfa', 'Ara', 'Bildirimler', 'Topluluklar', 'Etkinlikler', 'Taş, Kâğıt, Makas', 'Favoriler', 'Profil', 'Ayarlar'] as $navigation_label) {
    event_check(str_contains($past_list, $navigation_label . '</a>'), 'Event navigation includes ' . $navigation_label);
}
event_check(str_contains($past_list, 'href="' . BASE_PATH . '/tas-kagit-makas"><span class="menu-icon icon-rock-paper-scissors" aria-hidden="true"></span>Taş, Kâğıt, Makas</a>'), 'Game navigation uses the Turkish route and accessible decorative icon');
$past_archive = event_list_fixture([$list_event, array_replace($list_event, ['id' => 2, 'event_date' => '2026-10-12 13:30:00'])], true);
event_check(str_contains($past_archive, 'id="past-events"') && str_contains($past_archive, 'href="' . BASE_PATH . '/etkinlikler"') && !str_contains($past_archive, '<details id="past-events"'), 'The archive is a separate page view with a return link instead of an inline toggle');
event_check(strpos($past_archive, 'id="event-2"') < strpos($past_archive, 'id="event-1"'), 'Past events show the most recent first');
$future_event = array_replace($list_event, ['id' => 3, 'event_date' => '2026-12-12 13:30:00']);
$mixed_list = event_list_fixture([$list_event, $future_event]);
event_check(!str_contains($mixed_list, 'id="event-1"') && substr_count($mixed_list, 'id="event-3"') === 1, 'The default events page renders only upcoming events');
$recurring_event = array_replace($list_event, ['id' => 4, 'event_date' => '2026-11-30 13:30:00', 'recurrence' => 'weekly']);
$recurring_list = event_list_fixture([$future_event, $recurring_event]);
event_check(strpos($recurring_list, 'id="event-4"') < strpos($recurring_list, 'id="event-3"') && str_contains($recurring_list, '07.12.2026') && str_contains($recurring_list, 'Her hafta'), 'Recurring events show their next occurrence in chronological order');
event_check(!str_contains(event_list_fixture([$recurring_event], true), 'id="event-4"'), 'Recurring events remain in the upcoming list');
event_check(str_contains($mixed_list, 'class="events-grid posts-feed"'), 'Event cards reuse the homepage feed sizing');
$mixed_archive = event_list_fixture([$list_event, $future_event], true);
event_check(str_contains($mixed_archive, 'id="event-1"') && !str_contains($mixed_archive, 'id="event-3"'), 'The archive page renders only past events');
$current_list = event_list_fixture([array_replace($future_event, ['event_date' => '2026-12-03 12:00:00'])]);
event_check(str_contains($current_list, 'id="upcoming-events"') && !str_contains($current_list, 'id="past-events"'), 'An event at the current time stays current and an empty archive is hidden');
event_check(!str_contains($current_list, 'class="events-empty-notice"'), 'The empty notice is hidden when current events exist');
$empty_list = event_list_fixture([]);
event_check(str_contains($empty_list, 'Şu anda planlanmış etkinlik yok.') && !str_contains($empty_list, '<article') && !str_contains($empty_list, 'events-archive-link'), 'An empty list shows a minimal notice without event cards or an archive link');
event_check(str_contains(event_list_fixture([], true), 'Henüz geçmiş etkinlik yok.'), 'An empty archive has its own notice');
$card = event_fixture();
$detail_card = event_fixture(true);
$mapped_detail = event_fixture(true, ['latitude' => '41.0082', 'longitude' => '28.9784']);
event_check(str_contains($mapped_detail, '<iframe ') && str_contains($mapped_detail, 'https://www.openstreetmap.org/export/embed.html?') && str_contains($mapped_detail, 'loading="lazy"') && !str_contains($mapped_detail, '<script'), 'Event details embed an optional lazy-loaded OpenStreetMap without site JavaScript');
event_check(!str_contains($detail_card, '<iframe ') && !str_contains(event_fixture(false, ['latitude' => '41.0082', 'longitude' => '28.9784']), '<iframe '), 'Maps stay hidden for events without coordinates and on event-list cards');
event_check(str_contains($empty_list, 'events-month-calendar') && str_contains($empty_list, '/assets/icons/composer.svg?v=') && str_contains($empty_list, '#calendar-month') && str_contains($empty_list, 'aria-label="Aralık 2026"'), 'Empty events pages show a cache-versioned green calendar frame with the current Turkish month and year');
$expected_months = ['Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
foreach ($expected_months as $month_index => $month_name) {
    $month_date = new DateTimeImmutable(sprintf('2027-%02d-03 12:00:00', $month_index + 1));
    $month_html = event_list_fixture([], false, $month_date);
    event_check(str_contains($month_html, 'class="events-calendar-month">' . $month_name . '</span>') && str_contains($month_html, 'class="events-calendar-year">2027</span>'), 'The empty calendar updates automatically for ' . $month_name);
}
$next_month_list = event_list_fixture([array_replace($future_event, ['event_date' => '2027-01-12 13:30:00'])]);
event_check(str_contains($next_month_list, 'events-month-calendar') && str_contains($next_month_list, 'Bu ay için planlanmış etkinlik yok.') && str_contains($next_month_list, 'id="event-3"'), 'An empty current month shows its calendar without hiding events in later months');
event_check(!str_contains($current_list, 'events-month-calendar'), 'The month indicator is hidden when this month has a current or upcoming event');
$detail_without_attendance = preg_replace('/<div class="event-actions">.*?<\/div>/s', '', $detail_card);
event_check(preg_replace('/>\s+</', '><', str_replace('value="list"', 'value="detail"', $card)) === preg_replace('/>\s+</', '><', $detail_without_attendance), 'List and detail share the same card apart from detail attendance controls');
event_check(strpos($detail_card, 'class="event-actions"') < strpos($detail_card, 'class="event-facts"') && substr_count($detail_card, '/api/event_attend.php') === 1 && str_contains($detail_card, 'event-attendance-button btn-attendees'), 'Detail attendance controls render once beside the title with the green attendees class');
event_check(str_contains($card, 'post-card post-card-legacy event-post-card') && str_contains($card, 'post-card-avatar'), 'Events use standard post cards and author avatars');
event_check(str_contains($card, 'aria-pressed="true"') && str_contains($card, 'name="csrf_token" value="csrf-fixture"') && str_contains($card, '/api/event_like.php'), 'Event likes reflect viewer state and submit CSRF-protected requests');
event_check(strpos($card, '#heart') < strpos($card, '#comment') && strpos($card, '#comment') < strpos($card, '#repost') && strpos($card, '#repost') < strpos($card, '#share'), 'Event actions follow like, comment, repost, share order');
event_check(str_contains($card, '/etkinlik/12#comments') && str_contains($card, 'post-action-count">2<'), 'Event comment control links to the form with its count');
event_check(str_contains($card, '<dl class="event-facts">') && str_contains($card, '<dt>Tarih</dt>') && str_contains($card, '<dt>Saat</dt>') && str_contains($card, '<dt>Yer</dt>') && str_contains($card, 'datetime="2026-12-12"'), 'Event metadata uses labeled date, time, and location fields');
$spaced_card = event_fixture(false, ['description' => "First paragraph\r\n\r\n\r\n\r\nSecond paragraph\nAddress line", 'max_attendees' => 20]);
event_check(str_contains($spaced_card, '<p>First paragraph</p>') && str_contains($spaced_card, '<p>Second paragraph<br />') && !str_contains($spaced_card, '<br /><br />'), 'Description preserves paragraphs and single line breaks without oversized blank gaps');
event_check(str_contains($spaced_card, '20 kişi'), 'Capacity remains visible in event metadata');
$comment = ['id' => 20, 'user_id' => 7, 'username' => 'fixture', 'profile_image' => BASE_PATH . '/assets/images/logo.png', 'content' => 'A comment', 'created_at' => '2026-12-03', 'likes_count' => 2, 'replies' => []];
$comment_html = comment_fixture($comment);
event_check(str_contains($comment_html, 'post-card-avatar') && str_contains($comment_html, 'class="post-card-actions"'), 'Comments render avatars and standard action rows');
event_check(strpos($comment_html, '#heart') < strpos($comment_html, '#reply') && strpos($comment_html, '#reply') < strpos($comment_html, '#repost') && strpos($comment_html, '#repost') < strpos($comment_html, '#edit') && strpos($comment_html, '#delete') < strpos($comment_html, '#share'), 'Comment actions follow like, reply, repost, edit, delete, share order');
$child = array_replace($comment, ['id' => 21, 'username' => 'child', 'user_id' => 8]);
$grandchild = array_replace($child, ['id' => 22, 'username' => 'grandchild']);
$child['replies'] = [$grandchild];
$nested = comment_fixture(array_replace($comment, ['replies' => [$child, array_replace($child, ['id' => 23, 'replies' => []])]]));
foreach ([20, 21, 22, 23] as $comment_id) {
    event_check(substr_count($nested, 'id="comment-' . $comment_id . '"') === 1, 'Nested comment ' . $comment_id . ' renders once');
}
$deleted = comment_fixture(array_replace($comment, ['deleted_at' => '2026-12-03', 'replies' => [$child]]));
event_check(str_contains($deleted, 'comment-deleted') && str_contains($deleted, 'id="comment-22"') && !str_contains(explode('event-comment-replies', $deleted)[0], '#heart'), 'Deleted comments retain nested replies without interactive controls');
$GLOBALS['viewer'] = null;
$guest = event_fixture();
$guest_comment = comment_fixture($comment);
event_check(!str_contains($guest, '/api/event_like.php') && str_contains($guest, '/giris'), 'Guest event likes require login');
event_check(strpos($guest_comment, '#heart') < strpos($guest_comment, '#reply') && strpos($guest_comment, '#reply') < strpos($guest_comment, '#repost'), 'Guest comment controls retain the standard order');
event_check(!str_contains($guest_comment, '#edit') && !str_contains($guest_comment, '#delete') && !str_contains($guest_comment, '/api/event_comment_like.php'), 'Guests cannot edit, delete, or submit likes');
if (in_array('--html', $argv, true)) {
    echo '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="' . BASE_PATH . '/assets/css/main.css"><link rel="stylesheet" href="' . BASE_PATH . '/assets/css/post-card.css"><link rel="stylesheet" href="' . BASE_PATH . '/assets/css/events.css"><link rel="stylesheet" href="' . BASE_PATH . '/assets/css/event-view.css"></head><body><div class="main-container single-column page-event-view"><main class="content-area form-centered"><div class="event-detail">' . $card . '<section id="comments" class="comments-section">' . $nested . '</section></div></main></div></body></html>';
}