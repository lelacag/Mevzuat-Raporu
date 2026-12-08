<?php

function render_reshare_preview_content(string $content): string {
    $text = trim(strip_tags($content));
    $pattern = '/\[(?:spoiler|ekstra)(?:=[^\]]+)?\].*?\[\/(?:spoiler|ekstra)\]/is';
    if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
        throw new RuntimeException('Unable to parse spoiler previews');
    }

    $limit = mb_strlen($text) > 280 ? 277 : null;
    if ($limit !== null) {
        foreach ($matches[0] as [$spoiler, $offset]) {
            $start = mb_strlen(substr($text, 0, $offset));
            $end = $start + mb_strlen($spoiler);
            if ($start < $limit && $end > $limit) {
                $limit = $end;
                break;
            }
        }
    }
    $preview = $limit === null ? $text : mb_substr($text, 0, $limit);
    $html = '';
    $position = 0;
    foreach ($matches[0] as [$spoiler, $offset]) {
        if ($offset + strlen($spoiler) > strlen($preview)) {
            break;
        }
        $html .= nl2br(htmlspecialchars(substr($preview, $position, $offset - $position), ENT_QUOTES, 'UTF-8'));
        $html .= render_rich_text($spoiler);
        $position = $offset + strlen($spoiler);
    }
    $html .= nl2br(htmlspecialchars(substr($preview, $position), ENT_QUOTES, 'UTF-8'));
    if ($limit !== null && $limit < mb_strlen($text)) {
        $html .= '…';
    }
    return $html;
}
