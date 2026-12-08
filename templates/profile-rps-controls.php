<form class="profile-rps-controls" method="post" action="<?= htmlspecialchars(BASE_PATH . '/tas-kagit-makas', ENT_QUOTES, 'UTF-8') ?>" aria-label="Taş, kâğıt, makas daveti">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="action" value="create">
    <input type="hidden" name="game" value="<?= bin2hex(random_bytes(32)) ?>">
    <input type="hidden" name="opponent" value="<?= htmlspecialchars($profile_user['username'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
    <?php foreach (rps_moves() as $value => $label): ?>
        <button class="profile-rps-move profile-rps-<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>" type="submit" name="move" value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars($label . ' ile oyun gönder', ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars($label . ' ile oyun gönder', ENT_QUOTES, 'UTF-8') ?>"><span class="rps-glyph rps-glyph-<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true"></span></button>
    <?php endforeach; ?>
</form>
