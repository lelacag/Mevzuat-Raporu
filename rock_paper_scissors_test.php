<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/modules/rock_paper_scissors.php';

header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$path = BASE_PATH . '/tas-kagit-makas';
if (in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)
    && parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) === BASE_PATH . '/rock_paper_scissors_test.php') {
    $query = http_build_query($_GET, '', '&', PHP_QUERY_RFC3986);
    header('Location: ' . $path . ($query !== '' ? '?' . $query : ''), true, 302);
    exit;
}
$user_id = (int)get_current_user_id();
$game = null;
$games = [];
$unread_result_urls = [];
$playable_games = [];
$games_page = 1;
$games_page_count = 1;
$invite = null;
$guest_invite = null;
$email_invites = [];
$error = '';
$notice = $_SESSION['rps_notice'] ?? '';
unset($_SESSION['rps_notice']);
$available = true;
$token = $_GET['game'] ?? '';
$invite_token = $_GET['invite'] ?? $_POST['invite'] ?? '';
$opponent = is_string($_GET['opponent'] ?? null) ? $_GET['opponent'] : '';

try {
    if (!$user_id) {
        if (!is_string($invite_token)) {
            throw new DomainException('Davet bağlantısı geçersiz.');
        }
        if ($invite_token !== '') {
            $pdo = db_connect();
            $guest_invite = rps_guest_invite($pdo, $invite_token);
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (($_POST['action'] ?? null) === 'guest_move' && $guest_invite !== null) {
                if (!is_string($_POST['csrf_token'] ?? null) || !verify_csrf_token($_POST['csrf_token'])) {
                    http_response_code(403);
                    throw new DomainException('İstek doğrulanamadı. Sayfayı yenileyin.');
                }
                if (!check_rate_limit('rps_guest', hash('sha256', $invite_token), 10, 60)) {
                    http_response_code(429);
                    throw new DomainException('Çok fazla istek gönderdiniz. Bir dakika sonra tekrar deneyin.');
                }
                if (!is_string($_POST['move'] ?? null)) {
                    throw new DomainException('Geçerli bir hamle seçin.');
                }
                rps_guest_move($pdo, $invite_token, $_POST['move']);
                header('Location: ' . $path . '?invite=' . rawurlencode($invite_token), true, 303);
                exit;
            }
            http_response_code(403);
            throw new DomainException('Oynamak için önce giriş yapın.');
        }
    } else {
        $pdo = db_connect();
        if (!is_string($invite_token)) {
            throw new DomainException('Davet bağlantısı geçersiz.');
        }
        if ($invite_token !== '') {
            $invite = rps_email_invite($pdo, $user_id, $invite_token);
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!is_string($_POST['csrf_token'] ?? null) || !verify_csrf_token($_POST['csrf_token'])) {
                http_response_code(403);
                throw new DomainException('İstek doğrulanamadı. Sayfayı yenileyip tekrar deneyin.');
            }
            if (!check_rate_limit('rps', (string)$user_id, 30, 60)) {
                http_response_code(429);
                throw new DomainException('Çok fazla istek gönderdiniz. Bir dakika sonra tekrar deneyin.');
            }
            $token = $_POST['game'] ?? null;
            $move = $_POST['move'] ?? '';
            $action = $_POST['action'] ?? null;
            if (!is_string($token) || !is_string($move)) {
                throw new DomainException('Oyun formu geçersiz.');
            }
            $email_created = false;
            if ($action === 'create' && is_string($_POST['opponent'] ?? null)) {
                $opponent = $_POST['opponent'];
                if (filter_var(trim($opponent), FILTER_VALIDATE_EMAIL)) {
                    if (!check_rate_limit('rps_email', (string)$user_id, 10, 3600)) {
                        http_response_code(429);
                        throw new DomainException('Çok fazla e-posta daveti gönderdiniz. Daha sonra tekrar deneyin.');
                    }
                    $token = rps_create_email_invite($pdo, $user_id, $opponent, $move, $token, $path);
                    $email_created = true;
                } else {
                    if (str_contains(ltrim($opponent, '@'), '@')) {
                        throw new DomainException('Geçerli bir e-posta adresi yazın.');
                    }
                    $token = rps_create($pdo, $user_id, $opponent, $move, $token, $path);
                }
            } elseif ($action === 'accept_email' && $invite !== null && $token === $invite['token']) {
                $token = rps_accept_email_invite($pdo, $user_id, $invite['link_token'], $path);
            } elseif ($action === 'respond' || $action === 'decline') {
                rps_respond($pdo, $user_id, $token, $move, $action === 'decline', $path);
            } else {
                throw new DomainException('Bilinmeyen oyun işlemi.');
            }
            if (!$email_created) {
                try {
                    $delivery = rps_deliver_game_emails($pdo, $path . '?game=' . $token);
                    if ($delivery['failed'] > 0) {
                        $_SESSION['rps_notice'] = 'Oyun kaydedildi ve site bildirimi oluşturuldu. E-posta bildirimi şu anda gönderilemedi.';
                    }
                } catch (Throwable $e) {
                    error_log('rps notification delivery failed: ' . $e->getMessage());
                    $_SESSION['rps_notice'] = 'Oyun kaydedildi. E-posta bildirimi şu anda gönderilemedi; site bildirimi kullanılabilir.';
                }
            }
            $redirect = $path . ($email_created ? '?invite=' : '?game=') . rawurlencode($token);
            if (!empty($GLOBALS['url_session_user_id']) && is_string($_REQUEST['sid'] ?? null)) {
                $redirect .= '&sid=' . rawurlencode($_REQUEST['sid']);
            }
            header('Location: ' . $redirect, true, 303);
            exit;
        }
        if (!is_string($token)) {
            throw new DomainException('Oyun bağlantısı geçersiz.');
        }
        if ($token !== '') {
            $game = rps_game($pdo, $user_id, $token);
        } elseif ($invite !== null && $invite['game_token'] !== null) {
            $game = rps_game($pdo, $user_id, $invite['game_token']);
            $invite = null;
        }
        if ($game !== null) {
            rps_mark_game_read($pdo, $user_id, $game['token'], $path);
        }
    }
} catch (DomainException $e) {
    $error = $e->getMessage();
} catch (Throwable $e) {
    error_log('rps request failed: ' . $e->getMessage());
    http_response_code(503);
    $available = false;
    $error = 'Oyun şu anda kullanılamıyor. Lütfen daha sonra tekrar deneyin.';
}

