<main class="main-container single-column">
    <section class="card-box padded">
        <h1><?= htmlspecialchars(t('mention_confirm_title'), ENT_QUOTES, 'UTF-8') ?></h1>
        <p><?= htmlspecialchars(t('mention_confirm_help'), ENT_QUOTES, 'UTF-8') ?></p>
        <p><?= nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')) ?></p>
        <form method="post" enctype="multipart/form-data">
            <?php foreach ($post as $name => $value): ?>
                <?php if (!in_array($name, ['csrf_token', 'mention_choice'], true)): ?>
                    <?= mention_hidden_inputs($name, $value) ?>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php foreach (($allChoices ?? []) as $name => $value): ?>
                <?php if ($name !== $field): ?>
                    <?= mention_hidden_inputs('mention_choice[' . $name . ']', $value) ?>
                <?php elseif (is_array($value)): ?>
                    <?php foreach ($value as $index => $choice): ?>
                        <?php if (!array_key_exists($index, $questions)): ?>
                            <?= mention_hidden_inputs('mention_choice[' . $field . '][' . $index . ']', $choice) ?>
                        <?php endif; ?>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php endforeach; ?>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generate_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <?php foreach ($questions as $index => $question): ?>
                <fieldset>
                    <legend><?= htmlspecialchars($question['text'], ENT_QUOTES, 'UTF-8') ?></legend>
                    <?php if ($question['full']): ?>
                        <label>
                            <input type="radio" name="mention_choice[<?= htmlspecialchars($field, ENT_QUOTES, 'UTF-8') ?>][<?= (int)$index ?>]" value="full:<?= (int)$question['full']['id'] ?>" required>
                            @<?= htmlspecialchars($question['full']['username'], ENT_QUOTES, 'UTF-8') ?>
                        </label>
                    <?php endif; ?>
                    <?php if ($question['first']): ?>
                        <label>
                            <input type="radio" name="mention_choice[<?= htmlspecialchars($field, ENT_QUOTES, 'UTF-8') ?>][<?= (int)$index ?>]" value="first:<?= (int)$question['first']['id'] ?>" required>
                            @<?= htmlspecialchars($question['first']['username'], ENT_QUOTES, 'UTF-8') ?>
                        </label>
                    <?php endif; ?>
                    <label>
                        <input type="radio" name="mention_choice[<?= htmlspecialchars($field, ENT_QUOTES, 'UTF-8') ?>][<?= (int)$index ?>]" value="none" required>
                        <?= htmlspecialchars(t('mention_confirm_none'), ENT_QUOTES, 'UTF-8') ?>
                    </label>
                </fieldset>
            <?php endforeach; ?>
            <?php foreach ($files as $name => $file): ?>
                <?php
                $errors = is_array($file['error'] ?? null) ? $file['error'] : [$file['error'] ?? UPLOAD_ERR_NO_FILE];
                $needsFile = count(array_filter($errors, fn($error) => $error !== UPLOAD_ERR_NO_FILE)) > 0;
                ?>
                <?php if ($needsFile): ?>
                    <label>
                        <?= htmlspecialchars(t('mention_confirm_reselect_file'), ENT_QUOTES, 'UTF-8') ?>
                        <input type="file" name="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?><?= is_array($file['error']) ? '[]' : '' ?>"<?= is_array($file['error']) ? ' multiple' : '' ?> required>
                    </label>
                <?php endif; ?>
            <?php endforeach; ?>
            <button type="submit" class="btn-post"><?= htmlspecialchars(t('mention_confirm_submit'), ENT_QUOTES, 'UTF-8') ?></button>
        </form>
    </section>
</main>
