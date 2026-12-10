<?php if ($card['card_type'] === 'film'): ?>
<section class="community-cards-streaming" aria-label="Nerede izlenir">
    <div class="community-stream-heading">
        <h3>Nerede izlenir?</h3>
        <span class="community-stream-region">Türkiye</span>
    </div>
    <?php if ($streamError): ?><p role="status">İzleme bağlantıları şu anda kullanılamıyor.</p>
    <?php elseif (!$streamLinks): ?><p>Henüz izleme bağlantısı eklenmemiş.</p><?php else: ?>
        <ul class="community-stream-list">
        <?php foreach ($streamLinks as $link): ?>
            <li class="community-stream-item">
                <a class="community-stream-link" href="<?= $e($link['url']) ?>" target="_blank" rel="noopener noreferrer">
                    <span class="community-stream-icon" aria-hidden="true"><?= $e(community_card_stream_platform_icon($link['provider'])) ?></span>
                    <span class="community-stream-provider"><?= $e($link['provider']) ?></span>
                    <span class="community-stream-visit" aria-hidden="true">İzle ↗</span>
                </a>
                <?php if ($admin): ?>
                    <form method="POST" class="community-cards-stream-delete">
                        <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
                        <input type="hidden" name="id" value="<?= $cardId ?>">
                        <input type="hidden" name="action" value="delete_stream_link">
                        <input type="hidden" name="link_id" value="<?= (int)$link['id'] ?>">
                        <button type="submit" aria-label="<?= $e($link['provider']) ?> bağlantısını sil">Sil</button>
                    </form>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($admin): ?>
        <details class="community-stream-admin" <?= $action === 'add_stream_link' && $error !== '' ? 'open' : '' ?>>
        <summary>İzleme bağlantısı ekle</summary>
        <form class="community-cards-form" method="POST">
            <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>">
            <input type="hidden" name="id" value="<?= $cardId ?>">
            <input type="hidden" name="action" value="add_stream_link">
            <fieldset class="community-stream-platforms">
                <legend>Platform seçin</legend>
                <div class="community-stream-platform-grid">
                    <?php $selectedPlatform = $action === 'add_stream_link' ? (string)($_POST['provider'] ?? '') : ''; ?>
                    <?php foreach (community_card_stream_platforms() as $platform => $icon): ?>
                        <label class="community-stream-choice">
                            <input type="radio" name="provider" value="<?= $e($platform) ?>" required <?= $selectedPlatform === $platform ? 'checked' : '' ?>>
                            <span class="community-stream-choice-content"><span class="community-stream-icon" aria-hidden="true"><?= $e($icon) ?></span><span><?= $e($platform) ?></span></span>
                        </label>
                    <?php endforeach; ?>
                    <label class="community-stream-choice">
                        <input type="radio" name="provider" value="__other__" required <?= $selectedPlatform === '__other__' ? 'checked' : '' ?>>
                        <span class="community-stream-choice-content"><span class="community-stream-icon" aria-hidden="true">+</span><span>Diğer</span></span>
                    </label>
                </div>
            </fieldset>
            <div class="community-cards-field">
                <label for="stream-provider-other">Diğer platform adı</label>
                <input id="stream-provider-other" name="provider_other" maxlength="100" placeholder="Diğer seçildiğinde doldurun" value="<?= $e($action === 'add_stream_link' ? ($_POST['provider_other'] ?? '') : '') ?>">
            </div>
            <div class="community-cards-field">
                <label for="stream-url">Türkiye izleme bağlantısı</label>
                <input id="stream-url" name="stream_url" type="url" maxlength="2048" required value="<?= $e($action === 'add_stream_link' ? ($_POST['stream_url'] ?? '') : '') ?>">
            </div>
            <button type="submit">Bağlantı ekle</button>
        </form>
        </details>
    <?php endif; ?>
</section>
<?php endif; ?>
