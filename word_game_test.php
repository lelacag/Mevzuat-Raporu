<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/modules/word_game_test.php';

header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: private, no-store');

$user_id = (int)get_current_user_id();
$admin = $user_id && is_admin();
$day = word_game_test_day();
$path = BASE_PATH . '/word_game_test.php';
$token = is_string($_GET['invite'] ?? null) ? $_GET['invite'] : '';
$error = '';
$notice = $_SESSION['word_game_test_notice'] ?? '';
unset($_SESSION['word_game_test_notice']);
$account = null;
$game = null;
$invite = null;
$invitations = [];
$scores = [];
$available = true;
$allowed = false;

try {
    if ($user_id) {
        $pdo = db_connect();
        $account = word_game_test_account($pdo, $user_id);
        $allowed = $admin || $account !== null;
        if ($token !== '') {
            $invite = word_game_test_invite($pdo, $token, $day, $user_id);
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
                http_response_code(403);
                throw new DomainException('İstek doğrulanamadı. Sayfayı yenileyip tekrar deneyin.');
            }
            if (!$allowed && !$invite) {
                http_response_code(403);
                throw new DomainException('Bu sayfa yalnızca yöneticiler ve davetli test kullanıcıları içindir.');
            }
            if (!check_rate_limit('word_game_test', (string)$user_id, 60, 60)) {
                http_response_code(429);
                throw new DomainException('Çok fazla deneme yaptınız. Bir dakika sonra tekrar deneyin.');
            }
            if (!is_string($_POST['day'] ?? null) || $_POST['day'] !== $day) {
                throw new DomainException('Gün değişti. Sayfayı yenileyerek bugünkü oyunu açın.');
            }
            $action = $_POST['action'] ?? null;
            if ($action === 'start') {
                word_game_test_start($pdo, $user_id, $day, (bool)$admin, $token);
                $_SESSION['word_game_test_notice'] = 'Bugünkü oyun hazır. İyi eğlenceler!';
            } elseif ($allowed && ($action === 'play' || $action === 'finish')) {
                $version = $_POST['version'] ?? null;
                $word = $_POST['word'] ?? '';
                if (!is_string($version) || !preg_match('/\A[0-9]{1,9}\z/', $version) || !is_string($word) || strlen($word) > 64) {
                    throw new DomainException('Oyun formu geçersiz. Sayfayı yenileyip tekrar deneyin.');
                }
                if ($action === 'play' && mb_check_encoding($word, 'UTF-8')) {
                    $normalized = word_game_test_normalize($word);
                    if (preg_match('/\A[ABCÇDEFGĞHIİJKLMNOÖPRSŞTUÜVYZ]{5}\z/u', $normalized)
                        && !isset(word_game_test_dictionary()[$normalized])
                        && !check_rate_limit('word_game_lookup', (string)$user_id, 12, 60)) {
                        http_response_code(429);
                        throw new DomainException('Çok fazla sözlük kontrolü yaptınız. Bir dakika sonra tekrar deneyin.');
                    }
                }
                word_game_test_play($pdo, $user_id, $day, (int)$version, $word, $action === 'finish');
                $_SESSION['word_game_test_notice'] = $action === 'finish' ? 'Oyun bitirildi; kazandığınız puanlar korundu.' : 'Kelime kabul edildi. +10 test puanı!';
            } elseif ($allowed && $action === 'invite') {
                $username = $_POST['username'] ?? null;
                if (!is_string($username) || mb_strlen($username, 'UTF-8') > 100) {
                    throw new DomainException('Geçerli bir kullanıcı adı girin.');
                }
                $username = ltrim(trim($username), '@');
                $recipient_id = null;
                if ($username !== '') {
                    $stmt = $pdo->prepare('SELECT id FROM users WHERE username = ? AND deleted_at IS NULL AND is_active = 1');
                    $stmt->execute([$username]);
                    $recipient_id = $stmt->fetchColumn();
                    if ($recipient_id === false) {
                        throw new DomainException('Aktif kullanıcı bulunamadı. Üye olmayanlar için alanı boş bırakıp bağlantı oluşturun.');
                    }
                    $recipient_id = (int)$recipient_id;
                }
                word_game_test_create_invite($pdo, $user_id, $day, $recipient_id, BASE_PATH);
                $_SESSION['word_game_test_notice'] = $recipient_id === null ? 'Paylaşım bağlantınız aşağıda hazır.' : 'Üyeye test daveti bildirimi gönderildi.';
            } else {
                throw new DomainException('Bilinmeyen veya izin verilmeyen işlem.');
            }
            $redirect = $path;
            if (!empty($GLOBALS['url_session_user_id']) && is_string($_REQUEST['sid'] ?? null)) {
                $redirect .= '?sid=' . rawurlencode($_REQUEST['sid']);
            }
            header('Location: ' . $redirect, true, 303);
            exit;
        }
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        http_response_code(403);
        throw new DomainException('Oynamak için önce giriş yapın.');
    }
} catch (DomainException $e) {
    $error = $e->getMessage();
} catch (Throwable $e) {
    error_log('word_game_test request failed: ' . $e->getMessage());
    http_response_code(503);
    $available = false;
    $error = 'Test oyunu şu anda kullanılamıyor. Lütfen daha sonra tekrar deneyin.';
}

