<?php /* EN + TR comments used. */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/lang.php';
require_once __DIR__ . '/includes/cookie-notice-handler.php';

$extra_head = "\n    <link rel=\"stylesheet\" href=\"/assets/landing.css\">"
    . "\n    <link rel=\"stylesheet\" href=\"/assets/css/captcha.css\">";
$extra_body_classes = ['login-page'];

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF protection.
    // When reject_cookies is set, session-stored CSRF tokens may not be available.
    // In that case, fall back to Origin/Referer header validation (same-site check).
    $reject_cookies_post = !empty($_POST['reject_cookies']) || (isset($_GET['reject_cookies']) && $_GET['reject_cookies'] == '1');
    if (!$reject_cookies_post) {
        // Normal session-based CSRF check
        if (!isset($_POST['csrf_token']) || !verify_csrf_token($_POST['csrf_token'])) {
            $errors[] = 'Invalid request. Please try again.';
        }
    } else {
        // Cookie-less flow: verify Origin or Referer is our own domain
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $referer = $_SERVER['HTTP_REFERER'] ?? '';
        $allowed_host = $_SERVER['HTTP_HOST'] ?? '';
        $origin_ok = false;
        if (!empty($origin)) {
            $parsed = parse_url($origin);
            $origin_ok = isset($parsed['host']) && $parsed['host'] === $allowed_host;
        } elseif (!empty($referer)) {
            $parsed = parse_url($referer);
            $origin_ok = isset($parsed['host']) && $parsed['host'] === $allowed_host;
        }
        if (!$origin_ok) {
            $errors[] = 'Invalid request origin. Please try again.';
        }
    }
    if (!empty($errors)) {
        // don't process further if CSRF failed
    } else {
        // Keep raw login id (email may contain characters htmlspecialchars would encode).
        $username = trim((string)($_POST['username'] ?? ''));
        $password = $_POST['password'] ?? '';

        if ($username === '' || $password === '') {
            $errors[] = 'Kullanıcı adı/e-posta ve şifre zorunlu.';
        } else {
            $result = login($username, $password);
            if ($result === true) {
                $_SESSION['username'] = $username;

                // If maintenance mode is on, only allow admin accounts to finish login.
                if (function_exists('is_maintenance_mode') && is_maintenance_mode() && !is_admin()) {
                    // force logout
                    session_unset();
                    session_destroy();
                    $errors[] = 'Bakım sırasında yalnızca yönetim girişi yapılabilir.';
                } else {
                    // If the user explicitly chose to reject cookies, create a URL-session
                    // so they can remain logged in without accepting cookies.
                    if (!empty($_POST['reject_cookies'])) {
                        // try to resolve user id
                        $user_id = $_SESSION['user_id'] ?? null;
                        if (!$user_id) {
                            $stmt = query("SELECT id FROM users WHERE username = ? LIMIT 1", [$username]);
                            $row = $stmt->fetch(PDO::FETCH_ASSOC);
                            $user_id = $row['id'] ?? null;
                        }
                        if ($user_id) {
                            // Prefer stateless signed token for no-cookie login
                            try {
                                $sid = create_stateless_url_token($user_id);
                                if ($sid) {
                                    $url = BASE_PATH . '/anasayfa?sid=' . htmlspecialchars($sid, ENT_QUOTES, 'UTF-8');
                                    echo "<!doctype html><html><head><meta charset=\"utf-8\"><title>Redirecting…</title>";
                                    echo "<meta http-equiv=\"refresh\" content=\"0;url={$url}\">";
                                    echo "</head><body style=\"font-family:Arial,sans-serif;line-height:1.6;\">";
                                    echo "<p>Login successful. If you are not redirected automatically, <a href=\"{$url}\">click here</a>.</p>";
                                    echo "</body></html>";
                                    exit;
                                }
                            } catch (Exception $e) {
                                error_log('Stateless URL token creation failed during login.php: ' . $e->getMessage());
                            }
                            // Fallback to DB-backed token
                            try {
                                $sid2 = create_url_session($user_id);
                                if ($sid2) {
                                    $url = BASE_PATH . '/anasayfa?sid=' . htmlspecialchars($sid2, ENT_QUOTES, 'UTF-8');
                                    echo "<!doctype html><html><head><meta charset=\"utf-8\"><title>Redirecting…</title>";
                                    echo "<meta http-equiv=\"refresh\" content=\"0;url={$url}\">";
                                    echo "</head><body style=\"font-family:Arial,sans-serif;line-height:1.6;\">";
                                    echo "<p>Login successful. If you are not redirected automatically, <a href=\"{$url}\">click here</a>.</p>";
                                    echo "</body></html>";
                                    exit;
                                }
                            } catch (Exception $e) {
                                error_log('DB URL session creation failed during login.php: ' . $e->getMessage());
                            }
                        }
                    }

                    // Check if user needs to set birthday
                    $user_id = get_current_user_id();
                    $user = get_user($user_id);
                if (empty($user['birthday'])) {
                    header('Location: ' . BASE_PATH . '/set_birthday.php');
                    exit;
                }
                
                // Check if user is under 16
                if (!empty($user['birthday'])) {
                    $birth_date = new DateTime($user['birthday']);
                    $today = new DateTime();
                    $age = $today->diff($birth_date)->y;
                    
                    if ($age < 16) {
                        header('Location: ' . BASE_PATH . '/underage.php');
                        exit;
                    }
                }

                if (!empty($_SESSION['invite_token_to_accept'])) {
                    $invite_token = $_SESSION['invite_token_to_accept'];
                    unset($_SESSION['invite_token_to_accept']);
                    try {
                        $stmt = query(
                            "SELECT g.slug, gi.invite_token FROM group_invites gi JOIN groups_table g ON gi.group_id = g.id WHERE gi.invite_token = ? AND gi.status = 'pending' AND (gi.expires_at IS NULL OR gi.expires_at > NOW()) LIMIT 1",
                            [$invite_token]
                        );
                        $invite_row = $stmt->fetch(PDO::FETCH_ASSOC);
                        if ($invite_row) {
                            header('Location: ' . full_url(group_invite_url($invite_row['slug'], $invite_row['invite_token'])));
                            exit;
                        }
                    } catch (Exception $e) {
                        error_log('Invite redirect after login failed: ' . $e->getMessage());
                    }
                }

                // Always redirect to clean homepage URL after login.
                header('Location: ' . BASE_PATH . '/anasayfa');
                exit;
            }
        } elseif (is_array($result) && isset($result['error'])) {
            if ($result['error'] === 'too_many_attempts') {
                $mins = max(1, (int)ceil(((int)($result['retry_after'] ?? LOGIN_LOCKOUT_TIME)) / 60));
                $errors[] = 'Çok fazla başarısız giriş denemesi. Lütfen yaklaşık ' . $mins . ' dakika sonra tekrar deneyin. Doğru şifre ile giriş yaparsanız kilit hemen açılır.';
            } elseif ($result['error'] === 'email_not_verified') {
                $errors[] = 'E-posta adresinizi doğrulamanız gerekiyor. Lütfen e-postanızı kontrol edin. / You need to verify your email address. Please check your email.';
            } elseif ($result['error'] === 'account_deleted') {
                $errors[] = 'Bu hesap silinmiş. / This account has been deleted.';
            }
        } else {
            $errors[] = 'Kullanıcı adı/e-posta veya şifre hatalı. Birkaç yanlış denemeden sonra geçici kilit uygulanır; doğru şifre kiliti kaldırır.';
        }
        }
    }
}

