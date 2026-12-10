<?php

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['add_stream_link', 'delete_stream_link'], true)) {
    if (!$admin || !$card || $card['card_type'] !== 'film') {
        http_response_code(403);
        exit('Bu işlem için yönetici olmalısınız.');
    }
    try {
        if ($action === 'add_stream_link') {
            $provider = (string)($_POST['provider'] ?? '');
            if ($provider === '__other__') {
                $provider = (string)($_POST['provider_other'] ?? '');
            }
            community_card_stream_link_add($pdo, $cardId, $provider, (string)($_POST['stream_url'] ?? ''));
        } else {
            $linkId = (string)($_POST['link_id'] ?? '');
            if (!ctype_digit($linkId) || (int)$linkId < 1) {
                throw new InvalidArgumentException('Geçerli bir bağlantı seçin.');
            }
            community_card_stream_link_delete($pdo, $cardId, (int)$linkId);
        }
        $_SESSION['flash'] = 'İzleme bağlantısı kaydedildi.';
        header('Location: ' . $streamRedirect);
        exit;
    } catch (InvalidArgumentException $ex) {
        $error = $ex->getMessage();
    } catch (Throwable $ex) {
        error_log('[COMMUNITY_STREAM_LINKS] ' . $ex->getMessage());
        $error = 'İzleme bağlantısı kaydedilemedi. Lütfen tekrar deneyin.';
    }
}
