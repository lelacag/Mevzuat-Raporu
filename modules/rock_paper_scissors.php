<?php

function rps_moves(): array {
    return ['rock' => 'Taş', 'paper' => 'Kâğıt', 'scissors' => 'Makas'];
}

function rps_unread_count(PDO $pdo, int $user_id, string $path): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL AND target_url LIKE ?');
    $stmt->execute([$user_id, $path . '?game=%']);
    return (int)$stmt->fetchColumn();
}

function rps_mark_game_read(PDO $pdo, int $user_id, string $token, string $path): void {
    $stmt = $pdo->prepare('UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL AND target_url = ?');
    $stmt->execute([gmdate('Y-m-d H:i:s'), $user_id, $path . '?game=' . $token]);
}

function rps_validate_move(string $move): void {
    if (!isset(rps_moves()[$move])) {
        throw new DomainException('Taş, kâğıt veya makas seçin.');
    }
}

function rps_validate_token(string $token): void {
    if (!preg_match('/\A[a-f0-9]{64}\z/', $token)) {
        throw new DomainException('Oyun bağlantısı geçersiz.');
    }
}

function rps_outcome(string $first, string $second): int {
    rps_validate_move($first);
    rps_validate_move($second);
    if ($first === $second) {
        return 0;
    }
    return ['rock' => 'scissors', 'paper' => 'rock', 'scissors' => 'paper'][$first] === $second ? 1 : -1;
}

