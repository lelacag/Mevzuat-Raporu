<?php

if (!function_exists('resolve_mention')) {
function resolve_mention($name) {
    $parts = explode(' ', $name, 2);
    $candidates = [$name];
    if (count($parts) === 2) {
        $candidates[] = $parts[0];
    }

    foreach ($candidates as $candidate) {
        $user = get_user_by_username($candidate) ?: get_user_by_slug($candidate);
        if (!$user && strpos($candidate, ' ') !== false) {
            $hyphenated = str_replace(' ', '-', $candidate);
            $user = get_user_by_username($hyphenated) ?: get_user_by_slug($hyphenated);
        }
        if ($user) {
            return [
                'user' => $user,
                'name' => $candidate,
                'rest' => $candidate === $name ? '' : ' ' . $parts[1],
            ];
        }
    }
    return null;
}
}

if (!function_exists('render_mention_match')) {
function render_mention_match($match, $require_user = false) {
    $name = $match[1];
    $resolved = null;
    if (($require_user || strpos($name, ' ') !== false)
        && function_exists('get_user_by_username') && function_exists('get_user_by_slug')) {
        $resolved = resolve_mention($name);
    }
    if (!$resolved && $require_user) {
        return $match[0];
    }
    if ($resolved) {
        $display = $resolved['name'];
        $rest = $resolved['rest'];
        $username = $resolved['user']['username'];
    } else {
        $parts = explode(' ', $name, 2);
        $display = $parts[0];
        $rest = isset($parts[1]) ? ' ' . $parts[1] : '';
        $username = $display;
    }
    return '<a href="' . htmlspecialchars(profile_url($username), ENT_QUOTES, 'UTF-8') . '">@'
        . htmlspecialchars($display, ENT_QUOTES, 'UTF-8') . '</a>' . $rest;
}
}

if (!function_exists('resolve_mention_decisions')) {
function resolve_mention_decisions($text, array $choices = []) {
    $matched = preg_match_all('/@([\p{L}\p{N}_-]+(?: [\p{L}\p{N}_-]+)?)/u', $text, $matches, PREG_OFFSET_CAPTURE);
    if ($matched === false) {
        throw new InvalidArgumentException('Mention text must be valid UTF-8');
    }

    $mentions = [];
    $questions = [];
    foreach ($matches[1] as $index => [$name, $nameOffset]) {
        $parts = explode(' ', $name, 2);
        $resolved = resolve_mention($name);
        $full = count($parts) === 2 && $resolved && $resolved['name'] === $name ? $resolved['user'] : null;
        $firstResolved = $full ? resolve_mention($parts[0]) : $resolved;
        $first = $firstResolved['user'] ?? null;
        $start = $nameOffset - 1;
        $selected = $first;
        $length = strlen($parts[0]) + 1;

        $ambiguous = $full && (!$first || (int)$first['id'] !== (int)$full['id']);
        if ($ambiguous || array_key_exists($index, $choices)) {
            $choice = $choices[$index] ?? null;
            $fullChoice = $full ? 'full:' . (int)$full['id'] : null;
            $firstChoice = $first ? 'first:' . (int)$first['id'] : null;
            $allowed = array_filter([$fullChoice, $firstChoice, 'none']);
            if (!is_string($choice) || !in_array($choice, $allowed, true)) {
                $questions[$index] = ['text' => '@' . $name, 'full' => $full, 'first' => $first];
                continue;
            }
            if ($fullChoice !== null && $choice === $fullChoice) {
                $selected = $full;
                $length = strlen($name) + 1;
            } elseif ($choice === 'none') {
                $selected = null;
                $length = strlen($name) + 1;
            }
        } elseif ($full) {
            $selected = $full;
            $length = strlen($name) + 1;
        }

        $mentions[] = [
            'offset' => $start,
            'length' => $length,
            'user_id' => $selected ? (int)$selected['id'] : null,
        ];
    }
    return ['mentions' => $mentions, 'questions' => $questions];
}
}

if (!function_exists('mention_hidden_inputs')) {
function mention_hidden_inputs($name, $value) {
    if (is_array($value)) {
        $html = '';
        foreach ($value as $key => $item) {
            $html .= mention_hidden_inputs($name . '[' . $key . ']', $item);
        }
        return $html;
    }
    if (!is_string($value)) {
        throw new InvalidArgumentException('Invalid confirmation form field');
    }
    return '<input type="hidden" name="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8')
        . '" value="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '">';
}
}

