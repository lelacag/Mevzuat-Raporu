<?php
$composer_create_menu_urls = $composer_create_menu_urls ?? [];
$composer_create_menu_restricted = $composer_create_menu_restricted ?? false;
$composer_create_menu_enabled = $composer_create_menu_enabled ?? COMPOSER_CREATE_MENU_ENABLED;
$composer_card_action = $composer_card_action ?? null;
$composer_create_menu_items = [
    'poll' => 'Anket',
    'quiz' => 'Tahlil',
    'journal' => 'Günlük',
];
$composer_icon_version = filemtime(__DIR__ . '/../assets/icons/composer.svg');
?>
<?php if (!$composer_create_menu_enabled): ?>
    <?php foreach ($composer_create_menu_items as $icon => $label): ?>
        <?php if ($composer_create_menu_restricted): ?>
            <button type="button" class="btn-small composer-tool muted" disabled title="<?= htmlspecialchars($label . ' — Yeni hesaplar için devre dışı', ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars($label . ' — Yeni hesaplar için devre dışı', ENT_QUOTES, 'UTF-8') ?>"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg?v=<?= $composer_icon_version ?>#<?= $icon ?>"></use></svg></button>
        <?php else: ?>
            <a href="<?= htmlspecialchars($composer_create_menu_urls[$icon], ENT_QUOTES, 'UTF-8') ?>" class="btn-small composer-tool" title="<?= $label ?>" aria-label="<?= $label ?>"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg?v=<?= $composer_icon_version ?>#<?= $icon ?>"></use></svg></a>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($composer_card_action !== null): ?>
        <button type="submit" name="select_card" value="1" formaction="<?= htmlspecialchars($composer_card_action, ENT_QUOTES, 'UTF-8') ?>" class="btn-small composer-tool" title="Kart ekle" aria-label="Kart ekle"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg?v=<?= $composer_icon_version ?>#card"></use></svg></button>
    <?php endif; ?>
<?php else: ?>
    <details class="composer-create-menu">
        <summary class="btn-small composer-tool" title="İçerik oluştur" aria-label="İçerik oluştur">
            <svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg?v=<?= $composer_icon_version ?>#content-types"></use></svg>
        </summary>
        <div class="composer-create-menu-panel" aria-label="İçerik oluştur">
            <?php foreach ($composer_create_menu_items as $icon => $label): ?>
                <?php if ($composer_create_menu_restricted): ?>
                    <button type="button" class="composer-create-menu-item" disabled title="<?= htmlspecialchars($label . ' — Yeni hesaplar için devre dışı', ENT_QUOTES, 'UTF-8') ?>">
                        <svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg?v=<?= $composer_icon_version ?>#<?= $icon ?>"></use></svg>
                        <span><?= $label ?></span>
                    </button>
                <?php else: ?>
                    <a href="<?= htmlspecialchars($composer_create_menu_urls[$icon], ENT_QUOTES, 'UTF-8') ?>" class="composer-create-menu-item">
                        <svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg?v=<?= $composer_icon_version ?>#<?= $icon ?>"></use></svg>
                        <span><?= $label ?></span>
                    </a>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ($composer_card_action !== null): ?>
                <button type="submit" name="select_card" value="1" formaction="<?= htmlspecialchars($composer_card_action, ENT_QUOTES, 'UTF-8') ?>" class="composer-create-menu-item">
                    <svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg?v=<?= $composer_icon_version ?>#card"></use></svg>
                    <span>Kart ekle</span>
                </button>
            <?php endif; ?>
        </div>
    </details>
<?php endif; ?>
