<?php
// Schedule post helper functions; treat as reusable module for scheduled post feature.

/**
 * Application timezone used for datetime-local inputs and display.
 */
function schedule_post_app_timezone() {
    return getenv('APP_TIMEZONE') ?: 'Europe/Istanbul';
}

/**
 * Parse a user-supplied local datetime into a local DateTimeImmutable.
 *
 * @param string $scheduled_at Local wall-clock time from datetime-local (or similar)
 * @return DateTimeImmutable|null
 */
function schedule_post_parse_local($scheduled_at) {
    if ($scheduled_at === null || trim((string)$scheduled_at) === '') {
        return null;
    }

    $raw = trim(str_replace('T', ' ', (string)$scheduled_at));
    // datetime-local may omit seconds
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $raw)) {
        $raw .= ':00';
    }

    try {
        $tz = new DateTimeZone(schedule_post_app_timezone());
        return new DateTimeImmutable($raw, $tz);
    } catch (Exception $e) {
        $ts = strtotime((string)$scheduled_at);
        if ($ts === false) {
            return null;
        }
        return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(schedule_post_app_timezone()));
    }
}

/**
 * Interpret a DB datetime (stored as UTC, no zone suffix) as a UTC unix timestamp.
 */
function schedule_post_utc_timestamp($db_datetime) {
    if ($db_datetime === null || $db_datetime === '') {
        return null;
    }
    if ($db_datetime instanceof DateTimeInterface) {
        return (int)$db_datetime->getTimestamp();
    }
    try {
        $dt = new DateTimeImmutable(str_replace('T', ' ', (string)$db_datetime), new DateTimeZone('UTC'));
        return (int)$dt->getTimestamp();
    } catch (Exception $e) {
        $ts = strtotime((string)$db_datetime . ' UTC');
        return $ts === false ? null : (int)$ts;
    }
}

/**
 * SQL expression: effective publish/sort time for a post row alias.
 * - Due/past scheduled posts sort by scheduled_at (publish moment)
 * - Still-future schedules (owner/admin only) sort by created_at so they don't float above "now"
 * - Normal posts sort by created_at
 */
function schedule_post_effective_time_sql($alias = 'p') {
    $a = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$alias);
    if ($a === '') {
        $a = 'p';
    }
    return "CASE"
        . " WHEN {$a}.scheduled_at IS NOT NULL AND {$a}.scheduled_at <= UTC_TIMESTAMP() THEN {$a}.scheduled_at"
        . " ELSE {$a}.created_at"
        . " END";
}

/**
 * Display timestamp for cards/sidebars: scheduled time when present, else created_at.
 */
function schedule_post_display_time(array $post) {
    if (!empty($post['scheduled_at'])) {
        return $post['scheduled_at'];
    }
    return $post['created_at'] ?? ($post['updated_at'] ?? null);
}

/**
 * Validate schedule input and return UTC SQL datetime for storage.
 */
function schedule_post_validate($user_id, $scheduled_at) {
    if ($scheduled_at === null || trim((string)$scheduled_at) === '') {
        return ['success' => true, 'scheduled_at_sql' => null];
    }

    $local = schedule_post_parse_local($scheduled_at);
    if (!$local) {
        return ['success' => false, 'error' => 'scheduled_at_invalid'];
    }

    $ts = (int)$local->getTimestamp();
    if ($ts <= time()) {
        return ['success' => false, 'error' => 'scheduled_at_past'];
    }
    if ($ts > strtotime('+365 days')) {
        return ['success' => false, 'error' => 'scheduled_at_too_far'];
    }

    // Store as UTC so MySQL NOW()/UTC_TIMESTAMP() comparisons are correct
    // (DB session is UTC; PHP app TZ is Europe/Istanbul).
    $utc = $local->setTimezone(new DateTimeZone('UTC'));
    return ['success' => true, 'scheduled_at_sql' => $utc->format('Y-m-d H:i:s')];
}

/**
 * Whether a post is visible to the viewer (future schedules are owner/admin only).
 */
