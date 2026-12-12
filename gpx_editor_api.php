<?php
/**
 * AJAX endpoint for the GPX editor (gpx_editor.php). Beta testers and Admin Mode only.
 *
 * Every call needs ?summit=<id>&action=<name> and the X-GPX-Editor header (a custom header
 * other sites cannot send without our permission, so a page elsewhere cannot save tracks
 * in a signed-in user's name).
 *
 *   GET  load       current track as segments, plus saved versions
 *   POST route      {from:[lat,lon], to:[lat,lon], via:[[lat,lon],...]} route along trails (BRouter)
 *   POST elevation  {lats:[...], lons:[...]} up to 100 terrain elevations (Open-Meteo)
 *   GET  parking    OSM parking lots and trailheads near the summit
 *   POST save       {segs, use_for_planning, set_start}
 *   POST restore    {version, use_for_planning}
 *   GET  version    &v=<index>  one saved version's points (summit page "Show on map")
 *   GET  download   &v=<index>  one saved version as a GPX file (a plain link, so no custom header)
 */

require_once 'config.php';
require_once 'brouter_lib.php';
require_once 'parking_lib.php';
require_once 'summit_changelog_lib.php';
require_once 'gpx_edit_lib.php';
session_start();

header('Content-Type: application/json');
function ge_out($a, $code = 200) { http_response_code($code); echo json_encode($a); exit; }

if (empty($_SESSION['sota_callsign'])) ge_out(['ok' => false, 'error' => 'Your session has ended. Sign in again.'], 401);
if (!canSeeBeta()) ge_out(['ok' => false, 'error' => 'The GPX editor is in beta testing'], 403);
// Read-only download links are plain links; everything else needs the custom header
if (($_GET['action'] ?? '') !== 'download' && ($_SERVER['HTTP_X_GPX_EDITOR'] ?? '') !== '1') ge_out(['ok' => false, 'error' => 'Bad request'], 400);

$db = getDbConnection();
$summit_id = (int)($_GET['summit'] ?? 0);
$st = $db->prepare("SELECT * FROM summits WHERE id = ?");
$st->execute([$summit_id]);
$summit = $st->fetch(PDO::FETCH_ASSOC);
if (!$summit || !userCanAccessSummit($db, $summit)) ge_out(['ok' => false, 'error' => 'Summit not found'], 404);

// A summit row belongs to one dashboard; its track row is keyed by that dashboard.
$group_id = (int)$summit['planning_group_id'];
session_write_close();   // routing and elevation calls are slow; do not hold the session lock

$action = $_GET['action'] ?? '';
$in = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) ge_out(['ok' => false, 'error' => 'Bad request body'], 400);
}

switch ($action) {
    case 'load': {
        $r = $db->prepare("SELECT id, filename, file_path, from_global_library FROM gpx_tracks WHERE summit_id = ? AND planning_group_id = ?");
        $r->execute([$summit_id, $group_id]);
        $t = $r->fetch(PDO::FETCH_ASSOC);
        $segs = ($t && is_readable($t['file_path'])) ? ge_read_segments($t['file_path']) : [];
        ge_out([
            'ok'       => true,
            'segs'     => $segs,
            'filename' => $t['filename'] ?? null,
            'global'   => !empty($t['from_global_library']),
            'versions' => ge_versions_for_page($summit_id, $group_id),
        ]);
    }

    case 'version':
    case 'download': {
        $h = ge_history_load($summit_id, $group_id);
        $v = $h['versions'][(int)($_GET['v'] ?? -1)] ?? null;
        if (!$v || empty($v['file_path']) || !is_readable($v['file_path'])) ge_out(['ok' => false, 'error' => 'That track is no longer on the server'], 404);
        if ($action === 'version') ge_out(['ok' => true, 'segs' => ge_read_segments($v['file_path']), 'label' => $v['label'] ?? '']);
        $name = preg_replace('/[^A-Za-z0-9]+/', '-', trim(($summit['sota_ref'] ?? '') . ' ' . ($summit['name'] ?? '') . ' ' . ($v['label'] ?? 'track')));
        header('Content-Type: application/gpx+xml');
        header('Content-Disposition: attachment; filename="' . trim(substr($name, 0, 90), '-') . '.gpx"');
        readfile($v['file_path']);
        exit;
    }

    case 'route': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') ge_out(['ok' => false, 'error' => 'POST only'], 405);
        $pts = [];
        $pts[] = $in['from'] ?? null;
        foreach (($in['via'] ?? []) as $v) $pts[] = $v;
        $pts[] = $in['to'] ?? null;
        $clean = [];
        foreach ($pts as $p) {
            if (!is_array($p) || count($p) < 2) ge_out(['ok' => false, 'error' => 'Bad points'], 400);
            $clean[] = [(float)$p[0], (float)$p[1]];
        }
        if (count($clean) > 10) ge_out(['ok' => false, 'error' => 'At most 8 via points'], 400);
        // Keep editing near the summit (protects the routing server from use as a general router)
        foreach ($clean as $p) {
            if (haversine_distance($p[0], $p[1], (float)$summit['latitude'], (float)$summit['longitude']) > 40000) {
                ge_out(['ok' => false, 'error' => 'That point is more than 40 km from the summit']);
            }
        }
        $r = brouter_route($clean, 'hiking-mountain');
        if (!$r['ok']) ge_out(['ok' => false, 'error' => $r['error']]);
        ge_out(['ok' => true, 'coords' => $r['coords'], 'distance_m' => $r['distance_m']]);
    }

    case 'elevation': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') ge_out(['ok' => false, 'error' => 'POST only'], 405);
        $lats = $in['lats'] ?? []; $lons = $in['lons'] ?? [];
        if (!is_array($lats) || !is_array($lons) || count($lats) !== count($lons) || count($lats) > 100) {
            ge_out(['ok' => false, 'error' => 'Send up to 100 points'], 400);
        }
        ge_out(ge_elevations($lats, $lons));
    }

    case 'parking': {
        $r = pk_near((float)$summit['latitude'], (float)$summit['longitude'], 8000, 800);
        $pts = array_map(fn($p) => [$p['k'], round($p['lat'], 6), round($p['lon'], 6), (string)($p['name'] ?? ''),
                                    (string)($p['access'] ?? ''), (string)($p['fee'] ?? '')], $r['points']);
        ge_out(['ok' => true, 'points' => $pts, 'partial' => !$r['ok']]);
    }

    case 'save': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') ge_out(['ok' => false, 'error' => 'POST only'], 405);
        [$segs, $err] = ge_clean_segments($in['segs'] ?? null);
        if ($err) ge_out(['ok' => false, 'error' => $err]);
        $r = ge_save($db, $summit, $group_id, $segs, [
            'use_for_planning' => !empty($in['use_for_planning']),
            'set_start'        => !empty($in['set_start']),
            'label'            => mb_substr(trim((string)($in['label'] ?? '')), 0, 80),
        ]);
        if (!$r['ok']) ge_out($r);
        $s = $r['stats'];
        ge_out(['ok' => true, 'versions' => $r['versions'], 'km' => round($s['total_distance'], 2),
                'gain_m' => round($s['elevation_gain']), 'track_type' => $s['track_type']]);
    }

    case 'restore': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') ge_out(['ok' => false, 'error' => 'POST only'], 405);
        $r = ge_restore($db, $summit, $group_id, (int)($in['version'] ?? -1), [
            'use_for_planning' => true,
            'set_start'        => !empty($in['set_start']),
        ]);
        ge_out($r);
    }
}
ge_out(['ok' => false, 'error' => 'Unknown action'], 400);
