<?php
/**
 * Module: email.php — Email sending via SMTP/PHPMailer or mail() fallback
 */

if (!function_exists('app_smtp_tls_crypto_method')) {
function app_smtp_tls_crypto_method(): int {
    $method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
    if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
        $method |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    }
    return $method;
}
}

if (!function_exists('is_html_email_body')) {
function is_html_email_body(string $body): bool {
    return preg_match('/<\s*(html|body|div|table|tr|td|span|p|a|strong|em|img|style|br|h1|h2|h3)[\s>]/i', $body) === 1;
}
}

if (!function_exists('get_email_public_base_url')) {
function get_email_public_base_url(): string {
    $site_url = '';
    if (defined('SITE_URL') && SITE_URL !== '') {
        $site_url = rtrim((string) SITE_URL, '/');
    } elseif (($env_site_url = getenv('SITE_URL')) !== false && $env_site_url !== '') {
        $site_url = rtrim($env_site_url, '/');
    } elseif (!empty($_SERVER['HTTP_HOST'])) {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443') ? 'https' : 'http';
        $site_url = $scheme . '://' . $_SERVER['HTTP_HOST'];
    }

    $base_path = '';
    if (defined('BASE_PATH') && BASE_PATH !== '') {
        $base_path = trim((string) BASE_PATH, '/');
    } elseif (($env_base_path = getenv('BASE_PATH')) !== false && $env_base_path !== '') {
        $base_path = trim($env_base_path, '/');
    }

    if ($site_url !== '' && $base_path !== '') {
        $site_url .= '/' . $base_path;
    }

    return $site_url;
}
}

if (!function_exists('get_email_logo_path')) {
function get_email_logo_path(): string {
    $png_logo_path = __DIR__ . '/../assets/logo-green2.png';
    if (is_file($png_logo_path) && is_readable($png_logo_path)) {
        return $png_logo_path;
    }
    return '';
}
}

if (!function_exists('get_email_logo_url')) {
/**
 * Absolute HTTPS URL for the logo.
 * Prefer this over data: URIs — Gmail/Outlook/Hotmail strip data: images.
 */
function get_email_logo_url(): string {
    $base = get_email_public_base_url();
    if ($base !== '') {
        return $base . '/assets/logo-green2.png';
    }
    return 'https://www.mevzuatraporu.com/assets/logo-green2.png';
}
}

if (!function_exists('get_email_logo_data_url')) {
/**
 * Backward-compatible name used by templates as {{logo_data_url}}.
 * Returns a public absolute URL (not a data: URI).
 */
function get_email_logo_data_url(): string {
    return get_email_logo_url();
}
}

if (!function_exists('get_email_logo_cid')) {
function get_email_logo_cid(): string {
    return 'mevzuat-logo';
}
}

if (!function_exists('embed_email_logo')) {
/**
 * Swap logo src to a CID reference and attach the PNG inline.
 * Works reliably in Gmail, Outlook, and Hotmail (data: URIs do not).
 *
 * @param object $mail PHPMailer instance
 */
function embed_email_logo($mail, string $html): string {
    $logo_path = get_email_logo_path();
    if ($logo_path === '' || !is_object($mail) || !method_exists($mail, 'addEmbeddedImage')) {
        return $html;
    }

    $cid = get_email_logo_cid();
    $cid_src = 'cid:' . $cid;
    $logo_url = get_email_logo_url();

    // Replace absolute logo URLs (raw + HTML-escaped).
    $html = str_replace(
        [$logo_url, htmlspecialchars($logo_url, ENT_QUOTES, 'UTF-8')],
        [$cid_src, $cid_src],
        $html
    );

    // Rewrite legacy data:image/...;base64,... logos (blocked by Gmail/Hotmail).
    $html = preg_replace(
        '/src=(["\'])data:image\/(?:png|svg\+xml|jpeg|gif);base64,[A-Za-z0-9+\/=]+\\1/i',
        'src=$1' . $cid_src . '$1',
        $html
    ) ?? $html;

    // Catch any remaining logo-green2.png references.
    if (strpos($html, $cid_src) === false && strpos($html, 'logo-green2.png') !== false) {
        $html = preg_replace(
            '/src=(["\'])[^"\']*logo-green2\.png[^"\']*\\1/i',
            'src=$1' . $cid_src . '$1',
            $html
        ) ?? $html;
    }

    // Attach once per PHPMailer instance.
    static $attached_for = [];
    $object_id = spl_object_id($mail);
    if (empty($attached_for[$object_id])) {
        $mail->addEmbeddedImage(
            $logo_path,
            $cid,
            'logo-green2.png',
            'base64',
            'image/png'
        );
        $attached_for[$object_id] = true;
    }

    return $html;
}
}

