<fieldset class="rps-choices">
    <legend>Gizli hamleni seç</legend>
    <?php
    $arena_state = 'select';
    require __DIR__ . '/rock-paper-scissors-arena.php';
    ?>
    <div class="rps-choice-grid">
        <?php foreach (rps_moves() as $value => $label): ?>
            <label class="rps-choice">
                <input type="radio" name="move" value="<?= $escape($value) ?>" required <?= ($selected_move ?? '') === $value ? 'checked' : '' ?>>
                <span class="rps-choice-face">
                    <span class="rps-symbol rps-symbol-<?= $escape($value) ?>" aria-hidden="true"><span class="rps-glyph rps-glyph-<?= $escape($value) ?>"></span></span>
                    <strong><?= $escape($label) ?></strong>
                </span>
            </label>
        <?php endforeach; ?>
    </div>
</fieldset>
