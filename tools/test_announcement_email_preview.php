<?php
/**
 * CLI-only preview and test-send regressions. No production DB, sessions or mail transport.
 * Run: php tools/test_announcement_email_preview.php
 */
namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    define('BASE_PATH', '');
    define('SITE_URL', 'https://preview.example');
    define('SITE_NAME', 'Mevzuat Raporu');
    define('USE_CLEAN_URLS', true);

    function send_email_message($to, $subject, string $html, string $text): bool {
        $GLOBALS['test_mail'][] = compact('to', 'subject', 'html', 'text');
        return $GLOBALS['test_mail_ok'] ?? true;
    }

    require_once __DIR__ . '/../modules/url_helpers.php';
    require_once __DIR__ . '/../modules/groups.php';
    require_once __DIR__ . '/../modules/articles.php';
    require_once __DIR__ . '/../modules/text.php';
    require_once __DIR__ . '/../modules/email.php';
    require_once __DIR__ . '/../modules/announcement_email.php';
}

namespace AnnouncementEmailPreviewTest {
    use PDO;
    use PDOException;
    use RuntimeException;

    class Stop extends RuntimeException {}

    function header($value, $replace = true, $status = null): void {
        [$name, $content] = explode(':', $value, 2);
        $GLOBALS['response_headers'][strtolower($name)] = trim($content);
        if ($status !== null) {
            http_response_code($status);
        }
    }

    function http_response_code($status = null): int {
        if ($status !== null) {
            $GLOBALS['response_status'] = $status;
        }
        return $GLOBALS['response_status'];
    }

    function get_current_user_id() {
        return $GLOBALS['test_user'];
    }

    function admin_has_perm($id, $permission): bool {
        return $id === 7 && $permission === 'manage_notifications' && $GLOBALS['test_permission'];
    }

    function verify_csrf_token($token): bool {
        return $token === 'fixture-csrf';
    }

    function db_connect() {
        return new class {
            public function prepare($sql) {
                if ($sql !== 'SELECT id, slug, created_at FROM announcements WHERE id = ?') {
                    throw new RuntimeException('Unexpected database access: ' . $sql);
                }
                $GLOBALS['test_queries'][] = $sql;
                return $this;
            }
            public function execute($values): void {
                if ($GLOBALS['test_lookup_fail']) {
                    throw new PDOException('Fixture lookup failure');
                }
                $GLOBALS['test_lookup_id'] = $values[0];
            }
            public function fetch($mode) {
                return $GLOBALS['test_lookup_id'] === 41
                    ? ['id' => 41, 'slug' => 'saved-announcement', 'created_at' => '2026-11-09 08:00:00']
                    : false;
            }
        };
    }

    function announcement_email_message(array $announcement): array {
        if ($GLOBALS['test_render_fail']) {
            throw new RuntimeException('Fixture render failure');
        }
        return \announcement_email_message($announcement);
    }

    function check(bool $result, string $label): void {
        if (!$result) {
            throw new RuntimeException('FAIL: ' . $label);
        }
        $GLOBALS['checks']++;
    }

    $endpoint = file_get_contents(__DIR__ . '/../admin/announcement_email_preview.php');
    $endpoint = preg_replace("~require_once __DIR__ \\. '/\\.\\./(?:includes/auth|modules/announcement_email)\\.php';~", '', $endpoint, -1, $replacements);
    if ($replacements !== 2) {
        throw new RuntimeException('Endpoint dependencies changed; update the isolated fixture.');
    }
    $endpoint = str_replace('exit;', 'throw new \\AnnouncementEmailPreviewTest\\Stop();', $endpoint);
    $endpoint = preg_replace('/^<\?php/', 'namespace AnnouncementEmailPreviewTest; use \\PDO; use \\PDOException; use \\RuntimeException;', $endpoint);