if (!function_exists('render_email_template')) {
function render_email_template(string $template_name, array $vars = []): string {
    if (!isset($vars['logo_data_url'])) {
        // Public absolute URL for non-SMTP/mail() path; PHPMailer rewrites to cid.
        $vars['logo_data_url'] = get_email_logo_url();
    }
    if (!isset($vars['logo_url'])) {
        $vars['logo_url'] = get_email_logo_url();
    }
    $template_path = __DIR__ . '/../templates/email/' . $template_name;
    if (!is_file($template_path)) {
        return '';
    }
    $content = file_get_contents($template_path);
    foreach ($vars as $key => $value) {
        $content = str_replace('{{' . $key . '}}', (string) $value, $content);
    }
    return $content;
}
}

if (!function_exists('send_verification_email')) {
function send_verification_email(string $email, string $username, string $verification_token): bool {
    $verification_url = full_url(BASE_PATH . '/verify_email.php?token=' . urlencode($verification_token));
    $message = render_email_template('register_verification.html', [
        'site_name' => htmlspecialchars(SITE_NAME, ENT_QUOTES, 'UTF-8'),
        'user_name' => htmlspecialchars($username, ENT_QUOTES, 'UTF-8'),
        'verification_url' => htmlspecialchars($verification_url, ENT_QUOTES, 'UTF-8'),
        'expiry_hours' => '24',
        'site_url' => htmlspecialchars(rtrim(SITE_URL, '/') . BASE_PATH, ENT_QUOTES, 'UTF-8'),
        'support_email' => 'admin@mevzuatraporu.com',
    ]);

    if ($message === '') {
        $message = "Merhaba " . htmlspecialchars($username, ENT_QUOTES, 'UTF-8') . ",\n\n";
        $message .= SITE_NAME . " hesabınızı aktifleştirmek için aşağıdaki bağlantıyı açın:\n\n";
        $message .= $verification_url . "\n\nBu bağlantı 24 saat geçerlidir.";
    }

    return (bool)send_email($email, '[Mevzuat Raporu] E-posta Doğrulama', $message);
}
}

if (!function_exists('render_email_avatar')) {
function render_email_avatar(string $image_url, string $name): string {
    if ($image_url === '') {
        return '';
    }
    return '<p style="margin:0 0 20px;"><img src="'
        . htmlspecialchars(full_url($image_url), ENT_QUOTES, 'UTF-8')
        . '" alt="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8')
        . '" width="80" height="80" border="0" style="display:block;width:80px;height:80px;border:0;border-radius:50%;object-fit:cover;" /></p>';
}
}

if (!function_exists('render_standard_email')) {
function render_standard_email(string $subject, string $body_text, string $avatar_html = ''): string {
    $site_url = defined('SITE_URL') ? rtrim(SITE_URL, '/') . BASE_PATH : BASE_PATH;
    // Apply the same BBCode/rich-text markers used on the site (announcements, posts).
    // email_body_to_html falls back to escape+nl2br when render_rich_text is unavailable.
    $body_html = function_exists('email_body_to_html')
        ? email_body_to_html($body_text)
        : nl2br(htmlspecialchars($body_text, ENT_QUOTES, 'UTF-8'));
    return render_email_template('standard_email.html', [
        'subject' => htmlspecialchars($subject, ENT_QUOTES, 'UTF-8'),
        'site_name' => htmlspecialchars(SITE_NAME, ENT_QUOTES, 'UTF-8'),
        'site_url' => htmlspecialchars($site_url, ENT_QUOTES, 'UTF-8'),
        'support_email' => defined('MAIL_FROM_EMAIL') ? htmlspecialchars(MAIL_FROM_EMAIL, ENT_QUOTES, 'UTF-8') : 'support@mevzuatraporu.com',
        'body_html' => $body_html,
        'avatar_html' => $avatar_html,
    ]);
}
}

