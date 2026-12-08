<?php
/**
 * CLI-only editor/upload regressions. All database, mail and upload moves are isolated.
 * Run: php tools/test_announcement_uploads.php
 */
namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    define('BASE_PATH', '/subdir');
    define('SITE_URL', 'https://upload.example');
    define('ANNOUNCEMENT_EMAIL_TEST_RECIPIENT', 'test@example.invalid');
    require_once __DIR__ . '/../modules/url_helpers.php';
    require_once __DIR__ . '/../modules/articles.php';
}

namespace AnnouncementUploadTest {
    use PDO;
    use RuntimeException;

    class Stop extends RuntimeException {}

    function header($value, $replace = true, $status = null): void {
        [$name, $content] = explode(':', $value, 2);
        $GLOBALS['headers'][strtolower($name)] = trim($content);
        if ($status !== null) {
            http_response_code($status);
        }
    }

    function http_response_code($status = null): int {
        if ($status !== null) {
            $GLOBALS['status'] = $status;
        }
        return $GLOBALS['status'];
    }

    function require_csrf(): void {
        if (($_POST['csrf_token'] ?? '') !== 'fixture-csrf') {
            http_response_code(403);
            throw new Stop();
        }
    }

    function generate_slug($title): string {
        return $title === '' ? '' : 'fixture-title';
    }

    function run_announcement_email_worker($batch): array {
        $GLOBALS['workers']++;
        return ['ok' => true, 'sent' => 0, 'failed' => 0];
    }

    function is_dir($path): bool {
        return $GLOBALS['storage_ready'];
    }

    function mkdir($path, $permissions, $recursive): bool {
        return false;
    }

    function is_uploaded_file($path): bool {
        return in_array($path, $GLOBALS['fixture_paths'], true);
    }

    function move_uploaded_file($from, $to): bool {
        if ($GLOBALS['move_fail']) {
            return false;
        }
        $GLOBALS['moves'][] = compact('from', 'to');
        return true;
    }

    function error_log($message): bool {
        $GLOBALS['logs'][] = $message;
        return true;
    }

    class Statement {
        private $sql;
        private $values = [];

        public function __construct(string $sql) {
            $this->sql = $sql;
        }

        public function execute(array $values = []): void {
            $this->values = $values;
            $GLOBALS['queries'][] = ['sql' => $this->sql, 'values' => $values];
        }

        public function fetch($mode = null) {
            if ($this->sql === 'SELECT * FROM announcements WHERE id = ?') {
                return (int)$this->values[0] === 41 ? $GLOBALS['saved'] : false;
            }
            if ($this->sql === 'SELECT id FROM announcements WHERE slug = ? AND id != ?') {
                return false;
            }
            throw new RuntimeException('Unexpected fixture fetch: ' . $this->sql);
        }

        public function fetchAll($mode): array {
            if ($this->sql !== 'SELECT a.*, u.username FROM announcements a JOIN users u ON a.created_by = u.id ORDER BY a.created_at DESC') {
                throw new RuntimeException('Unexpected fixture list: ' . $this->sql);
            }
            return [];
        }
    }

    class Database {
        public function prepare(string $sql): Statement {
            return new Statement($sql);
        }

        public function query(string $sql): Statement {
            $statement = $this->prepare($sql);
            $statement->execute();
            return $statement;
        }

        public function lastInsertId(): string {
            return '99';
        }
    }

    function section(string $source, string $start, string $end, int $offset = 0): string {
        $first = strpos($source, $start, $offset);
        $last = $first === false ? false : strpos($source, $end, $first);
        if ($first === false || $last === false) {
            throw new RuntimeException('Editor boundary changed; update the isolated fixture.');
        }
        return substr($source, $first, $last - $first);
    }

    $source = file_get_contents(__DIR__ . '/../admin/announcements.php');
    $controller = section($source, "\$action = \$_GET['action'] ?? 'list';", '// Some installs might not have');
    $controller .= section(
        $source,
        "if (\$_SERVER['REQUEST_METHOD'] === 'POST' && isset(\$_POST['action'])) {",
        '// Generate CSRF token for forms',
        strpos($source, "\$action = \$_GET['action'] ?? 'list';")
    );
    $controller = str_replace('exit;', 'throw new \\AnnouncementUploadTest\\Stop();', $controller);
    $controller = 'namespace AnnouncementUploadTest; use \\PDO; ' . $controller;
    $imageSource = file_get_contents(__DIR__ . '/../modules/announcement_images.php');
    eval(preg_replace('/^<\?php/', 'namespace AnnouncementUploadTest;', $imageSource));

