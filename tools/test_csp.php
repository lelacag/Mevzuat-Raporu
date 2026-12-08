<?php
/**
 * Read-only CSP integration checks. Run: php tools/test_csp.php https://www.mevzuatraporu.com
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function check(bool $result, string $label): void {
    if (!$result) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

$origin = rtrim($argv[1] ?? 'https://www.mevzuatraporu.com', '/');
if (!filter_var($origin, FILTER_VALIDATE_URL) || parse_url($origin, PHP_URL_SCHEME) !== 'https') {
    throw new InvalidArgumentException('Provide an HTTPS origin to test');
}

$previousNonce = null;
foreach (['/', '/', '/landing.php', '/giris', '/kayit'] as $path) {
    $headers = [];
    $curl = curl_init($origin . $path);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$headers): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))][] = trim($parts[1]);
            }
            return strlen($line);
        },
    ]);
    $html = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    check($html !== false, "$path HTTP request succeeds: $error");
    check($status === 200, "$path returns 200");
    check(count($headers['content-security-policy'] ?? []) === 1, "$path has one enforced CSP");
    check(($headers['cross-origin-opener-policy'][0] ?? null) === 'same-origin', "$path isolates the top-level browsing context");
    check(($headers['x-frame-options'][0] ?? null) === 'SAMEORIGIN', "$path blocks framing from other origins");
    check(!isset($headers['content-security-policy-report-only']), "$path has no broken report-only policy");

    $policy = $headers['content-security-policy'][0];
    check(preg_match("/'nonce-([A-Za-z0-9+\\/]+={0,2})'/", $policy, $match) === 1, "$path has a style nonce");
    $nonce = $match[1];
    $decodedNonce = base64_decode($nonce, true);
    check($decodedNonce !== false && strlen($decodedNonce) === 16, "$path nonce has 128 bits");
    check($nonce !== $previousNonce, "$path nonce changes between responses");
    $previousNonce = $nonce;
    $expected = "default-src 'self'; script-src 'none'; require-trusted-types-for 'script'; style-src 'self' 'nonce-$nonce'; "
        . "style-src-attr 'none'; img-src 'self' data:; font-src 'self'; connect-src 'self'; "
        . "object-src 'none'; form-action 'self'; base-uri 'self'; frame-ancestors 'self'";
    check($policy === $expected, "$path has the complete expected policy without unsafe exceptions");

    $document = new DOMDocument();
    $previousErrors = libxml_use_internal_errors(true);
    $loaded = $document->loadHTML($html);
    libxml_clear_errors();
    libxml_use_internal_errors($previousErrors);
    check($loaded, "$path HTML can be inspected");
    $xpath = new DOMXPath($document);
    check($xpath->query('//*[@style]')->length === 0, "$path has no inline style attributes");
    check($xpath->query('//script')->length === 0, "$path has no scripts");
    check($xpath->query('//style')->length > 0, "$path retains trusted style blocks");
    foreach ($xpath->query('//style') as $style) {
        check($style->getAttribute('nonce') === $nonce, "$path style nonce matches the response header");
    }
    check($xpath->query('//form[@method="POST" or @method="post"]')->length > 0,
        "$path retains server-side POST forms");
}