if (!function_exists('prepare_email_message')) {
/** @return array{subject: string, html: string, text: string} */
function prepare_email_message(string $subject, string $body): array {
    if (is_html_email_body($body)) {
        $html = $body;
        $text = strip_tags(preg_replace('/<a[^>]*href="([^"]+)"[^>]*>(.*?)<\/a>/i', '$2 ($1)', $body));
    } else {
        $html = render_standard_email($subject, $body);
        $text = function_exists('strip_bbcode_markers') ? strip_bbcode_markers($body) : $body;
    }
    if ($html === '') {
        throw new RuntimeException('Email rendering produced an empty message.');
    }
    return ['subject' => $subject, 'html' => $html, 'text' => $text];
}
}

if (!function_exists('send_email')) {
function send_email($to, $subject, $body) {
    try {
        $message = prepare_email_message($subject, $body);
    } catch (RuntimeException $e) {
        error_log('[MAIL] Rendering failed: ' . $e->getMessage());
        return false;
    }
    return send_email_message($to, $message['subject'], $message['html'], $message['text']);
}
}

if (!function_exists('send_email_message')) {
function send_email_message($to, $subject, string $html, string $text) {
    if ($html === '') {
        error_log('[MAIL] Refusing to send an empty rendered message.');
        return false;
    }
    $from_email = defined('MAIL_FROM_EMAIL') ? MAIL_FROM_EMAIL : 'no-reply@example.com';
    $from_name = defined('MAIL_FROM_NAME') ? MAIL_FROM_NAME : SITE_NAME;

    $smtp_host = defined('SMTP_HOST') ? SMTP_HOST : getenv('SMTP_HOST');
    $smtp_port = defined('SMTP_PORT') ? SMTP_PORT : intval(getenv('SMTP_PORT') ?: 587);
    $smtp_user = defined('SMTP_USER') ? SMTP_USER : getenv('SMTP_USER');
    $smtp_pass = defined('SMTP_PASS') ? SMTP_PASS : getenv('SMTP_PASS');
    $smtp_secure = defined('SMTP_SECURE') ? SMTP_SECURE : (getenv('SMTP_SECURE') ?: 'tls');

    if (empty($smtp_host) && !empty($smtp_user) && !empty($smtp_pass)) {
        $smtp_host = 'smtp.gmail.com';
    }

    $smtpConfigured = !empty($smtp_host) && !empty($smtp_user) && !empty($smtp_pass);
    error_log(sprintf('[MAIL] send_email(%s) smtp_host=%s smtp_user=%s smtp_pass=%s phpmailer=%s',
        $to, $smtp_host ?: 'NONE', $smtp_user ? 'SET' : 'NONE', $smtp_pass ? 'SET' : 'NONE',
        class_exists('PHPMailer\PHPMailer\PHPMailer') ? 'yes' : 'no'));

    // Load PHPMailer if available
    $phpmailer_dir = __DIR__ . '/../vendor/phpmailer/src';
    if (is_dir($phpmailer_dir)) {
        require_once $phpmailer_dir . '/Exception.php';
        require_once $phpmailer_dir . '/PHPMailer.php';
        require_once $phpmailer_dir . '/SMTP.php';
    }

    if ($smtpConfigured) {
        if (!class_exists('PHPMailer\PHPMailer\PHPMailer')) {
            error_log('[MAIL] SMTP configured but PHPMailer not available; cannot send via SMTP for ' . $to);
            @file_put_contents('/tmp/mail_debug.log', date('c') . " SMTP configured but PHPMailer missing for $to\n", FILE_APPEND);
            return false;
        }

        if (!class_exists('AppPostQuantumSMTP', false)) {
            class AppPostQuantumSMTP extends PHPMailer\PHPMailer\SMTP {
                public static function tlsCryptoMethod(): int
                {
                    return app_smtp_tls_crypto_method();
                }

                public function startTLS()
                {
                    if (!$this->sendCommand('STARTTLS', 'STARTTLS', 220)) {
                        return false;
                    }

                    set_error_handler(function () {
                        call_user_func_array([$this, 'errorHandler'], func_get_args());
                    });
                    try {
                        $cryptoOk = stream_socket_enable_crypto(
                            $this->smtp_conn,
                            true,
                            self::tlsCryptoMethod()
                        );
                    } finally {
                        restore_error_handler();
                    }

                    return (bool) $cryptoOk;
                }
            }
        }

        error_log('[MAIL] Using PHPMailer via SMTP host ' . $smtp_host . ' for ' . $to);
        try {
            $mail = new PHPMailer\PHPMailer\PHPMailer(true);
            $mail->setSMTPInstance(new AppPostQuantumSMTP());
            $mail->isSMTP();
            $mail->Host = $smtp_host;
            $mail->Port = $smtp_port;
            $mail->SMTPAuth = true;
            $mail->Username = $smtp_user;
            $mail->Password = $smtp_pass;
            $mail->SMTPSecure = $smtp_secure;
            $mail->SMTPOptions = [
                'ssl' => [
                    'crypto_method' => AppPostQuantumSMTP::tlsCryptoMethod(),
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'allow_self_signed' => false,
                ],
            ];
            $mail->CharSet = 'UTF-8';
            $from_address = !empty($smtp_user) ? $smtp_user : $from_email;
            $mail->setFrom($from_address, $from_name);
            if (!empty($from_email) && $from_address !== $from_email) {
                $mail->addReplyTo($from_email, $from_name);
            }
            $mail->addAddress($to);
            $mail->Subject = $subject;
            $mail->isHTML(true);
            $mail->AltBody = $text;
            // Gmail/Hotmail/Outlook strip data: URIs; embed logo as inline CID attachment.
            $mail->Body = embed_email_logo($mail, $html);
            if ($mail->send()) {
                error_log('[MAIL] PHPMailer send ok for ' . $to);
                @file_put_contents('/tmp/mail_debug.log', date('c') . " PHPMailer ok to $to\n", FILE_APPEND);
                return true;
            }
            error_log('[MAIL] PHPMailer send failed for ' . $to);
            @file_put_contents('/tmp/mail_debug.log', date('c') . " PHPMailer failed to $to\n", FILE_APPEND);
        } catch (Exception $e) {
            error_log('[MAIL] PHPMailer error: ' . $e->getMessage());
            @file_put_contents('/tmp/mail_debug.log', date('c') . " PHPMailer error to $to: " . $e->getMessage() . "\n", FILE_APPEND);
        }
        return false;
    }

    error_log('[MAIL] Falling back to mail() for ' . $to);
    @file_put_contents('/tmp/mail_debug.log', date('c') . " mail() fallback for $to\n", FILE_APPEND);
    $headers = "From: " . $from_name . " <" . $from_email . ">\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
    $headers .= "Content-Transfer-Encoding: 8bit\r\n";
    $headers .= "X-Mailer: PHP/" . phpversion() . " (Mevzuat Raporu)\r\n";
    $headers .= "Date: " . date(DATE_RFC2822) . "\r\n";
    $headers .= "Message-ID: <" . substr(bin2hex(random_bytes(16)), 0, 16) . "@" . preg_replace('/[^A-Za-z0-9\.\-]/', 'mail', parse_url($from_email, PHP_URL_HOST) ?: 'mevzuatraporu.com') . ">\r\n";
    if (defined('MAIL_ENABLED') && MAIL_ENABLED) {
        $additional_params = '';
        if (!empty($from_email)) {
            $additional_params = '-f' . escapeshellarg($from_email);
        }
        $sent = mail($to, $subject, $html, $headers, $additional_params);
        @file_put_contents('/tmp/mail_debug.log', date('c') . " mail() to $to " . ($sent ? 'OK' : 'FAILED') . "\n", FILE_APPEND);
        return $sent;
    } else {
        error_log('[MAIL] Mail disabled (MAIL_ENABLED=false) - not sending to ' . $to);
        @file_put_contents('/tmp/mail_debug.log', date('c') . " mail disabled for $to\n", FILE_APPEND);
        return false;
    }
}
} // end guard

