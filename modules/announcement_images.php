<?php

if (!function_exists('store_announcement_uploaded_images')) {
    /** @return array{snippets: string[], errors: string[], filenames: string[]} */
    function store_announcement_uploaded_images(array $files): array {
        $result = ['snippets' => [], 'errors' => [], 'filenames' => []];
        if ($files === []) {
            $result['errors'][] = 'Lütfen eklemek için en az bir görsel seçin.';
            return $result;
        }

        $root = __DIR__ . '/../tmp/announcements';
        if (!is_dir($root) && !@mkdir($root, 0755, true) && !is_dir($root)) {
            error_log('[ANNOUNCEMENTS] Cannot create image storage: ' . $root);
            $result['errors'][] = 'Görsel deposu oluşturulamadı. Sunucu izinlerini kontrol edin.';
            return $result;
        }

        $uploadErrors = [
            UPLOAD_ERR_INI_SIZE => 'Dosya sunucunun yükleme boyutu sınırını aşıyor.',
            UPLOAD_ERR_FORM_SIZE => 'Dosya çok büyük. Maksimum boyut 5 MB.',
            UPLOAD_ERR_PARTIAL => 'Dosya yalnızca kısmen yüklendi. Lütfen tekrar seçin.',
            UPLOAD_ERR_NO_FILE => 'Dosya seçilmedi.',
            UPLOAD_ERR_NO_TMP_DIR => 'Geçici dosya dizini bulunamadı.',
            UPLOAD_ERR_CANT_WRITE => 'Dosya diske yazılamadı.',
            UPLOAD_ERR_EXTENSION => 'Dosya yüklemesi bir eklenti tarafından durduruldu.',
        ];
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];

        foreach ($files as $index => $file) {
            $name = basename($file['name']) ?: 'Görsel ' . ($index + 1);
            $error = (int)$file['error'];
            if ($error !== UPLOAD_ERR_OK) {
                error_log('[ANNOUNCEMENTS] Image upload error code=' . $error);
                $result['errors'][] = $name . ': ' . ($uploadErrors[$error] ?? 'Görsel yüklenemedi. Lütfen tekrar deneyin.');
                continue;
            }
            if ($file['size'] <= 0 || $file['size'] > 5 * 1024 * 1024) {
                $result['errors'][] = $name . ': Dosya boş veya çok büyük. Maksimum boyut 5 MB.';
                continue;
            }
            if (!is_uploaded_file($file['tmp_name'])) {
                $result['errors'][] = $name . ': Yükleme doğrulanamadı. Lütfen görseli tekrar seçin.';
                continue;
            }

            $mime = false;
            if (function_exists('finfo_open')) {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                if ($finfo !== false) {
                    $mime = finfo_file($finfo, $file['tmp_name']);
                    unset($finfo);
                }
            } elseif (function_exists('mime_content_type')) {
                $mime = mime_content_type($file['tmp_name']);
            }
            if (!isset($extensions[$mime]) || @getimagesize($file['tmp_name']) === false) {
                $result['errors'][] = $name . ': Geçersiz görsel. Yalnızca JPEG, PNG, GIF ve WebP kabul edilir.';
                continue;
            }

            $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
            if (!@move_uploaded_file($file['tmp_name'], $root . '/' . $filename)) {
                error_log('[ANNOUNCEMENTS] Cannot store uploaded image: ' . $filename);
                $result['errors'][] = $name . ': Görsel kaydedilemedi. Sunucu izinlerini kontrol edin.';
                continue;
            }
            $url = full_url(BASE_PATH . '/announcement.php?serve=image&name=' . rawurlencode($filename));
            $result['snippets'][] = '[image]' . $url . '[/image]';
            $result['filenames'][] = $filename;
        }
        return $result;
    }
}
