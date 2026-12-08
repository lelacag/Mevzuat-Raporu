<?php
// render module
if (!function_exists('get_post_card_authors')) {
    function get_post_card_authors(array $user_ids): array {
        static $authors = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $user_ids))));
        $missing = array_values(array_filter($ids, fn($id) => !array_key_exists($id, $authors)));
        if ($missing) {
            $ph = implode(',', array_fill(0, count($missing), '?'));
            $users = query(
                "SELECT id, username, profile_image, is_online, show_online_indicator, role, is_approved, is_premium, premium_until
                 FROM users WHERE id IN ($ph) AND deleted_at IS NULL", $missing
            )->fetchAll(PDO::FETCH_ASSOC);
            $badges = query(
                "SELECT ub.user_id, b.* FROM user_badges ub JOIN badges b ON ub.badge_id = b.id
                 WHERE ub.user_id IN ($ph) ORDER BY b.min_likes DESC", $missing
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($missing as $id) {
                $authors[$id] = ['user' => null, 'rookie' => false, 'tier' => null, 'premium' => false, 'custom_badge' => null];
            }
            $premium_ids = [];
            foreach ($users as $user) {
                $id = (int)$user['id'];
                $premium = $user['role'] === 'admin' || (!empty($user['is_premium'])
                    && (empty($user['premium_until']) || strtotime($user['premium_until']) > time()));
                if (!$premium && !empty($user['is_premium'])) {
                    // Preserve expiry cleanup without repeating premium lookups for active accounts.
                    is_user_premium($id);
                }
                $authors[$id]['user'] = $user;
                $authors[$id]['rookie'] = empty($user['is_approved']) && $user['role'] === 'rookie';
                $authors[$id]['premium'] = $premium;
                if ($premium) $premium_ids[] = $id;
            }
            foreach ($badges as $badge) {
                $id = (int)$badge['user_id'];
                if (!$authors[$id]['user']) continue;
                if ($badge['slug'] === 'yeni-gelen') {
                    if (empty($authors[$id]['user']['is_approved'])) $authors[$id]['rookie'] = true;
                } elseif (!empty($authors[$id]['user']['is_approved']) && $authors[$id]['tier'] === null) {
                    $authors[$id]['tier'] = $badge;
                }
            }
            if ($premium_ids) {
                $ph = implode(',', array_fill(0, count($premium_ids), '?'));
                $custom_badges = query(
                    "SELECT user_id, badge_text, badge_color FROM user_custom_badges
                     WHERE user_id IN ($ph) AND status = 'approved' ORDER BY id DESC", $premium_ids
                )->fetchAll(PDO::FETCH_ASSOC);
                foreach ($custom_badges as $badge) {
                    $id = (int)$badge['user_id'];
                    if ($authors[$id]['custom_badge'] === null) $authors[$id]['custom_badge'] = $badge;
                }
            }
        }
        return array_intersect_key($authors, array_flip($ids));
    }
}

if (!function_exists('render_sparkline_svg')) {
    function render_sparkline_svg(array $data, $width = 420, $height = 80, $color = '#407b28') {
        if (empty($data)) {
            return '<div class="card-box padded">No data</div>';
        }
        $n = count($data);
        $min = min($data);
        $max = max($data);
        if ($min === $max) { $min -= 1; $max += 1; }
        $stepX = ($n > 1) ? ($width / ($n - 1)) : $width;
        $pad = 4;
        $points = [];
        $xs=[]; $ys=[];
        foreach ($data as $i => $v) {
            $x = round($i * $stepX, 2);
            $y = $height - round((($v - $min) / ($max - $min)) * ($height - ($pad*2)),2) - $pad;
            $points[] = $x . ',' . $y;
            $xs[]=$x; $ys[]=$y;
        }
        $polyline = implode(' ', $points);
        $firstX = $xs[0] . ',' . $height;
        $lastX = end($xs) . ',' . $height;
        $polyfill = $firstX . ' ' . $polyline . ' ' . $lastX;
        $color_esc = htmlspecialchars($color, ENT_QUOTES);
        $svg = "<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 {$width} {$height}' role='img' aria-hidden='true' preserveAspectRatio='none'>";
        $svg .= "<defs><linearGradient id='g' x1='0' x2='0' y1='0' y2='1'><stop offset='0' stop-color='{$color_esc}' stop-opacity='0.15'/><stop offset='1' stop-color='{$color_esc}' stop-opacity='0.03'/></linearGradient></defs>";
        $svg .= "<polygon points='" . $polyfill . "' fill='url(#g)' />";
        $svg .= "<polyline points='" . $polyline . "' fill='none' stroke='" . $color_esc . "' stroke-width='2' stroke-linejoin='round' stroke-linecap='round' />";
        $svg .= "</svg>";
        return $svg;
    }
}

if (!function_exists('render_bar_chart_svg')) {
    function render_bar_chart_svg(array $items, $width = 360, $bar_height = 18, $color = '#407b28') {
        if (empty($items)) return '<div class="card-box padded">Veri yok</div>';
        $max = max(array_column($items, 'value')) ?: 1;
        $label_w = 80; $gap = 8; $inner_w = max(40, $width - $label_w - 40);
        $height = count($items) * ($bar_height + $gap) + 8;
        $svg = "<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 {$width} {$height}' role='img' aria-hidden='true' preserveAspectRatio='none'>";
        $y = 6;
        foreach ($items as $item) {
            $label = htmlspecialchars($item['label']);
            $val = intval($item['value']);
            $w = round(($val / $max) * $inner_w, 2);
            $svg .= "<rect x='" . $label_w . "' y='" . $y . "' width='" . $inner_w . "' height='" . $bar_height . "' fill='#f1f3f5' rx='4' />";
            $svg .= "<rect x='" . $label_w . "' y='" . $y . "' width='" . $w . "' height='" . $bar_height . "' fill='" . htmlspecialchars($color, ENT_QUOTES) . "' rx='4' />";
            $svg .= "<text x='6' y='" . ($y + $bar_height/1.6) . "' font-family='sans-serif' font-size='12' fill='#333'>" . $label . "</text>";
            $svg .= "<text x='" . ($label_w + $inner_w + 6) . "' y='" . ($y + $bar_height/1.6) . "' font-family='sans-serif' font-size='12' fill='#666'>" . $val . "</text>";
            $y += $bar_height + $gap;
        }
        $svg .= "</svg>";
        return $svg;
    }
}