function rps_transaction(PDO $pdo, callable $work) {
    $pdo->beginTransaction();
    try {
        $result = $work();
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function rps_lock(PDO $pdo): string {
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

function rps_notify(PDO $pdo, int $recipient, int $sender, string $text, string $url, bool $email = true): void {
    $stmt = $pdo->prepare("INSERT INTO notifications (user_id, type, text, from_user_id, target_url) VALUES (?, 'system', ?, ?, ?)");
    $stmt->execute([$recipient, $text, $sender, $url]);
    if ($email && defined('MAIL_ENABLED') && MAIL_ENABLED) {
        $stmt = $pdo->prepare("INSERT INTO rps_game_email_queue (user_id, target_url, from_user_id, message, available_at)
            SELECT id, ?, ?, ?, ? FROM users WHERE id = ? AND deleted_at IS NULL AND is_active = 1
            AND email_verified = 1 AND email <> '' AND notify_on_games = 1");
        $stmt->execute([$url, $sender, $text, gmdate('Y-m-d H:i:s'), $recipient]);
    }
}

function rps_create(PDO $pdo, int $challenger, string $username, string $move, string $token, string $path): string {
    rps_validate_move($move);
    rps_validate_token($token);
    $username = ltrim(trim($username), '@');
    if ($username === '' || strlen($username) > 400) {
        throw new DomainException('Bir üyenin kullanıcı adını yazın.');
    }
    $stmt = $pdo->prepare('SELECT id FROM users WHERE username = ? AND deleted_at IS NULL AND is_active = 1');
    $stmt->execute([$username]);
    $recipient = (int)$stmt->fetchColumn();
    return rps_create_for_recipient($pdo, $challenger, $recipient, $move, $token, $path);
}

function rps_create_for_recipient(PDO $pdo, int $challenger, int $recipient, string $move, string $token, string $path, ?string $email = null): string {
    rps_validate_move($move);
    rps_validate_token($token);
    if (!$recipient || $recipient === $challenger) {
        throw new DomainException('Kendinizden farklı, aktif bir üye seçin.');
    }
    return rps_transaction($pdo, function () use ($pdo, $challenger, $recipient, $move, $token, $path, $email) {
        // Lock both accounts in ID order to serialize even opposite-direction invitations.
        $stmt = $pdo->prepare('SELECT id, email, email_verified, suspended_until FROM users WHERE id IN (?, ?) AND deleted_at IS NULL AND is_active = 1 ORDER BY id' . rps_lock($pdo));
        $stmt->execute([$challenger, $recipient]);
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($users) !== 2) {
            throw new DomainException('Oyuncuların hesapları aktif olmalıdır.');
        }
        foreach ($users as $user) {
            if ($user['suspended_until'] !== null && strtotime($user['suspended_until']) > time()) {
                throw new DomainException('Askıya alınmış hesaplarla oyun başlatılamaz.');
            }
            if ($email !== null && (int)$user['id'] === $recipient
                && (!$user['email_verified'] || strtolower(trim((string)$user['email'])) !== $email)) {
                throw new DomainException('Daveti kabul etmek için davet edilen e-posta adresini doğrulamış hesapla giriş yapın.');
            }
        }
        $email_invite = null;
        if ($email !== null) {
            $stmt = $pdo->prepare('SELECT recipient_move, email, expires_at, sent_at FROM rps_email_invites WHERE token = ? AND challenger_id = ?' . rps_lock($pdo));
            $stmt->execute([$token, $challenger]);
            $email_invite = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$email_invite || $email_invite['email'] !== $email || $email_invite['sent_at'] === null) {
                throw new DomainException('E-posta daveti geçersiz.');
            }
        }
        $stmt = $pdo->prepare('SELECT challenger_id, recipient_id FROM rps_games WHERE token = ?' . rps_lock($pdo));
        $stmt->execute([$token]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if ((int)$existing['challenger_id'] === $challenger && (int)$existing['recipient_id'] === $recipient) {
                return $token;
            }
            throw new DomainException('Bu oyun formu kullanılmış. Sayfayı yenileyin.');
        }
        if ($email_invite !== null && $email_invite['expires_at'] <= gmdate('Y-m-d H:i:s')) {
            throw new DomainException('Bu e-posta davetinin süresi doldu.');
        }
        $stmt = $pdo->prepare("SELECT token FROM rps_games WHERE status = 'pending' AND ((challenger_id = ? AND recipient_id = ?) OR (challenger_id = ? AND recipient_id = ?))" . rps_lock($pdo));
        $stmt->execute([$challenger, $recipient, $recipient, $challenger]);
        if ($stmt->fetchColumn() !== false) {
            throw new DomainException('Bu üyeyle zaten bekleyen bir oyununuz var. Aşağıdaki oyunlarınızdan açabilirsiniz.');
        }
        $guest_move = $email_invite['recipient_move'] ?? null;
        if ($guest_move !== null) {
            rps_validate_move($guest_move);
        }
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $pdo->prepare('INSERT INTO rps_games (token, challenger_id, recipient_id, challenger_move, recipient_move, status, created_at, completed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$token, $challenger, $recipient, $move, $guest_move, $guest_move === null ? 'pending' : 'completed', $now, $guest_move === null ? null : $now]);
        $text = $guest_move === null
            ? 'Taş, kâğıt, makas! Sana bir oyun gönderdi. Gizli hamleni seçerek yanıtla.'
            : 'Taş, kâğıt, makas oyununda sonuç hazır.';
        rps_notify($pdo, $recipient, $challenger, $text, $path . '?game=' . $token, $email === null);
        if ($guest_move !== null) {
            rps_notify($pdo, $challenger, $recipient, 'Taş, kâğıt, makas oyununu yanıtladı. Sonucu görmek için oyunu aç.', $path . '?game=' . $token);
        }
        return $token;
    });
}

function rps_respond(PDO $pdo, int $user_id, string $token, string $move, bool $decline, string $path): void {
    rps_validate_token($token);
    if (!$decline) {
        rps_validate_move($move);
    }
    rps_transaction($pdo, function () use ($pdo, $user_id, $token, $move, $decline, $path) {
        $stmt = $pdo->prepare('SELECT * FROM rps_games WHERE token = ? AND recipient_id = ?' . rps_lock($pdo));
        $stmt->execute([$token, $user_id]);
        $game = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$game) {
            throw new DomainException('Bu oyuna yanıt verme yetkiniz yok.');
        }
        if ($game['status'] !== 'pending') {
            throw new DomainException('Bu oyun zaten yanıtlandı. Hamleler değiştirilemez.');
        }
        $stmt = $pdo->prepare('SELECT suspended_until FROM users WHERE id = ? AND deleted_at IS NULL AND is_active = 1');
        $stmt->execute([$user_id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user || ($user['suspended_until'] !== null && strtotime($user['suspended_until']) > time())) {
            throw new DomainException('Yanıt vermek için aktif bir hesap gerekiyor.');
        }
        $stmt = $pdo->prepare('UPDATE rps_games SET recipient_move = ?, status = ?, completed_at = ? WHERE token = ?');
        $stmt->execute([$decline ? null : $move, $decline ? 'declined' : 'completed', gmdate('Y-m-d H:i:s'), $token]);
        $text = $decline
            ? 'Taş, kâğıt, makas oyununu pas geçti. Hamlen gizli kaldı.'
            : 'Taş, kâğıt, makas oyununu yanıtladı. Sonucu görmek için oyunu aç.';
        rps_notify($pdo, (int)$game['challenger_id'], $user_id, $text, $path . '?game=' . $token);
    });
}

function rps_game(PDO $pdo, int $user_id, string $token): array {
    rps_validate_token($token);
    $stmt = $pdo->prepare('SELECT g.*, a.username AS challenger_name, b.username AS recipient_name FROM rps_games g JOIN users a ON a.id = g.challenger_id JOIN users b ON b.id = g.recipient_id WHERE g.token = ? AND (g.challenger_id = ? OR g.recipient_id = ?)');
    $stmt->execute([$token, $user_id, $user_id]);
    $game = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$game) {
        throw new DomainException('Oyun bulunamadı veya bu oyuna erişiminiz yok.');
    }
    if ($game['status'] !== 'completed' && (int)$game['challenger_id'] !== $user_id) {
        $game['challenger_move'] = null;
    }
    return $game;
}

function rps_playable_games(PDO $pdo, int $user_id): array {
    $stmt = $pdo->prepare("SELECT g.token, u.username AS challenger_name
        FROM rps_games g JOIN users u ON u.id = g.challenger_id
        WHERE g.recipient_id = ? AND g.status = 'pending'
        ORDER BY g.created_at, g.token");
    $stmt->execute([$user_id]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function rps_games_page(PDO $pdo, int $user_id, $requested_page): array {
    if (!is_string($requested_page) || !preg_match('/\A[1-9][0-9]{0,8}\z/', $requested_page)) {
        throw new DomainException('Oyun sayfası geçersiz.');
    }
    $from = ' FROM rps_games g JOIN users a ON a.id = g.challenger_id JOIN users b ON b.id = g.recipient_id WHERE g.challenger_id = ? OR g.recipient_id = ?';
    $stmt = $pdo->prepare('SELECT COUNT(*)' . $from);
    $stmt->execute([$user_id, $user_id]);
    $total = (int)$stmt->fetchColumn();
    $page_count = max(1, (int)ceil($total / 5));
    $page = min((int)$requested_page, $page_count);
    $stmt = $pdo->prepare('SELECT g.token, g.status, g.challenger_id, a.username AS challenger_name, b.username AS recipient_name'
        . $from . ' ORDER BY g.created_at DESC, g.token LIMIT 5 OFFSET ?');
    $stmt->bindValue(1, $user_id, PDO::PARAM_INT);
    $stmt->bindValue(2, $user_id, PDO::PARAM_INT);
    $stmt->bindValue(3, ($page - 1) * 5, PDO::PARAM_INT);
    $stmt->execute();
    return ['games' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'page' => $page, 'page_count' => $page_count];
}

function rps_create_email_invite(PDO $pdo, int $challenger, string $email, string $move, string $token, string $path): string {
    rps_validate_move($move);
    rps_validate_token($token);
    $email = strtolower(trim($email));
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new DomainException('Geçerli bir e-posta adresi yazın.');
    }
    if (!defined('MAIL_ENABLED') || !MAIL_ENABLED) {
        throw new DomainException('E-posta gönderimi şu anda kapalı. Kullanıcı adıyla oyun gönderebilirsiniz.');
    }
    rps_transaction($pdo, function () use ($pdo, $challenger, $email, $move, $token) {
        $stmt = $pdo->prepare('SELECT email, suspended_until FROM users WHERE id = ? AND deleted_at IS NULL AND is_active = 1' . rps_lock($pdo));
        $stmt->execute([$challenger]);
        $sender = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$sender || ($sender['suspended_until'] !== null && strtotime($sender['suspended_until']) > time())) {
            throw new DomainException('Davet göndermek için aktif bir hesap gerekiyor.');
        }
        if (strtolower(trim((string)$sender['email'])) === $email) {
            throw new DomainException('Kendinize oyun daveti gönderemezsiniz.');
        }
        $stmt = $pdo->prepare('SELECT challenger_id, email, claim_token, sent_at FROM rps_email_invites WHERE token = ?' . rps_lock($pdo));
        $stmt->execute([$token]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if ((int)$existing['challenger_id'] !== $challenger || $existing['email'] !== $email) {
                throw new DomainException('Bu oyun formu kullanılmış. Sayfayı yenileyin.');
            }
            if ($existing['claim_token'] === null && $existing['sent_at'] === null) {
                $stmt = $pdo->prepare('UPDATE rps_email_invites SET claim_token = ? WHERE token = ?');
                $stmt->execute([bin2hex(random_bytes(32)), $token]);
            }
            return;
        }
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $pdo->prepare("SELECT i.token FROM rps_email_invites i LEFT JOIN rps_games g ON g.token = i.token WHERE i.challenger_id = ? AND i.email = ? AND i.expires_at > ? AND (g.token IS NULL OR g.status = 'pending')" . rps_lock($pdo));
        $stmt->execute([$challenger, $email, $now]);
        if ($stmt->fetchColumn() !== false) {
            throw new DomainException('Bu adrese zaten bekleyen bir davetiniz var. Aşağıdaki e-posta davetlerinden açabilirsiniz.');
        }
        $stmt = $pdo->prepare('INSERT INTO rps_email_invites (token, claim_token, challenger_id, email, challenger_move, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$token, bin2hex(random_bytes(32)), $challenger, $email, $move, $now, gmdate('Y-m-d H:i:s', time() + 14 * 86400)]);
    });
    // Keep an unsent invitation for retry, and serialize delivery of the same form.
    rps_transaction($pdo, function () use ($pdo, $challenger, $token, $path) {
        $stmt = $pdo->prepare('SELECT i.*, u.username FROM rps_email_invites i JOIN users u ON u.id = i.challenger_id WHERE i.token = ? AND i.challenger_id = ?' . rps_lock($pdo));
        $stmt->execute([$token, $challenger]);
        $invite = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$invite || $invite['expires_at'] <= gmdate('Y-m-d H:i:s')) {
            throw new DomainException('Davetin süresi doldu. Yeni bir davet oluşturun.');
        }
        if ($invite['sent_at'] !== null) {
            return;
        }
        $stmt = $pdo->prepare('SELECT notify_on_games FROM users WHERE LOWER(email) = ? AND deleted_at IS NULL');
        $stmt->execute([$invite['email']]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $member) {
            if (!$member['notify_on_games']) {
                throw new DomainException('Bu adrese e-posta daveti gönderilemiyor. Üye ise kullanıcı adıyla oyun gönderebilirsiniz.');
            }
        }
        $subject = SITE_NAME . ' - Taş, kâğıt, makas daveti';
        $body = '@' . $invite['username'] . " seni taş, kâğıt, makas oynamaya davet ediyor.\n\n"
            . full_url($path . '?invite=' . ($invite['claim_token'] ?? $token)) . "\n\n"
            . "Üye olmadan gizli hamleni seçebilirsin. Sonucu görmek için davet edilen e-posta adresinle kayıt ol, e-postanı doğrula ve giriş yaptıktan sonra bu bağlantıyı yeniden aç.\n\n"
            . "Hamlen kilitlenir; kayıt olurken değişmez. Bağlantı 14 gün geçerlidir.\n\n"
            . "Bu oyun üyelik puanlarını veya premium haklarını etkilemez.\n\n"
            . 'Üyeler için oyun e-postalarını kapatma: ' . full_url((defined('BASE_PATH') ? BASE_PATH : '') . '/profil/duzenle/tab/bildirimler');
        if (!send_email($invite['email'], $subject, $body)) {
            error_log('rps email invitation delivery failed');
            throw new DomainException('E-posta gönderilemedi. Hamlen kaydedildi; aynı formu yeniden göndererek tekrar deneyebilirsin.');
        }
        $stmt = $pdo->prepare('UPDATE rps_email_invites SET sent_at = ? WHERE token = ?');
        $stmt->execute([gmdate('Y-m-d H:i:s'), $token]);
    });
    return $token;
}

function rps_email_invite(PDO $pdo, int $user_id, string $token): array {
    rps_validate_token($token);
    $stmt = $pdo->prepare('SELECT i.token, i.challenger_id, i.email, i.expires_at, i.sent_at,
        CASE WHEN i.challenger_id = ? THEN i.challenger_move ELSE NULL END AS challenger_move,
        CASE WHEN i.recipient_move IS NULL THEN 0 ELSE 1 END AS guest_played,
        u.username AS challenger_name, g.token AS game_token
        FROM rps_email_invites i JOIN users u ON u.id = i.challenger_id LEFT JOIN rps_games g ON g.token = i.token
        WHERE (i.token = ? AND (i.challenger_id = ? OR i.claim_token IS NULL)) OR i.claim_token = ?');
    $stmt->execute([$user_id, $token, $user_id, $token]);
    $invite = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$invite) {
        throw new DomainException('E-posta daveti bulunamadı.');
    }
    if ((int)$invite['challenger_id'] !== $user_id) {
        $stmt = $pdo->prepare('SELECT email, email_verified FROM users WHERE id = ? AND deleted_at IS NULL AND is_active = 1');
        $stmt->execute([$user_id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user || !$user['email_verified'] || strtolower(trim((string)$user['email'])) !== $invite['email'] || $invite['sent_at'] === null) {
            throw new DomainException('Bu daveti açmak için davet edilen e-posta adresini doğrulamış hesapla giriş yapın.');
        }
    }
    if ($invite['game_token'] === null && $invite['expires_at'] <= gmdate('Y-m-d H:i:s')) {
        throw new DomainException('Bu e-posta davetinin süresi doldu. Yeni bir davet isteyin.');
    }
    $invite['link_token'] = $token;
    return $invite;
}

function rps_accept_email_invite(PDO $pdo, int $user_id, string $token, string $path): string {
    $invite = rps_email_invite($pdo, $user_id, $token);
    if ((int)$invite['challenger_id'] === $user_id) {
        throw new DomainException('Kendi davetinizi kabul edemezsiniz.');
    }
    $stmt = $pdo->prepare('SELECT challenger_move FROM rps_email_invites WHERE token = ?');
    $stmt->execute([$invite['token']]);
    return rps_create_for_recipient($pdo, (int)$invite['challenger_id'], $user_id, $stmt->fetchColumn(), $invite['token'], $path, $invite['email']);
}

function rps_guest_invite(PDO $pdo, string $token): array {
    rps_validate_token($token);
    $stmt = $pdo->prepare('SELECT i.claim_token AS token, i.recipient_move, i.expires_at, u.username AS challenger_name,
        CASE WHEN g.token IS NULL THEN 0 ELSE 1 END AS accepted
        FROM rps_email_invites i JOIN users u ON u.id = i.challenger_id
        LEFT JOIN rps_games g ON g.token = i.token WHERE i.claim_token = ? AND i.sent_at IS NOT NULL');
    $stmt->execute([$token]);
    $invite = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$invite || (!$invite['accepted'] && $invite['expires_at'] <= gmdate('Y-m-d H:i:s'))) {
        throw new DomainException('Davet bulunamadı veya süresi doldu.');
    }
    return $invite;
}

function rps_guest_move(PDO $pdo, string $token, string $move): void {
    rps_validate_token($token);
    rps_validate_move($move);
    rps_transaction($pdo, function () use ($pdo, $token, $move) {
        $stmt = $pdo->prepare('SELECT token, recipient_move, expires_at FROM rps_email_invites WHERE claim_token = ? AND sent_at IS NOT NULL' . rps_lock($pdo));
        $stmt->execute([$token]);
        $invite = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$invite || $invite['expires_at'] <= gmdate('Y-m-d H:i:s')) {
            throw new DomainException('Davet bulunamadı veya süresi doldu.');
        }
        $stmt = $pdo->prepare('SELECT token FROM rps_games WHERE token = ?');
        $stmt->execute([$invite['token']]);
        if ($stmt->fetchColumn() !== false) {
            throw new DomainException('Bu oyun zaten kabul edildi. Sonucu görmek için giriş yapın.');
        }
        if ($invite['recipient_move'] !== null) {
            if ($invite['recipient_move'] === $move) {
                return;
            }
            throw new DomainException('Hamlen zaten kilitlendi ve değiştirilemez. Sonucu görmek için kayıt ol veya giriş yap.');
        }
        $stmt = $pdo->prepare('UPDATE rps_email_invites SET recipient_move = ? WHERE token = ?');
        $stmt->execute([$move, $invite['token']]);
    });
}

function rps_deliver_game_emails(PDO $pdo, ?string $url = null): array {
    $stats = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
    if (!defined('MAIL_ENABLED') || !MAIL_ENABLED) {
        return $stats;
    }
    $stmt = $pdo->prepare('SELECT user_id, target_url FROM rps_game_email_queue WHERE available_at <= ?'
        . ($url !== null ? ' AND target_url = ?' : '') . ' ORDER BY available_at LIMIT 30');
    $stmt->execute($url !== null ? [gmdate('Y-m-d H:i:s'), $url] : [gmdate('Y-m-d H:i:s')]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $key) {
        $result = rps_transaction($pdo, function () use ($pdo, $key) {
            $params = [$key['user_id'], $key['target_url']];
            $stmt = $pdo->prepare('SELECT * FROM rps_game_email_queue WHERE user_id = ? AND target_url = ? AND available_at <= ?' . rps_lock($pdo));
            $stmt->execute([...$params, gmdate('Y-m-d H:i:s')]);
            $job = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$job) {
                return 'skipped';
            }
            $stmt = $pdo->prepare('SELECT u.email, sender.username AS sender_name FROM users u JOIN users sender ON sender.id = ?
                WHERE u.id = ? AND u.deleted_at IS NULL AND u.is_active = 1
                AND u.email_verified = 1 AND u.email <> \'\' AND u.notify_on_games = 1');
            $stmt->execute([$job['from_user_id'], $key['user_id']]);
            $recipient = $stmt->fetch(PDO::FETCH_ASSOC);
            $result = 'skipped';
            if ($recipient) {
                $settings_url = full_url((defined('BASE_PATH') ? BASE_PATH : '') . '/profil/duzenle/tab/bildirimler');
                $body = '@' . $recipient['sender_name'] . "\n\n" . $job['message'] . "\n\n"
                    . full_url($job['target_url']) . "\n\nE-posta bildirim tercihleri: " . $settings_url;
                $sent = send_email($recipient['email'], SITE_NAME . ' - Taş, kâğıt, makas', $body);
                $result = $sent ? 'sent' : 'failed';
                if (!$sent) {
                    $attempts = (int)$job['attempts'] + 1;
                    error_log('rps notification email failed (attempt ' . $attempts . '/3)');
                    if ($attempts < 3) {
                        $stmt = $pdo->prepare('UPDATE rps_game_email_queue SET attempts = ?, available_at = ? WHERE user_id = ? AND target_url = ?');
                        $stmt->execute([$attempts, gmdate('Y-m-d H:i:s', time() + 600), ...$params]);
                        return $result;
                    }
                }
            }
            $stmt = $pdo->prepare('DELETE FROM rps_game_email_queue WHERE user_id = ? AND target_url = ?');
            $stmt->execute($params);
            return $result;
        });
        $stats[$result]++;
    }
    return $stats;
}
