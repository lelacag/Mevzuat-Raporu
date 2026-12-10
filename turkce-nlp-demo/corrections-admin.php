<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/nlp_corrections_lib.php';

$current_user_id = get_current_user_id();
if (!$current_user_id) {
    header('Location: ' . BASE_PATH . '/giris');
    exit;
}
if (!nlp_corrections_can_manage()) {
    header('Location: ' . BASE_PATH . '/index.php');
    exit;
}

nlp_corrections_ensure_table();

$flash_ok = $_SESSION['nlp_flash_ok'] ?? '';
$flash_err = $_SESSION['nlp_flash_err'] ?? '';
unset($_SESSION['nlp_flash_ok'], $_SESSION['nlp_flash_err']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $_SESSION['nlp_flash_err'] = 'Geçersiz istek (CSRF).';
        header('Location: ' . BASE_PATH . '/turkce-nlp-demo/corrections-admin.php');
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');
    $result = ['ok' => false, 'error' => 'Bilinmeyen işlem.'];
    $id = (int) ($_POST['id'] ?? 0);

    if ($action === 'save') {
        $result = nlp_corrections_save([
            'id' => $id,
            'from_text' => (string) ($_POST['from_text'] ?? ''),
            'to_text' => (string) ($_POST['to_text'] ?? ''),
            'kind' => (string) ($_POST['kind'] ?? ''),
            'notes' => (string) ($_POST['notes'] ?? ''),
            'enabled' => !empty($_POST['enabled']),
        ], (int) $current_user_id);
        if ($result['ok'] && function_exists('log_admin_action')) {
            log_admin_action(
                $id > 0 ? 'nlp_correction_update' : 'nlp_correction_create',
                ($result['kind'] ?? '') . ': ' . ($_POST['from_text'] ?? '') . ' => ' . ($_POST['to_text'] ?? ''),
                $current_user_id
            );
        }
    } elseif ($action === 'toggle' && $id > 0) {
        $enabled = !empty($_POST['enabled']);
        $result = nlp_corrections_set_enabled($id, $enabled, (int) $current_user_id);
        if ($result['ok'] && function_exists('log_admin_action')) {
            log_admin_action('nlp_correction_toggle', '#' . $id . ' enabled=' . (int) $enabled, $current_user_id);
        }
    } elseif ($action === 'delete' && $id > 0) {
        if (empty($_POST['confirm_delete'])) {
            $result = ['ok' => false, 'error' => 'Silmek için onay kutusunu işaretleyin.'];
        } else {
            $result = nlp_corrections_delete($id);
            if ($result['ok'] && function_exists('log_admin_action')) {
                log_admin_action('nlp_correction_delete', '#' . $id, $current_user_id);
            }
        }
    } elseif ($action === 'bulk') {
        $raw = (string) ($_POST['bulk_text'] ?? '');
        $added = 0;
        $failed = 0;
        foreach (preg_split("/\r\n|\n|\r/", $raw) as $line) {
            $parsed = nlp_corrections_parse_line($line);
            if (!$parsed) {
                if (trim($line) !== '' && !str_starts_with(trim($line), '#')) {
                    $failed++;
                }
                continue;
            }
            $save = nlp_corrections_save($parsed, (int) $current_user_id, false);
            if ($save['ok']) {
                $added++;
            } else {
                $failed++;
            }
        }
        if ($added > 0) {
            $export = nlp_corrections_export();
            if (!$export['ok']) {
                $failed++;
            }
        }
        if ($added > 0 && function_exists('log_admin_action')) {
            log_admin_action('nlp_correction_bulk', 'added=' . $added . ' failed=' . $failed, $current_user_id);
        }
        $result = [
            'ok' => $added > 0 || $failed === 0,
            'error' => $added === 0 && $failed > 0 ? 'Toplu ekleme başarısız.' : null,
            'message' => $added . ' eklendi' . ($failed ? (', ' . $failed . ' atlandı') : '') . '.',
        ];
    } elseif ($action === 'export') {
        $result = nlp_corrections_export();
        if ($result['ok']) {
            $result['message'] = 'Dışa aktarıldı: ' . (int) ($result['single'] ?? 0) . ' tekil, ' . (int) ($result['multi'] ?? 0) . ' çok kelimeli.';
        }
    } elseif ($action === 'seed') {
        $seed = nlp_corrections_seed_from_files();
        $export = nlp_corrections_export();
        $result = [
            'ok' => $seed['ok'] && $export['ok'],
            'error' => $export['ok'] ? null : ($export['error'] ?? 'Dışa aktarma hatası'),
            'message' => 'Dosyalardan ' . (int) $seed['inserted'] . ' eklendi, ' . (int) $seed['skipped'] . ' zaten vardı.',
        ];
    }

    if (!empty($result['ok'])) {
        $_SESSION['nlp_flash_ok'] = $result['message'] ?? 'Kaydedildi.';
    } else {
        $_SESSION['nlp_flash_err'] = $result['error'] ?? 'İşlem başarısız.';
    }
    $qs = [];
    if (!empty($_POST['q'])) {
        $qs['q'] = (string) $_POST['q'];
    }
    if (!empty($_POST['kind_filter'])) {
        $qs['kind'] = (string) $_POST['kind_filter'];
    }
    if (isset($_POST['enabled_filter']) && $_POST['enabled_filter'] !== '') {
        $qs['enabled'] = (string) $_POST['enabled_filter'];
    }
    $suffix = $qs ? ('?' . http_build_query($qs)) : '';
    header('Location: ' . BASE_PATH . '/turkce-nlp-demo/corrections-admin.php' . $suffix);
    exit;
}

