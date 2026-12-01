<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

$user_id = get_current_user_id();
$slug = $_GET['slug'] ?? '';
$token = $_GET['token'] ?? null;

if (!$slug) {
    header('Location: ' . BASE_PATH . '/topluluklar');
    exit;
}

$pdo = db_connect();
$group_stmt = $pdo->prepare("SELECT * FROM groups_table WHERE slug = ? LIMIT 1");
$group_stmt->execute([$slug]);
$group = $group_stmt->fetch(PDO::FETCH_ASSOC);
if (!$group) {
    $_SESSION['flash_error'] = 'Grup bulunamadı.';
    header('Location: ' . BASE_PATH . '/topluluklar');
    exit;
}

function translate_group_invite_status(string $status): string {
    switch ($status) {
        case 'pending':
            return 'Beklemede';
        case 'accepted':
            return 'Kabul edildi';
        case 'expired':
            return 'Süresi doldu';
        case 'revoked':
            return 'Geri çekildi';
        default:
            return $status;
    }
}

ensure_group_invites_table();

$membership_check = false;
if ($user_id) {
    $membership_check = is_group_member((int)$group['id'], $user_id);
}

$invite_sent = false;
$errors = [];
$success_message = '';
$target_username = '';
$target_email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$user_id) {
        header('Location: ' . BASE_PATH . '/g/' . urlencode($slug));
        exit;
    }

    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Geçersiz istek.';
    } elseif (!$membership_check) {
        $errors[] = 'Yalnızca grup üyeleri davet gönderebilir.';
    } else {
        $target_username = trim($_POST['target_username'] ?? '');
        $target_username = ltrim($target_username, '@');
        $target_email = trim(mb_strtolower($_POST['target_email'] ?? ''));
        $target_user = null;

        if ($target_username !== '' && $target_email !== '') {
            $errors[] = 'Lütfen kullanıcı adı veya e-posta adresinden yalnızca birini girin.';
        }

        if ($target_username !== '' && $target_email === '') {
            $target_user = get_user_by_username($target_username);
            if (!$target_user) {
                $errors[] = 'Kullanıcı bulunamadı.';
            }
        }

        if ($target_username === '' && $target_email === '') {
            $errors[] = 'Lütfen kullanıcı adı veya e-posta girin.';
        }

        if ($target_email !== '' && !filter_var($target_email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Geçerli bir e-posta girin.';
        }

        if (empty($errors)) {
            if ($target_user && is_group_member((int)$group['id'], (int)$target_user['id'])) {
                $errors[] = 'Bu kullanıcı zaten grupta.';
            }
            if ($target_email !== '') {
                $stmt = $pdo->prepare('SELECT 1 FROM group_members WHERE group_id = ? AND user_id = (SELECT id FROM users WHERE LOWER(email) = ? LIMIT 1) LIMIT 1');
                $stmt->execute([$group['id'], $target_email]);
                if ($stmt->fetchColumn()) {
                    $errors[] = 'Bu e-posta gruba zaten kayıtlı.';
                }
            }
        }

        if (empty($errors)) {
            $token = bin2hex(random_bytes(32));
            $expires_at = date('Y-m-d H:i:s', strtotime('+14 days'));
            $invite_email = null;
            $invited_user_id = null;

            if ($target_user) {
                $invited_user_id = $target_user['id'];
                $invite_email = $target_user['email'] ?? null;
            } elseif ($target_email !== '') {
                $invite_email = $target_email;
            }

            try {
                $dup_stmt = $pdo->prepare("SELECT 1 FROM group_invites WHERE group_id = ? AND status = 'pending' AND (invited_user_id = ? OR invite_email = ?) LIMIT 1");
                $dup_stmt->execute([$group['id'], $invited_user_id, $invite_email]);
                if ($dup_stmt->fetchColumn()) {
                    $errors[] = 'Bu kullanıcıya veya e-postaya zaten bekleyen bir davet gönderilmiş.';
                } else {
                    $ins = $pdo->prepare("INSERT INTO group_invites (group_id, invited_by_user_id, invited_user_id, invite_email, invite_token, status, expires_at) VALUES (?, ?, ?, ?, ?, 'pending', ?)");
                    $ins->execute([$group['id'], $user_id, $invited_user_id, $invite_email, $token, $expires_at]);

                    $invite_url = full_url(group_invite_url($group['slug'], $token));
                    if ($target_user) {
                        send_group_invite_notification((int)$target_user['id'], $user_id, $group, $invite_url);
                    } else {
                        send_group_invite_email($invite_email, $group, $invite_url);
                    }
                    $success_message = 'Davet gönderildi.';
                    $invite_sent = true;
                }
            } catch (Exception $e) {
                error_log('group_invite create error: ' . $e->getMessage());
                $errors[] = 'Davet oluşturulurken bir hata oluştu.';
            }
        }
    }
}