/**
 * Remove BBCode-like markers for plain-text email alternatives.
 * Keeps link/image target text or URLs so content remains readable.
 */
if (!function_exists('strip_bbcode_markers')) {
function strip_bbcode_markers(string $text): string {
    $t = (string) $text;
    // [link url="..."]label[/link] → label (url)
    $t = preg_replace_callback('/\[link\s+url=(?:"([^"]+)"|([^\s\]]+))\](.*?)\[\/link\]/is', function ($m) {
        $url = $m[1] !== '' ? $m[1] : $m[2];
        $label = trim($m[3]);
        if ($label === '' || strcasecmp($label, $url) === 0) {
            return $url;
        }
        return $label . ' (' . $url . ')';
    }, $t) ?? $t;
    // [image]/img]URL[/...] → URL
    $t = preg_replace('/\[(?:image|img)\](.*?)\[\/(?:image|img)\]/is', '$1', $t) ?? $t;
    // [spoiler=label]...[/spoiler] / [ekstra]...[/ekstra] → label: content
    $t = preg_replace_callback('/\[(?:spoiler|ekstra)(?:=([^\]]+))?\](.*?)\[\/(?:spoiler|ekstra)\]/is', function ($m) {
        $label = isset($m[1]) && trim($m[1]) !== '' ? trim($m[1]) : 'Ekstra';
        return $label . ":\n" . trim($m[2]);
    }, $t) ?? $t;
    // Simple paired tags: keep inner text only
    $t = preg_replace('/\[(?:b|i|u|h[1-3]|code|kod)(?:=[^\]]*)?\](.*?)\[\/(?:b|i|u|h[1-3]|code|kod)\]/is', '$1', $t) ?? $t;
    // Any leftover bare markers
    $t = preg_replace('/\[\/?(?:b|i|u|h[1-3]|code|kod|spoiler|ekstra|link|image|img)(?:=[^\]]*)?\]/i', '', $t) ?? $t;
    return $t;
}
} // end guard: strip_bbcode_markers