if ($user_id && $available) {
    try {
        $playable_games = rps_playable_games($pdo, $user_id);
        $pagination = rps_games_page($pdo, $user_id, $_GET['oyun-sayfa'] ?? '1');
        $games = $pagination['games'];
        $games_page = $pagination['page'];
        $games_page_count = $pagination['page_count'];
        $result_urls = [];
        foreach ($games as $item) {
            if ($item['status'] === 'completed') {
                $result_urls[] = $path . '?game=' . $item['token'];
            }
        }
        if ($result_urls) {
            $placeholders = implode(', ', array_fill(0, count($result_urls), '?'));
            $stmt = $pdo->prepare("SELECT DISTINCT target_url FROM notifications WHERE user_id = ? AND read_at IS NULL AND target_url IN ($placeholders)");
            $stmt->execute(array_merge([$user_id], $result_urls));
            $unread_result_urls = array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
        }
        $stmt = $pdo->prepare('SELECT i.token, i.email, i.sent_at, i.expires_at FROM rps_email_invites i LEFT JOIN rps_games g ON g.token = i.token WHERE i.challenger_id = ? AND g.token IS NULL ORDER BY i.created_at DESC LIMIT 10');
        $stmt->execute([$user_id]);
        $email_invites = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (DomainException $e) {
        http_response_code(400);
        $error = $e->getMessage();
        $available = false;
    } catch (Throwable $e) {
        error_log('rps list failed: ' . $e->getMessage());
        http_response_code(503);
        $available = false;
        $error = 'Oyunlar yüklenemedi. Lütfen daha sonra tekrar deneyin.';
    }
}

$META_TITLE = 'Taş, Kâğıt, Makas';
$extra_head = '<link rel="stylesheet" href="' . htmlspecialchars(BASE_PATH, ENT_QUOTES, 'UTF-8') . '/assets/css/rock-paper-scissors.css?v=' . filemtime(__DIR__ . '/assets/css/rock-paper-scissors.css') . '">';
require __DIR__ . '/includes/header.php';
header('Referrer-Policy: no-referrer');
$escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$posted_token = $_POST['game'] ?? null;
$new_token = ($_POST['action'] ?? null) === 'create' && is_string($posted_token) && preg_match('/\A[a-f0-9]{64}\z/', $posted_token)
    ? $posted_token : bin2hex(random_bytes(32));
$selected_move = is_string($_POST['move'] ?? null) ? $_POST['move'] : '';
$pagination_context = [];
foreach (['game', 'invite', 'opponent'] as $key) {
    if (isset($_GET[$key]) && is_string($_GET[$key]) && $_GET[$key] !== '') {
        $pagination_context[$key] = $_GET[$key];
    }
}
$games_page_url = static function (int $page) use ($path, $pagination_context): string {
    return $path . '?' . http_build_query($pagination_context + ['oyun-sayfa' => $page], '', '&', PHP_QUERY_RFC3986);
};
?>
<main id="site-content" class="rps-page" tabindex="-1">
    <aside class="sidebar sidebar-left sidebar-card rps-nav">
        <nav class="sidebar-section" aria-label="Gezinti">
            <div class="sidebar-section-title">Gezinti</div>
            <ul class="side-menu no-margin">
                <li><a href="<?= $escape(home_url()) ?>"><span class="menu-icon icon-home" aria-hidden="true"></span>Ana Sayfa</a></li>
                <?php if ($user_id): ?>
                    <li><a href="<?= $escape(search_url()) ?>"><span class="menu-icon icon-search" aria-hidden="true"></span>Ara</a></li>
                    <li>
                        <a href="<?= $escape(notification_url()) ?>"><span class="menu-icon icon-bell" aria-hidden="true"></span>Bildirimler</a>
                        <?php if (!empty($unread_notif_count)): ?>
                            <span class="badge red"><?= (int)$unread_notif_count ?></span>
                        <?php endif; ?>
                    </li>
                <?php endif; ?>
                <li><a href="<?= $escape(BASE_PATH . (use_clean_urls() ? '/topluluklar' : '/groups.php')) ?>"><span class="menu-icon icon-users" aria-hidden="true"></span>Topluluklar</a></li>
                <li><a href="<?= $escape(events_url()) ?>"><span class="menu-icon icon-calendar" aria-hidden="true"></span>Etkinlikler</a></li>
                <li><a href="<?= $escape($path) ?>" aria-current="page"><span class="menu-icon icon-rock-paper-scissors" aria-hidden="true"></span>Taş, Kâğıt, Makas</a><?php require __DIR__ . '/templates/rps-navigation-badge.php'; ?></li>
                <li><a href="<?= $escape($user_id ? favorites_url() : BASE_PATH . '/giris') ?>"><span class="menu-icon icon-star" aria-hidden="true"></span>Favoriler</a></li>
                <?php if ($user_id): ?>
                    <?php if (!empty($current_user['username'])): ?>
                        <li><a href="<?= $escape(profile_url($current_user['username'])) ?>"><span class="menu-icon icon-user" aria-hidden="true"></span>Profil</a></li>
                    <?php endif; ?>
                    <li><a href="<?= $escape(settings_url()) ?>"><span class="menu-icon icon-settings" aria-hidden="true"></span>Ayarlar</a></li>
                <?php endif; ?>
            </ul>
        </nav>
    </aside>
    <div class="rps-content">
    <header class="rps-heading">
        <h1>Taş, kâğıt, makas</h1>
    </header>
    <?php if ($error !== ''): ?>
        <p class="rps-alert" role="alert"><?= $escape($error) ?></p>
    <?php endif; ?>
    <?php if ($notice !== ''): ?>
        <p class="rps-notice" role="status"><?= $escape($notice) ?></p>
    <?php endif; ?>
    <?php if (!$user_id): ?>
        <?php if ($guest_invite !== null): ?>
            <?php require __DIR__ . '/templates/rock-paper-scissors-guest-invite.php'; ?>
        <?php else: ?>
        <section class="rps-card">
            <h2>Bir arkadaşına oyun gönder</h2>
            <p>Arkadaşlarınla oynamak için giriş yap veya kayıt ol.</p>
            <a class="green-action-button" href="<?= $escape(BASE_PATH) ?>/giris">Giriş yap</a>
            <a class="btn-outline-green" href="<?= $escape(BASE_PATH) ?>/kayit">Kayıt ol</a>
            <?php if (is_string($invite_token) && $invite_token !== ''): ?>
                <p class="rps-muted">Davet edilen e-posta adresinle kayıt ol, e-postanı doğrula ve giriş yaptıktan sonra bu davet bağlantısını yeniden aç.</p>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    <?php elseif ($available): ?>
        <?php if ($playable_games): ?>
        <section class="rps-card rps-playable" aria-labelledby="rps-playable-title">
            <h2 id="rps-playable-title">Hamle sırası sende <span class="rps-playable-count">(<?= count($playable_games) ?>)</span></h2>
                <ul class="rps-playable-list" tabindex="0" aria-label="Oynayabileceğin oyunlar">
                    <?php foreach ($playable_games as $playable): ?>
                        <li>
                            <a class="rps-playable-link" href="<?= $escape($path . '?game=' . rawurlencode($playable['token']) . '&oyun-sayfa=' . $games_page) ?>" <?= ($game['token'] ?? '') === $playable['token'] ? 'aria-current="true"' : '' ?>>
                                <span class="menu-icon icon-rock-paper-scissors" aria-hidden="true"></span>
                                <strong>@<?= $escape($playable['challenger_name']) ?></strong>
                                <span class="rps-playable-action">Hamleni yap →</span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
        </section>
        <?php endif; ?>
        <div class="rps-layout">
            <div>
                <?php if ($invite): ?>
                    <?php require __DIR__ . '/templates/rock-paper-scissors-email-invite.php'; ?>
                <?php endif; ?>
                <?php if ($game): ?>
                    <?php require __DIR__ . '/templates/rock-paper-scissors-card.php'; ?>
                <?php endif; ?>
                <?php if (!$game && !$invite): ?>
                <section class="rps-card" aria-labelledby="rps-new-title">
                    <h2 id="rps-new-title">Oyun gönder</h2>
                    <form method="post" action="<?= $escape($path) ?>">
                        <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token) ?>">
                        <input type="hidden" name="action" value="create">
                        <input type="hidden" name="game" value="<?= $escape($new_token) ?>">
                        <label for="rps-opponent">Kullanıcı adı veya e-posta (E-posta daveti 14 gün geçerlidir)</label>
                        <input id="rps-opponent" class="rps-input" name="opponent" value="<?= $escape($opponent) ?>" maxlength="254" placeholder="@arkadasin veya adres@mevzuatraporu.com" required autocomplete="off">
                        <?php require __DIR__ . '/templates/rock-paper-scissors-moves.php'; ?>
                        <button class="green-action-button" type="submit">Hamleni gönder</button>
                    </form>
                </section>
                <?php endif; ?>
            </div>
                <?php if ($game || $invite): ?>
                    <p class="rps-muted"><a href="<?= $escape($path . '?oyun-sayfa=' . $games_page) ?>">Oyunlara dön</a></p>
                <?php else: ?>
                <section class="rps-card" aria-labelledby="rps-games-title">
                    <h2 id="rps-games-title">Oyunların</h2>
                    <div class="rps-history<?= $email_invites ? ' rps-history-with-invites' : '' ?>">
                    <div>
                    <p class="rps-muted">Yeni yanıtları görmek için <a href="<?= $escape($games_page_url($games_page)) ?>">sayfayı yenile</a>.</p>
                    <?php if (!$games): ?><p>Henüz oyun yok. İlk hamleyi sen yap!</p><?php endif; ?>
                    <ul class="rps-games">
                        <?php foreach ($games as $item): ?>
                            <?php $sent = (int)$item['challenger_id'] === $user_id; ?>
                            <li>
                                <a href="<?= $escape($path . '?game=' . rawurlencode($item['token']) . '&oyun-sayfa=' . $games_page) ?>">@<?= $escape($sent ? $item['recipient_name'] : $item['challenger_name']) ?></a>
                                <?php if ($item['status'] === 'completed' && isset($unread_result_urls[$path . '?game=' . $item['token']])): ?>
                                    <span class="rps-result-unread">Yeni sonuç</span>
                                <?php endif; ?>
                                <span><?= $escape(match ($item['status']) {
                                    'completed' => 'Sonuç hazır',
                                    'declined' => 'Pas geçildi',
                                    default => $sent ? 'Yanıt bekleniyor' : 'Hamle sırası sende',
                                }) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($games_page_count > 1): ?>
                        <nav class="rps-pagination" aria-label="Oyun sayfaları">
                            <?php if ($games_page > 1): ?>
                                <a class="btn-outline-green" href="<?= $escape($games_page_url($games_page - 1)) ?>" rel="prev">‹ Önceki</a>
                            <?php endif; ?>
                            <span><?= $games_page ?> / <?= $games_page_count ?></span>
                            <?php if ($games_page < $games_page_count): ?>
                                <a class="btn-outline-green" href="<?= $escape($games_page_url($games_page + 1)) ?>" rel="next">Sonraki ›</a>
                            <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                    </div>
                    <?php if ($email_invites): ?>
                        <div class="rps-invitations">
                        <h3 class="rps-list-title">E-posta davetlerin</h3>
                        <ul class="rps-games">
                            <?php foreach ($email_invites as $email_invite): ?>
                                <li>
                                    <a href="<?= $escape($path . '?invite=' . $email_invite['token']) ?>"><?= $escape($email_invite['email']) ?></a>
                                    <span><?= $email_invite['expires_at'] <= gmdate('Y-m-d H:i:s') ? 'Süresi doldu' : ($email_invite['sent_at'] === null ? 'E-posta gönderilemedi' : 'Kabul bekleniyor') ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                        </div>
                    <?php endif; ?>
                    </div>
                </section>
                <?php endif; ?>
        </div>
    <?php endif; ?>
    </div>
    <?php if ($user_id && $available): ?>
        <aside class="rps-card rps-rules" aria-labelledby="rps-rules-title">
            <h2 id="rps-rules-title">Üç hamle, tek tur.</h2>
            <p>Taş makası kırar. Makas kâğıdı keser. Kâğıt taşı sarar. Aynı hamleler berabere kalır.</p>
            <p>İkinci oyuncu hamlesini gönderdiği anda sonucu görür. İlk oyuncuya sonuç bildirimi gider.</p>
            <p>İkiniz arasında aynı anda yalnızca bir bekleyen oyun olabilir. İstersen gelen oyunu pas geçebilirsin; hamleler açılmaz.</p>
            <p class="rps-muted">Yalnızca eğlence için. Puanını veya üyelik haklarını etkilemez.</p>
            <a href="<?= $escape(BASE_PATH) ?>/profil/duzenle/tab/bildirimler">E-posta bildirim tercihleri</a>
        </aside>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>