// If accessing by token and not POST, attempt acceptance flow
if ($token && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $stmt = $pdo->prepare("SELECT * FROM group_invites WHERE group_id = ? AND invite_token = ? LIMIT 1");
        $stmt->execute([$group['id'], $token]);
        $invite = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$invite) {
            $_SESSION['flash_error'] = 'Geçersiz veya süresi dolmuş davet.';
            header('Location: ' . BASE_PATH . '/g/' . urlencode($slug));
            exit;
        }
        if ($invite['status'] !== 'pending') {
            $_SESSION['flash_error'] = 'Bu davet artık kullanılamıyor.';
            header('Location: ' . BASE_PATH . '/g/' . urlencode($slug));
            exit;
        }
        if (!empty($invite['expires_at']) && strtotime($invite['expires_at']) < time()) {
            $pdo->prepare("UPDATE group_invites SET status = 'expired' WHERE id = ?")->execute([$invite['id']]);
            $_SESSION['flash_error'] = 'Davetin süresi doldu.';
            header('Location: ' . BASE_PATH . '/g/' . urlencode($slug));
            exit;
        }

        if (!$user_id) {
            $_SESSION['invite_token_to_accept'] = $token;
            header('Location: ' . BASE_PATH . '/giris');
            exit;
        }

        $target_match = false;
        if (!empty($invite['invited_user_id']) && (int)$invite['invited_user_id'] === (int)$user_id) {
            $target_match = true;
        }
        if (!empty($invite['invite_email']) && !empty(get_user($user_id)['email']) && strtolower(get_user($user_id)['email']) === strtolower($invite['invite_email'])) {
            $target_match = true;
        }

        if (!$target_match) {
            $_SESSION['flash_error'] = 'Bu daveti kabul etmeye yetkiniz yok.';
            header('Location: ' . BASE_PATH . '/g/' . urlencode($slug));
            exit;
        }

        if (!is_group_member((int)$group['id'], $user_id)) {
            $pdo->prepare("INSERT INTO group_members (group_id, user_id, role) VALUES (?, ?, 'member')")->execute([$group['id'], $user_id]);
        }
        $pdo->prepare("UPDATE group_invites SET status = 'accepted', accepted_at = NOW() WHERE id = ?")->execute([$invite['id']]);
        $_SESSION['flash'] = 'Davet kabul edildi. Gruba eklendiniz.';
        header('Location: ' . BASE_PATH . '/g/' . urlencode($slug));
        exit;
    } catch (Exception $e) {
        error_log('group_invite accept error: ' . $e->getMessage());
        $_SESSION['flash_error'] = 'Davet kabul edilirken bir hata oluştu.';
        header('Location: ' . BASE_PATH . '/g/' . urlencode($slug));
        exit;
    }
}

