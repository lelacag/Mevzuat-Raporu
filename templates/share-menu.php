<?php
(static function (string $path, string $notice, ?string $embed_path): void {
    $url = full_url($path);
    ?>
    <details class="share-details">
        <summary class="post-action action-btn share-trigger" title="Paylaş" aria-label="Paylaş">
            <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=3#share"></use></svg>
        </summary>
        <div class="share-menu">
            <details class="share-copy">
                <summary class="share-menu-action">
                    <svg class="share-menu-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#link"></use></svg>
                    <span>Bağlantıyı Kopyala</span>
                </summary>
                <label>
                    Gönderi bağlantısı
                    <input type="url" readonly value="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>">
                    <small>Bağlantıyı seçip kopyalayın. Mobilde basılı tutun.</small>
                </label>
            </details>
            <?php if ($embed_path !== null): ?>
                <a class="share-menu-action share-embed-link" href="<?= htmlspecialchars(full_url($embed_path), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer">
                    <svg class="share-menu-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#code"></use></svg>
                    <span>Bağlantıyı Yerleştir</span>
                </a>
            <?php endif; ?>
            <?php if ($notice !== ''): ?>
                <small><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></small>
            <?php endif; ?>
        </div>
    </details>
    <?php
})($share['path'], $share['notice'] ?? '', $share['embed_path'] ?? null);
