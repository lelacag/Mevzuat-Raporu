<?php if ($rewardError !== ''): ?><p class="defter-reward-alert" role="alert"><?= $e($rewardError) ?></p><?php endif; ?>
<?php if ($own && $completion): ?>
    <?php if (!empty($completion['is_new'])): ?>
        <div class="defter-confetti" aria-hidden="true"><?php for ($piece = 0; $piece < 36; $piece++): ?><i></i><?php endfor; ?></div>
    <?php endif; ?>
    <section class="defter-reward defter-reward-earned" aria-labelledby="defter-reward-title">
        <p class="defter-reward-eyebrow">Koleksiyon tamamlandı</p>
        <h2 id="defter-reward-title">Tebrikler! Defteri tamamladın</h2>
        <p>Bu defterdeki tüm kartları topladın ve hediyeni kazandın.</p>
        <h3><?= $e($completion['reward_title']) ?></h3>
        <?php if ($completion['reward_description'] !== ''): ?><p><?= nl2br($e($completion['reward_description'])) ?></p><?php endif; ?>
        <?php if ($completion['code'] !== null): ?>
            <label for="defter-gift-code">Hediye kodun · Seçip kopyala</label>
            <input id="defter-gift-code" class="defter-reward-code" value="<?= $e($completion['code']) ?>" readonly autocomplete="off" spellcheck="false" aria-describedby="defter-code-help">
            <p id="defter-code-help">Bu kod yalnızca sana ve yöneticilere gösterilir. Kodu seçip cihazının kopyalama komutunu kullanabilirsin.</p>
        <?php else: ?>
            <p class="defter-reward-alert" role="status"><strong>Hediyen hazırlanıyor.</strong> Kod eklendiğinde burada görünecek; kazanımın kaydedildi.</p>
        <?php endif; ?>
        <small>Kazanım tarihi: <?= $e($completion['completed_at']) ?>. Hediye bir kez verilir; koleksiyon ilerlemen sonradan değişse de korunur.</small>
    </section>
<?php elseif ($reward && $reward['enabled']): ?>
    <section class="defter-reward" aria-labelledby="defter-reward-title">
        <p class="defter-reward-eyebrow">Tamamlama hediyesi</p>
        <h2 id="defter-reward-title"><?= $e($reward['title']) ?></h2>
        <?php if ($reward['description'] !== ''): ?><p><?= nl2br($e($reward['description'])) ?></p><?php endif; ?>
        <p>Tüm kartları topla, bu deftere ait bir hediye kodu kazan. Hediye, kendi defter sayfanı ziyaret ettiğinde bir kez atanır.</p>
        <small>Gizli, silinmiş veya reddedilmiş atamalar tamamlanmış sayılmaz. Böyle bir kart varsa hediye kontrolü için yöneticinin kartı düzenlemesi gerekir.</small>
    </section>
<?php endif; ?>