/**
 * Convert a plain-text email body to safe HTML with clickable links.
 * Prefer site BBCode/rich-text rendering so announcement emails match the web view.
 */
if (!function_exists('absolutize_email_html_urls')) {
/**
 * Rewrite root-relative href/src values to absolute URLs for email clients.
 */
function absolutize_email_html_urls(string $html): string {
    $base = rtrim(get_email_public_base_url(), '/');
    if ($base === '') {
        return $html;
    }
    return preg_replace_callback(
        '/\b(href|src)=(["\'])(\/(?!\/)[^"\']*)\2/i',
        function ($m) use ($base) {
            return $m[1] . '=' . $m[2] . $base . $m[3] . $m[2];
        },
        $html
    ) ?? $html;
}
} // end guard: absolutize_email_html_urls

if (!function_exists('email_body_to_html')) {
function email_body_to_html(string $body): string {
    if (is_html_email_body($body)) {
        return absolutize_email_html_urls($body);
    }
    if (function_exists('render_rich_text')) {
        // Flatten generated image wrappers (including legacy nesting) without relying on site CSS.
        $html = preg_replace(
            '~(?:<figure class="embedded-image-wrap">)+<img class="announcement-image" ([^>]+) loading="lazy">(?:</figure>)+~',
            '<div class="embedded-image-wrap" align="center" style="margin:18px 0;text-align:center;">'
                . '<img class="announcement-image" $1 style="display:inline-block;max-width:100%;height:auto;vertical-align:middle;border:0;"></div>',
            render_rich_text($body)
        );
        if ($html === null) {
            throw new RuntimeException('Email image formatting failed: ' . preg_last_error_msg());
        }
        return absolutize_email_html_urls($html);
    }

    // First escape everything
    $safe = htmlspecialchars($body, ENT_QUOTES, 'UTF-8');
    // Then convert URLs into clickable <a> tags (already-escaped text)
    $safe = preg_replace(
        '~(https?://[^\s<>&"]+(?:&amp;[^\s<>&"]+)*)~i',
        '<a href="$1" style="color:#1e88e5;text-decoration:underline;">$1</a>',
        $safe
    );
    // Fix &amp; back to & inside href attributes only
    $safe = preg_replace_callback(
        '~href="([^"]*)"~',
        function ($m) { return 'href="' . str_replace('&amp;', '&', $m[1]) . '"'; },
        $safe
    );
    return nl2br($safe);
}
} // end guard: email_body_to_html
