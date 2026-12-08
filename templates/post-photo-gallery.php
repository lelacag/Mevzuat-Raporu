<div class="photo-gallery post-photo-gallery photo-gallery-<?= count($gallery_photo_ids) ?>">
    <?php foreach ($gallery_photo_ids as $gallery_index => $gallery_photo_id): ?>
        <a href="<?= BASE_PATH ?>/foto/<?= $gallery_photo_id ?>">
              <img src="<?= BASE_PATH ?>/photo_img.php?id=<?= $gallery_photo_id ?>&amp;w=720"
                  srcset="<?= BASE_PATH ?>/photo_img.php?id=<?= $gallery_photo_id ?>&amp;w=360 360w, <?= BASE_PATH ?>/photo_img.php?id=<?= $gallery_photo_id ?>&amp;w=720 720w, <?= BASE_PATH ?>/photo_img.php?id=<?= $gallery_photo_id ?>&amp;w=1080 1080w"
                  sizes="(max-width: 760px) calc((100vw - 40px) / 2), 360px"
                 alt="Fotoğraf <?= $gallery_index + 1 ?> / <?= count($gallery_photo_ids) ?>"
                 loading="lazy">
        </a>
    <?php endforeach; ?>
</div>