require_once __DIR__ . '/includes/landing_header.php';
?>

<style nonce="<?= htmlspecialchars($csp_nonce, ENT_QUOTES, 'UTF-8') ?>">
    body.login-page {
        background-color: #f9f9f9;
        display: flex;
        flex-direction: column;
        min-height: 100vh;
    }
    .login-page .content-container {
        width: auto;
        margin: 0 auto;
    }
    .login-page .content-item {
        width: auto !important;
        float: none !important;
        margin: 0 auto;
    }
    .login-page .content-section {
        display: flex;
        justify-content: center;
        align-items: center;
        padding-top: 0;
    }
    .login-page .login-card {
        max-width: 460px;
        width: 100%;
        text-align: left;
        background: #fff;
        padding: 1.25rem;
        border-radius: 8px;
        box-shadow: 0 2px 8px rgba(0,0,0,0.1);
    }
    .login-page .main-heading {
        text-align: center;
    }
    .login-page .form-group {
        margin-bottom: 0.7rem;
        display: flex;
        flex-direction: column;
    }
    .login-page .form-group label {
        margin-bottom: 0.3rem;
        font-weight: 500;
    }
    .login-page .form-group input[type="text"],
    .login-page .form-group input[type="password"] {
        width: 100%;
        padding: 0.45rem 0.6rem;
        box-sizing: border-box;
    }
    .login-page .form-group button {
        display: block;
        margin: 0 auto;
        padding: 0.55rem 1.2rem;
        min-height: 36px;
    }
    .login-page .login-card .btn-primary {
        background: #2e7d32;
        border-color: #1b5e20;
        box-shadow: none;
        text-shadow: none;
    }
    .login-page .login-card .btn-primary:hover {
        background: #256729;
        border-color: #174d1b;
    }
    .login-page .form-links {
        text-align: center;
        margin-top: 0.7rem;
        font-size: 14px;
    }
    .login-page .form-links p {
        margin: 0.25rem 0;
    }
</style>

<main id="site-content" class="content-section" tabindex="-1">
    <div class="content-container">
        <div class="content-item login-card">
            <div class="main-heading">
                <h1>Giriş Yap</h1>
            </div>

            <div class="form-section">
                <?php if (!empty($errors)): ?>
                    <div id="login-errors" class="form-alert form-alert-error" role="alert" tabindex="-1" autofocus>
                        <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?= htmlspecialchars($error) ?></li>
                        <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <form method="POST"<?= !empty($errors) ? ' aria-describedby="login-errors"' : '' ?>>
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">

                    <div class="form-group">
                        <label for="username">Kullanıcı adı veya e-posta</label>
                        <input type="text" id="username" name="username" required autocomplete="username"<?= !empty($errors) ? ' aria-describedby="login-errors"' : '' ?> value="<?= htmlspecialchars((string)($_POST['username'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>

                    <div class="form-group">
                        <label for="password">Şifre</label>
                        <input type="password" id="password" name="password" required autocomplete="current-password"<?= !empty($errors) ? ' aria-describedby="login-errors"' : '' ?>>
                    </div>

                    <?php if (!empty($_GET['reject_cookies'])): ?>
                        <input type="hidden" name="reject_cookies" value="1">
                        <div class="info-note">Bu oturum için çerez kullanmadan siteyi kullanmayı seçtiniz.</div>
                    <?php endif; ?>

                    <div class="form-group">
                        <button type="submit" class="btn btn-primary">Giriş Yap</button>
                    </div>
                </form>

                <div class="form-links">
                    <p>Hesabın yok mu? <a href="<?= BASE_PATH ?>/kayit">Kayıt ol.</a></p>
                    <p><a href="<?= BASE_PATH ?>/sifremi-unuttum">Şifremi unuttum</a></p>
                </div>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
