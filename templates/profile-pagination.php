<?php if ($profile_pagination['has_prev'] || $profile_pagination['has_next']): ?>
<nav class="pagination" aria-label="Profil gönderileri">
    <?php foreach (['has_prev' => -1, 'has_next' => 1] as $direction => $step): ?>
        <?php if ($profile_pagination[$direction]): ?>
        <form method="get" action="#profile-posts" class="action-form">
            <?php foreach (['username', 'slug', 'sid'] as $key): ?>
                <?php if (isset($_GET[$key]) && is_string($_GET[$key])): ?>
                <input type="hidden" name="<?= $key ?>" value="<?= htmlspecialchars($_GET[$key], ENT_QUOTES, 'UTF-8') ?>">
                <?php endif; ?>
            <?php endforeach; ?>
            <button type="submit" class="btn btn-join" name="page" value="<?= $profile_pagination['page'] + $step ?>"><?= $step > 0 ? 'Daha fazla göster ›' : '‹ Önceki gönderiler' ?></button>
        </form>
        <?php endif; ?>
    <?php endforeach; ?>
</nav>
<?php endif; ?>
