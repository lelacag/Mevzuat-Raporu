<?php

function community_card_stream_platforms(): array {
    return [
        'Netflix' => 'N',
        'Prime Video' => 'PV',
        'Disney+' => 'D+',
        'HBO Max' => 'MAX',
        'Apple TV' => 'TV',
        'MUBI' => 'M',
        'GAİN' => 'G',
        'tabii' => 'T',
        'Exxen' => 'EX',
        'TOD' => 'TOD',
        'TV+' => 'TV+',
        'Tivibu' => 'T',
        'puhutv' => 'P',
        'TRT İzle' => 'TRT',
        'YouTube' => 'YT',
        'Crunchyroll' => 'CR',
        'FilmBox+' => 'FB',
    ];
}

function community_card_stream_platform_icon(string $provider): string {
    $name = mb_strtolower(trim($provider), 'UTF-8');
    $aliases = [
        'amazon prime video' => 'Prime Video',
        'amazon prime' => 'Prime Video',
        'apple tv+' => 'Apple TV',
        'max' => 'HBO Max',
        'gain' => 'GAİN',
        'turkcell tv+' => 'TV+',
        'tivibu go' => 'Tivibu',
    ];
    if (isset($aliases[$name])) {
        return community_card_stream_platforms()[$aliases[$name]];
    }
    foreach (community_card_stream_platforms() as $platform => $icon) {
        if (mb_strtolower($platform, 'UTF-8') === $name) {
            return $icon;
        }
    }
    return mb_strtoupper(mb_substr(trim($provider), 0, 1, 'UTF-8'), 'UTF-8');
}

function community_card_stream_links(PDO $pdo, int $cardId): array {
    $stmt = $pdo->prepare('SELECT id, provider, url FROM community_card_stream_links WHERE card_id = ? ORDER BY id');
    $stmt->execute([$cardId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function community_card_stream_link_add(PDO $pdo, int $cardId, string $provider, string $url): void {
    $provider = trim($provider);
    $url = trim($url);
    $parts = parse_url($url);
    if ($provider === '' || mb_strlen($provider, 'UTF-8') > 100) {
        throw new InvalidArgumentException('Platform adı 1–100 karakter olmalıdır.');
    }
    if (strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts)
        || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
        throw new InvalidArgumentException('Geçerli bir HTTP veya HTTPS bağlantısı girin.');
    }
    $stmt = $pdo->prepare('INSERT INTO community_card_stream_links (card_id, provider, url) VALUES (?, ?, ?)');
    $stmt->execute([$cardId, $provider, $url]);
}

function community_card_stream_link_delete(PDO $pdo, int $cardId, int $linkId): void {
    $stmt = $pdo->prepare('DELETE FROM community_card_stream_links WHERE card_id = ? AND id = ?');
    $stmt->execute([$cardId, $linkId]);
    if ($stmt->rowCount() !== 1) {
        throw new InvalidArgumentException('Bağlantı bulunamadı.');
    }
}