function schedule_post_is_visible($post, $viewer_id = null) {
    if (empty($post['scheduled_at'])) {
        return true;
    }
    $scheduled_ts = schedule_post_utc_timestamp($post['scheduled_at']);
    if ($scheduled_ts === null || $scheduled_ts <= time()) {
        return true;
    }
    if ($viewer_id && (int)$viewer_id === (int)($post['user_id'] ?? 0)) {
        return true;
    }
    if (function_exists('is_admin') && is_admin()) {
        return true;
    }
    return false;
}

/**
 * Promote due scheduled posts so timeline sort/time match the intended publish moment.
 * Sets created_at = scheduled_at when the schedule has passed and created_at is still earlier.
 * Safe to call on feed loads (idempotent, cheap with idx_scheduled).
 */
function schedule_post_publish_due() {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    if (!function_exists('query')) {
        return;
    }

    try {
        // Keep updated_at unchanged to avoid false "edited" signals.
        query(
            "UPDATE posts
             SET created_at = scheduled_at, updated_at = updated_at
             WHERE scheduled_at IS NOT NULL
               AND scheduled_at <= UTC_TIMESTAMP()
               AND created_at < scheduled_at
               AND deleted_at IS NULL"
        );
    } catch (Exception $e) {
        error_log('schedule_post_publish_due posts: ' . $e->getMessage());
    }

    try {
        query(
            "UPDATE group_posts
             SET created_at = scheduled_at, updated_at = updated_at
             WHERE scheduled_at IS NOT NULL
               AND scheduled_at <= UTC_TIMESTAMP()
               AND created_at < scheduled_at"
        );
    } catch (Exception $e) {
        error_log('schedule_post_publish_due group_posts: ' . $e->getMessage());
    }
}

/**
 * Build SQL cursor clause for effective-time DESC/ASC pagination using a previous row id.
 * Keeps existing ?after=&before= id query params working with scheduled publish ordering.
 *
 * @param string $alias Table alias
 * @param int $cursor_id Post id used as cursor
 * @param bool $older True for "load older" (after=), false for "load newer" (before=)
 * @param string $table posts|group_posts
 * @return array{0:string,1:array} [sql fragment with leading AND or '', bound params]
 */
function schedule_post_cursor_clause($alias, $cursor_id, $older = true, $table = 'posts') {
    $cursor_id = (int)$cursor_id;
    if ($cursor_id <= 0) {
        return ['', []];
    }

    $table = ($table === 'group_posts') ? 'group_posts' : 'posts';
    $a = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$alias);
    if ($a === '') {
        $a = 'p';
    }
    $eff = schedule_post_effective_time_sql($a);
    // Match schedule_post_effective_time_sql() for the cursor row.
    $sub = "SELECT CASE"
        . " WHEN c.scheduled_at IS NOT NULL AND c.scheduled_at <= UTC_TIMESTAMP() THEN c.scheduled_at"
        . " ELSE c.created_at END"
        . " FROM {$table} c WHERE c.id = ?";

    if ($older) {
        $sql = " AND (($eff < ($sub)) OR ($eff = ($sub) AND {$a}.id < ?))";
        return [$sql, [$cursor_id, $cursor_id, $cursor_id]];
    }

    $sql = " AND (($eff > ($sub)) OR ($eff = ($sub) AND {$a}.id > ?))";
    return [$sql, [$cursor_id, $cursor_id, $cursor_id]];
}



/**
 * Format a UTC DB datetime for <input type="datetime-local"> (app local TZ).
 */
function schedule_post_local_datetime_value($db_datetime) {
    if ($db_datetime === null || $db_datetime === '') {
        return '';
    }
    try {
        $dt = new DateTimeImmutable(str_replace('T', ' ', (string)$db_datetime), new DateTimeZone('UTC'));
        $dt = $dt->setTimezone(new DateTimeZone(schedule_post_app_timezone()));
        return $dt->format('Y-m-d\\TH:i');
    } catch (Exception $e) {
        $ts = schedule_post_utc_timestamp($db_datetime);
        if ($ts === null) {
            return '';
        }
        $dt = (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(schedule_post_app_timezone()));
        return $dt->format('Y-m-d\\TH:i');
    }
}
