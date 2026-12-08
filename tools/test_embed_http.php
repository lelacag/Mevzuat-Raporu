<?php
/** Read-only deployed embed checks.
 * Run: php tools/test_embed_http.php https://example.com group 123
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$origin = rtrim($argv[1] ?? '', '/');
$type = $argv[2] ?? '';
$id = filter_var($argv[3] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$origin_parts = parse_url($origin);
if (!$origin_parts || ($origin_parts['scheme'] ?? '') !== 'https' || empty($origin_parts['host'])
    || isset($origin_parts['user']) || isset($origin_parts['pass'])
    || isset($origin_parts['query']) || isset($origin_parts['fragment'])
    || !in_array($type, ['post', 'group'], true) || $id === false) {
    throw new InvalidArgumentException('Usage: php tools/test_embed_http.php HTTPS_ORIGIN post|group PUBLIC_ID');
}
if (!function_exists('curl_init') || !class_exists('DOMDocument')) {
    throw new RuntimeException('The PHP curl and DOM extensions are required.');
}

function check_embed_http(bool $result, string $label): void {
    if (!$result) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

function request_embed_http(string $url, string $method = 'GET', ?array $fields = null): array {
    $headers = [];
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$headers): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))][] = trim($parts[1]);
            }
            return strlen($line);
        },
    ]);
    if ($fields !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($fields, '', '&', PHP_QUERY_RFC3986));
    }
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if ($body === false) {
        throw new RuntimeException('HTTP request failed: ' . $error);
    }
    return ['status' => $status, 'headers' => $headers, 'body' => $body];
}

function embed_http_document(string $html): DOMXPath {
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $loaded = $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) {
        throw new RuntimeException('Cannot parse the response HTML.');
    }
    return new DOMXPath($document);
}

$query = http_build_query(['type' => $type, 'id' => $id], '', '&', PHP_QUERY_RFC3986);
$view_url = $origin . '/embed.php?' . $query;
$view = request_embed_http($view_url);
check_embed_http($view['status'] === 200, 'Public iframe returns HTTP 200');
check_embed_http(count($view['headers']['content-security-policy'] ?? []) === 1, 'Iframe sends one enforced CSP');
$policy = $view['headers']['content-security-policy'][0];
check_embed_http(str_contains($policy, 'frame-ancestors *')
    && str_contains($policy, "script-src 'none'")
    && str_contains($policy, "require-trusted-types-for 'script'")
    && str_contains($policy, "form-action 'none'"), 'Iframe allows external framing but disables scripts and forms');
check_embed_http(!isset($view['headers']['x-frame-options']), 'No X-Frame-Options header blocks external framing');
check_embed_http(str_contains(implode(', ', $view['headers']['cache-control'] ?? []), 'no-store'), 'Iframe response cannot be cached');
check_embed_http(!isset($view['headers']['set-cookie']), 'Iframe view does not create a session');
$xpath = embed_http_document($view['body']);
check_embed_http($xpath->query('//article[contains(concat(" ", normalize-space(@class), " "), " embed-card ")]')->length === 1, 'Iframe renders one post card');
check_embed_http($xpath->query('//script|//form')->length === 0, 'Iframe contains no scripts or forms');

$code_page = request_embed_http($view_url . '&mode=code');
check_embed_http($code_page['status'] === 200, 'Embed-code page returns HTTP 200');
check_embed_http(count($code_page['headers']['content-security-policy'] ?? []) === 1
    && str_contains($code_page['headers']['content-security-policy'][0], "frame-ancestors 'self'")
    && str_contains($code_page['headers']['content-security-policy'][0], "script-src 'none'")
    && str_contains($code_page['headers']['content-security-policy'][0], "require-trusted-types-for 'script'"), 'Code page retains the normal site CSP');
check_embed_http(str_contains(implode(', ', $code_page['headers']['cache-control'] ?? []), 'no-store'), 'Embed-code page cannot be cached');
$xpath = embed_http_document($code_page['body']);
check_embed_http($xpath->query('//header[contains(concat(" ", normalize-space(@class), " "), " header-container ")]')->length === 1
    && $xpath->query('//footer[contains(concat(" ", normalize-space(@class), " "), " footer-container ")]')->length === 1, 'Code page uses the shared site header and footer');
check_embed_http(trim($xpath->query('//main//h1')->item(0)->textContent ?? '') === 'Bağlantıyı Yerleştir', 'Code page uses the requested heading');
$terms_link = $xpath->query('//main//a[contains(@href, "#icerik-yerlestirme-sartlari")]')->item(0);
check_embed_http($terms_link !== null, 'Code page links to the embed terms');
$terms_parts = parse_url($terms_link->getAttribute('href'));
check_embed_http(is_array($terms_parts)
    && !isset($terms_parts['host']) && str_starts_with($terms_parts['path'] ?? '', '/')
    && ($terms_parts['fragment'] ?? '') === 'icerik-yerlestirme-sartlari', 'Terms link targets an anchor on the same site');
$server_origin = $origin_parts['scheme'] . '://' . $origin_parts['host']
    . (isset($origin_parts['port']) ? ':' . $origin_parts['port'] : '');
$terms_page = request_embed_http($server_origin . $terms_parts['path']);
check_embed_http($terms_page['status'] === 200, 'Rules and terms page returns HTTP 200');
$terms_xpath = embed_http_document($terms_page['body']);
$terms_heading = $terms_xpath->query('//section[@aria-labelledby="icerik-yerlestirme-sartlari"]/h2[@id="icerik-yerlestirme-sartlari"]')->item(0);
check_embed_http($terms_heading !== null && trim($terms_heading->textContent) === 'İçerik Yerleştirme Şartları', 'Rules page contains the linked Turkish embed terms');
$textarea = $xpath->query('//main//textarea[@readonly]')->item(0);
$preview = $xpath->query('//main//iframe[contains(concat(" ", normalize-space(@class), " "), " embed-preview ")]')->item(0);
check_embed_http($textarea !== null && $preview !== null, 'Code page has read-only iframe markup and a preview');
$markup = $textarea->textContent;
check_embed_http((bool)preg_match('~^<iframe src="([^"]+)" title="[^"]+" width="100%" height="400" loading="lazy"></iframe>$~', $markup, $matches), 'Copyable code has the expected iframe shape');
$copied_url = html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
$preview_url = $preview->getAttribute('src');
$copied_parts = parse_url($copied_url);
$preview_parts = parse_url($preview_url);
$copied_query = [];
$preview_query = [];
parse_str($copied_parts['query'] ?? '', $copied_query);
parse_str($preview_parts['query'] ?? '', $preview_query);
check_embed_http(($copied_parts['scheme'] ?? '') === 'https'
    && !isset($preview_parts['scheme']) && !isset($preview_parts['host'])
    && ($preview_parts['path'] ?? '') === ($copied_parts['path'] ?? '')
    && $copied_query === ['type' => $type, 'id' => (string)$id]
    && $preview_query === $copied_query, 'Copied URL is absolute, preview is same-origin, and neither contains a session token');

foreach ([
    '/embed.php?type=event&id=1' => 400,
    '/embed.php?type=post&id=0' => 400,
    '/embed.php?type=post&id=1&mode=invalid' => 400,
] as $path => $expected) {
    check_embed_http(request_embed_http($origin . $path)['status'] === $expected, 'Malformed embed input returns HTTP ' . $expected);
}
check_embed_http(request_embed_http($view_url, 'POST')['status'] === 405, 'Iframe rejects POST requests');
$code_url = $view_url . '&mode=code';
check_embed_http(request_embed_http($code_url, 'POST')['status'] === 405, 'Code page rejects unrelated POST requests');
$accept = request_embed_http($code_url, 'POST', ['cookie_notice_accept' => '1']);
check_embed_http($accept['status'] === 302
    && str_contains(implode(', ', $accept['headers']['set-cookie'] ?? []), 'cookie_notice_accepted=1')
    && str_contains($accept['headers']['location'][0] ?? '', 'mode=code'), 'Code page accepts the shared cookie notice and redirects back');
$reject = request_embed_http($code_url, 'POST', ['cookie_notice_reject' => '1']);
check_embed_http($reject['status'] === 302
    && str_contains($reject['headers']['location'][0] ?? '', 'mode=code')
    && str_contains($reject['headers']['location'][0] ?? '', 'reject_cookies=1'), 'Code page rejects cookies using the shared notice handler');
$homepage = request_embed_http($origin . '/');
check_embed_http($homepage['status'] === 200
    && str_contains(implode(', ', $homepage['headers']['content-security-policy'] ?? []), "frame-ancestors 'self'"), 'The ordinary site still blocks external framing');
