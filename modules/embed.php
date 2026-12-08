<?php

function embed_is_published($scheduled_at): bool {
    if ($scheduled_at === null || $scheduled_at === '') {
        return true;
    }

    $timestamp = schedule_post_utc_timestamp($scheduled_at);
    if ($timestamp === null) {
        error_log('embed: invalid scheduled publication time');
        return false;
    }
    return $timestamp <= time();
}

function embed_url(string $type, int $id, bool $show_code = false): string {
    if (!in_array($type, ['post', 'group'], true) || $id < 1) {
        throw new InvalidArgumentException('Invalid embed target');
    }
    $params = ['type' => $type, 'id' => $id];
    if ($show_code) {
        $params['mode'] = 'code';
    }
    return BASE_PATH . '/embed.php?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function embed_iframe_code(string $type, int $id): string {
    $url = full_url(embed_url($type, $id));
    return '<iframe src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8')
        . '" title="Mevzuat Raporu gönderisi" width="100%" height="400" loading="lazy"></iframe>';
}

function embed_share_url(string $type, array $post, ?array $author): ?string {
    if (!in_array($type, ['post', 'group'], true)) {
        throw new InvalidArgumentException('Invalid embed type');
    }
    if (!$author || (int)($post['id'] ?? 0) < 1
        || !array_key_exists('deleted_at', $post) || !array_key_exists('scheduled_at', $post)
        || !empty($post['deleted_at']) || !embed_is_published($post['scheduled_at'])) {
        return null;
    }

    if ($type === 'post') {
        if (!array_key_exists('parent_id', $post) || !empty($post['parent_id'])
            || (int)($post['approved'] ?? 0) !== 1
            || (empty($author['is_approved']) && ($author['role'] ?? '') !== 'rookie')) {
            return null;
        }
    } else {
        $privacy = $post['group_is_private'] ?? $post['is_private'] ?? null;
        if ($privacy !== 0 && $privacy !== '0') {
            return null;
        }
    }

    return embed_url($type, (int)$post['id'], true);
}

function embed_row_is_public(string $type, array $row): bool {
    if (!in_array($type, ['post', 'group'], true)) {
        throw new InvalidArgumentException('Invalid embed type');
    }
    $required = ['deleted_at', 'author_deleted_at', 'scheduled_at'];
    $required = array_merge($required, $type === 'post'
        ? ['parent_id', 'approved', 'author_is_approved', 'author_role', 'author_post_number']
        : ['group_is_private']);
    foreach ($required as $field) {
        if (!array_key_exists($field, $row)) {
            throw new UnexpectedValueException('Missing embed visibility field: ' . $field);
        }
    }
    if (!empty($row['deleted_at']) || !empty($row['author_deleted_at'])
        || !embed_is_published($row['scheduled_at'])) {
        return false;
    }

    if ($type === 'group') {
        return $row['group_is_private'] === 0 || $row['group_is_private'] === '0';
    }

    if (!empty($row['parent_id']) || (int)$row['approved'] !== 1) {
        return false;
    }
    return (int)$row['author_is_approved'] === 1
        || ($row['author_role'] === 'rookie'
            && (int)$row['author_post_number'] > 0
            && (int)$row['author_post_number'] <= 10);
}

function get_public_embed_post(string $type, int $id): ?array {
    if (!in_array($type, ['post', 'group'], true) || $id < 1) {
        throw new InvalidArgumentException('Invalid embed target');
    }

    if ($type === 'post') {
        $stmt = query(
            "SELECT p.id, p.user_id, p.parent_id, p.approved, p.content, p.created_at,
                    p.scheduled_at, p.deleted_at, p.image_id, u.username,
                    u.is_approved AS author_is_approved, u.role AS author_role,
                    u.deleted_at AS author_deleted_at,
                    (SELECT COUNT(*) FROM posts p2
                     WHERE p2.user_id = p.user_id AND p2.parent_id IS NULL
                       AND p2.deleted_at IS NULL AND p2.id <= p.id) AS author_post_number
             FROM posts p JOIN users u ON u.id = p.user_id
             WHERE p.id = ? LIMIT 1",
            [$id]
        );
    } else {
        $stmt = query(
            "SELECT gp.id, gp.user_id, gp.content, gp.created_at, gp.scheduled_at,
                    gp.deleted_at, gp.image_id, u.username, u.deleted_at AS author_deleted_at,
                    g.slug AS group_slug, g.name AS group_name,
                    COALESCE(g.is_private, 0) AS group_is_private
             FROM group_posts gp
             JOIN users u ON u.id = gp.user_id
             JOIN groups_table g ON g.id = gp.group_id
             WHERE gp.id = ? LIMIT 1",
            [$id]
        );
    }

    $row = $stmt->fetch();
    return $row && embed_row_is_public($type, $row) ? $row : null;
}

function get_embed_content(string $type, int $id): array {
    if (!in_array($type, ['post', 'group'], true) || $id < 1) {
        throw new InvalidArgumentException('Invalid embed target');
    }

    $column = $type === 'post' ? 'post_id' : 'group_post_id';
    $article = query("SELECT title, subtitle FROM articles WHERE $column = ? LIMIT 1", [$id])->fetch();
    $poll = query("SELECT id, title FROM polls WHERE $column = ? LIMIT 1", [$id])->fetch();
    $test = query(
        "SELECT t.id, t.title FROM post_tests pt JOIN tests t ON t.id = pt.test_id
         WHERE pt.$column = ? LIMIT 1",
        [$id]
    )->fetch();

    if ($poll) {
        $poll['options'] = query(
            'SELECT text FROM poll_options WHERE poll_id = ? ORDER BY id ASC',
            [(int)$poll['id']]
        )->fetchAll();
    }
    if ($test) {
        $questions = query(
            'SELECT id, question_text FROM test_questions WHERE test_id = ? ORDER BY position ASC LIMIT 3',
            [(int)$test['id']]
        )->fetchAll();
        $test['questions'] = [];
        if ($questions) {
            $question_ids = array_column($questions, 'id');
            $placeholders = implode(', ', array_fill(0, count($question_ids), '?'));
            $options = query(
                "SELECT question_id, label FROM question_options
                 WHERE question_id IN ($placeholders) ORDER BY question_id ASC, position ASC",
                $question_ids
            )->fetchAll();
            $options_by_question = [];
            foreach ($options as $option) {
                $options_by_question[(int)$option['question_id']][] = ['label' => $option['label']];
            }
            foreach ($questions as $question) {
                $question['options'] = $options_by_question[(int)$question['id']] ?? [];
                $test['questions'][] = $question;
            }
        }
    }

    return ['article' => $article ?: null, 'poll' => $poll ?: null, 'test' => $test ?: null];
}