    function request(array $post = [], string $method = 'POST', array $options = []): array {
        $_POST = $post;
        $_GET = $options['get'] ?? [];
        $_FILES = $options['files'] ?? [];
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['CONTENT_LENGTH'] = $options['content_length'] ?? 0;
        $GLOBALS['test_user'] = $options['user'] ?? 7;
        $GLOBALS['test_permission'] = $options['permission'] ?? true;
        $GLOBALS['test_mail_ok'] = $options['mail_ok'] ?? true;
        $GLOBALS['test_lookup_fail'] = $options['lookup_fail'] ?? false;
        $GLOBALS['test_render_fail'] = $options['render_fail'] ?? false;
        $GLOBALS['test_mail'] = $GLOBALS['test_queries'] = $GLOBALS['response_headers'] = [];
        $GLOBALS['response_status'] = 200;
        ob_start();
        try {
            eval($GLOBALS['endpoint']);
        } catch (Stop $e) {
        }
        return [
            'body' => ob_get_clean(),
            'status' => $GLOBALS['response_status'],
            'headers' => $GLOBALS['response_headers'],
            'mail' => $GLOBALS['test_mail'],
            'queries' => $GLOBALS['test_queries'],
        ];
    }

    $fixture = [
        'csrf_token' => 'fixture-csrf',
        'email_action' => 'preview_html',
        'action' => 'edit',
        'id' => '41',
        'title' => 'Duyuru başlığı',
        'email_subject' => 'Kasım duyurusu',
        'content' => "[b]Yeni içerik[/b]\n[link url=\"https://preview.example/rehber\"]Rehber[/link]",
        'email_greeting' => 'Değerli üyeler,',
        'email_signoff' => 'Mevzuat Raporu Ekibi',
        'send_email' => '1',
        'send_at' => '2027-01-02T10:30',
        'is_active' => '1',
        'save_as' => 'publish',
        'summary' => '',
    ];

    function render_editor(): string {
        $source = file_get_contents(__DIR__ . '/../admin/announcements.php');
        $start = strpos($source, "<?php if (\$action === 'create' || \$action === 'edit'): ?>");
        $end = strpos($source, '<?php else: ?>' . "\n" . '                <!-- List View -->', $start);
        if ($start === false || $end === false) {
            throw new RuntimeException('Editor template boundary changed.');
        }
        $template = substr($source, $start, $end - $start) . '<?php endif; ?>';
        $action = 'edit';
        $preview = null;
        $csrf_token = 'fixture-csrf';
        $edit_announcement = $GLOBALS['fixture'] + ['email_status' => 'queued', 'sources' => ''];
        $editor_url = '/admin/announcements.php?action=edit&id=41';
        ob_start();
        eval('?>' . $template);
        return ob_get_clean();
    }

    // Fixture modes support a loopback-only browser check without accessing the application.
    if (($argv[1] ?? '') === '--endpoint-fixture') {
        $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        echo json_encode(request($input['post'] ?? [], $input['method'] ?? 'GET', ['get' => $input['get'] ?? []]), JSON_THROW_ON_ERROR);
        exit;
    }
    if (($argv[1] ?? '') === '--editor-fixture') {
        echo '<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
        echo '<link rel="stylesheet" href="/assets/css/admin.css"></head><body><main class="admin-page">';
        echo render_editor();
        echo '</main></body></html>';
        exit;
    }

    $GLOBALS['checks'] = 0;
    set_error_handler(static function ($severity, $message, $file, $line) {
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });

    $message = \announcement_email_message($fixture + ['slug' => 'saved-announcement', 'created_at' => '2026-11-09 08:00:00']);
    $html = request($fixture);
    check($html['status'] === 200 && $html['body'] === $message['html'], 'HTML preview uses the delivery renderer');
    check($html['mail'] === [] && count($html['queries']) === 1, 'Preview reads metadata only and never sends');
    check(str_contains($html['body'], '<strong>Yeni içerik</strong>'), 'BBCode rendering is preserved');
    check(str_contains($html['body'], '/duyuru/saved-announcement-2026-11-09'), 'Saved announcement uses its canonical URL');
    check($html['headers']['content-type'] === 'text/html; charset=UTF-8', 'HTML preview response type');
    check($html['headers']['cache-control'] === 'no-store, private', 'Draft preview cannot be cached');
    check($html['headers']['referrer-policy'] === 'no-referrer', 'Preview does not leak draft request URLs');
    $policy = $html['headers']['content-security-policy'];
    foreach (["sandbox;", "default-src 'none'", "script-src 'none'", "style-src 'unsafe-inline'", "form-action 'none'", "base-uri 'none'", "frame-ancestors 'self'"] as $directive) {
        check(str_contains($policy, $directive), 'Preview isolation: ' . $directive);
    }

