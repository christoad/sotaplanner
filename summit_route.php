<?php
// One address per summit: /summits/W6/SD-459 (see .htaccess and summitUrl() in config.php).
// Signed in with the summit on one of your dashboards: your summit page (summit_detail.php).
//   ?dashboard=N picks that dashboard's copy; otherwise the current dashboard, then the one you
//   last made a change in (activity log), then your starred default, then the newest copy.
// Anyone else: the public page (summit_share.php) with "Save this summit".
// The address bar keeps the short address; the page is included, not redirected to.
require_once 'config.php';
require_once 'share_lib.php';
session_start();

/** [ref, summit id, dashboard id] for this request; ids are 0 when the public page should show. */
function summit_route_pick(): array {
    $db = getDbConnection();
    $ref = shareParseRef((string)($_GET['ref'] ?? ''));
    $callsign = getCurrentCallsign();
    $current = (int)($_SESSION['current_planning_group_id'] ?? 0);
    if (!$ref || !$callsign) return [$ref, 0, 0];

    $want = (int)($_GET['dashboard'] ?? 0);
    if ($want) {
        // Checked with userCanAccessSummit so Admin Mode can open any dashboard's copy
        $st = $db->prepare("SELECT id, planning_group_id FROM summits WHERE sota_ref = ? AND planning_group_id = ? LIMIT 1");
        $st->execute([$ref, $want]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row && userCanAccessSummit($db, $row)) return [$ref, (int)$row['id'], (int)$row['planning_group_id']];
    }
    // shortcut: activity_log stores the dashboard's name at the time of each change, so a renamed dashboard
    // counts as unused here; add a "last opened" record if that ever picks the wrong copy.
    $st = $db->prepare("
        SELECT s.id, s.planning_group_id,
               (SELECT MAX(a.event_time) FROM activity_log a WHERE a.callsign = ? AND a.group_name = pg.name COLLATE utf8mb4_unicode_ci) AS last_used
        FROM summits s
        JOIN planning_groups pg ON pg.id = s.planning_group_id
        LEFT JOIN planning_group_members pgm ON pgm.planning_group_id = pg.id AND pgm.callsign = ?
        WHERE s.sota_ref = ? AND (pg.owner_callsign = ? OR pgm.callsign IS NOT NULL)
        ORDER BY (s.planning_group_id = ?) DESC, last_used IS NULL, last_used DESC,
                 (s.planning_group_id = ?) DESC, s.updated_at DESC
        LIMIT 1");
    $st->execute([$callsign, $callsign, $ref, $callsign, $current, (int)($_COOKIE['sota_default_group'] ?? 0)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ? [$ref, (int)$row['id'], (int)$row['planning_group_id']] : [$ref, 0, 0];
}
// In a function so none of its variables leak into the page included below.
$_route = summit_route_pick();
session_write_close(); // the included page opens the session again itself

define('SUMMIT_VIA_ROUTE', true);
unset($_GET['dashboard'], $_GET['ref']);
if ($_route[1]) {
    $_GET['id'] = $_route[1];
    $_GET['group'] = $_route[2]; // switches the current dashboard, as the old ?group= links did
    require __DIR__ . '/summit_detail.php';
} else {
    $_GET['s'] = $_route[0] ? shareMakeSlug($_route[0]) : '';
    require __DIR__ . '/summit_share.php';
}
