<?php
(static function (array $action): void {
    $count = (int)$action['meta']['count'];
    $reshared = !empty($action['meta']['user_reshared']);
    $label = 'Yeniden paylaşım seçenekleri' . ($reshared ? ' (paylaşıldı)' : '') . ': ' . $count;
    ?>
    <details class="reshare-details">
        <summary class="post-action action-btn reshare-btn reshare-trigger<?= $reshared ? ' reshared' : '' ?>" title="<?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>">
            <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=4#repost"></use></svg>
            <span class="post-action-count"><?= $count ?></span>
        </summary>
        <div class="reshare-menu">
            <?php if ($action['viewer']): ?>
                <form method="POST" action="<?= BASE_PATH ?>/api/reshare.php">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generate_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <?php if (isset($action['source_type'])): ?>
                        <input type="hidden" name="source_type" value="<?= htmlspecialchars($action['source_type'], ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="source_id" value="<?= (int)$action['id'] ?>">
                    <?php else: ?>
                        <input type="hidden" name="post_id" value="<?= (int)$action['id'] ?>">
                    <?php endif; ?>
                    <input type="hidden" name="referer" value="<?= htmlspecialchars((string)($_SERVER['REQUEST_URI'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <button type="submit" class="reshare-menu-item">
                        <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=4#repost"></use></svg>
                        <span><?= $reshared ? 'Yeniden paylaşımı geri al' : 'Yeniden Paylaş' ?></span>
                    </button>
                </form>
                <a class="reshare-menu-item" href="<?= htmlspecialchars($action['quote_url'], ENT_QUOTES, 'UTF-8') ?>">
                    <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=4#quote"></use></svg>
                    <span>Alıntılayarak Paylaş</span>
                </a>
            <?php else: ?>
                <a class="reshare-menu-item" href="<?= BASE_PATH ?>/giris">
                    <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=4#repost"></use></svg>
                    <span>Yeniden Paylaş</span>
                </a>
                <a class="reshare-menu-item" href="<?= BASE_PATH ?>/giris">
                    <svg class="post-action-icon" aria-hidden="true"><use href="<?= BASE_PATH ?>/assets/icons/post-actions.svg?v=4#quote"></use></svg>
                    <span>Alıntılayarak Paylaş</span>
                </a>
            <?php endif; ?>
        </div>
    </details>
    <?php
})($reshare_action);
