<?php
function get_event_card_stats(array $event_ids, int $viewer_id): array {
    $event_ids = array_values(array_unique(array_filter(array_map('intval', $event_ids))));
    if (!$event_ids) return [];
    $placeholders = implode(',', array_fill(0, count($event_ids), '?'));
    $stats = [];
    $db = db_connect();
    $comments = $db->prepare("SELECT event_id, COUNT(*) AS count FROM events_comments WHERE event_id IN ($placeholders) GROUP BY event_id");
    $comments->execute($event_ids);
    foreach ($comments->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $stats[(int)$row['event_id']]['comments'] = (int)$row['count'];
    }
    try {
        $likes = $db->prepare("SELECT event_id, COUNT(*) AS count, MAX(user_id = ?) AS liked FROM event_likes WHERE event_id IN ($placeholders) GROUP BY event_id");
        $likes->execute(array_merge([$viewer_id], $event_ids));
        foreach ($likes->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $stats[(int)$row['event_id']]['likes'] = (int)$row['count'];
            $stats[(int)$row['event_id']]['liked'] = (bool)$row['liked'];
        }
    } catch (PDOException $error) {
        if ($error->getCode() !== '42S02') throw $error;
    }
    return $stats;
}