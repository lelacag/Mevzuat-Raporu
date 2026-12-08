<?php
putenv('APP_SIGN_KEY=' . base64_encode(str_repeat('s', 32)));
putenv('APP_ED25519_PRIVATE_KEY_BASE64=not-a-valid-key');
putenv('APP_ED25519_PUBLIC_KEY_BASE64=not-a-valid-key');

require_once __DIR__ . '/../includes/crypto.php';

$payload = 'post-quantum-token-signature-test';
$signature = app_sign_payload_base64($payload);
$signatureRaw = _app_base64url_decode($signature);

if (strlen($signatureRaw) !== 64) {
    throw new RuntimeException('Expected a 64-byte HMAC-SHA-512 signature');
}
if (!app_verify_payload_base64($payload, $signature)) {
    throw new RuntimeException('HMAC-SHA-512 signature verification failed');
}
if (app_verify_payload_base64($payload . '-changed', $signature)) {
    throw new RuntimeException('Modified payload unexpectedly verified');
}

putenv('APP_SIGN_KEY=');
putenv('URL_SESSION_SECRET=short');
try {
    get_app_sign_key();
    throw new RuntimeException('Short URL_SESSION_SECRET unexpectedly accepted');
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'URL_SESSION_SECRET must contain at least 32 bytes') {
        throw $e;
    }
}

echo "Crypto signing tests passed.\n";
