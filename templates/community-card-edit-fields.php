<div class="community-cards-field">
    <label for="edit-card-title">Başlık</label>
    <input id="edit-card-title" name="title" maxlength="200" required value="<?= $e($cardEditInput['title'] ?? '') ?>">
</div>
<?php foreach (community_card_fields($cardEditType) as $field => $label): ?>
    <div class="community-cards-field">
        <label for="edit-card-<?= $e($field) ?>"><?= $e($label) ?></label>
        <?php if ($field === 'kind'): ?>
            <select id="edit-card-kind" name="kind">
                <?php foreach (['Film', 'Dizi'] as $kind): ?><option <?= ($cardEditInput[$field] ?? '') === $kind ? 'selected' : '' ?>><?= $kind ?></option><?php endforeach; ?>
            </select>
        <?php else: ?>
            <input id="edit-card-<?= $e($field) ?>" name="<?= $e($field) ?>" maxlength="200" value="<?= $e($cardEditInput[$field] ?? '') ?>">
        <?php endif; ?>
    </div>
<?php endforeach; ?>
<div class="community-cards-field">
    <label for="edit-card-photo"><?= !empty($cardEditHasPhoto) ? 'Fotoğrafı değiştir' : 'Fotoğraf ekle' ?> (JPEG/PNG, en fazla 2 MB)</label>
    <input type="file" id="edit-card-photo" name="photo" accept="image/jpeg,image/png" aria-describedby="edit-card-photo-help">
    <small id="edit-card-photo-help">Yeni fotoğraf mevcut görselin yerine geçer. Boş bırakırsanız mevcut görsel korunur. Hata olursa dosyayı yeniden seçin.</small>
</div>
<?php if (!empty($cardEditHasPhoto)): ?>
    <label class="community-cards-check"><input type="checkbox" name="remove_photo" value="1" <?= !empty($cardEditInput['remove_photo']) ? 'checked' : '' ?>> Yanlış fotoğrafı kaldır</label>
<?php endif; ?>
