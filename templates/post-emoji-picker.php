<details class="post-emoji-picker"<?= isset($_POST['insert_emoji']) ? ' open' : '' ?>>
    <summary class="btn-small composer-tool" title="Emoji ekle" aria-label="Emoji ekle"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg?v=<?= filemtime(__DIR__ . '/../assets/icons/composer.svg') ?>#emoji"></use></svg></summary>
    <div class="post-emoji-panel">
        <p>Emoji metnin sonuna eklenir.</p>
        <div class="post-emoji-options">
            <?php foreach (post_emojis() as $emoji => $label): ?>
                <button type="submit" name="insert_emoji" value="<?= htmlspecialchars($emoji, ENT_QUOTES, 'UTF-8') ?>" formnovalidate aria-label="<?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($emoji, ENT_QUOTES, 'UTF-8') ?></button>
            <?php endforeach; ?>
        </div>
    </div>
</details>