if (!function_exists('confirm_mention_request')) {
function confirm_mention_request($text, $field = 'content') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        throw new LogicException('Mention confirmation requires a POST request');
    }
    $allChoices = $_POST['mention_choice'] ?? [];
    if (!is_array($allChoices)) {
        $allChoices = [];
    }
    $choices = isset($allChoices[$field]) && is_array($allChoices[$field])
        ? $allChoices[$field] : [];
    if ($choices && !verify_csrf_token($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Invalid CSRF token');
    }
    $result = resolve_mention_decisions($text, $choices);
    if (!$result['questions']) {
        return $result['mentions'];
    }
    $questions = resolve_mention_decisions($text)['questions'];
    foreach ($result['questions'] as $index => $question) {
        $questions[$index] = $question;
    }
    ksort($questions);
    $post = $_POST;
    $files = $_FILES;
    require_once __DIR__ . '/../includes/header.php';
    require __DIR__ . '/../templates/mention-confirmation.php';
    require __DIR__ . '/../includes/footer.php';
    exit;
}
}

if (!function_exists('prepare_post_mention_confirmation')) {
function prepare_post_mention_confirmation($content, $trimContent = true) {
    if (!mention_resolution_enabled()) {
        return null;
    }
    $_POST['content'] = $content;
    $text = censor_bad_words($trimContent ? trim($content) : $content)['clean'];
    return ['text' => $text, 'mentions' => confirm_mention_request($text)];
}
}

if (!function_exists('validate_mention_resolution')) {
function validate_mention_resolution($text, array $mentions) {
    $previousEnd = 0;
    foreach ($mentions as $mention) {
        $offset = $mention['offset'] ?? null;
        $length = $mention['length'] ?? null;
        $userId = $mention['user_id'] ?? null;
        if (!is_int($offset) || !is_int($length) || $offset < $previousEnd || $length <= 0
            || $offset + $length > strlen($text) || ($userId !== null && (!is_int($userId) || $userId <= 0))
            || !preg_match('/^@[\p{L}\p{N}_-]+(?: [\p{L}\p{N}_-]+)?$/u', substr($text, $offset, $length))) {
            throw new InvalidArgumentException('Invalid mention resolution');
        }
        $previousEnd = $offset + $length;
    }
}
}

if (!function_exists('save_mention_resolution')) {
function save_mention_resolution(PDO $pdo, $type, $contentId, $text, array $mentions) {
    if (!$pdo->inTransaction()) {
        throw new LogicException('Mention resolutions must be saved in the content transaction');
    }
    if (!in_array($type, ['post', 'group_post', 'group_comment', 'event_comment'], true) || (int)$contentId <= 0) {
        throw new InvalidArgumentException('Invalid mention content identity');
    }
    validate_mention_resolution($text, $mentions);
    $params = [$type, (int)$contentId];
    $pdo->prepare('DELETE FROM mention_resolution_targets WHERE content_type = ? AND content_id = ?')->execute($params);
    $existing = $pdo->prepare('SELECT 1 FROM mention_resolutions WHERE content_type = ? AND content_id = ?');
    $existing->execute($params);
    if ($existing->fetchColumn()) {
        $pdo->prepare('UPDATE mention_resolutions SET content_sha256 = ? WHERE content_type = ? AND content_id = ?')
            ->execute([hash('sha256', $text), ...$params]);
    } else {
        $pdo->prepare('INSERT INTO mention_resolutions (content_type, content_id, content_sha256) VALUES (?, ?, ?)')
            ->execute([$type, (int)$contentId, hash('sha256', $text)]);
    }
    $insert = $pdo->prepare(
        'INSERT INTO mention_resolution_targets (content_type, content_id, byte_offset, byte_length, user_id) VALUES (?, ?, ?, ?, ?)'
    );
    foreach ($mentions as $mention) {
        $insert->execute([$type, (int)$contentId, $mention['offset'], $mention['length'], $mention['user_id']]);
    }
}

    if (!function_exists('queue_mention_delivery')) {
    function queue_mention_delivery(PDO $pdo, $type, $contentId) {
        if (!$pdo->inTransaction()) {
            throw new LogicException('Mention delivery must be queued in the content transaction');
        }
        if (!in_array($type, ['post', 'group_post', 'group_comment'], true) || (int)$contentId <= 0) {
            throw new InvalidArgumentException('Invalid queued mention content identity');
        }
        $pdo->prepare('INSERT INTO mention_delivery_queue (content_type, content_id) VALUES (?, ?)')
            ->execute([$type, (int)$contentId]);
    }
    }
}

    if (!function_exists('protect_mention_resolution')) {
    function protect_mention_resolution($text, $mentions) {
        if ($mentions === null || !$mentions) {
            return [$text, []];
        }
        validate_mention_resolution($text, $mentions);
        do {
            $prefix = '__MENTION_' . bin2hex(random_bytes(16)) . '_';
        } while (strpos($text, $prefix) !== false);
        $tokens = [];
        foreach (array_reverse($mentions, true) as $index => $mention) {
            $token = $prefix . $index . '__';
            $tokens[$token] = [
                'display' => substr($text, $mention['offset'], $mention['length']),
                'user_id' => $mention['user_id'],
            ];
            $text = substr_replace($text, $token, $mention['offset'], $mention['length']);
        }
        return [$text, $tokens];
    }
    }

    if (!function_exists('restore_mention_resolution')) {
    function restore_mention_resolution($html, array $tokens) {
        if (!$tokens) {
            return $html;
        }
        $plain = [];
        $linked = [];
        $users = [];
        foreach ($tokens as $token => $mention) {
            $plain[$token] = htmlspecialchars($mention['display'], ENT_QUOTES, 'UTF-8');
            $linked[$token] = $plain[$token];
            $id = $mention['user_id'];
            if ($id !== null) {
                if (!array_key_exists($id, $users)) {
                    if (function_exists('get_user')) {
                        $users[$id] = get_user($id);
                    } elseif (function_exists('query')) {
                        $users[$id] = query('SELECT id, username FROM users WHERE id = ? AND deleted_at IS NULL', [$id])->fetch();
                    } else {
                        throw new LogicException('Mention user lookup is unavailable');
                    }
                }
                if ($users[$id]) {
                    $linked[$token] = '<a href="' . htmlspecialchars(profile_url($users[$id]['username']), ENT_QUOTES, 'UTF-8')
                        . '">' . $plain[$token] . '</a>';
                }
            }
        }
        return preg_replace_callback('~<(a|pre|code)\b[^>]*>.*?</\1>|<[^>]*>|[^<]+~is', function ($match) use ($plain, $linked) {
            return strtr($match[0], $match[0][0] === '<' ? $plain : $linked);
        }, $html);
    }
    }

    if (!function_exists('mention_resolution_enabled')) {
    function mention_resolution_enabled() {
        return getenv('MENTION_CONFIRMATION_ENABLED') === '1';
    }
    }

    if (!function_exists('content_mention_resolution')) {
    function content_mention_resolution($type, $contentId, $text) {
        if (!mention_resolution_enabled() || (int)$contentId <= 0) {
            return null;
        }
        return load_mention_resolution(db_connect(), $type, $contentId, $text);
    }
    }
