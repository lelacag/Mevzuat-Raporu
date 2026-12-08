<section class="rps-card" aria-labelledby="rps-email-title">
    <?php if ((int)$invite['challenger_id'] === $user_id): ?>
        <h2 id="rps-email-title">E-posta davetin</h2>
        <?php
        $arena_state = 'waiting';
        $arena_move = $invite['challenger_move'];
        require __DIR__ . '/rock-paper-scissors-arena.php';
        ?>
        <p><?= $escape($invite['email']) ?></p>
        <p>Hamlen kilitlendi: <strong><?= $escape(rps_moves()[$invite['challenger_move']]) ?></strong>. Arkadaşın yanıtlayana kadar gizli kalır.</p>
        <?php if ($invite['sent_at'] !== null): ?>
            <p>Davet e-postası gönderildi. Arkadaşın üye olmadan hamlesini seçebilir; sonuç için kayıt olması gerekir.</p>
            <?php if ($invite['guest_played']): ?>
                <p>Arkadaşın hamlesini kilitledi. Sonuç için kayıt olup giriş yapması bekleniyor.</p>
            <?php endif; ?>
        <?php else: ?>
            <p>E-posta henüz gönderilemedi. Kaydedilen hamleni değiştirmeden yeniden deneyebilirsin.</p>
            <form method="post" action="<?= $escape($path) ?>">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token) ?>">
                <input type="hidden" name="action" value="create">
                <input type="hidden" name="game" value="<?= $escape($invite['token']) ?>">
                <input type="hidden" name="opponent" value="<?= $escape($invite['email']) ?>">
                <input type="hidden" name="move" value="<?= $escape($invite['challenger_move']) ?>">
                <button class="green-action-button" type="submit">E-postayı yeniden gönder</button>
            </form>
        <?php endif; ?>
    <?php else: ?>
        <h2 id="rps-email-title">@<?= $escape($invite['challenger_name']) ?> seni oyuna davet etti</h2>
        <p><?= $invite['guest_played'] ? 'Hamlen kaydedildi. Daveti kabul ederek sonucunu görebilirsin; hamlen değişmeyecek.' : 'Arkadaşının hamlesi gizli. Daveti kabul ettikten sonra kendi hamleni seçebilirsin.' ?></p>
        <form method="post" action="<?= $escape($path) ?>">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token) ?>">
            <input type="hidden" name="action" value="accept_email">
            <input type="hidden" name="invite" value="<?= $escape($invite['link_token']) ?>">
            <input type="hidden" name="game" value="<?= $escape($invite['token']) ?>">
            <button class="green-action-button" type="submit"><?= $invite['guest_played'] ? 'Sonucu gör' : 'Daveti kabul et' ?></button>
        </form>
    <?php endif; ?>
</section>