    function request(array $post = [], string $method = 'POST', array $options = []): array {
        $_POST = $post;
        $_GET = $options['get'] ?? ['action' => 'create'];
        $_REQUEST = array_merge($_GET, $_POST);
        $_FILES = $options['files'] ?? [];
        $_SESSION = $options['session'] ?? [];
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['CONTENT_LENGTH'] = $options['content_length'] ?? 0;
        $GLOBALS['headers'] = $GLOBALS['queries'] = $GLOBALS['moves'] = $GLOBALS['logs'] = [];
        $GLOBALS['status'] = 200;
        $GLOBALS['workers'] = 0;
        $GLOBALS['move_fail'] = $options['move_fail'] ?? false;
        $GLOBALS['storage_ready'] = $options['storage_ready'] ?? true;
        $current_user_id = $options['user'] ?? 7;
        $has_sources_column = $options['has_sources'] ?? true;
        $db = new Database();
        ob_start();
        try {
            eval($GLOBALS['controller']);
        } catch (Stop $e) {
        }
        return [
            'editor' => $edit_announcement, 'preview' => $preview, 'action' => $action,
            'editor_url' => $editor_url ?? '', 'session' => $_SESSION, 'body' => ob_get_clean(),
            'headers' => $GLOBALS['headers'], 'status' => $GLOBALS['status'],
            'queries' => $GLOBALS['queries'], 'moves' => $GLOBALS['moves'], 'workers' => $GLOBALS['workers'],
        ];
    }

    function file_input(array $files, string $field = 'announcement_images'): array {
        $input = [];
        foreach ($files as $file) {
            foreach ($file as $key => $value) {
                $input[$key][] = $value;
            }
        }
        return [$field => $input];
    }

    function writes(array $response): array {
        return array_values(array_filter($response['queries'], static function ($query) {
            return preg_match('/^(INSERT|UPDATE|DELETE)\b/', $query['sql']) === 1;
        }));
    }

    function check(bool $result, string $label): void {
        if (!$result) {
            throw new RuntimeException('FAIL: ' . $label);
        }
        $GLOBALS['checks']++;
    }

    function render_editor(array $response): string {
        $template = section($GLOBALS['source'], "<?php if (\$action === 'create' || \$action === 'edit'): ?>", '<?php else: ?>' . "\n" . '                <!-- List View -->');
        $action = $response['action'];
        $edit_announcement = $response['editor'];
        $editor_url = $response['editor_url'];
        $preview = null;
        $csrf_token = 'fixture-csrf';
        ob_start();
        eval('?>' . $template . '<?php endif; ?>');
        return ob_get_clean();
    }

