<?php
/** CLI-only regression tests; no production database or session is opened. */
namespace ContentVisibilityTest;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function get_current_user_id() { return $GLOBALS['viewer']; }
function is_admin() { return $GLOBALS['admin']; }
function get_post($id, $viewer) { return $GLOBALS['post']; }

class Statement {
    public function __construct(private string $sql) {}
    public function execute(array $params): void {}
    public function fetch($mode = null) {
        return str_contains($this->sql, 'FROM user_images')
            ? $GLOBALS['image'] : $GLOBALS['group'];
    }
    public function fetchColumn() {
        return str_contains($this->sql, 'group_members')
            ? $GLOBALS['member'] : $GLOBALS['published'];
    }
    public function fetchAll($mode = null): array { return $GLOBALS['articles']; }
}
class Database {
    public function prepare(string $sql): Statement { return new Statement($sql); }
}
function db_connect(): Database { return new Database(); }

$source = file_get_contents(__DIR__ . '/../includes/content_visibility.php');
$source = str_replace("require_once __DIR__ . '/auth.php';", '', $source, $count);
if ($count !== 1) {
    throw new \RuntimeException('Authentication fixture no longer matches');
}
eval('namespace ContentVisibilityTest; use PDO; ' . substr($source, 5));

$GLOBALS['viewer'] = null;
$GLOBALS['admin'] = false;
$GLOBALS['post'] = ['user_id' => 7, 'approved' => 1, 'deleted_at' => null];
$GLOBALS['image'] = ['user_id' => 7, 'post_id' => 10, 'group_post_id' => null];
$GLOBALS['articles'] = [];
$GLOBALS['group'] = ['id' => 3, 'user_id' => 7, 'is_private' => 1];
$GLOBALS['member'] = false;
$GLOBALS['published'] = true;
$article = ['user_id' => 7, 'post_id' => 10];

function check(bool $result, string $label): void {
    if (!$result) {
        throw new \RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}

check(can_view_article_content($article), 'Published article remains public');
check(can_view_image_content(1), 'Published image remains public');
$GLOBALS['post']['approved'] = 0;
check(!can_view_article_content($article), 'Unapproved article blocks anonymous crawler');
check(!can_view_image_content(1), 'Unapproved photo blocks anonymous crawler');
$GLOBALS['viewer'] = 7;
check(can_view_image_content(1), 'Owner can still view an unapproved photo');
$GLOBALS['viewer'] = null;
$GLOBALS['post']['approved'] = 1;
$saved_image = $GLOBALS['image'];
$GLOBALS['image'] = false;
check(!can_view_image_content(1), 'Missing or deleted image stays blocked');
$GLOBALS['image'] = $saved_image;
$GLOBALS['post']['deleted_at'] = '2026-10-21 00:00:00';
check(!can_view_article_content($article), 'Deleted parent blocks article');
check(!can_view_image_content(1), 'Deleted parent blocks directly attached image');
$GLOBALS['image']['post_id'] = null;
$GLOBALS['articles'] = [$article];
check(!can_view_image_content(1), 'Deleted article parent blocks indirectly attached image');
$GLOBALS['viewer'] = 7;
$GLOBALS['admin'] = true;
check(!can_view_article_content($article), 'Deleted parent stays blocked for owner/admin');
$GLOBALS['post'] = null;
check(!can_view_article_content($article), 'Missing or schedule-hidden parent stays blocked');
$GLOBALS['viewer'] = null;
$GLOBALS['admin'] = false;
check(!can_view_group_content(1), 'Private group blocks anonymous viewer');
$GLOBALS['viewer'] = 8;
$GLOBALS['member'] = true;
check(can_view_group_content(1), 'Private group allows member');
$GLOBALS['published'] = false;
check(!can_view_group_content(1), 'Future group post blocks non-owner member');
$GLOBALS['viewer'] = 7;
check(can_view_group_content(1), 'Future group post allows owner member');

$GLOBALS['viewer'] = null;
$GLOBALS['image'] = ['user_id' => 7, 'post_id' => null, 'group_post_id' => 10];
$GLOBALS['articles'] = [];
$GLOBALS['published'] = true;
check(!can_view_image_content(1), 'Private group image blocks anonymous crawler');
$GLOBALS['group']['is_private'] = 0;
check(can_view_image_content(1), 'Published public group image is crawlable');
$GLOBALS['published'] = false;
check(!can_view_image_content(1), 'Scheduled public group image is not crawlable before publication');
$GLOBALS['group'] = false;
check(!can_view_image_content(1), 'Deleted group post image stays blocked');
