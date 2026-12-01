<?php

const ANNOUNCEMENT_EMAIL_TEST_RECIPIENT = 'mevzuatraporu@gmail.com';

if (!function_exists('announcement_email_subject')) {
    function announcement_email_subject(array $announcement): string {
        $subject = trim((string)($announcement['email_subject'] ?? ''));
        return $subject !== '' ? $subject : trim((string)($announcement['title'] ?? ''));
    }
}

if (!function_exists('announcement_email_body')) {
    function announcement_email_body(array $announcement, string $moreUrl): string {
        $parts = [
            trim((string)($announcement['email_greeting'] ?? '')),
            trim((string)($announcement['content'] ?? '')),
            '[link url="' . $moreUrl . '"]Duyuruyu sitede oku[/link]',
            trim((string)($announcement['email_signoff'] ?? '')),
        ];

        return implode("\n\n", array_values(array_filter($parts, static function (string $part): bool {
            return $part !== '';
        })));
    }
}

if (!function_exists('announcement_email_url')) {
    function announcement_email_url(array $announcement): string {
        $id = (int)($announcement['announcement_id'] ?? $announcement['id'] ?? 0);
        if ($id === 0) {
            return full_url(BASE_PATH . '/announcement.php');
        }
        return full_url(announcement_url($announcement['slug'] ?? '', $id, $announcement['created_at'] ?? null));
    }
}

if (!function_exists('announcement_email_message')) {
    /** @return array{subject: string, html: string, text: string} */
    function announcement_email_message(array $announcement): array {
        return prepare_email_message(
            announcement_email_subject($announcement),
            announcement_email_body($announcement, announcement_email_url($announcement))
        );
    }
}

if (!function_exists('send_announcement_email_test')) {
    function send_announcement_email_test(array $message): bool {
        return send_email_message(
            ANNOUNCEMENT_EMAIL_TEST_RECIPIENT,
            '[TEST] ' . $message['subject'],
            $message['html'],
            $message['text']
        );
    }
}