    $plain = request(array_replace($fixture, ['email_action' => 'preview_text']));
    check($plain['body'] === $message['text'] && $plain['mail'] === [], 'Plain preview matches the SMTP alternative');
    check(!str_contains($plain['body'], '[b]') && str_contains($plain['body'], 'https://preview.example/rehber'), 'Plain text retains link destinations without BBCode');
    check($plain['headers']['content-type'] === 'text/plain; charset=UTF-8', 'Plain preview response type');

    $test = request(array_replace($fixture, [
        'email_action' => 'send_test', 'to' => 'other@example.invalid', 'recipient' => 'other@example.invalid',
    ]));
    check($test['status'] === 200 && count($test['mail']) === 1, 'Test sends exactly one message');
    check($test['mail'][0]['to'] === 'mevzuatraporu@gmail.com', 'Posted recipients cannot override the test address');
    check($test['mail'][0]['subject'] === '[TEST] ' . $message['subject'], 'Only the test subject is prefixed');
    check($test['mail'][0]['html'] === $message['html'] && $test['mail'][0]['text'] === $message['text'], 'Test body exactly matches both previews');
    check(count($test['queries']) === 1 && str_contains($test['body'], 'toplu gönderim kuyruğuna eklenmedi'), 'Publish and mailing-list fields cannot queue a test');
    check(request($fixture, 'GET')['mail'] === [], 'GET cannot send a test');
    foreach (['announcement_images', 'announcement_image'] as $field) {
        foreach (['preview_html', 'preview_text', 'send_test'] as $emailAction) {
            $pending = request(array_replace($fixture, ['email_action' => $emailAction]), 'POST', [
                'files' => [$field => ['name' => ['pending.png'], 'tmp_name' => ['/unused'], 'size' => [100], 'error' => [UPLOAD_ERR_OK]]],
            ]);
            check($pending['status'] === 422 && $pending['mail'] === [] && $pending['queries'] === [], 'Selected images must be inserted before an email preview or test');
        }
    }
    $oversized = request([], 'POST', ['content_length' => 40 * 1024 * 1024]);
    check($oversized['status'] === 413 && $oversized['mail'] === [], 'Oversized email requests explain the upload limit without sending');
    $emptyFile = request($fixture, 'POST', ['files' => [
        'announcement_images' => ['name' => [''], 'error' => [UPLOAD_ERR_NO_FILE]],
    ]]);
    check($emptyFile['status'] === 200 && $emptyFile['body'] === $message['html'], 'An empty multiple-file input does not block email previews');

    $unsaved = array_replace($fixture, ['id' => '', 'title' => '', 'email_subject' => 'Taslak e-posta']);
    $draft = request($unsaved);
    check($draft['status'] === 200 && $draft['queries'] === [] && $draft['mail'] === [], 'Unsaved email preview does not require saving or a summary');
    check(str_contains($draft['body'], 'https://preview.example/announcement.php'), 'Unsaved message uses the documented archive link');
    check(\announcement_email_url(['id' => 999, 'announcement_id' => 41]) === 'https://preview.example/announcement.php?id=41', 'Worker links use the announcement ID, not the queue row ID');
    $noGreeting = request(array_replace($fixture, ['email_subject' => '', 'email_greeting' => '', 'email_signoff' => '']));
    check(str_contains($noGreeting['body'], 'Duyuru başlığı') && !str_contains($noGreeting['body'], 'Merhaba'), 'Iteration 1 defaults remain intact');
    $raw = request(array_replace($fixture, ['content' => '<div style="color:red">HTML fixture</div>']));
    check(str_contains($raw['body'], '<div style="color:red">HTML fixture</div>'), 'Preview preserves existing HTML detection, without enabling scripts');

