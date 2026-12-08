<div class="rps-arena rps-arena-<?= $escape($arena_state) ?>" aria-hidden="true">
    <div class="rps-arena-player">
        <span class="rps-hand rps-hand-own">
            <?php if ($arena_state === 'select'): ?>
                <span class="rps-preview-idle"><span class="rps-glyph rps-glyph-rock"></span></span>
                <?php foreach (rps_moves() as $hand_move => $hand_label): ?>
                    <span class="rps-preview-move rps-preview-<?= $escape($hand_move) ?>"><span class="rps-glyph rps-glyph-<?= $escape($hand_move) ?>"></span></span>
                <?php endforeach; ?>
            <?php else: ?>
                <span class="rps-glyph rps-glyph-<?= $escape($arena_move) ?>"></span>
            <?php endif; ?>
        </span>
        <span>Sen</span>
    </div>
    <span class="rps-muted">/</span>
    <div class="rps-arena-player">
        <span class="rps-hand rps-hand-opponent"><span class="rps-glyph rps-glyph-rock"></span></span>
        <span><?= $arena_state === 'select' ? 'Rakibin' : 'Yanıt bekleniyor' ?></span>
    </div>
</div>
