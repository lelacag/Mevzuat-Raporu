<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/nlp_training_lib.php';

$current_user_id = get_current_user_id();
if (!$current_user_id) {
    header('Location: ' . BASE_PATH . '/giris');
    exit;
}
if (!nlp_corrections_can_manage()) {
    header('Location: ' . BASE_PATH . '/index.php');
    exit;
}

nlp_training_ensure_tables();

$flash_ok = $_SESSION['nlp_train_flash_ok'] ?? '';
$flash_err = $_SESSION['nlp_train_flash_err'] ?? '';
unset($_SESSION['nlp_train_flash_ok'], $_SESSION['nlp_train_flash_err']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $_SESSION['nlp_train_flash_err'] = 'Geçersiz istek (CSRF).';
        header('Location: ' . BASE_PATH . '/turkce-nlp-demo/training-admin.php');
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    $result = ['ok' => false, 'error' => 'Bilinmeyen işlem.'];

    if ($action === 'accept' && $id > 0) {
        $result = nlp_training_accept($id, (int) $current_user_id);
        if (!empty($result['ok']) && function_exists('log_admin_action')) {
            log_admin_action('nlp_training_accept', '#' . $id, $current_user_id);
        }
    } elseif ($action === 'reject' && $id > 0) {
        $result = nlp_training_reject($id, (int) $current_user_id);
        if (!empty($result['ok']) && function_exists('log_admin_action')) {
            log_admin_action('nlp_training_reject', '#' . $id, $current_user_id);
        }
    }

    if (!empty($result['ok'])) {
        $_SESSION['nlp_train_flash_ok'] = $result['message'] ?? 'Kaydedildi.';
    } else {
        $_SESSION['nlp_train_flash_err'] = $result['error'] ?? 'İşlem başarısız.';
    }
    $qs = [];
    if (!empty($_POST['q'])) {
        $qs['q'] = (string) $_POST['q'];
    }
    if (!empty($_POST['status_filter'])) {
        $qs['status'] = (string) $_POST['status_filter'];
    }
    $suffix = $qs ? ('?' . http_build_query($qs)) : '';
    header('Location: ' . BASE_PATH . '/turkce-nlp-demo/training-admin.php' . $suffix);
    exit;
}

