<?php
require_once __DIR__ . '/../modules/email.php';

$method = app_smtp_tls_crypto_method();
if (($method & STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT) !== STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT) {
    throw new RuntimeException('SMTP TLS must allow TLS 1.2');
}
if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')
    && ($method & STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) {
    throw new RuntimeException('SMTP TLS must allow TLS 1.3');
}
if (defined('STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT')
    && ($method & STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT) === STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT) {
    throw new RuntimeException('SMTP TLS must reject TLS 1.1');
}

echo "SMTP TLS profile test passed.\n";