    $imageContent = "[image]https://preview.example/small.png[/image]\n[img]/announcement.php?serve=image&name=fixture.png[/img]";
    $imagePost = array_replace($fixture, ['content' => $imageContent]);
    $imagePreview = request($imagePost);
    $imageDocument = new \DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $imageDocument->loadHTML('<?xml encoding="UTF-8">' . $imagePreview['body']);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $imageXpath = new \DOMXPath($imageDocument);
    $imageBlocks = $imageXpath->query('//div[@class="embedded-image-wrap"]');
    check($imageBlocks->length === 2, 'Email images use email-compatible blocks instead of unstyled figures');
    check($imageXpath->query('//figure[@class="embedded-image-wrap"]')->length === 0, 'Legacy nested image wrappers cannot indent email images');
    foreach ($imageBlocks as $block) {
        check($block->getAttribute('align') === 'center' && str_contains($block->getAttribute('style'), 'text-align:center'), 'Image centering is inline and does not depend on website CSS');
        check(str_contains($block->getAttribute('style'), 'margin:18px 0'), 'Image blocks have no default figure indentation');
        $image = $block->getElementsByTagName('img')->item(0);
        foreach (['display:inline-block', 'max-width:100%', 'height:auto'] as $style) {
            check(str_contains($image->getAttribute('style'), $style), 'Responsive email image style: ' . $style);
        }
        check(!$image->hasAttribute('loading'), 'Email images do not depend on browser lazy loading');
    }
    check($imageXpath->evaluate('string((//img[@class="announcement-image"])[2]/@src)') === 'https://preview.example/announcement.php?serve=image&name=fixture.png', 'Image URLs remain absolute and query strings remain intact');
    check($imageXpath->query('//div[@class="email-content"][@align or @style]')->length === 0, 'Body text is not centered along with images');
    check(str_contains($imageXpath->evaluate('string(//a[@class="email-logo"]/img/@style)'), 'margin:0 10px 0 0'), 'Logo alignment is unchanged');
    $imageTest = request(array_replace($imagePost, ['email_action' => 'send_test']));
    check($imageTest['mail'][0]['html'] === $imagePreview['body'], 'Sent images use exactly the same centered HTML as the preview');
    check(str_contains($imageTest['mail'][0]['text'], 'https://preview.example/small.png'), 'Image URLs remain in the plain-text alternative');
    $siteImages = \render_rich_text($imageContent);
    check(substr_count($siteImages, '<img class="announcement-image"') === 2 && !str_contains($siteImages, 'style=') && str_contains($siteImages, '<figure class="embedded-image-wrap">'), 'Website image rendering does not receive email-only styles');
    $authoredHtml = '<div style="text-align:right"><img src="https://preview.example/image.png" width="100"></div>';
    check(\prepare_email_message('Authored HTML', $authoredHtml)['html'] === $authoredHtml, 'Explicit alignment in authored HTML is preserved');

