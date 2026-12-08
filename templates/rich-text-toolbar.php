<div class="post-toolbar" aria-label="Metin biçimlendirme araçları">
    <div class="toolbar-actions">
        <button type="submit" name="insert_type" value="link" formaction="<?= htmlspecialchars($rich_text_toolbar_action, ENT_QUOTES, 'UTF-8') ?>" class="btn-small composer-tool" title="Link ekle" aria-label="Link ekle"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#link"></use></svg></button>
        <button type="submit" name="insert_type" value="spoiler" formaction="<?= htmlspecialchars($rich_text_toolbar_action, ENT_QUOTES, 'UTF-8') ?>" class="btn-small composer-tool" title="Ekstra (Spoiler / Referans) ekle" aria-label="Ekstra (Spoiler / Referans) ekle"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#extra"></use></svg></button>
        <button type="submit" name="insert_type" value="kod" formaction="<?= htmlspecialchars($rich_text_toolbar_action, ENT_QUOTES, 'UTF-8') ?>" class="btn-small composer-tool" title="Kod ekle" aria-label="Kod ekle"><svg class="composer-icon" aria-hidden="true" focusable="false"><use href="<?= BASE_PATH ?>/assets/icons/composer.svg#code"></use></svg></button>
    </div>
</div>
