<?php
/**
 * API: Sync District Data
 * Syncs offline district data to main server
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: text/plain');

if (!is_logged_in()) {
    http_response_code(401);
    echo http_build_query(['success' => '0', 'error' => 'Authentication required']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('POST required');
}
require_csrf();

$data = $_POST;
$user_id = $_SESSION['user_id'];
$district_id = isset($data['district_id']) ? intval($data['district_id']) : 0;

if (!$district_id) {
    http_response_code(400);
    echo http_build_query(['success' => '0', 'error' => 'District ID required']);
    exit;
}

// Verify user is member of district
$stmt = $pdo->prepare("
    SELECT role FROM user_districts 
    WHERE user_id = ? AND district_id = ? AND is_active = 1
");
$stmt->execute([$user_id, $district_id]);
$membership = $stmt->fetch();

if (!$membership) {
    http_response_code(403);
    echo http_build_query(['success' => '0', 'error' => 'Not a member of this district']);
    exit;
}

$pdo->beginTransaction();
try {
    $synced_posts = [];
    $synced_actions = [];
    $errors = [];
    
    // Sync posts
    if (isset($data['posts']) && is_array($data['posts'])) {
        foreach ($data['posts'] as $post) {
            try {
                $existingStmt = $pdo->prepare('SELECT id, user_id, district_id FROM district_posts WHERE post_uuid = ? FOR UPDATE');
                $existingStmt->execute([$post['uuid']]);
                $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
                if ($existing && ((int)$existing['user_id'] !== (int)$user_id || (int)$existing['district_id'] !== $district_id)) {
                    throw new DomainException('Post ownership conflict');
                }
                if ($existing) {
                    $stmt = $pdo->prepare('UPDATE district_posts SET content = ?, media_url = ?, synced_at = NOW(), is_synced = 1 WHERE id = ? AND user_id = ? AND district_id = ?');
                    $stmt->execute([$post['content'], $post['media_url'] ?? null, $existing['id'], $user_id, $district_id]);
                    $synced_posts[] = ['uuid' => $post['uuid'], 'server_id' => $existing['id'], 'synced_at' => time()];
                    continue;
                }
                $stmt = $pdo->prepare("
                    INSERT INTO district_posts 
                    (post_uuid, district_id, user_id, content, media_url, created_at_device, is_synced, synced_at)
                    VALUES (?, ?, ?, ?, ?, FROM_UNIXTIME(?), 1, NOW())
                ");
                
                $stmt->execute([
                    $post['uuid'],
                    $district_id,
                    $user_id,
                    $post['content'],
                    $post['media_url'] ?? null,
                    $post['created_at'] / 1000
                ]);
                
                $post_id = $pdo->lastInsertId();
                if (!$post_id) {
                    $findStmt = $pdo->prepare("SELECT id FROM district_posts WHERE post_uuid = ?");
                    $findStmt->execute([$post['uuid']]);
                    $post_id = $findStmt->fetchColumn();
                }
                
                $synced_posts[] = [
                    'uuid' => $post['uuid'],
                    'server_id' => $post_id,
                    'synced_at' => time()
                ];
            } catch (PDOException $e) {
                error_log('[DISTRICT_SYNC] Post database error: ' . $e->getMessage());
                $errors[] = 'Post synchronization failed';
            }
        }
    }
    
    // Sync likes
    if (isset($data['likes']) && is_array($data['likes'])) {
        foreach ($data['likes'] as $like) {
            try {
                // Find local post ID by UUID
                $postStmt = $pdo->prepare("SELECT id FROM district_posts WHERE post_uuid = ? AND district_id = ? AND is_deleted = 0 FOR UPDATE");
                $postStmt->execute([$like['post_uuid'], $district_id]);
                $localPost = $postStmt->fetch();
                if (!$localPost) {
                    throw new DomainException('Like target is outside the authorized district');
                }
                
                if ($localPost) {
                    $stmt = $pdo->prepare("
                        INSERT INTO district_likes 
                        (like_uuid, district_post_id, user_id, created_at_device, is_synced, synced_at)
                        VALUES (?, ?, ?, FROM_UNIXTIME(?), 1, NOW())
                        ON DUPLICATE KEY UPDATE synced_at = NOW()
                    ");
                    
                    $stmt->execute([
                        $like['uuid'],
                        $localPost['id'],
                        $user_id,
                        $like['created_at'] / 1000
                    ]);
                }
            } catch (PDOException $e) {
                error_log('[DISTRICT_SYNC] Like database error: ' . $e->getMessage());
                $errors[] = 'Like synchronization failed';
            }
        }
    }
    
    // Sync comments
    if (isset($data['comments']) && is_array($data['comments'])) {
        foreach ($data['comments'] as $comment) {
            try {
                $postStmt = $pdo->prepare("SELECT id FROM district_posts WHERE post_uuid = ? AND district_id = ? AND is_deleted = 0 FOR UPDATE");
                $postStmt->execute([$comment['post_uuid'], $district_id]);
                $localPost = $postStmt->fetch();
                if (!$localPost) {
                    throw new DomainException('Comment target is outside the authorized district');
                }
                $existingStmt = $pdo->prepare('SELECT id, user_id, district_post_id FROM district_comments WHERE comment_uuid = ? FOR UPDATE');
                $existingStmt->execute([$comment['uuid']]);
                $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
                if ($existing && ((int)$existing['user_id'] !== (int)$user_id || (int)$existing['district_post_id'] !== (int)$localPost['id'])) {
                    throw new DomainException('Comment ownership conflict');
                }
                if ($existing) {
                    $stmt = $pdo->prepare('UPDATE district_comments SET content = ?, synced_at = NOW() WHERE id = ? AND user_id = ? AND district_post_id = ?');
                    $stmt->execute([$comment['content'], $existing['id'], $user_id, $localPost['id']]);
                    continue;
                }
                
                if ($localPost) {
                    $stmt = $pdo->prepare("
                        INSERT INTO district_comments 
                        (comment_uuid, district_post_id, user_id, content, created_at_device, is_synced, synced_at)
                        VALUES (?, ?, ?, ?, FROM_UNIXTIME(?), 1, NOW())
                    ");
                    
                    $stmt->execute([
                        $comment['uuid'],
                        $localPost['id'],
                        $user_id,
                        $comment['content'],
                        $comment['created_at'] / 1000
                    ]);
                }
            } catch (PDOException $e) {
                error_log('[DISTRICT_SYNC] Comment database error: ' . $e->getMessage());
                $errors[] = 'Comment synchronization failed';
            }
        }
    }
    
    // Store actions in sync queue for processing
    if (isset($data['actions']) && is_array($data['actions'])) {
        foreach ($data['actions'] as $action) {
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO district_sync_queue 
                    (district_id, user_id, action_type, data_json, device_timestamp, synced, synced_at)
                    VALUES (?, ?, ?, ?, FROM_UNIXTIME(?), 1, NOW())
                ");
                
                $stmt->execute([
                    $district_id,
                    $user_id,
                    $action['type'],
                    base64_encode(serialize($action['data'])),
                    $action['timestamp'] / 1000
                ]);
                
                $synced_actions[] = $action['type'];
            } catch (PDOException $e) {
                error_log('[DISTRICT_SYNC] Action database error: ' . $e->getMessage());
                $errors[] = 'Action synchronization failed';
            }
        }
    }
    
    $pdo->commit();
    
    echo http_build_query([
        'success' => '1',
        'synced_posts' => count($synced_posts),
        'synced_actions' => count($synced_actions),
        'error_count' => count($errors),
        'timestamp' => time(),
    ]);
    
} catch (DomainException $e) {
    $pdo->rollBack();
    error_log('[DISTRICT_SYNC] Rejected ownership or district conflict');
    http_response_code(403);
    echo http_build_query(['success' => '0', 'error' => 'Ownership or district conflict']);
} catch (Throwable $e) {
    $pdo->rollBack();
    error_log('[DISTRICT_SYNC] Sync failed: ' . $e->getMessage());
    http_response_code(500);
    echo http_build_query(['success' => '0', 'error' => 'Sync failed']);
}
