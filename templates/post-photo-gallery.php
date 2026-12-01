<div class="photo-gallery post-photo-gallery photo-gallery-<?= count($gallery_photo_ids) ?>">
    <?php foreach ($gallery_photo_ids as $gallery_index => $gallery_photo_id): ?>
        <a href="<?= BASE_PATH ?>/foto/<?= $gallery_photo_id ?>">
            <img src="<?= BASE_PATH ?>/photo_img.php?id=<?= $gallery_photo_id ?>"
                 alt="Fotoğraf <?= $gallery_index + 1 ?> / <?= count($gallery_photo_ids) ?>"
                 loading="lazy">
        </a>
    <?php endforeach; ?>
</div>