<?php if (defters_enabled($pdo)):
    $cardDefters = defter_user_cards($pdo, (int)$viewer, null, $cardId);
    if ($cardDefters): ?>
    <section class="community-cards-defters" aria-label="Defterler">
        <h3>Defterler</h3>
        <ul>
        <?php foreach ($cardDefters as $cardDefter): ?>
            <li>
                <a href="<?= $e(defters_url($viewer ? get_user($viewer)['username'] : '', (int)$cardDefter['defter_id'])) ?>"><?= $e($cardDefter['defter_title']) ?></a>
                <span class="community-cards-defter-state<?= $cardDefter['collected'] ? ' is-collected' : '' ?>"><?= $e(defter_card_status($cardDefter, (bool)$viewer)) ?></span>
                <?php if ((int)($_GET['defter_id'] ?? 0) === (int)$cardDefter['defter_id']): ?>
                    <a class="community-cards-defter-back" href="<?= $e(defters_url((string)($_GET['defter_username'] ?? ''), (int)$cardDefter['defter_id'])) ?>">← Deftere dön</a>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
        </ul>
    </section>
<?php endif; endif; ?>
