<details class="accessibility-menu"<?= $accessibility_open ? ' open' : '' ?>>
    <summary id="accessibility-settings" class="accessibility-trigger" aria-label="Erişilebilirlik ayarları" title="Erişilebilirlik ayarları">
        <span class="accessibility-icon" aria-hidden="true"></span>
    </summary>
    <div class="accessibility-panel">
    <svg class="accessibility-symbols" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg">
        <symbol id="accessibility-icon-theme" viewBox="0 0 24 24"><path d="M20 15.5A8 8 0 0 1 8.5 4 8.5 8.5 0 1 0 20 15.5Z"/></symbol>
        <symbol id="accessibility-icon-size" viewBox="0 0 24 24"><path d="M2 19 7 6l5 13M4 14h6M14 19l3-8 3 8M15 16h4"/></symbol>
        <symbol id="accessibility-icon-dyslexia" viewBox="0 0 24 24"><path d="M12 6c-2-2-5-3-9-2v14c4-1 7 0 9 2m0-14c2-2 5-3 9-2v14c-4-1-7 0-9 2m0-14v14"/></symbol>
        <symbol id="accessibility-icon-letter_spacing" viewBox="0 0 24 24"><path d="m3 13 3-8 3 8M4 10h4M14 5v8m0-8h3a2 2 0 0 1 0 4h-3m3 0a2 2 0 0 1 0 4h-3M3 19h18M3 19l3-2m-3 2 3 2m15-2-3-2m3 2-3 2"/></symbol>
        <symbol id="accessibility-icon-line_height" viewBox="0 0 24 24"><path d="M9 5h12M9 10h12M9 15h12M9 20h12M4 4v16M4 4 2 6m2-2 2 2M4 20l-2-2m2 2 2-2"/></symbol>
        <symbol id="accessibility-icon-dark_contrast" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 3a9 9 0 0 1 0 18Z" fill="currentColor" stroke="none"/></symbol>
        <symbol id="accessibility-icon-monochrome" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M5.6 18.4 18.4 5.6M8 20 20 8M4 15 15 4"/></symbol>
    </svg>
        <div class="accessibility-title">Erişilebilirlik</div>
        <form method="post" action="<?= BASE_PATH ?>/accessibility.php">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="accessibility_return" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? '/', ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit" class="accessibility-theme" name="accessibility_action" value="theme" <?= $accessibility_enabled['dark_contrast'] ? 'disabled' : '' ?>>
                <svg class="accessibility-control-icon" aria-hidden="true"><use href="#accessibility-icon-theme"></use></svg>
                <span><?= $accessibility_dark ? 'Açık moda geç' : 'Koyu moda geç' ?></span>
            </button>
            <?php if ($accessibility_enabled['dark_contrast']): ?>
                <p>Yüksek kontrastlı koyu görünüm açıkken koyu mod ayarı değiştirilemez.</p>
            <?php endif; ?>
            <div class="accessibility-label">
                <svg class="accessibility-control-icon" aria-hidden="true"><use href="#accessibility-icon-size"></use></svg>
                Yazı ve sayfa boyutu: %<?= $accessibility_sizes[$accessibility_size] ?>
            </div>
            <div class="accessibility-size-controls">
                <button type="submit" name="accessibility_action" value="smaller" aria-label="Yazı ve sayfayı küçült" <?= $accessibility_size === 's50' ? 'disabled' : '' ?>>A−</button>
                <button type="submit" name="accessibility_action" value="reset" aria-label="Varsayılan boyuta dön">A</button>
                <button type="submit" name="accessibility_action" value="larger" aria-label="Yazı ve sayfayı büyüt" <?= $accessibility_size === 's200' ? 'disabled' : '' ?>>A+</button>
            </div>
            <div class="accessibility-options">
                <?php foreach ($accessibility_options as $option => $label): ?>
                    <button type="submit" name="accessibility_action" value="<?= htmlspecialchars($option, ENT_QUOTES, 'UTF-8') ?>" aria-pressed="<?= $accessibility_enabled[$option] ? 'true' : 'false' ?>">
                        <span class="accessibility-option-label">
                            <svg class="accessibility-control-icon" aria-hidden="true"><use href="#accessibility-icon-<?= htmlspecialchars($option, ENT_QUOTES, 'UTF-8') ?>"></use></svg>
                            <span><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
                        </span>
                        <span class="accessibility-option-state" aria-hidden="true"><?= $accessibility_enabled[$option] ? 'Açık' : 'Kapalı' ?></span>
                    </button>
                <?php endforeach; ?>
            </div>
        </form>
        <p>Ayarlar bu oturum boyunca saklanır. Çerezler kapalıysa saklanmayabilir.</p>
    </div>
</details>
