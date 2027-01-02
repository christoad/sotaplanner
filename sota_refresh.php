<?php
/**
 * Background endpoint: refresh SOTA activation data for one summit.
 * Called via fetch() from the dashboard on page load, silent, non-blocking.
 *
 * GET params: summit_id, group_id
 * Returns JSON: { ok, activation_count, updated, last_activated_date, activated_by, bonus_tip }
 */
require_once 'config.php';
session_start();
requireLogin();
// Release the session lock now: this endpoint only reads the session, and holding the lock
// through slow work (API calls, file scans) would stall every other request from this user.
session_write_close();

header('Content-Type: application/json');

$summit_id = (int)($_GET['summit_id'] ?? 0);
$group_id  = (int)($_GET['group_id']  ?? 0);

if (!$summit_id || !$group_id) {
    echo json_encode(['ok' => false, 'error' => 'missing params']);
    exit;
}

$db = getDbConnection();

// Verify this summit belongs to this group (or is shared from it)
$stmt = $db->prepare("SELECT id, sota_ref, bonus_points FROM summits WHERE id = ? AND planning_group_id = ?");
$stmt->execute([$summit_id, $group_id]);
$summit = $stmt->fetch();
if (!$summit || empty($summit['sota_ref'])) {
    echo json_encode(['ok' => false, 'error' => 'not found']);
    exit;
}

// Verify caller is a member of this group
$cs = strtoupper(getCurrentCallsign());
$mem = $db->prepare("SELECT 1 FROM planning_group_members WHERE planning_group_id = ? AND callsign = ?
                     UNION SELECT 1 FROM planning_groups WHERE id = ? AND owner_callsign = ?");
$mem->execute([$group_id, $cs, $group_id, $cs]);
if (!$mem->fetch()) {
    echo json_encode(['ok' => false, 'error' => 'unauthorized']);
    exit;
}

// The summit's own seasonal bonus dates, looked up once and saved (see seasonal_bonus_lib.php)
$bonus_tip = seasonal_bonus_summit_refresh($summit['sota_ref'], $summit['bonus_points'] ?? 0)
    ? seasonalBonusText($summit['bonus_points'], $summit['sota_ref']) : null;

// 24-hour cache handled by the shared helper (also used by sync_dashboard_activations.php)
$all_activations = fetchSotaActivations($db, $summit['sota_ref']);

if (!is_array($all_activations)) {
    echo json_encode(['ok' => false, 'error' => 'api_unavailable', 'bonus_tip' => $bonus_tip]);
    exit;
}

// Total activations ever logged for this summit, shown in the dashboard's Activations column
$activation_count = count($all_activations);
$db->prepare("UPDATE summits SET activation_count = ? WHERE sota_ref = ? AND (activation_count IS NULL OR activation_count <> ?)")
   ->execute([$activation_count, $summit['sota_ref'], $activation_count]);

// Get group member callsigns (including their additional callsigns)
$group_callsigns = getGroupHomeCallsigns($db, $group_id);

// Filter to group members and find most recent
$most_recent_date     = null;
$most_recent_callsign = null;
foreach ($all_activations as $act) {
    $act_cs   = strtoupper(trim($act['ownCallsign'] ?? ''));
    $act_date = $act['activationDate'] ?? '';
    if (sotaCallsignMatchesHome($act_cs, $group_callsigns) === null || !$act_date) continue;
    $act_date_fmt = date('Y-m-d', strtotime($act_date));
    if ($most_recent_date === null || $act_date_fmt > $most_recent_date) {
        $most_recent_date     = $act_date_fmt;
        $most_recent_callsign = $act_cs;
    }
}

// Update the summits table if we have data
$updated = false;
if ($most_recent_date) {
    $updated = markSummitActivated($db, $summit_id, $most_recent_date, $most_recent_callsign);
}

echo json_encode([
    'ok'                  => true,
    'activation_count'    => $activation_count,
    'updated'             => $updated,
    'last_activated_date' => $most_recent_date,
    'activated_by'        => $most_recent_callsign,
    'bonus_tip'           => $bonus_tip,
]);
