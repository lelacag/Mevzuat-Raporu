<section class="rps-card" aria-labelledby="rps-guest-title">
    <h2 id="rps-guest-title">@<?= $escape($guest_invite['challenger_name']) ?> seni oyuna davet etti</h2>
    <?php if ($guest_invite['recipient_move'] !== null || $guest_invite['accepted']): ?>
        <p class="rps-result-title">Hamlen kilitlendi.</p>
        <?php if ($guest_invite['recipient_move'] !== null): ?>
            <?php
            $arena_state = 'waiting';
            $arena_move = $guest_invite['recipient_move'];
            require __DIR__ . '/rock-paper-scissors-arena.php';
            ?>
            <p>Senin hamlen: <strong><?= $escape(rps_moves()[$guest_invite['recipient_move']]) ?></strong></p>
        <?php endif; ?>
        <p>Sonucu görmek için davet edilen e-posta adresinle kayıt ol, e-postanı doğrula ve giriş yap.</p>
    <?php else: ?>
        <p>Arkadaşının hamlesi gizli. Üye olmadan kendi hamleni seçebilirsin; sonucu görmek için kayıt olman gerekir.</p>
        <form method="post" action="<?= $escape($path) ?>">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token) ?>">
            <input type="hidden" name="action" value="guest_move">
            <input type="hidden" name="invite" value="<?= $escape($guest_invite['token']) ?>">
            <?php require __DIR__ . '/rock-paper-scissors-moves.php'; ?>
            <button class="green-action-button" type="submit">Hamleni kilitle</button>
        </form>
    <?php endif; ?>
    <p class="rps-muted">Kayıt ve girişten sonra e-postandaki bu bağlantıyı yeniden aç. Seçtiğin hamle korunur.</p>
    <div class="rps-actions">
        <a class="green-action-button" href="<?= $escape(BASE_PATH) ?>/kayit">Kayıt ol</a>
        <a class="btn-outline-green" href="<?= $escape(BASE_PATH) ?>/giris">Giriş yap</a>
    </div>
</section>
