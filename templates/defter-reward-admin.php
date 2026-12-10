<section id="defter-rewards" class="defter-admin-panel" aria-labelledby="defter-rewards-title">
    <div class="defter-panel-heading">
        <div><p class="defter-admin-eyebrow">Başarı ve ödül</p><h2 id="defter-rewards-title">Tamamlama Hediyesi</h2><p>Defteri tamamlayan her kullanıcıya havuzdan tek kullanımlık bir kod ata.</p></div>
    </div>
    <div class="defter-reward-stats">
        <p><strong><?= $rewardData['available'] ?></strong> kullanılabilir kod</p>
        <p><strong><?= $rewardData['assigned'] ?></strong> atanmış hediye</p>
        <p><strong><?= $rewardData['waiting'] ?></strong> kod bekleyen kazanım</p>
    </div>
    <?php if ($rewardData['waiting'] || ($rewardConfig && $rewardConfig['enabled'] && !$rewardData['available'])): ?>
        <p class="defter-reward-alert" role="status">Kod stoğu gerekli. Yeni kodlar kaydedildiğinde bekleyen kazanımlara tamamlanma sırasıyla otomatik atanır.</p>
    <?php endif; ?>
    <form method="post" class="defter-admin-form">
        <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
        <input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="action" value="reward_save">
        <?php $rewardEnabled = ($_POST['action'] ?? '') === 'reward_save' ? !empty($_POST['reward_enabled']) : !empty($rewardConfig['enabled']); ?>
        <label class="defter-checkbox"><input type="checkbox" name="reward_enabled" value="1" <?= $rewardEnabled ? 'checked' : '' ?>> Tamamlama hediyesini etkinleştir</label>
        <label for="reward-title">Hediye adı</label>
        <input id="reward-title" name="reward_title" required maxlength="200" value="<?= $e($_POST['reward_title'] ?? $rewardConfig['title'] ?? '') ?>" placeholder="Örn. Sinema indirimi">
        <label for="reward-description">Hediye açıklaması ve kullanım koşulları</label>
        <textarea id="reward-description" name="reward_description" maxlength="5000"><?= $e($_POST['reward_description'] ?? $rewardConfig['description'] ?? '') ?></textarea>
        <label for="reward-codes">Yeni kupon / kullanım kodları · Her satıra bir kod</label>
        <textarea id="reward-codes" name="reward_codes" autocomplete="off" spellcheck="false" placeholder="Bir işlemde en fazla 1000 yeni kod"></textarea>
        <small>Kodlar büyük/küçük harfe duyarlıdır. Aynı kod başka bir havuzda da kullanılamaz. Hata olursa kod listesini yeniden gir. Kodlar yönetim işlem geçmişine yazılmaz.</small>
        <p class="defter-admin-hint">Daha önce tamamlayanlar da kendi defter sayfalarını ziyaret ettiklerinde kazanır. Hediye kullanıcı/defter başına bir kez verilir ve sonradan kaybolmaz. Kapatmak önceki kazanımları iptal etmez; hediye adı ve açıklaması kazanım anında saklanır.</p>
        <button type="submit">Hediye ayarlarını ve yeni kodları kaydet</button>
    </form>
    <details class="defter-management-details">
        <summary>Hediye kazananlar · <?= $rewardData['total'] ?> kullanıcı</summary>
        <p class="defter-admin-hint">Sayfa <?= $rewardPage ?> · En fazla 30 kayıt. Atanan kod kullanıcıya kendi defter sayfasında gösterilir.</p>
        <div class="defter-audit-scroll" role="region" aria-label="Hediye kazananlar" tabindex="0">
            <table><thead><tr><th scope="col">Kullanıcı</th><th scope="col">Hediye</th><th scope="col">Tamamlanma</th><th scope="col">Kod atama</th><th scope="col">Kod</th></tr></thead><tbody>
            <?php foreach ($rewardData['recipients'] as $recipient): ?>
                <tr>
                    <td><?= $e($recipient['username'] ?? ('#' . $recipient['user_id'])) ?></td>
                    <td><?= $e($recipient['reward_title']) ?></td>
                    <td><?= $e($recipient['completed_at']) ?></td>
                    <td><?= $recipient['assigned_at'] !== null ? $e($recipient['assigned_at']) : 'Hediyesi hazırlanıyor' ?></td>
                    <td><?php if ($recipient['code'] !== null): ?><code class="defter-reward-code"><?= $e($recipient['code']) ?></code><?php else: ?>Kod bekliyor<?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
        </div>
        <nav class="defter-reward-pagination" aria-label="Hediye kazananlar sayfaları">
            <?php if ($rewardPage > 1): ?><a href="?id=<?= $id ?>&amp;reward_page=<?= $rewardPage - 1 ?>#defter-rewards">← Önceki</a><?php endif; ?>
            <?php if ($rewardPage * 30 < $rewardData['total']): ?><a href="?id=<?= $id ?>&amp;reward_page=<?= $rewardPage + 1 ?>#defter-rewards">Sonraki →</a><?php endif; ?>
        </nav>
    </details>
</section>
