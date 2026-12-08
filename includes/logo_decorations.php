<?php

function logo_decoration_valid_date(string $date): bool {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed !== false && $parsed->format('Y-m-d') === $date && $date >= '1000-01-01';
}

function logo_decoration_valid_url(string $url): bool {
    return strlen($url) <= 2048
        && preg_match('~^https?://~i', $url) === 1
        && filter_var($url, FILTER_VALIDATE_URL) !== false;
}

function logo_decoration_size($value): ?int {
    if (!is_string($value) && !is_int($value)) {
        return null;
    }
    $size = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 16, 'max_range' => 64]]);
    return $size === false ? null : $size;
}

function logo_decoration_icons(): array {
    $icons = [];
    foreach (glob(__DIR__ . '/../assets/icons/*.{svg,png}', GLOB_BRACE) ?: [] as $file) {
        $name = basename($file);
        $icons['/assets/icons/' . $name] = $name;
    }
    return $icons;
}

function active_logo_decoration(): ?array {
    try {
        $today = (new DateTimeImmutable('now'))->format('Y-m-d');
        $row = query(
            'SELECT title, image_path, link_url, size_px FROM logo_decorations WHERE is_enabled = 1 AND (start_date IS NULL OR start_date <= ?) AND (end_date IS NULL OR end_date >= ?) ORDER BY id DESC LIMIT 1',
            [$today, $today]
        )->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (PDOException $e) {
        error_log('[LOGO_DECORATIONS] Unable to load decoration: ' . $e->getMessage());
        return null;
    }
}

function render_logo_decoration(?array $decoration): void {
    if ($decoration === null) {
        return;
    }
    $link = $decoration['link_url'] ?? '';
    if ($link !== '' && !logo_decoration_valid_url($link)) {
        error_log('[LOGO_DECORATIONS] Invalid decoration link');
        $link = '';
    }
    if ($link !== '') {
        echo '<a class="logo-decoration-link" href="' . htmlspecialchars(outbound_link_url($link), ENT_QUOTES, 'UTF-8') . '">';
    }
    $size = logo_decoration_size($decoration['size_px'] ?? null);
    if ($size === null) {
        error_log('[LOGO_DECORATIONS] Invalid decoration size');
        $size = 24;
    }
    $description = htmlspecialchars($decoration['title'], ENT_QUOTES, 'UTF-8');
    echo '<img class="logo-decoration" src="' . htmlspecialchars(BASE_PATH . $decoration['image_path'], ENT_QUOTES, 'UTF-8')
        . '" alt="' . $description . '" title="' . $description . '" width="' . $size . '" height="' . $size . '">';
    if ($link !== '') {
        echo '</a>';
    }
}
