<?php
$is_challenger = (int)$game['challenger_id'] === $user_id;
$other_name = $is_challenger ? $game['recipient_name'] : $game['challenger_name'];
$moves = rps_moves();
?>
<section class="rps-card rps-current" aria-labelledby="rps-current-title">
    <h2 id="rps-current-title">Sen &amp; @<?= $escape($other_name) ?></h2>
    <?php if ($game['status'] === 'completed'): ?>
        <?php
        $your_move = $is_challenger ? $game['challenger_move'] : $game['recipient_move'];
        $their_move = $is_challenger ? $game['recipient_move'] : $game['challenger_move'];
        $outcome = rps_outcome($your_move, $their_move);
        ?>
        <div class="rps-result" role="status">
            <div class="rps-showdown" aria-hidden="true">
                <div class="rps-showdown-hands">
                    <span class="rps-showdown-hand"><span class="rps-glyph rps-glyph-rock"></span></span>
                    <span class="rps-showdown-hand"><span class="rps-glyph rps-glyph-rock"></span></span>
                </div>
                <strong>Taş, kâğıt, makas…</strong>
            </div>
            <div class="rps-result-content">
            <p class="rps-result-title"><?= $escape(match ($outcome) { 0 => 'Berabere!', 1 => 'Sen kazandın!', -1 => 'Bu tur arkadaşının!' }) ?></p>
            <div class="rps-reveal">
                <p><span>Sen</span><span class="rps-symbol rps-symbol-<?= $escape($your_move) ?>" aria-hidden="true"><span class="rps-glyph rps-glyph-<?= $escape($your_move) ?>"></span></span><strong><?= $escape($moves[$your_move]) ?></strong></p>
                <span aria-hidden="true">/</span>
                <p><span>@<?= $escape($other_name) ?></span><span class="rps-symbol rps-symbol-<?= $escape($their_move) ?>" aria-hidden="true"><span class="rps-glyph rps-glyph-<?= $escape($their_move) ?>"></span></span><strong><?= $escape($moves[$their_move]) ?></strong></p>
            </div>
            </div>
        </div>
        <a class="green-action-button" href="<?= $escape($path . '?opponent=' . rawurlencode($other_name)) ?>">Bir daha oyna</a>
    <?php elseif ($game['status'] === 'declined'): ?>
        <p>Bu oyun pas geçildi. Hamleler gizli kaldı.</p>
    <?php elseif ($is_challenger): ?>
        <div class="rps-waiting">
            <?php
            $arena_state = 'waiting';
            $arena_move = $game['challenger_move'];
            require __DIR__ . '/rock-paper-scissors-arena.php';
            ?>
            <p class="rps-result-title">Hamlen kilitlendi.</p>
            <p class="rps-locked-move">Senin hamlen: <span class="rps-symbol rps-symbol-<?= $escape($game['challenger_move']) ?>" aria-hidden="true"><span class="rps-glyph rps-glyph-<?= $escape($game['challenger_move']) ?>"></span></span><strong><?= $escape($moves[$game['challenger_move']]) ?></strong></p>
            <p>@<?= $escape($other_name) ?> için bildirim gönderildi. Yanıt gelince sana haber vereceğiz.</p>
        </div>
        <a class="btn-outline-green" href="<?= $escape($path . '?game=' . $game['token']) ?>">Yanıt var mı?</a>
    <?php else: ?>
        <p>Arkadaşın hamlesini kilitledi. Ne seçtiği sen yanıt verene kadar gizli.</p>
        <form method="post" action="<?= $escape($path) ?>">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token) ?>">
            <input type="hidden" name="game" value="<?= $escape($game['token']) ?>">
            <?php require __DIR__ . '/rock-paper-scissors-moves.php'; ?>
            <div class="rps-actions">
                <button class="green-action-button" type="submit" name="action" value="respond">Hamleni aç, sonucu gör</button>
                <button class="btn-outline-green" type="submit" name="action" value="decline" formnovalidate>Bu oyunu pas geç</button>
            </div>
        </form>
    <?php endif; ?>
</section>