if (!function_exists('load_mention_resolution')) {
function load_mention_resolution(PDO $pdo, $type, $contentId, $text) {
    $params = [$type, (int)$contentId];
    $stmt = $pdo->prepare('SELECT content_sha256 FROM mention_resolutions WHERE content_type = ? AND content_id = ?');
    $stmt->execute($params);
    $hash = $stmt->fetchColumn();
    if ($hash === false) {
        return null;
    }
    if (!hash_equals($hash, hash('sha256', $text))) {
        throw new UnexpectedValueException('Mention resolution does not match content');
    }
    $stmt = $pdo->prepare(
        'SELECT byte_offset, byte_length, user_id FROM mention_resolution_targets WHERE content_type = ? AND content_id = ? ORDER BY byte_offset'
    );
    $stmt->execute($params);
    return array_map(function ($row) {
        return [
            'offset' => (int)$row['byte_offset'],
            'length' => (int)$row['byte_length'],
            'user_id' => $row['user_id'] === null ? null : (int)$row['user_id'],
        ];
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));
}
}

if (!function_exists('notify_confirmed_mentions')) {
function notify_confirmed_mentions(array $mentions, $actorId, $type, $targetUrl, $groupId = null, $privateGroup = false) {
    if (!in_array($type, ['group', 'event'], true) || !is_string($targetUrl) || $targetUrl === ''
        || ($type === 'group' && (int)$groupId <= 0)) {
        throw new InvalidArgumentException('Invalid mention notification context');
    }

    $recipients = [];
    foreach ($mentions as $mention) {
        $id = $mention['user_id'] ?? null;
        if ($id === null || (int)$id === (int)$actorId || isset($recipients[$id])) {
            continue;
        }
        $recipients[$id] = true;
        $user = get_user($id);
        if (!$user) {
            continue;
        }
        $admin = ($user['role'] ?? '') === 'admin';
        if (!$admin && ($type === 'event' || $privateGroup)) {
            foreach (get_user_roles($id) as $role) {
                if (($role['key'] ?? '') === 'superadmin') {
                    $admin = true;
                    break;
                }
            }
        }
        if ($type === 'event' && !$admin && !is_user_premium($id)) {
            continue;
        }
        if ($type === 'group' && $privateGroup && !$admin && !is_group_member((int)$groupId, (int)$id)) {
            continue;
        }
        create_notification((int)$id, 'mention', (int)$actorId, null, $targetUrl, true);
    }
}
}
