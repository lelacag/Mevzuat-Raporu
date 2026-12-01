<div class="main-container">
    <main class="content-area">
        <div class="embed-code">
            <h1>Bağlantıyı Yerleştir</h1>
            <p>Bu kodu seçip kopyalayın ve sitenizin HTML içeriğine ekleyin.</p>
            <p>Bu kodun kullanımı için <a href="<?= htmlspecialchars(rules_url(), ENT_QUOTES, 'UTF-8') ?>#icerik-yerlestirme-sartlari">İçerik Yerleştirme Şartları</a> geçerlidir.</p>
            <label>
                iframe kodu
                <textarea readonly rows="4"><?= htmlspecialchars($iframe_code, ENT_QUOTES, 'UTF-8') ?></textarea>
            </label>
            <h2>Önizleme</h2>
            <iframe class="embed-preview" src="<?= htmlspecialchars($iframe_preview_url, ENT_QUOTES, 'UTF-8') ?>" title="Gönderi önizlemesi" loading="lazy"></iframe>
            <p><a href="<?= htmlspecialchars($permalink, ENT_QUOTES, 'UTF-8') ?>" rel="noopener noreferrer">Gönderiyi aç</a></p>
        </div>
    </main>
</div>