$csrf_token = generate_csrf_token();
$pending_invites = [];
if ($membership_check) {
    $stmt = $pdo->prepare("SELECT gi.*, u.username AS invited_username FROM group_invites gi LEFT JOIN users u ON gi.invited_user_id = u.id WHERE gi.group_id = ? ORDER BY gi.created_at DESC LIMIT 100");
    $stmt->execute([$group['id']]);
    $pending_invites = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$group_invite_css_path = __DIR__ . '/assets/css/group-invite.css';
$group_invite_css_ver = file_exists($group_invite_css_path) ? filemtime($group_invite_css_path) : time();
$extra_head = '<link rel="stylesheet" href="' . BASE_PATH . '/assets/css/group-invite.css?v=' . $group_invite_css_ver . '">';

require_once __DIR__ . '/includes/header.php';
?>
<div class="main-container single-column">
    <main class="content-area group-invite-content">
        <section class="group-invite-hero">
            <a class="group-invite-back" href="<?= htmlspecialchars(group_url($group['slug']), ENT_QUOTES, 'UTF-8') ?>">← <?= htmlspecialchars($group['name']) ?> grubuna dön</a>
            <p class="group-invite-eyebrow">GRUP DAVETİ</p>
            <h1><?= htmlspecialchars($group['name']) ?> grubuna yeni üyeler davet et</h1>
            <p>Topluluğunuzu büyütün; arkadaşlarınızı kullanıcı adıyla veya e-posta adresiyle davet edin.</p>
        </section>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger group-invite-alert" role="alert">
                <?php foreach ($errors as $error): ?>
                    <p><?= htmlspecialchars($error) ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($success_message): ?>
            <div class="alert alert-success group-invite-alert" role="status"><?= htmlspecialchars($success_message) ?></div>
        <?php endif; ?>

        <?php if (!$user_id): ?>
            <section class="group-invite-card group-invite-gate">
                <span class="group-invite-icon" aria-hidden="true">✉</span>
                <div>
                    <h2>Davete başlamak için giriş yapın</h2>
                    <p>Giriş yaptıktan sonra bu gruba katılabilecek kişilere davet gönderebilirsiniz.</p>
                    <a class="group-invite-button" href="<?= htmlspecialchars(BASE_PATH . '/giris', ENT_QUOTES, 'UTF-8') ?>">Giriş yap</a>
                </div>
            </section>
        <?php elseif (!$membership_check): ?>
            <section class="group-invite-card group-invite-gate">
                <span class="group-invite-icon" aria-hidden="true">◎</span>
                <div>
                    <h2>Davet göndermek için üye olmalısınız</h2>
                    <p>Bu gruba katıldıktan sonra arkadaşlarınızı da topluluğa davet edebilirsiniz.</p>
                    <a class="group-invite-button group-invite-button-secondary" href="<?= htmlspecialchars(group_url($group['slug']), ENT_QUOTES, 'UTF-8') ?>">Gruba göz at</a>
                </div>
            </section>
        <?php else: ?>
            <form method="POST" class="group-invite-card group-invite-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                <div class="group-invite-card-heading">
                    <span class="group-invite-icon" aria-hidden="true">＋</span>
                    <div>
                        <h2>Birini davet et</h2>
                        <p>Kullanıcı adı ya da e-posta adresiyle davet gönderin.</p>
                    </div>
                </div>
                <div class="group-invite-fields">
                    <div class="form-group">
                        <label for="target_username">Kullanıcı adı</label>
                        <input id="target_username" type="text" name="target_username" class="input-full" placeholder="@kullaniciadi" autocomplete="username" aria-describedby="group-invite-username-help" value="<?= htmlspecialchars($target_username, ENT_QUOTES, 'UTF-8') ?>">
                        <small id="group-invite-username-help">Mevzuat Raporu hesabı olan birini davet edin.</small>
                    </div>
                    <div class="group-invite-or" aria-hidden="true"><span>veya</span></div>
                    <div class="form-group">
                        <label for="target_email">E-posta adresi</label>
                        <input id="target_email" type="email" name="target_email" class="input-full" placeholder="ornek@ornek.com" autocomplete="email" aria-describedby="group-invite-email-help" value="<?= htmlspecialchars($target_email, ENT_QUOTES, 'UTF-8') ?>">
                        <small id="group-invite-email-help">Hesabı olmayan kişiye e-posta daveti gönderin.</small>
                    </div>
                </div>
                <div class="group-invite-form-footer">
                    <p>Davet bağlantıları 14 gün geçerlidir.</p>
                    <button type="submit" class="group-invite-button">Daveti gönder <span aria-hidden="true">→</span></button>
                </div>
            </form>

            <section class="group-invite-card group-invite-history">
                <div class="group-invite-history-heading">
                    <div>
                        <h2>Davet geçmişi</h2>
                        <p>Bu grup için gönderilen son davetler</p>
                    </div>
                    <?php if (!empty($pending_invites)): ?>
                        <span class="group-invite-count"><?= count($pending_invites) ?></span>
                    <?php endif; ?>
                </div>
                <?php if (!empty($pending_invites)): ?>
                    <div class="group-invite-table-wrap">
                        <table class="table table-full group-invite-table">
                            <thead>
                                <tr>
                                    <th scope="col">Kullanıcı / E-posta</th>
                                    <th scope="col">Durum</th>
                                    <th scope="col">Tarih</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($pending_invites as $invite): ?>
                                    <tr>
                                        <td>
                                            <?php if (!empty($invite['invited_username'])): ?>
                                                @<?= htmlspecialchars($invite['invited_username']) ?>
                                            <?php else: ?>
                                                <?= htmlspecialchars($invite['invite_email'] ?? 'E-posta daveti') ?>
                                            <?php endif; ?>
                                        </td>
                                        <td><span class="group-invite-status"><?= htmlspecialchars(translate_group_invite_status($invite['status'])) ?></span></td>
                                        <td><?= htmlspecialchars(date('d.m.Y', strtotime($invite['created_at']))) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="group-invite-empty">Henüz davet gönderilmemiş. İlk davetinizi yukarıdan gönderebilirsiniz.</p>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </main>
</div>
<?php require_once __DIR__ . '/includes/footer.php';