$q = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? 'pending');
if (!in_array($statusFilter, ['pending', 'accepted', 'rejected', 'all'], true)) {
    $statusFilter = 'pending';
}
$rows = nlp_training_list([
    'q' => $q,
    'status' => $statusFilter === 'all' ? '' : $statusFilter,
]);
$pendingCount = nlp_training_pending_count();
$csrf_token = generate_csrf_token();
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NLP İnceleme</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background:#f5f5f5; color:#222; margin:0; }
        .wrap { max-width: 1280px; margin: 24px auto; background:#fff; padding:24px; border-radius:12px; box-shadow:0 8px 24px rgba(0,0,0,.08); }
        h1 { margin-top:0; }
        .muted { color:#666; font-size:.95rem; }
        .flash { padding:12px 14px; border-radius:8px; margin:12px 0; }
        .ok { background:#e8f7ee; border:1px solid #b7e0c4; color:#14532d; }
        .err { background:#ffe6e6; border:1px solid #f4b0b0; color:#9b1e1e; }
        label { display:block; font-weight:600; margin:10px 0 6px; }
        input[type=text], select { padding:10px; border:1px solid #ccc; border-radius:8px; box-sizing:border-box; font:inherit; }
        .row { display:flex; gap:8px; flex-wrap:wrap; align-items:center; }
        .btn { background:#407b28; color:#fff; border:none; padding:8px 14px; border-radius:8px; cursor:pointer; font-size:.95rem; }
        .btn:hover { background:#1f57d7; }
        .btn-sec { background:#555; }
        .btn-danger { background:#b42318; }
        table { width:100%; border-collapse:collapse; font-size:.95rem; }
        th, td { text-align:left; padding:8px; border-bottom:1px solid #eee; vertical-align:top; }
        .pill { display:inline-block; padding:2px 8px; border-radius:999px; font-size:.8rem; background:#eef2ff; }
        .actions form { display:inline; }
        a { color:#2a6df7; }
        .snippet { color:#555; font-size:.88rem; max-width:360px; }
        .io { font-size:.88rem; max-width:280px; white-space:pre-wrap; word-break:break-word; line-height:1.35; }
        .io-orig { background:#fff7ed; border:1px solid #fed7aa; border-radius:8px; padding:8px; color:#7c2d12; }
        .io-out { background:#ecfdf5; border:1px solid #a7f3d0; border-radius:8px; padding:8px; color:#14532d; }
        .io-empty { color:#999; font-style:italic; }
    </style>
</head>
<body>
<div class="wrap">
    <h1>NLP İnceleme</h1>
    <p class="muted">
        Kullanıcıların onayladığı önerilerden çıkan kelime çiftleri. Sağdaki sütunda NLP’nin ürettiği
        düzeltme çıktısı görünür. Çıktı zaten doğruysa sözlüğe eklemeyin — <strong>Red</strong> yeter.
        Kabul edilenler sözlüğe yazılır ve <code>grammar-corrections*.txt</code> yenilenir.
        Bekleyen: <?= (int) $pendingCount ?>.
        · <a href="<?= htmlspecialchars(BASE_PATH) ?>/turkce-nlp-demo/">Demo</a>
        · <a href="<?= htmlspecialchars(BASE_PATH) ?>/turkce-nlp-demo/corrections-admin.php">Sözlük</a>
        · <a href="<?= htmlspecialchars(BASE_PATH) ?>/admin/index.php">Admin</a>
    </p>

    <?php if ($flash_ok !== ''): ?><div class="flash ok"><?= htmlspecialchars($flash_ok) ?></div><?php endif; ?>
    <?php if ($flash_err !== ''): ?><div class="flash err"><?= htmlspecialchars($flash_err) ?></div><?php endif; ?>

    <form method="get" class="row" style="margin-bottom:12px;">
        <input type="text" name="q" placeholder="Ara…" value="<?= htmlspecialchars($q) ?>" style="max-width:280px;">
        <select name="status">
            <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Bekleyen</option>
            <option value="accepted" <?= $statusFilter === 'accepted' ? 'selected' : '' ?>>Kabul</option>
            <option value="rejected" <?= $statusFilter === 'rejected' ? 'selected' : '' ?>>Red</option>
            <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>Hepsi</option>
        </select>
        <button class="btn" type="submit">Filtrele</button>
    </form>

    <div style="overflow:auto;">
        <table>
            <thead>
                <tr>
                    <th>Hatalı → Doğru</th>
                    <th>Hit</th>
                    <th>Durum</th>
                    <th>Orijinal</th>
                    <th>NLP çıktısı</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="6" class="muted">Kayıt yok.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $row): ?>
                <?php
                    $runOriginal = trim((string) ($row['run_original'] ?? ''));
                    $runSuggestion = trim((string) ($row['run_suggestion'] ?? ''));
                ?>
                <tr>
                    <td>
                        <strong><?= htmlspecialchars((string) $row['from_text']) ?></strong>
                        → <?= htmlspecialchars((string) $row['to_text']) ?>
                        <?php if ($runOriginal === '' && ($row['snippet'] ?? '') !== ''): ?>
                            <div class="snippet"><?= htmlspecialchars((string) $row['snippet']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td><?= (int) $row['hit_count'] ?></td>
                    <td><span class="pill"><?= htmlspecialchars((string) $row['status']) ?></span></td>
                    <td>
                        <?php if ($runOriginal !== ''): ?>
                            <div class="io io-orig"><?= htmlspecialchars($runOriginal) ?></div>
                        <?php else: ?>
                            <span class="io-empty">Yok</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($runSuggestion !== ''): ?>
                            <div class="io io-out"><?= htmlspecialchars($runSuggestion) ?></div>
                        <?php else: ?>
                            <span class="io-empty">Yok</span>
                        <?php endif; ?>
                    </td>
                    <td class="actions">
                        <?php if (($row['status'] ?? '') === 'pending'): ?>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                            <input type="hidden" name="action" value="accept">
                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                            <input type="hidden" name="q" value="<?= htmlspecialchars($q) ?>">
                            <input type="hidden" name="status_filter" value="<?= htmlspecialchars($statusFilter) ?>">
                            <button class="btn" type="submit">Kabul</button>
                        </form>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                            <input type="hidden" name="action" value="reject">
                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                            <input type="hidden" name="q" value="<?= htmlspecialchars($q) ?>">
                            <input type="hidden" name="status_filter" value="<?= htmlspecialchars($statusFilter) ?>">
                            <button class="btn btn-danger" type="submit">Red</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
</body>
</html>
