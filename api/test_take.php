<?php
/**
 * Handle Tahlil / test submission from no-JS form posts.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions_legacy.php';

$user_id = get_current_user_id();
$test_id = isset($_POST['test_id']) ? (int)$_POST['test_id'] : 0;
$referer = $_POST['referer'] ?? $_SERVER['HTTP_REFERER'] ?? BASE_PATH . '/';
$referer = validate_referer($referer, BASE_PATH . '/', false);

if (empty($_POST['csrf_token']) || !verify_csrf_token($_POST['csrf_token'])) {
    $_SESSION['flash_error'] = 'Geçersiz istek (CSRF).';
    header('Location: ' . $referer);
    exit;
}

if (!$test_id) {
    $_SESSION['flash_error'] = 'Geçersiz Tahlil IDsi.';
    header('Location: ' . $referer);
    exit;
}

$test = get_test_by_id($test_id);
if (!$test) {
    $_SESSION['flash_error'] = 'Tahlil bulunamadı.';
    header('Location: ' . $referer);
    exit;
}

$answers = [];
foreach ($_POST as $key => $value) {
    if (preg_match('/^q_([0-9]+)$/', $key, $matches)) {
        $question_id = (int)$matches[1];
        $option_id = is_numeric($value) ? (int)$value : 0;
        if ($question_id > 0 && $option_id > 0) {
            $answers[$question_id] = $option_id;
        }
    }
}

if (empty($answers)) {
    $_SESSION['flash_error'] = 'Lütfen tüm soruları cevaplayın.';
    header('Location: ' . $referer);
    exit;
}

// Ensure every question has an answer.
foreach ($test['questions'] as $question) {
    if (!isset($answers[(int)$question['id']])) {
        $_SESSION['flash_error'] = 'Lütfen tüm soruları cevaplayın.';
        header('Location: ' . $referer);
        exit;
    }
}

// Calculate the result and store the attempt (guests are stored with a NULL user_id).
$sum = 0;
foreach ($test['questions'] as $question) {
    $qid = (int)$question['id'];
    $selected_option_id = $answers[$qid] ?? 0;
    $matched = false;
    foreach ($question['options'] as $option) {
        if ((int)$option['id'] === $selected_option_id) {
            $sum += (int)$option['points'];
            $matched = true;
            break;
        }
    }
    if (!$matched) {
        $_SESSION['flash_error'] = 'Geçersiz seçenek gönderildi.';
        header('Location: ' . $referer);
        exit;
    }
}

$result = get_test_result_for_score($test, $sum);

{
    try {
        $saved = record_test_attempt($user_id ?: null, $test_id, $answers, true);
    } catch (Throwable $e) {
        error_log('api/test_take.php record_test_attempt error: ' . $e->getMessage());
        $_SESSION['flash_error'] = 'Tahlil sonucu kaydedilemedi. Lütfen tekrar deneyin.';
        header('Location: ' . $referer);
        exit;
    }
    if (isset($saved['error'])) {
        $_SESSION['flash_error'] = 'Tahlil sonucu kaydedilemedi. Lütfen tekrar deneyin.';
        header('Location: ' . $referer);
        exit;
    }
}

$_SESSION['test_results'][$test_id] = $result;

// New flow: show the result on its own page instead of back on the referer.
$seo_slug = $test['slug'] ?? (function_exists('generate_slug') ? generate_slug($test['title']) . '-' . $test['id'] : 'tahlil-' . $test['id']);
$result_url = BASE_PATH . '/tahlil/' . rawurlencode($seo_slug) . '/' . (int)$test['id'] . '/sonuc';
if (!empty($referer)) {
    $result_url .= '?ref=' . rawurlencode($referer);
}
header('Location: ' . $result_url);
exit;