    function fixture_file(string $name, string $contents): array {
        $path = tempnam(sys_get_temp_dir(), 'announcement-upload-test-');
        $GLOBALS['fixture_paths'][] = $path;
        file_put_contents($path, $contents);
        return ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen($contents)];
    }

    $GLOBALS['checks'] = 0;
    $GLOBALS['fixture_paths'] = [];
    set_error_handler(static function ($severity, $message, $file, $line) {
        if (error_reporting() & $severity) {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        }
        return false;
    });

    try {
        $files = [];
        $image = imagecreatetruecolor(2, 1);
        foreach (['png', 'jpeg', 'gif', 'webp'] as $format) {
            ob_start();
            $encoder = 'image' . $format;
            $encoder($image);
            $files[$format] = fixture_file('fixture.' . $format, ob_get_clean());
        }
        imagedestroy($image);
        $invalid = fixture_file('not-an-image.png', 'This is not an image.');
        $pngBytes = file_get_contents($files['png']['tmp_name']);
        $limit = 5 * 1024 * 1024;
        $atLimit = fixture_file('five-mb.png', $pngBytes . str_repeat("\0", $limit - strlen($pngBytes)));
        $overLimit = fixture_file('too-large.png', file_get_contents($atLimit['tmp_name']) . "\0");

        $post = [
            'csrf_token' => 'fixture-csrf', 'action' => 'create',
            'title' => 'Current title <&>', 'summary' => "Current summary\nSecond line",
            'content' => "  Unsaved <text> & \"quotes\"\r\n[b]Writing[/b]\n\n",
            'sources' => '[link url="https://upload.example/reference"]Source[/link]',
            'email_subject' => 'Current subject', 'email_greeting' => 'Hello,', 'email_signoff' => 'Regards',
            'send_email' => '1', 'send_at' => '2099-01-02T10:30',
        ];
        $fields = ['title', 'summary', 'content', 'sources', 'email_subject', 'email_greeting', 'email_signoff', 'send_email', 'send_at', 'is_active'];
        $expected = array_intersect_key($post, array_flip($fields));
        $expected['send_email'] = 1;
        $expected['is_active'] = 0;
        $GLOBALS['saved'] = array_replace($expected, [
            'id' => 41, 'title' => 'Saved title', 'content' => 'Older database writing',
            'slug' => 'saved-slug', 'created_at' => '2025-01-01 10:00:00',
            'email_status' => 'sent', 'is_active' => 1,
        ]);
        $otherDrafts = ['u8a0' => ['content' => 'Other administrator'], 'u7a42' => ['content' => 'Other announcement']];
        $seed = ['announcement_drafts' => $otherDrafts];

        $uploaded = request($post + ['upload_image' => '1'], 'POST', ['files' => file_input(array_values($files)), 'session' => $seed]);
        check($uploaded['status'] === 303 && $uploaded['headers']['location'] === '/subdir/admin/announcements.php?action=create', 'Multiple upload uses POST/redirect/GET');
        check(count($uploaded['moves']) === 4 && substr_count($uploaded['editor']['content'], '[image]') === 4, 'All four supported formats insert into the writing');
        $expectedContent = $post['content'];
        foreach ($uploaded['moves'] as $index => $move) {
            check($move['from'] === array_values($files)[$index]['tmp_name'], 'Images retain selection order');
            $expectedContent .= "\n\n[image]https://upload.example/subdir/announcement.php?serve=image&name=" . basename($move['to']) . '[/image]';
        }
        $expected['content'] = $expectedContent;
        $cachedDraft = $uploaded['session']['announcement_drafts']['u7a0'];
        ksort($expected);
        ksort($cachedDraft);
        check($cachedDraft === $expected, 'All fields and exact original writing survive insertion');
        check(writes($uploaded) === [] && $uploaded['workers'] === 0, 'Uploading never saves, publishes, queues or sends mail');
        check(array_intersect_key($uploaded['session']['announcement_drafts'], $otherDrafts) === $otherDrafts, 'Other drafts remain untouched');

        $reload = request([], 'GET', ['session' => $uploaded['session']]);
        check($reload['editor']['content'] === $expectedContent && $reload['moves'] === [], 'Reload restores the complete draft without duplicate uploads');
        check(writes($reload) === [] && $reload['workers'] === 0, 'Reload does not publish or send');
        $again = request(array_replace($post, ['content' => $expectedContent, 'upload_image' => '1']), 'POST', ['files' => file_input([$files['png']]), 'session' => $reload['session']]);
        check(strpos($again['editor']['content'], $expectedContent . "\n\n[image]") === 0 && substr_count($again['editor']['content'], '[image]') === 5, 'Later uploads append without losing earlier images or writing');

        $createdWithId = request($post + ['upload_image' => '1', 'id' => '41'], 'POST', ['get' => [], 'files' => file_input([$files['png']])]);
        check($createdWithId['action'] === 'create', 'Creating ignores an unrelated posted id');
        $editPost = array_replace($post, ['action' => 'edit', 'id' => '41', 'upload_image' => '1', 'sid' => 'fixture-session']);
        $edited = request($editPost, 'POST', ['get' => [], 'files' => file_input([$files['png']]), 'session' => $seed]);
        check($edited['action'] === 'edit' && $edited['headers']['location'] === '/subdir/admin/announcements.php?action=edit&id=41&sid=fixture-session', 'POST mode, edit id and URL session survive missing query parameters');
        check(strpos($edited['editor']['content'], $post['content']) === 0 && $edited['editor']['slug'] === 'saved-slug', 'Submitted edits override saved text but keep saved metadata');
        check(!isset($edited['session']['announcement_drafts']['u7a41']['id']), 'Session drafts contain only editable fields');
        $cached = $edited['session'];
        $cached['announcement_drafts']['u7a41']['slug'] = 'stale-slug';
        $cached['announcement_drafts']['u7a41']['email_status'] = 'queued';
        $editReload = request([], 'GET', ['get' => ['action' => 'edit', 'id' => 41], 'session' => $cached]);
        check($editReload['editor']['content'] === $edited['editor']['content'] && $editReload['editor']['slug'] === 'saved-slug' && $editReload['editor']['email_status'] === 'sent', 'Reload uses cached fields with current database metadata');
        $otherUser = request([], 'GET', ['session' => $seed, 'user' => 8]);
        check($otherUser['editor']['content'] === 'Other administrator', 'Drafts are isolated by administrator');

        $preview = request($post + ['preview' => '1']);
        check($preview['preview']['content'] === $post['content'] && $preview['editor']['is_active'] === 0, 'Website preview preserves submitted writing and inactive state');
        check(writes($preview) === [] && $preview['workers'] === 0, 'Website preview never publishes or queues mail');
        $invalidPreview = request(array_replace($post, ['title' => '', 'preview' => '1']));
        check($invalidPreview['preview'] === null && $invalidPreview['editor']['content'] === $post['content'] && isset($invalidPreview['session']['flash_error']), 'Invalid preview retains the full draft and explains the error');
        $savedPreview = request([], 'GET', ['get' => ['action' => 'preview', 'id' => 41], 'session' => $cached]);
        check($savedPreview['preview']['content'] === 'Older database writing', 'Saved-announcement preview retains its existing behavior');

        foreach ([['save_as' => 'publish'], ['save_as' => 'draft'], ['preview' => '1']] as $button) {
            $pending = request($post + $button, 'POST', ['files' => file_input([$files['png']])]);
            check(writes($pending) === [] && $pending['workers'] === 0 && $pending['moves'] === [] && isset($pending['session']['flash_error']), 'Pending files cannot be silently ignored');
            check($pending['editor']['content'] === $post['content'] && $pending['editor']['is_active'] === 0, 'Pending-file errors retain writing and checkbox state');
        }

        $failedFiles = [
            [], [$invalid], [$overLimit], [array_replace($files['png'], ['size' => 0])],
            [array_replace($files['png'], ['tmp_name' => '/not-an-upload'])],
        ];
        foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE, UPLOAD_ERR_PARTIAL, UPLOAD_ERR_NO_FILE, UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION] as $code) {
            $failedFiles[] = [array_replace($files['png'], ['error' => $code])];
        }
        foreach ($failedFiles as $failed) {
            $response = request($post + ['upload_image' => '1'], 'POST', ['files' => file_input($failed)]);
            check($response['editor']['content'] === $post['content'] && $response['moves'] === [] && !empty($response['session']['flash_error']), 'Upload failure preserves writing and reports the error');
            check(writes($response) === [] && $response['workers'] === 0, 'Failed upload cannot publish or send mail');
        }
        foreach ([['move_fail' => true], ['storage_ready' => false]] as $failure) {
            $response = request($post + ['upload_image' => '1'], 'POST', $failure + ['files' => file_input([$files['png']])]);
            check($response['editor']['content'] === $post['content'] && !empty($response['session']['flash_error']) && $GLOBALS['logs'] !== [], 'Storage failure is explicit, logged, and preserves writing');
        }
        $boundary = request($post + ['upload_image' => '1'], 'POST', ['files' => file_input([$atLimit])]);
        check(count($boundary['moves']) === 1 && empty($boundary['session']['flash_error']), 'An image of exactly 5 MB is accepted');
        $mixed = request($post + ['upload_image' => '1'], 'POST', ['files' => file_input([$files['png'], $invalid, $files['gif']])]);
        check(count($mixed['moves']) === 2 && substr_count($mixed['editor']['content'], '[image]') === 2 && strpos($mixed['session']['flash_error'], 'not-an-image.png') !== false, 'Mixed results retain successful images and identify failed files');
        $legacy = request($post + ['upload_image' => '1'], 'POST', ['files' => ['announcement_image' => $files['png']]]);
        check(count($legacy['moves']) === 1, 'Already-open single-file forms remain compatible');

        $oversized = request([], 'POST', ['session' => $uploaded['session'], 'content_length' => 40 * 1024 * 1024]);
        check($oversized['status'] === 413 && $oversized['session'] === $uploaded['session'] && $oversized['body'] !== '', 'Discarded oversized POST leaves the previous draft intact and explains recovery');
        $csrf = request(array_replace($post, ['csrf_token' => 'invalid', 'upload_image' => '1']), 'POST', ['session' => $seed, 'files' => file_input([$files['png']])]);
        check($csrf['status'] === 403 && $csrf['session'] === $seed && $csrf['moves'] === [], 'Invalid CSRF cannot change a draft or store images');
        $missing = request(array_replace($editPost, ['id' => '404']), 'POST', ['get' => [], 'session' => $seed, 'files' => file_input([$files['png']])]);
        check(isset($missing['session']['flash_error']) && $missing['moves'] === [] && writes($missing) === [], 'Missing saved announcement does not silently become a new one');

        $draft = request($post + ['save_as' => 'draft'], 'POST', ['session' => $uploaded['session']]);
        $draftWrites = writes($draft);
        check(count($draftWrites) === 1 && $draftWrites[0]['values'][6] === 0 && $draftWrites[0]['values'][8] === null && $draft['workers'] === 0, 'Saving a draft retains inactive and no-queue behavior');
        check(!isset($draft['session']['announcement_drafts']['u7a0']) && $draft['session']['announcement_drafts'] === $otherDrafts, 'Successful save clears only its own cached draft');
        $savedEdit = request(array_replace($post, ['action' => 'edit', 'id' => '41', 'save_as' => 'draft']), 'POST', ['session' => $edited['session']]);
        check(strpos(writes($savedEdit)[0]['sql'], 'UPDATE announcements SET') === 0 && !isset($savedEdit['session']['announcement_drafts']['u7a41']), 'Saving an existing announcement updates the row and clears its cache');
        $publish = request(array_replace($post, ['save_as' => 'publish', 'send_at' => '']));
        check(count(writes($publish)) === 2 && writes($publish)[0]['values'][6] === 1 && $publish['workers'] === 1, 'Explicit publishing keeps existing queue and worker behavior');
        $discard = request($post + ['discard_draft' => '1'], 'POST', ['session' => $uploaded['session']]);
        check($discard['status'] === 303 && $discard['session']['announcement_drafts'] === $otherDrafts && writes($discard) === [], 'Cancel clears only this session draft without deleting an announcement');
        $discardEdit = request($editPost + ['discard_draft' => '1'], 'POST', ['session' => $edited['session']]);
        check($discardEdit['headers']['location'] === '/subdir/admin/announcements.php?sid=fixture-session', 'Cancel preserves URL-session navigation');
        check($discardEdit['session']['announcement_drafts'] === $otherDrafts && writes($discardEdit) === [] && $discardEdit['moves'] === [], 'Canceling an edit clears its cache without changing the saved announcement');

        $html = render_editor($reload);
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($document);
        check($xpath->query('//form[@id="announcement-edit-form" and @method="POST" and @enctype="multipart/form-data"]//input[@type="file" and @name="announcement_images[]" and @multiple]')->length === 1, 'Editor supports native multipart multiple selection');
        check($xpath->query('//script')->length === 0 && $xpath->query('//*[@onclick or @onchange or @onsubmit]')->length === 0, 'Editor requires no JavaScript');
        check($xpath->query('//input[@name="id"]')->length === 0, 'A cached new draft does not gain a fake saved id');
        check($xpath->evaluate('string(//input[@name="title"]/@value)') === $post['title'], 'Draft title is escaped and round-trips through the form');
        check($xpath->evaluate('string(//input[@name="send_at"]/@value)') === $post['send_at'], 'Scheduled send time survives insertion and reload');
        $fresh = render_editor(request([], 'GET'));
        check(strpos($fresh, '1970-') === false, 'A new draft has no fabricated schedule');

        echo 'PASS: ' . $GLOBALS['checks'] . " announcement upload and draft checks\n";
    } finally {
        restore_error_handler();
        foreach ($GLOBALS['fixture_paths'] as $path) {
            unlink($path);
        }
    }
}