if ($available && $user_id && $allowed) {
    try {
        $account = word_game_test_account($pdo, $user_id);
        $game = word_game_test_game($pdo, $user_id, $day);
        $stmt = $pdo->prepare('SELECT token, recipient_id FROM word_game_test_invites WHERE inviter_id = ? AND play_day = ? ORDER BY token LIMIT 10');
        $stmt->execute([$user_id, $day]);
        $invitations = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt = $pdo->prepare('SELECT u.username, a.points, g.words_json FROM word_game_test_games g JOIN word_game_test_accounts a ON a.user_id = g.user_id JOIN users u ON u.id = g.user_id WHERE g.play_day = ? AND u.deleted_at IS NULL ORDER BY a.points DESC, u.username LIMIT 20');
        $stmt->execute([$day]);
        $scores = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($scores as &$score) {
            $score['daily_points'] = (count(json_decode($score['words_json'], true, 512, JSON_THROW_ON_ERROR)) - 1) * 10;
        }
        unset($score);
    } catch (Throwable $e) {
        error_log('word_game_test display failed: ' . $e->getMessage());
        http_response_code(503);
        $available = false;
        $error = 'Oyun bilgileri yüklenemedi. Lütfen daha sonra tekrar deneyin.';
    }
}

if (!$allowed && !$invite && $available) {
    http_response_code(403);
}
$extra_head = '<link rel="stylesheet" href="' . htmlspecialchars(BASE_PATH, ENT_QUOTES, 'UTF-8') . '/assets/css/word-game-test.css?v=' . filemtime(__DIR__ . '/assets/css/word-game-test.css') . '">';
require __DIR__ . '/includes/header.php';
header('Referrer-Policy: no-referrer');
$csrf_token = generate_csrf_token();
$escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$form_path = $path . ($invite ? '?invite=' . rawurlencode($token) : '');
?>
<main id="site-content" class="wg-test-page">
    <header class="wg-test-heading">
        <p class="wg-test-eyebrow">MEVZUAT RAPORU · KAPALI TEST</p>
        <h1>Bir harf değiştir.<br>Yeni bir kelime bul.</h1>
        <p>Beş Harf: küçük bir kelime molası. JavaScript yok, yalnızca kelimeler var.</p>
        <p class="wg-test-warning">Deneme puanları üyeliği, premium haklarını veya site puanlarını etkilemez.</p>
    </header>
    <?php if ($error !== ''): ?>
        <p class="wg-test-alert wg-test-error" role="alert"><?= $escape($error) ?></p>
    <?php endif; ?>
    <?php if ($notice !== ''): ?>
        <p class="wg-test-alert" role="status"><?= $escape($notice) ?></p>
    <?php endif; ?>
    <?php if (!$user_id): ?>
        <section class="wg-test-panel">
            <h2>Bu oyun henüz yayında değil</h2>
            <p>Yalnızca yöneticiler ve davetli üyeler test edebilir. Giriş yaptıktan sonra davet bağlantısını yeniden açın.</p>
            <a class="wg-test-button" href="<?= $escape(BASE_PATH) ?>/giris">Giriş yap</a>
            <a href="<?= $escape(BASE_PATH) ?>/register.php">Yeni hesap oluştur</a>
        </section>
    <?php elseif ($available && ($allowed || $invite)): ?>
        <div class="wg-test-layout">
            <div>
                <?php require __DIR__ . '/templates/word-game-test-card.php'; ?>
                <?php if ($game): ?>
                    <section class="wg-test-panel" aria-labelledby="wg-test-invite-title">
                        <h2 id="wg-test-invite-title">Bir arkadaşını davet et</h2>
                        <p>Arkadaşın aynı başlangıç kelimesiyle oynar. Bağlantılar bugün Türkiye saatiyle 23.59’a kadar geçerli.</p>
                        <form method="post" action="<?= $escape($path) ?>">
                            <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token) ?>">
                            <input type="hidden" name="day" value="<?= $escape($day) ?>">
                            <label for="wg-test-username">Üyenin kullanıcı adı <span>(isteğe bağlı)</span></label>
                            <input id="wg-test-username" name="username" maxlength="100" placeholder="@kullanici" autocomplete="off">
                            <p id="wg-test-invite-help">Boş bırakırsan herkesle paylaşabileceğin bir bağlantı oluşturulur. Yeni üyeler kayıt ve giriş yaptıktan sonra bağlantıyı yeniden açmalıdır.</p>
                            <button class="wg-test-button" type="submit" name="action" value="invite" aria-describedby="wg-test-invite-help">Davet oluştur</button>
                        </form>
                        <?php foreach ($invitations as $index => $invitation): ?>
                            <?php $link = full_url($path . '?invite=' . $invitation['token']); ?>
                            <label for="wg-test-link-<?= $index ?>"><?= $invitation['recipient_id'] === null ? 'Paylaşım bağlantısı' : 'Üyeye gönderilen davet' ?></label>
                            <input id="wg-test-link-<?= $index ?>" class="wg-test-share-link" type="text" readonly value="<?= $escape($link) ?>">
                        <?php endforeach; ?>
                        <p class="wg-test-muted"><?= count($invitations) ?>/10 günlük davet kullanıldı. Davetli ilk kez 10 kelimeyi tamamladığında +20 puan; günde en fazla 5 bonus. Günlük sınır dolduktan sonraki ilk tamamlamalar için sonradan bonus verilmez. Yalnızca teste ilk katılırken kabul edilen davet bonus kazandırır.</p>
                    </section>
                <?php endif; ?>
            </div>
            <aside>
                <section class="wg-test-panel">
                    <h2>Nasıl oynanır?</h2>
                    <ol class="wg-test-rules">
                        <li>Gördüğün kelimenin yalnızca bir harfini değiştir. Harflerin yerleri aynı kalsın.</li>
                        <li>Geçerli her yeni kelime +10 puan. Başlangıç kelimesi ve tekrarlar puan getirmez.</li>
                        <li>Günde bir oyun, en fazla 10 yeni kelime. Türkiye saatiyle gece yarısı yeni oyun açılır.</li>
                        <li>Çıkmaza girersen oyunu erken bitirebilirsin. Puanların korunur; 10 kelime tamamlanmadan davet bonusu verilmez.</li>
                    </ol>
                    <details>
                        <summary>Örnek test sözlüğü (<?= count(word_game_test_dictionary()) ?> kelime)</summary>
                        <p>Aşağıdaki test kelimelerine ek olarak, Zemberek'in tanıdığı Türkçe kelimeler ve çekimli biçimler de kabul edilir. Liste dışındaki kelimelerde yalnızca özel ad veya kısaltma olarak tanınan biçimler kabul edilmez; bazı geçerli kelimeler yine tanınmayabilir. I/ı ve İ/i farklı harflerdir. Liste dışındaki kelimelerin kontrolü birkaç saniye sürebilir.</p>
                        <p class="wg-test-dictionary"><?= $escape(implode(' · ', array_keys(word_game_test_dictionary()))) ?></p>
                    </details>
                </section>
                <?php if ($scores): ?>
                    <section class="wg-test-panel">
                        <h2>Test sıralaması</h2>
                        <p class="wg-test-muted">Toplam test puanına göre ilk 20 oyuncu. Toplama davet bonusları dahildir.</p>
                        <table class="wg-test-scores">
                            <thead><tr><th scope="col">Oyuncu</th><th scope="col">Bugün</th><th scope="col">Toplam</th></tr></thead>
                            <tbody>
                            <?php foreach ($scores as $score): ?>
                                <tr><th scope="row"><?= $escape($score['username']) ?></th><td><?= $score['daily_points'] ?></td><td><?= (int)$score['points'] ?></td></tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </section>
                <?php endif; ?>
            </aside>
        </div>
    <?php elseif ($available): ?>
        <section class="wg-test-panel"><h2>Davet gerekiyor</h2><p>Kapalı test için bir yöneticiden veya test katılımcısından davet bağlantısı isteyin.</p></section>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>
