<?php

function post_emojis(): array {
    return [
        '😀' => 'Gülümseme', '😂' => 'Gülmekten ağlamak', '😊' => 'Mutlu',
        '😍' => 'Hayran', '🤔' => 'Düşünceli', '😢' => 'Üzgün',
        '😮' => 'Şaşkın', '😎' => 'Havalı', '🥳' => 'Kutlama',
        '👍' => 'Beğen', '👏' => 'Alkış', '🙏' => 'Teşekkür',
        '❤️' => 'Kalp', '🎉' => 'Tebrik', '🔥' => 'Ateş',
        '✨' => 'Parıltı', '💡' => 'Fikir', '✅' => 'Onay',
    ];
}

function post_append_emoji(string $content, $emoji): ?string {
    if (!is_string($emoji) || !array_key_exists($emoji, post_emojis())) {
        return null;
    }
    return $content . $emoji;
}