$q = trim((string) ($_GET['q'] ?? ''));
$kindFilter = (string) ($_GET['kind'] ?? '');
$enabledFilter = (string) ($_GET['enabled'] ?? '');
$rows = nlp_corrections_list([
    'q' => $q,
    'kind' => $kindFilter,
    'enabled' => $enabledFilter,
]);
$counts = nlp_corrections_counts();
$editId = (int) ($_GET['edit'] ?? 0);
$editRow = $editId > 0 ? nlp_corrections_get($editId) : null;
$csrf_token = generate_csrf_token();
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NLP Düzeltmeleri</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background:#f5f5f5; color:#222; margin:0; }
        .wrap { max-width: 1100px; margin: 24px auto; background:#fff; padding:24px; border-radius:12px; box-shadow:0 8px 24px rgba(0,0,0,.08); }
        h1 { margin-top:0; }
        .muted { color:#666; font-size:.95rem; }
        .flash { padding:12px 14px; border-radius:8px; margin:12px 0; }
        .ok { background:#e8f7ee; border:1px solid #b7e0c4; color:#14532d; }
        .err { background:#ffe6e6; border:1px solid #f4b0b0; color:#9b1e1e; }
        .grid { display:grid; gap:16px; grid-template-columns:1fr; }
        @media (min-width: 960px) { .grid { grid-template-columns: 1fr 1fr; } }
        label { display:block; font-weight:600; margin:10px 0 6px; }
        input[type=text], textarea, select { width:100%; padding:10px; border:1px solid #ccc; border-radius:8px; box-sizing:border-box; font:inherit; }
        textarea { min-height:110px; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
        .row { display:flex; gap:8px; flex-wrap:wrap; align-items:center; }
        .btn { background:#407b28; color:#fff; border:none; padding:10px 16px; border-radius:8px; cursor:pointer; font-size:1rem; }
        .btn:hover { background:#1f57d7; }
        .btn-sec { background:#555; }
        .btn-danger { background:#b42318; }
        table { width:100%; border-collapse:collapse; font-size:.95rem; }
        th, td { text-align:left; padding:8px; border-bottom:1px solid #eee; vertical-align:top; }
        .pill { display:inline-block; padding:2px 8px; border-radius:999px; font-size:.8rem; background:#eef2ff; }
        .off { opacity:.55; }
        .actions form { display:inline; }
        a { color:#2a6df7; }
        .counts { margin: 0 0 16px; }
    </style>
</head>
<body>
<div class="wrap">
    <h1>NLP Düzeltmeleri</h1>
    <p class="muted">Kaynak veritabanıdır. Kayıt sonrası <code>grammar-corrections.txt</code> ve <code>grammar-corrections-multi.txt</code> yenilenir; Java bir sonraki istekte okur.</p>
    <p class="counts muted">
        Toplam <?= (int)$counts['total'] ?>
        · tekil <?= (int)$counts['single'] ?>
        · çok kelimeli <?= (int)$counts['multi'] ?>
        · açık <?= (int)$counts['enabled'] ?>
        · <a href="<?= htmlspecialchars(BASE_PATH) ?>/turkce-nlp-demo/">Demo</a>
        · <a href="<?= htmlspecialchars(BASE_PATH) ?>/turkce-nlp-demo/training-admin.php">İnceleme kuyruğu</a>
        · <a href="<?= htmlspecialchars(BASE_PATH) ?>/admin/index.php">Admin</a>
    </p>

    <?php if ($flash_ok !== ''): ?><div class="flash ok"><?= htmlspecialchars($flash_ok) ?></div><?php endif; ?>
    <?php if ($flash_err !== ''): ?><div class="flash err"><?= htmlspecialchars($flash_err) ?></div><?php endif; ?>

    <div class="grid">
        <section>
            <h2><?= $editRow ? 'Düzenle #' . (int)$editRow['id'] : 'Yeni düzeltme' ?></h2>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="<?= $editRow ? (int)$editRow['id'] : 0 ?>">
                <label for="from_text">Hatalı yazım</label>
                <input id="from_text" type="text" name="from_text" required maxlength="255" value="<?= htmlspecialchars((string)($editRow['from_text'] ?? '')) ?>">
                <label for="to_text">Doğru yazım</label>
                <input id="to_text" type="text" name="to_text" required maxlength="255" value="<?= htmlspecialchars((string)($editRow['to_text'] ?? '')) ?>">
                <label for="kind">Tür</label>
                <select id="kind" name="kind">
                    <option value="single" <?= (($editRow['kind'] ?? '') === 'single') ? 'selected' : '' ?>>Tek kelime (boşluk varsa otomatik çok kelimeli)</option>
                    <option value="multi" <?= (($editRow['kind'] ?? '') === 'multi') ? 'selected' : '' ?>>Çok kelimeli</option>
                </select>
                <label for="notes">Not</label>
                <input id="notes" type="text" name="notes" maxlength="500" value="<?= htmlspecialchars((string)($editRow['notes'] ?? '')) ?>">
                <label><input type="checkbox" name="enabled" value="1" <?= empty($editRow) || !empty($editRow['enabled']) ? 'checked' : '' ?>> Açık</label>
                <div class="row" style="margin-top:12px;">
                    <button class="btn" type="submit">Kaydet ve dışa aktar</button>
                    <?php if ($editRow): ?><a class="btn btn-sec" href="<?= htmlspecialchars(BASE_PATH) ?>/turkce-nlp-demo/corrections-admin.php">Vazgeç</a><?php endif; ?>
                </div>
            </form>
        </section>
        <section>
            <h2>Toplu ekle</h2>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                <input type="hidden" name="action" value="bulk">
                <label for="bulk_text">Satır başına <code>hatalı = doğru</code></label>
                <textarea id="bulk_text" name="bulk_text" placeholder="allhutela = Allahutaala"></textarea>
                <div class="row" style="margin-top:12px;">
                    <button class="btn" type="submit">Ekle</button>
                </div>
            </form>
            <form method="post" style="margin-top:16px;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                <input type="hidden" name="action" value="export">
                <button class="btn btn-sec" type="submit">Dosyaları yeniden yaz</button>
            </form>
        </section>
    </div>

    <h2>Kayıtlar</h2>
    <form method="get" class="row" style="margin-bottom:12px;">
        <input type="text" name="q" placeholder="Ara…" value="<?= htmlspecialchars($q) ?>" style="max-width:280px;">
        <select name="kind">
            <option value="">Tür (hepsi)</option>
            <option value="single" <?= $kindFilter === 'single' ? 'selected' : '' ?>>Tekil</option>
            <option value="multi" <?= $kindFilter === 'multi' ? 'selected' : '' ?>>Çok kelimeli</option>
        </select>
        <select name="enabled">
            <option value="">Durum (hepsi)</option>
            <option value="1" <?= $enabledFilter === '1' ? 'selected' : '' ?>>Açık</option>
            <option value="0" <?= $enabledFilter === '0' ? 'selected' : '' ?>>Kapalı</option>
        </select>
        <button class="btn" type="submit">Filtrele</button>
    </form>

    <div style="overflow:auto;">
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Hatalı</th>
                    <th>Doğru</th>
                    <th>Tür</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="5" class="muted">Kayıt yok. Mevcut txt dosyalarını yüklemek için CLI seed kullanın.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $row): ?>
                <tr class="<?= empty($row['enabled']) ? 'off' : '' ?>">
                    <td><?= (int)$row['id'] ?></td>
                    <td><strong><?= htmlspecialchars($row['from_text']) ?></strong></td>
                    <td><?= htmlspecialchars($row['to_text']) ?></td>
                    <td><span class="pill"><?= htmlspecialchars($row['kind']) ?></span><?= empty($row['enabled']) ? ' kapalı' : '' ?></td>
                    <td class="actions">
                        <a href="?edit=<?= (int)$row['id'] ?>">Düzenle</a>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                            <input type="hidden" name="enabled" value="<?= empty($row['enabled']) ? '1' : '0' ?>">
                            <button class="btn btn-sec" type="submit"><?= empty($row['enabled']) ? 'Aç' : 'Kapat' ?></button>
                        </form>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                            <label><input type="checkbox" name="confirm_delete" value="1" required> Silmeyi onayla</label>
                            <button class="btn btn-danger" type="submit">Sil</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
</body>
</html>
