<?php
$history = $game ? $game['words'] : [word_game_test_seed($day)];
$current_word = $history[count($history) - 1];
$moves = count($history) - 1;
?>
<section class="wg-test-card" aria-labelledby="wg-test-title">
    <div class="wg-test-card-heading">
        <div><p class="wg-test-eyebrow">GÜNÜN KELİME ZİNCİRİ</p><h2 id="wg-test-title">Beş Harf</h2></div>
        <span class="wg-test-points"><?= $account ? (int)$account['points'] : 0 ?> <small>test puanı</small></span>
    </div>
    <p class="wg-test-muted"><?= $escape($day) ?> · Türkiye saati · <?= $moves ?>/10 kelime</p>
    <div class="wg-test-tiles" role="img" aria-label="Şimdiki kelime: <?= $escape($current_word) ?>">
        <?php foreach (preg_split('//u', $current_word, -1, PREG_SPLIT_NO_EMPTY) as $letter): ?>
            <span aria-hidden="true"><?= $escape($letter) ?></span>
        <?php endforeach; ?>
    </div>
    <?php if (!$game): ?>
        <p>Bir harfi değiştirerek 10 farklı kelimeye ulaşabilir misin?</p>
        <form method="post" action="<?= $escape($form_path) ?>">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token) ?>">
            <input type="hidden" name="day" value="<?= $escape($day) ?>">
            <button type="submit" class="wg-test-button" name="action" value="start"><?= $invite ? 'Daveti kabul et ve başla' : 'Bugünkü oyunu başlat' ?></button>
        </form>
        <?php if ($invite && $account): ?><p class="wg-test-muted">Zaten test katılımcısısın; bu davet yeni bir bonus ilişkisi oluşturmaz.</p><?php endif; ?>
    <?php elseif (!$game['finished']): ?>
        <form class="wg-test-word-form" method="post" action="<?= $escape($path) ?>">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token) ?>">
            <input type="hidden" name="day" value="<?= $escape($day) ?>">
            <input type="hidden" name="version" value="<?= (int)$game['version'] ?>">
            <label for="wg-test-word">Yeni kelimen</label>
            <p id="wg-test-word-help">Yalnızca bir harfi değiştir; diğer dört harf yerinde kalsın.</p>
            <div class="wg-test-word-controls">
                <input id="wg-test-word" name="word" type="text" minlength="5" maxlength="5" required autocomplete="off" spellcheck="false" autocapitalize="characters" aria-describedby="wg-test-word-help" lang="tr">
                <button class="wg-test-button" type="submit" name="action" value="play">Kontrol et</button>
            </div>
        </form>
        <details class="wg-test-finish">
            <summary>Bugünkü oyunu erken bitir</summary>
            <p>Bu işlem geri alınamaz. Bugün yeni oyun açamazsın; mevcut <?= $moves * 10 ?> puanın korunur.</p>
            <form method="post" action="<?= $escape($path) ?>">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrf_token) ?>">
                <input type="hidden" name="day" value="<?= $escape($day) ?>">
                <input type="hidden" name="version" value="<?= (int)$game['version'] ?>">
                <button class="wg-test-button wg-test-secondary" type="submit" name="action" value="finish">Oyunu bitir</button>
            </form>
        </details>
    <?php else: ?>
        <div class="wg-test-result">
            <h3><?= $moves === 10 ? 'Zinciri tamamladın!' : 'Bugünkü oyun tamamlandı' ?></h3>
            <p><?= $moves ?> kelime, <strong><?= $moves * 10 ?> oyun puanı.</strong> Yeni oyun yarın seni bekliyor.</p>
        </div>
    <?php endif; ?>
    <?php if ($moves > 0): ?>
        <div class="wg-test-history">
            <h3>Kelime zincirin</h3>
            <ol>
                <?php foreach ($history as $index => $word): ?>
                    <li><span><?= $escape($word) ?></span> <small><?= $index === 0 ? 'başlangıç' : '+10' ?></small></li>
                <?php endforeach; ?>
            </ol>
        </div>
    <?php endif; ?>
</section>