    foreach ([
        ['user' => 0],
        ['permission' => false],
    ] as $options) {
        $denied = request(array_replace($fixture, ['email_action' => 'send_test']), 'POST', $options);
        check($denied['status'] === 403 && $denied['mail'] === [] && $denied['queries'] === [], 'Unauthorized preview/test is denied before any send or lookup');
    }
    foreach ([
        [['csrf_token' => 'invalid'], 403],
        [['csrf_token' => ['invalid']], 403],
        [['email_action' => 'resend_announcement_emails'], 400],
        [['email_action' => ['send_test']], 400],
        [['email_subject' => ['invalid']], 422],
        [['email_subject' => "Subject\r\nBcc: other@example.invalid"], 422],
        [['email_subject' => str_repeat('ş', 256)], 422],
        [['email_subject' => '', 'title' => ''], 422],
        [['content' => " \n"], 422],
        [['id' => ['41']], 422],
        [['id' => '-1'], 422],
        [['id' => '999'], 404],
    ] as [$changes, $status]) {
        $invalid = request(array_replace($fixture, ['email_action' => 'send_test'], $changes));
        check($invalid['status'] === $status && $invalid['mail'] === [], 'Invalid request rejected: ' . json_encode($changes));
    }
    check(request(array_replace($fixture, ['email_subject' => str_repeat('ş', 255)]))['status'] === 200, '255-character Turkish subject is accepted');
    check(request($fixture, 'DELETE')['status'] === 405, 'Unsupported methods are rejected');
    $failed = request(array_replace($fixture, ['email_action' => 'send_test']), 'POST', ['mail_ok' => false]);
    check($failed['status'] === 502 && str_contains($failed['body'], 'gönderilemedi') && !str_contains($failed['body'], 'iletildi'), 'Mail failure is shown as failure, not success');
    $failed = request($fixture, 'POST', ['lookup_fail' => true]);
    check($failed['status'] === 500 && $failed['mail'] === [] && !str_contains($failed['body'], 'Fixture'), 'Lookup failure is reported without exposing internals');
    $failed = request($fixture, 'POST', ['render_fail' => true]);
    check($failed['status'] === 500 && $failed['mail'] === [], 'Render failure cannot send an empty test');

    $GLOBALS['test_mail'] = [];
    $GLOBALS['test_mail_ok'] = true;
    \send_email('fixture@example.invalid', 'Existing mail', '[b]Existing content[/b]');
    $expected = \prepare_email_message('Existing mail', '[b]Existing content[/b]');
    check($GLOBALS['test_mail'][0]['html'] === $expected['html'] && $GLOBALS['test_mail'][0]['text'] === $expected['text'], 'Existing send_email callers keep their HTML/text behavior');
    $GLOBALS['test_mail_ok'] = false;
    check(\send_email('fixture@example.invalid', 'Existing mail', 'Content') === false, 'Existing callers still receive transport failure');
    $raw = \prepare_email_message('HTML mail', '<p><a href="https://preview.example">Read</a></p>');
    check($raw['html'] === '<p><a href="https://preview.example">Read</a></p>' && $raw['text'] === 'Read (https://preview.example)', 'Existing full-HTML and plain alternative are preserved');

    $editor = render_editor();
    $document = new \DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $editor);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $xpath = new \DOMXPath($document);
    check($xpath->query('//form[@id="announcement-edit-form"]//button[@name="email_action"]')->length === 3, 'All preview/test buttons belong to the editor');
    check($xpath->query('//form[@id="announcement-edit-form"]//input[@name="action"]')->length === 1, 'Mailing-list actions do not contaminate the editor form');
    check($xpath->query('//form[@id="announcement-edit-form"]//input[@required]')->length === 0, 'Bulk-send confirmations cannot block a preview');
    check($xpath->query('//form[@id="announcement-edit-form"]//button[@name="save_as"]')->length === 2, 'Publish and draft buttons still submit the editor');
    check($xpath->query('//form[not(@id="announcement-edit-form")]//input[@name="action"]')->length === 2, 'Retry and resend remain in independent forms');
    check($xpath->query('//iframe[@sandbox="" and @referrerpolicy="no-referrer"]')->length === 2, 'Both embedded frames are sandboxed');
    foreach ($xpath->query('//button[@name="email_action"]') as $button) {
        check($button->getAttribute('formaction') === '/admin/announcement_email_preview.php', 'Email action bypasses the save handler');
        $target = $button->getAttribute('formtarget');
        check($xpath->query('//iframe[@name="' . $target . '"]')->length === 1, 'Email action has one dedicated frame target');
    }
    restore_error_handler();
    echo 'PASS: ' . $GLOBALS['checks'] . " announcement preview, test-send and form checks\n";
}
