<?php
namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    require_once __DIR__ . '/../includes/db.php';
    require_once __DIR__ . '/../includes/logo_decorations.php';
}

namespace LogoDecorationAdminTest {
    class Redirected extends \RuntimeException {}

    function get_current_user_id() { return 1; }
    function is_admin() { return true; }
    function get_user($id) { return ['id' => $id]; }
    function verify_csrf_token($token) { return $token === 'test-token'; }
    function header($value) { throw new Redirected($value); }
    function query($sql, $params = []) {
        $stmt = \db_connect()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    function check($condition, $message): void {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    function submit(array $post): string {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = [];
        $_POST = $post;
        $_FILES = [];
        $source = file_get_contents(__DIR__ . '/../admin/logo_decorations.php');
        $start = strpos($source, '$current_user_id = get_current_user_id();');
        $end = strpos($source, '$decorations = query(', $start);
        check($start !== false && $end !== false, 'Admin request handler exists');
        try {
            return eval('namespace LogoDecorationAdminTest; ' . substr($source, $start, $end - $start) . ' return $error;');
        } catch (Redirected $e) {
            return 'redirected';
        }
    }

    $db = \db_connect();
    $db->exec('CREATE TEMPORARY TABLE logo_decorations (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, title VARCHAR(100) NOT NULL, image_path VARCHAR(255) NOT NULL, link_url VARCHAR(2048) NULL, size_px SMALLINT UNSIGNED NOT NULL DEFAULT 24, start_date DATE NULL, end_date DATE NULL, is_enabled TINYINT(1) NOT NULL)');
    $_SESSION = [];
    $post = ['csrf_token' => 'test-token', 'action' => 'save', 'id' => '0', 'title' => 'Fixture', 'icon' => '/assets/icons/star.svg', 'size_px' => '48', 'is_enabled' => '1'];
    check(submit($post) === 'redirected', 'A valid new size should save');
    $row = $db->query('SELECT * FROM logo_decorations')->fetch();
    check((int)$row['size_px'] === 48, 'New decoration size must persist');
    $post['id'] = (string)$row['id'];
    $post['icon'] = '';
    $post['size_px'] = '16';
    check(submit($post) === 'redirected', 'An edited size should save');
    check((int)$db->query('SELECT size_px FROM logo_decorations')->fetchColumn() === 16, 'Edited decoration size must persist');
    $post['size_px'] = '65';
    check(str_contains(submit($post), '16 ile 64'), 'Out-of-range sizes should show an error');
    check((int)$db->query('SELECT size_px FROM logo_decorations')->fetchColumn() === 16, 'An invalid size must not change the stored value');
    unset($post['size_px']);
    check(submit($post) === 'redirected', 'A form opened before the update should still save');
    check((int)$db->query('SELECT size_px FROM logo_decorations')->fetchColumn() === 16, 'A stale form must preserve the existing size');
    echo "PASS: logo decoration admin size saving\n";
}
