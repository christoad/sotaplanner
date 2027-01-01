<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once 'config.php';
require_once 'weather_lib.php';
require_once 'drive_leg_lib.php';
require_once 'osm_trailhead_lib.php';
require_once 'share_lib.php';
require_once 'summit_changelog_lib.php';
require_once 'summit_advisory_lib.php';
require_once 'gpx_edit_lib.php';
require_once 'invite_lib.php';
require_once 'discovered_routes_lib.php';   // Discovered routes panel (Admin Mode Discovery mode until launch)
session_start();
// Signed out at an old address (summit_detail.php?id=N): the summit's public page instead of the login page
if (!getCurrentCallsign() && isset($_GET['id']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $_st = getDbConnection()->prepare("SELECT sota_ref FROM summits WHERE id = ?");
    $_st->execute([(int)$_GET['id']]);
    if ($_r = $_st->fetchColumn()) { header('Location: ' . summitUrl($_r)); exit; }
}
requireLogin();

$db = getDbConnection();

// Handle group parameter from URL (for shareable links)
if (isset($_GET['group'])) {
    $group_id = (int)$_GET['group'];
    // Validate group exists
    $stmt = $db->prepare("SELECT id FROM planning_groups WHERE id = ?");
    $stmt->execute([$group_id]);
    if ($stmt->fetch()) {
        setCurrentPlanningGroup($group_id);
    }
}

// Release the session lock: nothing below writes to the session, and the slow API calls
// further down would otherwise block every other request from this user until they finish.
session_write_close();

if (!isset($_GET['id'])) {
    header('Location: ' . appBasePath() . 'index.php');
    exit;
}

$summit_id = (int)$_GET['id'];
$message = '';
$error = '';

// Get current planning group (needed for all handlers)
$current_group = getCurrentPlanningGroup($db);
$user_units = getUserUnits($db);

// The summit's designator, for its address /summits/W6/SD-459 (summitUrl() in config.php)
$_addr = $db->prepare("SELECT sota_ref, planning_group_id FROM summits WHERE id = ?");
$_addr->execute([$summit_id]);
$_addr = $_addr->fetch(PDO::FETCH_ASSOC) ?: null;
$summit_ref = (string)($_addr['sota_ref'] ?? '');

// A page view at the old address (summit_detail.php?id=N) forwards to /summits/W6/SD-459. Form posts and the
// page's own background requests stay here. Someone who cannot open this dashboard gets their own copy or the public page.
if (!defined('SUMMIT_VIA_ROUTE') && $summit_ref !== '' && $_SERVER['REQUEST_METHOD'] === 'GET'
    && !array_intersect_key($_GET, ['track_routes' => 1, 'track_points' => 1, 'track_download' => 1])) {
    $_q = $_GET;
    unset($_q['id'], $_q['group']);
    $_gid = userCanAccessSummit($db, $_addr) ? (int)$_addr['planning_group_id'] : null;
    header('Location: ' . summitUrl($summit_ref, $_gid, http_build_query($_q)));
    exit;
}

// Only people on this summit's dashboard (or Admin Mode) may open it. This runs before every
// save/delete handler below, which act on the summit id alone.
if (!userCanAccessSummit($db, $summit_id)) {
    header('Location: ' . appBasePath() . 'index.php');
    exit;
}

// ── Track box data (one dropdown of saved tracks and SOTA Maps routes, see gpx_edit_lib.php) ──
if (isset($_GET['track_routes']) || isset($_GET['track_points']) || isset($_GET['track_download'])) {
    $tr = $db->prepare("SELECT * FROM summits WHERE id = ?");
    $tr->execute([$summit_id]);
    $ts = $tr->fetch(PDO::FETCH_ASSOC);
    $tgid = (int)$ts['planning_group_id'];
    $find_route = function ($hdr) use ($ts) {
        foreach (ge_smp_routes($ts['sota_ref'] ?? '')['routes'] as $t) if ((int)($t['hdr_id'] ?? 0) === (int)$hdr) return $t;
        return null;
    };
    // SOTA Maps routes for the dropdown, with a light copy of each line for the map preview
    if (isset($_GET['track_routes'])) {
        header('Content-Type: application/json');
        $cur = $db->prepare("SELECT filename FROM gpx_tracks WHERE summit_id = ? AND planning_group_id = ?");
        $cur->execute([$summit_id, $tgid]);
        $cur_hdr = ge_hdr_from_filename((string)$cur->fetchColumn());
        $names = ge_track_names($summit_id, $tgid);
        $r = ge_smp_routes($ts['sota_ref'] ?? '');
        $out = [];
        foreach ($r['routes'] as $t) {
            $pts = ge_smp_points($t);
            if (count($pts) < 2) continue;
            $m = 0; $gain = 0; $ref = null;
            foreach ($pts as $i => $p) {
                if ($i) $m += haversine_distance($pts[$i - 1][0], $pts[$i - 1][1], $p[0], $p[1]);
                if ($p[2] === null) continue;
                if ($ref === null) $ref = $p[2]; elseif ($p[2] - $ref >= 5) { $gain += $p[2] - $ref; $ref = $p[2]; } elseif ($ref - $p[2] >= 5) $ref = $p[2];
            }
            $step = max(1, (int)ceil(count($pts) / 300));
            $prev = [];
            foreach ($pts as $i => $p) if ($i % $step === 0 || $i === count($pts) - 1) $prev[] = [round($p[0], 6), round($p[1], 6)];
            $hdr = (int)$t['hdr_id'];
            $out[] = ['hdr' => $hdr, 'title' => (string)($t['track_title'] ?? ''), 'callsign' => strtoupper((string)($t['callsign'] ?? '')),
                      'date' => substr((string)($t['posted_date'] ?? ''), 0, 10), 'notes' => mb_substr((string)($t['track_notes'] ?? ''), 0, 200),
                      'km' => round($m / 1000, 2), 'gain_m' => round($gain), 'points' => count($pts), 'preview' => $prev,
                      'current' => $hdr === $cur_hdr, 'name' => $names['s' . $hdr] ?? ''];
        }
        usort($out, fn($a, $b) => $a['km'] <=> $b['km']);
        if ($r['ok'] && !empty($ts['sota_ref'])) {
            try { $db->prepare("UPDATE global_gpx_tracks SET sotamaps_track_count = ? WHERE sota_ref = ?")->execute([count($r['routes']), $ts['sota_ref']]); } catch (Exception $e) {}
        }
        echo json_encode(['ok' => $r['ok'], 'routes' => $out, 'stale' => !empty($r['stale'])]);
        exit;
    }
    // A saved track's line for the map preview
    if (isset($_GET['track_points'])) {
        header('Content-Type: application/json');
        $h = ge_history_load($summit_id, $tgid);
        $tp = (string)$_GET['track_points'];
        $v = preg_match('/^v(\d+)$/', $tp, $m) ? ($h['versions'][(int)$m[1]] ?? null) : ge_shared_edit_get($db, $ts['sota_ref'] ?? '', $tp);
        if (!$v || !is_readable($v['file_path'] ?? '')) { echo json_encode(['ok' => false]); exit; }
        $segs = ge_read_segments($v['file_path']);
        $n = 0; foreach ($segs as $sg) $n += count($sg);
        $step = max(1, (int)ceil($n / 1500));
        $segs = array_map(fn($sg) => array_values(array_map(fn($p) => [$p[0], $p[1]], array_filter($sg, fn($p, $i) => $i % $step === 0 || $i === count($sg) - 1, ARRAY_FILTER_USE_BOTH))), $segs);
        echo json_encode(['ok' => true, 'segs' => $segs]);
        exit;
    }
    // Download any track in the dropdown as a GPX file
    $key = (string)$_GET['track_download'];
    $file = null; $label = 'track';
    if (preg_match('/^v(\d+)$/', $key, $m)) {
        $v = ge_history_load($summit_id, $tgid)['versions'][(int)$m[1]] ?? null;
        if ($v) { $file = $v['file_path']; $label = $v['label'] ?? 'track'; }
    } elseif (($v = ge_shared_edit_get($db, $ts['sota_ref'] ?? '', $key))) {
        $file = $v['file_path']; $label = 'edited by ' . ($v['saved_by'] ?? 'a user');
    } elseif (preg_match('/^s(\d+)$/', $key, $m) && ($t = $find_route((int)$m[1]))) {
        $f = ge_smp_route_file($ts['sota_ref'], $t);
        if ($f) { $file = $f['path']; $label = 'SOTA Maps ' . ($t['track_title'] ?? ''); }
    }
    if (!$file || !is_readable($file)) { http_response_code(404); echo 'That track is no longer available.'; exit; }
    $dl = trim(preg_replace('/[^A-Za-z0-9]+/', '-', ($ts['sota_ref'] ?? '') . ' ' . $ts['name'] . ' ' . $label), '-');
    header('Content-Type: application/gpx+xml');
    header('Content-Disposition: attachment; filename="' . substr($dl, 0, 90) . '.gpx"');
    readfile($file);
    exit;
}

// Flag: fetch GPX from SOTAmaps in the background after page load
$fetch_gpx_async        = isset($_GET['fetch_gpx']) && $_GET['fetch_gpx'] === '1';
$show_nomination_overlay = isset($_GET['nominated']);

// Check for success messages
if (isset($_GET['nominated'])) {
    $message = $fetch_gpx_async
        ? "✓ Summit saved to your dashboard! Searching for a community route…"
        : "✓ Summit saved to your dashboard! Use the tools below to add trail info and import a GPS track.";
}
if (isset($_GET['saved'])) {
    $message = "Summit updated successfully!";
}
if (isset($_GET['track_switched'])) {
    $message = "Track switched. Distance, climb and hike time now come from it.";
}
if (isset($_GET['track_error'])) {
    $error = 'Could not switch tracks: ' . mb_substr((string)$_GET['track_error'], 0, 120);
}
if (isset($_GET['advisory'])) {
    $message = ['removed' => 'Advisory Notice removed.', 'edited' => 'Advisory Notice updated.'][$_GET['advisory']]
        ?? 'Advisory Notice posted. It now shows at the top of this summit for everyone.';
}
if (isset($_GET['advisory_error'])) {
    $error = (string)$_GET['advisory_error'];
}
if (isset($_GET['geocoded'])) {
    $message = $_GET['geocoded'];
}
if (isset($_GET['drive_error'])) {
    $error = $_GET['drive_error'] == 2
        ? 'No address set, add a starting address in the Manage Dashboards page first.'
        : 'Travel time calculation failed. Check that your Google Maps API key has the Distance Matrix API enabled, or try again.';
}


// Quick summit/group name lookup used for activity logging on POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' || !empty($_FILES['gpx_file'])) {
    $_ls = $db->prepare("SELECT s.name, s.sota_ref, pg.name AS grp FROM summits s LEFT JOIN planning_groups pg ON s.planning_group_id = pg.id WHERE s.id = ?");
    $_ls->execute([$summit_id]);
    $_li = $_ls->fetch() ?: [];
    $log_summit_name = $_li['name']     ?? "Summit #$summit_id";
    $log_sota_ref    = $_li['sota_ref'] ?? '';
    $log_group_name  = $_li['grp']      ?? ($current_group['name'] ?? '');
    unset($_ls, $_li);
    // Change log: remember how the summit looks now; differences are recorded when the request ends
    summit_log_watch($db, $summit_id);
}

// ========== GPX UPLOAD HANDLER ==========
if (isset($_FILES['gpx_file']) && $_FILES['gpx_file']['error'] === UPLOAD_ERR_OK) {
    $error_msg = '';
    
    // Current group already loaded at top
    if ($current_group) {
        $allowed_ext = ['gpx'];
        $file_ext = strtolower(pathinfo($_FILES['gpx_file']['name'], PATHINFO_EXTENSION));
        
        if (!in_array($file_ext, $allowed_ext)) {
            $error = "Only .gpx files allowed";
        } else {
            $upload_dir = __DIR__ . '/gpx_files';
            if (!is_dir($upload_dir)) {
                if (!mkdir($upload_dir, 0755, true)) {
                    $error = "Could not create upload directory";
                }
            }
            
            if (!$error) {
                $filename = preg_replace('/[^a-zA-Z0-9_-]/', '_', $summit_id) . '_grp' . $current_group['id'] . '_' . time() . '.gpx';
                $filepath = $upload_dir . '/' . $filename;
                
                if (move_uploaded_file($_FILES['gpx_file']['tmp_name'], $filepath)) {
                    // File uploaded, now analyze it
                    $gpx_stats = analyze_gpx_track($filepath, null); // We'll get SOTA ref later
                    
                    if ($gpx_stats) {
                        try {
                            // Keep the old track in the summit's track list (its file is never deleted), then replace it
                            $_had = $db->prepare("SELECT COUNT(*) FROM gpx_tracks WHERE summit_id = ? AND planning_group_id = ?");
                            $_had->execute([$summit_id, $current_group['id']]);
                            $had_track = (int)$_had->fetchColumn() > 0;
                            ge_history_note_current($db, $summit_id, $current_group['id']);

                            $db->prepare("DELETE FROM gpx_tracks WHERE summit_id = ? AND planning_group_id = ?")
                               ->execute([$summit_id, $current_group['id']]);
                            
                            // Auto-enable hike time only when the GPX has real timestamp data
                            $use_for_hike = $gpx_stats['has_timestamps'] ? 1 : 0;

                            // Insert new GPX record
                            $stmt = $db->prepare("
                                INSERT INTO gpx_tracks (
                                    summit_id, planning_group_id, filename, file_path,
                                    total_time, hiking_time, activation_time, rest_break_time,
                                    total_distance, hiking_distance, max_elevation, min_elevation,
                                    elevation_gain, elevation_loss, avg_speed, hiking_speed,
                                    num_points, summit_lat, summit_lon, using_api,
                                    activation_zone_polygon, activation_zone_method,
                                    use_for_hike_time, use_for_elevation, track_type
                                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                            ");
                            $stmt->execute([
                                $summit_id, $current_group['id'], $filename, $filepath,
                                $gpx_stats['total_time'], $gpx_stats['hiking_time'],
                                $gpx_stats['activation_time'], $gpx_stats['rest_break_time'],
                                $gpx_stats['total_distance'], $gpx_stats['hiking_distance'],
                                $gpx_stats['max_elevation'], $gpx_stats['min_elevation'],
                                $gpx_stats['elevation_gain'], $gpx_stats['elevation_loss'],
                                $gpx_stats['avg_speed'], $gpx_stats['hiking_speed'],
                                $gpx_stats['num_points'], $gpx_stats['summit_lat'],
                                $gpx_stats['summit_lon'], $gpx_stats['using_api'] ? 1 : 0,
                                $gpx_stats['activation_zone_polygon'], $gpx_stats['activation_zone_method'],
                                $use_for_hike, $use_for_hike,
                                $gpx_stats['track_type'] ?? 'round-trip'
                            ]);

                            // Auto-set trailhead from GPX detection if none is saved yet
                            if (!empty($gpx_stats['trailhead_lat'])) {
                                $thSet = $db->prepare("UPDATE summits SET trailhead_lat = ?, trailhead_lng = ?, trailhead_manual = 0 WHERE id = ? AND (trailhead_lat IS NULL OR trailhead_lat = '')");
                                $thSet->execute([$gpx_stats['trailhead_lat'], $gpx_stats['trailhead_lon'], $summit_id]);
                                // Then snap it to a nearby OpenStreetMap trailhead or parking spot in the background as soon as the
                                // page reloads (same queue, retry and log as the SOTA Maps import; see osm_trailhead_lib.php)
                                if ($thSet->rowCount() > 0) {
                                    trailhead_snap_queue($db, $summit_id, $log_sota_ref, (float)$gpx_stats['trailhead_lat'], (float)$gpx_stats['trailhead_lon']);
                                }
                            }

                            // Only overwrite distance/elevation from GPX when it has timestamps
                            // (real recorded hike). Route-only GPX files leave manual data intact.
                            if ($use_for_hike) {
                                $db->prepare("
                                    UPDATE summits SET
                                        hike_distance_mi = ?,
                                        hike_elevation_gain_ft = ?,
                                        gpx_source = 'user_upload',
                                        data_source = 'gpx'
                                    WHERE id = ?
                                ")->execute([
                                    round($gpx_stats['total_distance'] * 0.621371, 2),
                                    round($gpx_stats['elevation_gain'] * 3.28084),
                                    $summit_id
                                ]);
                            }

                            if ($use_for_hike) {
                                $message = "✓ GPX uploaded, hike time enabled (calculated from the track's distance and climb).";
                            } else {
                                $message = "✓ GPX uploaded (route/track only, no timestamps). Map and elevation data saved; hike time not enabled.";
                            }
                            
                            $db->prepare("UPDATE summits SET gpx_opted_out = 0 WHERE id = ?")->execute([$summit_id]);
                            logActivity($db, 'GPX uploaded', $log_summit_name, $log_sota_ref, $log_group_name);
                            summit_log_event($db, $summit_id, 'GPX track', '', 'Uploaded ' . basename($_FILES['gpx_file']['name']));
                            ge_history_add($summit_id, $current_group['id'], [
                                'label' => 'Uploaded ' . mb_substr(basename($_FILES['gpx_file']['name']), 0, 60),
                                'kind' => 'upload', 'file_path' => $filepath, 'filename' => $filename,
                                'points' => (int)$gpx_stats['num_points'], 'km' => round((float)$gpx_stats['total_distance'], 2),
                            ]);
                            // Replacing another track: the new one starts at its own starting point (each track keeps its own)
                            if ($had_track && !empty($gpx_stats['trailhead_lat'])) {
                                $db->prepare("UPDATE summits SET trailhead_lat = ?, trailhead_lng = ?, trailhead_manual = 1 WHERE id = ?")
                                   ->execute([$gpx_stats['trailhead_lat'], $gpx_stats['trailhead_lon'], $summit_id]);
                            }
                            header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&gpx=1"));
                            exit;
                        } catch (Exception $e) {
                            $error = "Database error: " . $e->getMessage();
                        }
                    } else {
                        $error = "Could not analyze GPX file. Ensure it contains valid trackpoints with time and elevation data.";
                    }
                } else {
                    $error = "Failed to upload file. Check directory permissions.";
                }
            }
        }
    }
}

// Handle GPS preferences update (single checkbox controls all GPS data)
if (isset($_POST['update_gpx_preferences'])) {
    if ($current_group) {
        $use_gps = isset($_POST['use_gps_data']) ? 1 : 0;

        $stmt = $db->prepare("
            UPDATE gpx_tracks
            SET use_for_hike_time = ?, use_for_elevation = ?
            WHERE summit_id = ? AND planning_group_id = ?
        ");
        $stmt->execute([$use_gps, $use_gps, $summit_id, $current_group['id']]);
        summit_log_event($db, $summit_id, 'Use GPX data for hike time and elevation', $use_gps ? 'Off' : 'On', $use_gps ? 'On' : 'Off');

        header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&saved=1"));
        exit;
    }
}


if (isset($_POST['remove_gpx_track'])) {
    if ($current_group) {
        $stmt = $db->prepare("SELECT file_path, from_global_library FROM gpx_tracks WHERE summit_id = ? AND planning_group_id = ?");
        $stmt->execute([$summit_id, $current_group['id']]);
        $track = $stmt->fetch();
        if ($track) {
            // The file is kept and the track stays in the summit's track list, so a removal can be undone
            ge_history_note_current($db, $summit_id, $current_group['id']);
            ge_history_set_current($summit_id, $current_group['id'], null);
            $db->prepare("DELETE FROM gpx_tracks WHERE summit_id = ? AND planning_group_id = ?")->execute([$summit_id, $current_group['id']]);
            $db->prepare("UPDATE summits SET gpx_opted_out = 1 WHERE id = ?")->execute([$summit_id]);
            summit_log_event($db, $summit_id, 'GPX track', 'Track present', 'Removed');
        }
        header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&saved=1"));
        exit;
    }
}

// Track box: switch to another track (v<index> = saved on this dashboard, s<hdr_id> = SOTA Maps route)
if (isset($_POST['use_track']) && $current_group) {
    $sr = $db->prepare("SELECT * FROM summits WHERE id = ?");
    $sr->execute([$summit_id]);
    $srow = $sr->fetch(PDO::FETCH_ASSOC);
    $key = (string)$_POST['use_track'];
    // The track being left keeps its own settings (use-data box, starting point, hand-entered numbers)
    if ($srow) ge_history_note_current($db, $summit_id, (int)$srow['planning_group_id']);
    if (!$srow) $r = ['ok' => false, 'error' => 'Summit not found'];
    elseif (preg_match('/^v(\d+)$/', $key, $m)) $r = ge_restore($db, $srow, (int)$srow['planning_group_id'], (int)$m[1], ['use_for_planning' => true, 'set_start' => false]);
    elseif (preg_match('/^s(\d+)$/', $key, $m)) $r = ge_use_smp_route($db, $srow, (int)$srow['planning_group_id'], (int)$m[1]);
    elseif (preg_match('/^e\d+-\d+$/', $key)) $r = ge_use_shared_edit($db, $srow, (int)$srow['planning_group_id'], $key);
    else $r = ['ok' => false, 'error' => 'Pick a track first'];
    if ($r['ok']) {
        $db->prepare("UPDATE summits SET gpx_opted_out = 0 WHERE id = ?")->execute([$summit_id]);
        ge_track_state_apply($db, $srow, (int)$srow['planning_group_id']);
    }
    header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], ($r['ok'] ? "&track_switched=1" : "&track_error=" . urlencode($r['error'])) . "#gpx-card"));
    exit;
}
// Track box: give the track in use a short name ("Gate open"), so seasonal routes are easy to tell apart
if (isset($_POST['rename_track_key']) && $current_group) {
    $sr = $db->prepare("SELECT planning_group_id FROM summits WHERE id = ?");
    $sr->execute([$summit_id]);
    $gid = (int)$sr->fetchColumn();
    $key = (string)$_POST['rename_track_key'];
    if ($key === 'cur') {   // an older upload not in the track list yet: add it first
        $h = ge_history_note_current($db, $summit_id, $gid);
        $key = $h['current'] !== null ? 'v' . $h['current'] : '';
    }
    if ($key !== '') ge_track_name_set($summit_id, $gid, $key, (string)($_POST['rename_track_name'] ?? ''));
    header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "#gpx-card"));
    exit;
}

// ========== END GPX UPLOAD HANDLER ==========

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Disconnect from shared data
    if (isset($_POST['use_custom_data'])) {
        $stmt = $db->prepare("UPDATE summits SET uses_shared_data = FALSE WHERE id = ?");
        $stmt->execute([$summit_id]);
        header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&saved=1"));
        exit;
    }
    
    // Delete summit
    if (isset($_POST['delete_summit'])) {
        $stmt = $db->prepare("DELETE FROM summits WHERE id = ?");
        $stmt->execute([$summit_id]);
        header('Location: ' . appBasePath() . 'index.php');
        exit;
    }
    
    // Geocode address OR use direct lat/long
    if (isset($_POST['geocode_address'])) {
        // FIRST: Save all other form fields if they were provided
        if (isset($_POST['status']) || isset($_POST['difficulty']) || isset($_POST['hike_distance_mi'])) {
            $stmt = $db->prepare("
                UPDATE summits SET
                    status = ?,
                    difficulty = ?,
                    hike_distance_mi = ?,
                    hike_elevation_gain_ft = ?,
                    hike_time_up_min = ?,
                    hike_time_down_min = ?,
                    trail_link = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $_POST['status'] ?? $summit['status'],
                $_POST['difficulty'] ?? $summit['difficulty'],
                $_POST['hike_distance_mi'] ?: null,
                $_POST['hike_elevation_gain_ft'] ?: null,
                $_POST['hike_time_up_min'] ?: null,
                $_POST['hike_time_down_min'] ?: null,
                (cleanUserUrl($_POST['trail_link'] ?? '') ?? ''),
                $summit_id
            ]);
        }
        
        // THEN: Process geocoding
        $input = trim($_POST['trailhead_address']);
        
        if (!empty($input)) {
            // Check if input is lat/long format (e.g., "34.23938, -118.09335")
            if (preg_match('/^(-?\d+\.?\d*)\s*,\s*(-?\d+\.?\d*)$/', $input, $matches)) {
                // Direct lat/long input - use EXACT values
                $lat = floatval($matches[1]);
                $lng = floatval($matches[2]);
                
                $stmt = $db->prepare("UPDATE summits SET trailhead_lat = ?, trailhead_lng = ?, trailhead_manual = TRUE WHERE id = ?");
                $stmt->execute([$lat, $lng, $summit_id]);
                if ($current_group) ge_track_user_start_set($db, $summit_id, $current_group['id'], $lat, $lng);
                
                $msg = urlencode("Coordinates set to: $lat, $lng (exact) + other fields saved");
                header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&geocoded=" . $msg));
                exit;
            } else {
                // Address string - geocode it
                $geocode_url = "https://maps.googleapis.com/maps/api/geocode/json?address=" . 
                               urlencode($input) . "&key=" . GOOGLE_MAPS_API_KEY;
                
                $ch = curl_init($geocode_url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
                curl_setopt($ch, CURLOPT_TIMEOUT, 8);
                $response = curl_exec($ch);
                curl_close($ch);
                
                if ($response) {
                    $geocode = json_decode($response, true);
                    if ($geocode['status'] === 'OK' && isset($geocode['results'][0]['geometry']['location'])) {
                        $lat = $geocode['results'][0]['geometry']['location']['lat'];
                        $lng = $geocode['results'][0]['geometry']['location']['lng'];
                        $formatted_address = $geocode['results'][0]['formatted_address'];
                        
                        $stmt = $db->prepare("UPDATE summits SET trailhead_lat = ?, trailhead_lng = ?, trailhead_manual = FALSE WHERE id = ?");
                        $stmt->execute([$lat, $lng, $summit_id]);
                        if ($current_group) ge_track_user_start_set($db, $summit_id, $current_group['id'], $lat, $lng);
                        
                        $msg = urlencode("Starting point set to: " . $formatted_address . " + other fields saved");
                        header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&geocoded=" . $msg));
                        exit;
                    }
                }
            }
        }
        $error = "Could not geocode address or parse coordinates.";
    }
    
    // Calculate drive time
    if (isset($_POST['calculate_drive_time'])) {
        $selected_address = getSelectedAddress($db);
        if ($selected_address) {
            $stmt = $db->prepare("SELECT trailhead_lat, trailhead_lng, latitude, longitude FROM summits WHERE id = ?");
            $stmt->execute([$summit_id]);
            $summit_data = $stmt->fetch();

            // Google Routes (road closures included); falls back to summit coords if the trailhead has no road route
            $dl = drive_leg_summit_rt($db, $summit_data, $selected_address);
            $drive_time = $dl['rt'] === null ? null : intdiv($dl['rt'], 2);

            if ($drive_time !== null) {
                $drive_time_rt = $drive_time * 2;
                $stmt = $db->prepare("UPDATE summits SET drive_time_min = ? WHERE id = ?");
                $stmt->execute([$drive_time_rt, $summit_id]);
                saveDriveTimeCache($db, array_merge($summit_data, ['id' => $summit_id]), $selected_address, $drive_time_rt);
                $msg = urlencode("Travel time (RT): " . formatTime($drive_time_rt));
                header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&geocoded=" . $msg));
            } else {
                header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&drive_error=1"));
            }
        } else {
            header("Location: " . summitUrl($summit_ref, null, "&drive_error=2"));
        }
        exit;
    }
    
    // Update summit
    if (isset($_POST['update_summit'])) {
        try {
            $trailhead_lat = !empty($_POST['trailhead_lat']) ? (float)$_POST['trailhead_lat'] : null;
            $trailhead_lng = !empty($_POST['trailhead_lng']) ? (float)$_POST['trailhead_lng'] : null;
            $trailhead_manual = ($trailhead_lat !== null && $trailhead_lng !== null);
            $_th = $db->prepare("SELECT trailhead_lat, trailhead_lng FROM summits WHERE id = ?");
            $_th->execute([$summit_id]);
            $_th_old = $_th->fetch(PDO::FETCH_ASSOC) ?: [];
            $_th_moved = ($trailhead_lat === null) !== empty($_th_old['trailhead_lat'])
                || ($trailhead_lat !== null && (abs($trailhead_lat - (float)$_th_old['trailhead_lat']) > 0.00001 || abs($trailhead_lng - (float)$_th_old['trailhead_lng']) > 0.00001));

            // Note: last_activated_date / activated_by are managed exclusively by the
            // Add Activation / Delete Activation handlers, never overwritten here.
            $stmt = $db->prepare("
                UPDATE summits SET
                    status = ?,
                    difficulty = ?,
                    cell_service = ?,
                    trail_link = ?,
                    hike_distance_mi = ?,
                    hike_elevation_gain_ft = ?,
                    trailhead_lat = ?,
                    trailhead_lng = ?,
                    trailhead_manual = ?
                WHERE id = ?
            ");

            $stmt->execute([
                $_POST['status'],
                $_POST['difficulty'] ?? null,
                $_POST['cell_service'] ?: null,
                (cleanUserUrl($_POST['trail_link'] ?? '') ?? ''),
                $_POST['hike_distance_mi'] ?: null,
                $_POST['hike_elevation_gain_ft'] ?: null,
                $trailhead_lat,
                $trailhead_lng,
                $trailhead_manual,
                $summit_id
            ]);
            if ($_th_moved && $current_group) ge_track_user_start_set($db, $summit_id, $current_group['id'], $trailhead_lat, $trailhead_lng);
            
            // Calculate hike times
            if (!empty($_POST['hike_distance_mi']) && !empty($_POST['hike_elevation_gain_ft'])) {
                $distance = (float)$_POST['hike_distance_mi'];
                $elevation = (int)$_POST['hike_elevation_gain_ft'];
                
                $pace = $current_group['pace_multiplier'] ?? 1.0;
                $time_up = calculateHikeTime($distance / 2, $elevation, $pace);
                $time_down = calculateHikeTime($distance / 2, 0, $pace);

                $stmt = $db->prepare("UPDATE summits SET hike_time_up_min = ?, hike_time_down_min = ? WHERE id = ?");
                $stmt->execute([$time_up, $time_down, $summit_id]);
            }

            logActivity($db, 'Summit edited', $log_summit_name, $log_sota_ref, $log_group_name);
            header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&saved=1"));
            exit;
        } catch (PDOException $e) {
            $error = "Database error: " . $e->getMessage();
        }
    }
    
    // Add note
    if (isset($_POST['add_note'])) {
        $is_public = isset($_POST['note_public']) ? 1 : 0;
        $stmt = $db->prepare("INSERT INTO summit_notes (summit_id, user_callsign, note, planning_group_id, is_public) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$summit_id, $_SESSION['sota_callsign'], $_POST['note'], $current_group['id'], $is_public]);
        logActivity($db, 'Note added', $log_summit_name, $log_sota_ref, $log_group_name);
        summit_log_event($db, $summit_id, 'Note added', '', trim($_POST['note'] ?? ''));
        header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&saved=1"));
        exit;
    }

    // Delete note
    if (isset($_POST['delete_note'])) {
        $_on = $db->prepare("SELECT note FROM summit_notes WHERE id = ? AND summit_id = ?");
        $_on->execute([$_POST['note_id'], $summit_id]);
        $_old_note = $_on->fetchColumn();
        $stmt = $db->prepare("DELETE FROM summit_notes WHERE id = ? AND (planning_group_id = ? OR user_callsign = ? OR planning_group_id IS NULL)");
        $stmt->execute([$_POST['note_id'], $current_group['id'], $_SESSION['sota_callsign']]);
        if ($stmt->rowCount() && $_old_note !== false) summit_log_event($db, $summit_id, 'Note deleted', trim($_old_note), '');
        header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&saved=1"));
        exit;
    }

    // Advisory Notice: post (any signed-in user), edit or remove (poster or Admin Mode)
    if (isset($_POST['add_advisory']) || isset($_POST['remove_advisory']) || isset($_POST['edit_advisory'])) {
        if (isset($_POST['edit_advisory'])) {
            $_res = advisory_update($db, $_POST['advisory_id'] ?? 0, $log_sota_ref, $_POST['advisory_level'] ?? '', $_POST['advisory_message'] ?? '', $_SESSION['sota_callsign'], isAdminMode());
            if (is_array($_res)) {
                $_lv = advisory_levels();
                logActivity($db, 'Advisory Notice edited', $log_summit_name, $log_sota_ref, $log_group_name);
                summit_log_event($db, $summit_id, 'Advisory Notice edited',
                    ($_lv[$_res['level']]['label'] ?? 'Notice') . ': ' . $_res['message'],
                    $_lv[$_POST['advisory_level']]['label'] . ': ' . trim($_POST['advisory_message']));
                header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&advisory=edited"));
            } else {
                header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&advisory_error=" . urlencode($_res) . "#advisory-form"));
            }
        } elseif (isset($_POST['add_advisory'])) {
            $_res = advisory_add($db, $log_sota_ref, $_POST['advisory_level'] ?? '', $_POST['advisory_message'] ?? '', $_SESSION['sota_callsign']);
            if (is_int($_res)) {
                $_lvl = advisory_levels()[$_POST['advisory_level']]['label'];
                logActivity($db, 'Advisory Notice posted', $log_summit_name, $log_sota_ref, $log_group_name);
                summit_log_event($db, $summit_id, 'Advisory Notice posted', '', $_lvl . ': ' . trim($_POST['advisory_message']));
                header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&advisory=posted"));
            } else {
                header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&advisory_error=" . urlencode($_res) . "#advisory-form"));
            }
        } else {
            $_row = advisory_remove($db, $_POST['advisory_id'] ?? 0, $log_sota_ref, $_SESSION['sota_callsign'], isAdminMode());
            if ($_row) {
                logActivity($db, 'Advisory Notice removed', $log_summit_name, $log_sota_ref, $log_group_name);
                summit_log_event($db, $summit_id, 'Advisory Notice removed', advisory_levels()[$_row['level']]['label'] . ': ' . $_row['message'], '');
                header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&advisory=removed"));
            } else {
                header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&advisory_error=" . urlencode('That notice could not be removed. Only the person who posted it can remove it.')));
            }
        }
        exit;
    }

    // Add planned activation
    if (isset($_POST['add_planned_activation'])) {
        if ($current_group) {
            $stmt = $db->prepare("
                INSERT INTO planned_activations
                    (summit_id, planning_group_id, planned_date, hike_start_time, callsigns, activation_duration_min, invitation_message, travel_notes, location_link, created_by, share_token, legacy_id_link)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
            ");
            $stmt->execute([
                $summit_id,
                $current_group['id'],
                $_POST['planned_date'],
                $_POST['hike_start_time'],
                $_POST['planned_callsigns'],
                (int)$_POST['activation_duration_min'],
                $_POST['invitation_message'] ?: null,
                $_POST['travel_notes'] ?: null,
                cleanUserUrl($_POST['location_link'] ?? ''),
                getCurrentCallsign(),
                invite_new_token()
            ]);
            logActivity($db, 'Activation scheduled', $log_summit_name, $log_sota_ref, $log_group_name);
            summit_log_event($db, $summit_id, 'Planned activation', '', 'Scheduled for ' . ($_POST['planned_date'] ?? '') . ' ' . ($_POST['hike_start_time'] ?? ''));
            header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&saved=1"));
            exit;
        }
    }

    // Delete planned activation
    if (isset($_POST['delete_planned_activation'])) {
        if ($current_group) {
            $pa_id = (int)$_POST['planned_activation_id'];
            $stmt = $db->prepare("DELETE FROM planned_activations WHERE id = ? AND planning_group_id = ?");
            $_pd = $db->prepare("SELECT planned_date, hike_start_time FROM planned_activations WHERE id = ? AND planning_group_id = ?");
            $_pd->execute([$pa_id, $current_group['id']]);
            $_pdr = $_pd->fetch(PDO::FETCH_ASSOC);
            $stmt->execute([$pa_id, $current_group['id']]);
            if ($_pdr && $stmt->rowCount()) summit_log_event($db, $summit_id, 'Planned activation', 'Scheduled for ' . $_pdr['planned_date'] . ' ' . $_pdr['hike_start_time'], 'Deleted');
            header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&saved=1"));
            exit;
        }
    }

    // Reset trailhead
    if (isset($_POST['reset_trailhead'])) {
        $stmt = $db->prepare("UPDATE summits SET trailhead_lat = NULL, trailhead_lng = NULL, trailhead_manual = FALSE WHERE id = ?");
        $stmt->execute([$summit_id]);
        if ($current_group) ge_track_user_start_set($db, $summit_id, $current_group['id'], null, null);
        logActivity($db, 'Trailhead reset', $log_summit_name, $log_sota_ref, $log_group_name);
        header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&saved=1"));
        exit;
    }

    // Set trailhead via map right-click (AJAX)
    if (isset($_POST['set_trailhead'])) {
        header('Content-Type: application/json');
        $lat = !empty($_POST['trailhead_lat']) ? (float)$_POST['trailhead_lat'] : null;
        $lng = !empty($_POST['trailhead_lng']) ? (float)$_POST['trailhead_lng'] : null;
        if ($lat !== null && $lng !== null) {
            $stmt = $db->prepare("UPDATE summits SET trailhead_lat = ?, trailhead_lng = ?, trailhead_manual = TRUE WHERE id = ?");
            $stmt->execute([$lat, $lng, $summit_id]);
            if ($current_group) ge_track_user_start_set($db, $summit_id, $current_group['id'], $lat, $lng);
            logActivity($db, 'Trailhead set via map', $log_summit_name, $log_sota_ref, $log_group_name);
            echo json_encode(['ok' => true]);
        } else {
            echo json_encode(['ok' => false, 'error' => 'Invalid coordinates']);
        }
        exit;
    }

    // Edit planned activation
    if (isset($_POST['edit_planned_activation'])) {
        if ($current_group) {
            $pa_id = (int)$_POST['planned_activation_id'];
            $stmt = $db->prepare("
                UPDATE planned_activations
                SET planned_date = ?, hike_start_time = ?, callsigns = ?,
                    activation_duration_min = ?, invitation_message = ?, travel_notes = ?, location_link = ?
                WHERE id = ? AND planning_group_id = ?
            ");
            $stmt->execute([
                $_POST['planned_date'],
                $_POST['hike_start_time'],
                $_POST['planned_callsigns'],
                (int)$_POST['activation_duration_min'],
                $_POST['invitation_message'] ?: null,
                $_POST['travel_notes'] ?: null,
                cleanUserUrl($_POST['location_link'] ?? ''),
                $pa_id,
                $current_group['id']
            ]);
            header("Location: " . summitUrl($summit_ref, $_addr['planning_group_id'], "&saved=1"));
            exit;
        }
    }
}

// Fetch summit data
$stmt = $db->prepare("SELECT * FROM summits WHERE id = ?");
$stmt->execute([$summit_id]);
$summit = $stmt->fetch();

// Get GPX data for this summit/group
$gpx_data = null;
$sotamaps_track_count = null;
$sotamaps_contributor = '';
$sotamaps_track_title = '';
$lib_source = '';      // 'sotamaps' or 'contrib' (a track an activator shared outside SOTA Maps, e.g. AA6XA)
if ($current_group) {
    $stmt = $db->prepare("SELECT * FROM gpx_tracks WHERE summit_id = ? AND planning_group_id = ?");
    $stmt->execute([$summit_id, $current_group['id']]);
    $gpx_data = $stmt->fetch();

    // Auto-link from global library if the summit has no GPX but the library has one now
    // (covers summits nominated before the cron caught up with their association)
    // Skip if the user explicitly removed the track (gpx_opted_out = 1)
    if (!$gpx_data && empty($summit['gpx_opted_out']) && !empty($summit['sota_ref'])) {
        $gl = $db->prepare("SELECT * FROM global_gpx_tracks WHERE sota_ref = ?");
        $gl->execute([$summit['sota_ref']]);
        $global = $gl->fetch();
        if ($global && file_exists($global['file_path'])) {
            $db->prepare("
                INSERT IGNORE INTO gpx_tracks (
                    summit_id, planning_group_id, filename, file_path,
                    total_time, hiking_time, activation_time, rest_break_time,
                    total_distance, hiking_distance, max_elevation, min_elevation,
                    elevation_gain, elevation_loss, avg_speed, hiking_speed,
                    num_points, summit_lat, summit_lon, using_api,
                    activation_zone_polygon, activation_zone_method,
                    use_for_hike_time, use_for_elevation, from_global_library
                ) VALUES (?, ?, ?, ?, 0, 0, 0, 0, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, 0, NULL, 'none', 1, 1, 1)
            ")->execute([
                $summit_id, $current_group['id'], $global['filename'], $global['file_path'],
                $global['total_distance'], $global['total_distance'],
                $global['max_elevation'], $global['min_elevation'],
                $global['elevation_gain'], $global['elevation_loss'],
                $global['num_points'], $global['summit_lat'], $global['summit_lon'],
            ]);
            // Auto-fill hike stats and trailhead only if not already set
            $su = []; $sp = [];
            if (!empty($global['elevation_gain']) && $global['elevation_gain'] > 0) {
                $su[] = "hike_elevation_gain_ft = COALESCE(hike_elevation_gain_ft, ?)";
                $sp[] = round($global['elevation_gain'] * 3.28084);
            }
            if (!empty($global['total_distance']) && $global['total_distance'] > 0) {
                $su[] = "hike_distance_mi = COALESCE(hike_distance_mi, ?)";
                $sp[] = round($global['total_distance'] * 2 * 0.621371, 2);
            }
            if (!empty($global['trailhead_lat']) && $global['trailhead_lat'] != 0) {
                $su[] = "trailhead_lat = COALESCE(NULLIF(trailhead_lat, 0), ?)";
                $sp[] = $global['trailhead_lat'];
                $su[] = "trailhead_lng = COALESCE(NULLIF(trailhead_lng, 0), ?)";
                $sp[] = $global['trailhead_lon'];
            }
            if ($su) { $sp[] = $summit_id; $db->prepare("UPDATE summits SET " . implode(', ', $su) . " WHERE id = ?")->execute($sp); }
            $stmt2 = $db->prepare("SELECT * FROM gpx_tracks WHERE summit_id = ? AND planning_group_id = ?");
            $stmt2->execute([$summit_id, $current_group['id']]);
            $gpx_data = $stmt2->fetch();
        }
    }

    // Load the SOTAmaps track count for the swap UI whenever a SOTA ref is present
    if (!empty($summit['sota_ref'])) {
        $st = $db->prepare("SELECT sotamaps_track_count, source_callsign, source_track_title, source FROM global_gpx_tracks WHERE sota_ref = ?");
        $st->execute([$summit['sota_ref']]);
        $row = $st->fetch();
        if ($row) {
            $sotamaps_track_count    = $row['sotamaps_track_count']; // null = unknown
            $sotamaps_contributor    = $row['source_callsign'] ?? '';
            $sotamaps_track_title    = $row['source_track_title'] ?? '';
            $lib_source              = $row['source'] ?? '';
        }
    }
}

// Lazy fix: if track_type is the migration default and the file exists, re-detect it now.
// Runs once per affected row, then the DB value is correct and this block skips.
if ($gpx_data && $gpx_data['track_type'] === 'round-trip' && file_exists($gpx_data['file_path'])) {
    $re = analyze_gpx_track($gpx_data['file_path'], null);
    if ($re && $re['track_type'] !== 'round-trip') {
        $db->prepare("UPDATE gpx_tracks SET track_type = ? WHERE id = ?")
           ->execute([$re['track_type'], $gpx_data['id']]);
        $gpx_data['track_type'] = $re['track_type'];
        // Descent tracks: hike_elevation_gain_ft was auto-set from elevation_gain (≈0), correct it using elevation_loss
        if ($re['track_type'] === 'descent' && $re['elevation_loss'] > 0) {
            $corrected_gain_ft = round($re['elevation_loss'] * 3.28084);
            $db->prepare("UPDATE summits SET hike_elevation_gain_ft = ? WHERE id = ?")
               ->execute([$corrected_gain_ft, $summit_id]);
            $summit['hike_elevation_gain_ft'] = $corrected_gain_ft;
        }
    }
}

// User's preferred activation/radio time, used for planning, not overridden by GPX
$_us = $db->prepare("SELECT default_activation_time_min FROM user_settings WHERE user_callsign = ?");
$_us->execute([$_SESSION['sota_callsign']]);
$default_activation_min = (int)(($_us->fetchColumn()) ?: 60);


if (!$summit) {
    header('Location: ' . appBasePath() . 'index.php');
    exit;
}

// Fetch upcoming planned activations
$planned_activations_list = [];
if ($current_group) {
    $stmt = $db->prepare("SELECT * FROM planned_activations WHERE summit_id = ? AND planning_group_id = ? ORDER BY planned_date ASC");
    $stmt->execute([$summit_id, $current_group['id']]);
    $planned_activations_list = $stmt->fetchAll();
}

// Fetch notes: show public notes from all groups + this group's private notes + legacy notes
$stmt = $db->prepare("
    SELECT sn.*, pg.name AS group_name
    FROM summit_notes sn
    LEFT JOIN planning_groups pg ON pg.id = sn.planning_group_id
    WHERE sn.summit_id = ?
      AND (sn.is_public = 1 OR sn.planning_group_id = ? OR sn.planning_group_id IS NULL)
    ORDER BY sn.created_at DESC
");
$stmt->execute([$summit_id, $current_group['id']]);
$notes = $stmt->fetchAll();

$advisories = advisory_list($db, $summit['sota_ref'] ?? '');

$trailhead_needs_validation = !empty($summit['trailhead_lat']) && empty($summit['trailhead_manual']);

$selected_address = getSelectedAddress($db);

// Travel time comes from Google Routes (road closures included) and each leg is cached 30 days, so checking it on
// every page load costs nothing after the first. Calculate it when missing and refresh the stored value when it moves.
if ($selected_address && !empty($summit['latitude'])) {
    $auto = drive_leg_summit_rt($db, $summit, $selected_address);
    if ($auto['rt'] !== null && $auto['rt'] > 0 && (int)$auto['rt'] !== (int)($summit['drive_time_min'] ?? 0)
        && ($auto['source'] !== 'matrix' || empty($summit['drive_time_min']))) {
        $db->prepare("UPDATE summits SET drive_time_min = ? WHERE id = ?")->execute([$auto['rt'], $summit_id]);
        saveDriveTimeCache($db, $summit, $selected_address, $auto['rt']);
        $summit['drive_time_min'] = $auto['rt'];
    }
}

// ── SOTA API: official activation history for group members ─────────────────
$sota_member_activations = [];
$last_global_activation  = null;
if ($current_group && !empty($summit['sota_ref'])) {
    // Collect all group member callsigns (owner + members + their additional callsigns)
    $group_callsigns = getGroupHomeCallsigns($db, $current_group['id']);

    // Cache SOTA API results in app_settings (24-hour TTL)
    $all_sota_activations = fetchSotaActivations($db, $summit['sota_ref']);

    if (is_array($all_sota_activations)) {
        foreach ($all_sota_activations as $act) {
            $cs = strtoupper(trim($act['ownCallsign'] ?? ''));
            if (sotaCallsignMatchesHome($cs, $group_callsigns) !== null) {
                $sota_member_activations[] = [
                    'date'     => $act['activationDate'] ?? '',
                    'callsign' => $cs,
                    'qsos'     => (int)($act['qsos'] ?? 0),
                ];
            }
        }
        usort($sota_member_activations, fn($a,$b) => strcmp($b['date'], $a['date']));

        // Most recent activation globally (anyone, worldwide)
        $sorted_all = $all_sota_activations;
        usort($sorted_all, fn($a,$b) => strcmp($b['activationDate'] ?? '', $a['activationDate'] ?? ''));
        $last_global_activation = !empty($sorted_all) ? [
            'date'     => $sorted_all[0]['activationDate'] ?? '',
            'callsign' => strtoupper(trim($sorted_all[0]['ownCallsign'] ?? '')),
        ] : null;

        // Push the most recent group-member activation back to the summits table
        // so the dashboard last-activated field stays current
        if (!empty($sota_member_activations)) {
            $most_recent = $sota_member_activations[0];
            $new_date    = gmdate('Y-m-d', strtotime($most_recent['date']));
            markSummitActivated($db, $summit_id, $new_date, $most_recent['callsign']);
        }
    }
}

// ── SOTAwatch alerts for this summit ────────────────────────────────────────
// Stored copy only here (no network call); the page refreshes it in the background after load.
require_once 'sota_alerts_lib.php';
$sota_alerts = !empty($summit['sota_ref']) ? sota_alerts_for_ref($db, $summit['sota_ref'], false) : [];

// Track type determines how one-way GPX tracks are used for round-trip planning
$track_type = $gpx_data['track_type'] ?? 'round-trip';
$gpx_download_name = $gpx_data ? preg_replace('/[^a-zA-Z0-9]+/', '-', $summit['name'] ?? 'summit')
    . ($summit['sota_ref'] ? '-' . preg_replace('/[^a-zA-Z0-9]+/', '-', $summit['sota_ref']) : '')
    . '.gpx' : '';
$one_way = ($track_type === 'ascent' || $track_type === 'descent');
// // Recorded GPX times are never used: pace differs per hiker, so hike time is always
// Naismith's rule applied to the track's distance and climb.
$has_timestamps = false;

// Elevation gain, resolve first so hike time can use it
// A track with no <ele> data (some SOTAmaps uploads) records 0 gain/loss; treat that as
// "no elevation data" and fall back to the manual value, same as the dashboard.
if ($gpx_data && $gpx_data['use_for_elevation'] && ($gpx_data['elevation_gain'] ?? 0) > 0) {
    if ($track_type === 'descent') {
        $elevation_gain_display = $gpx_data['elevation_loss'] * 3.28084;
    } else {
        $elevation_gain_display = $gpx_data['elevation_gain'] * 3.28084;
    }
    $elevation_source = 'GPS';
} else {
    $elevation_gain_display = $summit['hike_elevation_gain_ft'];
    $elevation_source = 'Manual';
}

// Distance, resolve second so hike time can use it
if ($gpx_data && $gpx_data['use_for_hike_time'] && $gpx_data['total_distance'] > 0) {
    $dist_km = $gpx_data['total_distance'];
    if ($one_way) $dist_km *= 2;
    $distance_display_mi = round($dist_km * 0.621371, 2);
    $distance_source = $has_timestamps ? 'GPS' : 'Route';
} else {
    $distance_display_mi = $summit['hike_distance_mi'];
    $distance_source = 'Manual';
}

// Hike time, uses whichever distance/elevation source is now active
if ($gpx_data && $gpx_data['use_for_hike_time'] && $has_timestamps) {
    // Real GPS recorded time
    $gpx_hiking_secs = $gpx_data['hiking_time'];
    if ($one_way) $gpx_hiking_secs *= 2;
    $hike_time_total = round($gpx_hiking_secs / 60);
    $hike_time_source = 'GPS';
} else {
    // Naismith's formula from whichever distance/elevation is active (GPS route or manual)
    $hike_time_total = ($distance_display_mi || $elevation_gain_display)
        ? calculateHikeTime($distance_display_mi ?? 0, $elevation_gain_display ?? 0, $current_group['pace_multiplier'] ?? 1.0)
        : 0;
    $hike_time_source = ($gpx_data && $gpx_data['use_for_hike_time'] && !$has_timestamps)
        ? 'Estimated' : 'Calculated';
}
// Drive Up means no hike at all, whatever distance/gain/GPX data is still on file.
$is_drive_up = (($summit['difficulty'] ?? '') === 'drive-up');
if ($is_drive_up) $hike_time_total = 0;
$directions_lat = $summit['trailhead_lat'] ?? $summit['latitude'];
$directions_lng = $summit['trailhead_lng'] ?? $summit['longitude'];

// --- Timeline Gantt data ---
$tl_drive_one = $summit['drive_time_min'] ? intval(round($summit['drive_time_min'] / 2)) : 0;
// The Gantt is always driven by the live $hike_time_total (GPS or Naismith) so it matches the
// stats above it. The stored summits.hike_time_up_min / hike_time_down_min columns are only a
// stale cache from earlier saves, so they are never used here (they used to leak in whenever
// the live value rounded to 0, e.g. a 1 ft gain, or after a GPX was dropped or Drive Up chosen).
$tl_hike_up   = $hike_time_total ? intval(round($hike_time_total * 0.6)) : 0;
$tl_hike_down = $hike_time_total ? $hike_time_total - $tl_hike_up : 0;
// Always use the user's configured radio time for planning, never the GPX-recorded activation time
$tl_activation = $default_activation_min;
$tl_total = $tl_drive_one * 2 + $tl_hike_up + $tl_activation + $tl_hike_down;
$tl_show = $tl_total > 0;
if ($tl_show) {
    $tl_drive_pct      = $tl_drive_one  > 0 ? round($tl_drive_one  / $tl_total * 100, 1) : 0;
    $tl_hike_up_pct    = $tl_hike_up    > 0 ? round($tl_hike_up    / $tl_total * 100, 1) : 0;
    $tl_activation_pct =                       round($tl_activation / $tl_total * 100, 1);
    $tl_hike_down_pct  = $tl_hike_down  > 0 ? round($tl_hike_down  / $tl_total * 100, 1) : 0;
    // Milestones: [pct_position, label, elapsed_minutes]
    $tl_m = [];
    $elapsed = 0;
    if ($tl_drive_one > 0) { $tl_m[] = [0, 'Depart', 0]; }
    $elapsed += $tl_drive_one;
    $tl_m[] = [round($elapsed / $tl_total * 100, 1), 'Starting Point', $elapsed];
    $elapsed += $tl_hike_up;
    if ($tl_hike_up > 0) $tl_m[] = [round($elapsed / $tl_total * 100, 1), 'Summit', $elapsed];
    $elapsed += $tl_activation;
    $tl_m[] = [round($elapsed / $tl_total * 100, 1), 'Radio Done', $elapsed];
    $elapsed += $tl_hike_down;
    if ($tl_hike_down > 0) $tl_m[] = [round($elapsed / $tl_total * 100, 1), 'Starting Point', $elapsed];
    $elapsed += $tl_drive_one;
    if ($tl_drive_one > 0) $tl_m[] = [round($elapsed / $tl_total * 100, 1), 'Home', $elapsed];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <base href="<?= htmlspecialchars(appBasePath()) ?>">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= htmlspecialchars($summit['name']) ?> | SOTAplanner</title>
  <link href="assets/fonts/fonts.css" rel="stylesheet">
  <link rel="stylesheet" href="assets/vendor/leaflet-1.9.4/leaflet.css" />
  <script src="assets/vendor/leaflet-1.9.4/leaflet.js"></script>
  <script src="rfi_layer.js?v=<?= @filemtime(__DIR__ . '/rfi_layer.js') ?>"></script>
  <script src="rfi_ui.js?v=<?= @filemtime(__DIR__ . '/rfi_ui.js') ?>"></script>
  <link rel="stylesheet" href="rfi_ui.css?v=<?= @filemtime(__DIR__ . '/rfi_ui.css') ?>">
  <style>
    :root {
      --bg:         #F7F6F3;
      --bg-2:       #EFEDE8;
      --bg-3:       #E5E2DA;
      --ink:        #1C1B19;
      --ink-2:      #4A4844;
      --ink-3:      #6B6964;
      --ink-4:      #73706B;
      --accent:        oklch(52% 0.13 50);
      --accent-2:      oklch(44% 0.13 50);
      --accent-bg:     oklch(96% 0.04 65);
      --accent-border: oklch(84% 0.08 65);
      --green:      #2D8653;
      --green-bg:   #EBF5EF;
      --orange:     #C07020;
      --orange-bg:  #FDF3E7;
      --red:        #C03030;
      --red-bg:     #FBE9E9;
      --blue:       #2B5CA0;
      --blue-bg:    #E8EFF9;
      --gray-badge: #6B7280;
      --gray-bg:    #F3F4F6;
      --surface:    #FFFFFF;
      --border:     #E5E2DA;
      --border-2:   #D4D0C8;
      --font-sans:  'DM Sans', system-ui, sans-serif;
      --font-mono:  'DM Mono', 'Courier New', monospace;
      --r-sm: 4px; --r-md: 8px; --r-lg: 12px; --r-xl: 16px;
      --shadow-sm: 0 1px 3px rgba(28,27,25,0.07), 0 1px 2px rgba(28,27,25,0.05);
      --shadow-md: 0 4px 12px rgba(28,27,25,0.08), 0 2px 4px rgba(28,27,25,0.05);
      --shadow-lg: 0 8px 24px rgba(28,27,25,0.10), 0 4px 8px rgba(28,27,25,0.06);
    }
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    html { font-size: 16px; -webkit-font-smoothing: antialiased; }
    body { font-family: var(--font-sans); background: var(--bg); color: var(--ink); line-height: 1.5; min-height: 100vh; }
    h1,h2,h3,h4,h5 { font-family: var(--font-sans); font-weight: 600; line-height: 1.2; }
    p { line-height: 1.65; color: var(--ink-2); }
    a { color: var(--accent); text-decoration: none; }
    a:hover { text-decoration: underline; }

    /* Topbar */
    .topbar { background: var(--surface); border-bottom: 1px solid var(--border); height: 56px; display: flex; align-items: center; padding: 0 2rem; gap: 1.5rem; position: sticky; top: 0; z-index: 1001; }
    .topbar-logo { display: flex; align-items: center; gap: 0.75rem; text-decoration: none; color: var(--ink); font-weight: 600; font-size: 0.95rem; letter-spacing: -0.01em; flex-shrink: 0; }
    .topbar-logo:hover { text-decoration: none; color: var(--ink); }
    .logo-mark { width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .topbar-divider { width: 1px; height: 20px; background: var(--border); flex-shrink: 0; }
    .topbar-nav { display: flex; align-items: center; gap: 0.25rem; flex: 1; }
    .topbar-nav a { color: var(--ink-3); font-size: 0.875rem; font-weight: 500; padding: 0.5rem 0.75rem; border-radius: var(--r-sm); transition: color 0.15s, background 0.15s; text-decoration: none; white-space: nowrap; }
    .topbar-nav a:hover { color: var(--ink); background: var(--bg-2); text-decoration: none; }
    .topbar-nav a.active { color: var(--ink); background: var(--bg-2); }
    .topbar-right { display: flex; align-items: center; gap: 0.75rem; margin-left: auto; }

    /* Page */
    .page { padding: 2rem; max-width: 1400px; margin: 0 auto; }

    /* Buttons */
    .btn { display: inline-flex; align-items: center; justify-content: center; gap: 0.5rem; padding: 0 1rem; height: 36px; border-radius: var(--r-md); font-family: var(--font-sans); font-size: 0.875rem; font-weight: 500; cursor: pointer; border: none; transition: background 0.15s, box-shadow 0.15s, transform 0.1s; text-decoration: none; white-space: nowrap; line-height: 1; }
    .btn:hover { text-decoration: none; }
    .btn:active { transform: scale(0.98); }
    .btn-primary { background: var(--ink); color: #fff; }
    .btn-primary:hover { background: var(--ink-2); color: #fff; }
    .btn-accent { background: var(--accent); color: #fff; }
    .btn-accent:hover { background: var(--accent-2); color: #fff; }
    .btn-secondary { background: var(--bg-2); color: var(--ink); border: 1px solid var(--border); }
    .btn-secondary:hover { background: var(--bg-3); color: var(--ink); }
    .btn-ghost { background: transparent; color: var(--ink-2); border: 1px solid var(--border); }
    .btn-ghost:hover { background: var(--bg-2); color: var(--ink); }
    .btn-danger { background: var(--red-bg); color: var(--red); border: 1px solid #e8baba; }
    .btn-danger:hover { background: #f5d5d5; }
    .btn-sm { height: 30px; padding: 0 0.75rem; font-size: 0.8rem; }
    .btn-map-active { background: #6B6865; color: #fff; }
    .btn-map-active:hover { background: #5C5956; color: #fff; }
    .btn-lg { height: 44px; padding: 0 1.5rem; font-size: 1rem; }
    .user-chip {
        position: relative; display: flex; align-items: center; gap: 0.35rem;
        cursor: pointer; padding: 0.25rem 0.6rem;
        border-radius: 6px; font-size: 0.8rem; font-weight: 600; color: var(--ink-2);
        border: 1px solid var(--border); background: var(--bg); user-select: none; white-space: nowrap;
    }
    .user-chip:hover { background: var(--bg-2); }
    .user-chip-chevron { transition: transform 0.15s; flex-shrink: 0; }
    .user-chip.open .user-chip-chevron { transform: rotate(180deg); }
    .user-dropdown {
        display: none; position: absolute; top: calc(100% + 6px); right: 0;
        background: #fff; border: 1px solid var(--border);
        border-radius: 6px; box-shadow: 0 4px 16px rgba(0,0,0,0.1);
        min-width: 130px; overflow: hidden; z-index: 200;
    }
    .user-chip.open .user-dropdown { display: block; }
    .user-dropdown a {
        display: block; padding: 0.6rem 1rem;
        font-size: 0.82rem; font-weight: 500; color: var(--ink-2); text-decoration: none;
    }
    .user-dropdown a:hover { background: var(--bg-2); color: var(--ink); }

    /* Hamburger menu (mobile nav, topbar-nav links are hidden below 768px) */
    .hamburger-menu { display: none; position: relative; }
    .hamburger-btn {
        display: flex; align-items: center; justify-content: center;
        width: 34px; height: 34px; border-radius: var(--r-sm);
        border: 1px solid var(--border); background: var(--bg);
        color: var(--ink-2); cursor: pointer; flex-shrink: 0;
    }
    .hamburger-btn:hover { background: var(--bg-2); }
    .hamburger-dropdown {
        display: none;
        position: absolute; top: calc(100% + 6px); right: 0;
        background: #fff; border: 1px solid var(--border);
        border-radius: var(--r-sm); box-shadow: 0 4px 16px rgba(0,0,0,0.1);
        min-width: 190px; overflow: hidden; z-index: 200;
    }
    .hamburger-menu.open .hamburger-dropdown { display: block; }
    .hamburger-dropdown a {
        display: block; padding: 0.65rem 1rem;
        font-size: 0.85rem; font-weight: 500; color: var(--ink-2);
        text-decoration: none;
    }
    .hamburger-dropdown a:hover { background: var(--bg-2); color: var(--ink); }
    .btn-full { width: 100%; }

    /* Forms */
    .form-group { margin-bottom: 1.25rem; }
    .form-label { display: block; font-size: 0.72rem; font-weight: 600; color: var(--ink-3); margin-bottom: 0.35rem; text-transform: uppercase; letter-spacing: 0.05em; }
    .form-input, .form-select, .form-textarea { display: block; width: 100%; padding: 0.625rem 0.875rem; background: var(--surface); border: 1px solid var(--border-2); border-radius: var(--r-md); font-family: var(--font-sans); font-size: 0.9rem; color: var(--ink); transition: border-color 0.15s, box-shadow 0.15s; outline: none; -webkit-appearance: none; }
    .form-input:focus, .form-select:focus, .form-textarea:focus { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(43,142,142,0.15); }
    .form-input::placeholder { color: var(--ink-4); }
    .form-hint { font-size: 0.78rem; color: var(--ink-3); margin-top: 0.4rem; line-height: 1.5; }
    .form-select { background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'%3E%3Cpath d='M1 1l5 5 5-5' stroke='%238C8A86' stroke-width='1.5' fill='none' stroke-linecap='round'/%3E%3C/svg%3E"); background-repeat: no-repeat; background-position: right 10px center; padding-right: 2rem; cursor: pointer; }

    /* Cards */
    .card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--r-lg); padding: 1.5rem; box-shadow: var(--shadow-sm); }

    /* Badges */
    .badge { display: inline-flex; align-items: center; padding: 2px 8px; border-radius: 100px; font-size: 0.7rem; font-weight: 600; letter-spacing: 0.04em; text-transform: uppercase; white-space: nowrap; }
    .badge-easy     { background: var(--green-bg); color: var(--green); }
    .badge-moderate { background: var(--orange-bg); color: var(--orange); }
    .badge-hard     { background: var(--red-bg); color: var(--red); }
    .badge-drive-up { background: var(--blue-bg); color: var(--blue); }
    .badge-nominated  { background: var(--blue-bg); color: var(--blue); }
    .badge-researched { background: var(--orange-bg); color: var(--orange); }
    .badge-ready      { background: var(--green-bg); color: var(--green); }
    .badge-activated  { background: var(--gray-bg); color: var(--gray-badge); }

    /* Messages */
    .msg { display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding: 0.75rem 1rem; border-radius: var(--r-md); font-size: 0.875rem; font-weight: 500; margin-bottom: 1rem; }
    .msg-success { background: var(--green-bg); color: var(--green); border: 1px solid #b8d9c9; }
    .msg-error   { background: var(--red-bg);   color: var(--red);   border: 1px solid #e8baba; }
    .msg-info    { background: var(--accent-bg); color: var(--accent); border: 1px solid var(--accent-border); }
    .msg-dismiss { background: none; border: none; cursor: pointer; color: inherit; opacity: 0.5; font-size: 1.1rem; padding: 0; line-height: 1; flex-shrink: 0; }
    .msg-dismiss:hover { opacity: 1; }

    /* Footer */
    .footer { text-align: center; padding: 2rem 1rem 1.5rem; color: var(--ink-4); font-size: 0.78rem; border-top: 1px solid var(--border); margin-top: 3rem; }
    .footer a { color: var(--ink-3); }
    .footer a:hover { color: var(--ink); }

    /* Modal */
    .modal-overlay { display: none; position: fixed; inset: 0; background: rgba(28,27,25,0.5); z-index: 200; align-items: center; justify-content: center; backdrop-filter: blur(2px); }
    .modal-overlay.open { display: flex; }
    .modal-box { background: var(--surface); border-radius: var(--r-xl); padding: 2rem; max-width: 520px; width: 92%; position: relative; box-shadow: var(--shadow-lg); max-height: 90vh; overflow-y: auto; }
    .modal-close { position: absolute; top: 1rem; right: 1rem; background: none; border: none; font-size: 1.25rem; cursor: pointer; color: var(--ink-3); line-height: 1; padding: 0.25rem; border-radius: var(--r-sm); transition: background 0.1s, color 0.1s; }
    .modal-close:hover { background: var(--bg-2); color: var(--ink); }

    /* Page header */
    .page-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 1rem; margin-bottom: 1.25rem; }
    .page-title { font-size: 1.4rem; font-weight: 600; letter-spacing: -0.02em; color: var(--ink); }
    .page-subtitle { font-size: 0.875rem; color: var(--ink-3); margin-top: 0.25rem; }

    /* Status pipeline */
    .status-pipeline { display: flex; margin-bottom: 1.25rem; }
    .pipeline-step { flex: 1; text-align: center; padding: 0.75rem 0.5rem; background: var(--surface); border: 1px solid var(--border); border-right: none; cursor: pointer; transition: background 0.1s; font: inherit; }
    .pipeline-step:first-child { border-radius: var(--r-md) 0 0 var(--r-md); }
    .pipeline-step:last-child  { border-radius: 0 var(--r-md) var(--r-md) 0; border-right: 1px solid var(--border); }
    .pipeline-step.done   { background: var(--green-bg); border-color: #b8d9c9; }
    .pipeline-step.active { background: var(--accent-bg); border-color: var(--accent-border); }
    .pipeline-step:hover:not(.active):not(.done) { background: var(--bg-2); }
    .pipeline-icon  { font-size: 0.8rem; margin-bottom: 2px; color: var(--ink-3); }
    .pipeline-label { font-size: 0.72rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.06em; color: var(--ink-3); }
    .pipeline-step.done   .pipeline-icon,  .pipeline-step.done   .pipeline-label  { color: var(--green); }
    .pipeline-step.active .pipeline-icon,  .pipeline-step.active .pipeline-label  { color: var(--accent); }

    /* Detail layout */
    .detail-layout { display: grid; grid-template-columns: 1fr 300px; gap: 1.5rem; align-items: start; }

    /* 4-stat grid */
    .stat-grid-4 { display: grid; grid-template-columns: repeat(4, 1fr); gap: 1px; background: var(--border); border: 1px solid var(--border); border-radius: var(--r-lg); overflow: hidden; margin-bottom: 1.25rem; }
    .stat-cell { background: var(--surface); padding: 0.6rem 0.9rem; }
    .stat-cell-label { font-size: 0.66rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.08em; color: var(--ink-3); margin-bottom: 2px; min-height: 14px; }
    .stat-cell-val   { font-size: 1.35rem; font-weight: 600; color: var(--ink); font-variant-numeric: tabular-nums; line-height: 1.15; letter-spacing: -0.01em; }
    .stat-cell-sub   { font-size: 0.72rem; color: var(--ink-3); margin-top: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .stat-cell-icon  { background: none; border: none; padding: 0; cursor: pointer; color: var(--ink-4); line-height: 1; flex-shrink: 0; opacity: 0.6; display: inline-flex; }
    .stat-cell-icon:hover { opacity: 1; color: var(--ink-2); }
    .travel-recalc-btn {
      margin-top: 0.3rem; background: var(--accent); color: #fff; border: none; border-radius: var(--r-sm);
      padding: 0.18rem 0.55rem; font-size: 0.68rem; font-weight: 600; cursor: pointer;
      font-family: var(--font-sans); white-space: nowrap;
    }
    .travel-recalc-btn:hover { background: var(--accent-2); }

    /* Time bar */
    .time-bar { height: 44px; border-radius: var(--r-md); overflow: hidden; display: flex; gap: 2px; margin-bottom: 6px; }
    .time-bar-seg { display: flex; flex-direction: column; align-items: center; justify-content: center; overflow: hidden; min-width: 0; padding: 0; }
    .time-bar-seg > span.no-fit { display: none; }
    .time-bar-label { color: rgba(255,255,255,0.95); font-size: 0.7rem; font-weight: 600; white-space: nowrap; line-height: 1.25; }
    .time-bar-time  { color: rgba(255,255,255,0.8);  font-size: 0.65rem; font-weight: 400; white-space: nowrap; line-height: 1.25; }

    /* Map */
    /* Tooltip wrapper for GPX-locked fields */
    .gpx-tip { position: relative; display: block; }
    .gpx-tip::before {
      content: attr(data-tip);
      position: absolute;
      bottom: calc(100% + 5px);
      left: 50%; transform: translateX(-50%);
      background: var(--ink); color: #fff;
      font-size: 0.7rem; font-weight: 500;
      padding: 3px 8px; border-radius: var(--r-sm);
      white-space: nowrap; pointer-events: none;
      opacity: 0; transition: opacity 0.15s; z-index: 20;
    }
    .gpx-tip:hover::before { opacity: 1; }

    .map-wrap { position: relative; z-index: 0; }

    /* GPX fetch loading overlay */
    .gpx-loading-overlay {
      position: absolute; inset: 0; z-index: 10;
      background: rgba(20,19,18,0.48);
      display: flex; flex-direction: column; align-items: center; justify-content: center;
      border-radius: inherit;
      transition: opacity 0.4s;
    }
    .gpx-loading-overlay.hidden { opacity: 0; pointer-events: none; }
    .gpx-loading-card {
      background: #fff;
      border-radius: var(--r-xl);
      padding: 1.5rem 2rem;
      display: flex; flex-direction: column; align-items: center;
      gap: 0.65rem;
      box-shadow: 0 8px 32px rgba(0,0,0,0.22);
    }
    /* Mountain trace loader */
    .gpx-loading-svg { width: 72px; height: 72px; overflow: visible; }
    .gpx-logo-path {
      stroke-dasharray: 116;
      stroke-dashoffset: 116;
      animation: gpx-path-draw 3s ease-in-out infinite;
    }
    @keyframes gpx-path-draw {
      0%   { stroke-dashoffset: 116; opacity: 0; }
      7%   { stroke-dashoffset: 116; opacity: 1; }
      62%  { stroke-dashoffset: 0;   opacity: 1; }
      80%  { stroke-dashoffset: 0;   opacity: 1; }
      94%  { stroke-dashoffset: 0;   opacity: 0; }
      100% { stroke-dashoffset: 116; opacity: 0; }
    }
    .gpx-logo-dot {
      fill: var(--red);
      transform-box: fill-box; transform-origin: center;
      animation: gpx-dot-pop 3s ease-in-out 1.2s infinite; opacity: 0;
    }
    @keyframes gpx-dot-pop {
      0%   { transform: scale(0);   opacity: 0; }
      15%  { transform: scale(1.4); opacity: 1; }
      30%  { transform: scale(1);   opacity: 1; }
      72%  { transform: scale(1);   opacity: 1; }
      90%  { transform: scale(0.4); opacity: 0; }
      100% { transform: scale(0);   opacity: 0; }
    }
    .gpx-logo-ring1 {
      stroke: var(--red);
      transform-box: fill-box; transform-origin: center;
      animation: gpx-ring-pulse 3s ease-out 1.2s infinite; opacity: 0;
    }
    .gpx-logo-ring2 {
      stroke: var(--red);
      transform-box: fill-box; transform-origin: center;
      animation: gpx-ring-pulse 3s ease-out 1.5s infinite; opacity: 0;
    }
    @keyframes gpx-ring-pulse {
      0%   { transform: scale(0.5); opacity: 0; }
      10%  { opacity: 0.5; }
      68%  { transform: scale(2.4); opacity: 0; }
      100% { transform: scale(2.4); opacity: 0; }
    }
    .gpx-loading-label {
      font-size: 0.85rem; font-weight: 500; color: var(--ink-2);
      text-align: center; line-height: 1.4;
    }
    .gpx-loading-sub {
      font-size: 0.75rem; color: var(--ink-3);
    }
    #summit-map { height: 380px; border-radius: var(--r-lg); border: 1px solid var(--border); overflow: hidden; margin-bottom: 0.75rem; }
    .track-key { display: flex; gap: 1.1rem; flex-wrap: wrap; margin: 0; font-size: 0.76rem; color: var(--ink-3); }
    .track-key > span { display: inline-flex; align-items: center; gap: 6px; }
    .track-key-swatch { display: inline-block; width: 16px; height: 4px; border-radius: 2px; }
    .map-buttons { display: flex; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 1.25rem; align-items: center; }
    .carrier-btn { height: 28px; padding: 0 0.625rem; font-size: 0.75rem; font-weight: 600; border-radius: var(--r-sm); border: 1.5px solid; cursor: pointer; transition: all 0.12s; font-family: var(--font-sans); }
    .map-divider { width: 1px; height: 20px; background: var(--border); flex-shrink: 0; }

    /* Map expand button, styled like a Leaflet control so it's visible on any map tile */
    .btn-map-expand {
      position: absolute; top: 10px; right: 10px; z-index: 400;
      background: #fff; border: 2px solid rgba(0,0,0,0.2);
      border-radius: 4px; width: 34px; height: 34px;
      display: flex; align-items: center; justify-content: center;
      cursor: pointer; padding: 0; color: #333;
      box-shadow: 0 1px 5px rgba(0,0,0,0.4);
      transition: background 0.15s;
    }
    .btn-map-expand:hover { background: #f4f4f4; }

    /* Map backdrop, below topbar (z-index 100) */
    .map-backdrop {
      display: none; position: fixed; inset: 0;
      background: rgba(0,0,0,0.62); z-index: 88;
    }
    .map-backdrop.active { display: block; }

    /* Expanded map overlay, below topbar, above everything else */
    .map-wrap.map-expanded {
      position: fixed;
      top: calc(56px + 0.75rem); left: 1rem; right: 1rem; bottom: 1rem;
      z-index: 90;
      border-radius: var(--r-lg);
      box-shadow: 0 24px 80px rgba(0,0,0,0.4);
      background: var(--surface);
      display: flex; flex-direction: column; overflow: hidden;
    }
    .map-wrap.map-expanded #summit-map {
      height: 0 !important; flex: 1; margin-bottom: 0;
      border-radius: var(--r-lg) var(--r-lg) 0 0; border: none;
    }
    .map-wrap.map-expanded .map-buttons {
      padding: 0.5rem 0.75rem; margin-bottom: 0; flex-shrink: 0;
      border-top: 1px solid var(--border);
    }


    /* Map right-click context menu */
    #map-ctx-menu {
      position: fixed; background: var(--surface);
      border: 1px solid var(--border); border-radius: var(--r-md);
      box-shadow: var(--shadow-md); z-index: 3000;
      overflow: hidden; display: none; min-width: 175px;
    }
    #map-ctx-menu button {
      display: block; width: 100%; padding: 0.55rem 1rem;
      text-align: left; background: none; border: none;
      font-size: 0.85rem; font-weight: 500; cursor: pointer;
      color: var(--ink); font-family: var(--font-sans);
      transition: background 0.1s;
    }
    #map-ctx-menu button:hover { background: var(--bg-2); }

    /* Elevation profile */
    .elev-wrap { background: var(--bg-2); border: 1px solid var(--border); border-radius: var(--r-md); overflow: hidden; margin-bottom: 0.75rem; }
    #elev-canvas { display: block; width: 100%; height: 120px; cursor: crosshair; }
    .elev-note { font-size: 0.75rem; color: var(--ink-3); padding: 0.35rem 0.75rem; }

    /* Section divider / head */
    .section-divider { border: none; border-top: 1px solid var(--border); margin: 1.25rem 0; }
    .section-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 1rem; }
    .section-head-title { font-size: 0.75rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.08em; color: var(--ink-3); }

    /* Field grid */
    .field-row-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; }
    .field-row-3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 1rem; }

    /* Difficulty selector */
    .diff-select option[value="easy"]     { color: var(--green); }
    .diff-select option[value="moderate"] { color: var(--orange); }
    .diff-select option[value="hard"]     { color: var(--red); }
    .diff-select option[value="drive-up"] { color: var(--blue); }

    /* GPX drop */
    .gpx-drop { border: 2px dashed var(--border-2); border-radius: var(--r-lg); padding: 1.5rem; text-align: center; background: var(--bg-2); cursor: pointer; transition: border-color 0.15s, background 0.15s; display: block; }
    .gpx-drop:hover, .gpx-drop.drag-over { border-color: var(--accent); background: var(--accent-bg); }

    /* Info rows */
    .info-row { display: flex; justify-content: space-between; align-items: baseline; padding: 0.5rem 0; border-bottom: 1px solid var(--border); }
    .info-row:last-child { border-bottom: none; padding-bottom: 0; }
    .info-label { font-size: 0.8rem; color: var(--ink-3); flex-shrink: 0; }
    .info-val   { font-size: 0.8rem; font-weight: 500; color: var(--ink); text-align: right; }
    .bonus-badge {
      position: relative;
      font-size: 0.65rem; font-weight: 700; color: var(--orange);
      margin-left: 3px; vertical-align: super; line-height: 1;
      font-variant-numeric: tabular-nums; cursor: help;
    }
    .bonus-badge::after {
      content: attr(data-tip);
      position: absolute; bottom: calc(100% + 6px); left: 50%; transform: translateX(-50%);
      background: var(--ink); color: #fff; font-size: 0.7rem; font-weight: 500; line-height: 1.4;
      padding: 5px 9px; border-radius: var(--r-sm); width: max-content; max-width: 200px; text-align: center;
      opacity: 0; visibility: hidden; transition: opacity 0.08s ease; pointer-events: none; z-index: 20;
      box-shadow: var(--shadow-md);
    }
    .bonus-badge::before {
      content: ""; position: absolute; bottom: calc(100% + 1px); left: 50%; transform: translateX(-50%);
      border: 4px solid transparent; border-top-color: var(--ink);
      opacity: 0; visibility: hidden; transition: opacity 0.08s ease; pointer-events: none; z-index: 20;
    }
    .bonus-badge:hover::after, .bonus-badge:hover::before { opacity: 1; visibility: visible; }
    /* Header: open below the line, from its left edge, so the topbar never covers it and it never leaves a phone screen */
    .page-subtitle { position: relative; }
    .page-subtitle .bonus-badge { position: static; }
    .page-subtitle .bonus-badge::after { top: calc(100% + 4px); bottom: auto; left: 0; transform: none; }
    .page-subtitle .bonus-badge::before { display: none; }
    .info-val .bonus-badge::after { left: auto; right: 0; transform: none; } /* right edge of the page: a centered tooltip made it scroll sideways */

    /* Trail search links */
    .trail-search-toggle { background: none; border: none; font-family: var(--font-sans); font-size: 0.75rem; font-weight: 500; color: var(--ink-3); cursor: pointer; padding: 0; display: inline-flex; align-items: center; gap: 0.25rem; }
    .trail-search-toggle:hover { color: var(--ink); }
    .trail-search-toggle .chevron { transition: transform 0.15s; display: inline-block; }
    .trail-search-toggle.open .chevron { transform: rotate(90deg); }
    .trail-search-links { display: none; flex-wrap: wrap; gap: 0.4rem; margin-top: 0.5rem; }
    .trail-search-links.open { display: flex; }
    .trail-search-btn { display: inline-flex; align-items: center; height: 26px; padding: 0 0.625rem; font-size: 0.75rem; font-weight: 500; border-radius: var(--r-sm); background: var(--bg-2); border: 1px solid var(--border-2); color: var(--ink-2); text-decoration: none; transition: all 0.12s; white-space: nowrap; }
    .trail-search-btn:hover { border-color: var(--accent-border); color: var(--ink); background: var(--accent-bg); text-decoration: none; }

    /* Mini table */
    .mini-table { width: 100%; border-collapse: collapse; font-size: 0.82rem; }
    .mini-table th { font-size: 0.68rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.06em; color: var(--ink-3); padding: 0.5rem 0.75rem; text-align: left; border-bottom: 1px solid var(--border); background: var(--bg-2); }
    .mini-table td { padding: 0.625rem 0.75rem; border-bottom: 1px solid var(--border); vertical-align: middle; }
    .mini-table tr:last-child td { border-bottom: none; }

    /* Section card */
    .section-card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--r-lg); padding: 1.5rem; box-shadow: var(--shadow-sm); margin-bottom: 1rem; }
    .section-title { font-size: 1rem; font-weight: 600; color: var(--ink); margin-bottom: 1rem; }

    /* Change log */
    .cl-table { width:100%; border-collapse:collapse; font-size:0.8rem; }
    .cl-table th { text-align:left; font-size:0.68rem; font-weight:600; text-transform:uppercase; letter-spacing:0.06em; color:var(--ink-3); padding:0.6rem 0.9rem; border-bottom:1px solid var(--border); background:var(--bg); }
    .cl-table td { padding:0.55rem 0.9rem; border-bottom:1px solid var(--border); vertical-align:top; color:var(--ink-2); }
    .cl-table tr:last-child td { border-bottom:none; }
    .cl-val { max-width:22rem; overflow-wrap:anywhere; white-space:pre-wrap; }
    .cl-empty { color:var(--ink-4); font-style:italic; }
    /* Advisory Notices (top-of-page banners) */
<?= advisory_banner_css() ?>

    /* Advisory Notice entry form and list (Remove buttons live here, not on the banners) */
    .adv-list { display:flex; flex-direction:column; gap:0.5rem; margin-top:0.75rem; }
    .adv-item { display:flex; align-items:flex-start; gap:0.75rem; padding:0.6rem 0.75rem; background:var(--surface);
                border:1px solid var(--border); border-left-width:4px; border-radius:var(--r-md); }
    .adv-item.l-danger { border-left-color:var(--red); } .adv-item.l-caution { border-left-color:var(--orange); } .adv-item.l-tip { border-left-color:var(--blue); }
    .adv-item-body { flex:1; min-width:0; font-size:0.85rem; color:var(--ink); overflow-wrap:anywhere; }
    .adv-item-lvl { font-size:0.68rem; font-weight:700; text-transform:uppercase; letter-spacing:0.07em; margin-right:0.35rem; }
    .adv-item.l-danger .adv-item-lvl { color:var(--red); } .adv-item.l-caution .adv-item-lvl { color:oklch(45% 0.12 58); } .adv-item.l-tip .adv-item-lvl { color:var(--blue); }
    .adv-item-actions { display:flex; gap:0.35rem; flex-shrink:0; }
    .adv-edit { padding:0.25rem 0.75rem 0.75rem; background:var(--surface); border:1px solid var(--border); border-left-width:4px; border-radius:var(--r-md); }
    .adv-edit.l-danger { border-left-color:var(--red); } .adv-edit.l-caution { border-left-color:var(--orange); } .adv-edit.l-tip { border-left-color:var(--blue); }
    .adv-item-meta { font-size:0.74rem; color:var(--ink-3); margin-top:2px; }
    .adv-map-pin { background:none; border:none; filter:drop-shadow(0 2px 3px rgba(0,0,0,0.35)); }
    .adv-pin-ctl { display:inline-flex; align-items:center; gap:0.35rem; background:#fff; border:2px solid rgba(0,0,0,0.2); border-radius:var(--r-sm);
                   padding:0.3rem 0.6rem; font-family:var(--font-sans); font-size:0.78rem; font-weight:600; color:var(--ink); cursor:pointer; }
    .adv-pin-ctl:hover { background:var(--bg-2); }
    .adv-count { font-size:0.74rem; color:var(--ink-3); text-align:right; margin-top:0.25rem; font-variant-numeric:tabular-nums; }
    .adv-count.low { color:oklch(45% 0.12 58); font-weight:600; }
    .adv-count.none { color:var(--red); font-weight:600; }
    .adv-form-card { border:1px solid var(--border); border-radius:var(--r-lg); background:var(--bg); padding:1rem 1.1rem; margin:0 0 1.25rem; }
    .adv-levels { display:flex; gap:0.5rem; flex-wrap:wrap; margin:0.6rem 0 0.75rem; }
    .adv-level { position:relative; cursor:pointer; }
    .adv-level input { position:absolute; opacity:0; pointer-events:none; }
    .adv-level span { display:inline-flex; flex-direction:column; padding:0.5rem 0.8rem; border-radius:var(--r-md); border:2px solid var(--border-2);
                      background:var(--surface); font-size:0.85rem; font-weight:600; color:var(--ink-2); transition:all 0.12s; }
    .adv-level span small { font-size:0.7rem; font-weight:400; color:var(--ink-3); }
    .adv-level input:focus-visible + span { outline:2px solid var(--accent); outline-offset:2px; }
    .adv-level.l-danger  input:checked + span { border-color:var(--red);  background:var(--red-bg);  color:var(--red); }
    .adv-level.l-caution input:checked + span { border-color:var(--orange); background:var(--orange-bg); color:oklch(45% 0.12 58); }
    .adv-level.l-tip     input:checked + span { border-color:var(--blue); background:var(--blue-bg); color:var(--blue); }
    /* Community Notes */
    .cn-summary { display:flex; align-items:center; justify-content:space-between; gap:1rem; cursor:pointer; list-style:none; }
    .cn-summary::-webkit-details-marker { display:none; }
    .cn-chevron { color:var(--ink-3); transition:transform 0.15s; flex-shrink:0; }
    .cn-box[open] .cn-chevron { transform:rotate(180deg); }
    .cn-heading { font-size:0.72rem; font-weight:600; text-transform:uppercase; letter-spacing:0.08em; color:var(--ink-3); margin-bottom:0.625rem; }
    .cn-section-head { display:flex; align-items:center; gap:0.5rem 0.875rem; margin-bottom:0.75rem; flex-wrap:wrap; }
    .cn-sub { font-size:0.78rem; color:var(--ink-3); line-height:1.4; max-width:44rem; }
    .cn-private { margin-top:1.5rem; padding:1rem 1.125rem; background:var(--bg); border:1px solid var(--border); border-radius:var(--r-md); }
    .cn-res { padding:0.65rem 0; border-bottom:1px solid var(--border); }
    .cn-res:last-of-type { border-bottom:none; }
    .cn-res summary { cursor:pointer; list-style:none; display:flex; align-items:baseline; gap:0.5rem; }
    .cn-res summary::-webkit-details-marker { display:none; }
    .cn-res .cn-twisty { color:var(--ink-3); font-size:0.7rem; transition:transform 0.15s; display:inline-block; width:0.8rem; flex-shrink:0; }
    .cn-res[open] .cn-twisty { transform:rotate(90deg); }
    .cn-res-title { font-size:0.9rem; font-weight:600; color:var(--accent-2); text-decoration:none; }
    a.cn-res-title:hover, .cn-res summary:hover .cn-res-title { text-decoration:underline; }
    .cn-res-meta { font-size:0.72rem; color:var(--ink-3); min-width:11rem; flex-shrink:0; white-space:nowrap; }
    @media (max-width:600px) { .cn-res-meta { min-width:0; } .cn-res summary, .cn-res-line { flex-wrap:wrap; } }
    .cn-res-line { display:flex; align-items:baseline; gap:0.5rem; }
    .cn-res-line .cn-twisty { visibility:hidden; }
    .cn-res-body { font-size:0.85rem; color:var(--ink); line-height:1.55; margin:0.5rem 0 0 1.3rem; }
    @media (min-width:601px) { .cn-res-body { margin-left:12.8rem; } }
    .cn-res-body p { margin-bottom:0.5rem; }
    .cn-res-body a { color:var(--accent-2); }
    /* Notes */
    .note-item { padding: 0.625rem 0; border-bottom: 1px solid var(--border); }
    .note-item:last-child { border-bottom: none; }
    .note-text { font-size: 0.875rem; color: var(--ink); line-height: 1.5; }
    .note-meta { font-size: 0.72rem; color: var(--ink-3); margin-top: 3px; }

    /* Geocoder box */
    .geocoder-box { background: var(--accent-bg); border: 1px solid var(--accent-border); border-radius: var(--r-md); padding: 1rem; margin-bottom: 1rem; }

    /* Coords-copy toast */
    #coords-toast {
      position: fixed; bottom: 1.5rem; left: 50%; transform: translateX(-50%) translateY(8px);
      background: var(--ink); color: #fff; font-size: 0.82rem; font-weight: 500;
      padding: 0.5rem 1rem; border-radius: var(--r-md); pointer-events: none;
      opacity: 0; transition: opacity 0.18s, transform 0.18s; z-index: 9999;
      white-space: nowrap;
    }
    #coords-toast.show { opacity: 1; transform: translateX(-50%) translateY(0); }

    /* Summit reference designator (click-to-copy) */
    .sota-ref-designator {
      position: relative;
      font-family: var(--font-mono); font-size: 0.78rem; color: var(--ink-3);
      padding: 2px 5px; margin: -2px -5px; border-radius: var(--r-sm);
      cursor: pointer; transition: background 0.15s, color 0.15s;
    }
    .sota-ref-designator:hover { background: var(--bg-2); color: var(--ink); }
    .sota-ref-designator .copied-tip {
      position: absolute; bottom: calc(100% + 6px); left: 50%;
      transform: translateX(-50%) translateY(4px);
      background: var(--ink); color: #fff; font-family: var(--font-sans);
      font-size: 0.7rem; font-weight: 600; letter-spacing: 0;
      padding: 0.25rem 0.55rem; border-radius: var(--r-sm); white-space: nowrap;
      opacity: 0; pointer-events: none; transition: opacity 0.15s, transform 0.15s;
    }
    .sota-ref-designator .copied-tip.show { opacity: 1; transform: translateX(-50%) translateY(0); }
    /* Share button: same little "copied" pop-up as the designator, button itself never changes */
    .share-tip-host { position: relative; }
    /* Download PDF: two choices, with or without turn by turn directions */
    .pdf-menu { position: relative; }
    .pdf-menu-list { display: none; position: absolute; top: calc(100% + 6px); right: 0; background: var(--surface); border: 1px solid var(--border); border-radius: var(--r-md); box-shadow: var(--shadow-md); min-width: 250px; overflow: hidden; z-index: 300; }
    .pdf-menu.open .pdf-menu-list { display: block; }
    .pdf-menu-list button { display: block; width: 100%; padding: 0.6rem 1rem; text-align: left; background: none; border: 0; cursor: pointer; font-family: var(--font-sans); font-size: 0.85rem; font-weight: 500; color: var(--ink); }
    .pdf-menu-list button + button { border-top: 1px solid var(--border); }
    .pdf-menu-list button span { display: block; font-size: 0.75rem; font-weight: 400; color: var(--ink-3); margin-top: 1px; }
    .pdf-menu-list button:hover, .pdf-menu-list button:focus-visible { background: var(--bg-2); outline: none; }
    .share-tip-host .copied-tip {
      position: absolute; bottom: calc(100% + 6px); left: 50%;
      transform: translateX(-50%) translateY(4px);
      background: var(--ink); color: #fff; font-family: var(--font-sans);
      font-size: 0.7rem; font-weight: 600; letter-spacing: 0;
      padding: 0.25rem 0.55rem; border-radius: var(--r-sm); white-space: nowrap;
      opacity: 0; pointer-events: none; transition: opacity 0.15s, transform 0.15s;
    }
    .share-tip-host .copied-tip.show { opacity: 1; transform: translateX(-50%) translateY(0); }

    /* GPS prefs block */
    .gps-prefs { background: var(--bg-2); border: 1px solid var(--border); border-radius: var(--r-md); padding: 0.875rem 1rem; margin-top: 0.75rem; }

    /* Summary expand */
    details summary { list-style: none; }
    details summary::-webkit-details-marker { display: none; }

    /* Mobile */
    @media (max-width: 768px) {
      #summit-map { height: 320px; }
      .page { padding: 1rem; }
      .topbar { padding: 0 1rem; }
      .topbar-nav { display: none; }
      .hamburger-menu { display: block; }
      .dashboard-back-btn { display: none; }
      .detail-layout { grid-template-columns: 1fr; }
      .stat-grid-4 { grid-template-columns: 1fr 1fr; }
      .field-row-2 { grid-template-columns: 1fr; }
      .field-row-3 { grid-template-columns: 1fr; }
      .page-header { flex-direction: column; gap: 0.75rem; }
      /* Timeline labels wrap instead of being cut off ("Hike Down") */
      .time-bar { height: auto; min-height: 44px; }
      .time-bar-seg { padding: 4px 0; text-align: center; }
      .time-bar-label { white-space: normal; }
      .form-input, .form-select, select, textarea { font-size: 16px; }
    }
  </style>
</head>
<body>

<nav class="topbar">
  <a href="index.php" class="topbar-logo">
    <div class="logo-mark">
      <img src="sota-planner-logo.svg?v=20261208" width="32" height="32" alt="">
    </div>
    <span>SOTAplanner</span>
  </a>
  <div class="topbar-divider"></div>
  <div class="topbar-nav">
    <a href="index.php">Dashboard</a>
    <a href="planning_groups.php">Manage Dashboards</a>
    <a href="about.php">About</a>
  </div>
  <div class="topbar-right">
    <div class="hamburger-menu" id="hamburgerMenu">
      <button type="button" class="hamburger-btn" aria-label="Menu">
        <svg width="17" height="17" viewBox="0 0 17 17" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><line x1="2" y1="4.5" x2="15" y2="4.5"/><line x1="2" y1="8.5" x2="15" y2="8.5"/><line x1="2" y1="12.5" x2="15" y2="12.5"/></svg>
      </button>
      <div class="hamburger-dropdown">
        <a href="index.php">Dashboard</a>
        <a href="planning_groups.php">Manage Dashboards</a>
        <a href="about.php">About</a>
      </div>
    </div>
    <a href="index.php" class="btn btn-ghost btn-sm dashboard-back-btn">← Dashboard</a>
    <div class="user-chip" id="userChip">
        <?= userChipName(getCurrentCallsign()) ?>
        <svg class="user-chip-chevron" width="10" height="10" viewBox="0 0 10 10" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"><polyline points="2,3.5 5,6.5 8,3.5"/></svg>
        <div class="user-dropdown">
            <?php if (getCurrentCallsign() === 'KI6CR' || !empty($_SESSION['_admin_mode_real_callsign'])): ?>
                <a href="admin_mode.php">Admin Mode</a>
            <?php endif; ?>
            <?= betaMenuLink() ?>
            <?= dr_menu_link() ?>
            <a href="user_settings.php">Settings</a>
            <a href="logout.php">Sign Out</a>
        </div>
    </div>
  </div>
</nav>
<?= betaFeedbackBanner() ?>

<div class="page">

  <!-- ADVISORY NOTICES (read only; Remove is in the Advisory Notices section below) -->
  <?php $adv_pins = []; // coordinates found in the notices, numbered Pin 1, Pin 2... and drawn on the map ?>
  <?= advisory_render_banners($advisories, $db, $_SESSION['sota_callsign'] ?? null, $adv_pins) ?>

  <!-- PAGE HEADER -->
  <div class="page-header">
    <div>
      <div style="display:flex; align-items:center; gap:8px; margin-bottom:6px; flex-wrap:wrap;">
        <?php if ($summit['difficulty']): ?>
          <span class="badge badge-<?= htmlspecialchars($summit['difficulty']) ?>"><?= ucfirst($summit['difficulty']) ?></span>
        <?php endif; ?>
        <span class="badge badge-<?= htmlspecialchars($summit['status']) ?>"><?= statusLabel($summit['status']) ?></span>
        <?php if ($summit['sota_ref']): ?>
          <span class="sota-ref-designator" title="Click to copy" onclick="copySotaRef(this, '<?= htmlspecialchars($summit['sota_ref'], ENT_QUOTES) ?>')">
            <?= htmlspecialchars($summit['sota_ref']) ?>
            <span class="copied-tip">Copied!</span>
          </span>
        <?php endif; ?>
      </div>
      <div class="page-title"><?= htmlspecialchars($summit['name']) ?></div>
      <div class="page-subtitle">
        <?= htmlspecialchars($summit['region']) ?>
        <?php if ($summit['points']): ?> &middot; <?= $summit['points'] ?> pts<?php if (!empty($summit['bonus_points']) && isWinterBonusSeasonActive($summit['latitude'])): ?><span class="bonus-badge" data-tip="<?= htmlspecialchars(winterBonusSeasonText($summit['bonus_points'], $summit['latitude'])) ?>">+<?= $summit['bonus_points'] ?></span><?php endif; ?><?php endif; ?>
        <?php
          $total_acts = isset($all_sota_activations) && is_array($all_sota_activations) ? count($all_sota_activations) : ($summit['activation_count'] ?? null);
          if ($total_acts !== null): ?> &middot; <span title="Total times SOTA records this summit as activated, by anyone"><?= (int)$total_acts ?> <?= (int)$total_acts === 1 ? 'activation' : 'activations' ?></span><?php endif; ?>
        <?php if ($selected_address): ?> &middot; From: <?= htmlspecialchars($selected_address['label'] ?: $selected_address['address']) ?><?php endif; ?>
      </div>
    </div>
    <div style="display:flex; gap:0.5rem; flex-wrap:wrap; align-items:flex-start;">
      <?php if ($summit['sota_ref']): ?>
        <a href="https://sotl.as/summits/<?= str_replace('%2F', '/', urlencode($summit['sota_ref'])) ?>" target="_blank" class="btn btn-ghost btn-sm">SOTLAS ↗</a>
      <?php endif; ?>
      <?php if (!empty($summit['trail_link'])): ?>
        <a href="<?= safeHref($summit['trail_link']) ?>" target="_blank" class="btn btn-ghost btn-sm">Trail ↗</a>
      <?php endif; ?>
      <?php if ($selected_address && $directions_lat && $directions_lng): ?>
        <a href="https://www.google.com/maps/dir/?api=1&origin=<?= urlencode(addressOrigin($db, $selected_address)) ?>&destination=<?= $directions_lat ?>,<?= $directions_lng ?>" target="_blank" class="btn btn-ghost btn-sm">Directions ↗</a>
      <?php endif; ?>
      <div class="pdf-menu" id="pdfMenu">
        <button type="button" id="download-pdf-link" class="btn btn-ghost btn-sm" aria-expanded="false" aria-controls="pdfMenuList" onclick="togglePdfMenu()" title="Download a printable PDF with maps, directions and a page for this summit">Download PDF <svg width="10" height="6" viewBox="0 0 10 6" fill="none" aria-hidden="true"><path d="M1 1l4 4 4-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg></button>
        <div class="pdf-menu-list" id="pdfMenuList">
          <button type="button" onclick="downloadSummitPdf(true)">With driving directions<span>Turn by turn directions</span></button>
          <button type="button" onclick="downloadSummitPdf(false)">Without driving directions<span>Summit details only</span></button>
        </div>
      </div>
      <?php if (!empty($planned_activations_list)): ?>
        <?php
          $pa0 = $planned_activations_list[0];
          $invite_url0 = invite_url($db, $pa0['id']);
        ?>
        <a href="<?= htmlspecialchars($invite_url0) ?>" target="_blank" class="btn btn-secondary btn-sm">Activation Invite</a>
      <?php else: ?>
        <a href="<?= htmlspecialchars(summitUrl($summit_ref, $summit['planning_group_id'])) ?>#planned-activations" class="btn btn-secondary btn-sm" onclick="openCreateInvite(); return false;">Create Invite</a>
      <?php endif; ?>
      <?php if (!empty($summit['sota_ref'])): ?>
        <button type="button" class="btn btn-secondary btn-sm share-tip-host" id="shareSummitBtn" data-url="<?= htmlspecialchars(shareUrl(shareMakeSlug($summit['sota_ref'], $summit['name']))) ?>" onclick="shareSummit(this)" title="Copy the public page link for this summit, anyone can open it without logging in"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12v7a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-7"/><polyline points="16 6 12 2 8 6"/><line x1="12" y1="2" x2="12" y2="15"/></svg><span id="shareLbl">Share</span><span class="copied-tip">Link copied!</span></button>
      <?php endif; ?>
      <button class="btn btn-primary btn-sm" type="submit" form="main-edit-form" name="update_summit">Save Changes</button>
    </div>
  </div>

  <!-- MESSAGES -->
  <?php if ($message): ?>
    <div class="msg msg-success" id="flash-msg">
      <span><?= htmlspecialchars($message) ?></span>
      <button class="msg-dismiss" onclick="this.parentElement.style.display='none'" type="button">×</button>
    </div>
  <?php endif; ?>
  <?php if ($error): ?>
    <div class="msg msg-error">
      <span><?= htmlspecialchars($error) ?></span>
      <button class="msg-dismiss" onclick="this.parentElement.style.display='none'" type="button">×</button>
    </div>
  <?php endif; ?>
  <?php if (isset($_GET['shared_data'])): ?>
    <div class="msg msg-info">
      <span>Summit data copied from another dashboard, customize it below for your dashboard.</span>
      <button class="msg-dismiss" onclick="this.parentElement.style.display='none'" type="button">×</button>
    </div>
  <?php endif; ?>


  <!-- STATUS PIPELINE -->
  <?php
    $pipe_steps  = ['nominated','researched','ready','activated'];
    $pipe_labels = ['nominated' => 'Needs Research', 'ready' => 'Ready to Activate'];
    $pipe_idx    = array_search($summit['status'], $pipe_steps);
    if ($pipe_idx === false) $pipe_idx = 0;
  ?>
  <div class="status-pipeline">
    <?php foreach ($pipe_steps as $i => $step):
      $cls = $i < $pipe_idx ? 'done' : ($i === $pipe_idx ? 'active' : '');
      $icon = $i < $pipe_idx ? '✓' : ($i === $pipe_idx ? '●' : '○');
      $label = $pipe_labels[$step] ?? ucfirst($step);
    ?>
      <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" style="flex:1; display:flex; margin:0;">
        <input type="hidden" name="update_summit" value="1">
        <input type="hidden" name="status" value="<?= $step ?>">
        <input type="hidden" name="difficulty" value="<?= htmlspecialchars($summit['difficulty'] ?? '') ?>">
        <input type="hidden" name="hike_distance_mi" value="<?= htmlspecialchars($summit['hike_distance_mi'] ?? '') ?>">
        <input type="hidden" name="hike_elevation_gain_ft" value="<?= htmlspecialchars($summit['hike_elevation_gain_ft'] ?? '') ?>">
        <input type="hidden" name="trail_link" value="<?= htmlspecialchars($summit['trail_link'] ?? '') ?>">
        <input type="hidden" name="trailhead_lat" value="<?= htmlspecialchars($summit['trailhead_lat'] ?? '') ?>">
        <input type="hidden" name="trailhead_lng" value="<?= htmlspecialchars($summit['trailhead_lng'] ?? '') ?>">
        <input type="hidden" name="cell_service" value="<?= htmlspecialchars($summit['cell_service'] ?? '') ?>">
        <button type="submit" class="pipeline-step <?= $cls ?>" style="flex:1;" title="Set status to <?= $label ?>">
          <div class="pipeline-icon"><?= $icon ?></div>
          <div class="pipeline-label"><?= $label ?></div>
        </button>
      </form>
    <?php endforeach; ?>
  </div>

  <!-- MAIN EDIT FORM -->
  <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" id="main-edit-form">
  <input type="hidden" name="update_summit" value="1">
  <input type="hidden" name="status" value="<?= htmlspecialchars($summit['status'] ?? '') ?>">

  <div class="detail-layout">
    <!-- ═══ LEFT COLUMN ═══ -->
    <div>

      <!-- 4-stat grid -->
      <?php
        $total_min = ($summit['drive_time_min'] ?? 0) + ($hike_time_total ?? 0) + $tl_activation;
        $drive_rt  = (int)($summit['drive_time_min'] ?? 0);
        $hike_rt   = (int)($hike_time_total ?? 0);
        $act_time  = $tl_activation;
        // Stored travel time is stale if the starting point or address moved since it was calculated
        $travel_stale = false;
        if ($drive_rt && $selected_address) {
            try {
                $c = $db->prepare("SELECT origin_lat, origin_lng, dest_lat, dest_lng FROM summit_drive_times WHERE summit_id = ? AND address_id = ?");
                $c->execute([$summit_id, $selected_address['id']]);
                $c = $c->fetch();
                if ($c) {
                    [$cur_dlat, $cur_dlng] = driveDest($summit);
                    $geo = addressGeo($db, $selected_address);
                    $travel_stale = abs($cur_dlat - $c['dest_lat']) > 0.0001 || abs($cur_dlng - $c['dest_lng']) > 0.0001
                        || ($geo && $c['origin_lat'] !== null && (abs($geo['lat'] - $c['origin_lat']) > 0.0001 || abs($geo['lng'] - $c['origin_lng']) > 0.0001));
                }
            } catch (PDOException $e) {}
        }
      ?>
      <div class="stat-grid-4">
        <div class="stat-cell">
          <div class="stat-cell-label" style="display:flex;align-items:center;gap:0.3rem;">
            Travel (RT)
            <?php if ($drive_rt && $selected_address): ?>
            <button type="submit" name="calculate_drive_time" class="stat-cell-icon" id="travel-recalc-icon"
                    title="Recalculate travel time" aria-label="Recalculate travel time"<?= $travel_stale ? ' style="display:none;"' : '' ?>>
              <svg width="11" height="11" viewBox="0 0 12 12" fill="none" aria-hidden="true"><path d="M10.2 5.2A4.3 4.3 0 1 0 9.4 8.4" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/><path d="M10.6 2.2v3.1H7.5" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button>
            <?php endif; ?>
          </div>
          <?php if ($drive_rt): ?>
            <div class="stat-cell-val"><?= floor($drive_rt/60) ?>h <?= $drive_rt%60 ?>m</div>
            <div class="stat-cell-sub"><?= $selected_address ? htmlspecialchars($selected_address['label'] ?: 'from base') : 'round-trip' ?></div>
            <?php if ($selected_address): ?>
            <!-- Shown when the start or starting point changed since this was calculated (also switched on by JS right after the starting point is moved on the map) -->
            <button type="submit" name="calculate_drive_time" id="travel-recalc-btn" class="travel-recalc-btn"
                    title="The starting point changed since this was calculated"<?= $travel_stale ? '' : ' style="display:none;"' ?>>Recalculate</button>
            <?php endif; ?>
          <?php elseif ($selected_address): ?>
            <div class="stat-cell-val" style="color:var(--ink-3); font-size:0.875rem;">—</div>
            <button type="submit" name="calculate_drive_time"
                    style="margin-top:0.35rem; background:var(--accent); color:#fff; border:none; border-radius:var(--r-sm); padding:0.2rem 0.55rem; font-size:0.68rem; font-weight:600; cursor:pointer; font-family:var(--font-sans); white-space:nowrap;">
                Calculate
            </button>
          <?php else: ?>
            <div class="stat-cell-val" style="color:var(--ink-3); font-size:0.875rem;">—</div>
            <div class="stat-cell-sub"><a href="planning_groups.php" style="color:var(--ink-4);">Add address</a></div>
          <?php endif; ?>
        </div>
        <div class="stat-cell">
          <div class="stat-cell-label">Hike (RT)</div>
          <?php if ($hike_rt): ?>
            <div class="stat-cell-val"><?= floor($hike_rt/60) ?>h <?= $hike_rt%60 ?>m</div>
            <div class="stat-cell-sub"><?= $hike_time_source ?></div>
          <?php else: ?>
            <div class="stat-cell-val" style="color:var(--ink-3); font-size:0.875rem;">—</div>
            <div class="stat-cell-sub">No data yet</div>
          <?php endif; ?>
        </div>
        <div class="stat-cell" id="act-time-cell" title="Double-click to edit" ondblclick="startActTimeEdit()" style="cursor:default;">
          <div class="stat-cell-label" style="display:flex;align-items:center;gap:0.3rem;">
            Summit Time
            <button type="button" onclick="startActTimeEdit()" title="Edit" style="background:none;border:none;padding:0;cursor:pointer;color:var(--ink-4);line-height:1;flex-shrink:0;opacity:0.5;" onmouseover="this.style.opacity='1'" onmouseout="this.style.opacity='0.5'">
              <svg width="11" height="11" viewBox="0 0 12 12" fill="none"><path d="M8.5 1.5a1.207 1.207 0 0 1 1.707 1.707L3.5 9.914 1 10.5l.586-2.5L8.5 1.5z" stroke="currentColor" stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button>
          </div>
          <div class="stat-cell-val" id="act-time-display"><?= $act_time ?>m</div>
          <div class="stat-cell-sub" id="act-time-sub">planned</div>
          <div id="act-time-edit" style="display:none;margin-top:0.25rem;">
            <input type="number" aria-label="Activation time in minutes" id="act-time-input" min="15" max="300" step="15" value="<?= $act_time ?>"
                   style="width:70px;padding:0.2rem 0.35rem;border:1px solid var(--accent);border-radius:var(--r-sm);font-size:0.875rem;font-family:var(--font-sans);"
                   onkeydown="if(event.key==='Enter'){event.preventDefault();saveActTime();}if(event.key==='Escape')cancelActTimeEdit();">
            <button type="button" onclick="saveActTime()" style="margin-left:0.25rem;background:var(--ink);color:#fff;border:none;border-radius:var(--r-sm);padding:0.2rem 0.5rem;font-size:0.75rem;cursor:pointer;">OK</button>
          </div>
        </div>
        <div class="stat-cell" style="background:#6B6865;">
          <div class="stat-cell-label" style="color:rgba(255,255,255,0.45);">Total (RT)</div>
          <?php if ($total_min): ?>
            <div class="stat-cell-val" style="color:#fff;"><?= floor($total_min/60) ?>h <?= $total_min%60 ?>m</div>
            <div class="stat-cell-sub" style="color:rgba(255,255,255,0.4);">doorstep to doorstep</div>
          <?php else: ?>
            <div class="stat-cell-val" style="color:rgba(255,255,255,0.35); font-size:0.875rem;">—</div>
            <div class="stat-cell-sub" style="color:rgba(255,255,255,0.3);">add distances first</div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Time breakdown bar -->
      <?php if ($tl_show): ?>
      <div style="margin-bottom:1.25rem;">
        <div class="time-bar">
          <?php if ($tl_drive_pct > 0): ?>
            <div class="time-bar-seg" style="flex:<?= $tl_drive_one ?>; background:#7A6858;" title="Travel: <?= formatTime($tl_drive_one) ?>">
              <span class="time-bar-label">Travel</span>
              <span class="time-bar-time"><?= formatTime($tl_drive_one) ?></span>
            </div>
          <?php endif; ?>
          <?php if ($tl_hike_up_pct > 0): ?>
            <div class="time-bar-seg" style="flex:<?= $tl_hike_up ?>; background:#6E8155;" title="Hike Up: <?= formatTime($tl_hike_up) ?>">
              <span class="time-bar-label">Hike Up</span>
              <span class="time-bar-time"><?= formatTime($tl_hike_up) ?></span>
            </div>
          <?php endif; ?>
          <div class="time-bar-seg" style="flex:<?= $tl_activation ?>; background:#C07840;" title="Radio: <?= formatTime($tl_activation) ?>">
            <span class="time-bar-label">Radio</span>
            <span class="time-bar-time"><?= formatTime($tl_activation) ?></span>
          </div>
          <?php if ($tl_hike_down_pct > 0): ?>
            <div class="time-bar-seg" style="flex:<?= $tl_hike_down ?>; background:#6E8155;" title="Hike Down: <?= formatTime($tl_hike_down) ?>">
              <span class="time-bar-label">Hike Down</span>
              <span class="time-bar-time"><?= formatTime($tl_hike_down) ?></span>
            </div>
          <?php endif; ?>
          <?php if ($tl_drive_pct > 0): ?>
            <div class="time-bar-seg" style="flex:<?= $tl_drive_one ?>; background:#7A6858;" title="Return: <?= formatTime($tl_drive_one) ?>">
              <span class="time-bar-label">Return</span>
              <span class="time-bar-time"><?= formatTime($tl_drive_one) ?></span>
            </div>
          <?php endif; ?>
        </div>
        <div style="font-size:0.75rem; color:var(--ink-3); margin-bottom:1.25rem;">
          Total: <strong style="color:var(--ink);"><?= formatTime($tl_total) ?></strong>
        </div>
      </div>
      <?php endif; ?>

      <?php dr_render_panel($db, $summit, $gpx_data, $current_group, $user_units); // Discovered routes (discovered_routes_lib.php) ?>

      <!-- Map -->
      <?php
        // US summits get the cell coverage buttons and the RFI layer
        $assoc_code = explode('/', $summit['sota_ref'] ?? '')[0];
        $is_usa_summit = (bool)preg_match('/^(W[0-9]|K[HL])/i', $assoc_code);
      ?>
      <div class="map-wrap" id="map-wrap">
        <div class="gpx-loading-overlay" id="gpx-loading-overlay">
          <div class="gpx-loading-card">
            <svg class="gpx-loading-svg" viewBox="0 0 110 110" xmlns="http://www.w3.org/2000/svg">
              <circle cx="55" cy="55" r="50" fill="none" stroke="#1c1b19" stroke-width="1.5" opacity="0.2"/>
              <path class="gpx-logo-path" d="M26,79.5l17-30,7,8,12-20,22,42"
                    fill="none" stroke="#1c1b19" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
              <circle class="gpx-logo-ring2" cx="62" cy="35.5" r="15" fill="none" stroke-width="0.8"/>
              <circle class="gpx-logo-ring1" cx="62" cy="35.5" r="9"  fill="none" stroke-width="1.2"/>
              <circle class="gpx-logo-dot"   cx="62" cy="35.5" r="3.5"/>
            </svg>
            <div class="gpx-loading-label"><?= ($fetch_gpx_async && empty($gpx_data)) ? 'Searching SOTA Mapping Project for a community route…' : '' ?></div>
            <?php if ($fetch_gpx_async && empty($gpx_data)): ?>
            <div class="gpx-loading-sub">This only happens once</div>
            <?php endif; ?>
          </div>
        </div>
        <div id="summit-map"></div>
        <div class="map-buttons">
          <button type="button" id="btn-base-street"    class="btn btn-sm btn-map-active"  onclick="switchBase('street')">Street</button>
          <button type="button" id="btn-base-topo"      class="btn btn-sm btn-secondary"  onclick="switchBase('topo')">Topo</button>
          <button type="button" id="btn-base-satellite" class="btn btn-sm btn-secondary"  onclick="switchBase('satellite')">Satellite</button>
          <?php if ($is_usa_summit): ?>
          <span class="map-divider"></span>
          <button type="button" id="btn-tmobile" class="carrier-btn" style="border-color:#E91E8C; color:#E91E8C; background:#fff;" onclick="toggleCarrier('tmobile')">T-Mo</button>
          <button type="button" id="btn-verizon" class="carrier-btn" style="border-color:#CD040B; color:#CD040B; background:#fff;" onclick="toggleCarrier('verizon')">VZW</button>
          <button type="button" id="btn-att"     class="carrier-btn" style="border-color:#00A8E0; color:#00A8E0; background:#fff;" onclick="toggleCarrier('att')">AT&amp;T</button>
          <span class="map-divider rfi-ctl" style="display:none;"></span>
          <button type="button" id="btn-rfi" class="btn btn-sm btn-secondary rfi-btn rfi-ctl" style="display:none;" onclick="toggleRfi()" title="Radio interference estimate from nearby transmitters (KM6AM Summit RFI)"><span class="rfi-dot"></span>RFI</button>
          <?php endif; ?>
          <?php if (!empty($summit['sota_ref'])): ?>
            <span class="map-divider"></span>
            <button type="button" id="btn-actzone" class="btn btn-sm btn-secondary" onclick="toggleActivationZone()" disabled style="opacity:0.4;">Activation Zone</button>
          <?php endif; ?>
          <span class="map-divider"></span>
          <a href="https://www.google.com/maps/search/?api=1&query=<?= $summit['latitude'] ?>,<?= $summit['longitude'] ?>" target="_blank" class="btn btn-sm btn-ghost">Maps ↗</a>
          <?php if ($selected_address && $directions_lat && $directions_lng): ?>
            <a href="https://www.google.com/maps/dir/?api=1&origin=<?= urlencode(addressOrigin($db, $selected_address)) ?>&destination=<?= $directions_lat ?>,<?= $directions_lng ?>" target="_blank" class="btn btn-sm btn-ghost">Directions ↗</a>
          <?php endif; ?>
          <?php if (canSeeBeta()): ?>
          <span class="map-divider"></span>
          <a href="gpx_editor.php?id=<?= (int)$summit_id ?>" class="btn btn-sm btn-secondary" title="Open the GPX editor (beta)">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L8 18l-4 1 1-4z"/></svg>
            <?= $gpx_data ? 'Edit track' : 'Draw a track' ?>
            <span style="font-size:0.58rem; font-weight:700; letter-spacing:0.06em; color:var(--blue); background:var(--blue-bg); border-radius:3px; padding:0 0.25rem;">BETA</span>
          </a>
          <?php endif; ?>
          <span class="map-divider"></span>
          <span class="track-key" id="track-key">
            <span id="track-key-hike" style="display:none;"><span class="track-key-swatch" style="background:#9B6328;"></span>Hike</span>
          </span>
        </div>
      </div>
      <div id="map-backdrop" class="map-backdrop" onclick="toggleMapExpand()"></div>
      <div id="map-ctx-menu">
        <button type="button" id="ctx-copy-coords" style="color:var(--ink-2); font-family:var(--font-mono); font-size:0.78rem; letter-spacing:0.01em;"></button>
        <div style="height:1px; background:var(--border); margin:0;"></div>
        <button type="button" id="ctx-set-trailhead">Set starting point here</button>
      </div>
      <div id="coords-toast">Copied to clipboard</div>

      <!-- Elevation profile (only if GPX) -->
      <?php if ($gpx_data): ?>
      <div class="elev-wrap">
        <canvas id="elev-canvas"></canvas>
        <div class="elev-note" id="elev-note">Hover for elevation details</div>
      </div>
      <?php endif; ?>
      <?php if ($is_usa_summit && !empty($summit['sota_ref'])): ?>
      <div id="rfi-note" style="display:none;"></div>
      <?php endif; ?>
      <?php if (!empty($summit['sota_ref'])): ?>
      <div id="az-methodology" style="font-size:0.75rem; color:var(--ink-3); margin-bottom:1rem; line-height:1.5;"></div>
      <?php endif; ?>

      <!-- Trail Research -->
      <hr class="section-divider">
      <div class="section-head">
        <span class="section-head-title">Trail Research</span>
      </div>

      <!-- Distance · Gain · Difficulty in one row -->
      <?php $gpx_active = $gpx_data && $gpx_data['use_for_hike_time']; ?>
      <div class="field-row-3" style="margin-bottom:1rem;">
        <div class="form-group" style="margin:0;">
          <label class="form-label">Distance (<?= getDistanceUnit($user_units) ?>, RT)</label>
          <?php if ($gpx_active): ?><div class="gpx-tip" data-tip="Set by GPS track, uncheck 'Use GPS data' to edit"><?php endif; ?>
          <input type="number" class="form-input" name="hike_distance_mi" step="0.01" min="0"
                 value="<?= htmlspecialchars($gpx_active && $distance_display_mi ? convertDistance($distance_display_mi, $user_units) : ($summit['hike_distance_mi'] ?? '')) ?>" placeholder="0.0"
                 <?= $gpx_active ? 'readonly style="opacity:0.45;cursor:not-allowed;background:var(--bg-2);"' : '' ?>>
          <?php if ($gpx_active): ?></div><?php endif; ?>
        </div>
        <div class="form-group" style="margin:0;">
          <label class="form-label">Elev. Gain (<?= getElevationUnit($user_units) ?>)</label>
          <?php if ($gpx_active): ?><div class="gpx-tip" data-tip="Set by GPS track, uncheck 'Use GPS data' to edit"><?php endif; ?>
          <input type="number" class="form-input" name="hike_elevation_gain_ft" min="0"
                 value="<?= htmlspecialchars($gpx_active && $elevation_gain_display ? round(convertElevation($elevation_gain_display, $user_units)) : ($summit['hike_elevation_gain_ft'] ?? '')) ?>" placeholder="0"
                 <?= $gpx_active ? 'readonly style="opacity:0.45;cursor:not-allowed;background:var(--bg-2);"' : '' ?>>
          <?php if ($gpx_active): ?></div><?php endif; ?>
        </div>
        <div class="form-group" style="margin:0;">
          <label class="form-label">Hike Difficulty</label>
          <select class="form-select diff-select" name="difficulty" id="difficulty-input">
            <option value="">Not set</option>
            <option value="easy"     <?= ($summit['difficulty'] ?? '') === 'easy'     ? 'selected' : '' ?>>Easy</option>
            <option value="moderate" <?= ($summit['difficulty'] ?? '') === 'moderate' ? 'selected' : '' ?>>Moderate</option>
            <option value="hard"     <?= ($summit['difficulty'] ?? '') === 'hard'     ? 'selected' : '' ?>>Hard</option>
            <option value="drive-up" <?= ($summit['difficulty'] ?? '') === 'drive-up' ? 'selected' : '' ?>>Drive Up</option>
          </select>
        </div>
      </div>

      <!-- Summit Mobile Service · Trailhead in one row -->
      <div class="field-row-2" style="margin-bottom:1rem;">
        <div class="form-group" style="margin:0;">
          <label class="form-label">Summit Mobile Service</label>
          <select class="form-select" name="cell_service">
            <option value="">Unknown</option>
            <?php $cs = ($summit['cell_service'] ?? '') === 'summit_only' ? 'full' : ($summit['cell_service'] ?? ''); ?>
            <option value="full"         <?= $cs === 'full'         ? 'selected' : '' ?>>Good Service</option>
            <option value="intermittent" <?= $cs === 'intermittent' ? 'selected' : '' ?>>Spotty Service</option>
            <option value="none"         <?= $cs === 'none'         ? 'selected' : '' ?>>No Service</option>
          </select>
        </div>
        <!-- Trailhead location -->
        <div class="form-group" style="margin:0;">
          <label class="form-label">Starting Point</label>
          <!-- State: coordinates are set -->
          <div id="trailhead-set-state" style="display:<?= !empty($summit['trailhead_lat']) ? 'block' : 'none' ?>;">
            <div style="background:var(--green-bg); border:1px solid #b8d9c9; border-radius:var(--r-md); padding:0.45rem 0.75rem; display:flex; align-items:center; justify-content:space-between; gap:0.5rem; height:36px;">
              <span id="trailhead-coords-display" style="font-family:var(--font-mono); font-size:0.7rem; color:var(--ink-2); white-space:nowrap; overflow:hidden; text-overflow:ellipsis;"><?= htmlspecialchars($summit['trailhead_lat'] ?? '') ?>, <?= htmlspecialchars($summit['trailhead_lng'] ?? '') ?></span>
              <button type="button" class="btn btn-danger btn-sm" style="flex-shrink:0; height:26px; padding:0 0.5rem; font-size:0.75rem;" onclick="resetTrailhead()">Reset</button>
            </div>
            <?php if ($trailhead_needs_validation): ?>
            <div id="trailhead-validate-banner" style="margin-top:0.4rem; background:var(--orange-bg); border:1px solid oklch(84% 0.08 58); border-radius:var(--r-md); padding:0.45rem 0.75rem; display:flex; align-items:center; justify-content:space-between; gap:0.75rem;">
              <span style="font-size:0.78rem; color:var(--orange); line-height:1.3;">Auto-detected starting point, check the pin on the map and right-click to move it if needed.</span>
              <button type="button" class="btn btn-sm" style="flex-shrink:0; background:var(--orange); color:#fff; height:28px; padding:0 0.6rem; font-size:0.75rem; white-space:nowrap;" onclick="confirmTrailhead()">Looks good</button>
            </div>
            <?php endif; ?>
            <input type="hidden" name="trailhead_lat" id="trailhead-lat-hidden" value="<?= htmlspecialchars($summit['trailhead_lat'] ?? '') ?>">
            <input type="hidden" name="trailhead_lng" id="trailhead-lng-hidden" value="<?= htmlspecialchars($summit['trailhead_lng'] ?? '') ?>">
          </div>
          <!-- State: no coordinates, show right-click hint + address fallback -->
          <div id="trailhead-empty-state" style="display:<?= empty($summit['trailhead_lat']) ? 'flex' : 'none' ?>; flex-direction:column; gap:0.4rem;">
            <div style="background:var(--accent-bg); border:1px solid var(--accent-border); border-radius:var(--r-md); padding:0.45rem 0.75rem; font-size:0.8rem; color:var(--accent-2); font-weight:600; text-align:center; line-height:1.3;">
              Right-click the map above to set the starting point
            </div>
            <div style="display:flex; gap:0.5rem;">
              <input type="text" class="form-input" aria-label="Starting point address or coordinates" id="geocode_address" placeholder="or enter address / lat,lng" style="flex:1; height:36px; padding:0.5rem 0.75rem; font-size:0.8rem;">
              <button type="button" class="btn btn-accent btn-sm" style="flex-shrink:0;" onclick="geocodeAddress()">Find</button>
            </div>
          </div>
        </div>
      </div>

      <div class="form-group" style="margin-bottom:1rem;">
        <label class="form-label">Trail Reference Link</label>
        <input type="url" class="form-input" name="trail_link"
               value="<?= htmlspecialchars($summit['trail_link'] ?? '') ?>" placeholder="https://alltrails.com/...">
        <?php
          $search_name = urlencode($summit['name'] ?? '');
          $search_lat  = $summit['latitude'] ?? '';
          $search_lng  = $summit['longitude'] ?? '';
        ?>
        <button type="button" class="trail-search-toggle" onclick="this.classList.toggle('open');this.nextElementSibling.classList.toggle('open')">
          <span class="chevron">▶</span> Find on trail apps
        </button>
        <div class="trail-search-links">
          <a href="https://www.alltrails.com/explore?q=<?= $search_name ?>" target="_blank" class="trail-search-btn">AllTrails</a>
          <a href="https://www.gaiagps.com/map/?search=<?= $search_name ?>" target="_blank" class="trail-search-btn">Gaia GPS</a>
          <a href="https://caltopo.com/map.html#ll=<?= $search_lat ?>,<?= $search_lng ?>&z=14&b=t" target="_blank" class="trail-search-btn">CalTopo</a>
          <a href="https://www.hikingproject.com/directory/search?type=trail&q=<?= $search_name ?>" target="_blank" class="trail-search-btn">Hiking Project</a>
          <?php if (!empty($summit['sota_ref'])): ?>
            <a href="https://sotl.as/summits/<?= str_replace('%2F', '/', urlencode($summit['sota_ref'])) ?>" target="_blank" class="trail-search-btn">SOTLAS</a>
          <?php endif; ?>
        </div>
      </div>

      <div style="display:flex; gap:0.75rem; padding-top:1rem; border-top:1px solid var(--border);">
        <button type="submit" name="update_summit" class="btn btn-primary">Save Changes</button>
      </div>
    </div>
  </form><!-- end main-edit-form, must close before right sidebar to avoid nested forms -->

    <!-- ═══ RIGHT SIDEBAR ═══ -->
    <div>
      <!-- Weather -->
      <!-- Shown from the start with placeholders the same size as the real content, so nothing below
           it moves when the forecast arrives (or if it fails) -->
      <div class="card" id="wxRow" style="display:flex; margin-bottom:1rem; flex-direction:column; gap:0.2rem;">
        <div style="font-size:0.72rem; font-weight:600; text-transform:uppercase; letter-spacing:0.08em; color:var(--ink-3); margin-bottom:0.5rem;">Weather at Summit &middot; <?= number_format(convertElevation($summit['elevation_ft'] ?? 0, $user_units)) . ' ' . getElevationUnit($user_units) ?></div>
        <div class="info-val" id="wxNow" style="font-size:0.95rem; text-align:center; color:var(--ink-4); font-weight:500;">Loading forecast…</div>
        <div id="wxWind" style="font-size:0.72rem; color:var(--ink-3); text-align:center;">&nbsp;</div>
        <div id="wxDays" style="display:grid; grid-auto-flow:column; grid-auto-columns:1fr; gap:0.4rem; margin-top:0.6rem;">
          <?php for ($wx_i = 0; $wx_i < 3; $wx_i++): ?>
          <div aria-hidden="true" style="display:flex; flex-direction:column; align-items:center; gap:0.15rem; padding:0.45rem 0.25rem; background:var(--bg); border:1px solid var(--border); border-radius:var(--r-md); color:var(--ink-4);">
            <span style="font-size:0.68rem; font-weight:600; text-transform:uppercase; letter-spacing:0.05em;">&nbsp;</span>
            <span style="font-size:1.1rem; line-height:1.2;">&nbsp;</span>
            <span style="font-size:0.74rem; font-weight:500;">&ndash;</span>
            <span style="font-size:0.68rem;">&nbsp;</span>
          </div>
          <?php endfor; ?>
        </div>
        <a id="wxMore" href="#" target="_blank" rel="noopener" style="font-size:0.74rem; font-weight:500; text-align:center; margin-top:0.4rem;">Full forecast and hourly detail &rarr;</a>
        <div style="font-size:0.55rem; color:var(--ink-4); text-align:right; margin-top:0.15rem;"><?= weather_credit_html() ?></div>
      </div>

      <!-- GPX Track (2026-11-29): while a summit has no track, the box IS the Add panel (SOTA Maps routes or a GPX file).
           Once tracks are linked to it, it shows the track in use, a dropdown to switch when there are several, and Add for more. -->
      <?php
        $gx_gid    = (int)$summit['planning_group_id'];
        $gx_hist   = ge_history_load($summit_id, $gx_gid);
        $gx_names  = ge_track_names($summit_id, $gx_gid);
        $gx_metric = $user_units === 'metric';
        $gx_dist   = fn($km) => ($km === null || $km === '') ? '' : ($gx_metric ? number_format((float)$km, 2) . ' km' : number_format((float)$km * 0.621371, 2) . ' mi');
        $gx_kind_txt = ['edited' => 'Edited', 'upload' => 'Uploaded', 'sotamaps' => 'SOTA Maps', 'community' => 'SOTA Maps', 'contrib' => 'Community track'];
        $gx_cur_path = (string)($gpx_data['file_path'] ?? '');
        $gx_cur_hdr  = $gpx_data ? ge_hdr_from_filename($gpx_data['filename']) : 0;
        $gx_cur_contrib = $gpx_data && ge_track_kind($gpx_data['filename'], !empty($gpx_data['from_global_library'])) === 'contrib';
        // Tracks linked to this summit on this dashboard: its track history (uploads, edits, SOTA Maps routes it has used), newest first
        $gx_tracks = [];
        foreach (array_reverse($gx_hist['versions'], true) as $i => $v) {
            if (empty($v['file_path']) || !is_readable($v['file_path'])) continue;
            $kind = $v['kind'] ?? ge_track_kind($v['filename'] ?? '', !empty($v['from_global']));
            $hdr  = in_array($kind, ['sotamaps', 'community'], true) ? ge_hdr_from_filename($v['filename'] ?? '') : 0;
            $gx_tracks[] = ['key' => 'v' . $i, 'nkey' => $hdr ? 's' . $hdr : 'v' . $i, 'hdr' => $hdr, 'kind' => $kind,
                            'label' => $v['label'] ?? 'Track', 'km' => $v['km'] ?? null, 'when' => $v['saved_at'] ?? '',
                            'by' => $v['saved_by'] ?? '', 'points' => $v['points'] ?? null,
                            'current' => $gx_cur_path !== '' && $v['file_path'] === $gx_cur_path];
        }
        if ($gpx_data && !array_filter($gx_tracks, fn($t) => $t['current'])) {
            // The track in use is older than the track list (or came from the library): list it first
            array_unshift($gx_tracks, ['key' => 'cur', 'nkey' => $gx_cur_hdr ? 's' . $gx_cur_hdr : 'cur', 'hdr' => $gx_cur_hdr,
                'kind' => $gx_cur_hdr ? 'sotamaps' : ($gx_cur_contrib ? 'contrib' : 'upload'),
                'label' => $gx_cur_hdr ? 'SOTA Maps route' : ($gx_cur_contrib ? 'Community track' : 'Uploaded track'),
                'km' => (float)$gpx_data['total_distance'], 'when' => $gpx_data['uploaded_date'] ?? '', 'by' => $gpx_data['uploaded_by'] ?? '',
                'points' => (int)$gpx_data['num_points'], 'current' => true]);
        }
        // One entry per SOTA Maps route (the one in use wins, else the newest)
        $gx_by_hdr = [];
        foreach ($gx_tracks as $j => $t) if ($t['hdr'] && (!isset($gx_by_hdr[$t['hdr']]) || $t['current'])) $gx_by_hdr[$t['hdr']] = $j;
        $gx_tracks = array_values(array_filter($gx_tracks, fn($t, $j) => !$t['hdr'] || $gx_by_hdr[$t['hdr']] === $j, ARRAY_FILTER_USE_BOTH));
        $gx_cur = null; $gx_hdrs = [];
        foreach ($gx_tracks as &$t) {
            $t['name'] = $gx_names[$t['nkey']] ?? ($gx_names[$t['key']] ?? '');
            $t_contrib = $t['kind'] === 'contrib' && $lib_source === 'contrib'; // the library row for this summit is the contributed track
            $base = ((($t['current'] && $t['hdr']) || $t_contrib) && !empty($sotamaps_track_title)) ? $sotamaps_track_title : $t['label'];
            $t['title'] = $t['name'] ?: $base;
            if ($t['hdr']) {
                $t['meta'] = implode(' · ', array_filter(['SOTA Maps', ($t['current'] && !empty($sotamaps_contributor)) ? 'by ' . strtoupper($sotamaps_contributor) : '',
                                                          $t['points'] ? $t['points'] . ' points' : '', $t['name'] ? $base : '']));
                $gx_hdrs[] = $t['hdr'];
            } elseif ($t_contrib) {
                // no contributor credit shown (Chris, 2026-12-20)
                $t['meta'] = implode(' · ', array_filter(['Community track', $t['points'] ? $t['points'] . ' points' : '', $t['name'] ? $base : '']));
            } else {
                $t['meta'] = implode(' · ', array_filter([($gx_kind_txt[$t['kind']] ?? 'Track') . ($t['when'] ? ' ' . date('M j, Y', strtotime($t['when'])) : ''),
                                                          $t['by'] ? 'by ' . $t['by'] : '', $t['points'] ? $t['points'] . ' points' : '', $t['name'] ? $base : '']));
            }
            if ($t['current'] && !$gx_cur) $gx_cur = $t;
        }
        unset($t);
        $gx_has    = (bool)$gx_tracks;
        // Auto-Discover (Chris, 2026-12-20): a summit with no track and no hike data of its own can search for routes right here.
        // The result is published for the summit, so the Possible routes panel above the map shows the top 3 (dr_render_panel()).
        // Not for a Drive Up summit (Chris, 2026-12-28): it needs no hike; Auto-Discover stays offered further down the Add panel.
        $gx_auto   = !$gx_has && !$is_drive_up && empty($summit['hike_distance_mi']) && !empty($summit['sota_ref']) && dr_panel_on();
        $gx_auto_st = $gx_auto ? dr_published_status($db, $summit['sota_ref']) : null;
        $gx_beta_tag = dr_public() ? 'NEW' : (dr_beta() ? 'BETA' : 'DISCOVERY');
        // The track in use is a found route nobody has checked yet (the dashboard shows Verify): say so, with "Route checked"
        $gx_verify = $gpx_data && $current_group && !empty($summit['sota_ref'])
            && (dr_verify_ids($db, [['id' => $summit_id, 'sota_ref' => $summit['sota_ref'], 'gpx_file_path' => $gpx_data['file_path'] ?? '']], $current_group['id'])[$summit_id] ?? '') === 'verify';
        // Edits saved by other dashboards that have this summit (shared with everyone)
        $gx_shared = ge_shared_edits($db, $summit['sota_ref'] ?? '', $summit_id);
        $gx_local_paths = array_flip(array_filter(array_map(fn($v) => $v['file_path'] ?? '', $gx_hist['versions'])));
        $gx_select = $gx_has && (count($gx_tracks) > 1 || !$gx_cur);
        $gx_track_type_label = ['ascent' => 'Ascent only', 'descent' => 'Descent only', 'round-trip' => 'Round-trip'][$track_type ?? 'round-trip'] ?? 'Round-trip';
        $gx_plus = '<svg width="11" height="11" viewBox="0 0 12 12" fill="none" aria-hidden="true"><path d="M6 1.5v9M1.5 6h9" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>';
      ?>
      <div class="card gx<?= $gx_has ? '' : ' gx-empty' ?>" id="gpx-card" style="margin-bottom:1rem;">
        <div class="gx-head">
          <span>GPX Track</span>
          <?php if ($gx_has): ?>
            <button type="button" class="gx-addbtn" id="gxAddBtn" aria-expanded="false" aria-controls="gxAdd"><?= $gx_plus ?> Add</button>
          <?php endif; ?>
        </div>

        <div class="gx-add" id="gxAdd"<?= $gx_has ? ' hidden' : '' ?>>
          <?php if ($gx_has): ?>
            <div class="gx-add-head"><span>Add a track</span><button type="button" class="gx-x" id="gxAddX" aria-label="Close">
              <svg width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden="true"><path d="M2 2l8 8M10 2l-8 8" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg></button></div>
          <?php elseif ($gx_auto): ?>
            <div class="gx-auto" id="gxAuto">
              <div class="gx-auto-title" id="gxAutoTitle">No GPX routes available</div>
              <?php if ($gx_auto_st === 'found'): ?>
                <p class="gx-auto-p">Auto-Discover found routes for this summit. The top 3 are shown above the map.</p>
                <a class="btn btn-ghost btn-sm" href="#dr-panel" onclick="event.preventDefault(); document.getElementById('dr-panel').scrollIntoView({ behavior: 'smooth', block: 'start' });">Show the routes</a>
              <?php else: ?>
                <p class="gx-auto-p"><?= $gx_auto_st === 'none'
                    ? 'Auto-Discover already searched this summit and found no way to the top from a road or parking spot. You can search again.'
                    : 'SOTAplanner can search the trails and roads around the summit for ways to the top.' ?></p>
                <button type="button" class="btn btn-primary gx-auto-btn" id="gxAutoBtn"><?= $gx_auto_st === 'none' ? 'Search again' : 'Auto-Discover routes' ?> <span class="gx-beta gx-beta-inv"><?= $gx_beta_tag ?></span></button>
                <div class="gx-auto-run" id="gxAutoRun" role="status" aria-live="polite" hidden>
                  <svg class="gx-auto-svg" viewBox="0 0 200 120" aria-hidden="true">
                    <g class="gx-rings"><circle cx="112" cy="30" r="10"/><circle cx="112" cy="30" r="10"/><circle cx="112" cy="30" r="10"/></g>
                    <path d="M8 112 L62 58 L80 72 L112 30 L150 76 L166 64 L194 112 Z" fill="var(--bg-2)" stroke="var(--border-2)" stroke-width="1.5" stroke-linejoin="round"/>
                    <path id="gxTrail" class="gx-trail" d="M30 110 C 52 100, 70 96, 74 86 S 96 74, 92 62 S 108 44, 112 32" fill="none"/>
                    <circle r="4.5" fill="var(--accent)"><animateMotion dur="3.2s" repeatCount="indefinite" rotate="auto"><mpath href="#gxTrail"/></animateMotion></circle>
                    <circle cx="112" cy="30" r="3.5" fill="var(--red)"/>
                  </svg>
                  <div class="gx-auto-msg" id="gxAutoMsg">Searching the trails around the summit</div>
                  <div class="gx-auto-sub"><span id="gxAutoSec">0</span> s · usually 15 to 30 seconds, up to 2 minutes on big mountains</div>
                </div>
                <div class="gx-auto-err" id="gxAutoErr" role="alert" hidden></div>
              <?php endif; ?>
            </div>
            <div class="gx-or"><span>or add a track yourself</span></div>
          <?php else: ?>
            <p class="gx-lead"><?= ($gx_shared ? 'No track for this summit yet. Use one another SOTAplanner user edited, pick a route from SOTA Maps, or add your own GPX file' : 'No track for this summit yet. Pick a route from SOTA Maps or add your own GPX file') . (canSeeBeta() ? ', or draw one.' : '.') ?></p>
          <?php endif; ?>
          <?php if ($gx_shared): ?>
            <div class="gx-label">Edited by SOTAplanner users</div>
            <div class="gx-smp" id="gxShared">
              <?php foreach ($gx_shared as $e):
                $e_in_use = $gx_cur_path !== '' && $e['file_path'] === $gx_cur_path;
                $e_linked = isset($gx_local_paths[$e['file_path']]);
                $e_meta = implode(' · ', array_filter([$gx_dist($e['km']), $e['by'] ? 'by ' . $e['by'] : '', $e['at'] ? date('M j, Y', strtotime($e['at'])) : '', $e['points'] ? $e['points'] . ' points' : ''])); ?>
                <div class="gx-smp-row" data-k="<?= htmlspecialchars($e['key']) ?>">
                  <button type="button" class="gx-smp-pick" aria-label="Show this edited track on the map">
                    <span class="gx-smp-t"><span><?= htmlspecialchars($e['name'] ?: $e['label']) ?></span>
                      <?php if ($e_in_use): ?><span class="gx-tag">In use</span><?php elseif ($e_linked): ?><span class="gx-tag gx-tag-list">In your list</span><?php endif; ?></span>
                    <span class="gx-smp-m" style="display:block;"><?= htmlspecialchars($e_meta) ?></span>
                  </button>
                  <div class="gx-smp-act">
                    <?php if ($e_in_use): ?>
                      <span class="gx-smp-m">This edit is the track in use.</span>
                    <?php else: ?>
                      <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" style="display:inline;"><input type="hidden" name="use_track" value="<?= htmlspecialchars($e['key']) ?>"><button type="submit" class="btn btn-primary btn-sm">Use this track</button></form>
                    <?php endif; ?>
                    <a class="btn btn-ghost btn-sm" href="summit_detail.php?id=<?= (int)$summit_id ?>&amp;track_download=<?= urlencode($e['key']) ?>">Download</a>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
          <?php if (!empty($summit['sota_ref'])): ?>
            <div class="gx-label"<?= $gx_shared ? ' style="margin-top:0.8rem;"' : '' ?>>From SOTA Maps</div>
            <div class="gx-smp" id="gxSmp"><div class="gx-smp-msg">Looking for routes on SOTA Maps...</div></div>
            <?php if (dr_panel_on() && !$gx_auto): // Discover routes (find_routes.php): beta switch, or Admin Mode Discovery mode, until launch ?>
              <div class="gx-or"><span>or let SOTAplanner find one</span></div>
              <a class="gx-draw" href="find_routes.php?id=<?= (int)$summit_id ?>">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/><path d="M8 13l2-3 2 2 2-3"/></svg>
                <span>
                  <span class="gx-draw-t">Auto-Discover routes <span class="gx-beta"><?= $gx_beta_tag ?></span></span>
                  <span class="gx-draw-m">Every route found for this summit, on a map. Change the search, compare the routes and pick one.<?= $gx_has ? ' The track you have now stays in your list.' : '' ?></span>
                </span>
              </a>
            <?php endif; ?>
            <div class="gx-or"><span>or upload your own</span></div>
          <?php endif; ?>
          <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" enctype="multipart/form-data">
            <label class="gpx-drop gx-drop" for="gpx-file-input">
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" style="opacity:0.4; margin-bottom:0.3rem;" aria-hidden="true"><path d="M12 15V3"/><path d="m7 8 5-5 5 5"/><path d="M5 15v4a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-4"/></svg>
              <div style="font-size:0.84rem; font-weight:500; color:var(--ink-2);">Drop a GPX file here</div>
              <div style="font-size:0.75rem; color:var(--ink-3); margin-top:2px;">or click to choose one</div>
              <input type="file" name="gpx_file" id="gpx-file-input" accept=".gpx" style="display:none;" onchange="this.form.submit()">
            </label>
          </form>
          <?php if (canSeeBeta()): ?>
            <div class="gx-or"><span>or draw a new one</span></div>
            <a class="gx-draw" href="gpx_editor.php?id=<?= (int)$summit_id ?>&amp;new=1">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L8 18l-4 1 1-4z"/></svg>
              <span>
                <span class="gx-draw-t">Draw a new track <span class="gx-beta">BETA</span></span>
                <span class="gx-draw-m">Opens the GPX editor on an empty map.<?= $gx_has ? ' The tracks you have now stay in your list.' : '' ?></span>
              </span>
            </a>
          <?php endif; ?>
        </div>

        <?php if ($gx_has): ?>
          <?php if ($gx_select): ?>
            <label class="gx-label" for="trackPick" id="gxPickLabel" data-text="<?= $gx_cur ? 'Track in use' : 'Choose a track' ?>"><?= $gx_cur ? 'Track in use' : 'Choose a track' ?></label>
            <select id="trackPick" class="gx-select" data-current="<?= htmlspecialchars($gx_cur['key'] ?? '') ?>">
              <?php if (!$gx_cur): ?><option value="" selected>No track in use</option><?php endif; ?>
              <?php foreach ($gx_tracks as $t): ?>
                <option value="<?= htmlspecialchars($t['key']) ?>"<?= $t['current'] ? ' selected' : '' ?> data-hdr="<?= (int)$t['hdr'] ?>" data-named="<?= $t['name'] ? 1 : 0 ?>"
                        data-meta="<?= htmlspecialchars($t['meta']) ?>"><?= htmlspecialchars($t['title'] . ($t['km'] !== null ? ' · ' . $gx_dist($t['km']) : '')) ?></option>
              <?php endforeach; ?>
            </select>
          <?php else: ?>
            <div class="gx-label">Track in use</div>
            <div class="gx-title" id="gxTitle" data-hdr="<?= (int)$gx_cur['hdr'] ?>" data-named="<?= $gx_cur['name'] ? 1 : 0 ?>"><?= htmlspecialchars($gx_cur['title'] . ($gx_cur['km'] !== null ? ' · ' . $gx_dist($gx_cur['km']) : '')) ?></div>
          <?php endif; ?>
          <div class="gx-meta" id="gxMeta"><?= htmlspecialchars($gx_cur['meta'] ?? '') ?></div>
          <?php $gx_new_edits = count(array_filter($gx_shared, fn($e) => !isset($gx_local_paths[$e['file_path']])));
          if ($gx_new_edits): ?>
            <button type="button" class="gx-newedits" id="gxNewEdits"><?= $gx_new_edits ?> edited version<?= $gx_new_edits === 1 ? '' : 's' ?> from other SOTAplanner users &rsaquo;</button>
          <?php endif; ?>

          <div class="gx-switch" id="gxSwitch" hidden>
            <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" style="display:inline;">
              <input type="hidden" name="use_track" id="gxUseVal" value="">
              <button type="submit" class="btn btn-primary btn-sm">Use this track</button>
            </form>
            <button type="button" class="btn btn-ghost btn-sm" id="gxCancel">Cancel</button>
            <a class="btn btn-ghost btn-sm" id="gxDlSel" href="#">Download</a>
            <div class="gx-hint">Previewing only: shown as a dashed purple line on the map. Press Use this track to switch to it; then you can name it or change its settings. The track in use now stays in this list.</div>
          </div>

          <?php if ($gpx_data): ?>
            <div class="gx-props">
              <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" class="gx-gps">
                <input type="hidden" name="update_gpx_preferences" value="1">
                <label>
                  <input type="checkbox" name="use_gps_data" value="1" <?= ($gpx_data['use_for_hike_time']) ? 'checked' : '' ?> onchange="<?= ($gpx_data['elevation_gain'] ?? 0) > 0 ? '' : 'if (this.checked && !confirm(\'This GPX file has no elevation data, so the hike estimate may be off (the route may be treated as flat). For better planning, record your own GPX track on your next hike and upload it.\\n\\nUse it for planning anyway?\')) { this.checked = false; return; } ' ?>this.form.submit()">
                  Use this track for planning
                </label>
              </form>
              <span class="gx-pill" title="Detected from the track"><?= htmlspecialchars($gx_track_type_label) ?></span>
              <?php if (!($gpx_data['elevation_gain'] > 0)): ?><span class="gx-pill gx-warn">No elevation data</span><?php endif; ?>
            </div>

            <?php if ($gx_verify): ?>
              <div class="gx-verify" id="gxVerify">
                <span><strong>Not hiked yet.</strong> SOTAplanner found this route from map data. Check it on the map before you go.</span>
                <button type="button" class="btn btn-ghost btn-sm" id="gxVerifyBtn">Route checked</button>
              </div>
            <?php endif; ?>

            <div class="gx-actions">
              <a href="load_gpx.php?id=<?= $gpx_data['id'] ?>" download="<?= htmlspecialchars($gpx_download_name) ?>" class="btn btn-ghost btn-sm">Download</a>
              <?php if (canSeeBeta()): ?>
                <a href="gpx_editor.php?id=<?= (int)$summit_id ?>" class="btn btn-ghost btn-sm">Edit <span class="gx-beta">BETA</span></a>
              <?php endif; ?>
              <button type="button" class="btn btn-ghost btn-sm" id="gxNameBtn"><?= $gx_cur['name'] ? 'Rename' : 'Name it' ?></button>
              <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" class="gx-stop-f" onsubmit="return confirm('Remove this track from this summit? It stays in the track list, so you can switch back to it any time.')">
                <button type="submit" name="remove_gpx_track" value="1" class="gx-stop">Remove</button>
              </form>
            </div>
            <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" class="gx-name" id="gxNameForm" hidden>
              <input type="hidden" name="rename_track_key" value="<?= htmlspecialchars($gx_cur['nkey']) ?>">
              <label class="gx-label" for="gxNameIn">Name for this track</label>
              <div class="gx-name-row">
                <input type="text" id="gxNameIn" name="rename_track_name" maxlength="40" value="<?= htmlspecialchars($gx_cur['name']) ?>" placeholder="e.g. Gate open, Winter route">
                <button type="submit" class="btn btn-secondary btn-sm">Save</button>
              </div>
              <div class="gx-hint">Shows in the track list, so seasonal routes (gate open, gate closed) are easy to switch between. Leave empty to remove the name.</div>
            </form>
          <?php endif; ?>
        <?php endif; ?>
      </div>
      <style>
        .gx-head { display:flex; align-items:center; justify-content:space-between; gap:0.5rem; font-size:0.72rem; font-weight:600; text-transform:uppercase; letter-spacing:0.08em; color:var(--ink-3); margin-bottom:0.75rem; min-height:26px; }
        .gx-addbtn { display:inline-flex; align-items:center; gap:0.3rem; height:26px; padding:0 0.6rem; border:1px solid var(--border-2); border-radius:var(--r-md); background:var(--surface); color:var(--ink-2); font-family:var(--font-sans); font-size:0.76rem; font-weight:600; text-transform:none; letter-spacing:0; cursor:pointer; transition:background 0.15s, color 0.15s; }
        .gx-addbtn:hover, .gx-addbtn[aria-expanded="true"] { background:var(--bg-2); color:var(--ink); }
        .gx-label { display:block; font-size:0.68rem; font-weight:600; text-transform:uppercase; letter-spacing:0.06em; color:var(--ink-3); margin:0.25rem 0 0.35rem; }
        .gx-lead { font-size:0.8rem; color:var(--ink-2); line-height:1.45; margin-bottom:0.75rem; }
        .gx-add[hidden] { display:none; }
        .gx:not(.gx-empty) .gx-add { margin-bottom:0.9rem; padding:0.7rem; border:1px solid var(--border); border-radius:var(--r-md); background:var(--bg); }
        .gx-add-head { display:flex; align-items:center; justify-content:space-between; font-size:0.72rem; font-weight:600; color:var(--ink); margin:-0.15rem 0 0.4rem; }
        .gx-x { border:none; background:transparent; color:var(--ink-3); cursor:pointer; width:24px; height:24px; border-radius:var(--r-sm); display:inline-flex; align-items:center; justify-content:center; }
        .gx-x:hover { background:var(--bg-2); color:var(--ink); }
        .gx-smp { display:flex; flex-direction:column; gap:0.35rem; max-height:300px; overflow-y:auto; }
        .gx-smp-msg { font-size:0.78rem; color:var(--ink-3); padding:0.5rem 0; }
        .gx-smp-row { border:1px solid var(--border); border-radius:var(--r-md); background:var(--surface); transition:border-color 0.15s, background 0.15s; }
        .gx-smp-row:hover { border-color:var(--border-2); }
        .gx-smp-row.sel { border-color:oklch(72% 0.1 305); background:oklch(97% 0.025 305); }
        .gx-smp-pick { display:block; width:100%; text-align:left; border:none; background:none; padding:0.5rem 0.6rem; cursor:pointer; font-family:var(--font-sans); border-radius:var(--r-md); }
        .gx-smp-t { display:flex; align-items:baseline; justify-content:space-between; gap:0.4rem; font-size:0.82rem; font-weight:600; color:var(--ink); line-height:1.3; }
        .gx-smp-m { font-size:0.72rem; color:var(--ink-3); margin-top:0.1rem; line-height:1.35; }
        .gx-smp-act { display:none; align-items:center; gap:0.35rem; padding:0 0.6rem 0.55rem; }
        .gx-smp-row.sel .gx-smp-act { display:flex; }
        .gx-tag { flex-shrink:0; font-size:0.58rem; font-weight:700; letter-spacing:0.05em; text-transform:uppercase; color:var(--green); background:var(--green-bg); border-radius:3px; padding:0.05rem 0.3rem; }
        .gx-tag.gx-tag-list { color:var(--ink-3); background:var(--bg-2); }
        .gx-or { display:flex; align-items:center; gap:0.5rem; font-size:0.7rem; color:var(--ink-3); margin:0.8rem 0 0.5rem; }
        .gx-or::before, .gx-or::after { content:""; flex:1; height:1px; background:var(--border); }
        .gx-drop { padding:1rem; }
        .gx-select { width:100%; padding:0.5rem 0.6rem; border:1px solid var(--border-2); border-radius:var(--r-md); font-family:var(--font-sans); font-size:0.84rem; color:var(--ink); background:var(--surface); }
        .gx-select:focus { outline:none; border-color:var(--accent); }
        .gx-newedits { display:block; margin-top:0.4rem; border:none; background:none; padding:0; font-family:var(--font-sans); font-size:0.76rem; font-weight:500; color:var(--blue); cursor:pointer; text-align:left; }
        .gx-newedits:hover { text-decoration:underline; }
        .gx-title { font-size:0.88rem; font-weight:600; color:var(--ink); line-height:1.35; }
        .gx-meta { font-size:0.74rem; color:var(--ink-3); margin-top:0.3rem; line-height:1.4; min-height:1em; }
        .gx-switch { margin-top:0.6rem; padding:0.6rem 0.7rem; border-radius:var(--r-md); background:oklch(95% 0.04 305); border:1px solid oklch(84% 0.07 305); }
        .gx-switch[hidden] { display:none; }
        .gx-hint { font-size:0.72rem; color:var(--ink-3); margin-top:0.45rem; line-height:1.4; }
        .gx-auto { text-align:center; padding:0.9rem 0.6rem 0.4rem; }
        .gx-auto-title { font-size:1rem; font-weight:600; color:var(--ink); }
        .gx-auto-p { font-size:0.8rem; color:var(--ink-2); line-height:1.45; margin:0.35rem 0 0.8rem; }
        .gx-auto-btn { height:42px; padding:0 1.2rem; font-size:0.92rem; }
        .gx-auto-btn[hidden], .gx-auto-run[hidden], .gx-auto-err[hidden] { display:none; }
        .gx-beta.gx-beta-inv { background:rgba(255,255,255,0.18); color:#fff; }
        .gx-auto-svg { display:block; width:100%; max-width:240px; margin:0.2rem auto 0.4rem; }
        .gx-trail { stroke:var(--accent); stroke-width:2.5; stroke-linecap:round; stroke-dasharray:5 6; animation:gxDash 1.2s linear infinite; }
        @keyframes gxDash { to { stroke-dashoffset:-22; } }
        .gx-rings circle { fill:none; stroke:var(--blue); stroke-width:1.5; opacity:0; transform-origin:112px 30px; animation:gxRing 2.4s ease-out infinite; }
        .gx-rings circle:nth-child(2) { animation-delay:0.8s; }
        .gx-rings circle:nth-child(3) { animation-delay:1.6s; }
        @keyframes gxRing { 0% { transform:scale(0.6); opacity:0.7; } 100% { transform:scale(6); opacity:0; } }
        .gx-auto-msg { font-size:0.9rem; font-weight:600; color:var(--ink); min-height:1.3em; }
        .gx-auto-sub { font-size:0.74rem; color:var(--ink-3); margin-top:0.2rem; }
        .gx-auto-err { margin-top:0.7rem; padding:0.55rem 0.7rem; border-radius:var(--r-md); background:var(--red-bg); color:var(--red); font-size:0.8rem; text-align:left; }
        @media (prefers-reduced-motion: reduce) { .gx-trail, .gx-rings circle { animation:none; } .gx-rings circle { opacity:0.25; transform:scale(3); } }
        .gx-draw { display:flex; align-items:center; gap:0.65rem; padding:0.7rem 0.8rem; border:1px solid var(--border-2); border-radius:var(--r-lg); background:var(--surface); color:var(--ink-2); text-decoration:none; transition:border-color 0.15s, background 0.15s; }
        .gx-draw:hover { border-color:var(--accent); background:var(--accent-bg); color:var(--ink); text-decoration:none; }
        .gx-draw > svg { flex-shrink:0; opacity:0.6; }
        .gx-draw-t { display:block; font-size:0.84rem; font-weight:500; color:var(--ink); }
        .gx-draw-m { display:block; font-size:0.75rem; color:var(--ink-3); margin-top:2px; line-height:1.35; }
        .gx-props { display:flex; align-items:center; gap:0.5rem; flex-wrap:wrap; margin-top:0.85rem; }
        .gx-gps label { display:flex; align-items:center; gap:0.45rem; font-size:0.82rem; font-weight:500; color:var(--ink); cursor:pointer; }
        .gx-gps input { width:14px; height:14px; }
        .gx-pill { font-size:0.7rem; font-weight:600; color:var(--ink-2); background:var(--bg-2); border:1px solid var(--border); border-radius:var(--r-sm); padding:0.05rem 0.45rem; }
        .gx-pill.gx-warn { color:var(--orange); background:var(--orange-bg); }
        .gx-actions { display:flex; align-items:center; gap:0.35rem; flex-wrap:wrap; margin-top:0.7rem; }
        .gx-beta { font-size:0.56rem; font-weight:700; letter-spacing:0.06em; color:var(--blue); background:var(--blue-bg); border-radius:3px; padding:0 0.25rem; margin-left:0.2rem; }
        .gx-stop-f { margin-left:auto; }
        .gx-stop { border:none; background:none; padding:0.25rem 0.2rem; font-family:var(--font-sans); font-size:0.75rem; color:var(--ink-3); cursor:pointer; }
        .gx-stop:hover { color:var(--red); text-decoration:underline; }
        /* While another track is previewed, hide the controls that act on the track in use (Chris, 2026-12-10: Rename renamed the wrong track) */
        .gx-previewing .gx-props, .gx-previewing .gx-actions, .gx-previewing .gx-name, .gx-previewing .gx-verify { display:none; }
        .gx-verify { display:flex; align-items:center; gap:0.5rem; flex-wrap:wrap; margin-top:0.6rem; padding:0.5rem 0.65rem; border-radius:var(--r-md);
                     background:var(--accent-bg); border:1px solid var(--accent-border); color:var(--accent-2); font-size:0.8rem; line-height:1.4; }
        .gx-verify span { flex:1 1 14rem; }
        .gx-name { margin-top:0.7rem; }
        .gx-name[hidden] { display:none; }
        .gx-name-row { display:flex; gap:0.35rem; }
        .gx-name-row input { flex:1; min-width:0; padding:0.4rem 0.55rem; border:1px solid var(--border-2); border-radius:var(--r-md); font-family:var(--font-sans); font-size:0.82rem; }
      </style>
      <script>
      // Track box: Add panel (SOTA Maps routes load in the background), dropdown of linked tracks, previews on the map
      (function () {
        var card = document.getElementById('gpx-card'); if (!card) return;
        var SID = <?= (int)$summit_id ?>, METRIC = <?= $gx_metric ? 'true' : 'false' ?>;
        var LINKED = <?= json_encode(array_values(array_unique(array_map('intval', $gx_hdrs)))) ?>, CUR_HDR = <?= (int)$gx_cur_hdr ?>;
        var sel = document.getElementById('trackPick'), cur = sel ? (sel.getAttribute('data-current') || '') : '';
        var add = document.getElementById('gxAdd'), addBtn = document.getElementById('gxAddBtn');
        var routes = {}, preview = null, smpSel = null;
        var dist = function (km) { return km == null ? '' : METRIC ? km.toFixed(2) + ' km' : (km * 0.621371).toFixed(2) + ' mi'; };
        var climb = function (m) { return m ? (METRIC ? Math.round(m) + ' m' : Math.round(m * 3.28084).toLocaleString() + ' ft') + ' climb' : ''; };
        var esc = function (t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; };
        var fmtDate = function (s) { var d = s ? new Date(s + 'T12:00:00') : null; return d && !isNaN(d) ? d.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' }) : ''; };

        function clearPreview() { if (preview && typeof map !== 'undefined') map.removeLayer(preview); preview = null; }
        function drawPreview(lines) {
          clearPreview();
          if (typeof map === 'undefined' || !window.L || !lines || !lines.length) return;
          preview = L.featureGroup(lines.map(function (l) { return L.polyline(l, { color: '#7B3FA0', weight: 4, opacity: 0.95, dashArray: '8,6' }); })).addTo(map);
          map.fitBounds(preview.getBounds(), { padding: [30, 30] });
        }

        // Dropdown of tracks linked to this summit
        function showMeta() {
          if (!sel) return;
          var o = sel.options[sel.selectedIndex];
          document.getElementById('gxMeta').textContent = o ? (o.getAttribute('data-meta') || '') : '';
        }
        function onPick() {
          if (!sel) return;
          showMeta();
          var v = sel.value, sw = document.getElementById('gxSwitch'), lb = document.getElementById('gxPickLabel');
          var previewing = !!v && v !== cur;
          card.classList.toggle('gx-previewing', previewing);
          if (lb) lb.textContent = previewing ? 'Previewing (not in use yet)' : lb.getAttribute('data-text');
          if (!previewing) { sw.hidden = true; clearPreview(); return; }
          var nf = document.getElementById('gxNameForm'); if (nf) nf.hidden = true;
          pickRoute(null);
          sw.hidden = false;
          document.getElementById('gxUseVal').value = v;
          document.getElementById('gxDlSel').href = 'summit_detail.php?id=' + SID + '&track_download=' + encodeURIComponent(v);
          var hdr = +(sel.options[sel.selectedIndex].getAttribute('data-hdr') || 0);
          if (hdr && routes['s' + hdr]) drawPreview([routes['s' + hdr].preview]);
          else if (v.charAt(0) === 'v') fetch('summit_detail.php?id=' + SID + '&track_points=' + v, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); }).then(function (d) { if (d.ok && sel.value === v) drawPreview(d.segs); }).catch(function () {});
        }
        if (sel) {
          sel.addEventListener('change', onPick);
          document.getElementById('gxCancel').addEventListener('click', function () { sel.value = cur; onPick(); });
          showMeta();
        }
        var nb = document.getElementById('gxNameBtn');
        if (nb) nb.addEventListener('click', function () { var f = document.getElementById('gxNameForm'); f.hidden = !f.hidden; if (!f.hidden) document.getElementById('gxNameIn').focus(); });

        // Add panel (always open while the summit has no track)
        function setAdd(open) {
          if (!addBtn) return;
          add.hidden = !open;
          addBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
          if (open && sel && sel.value !== cur) { sel.value = cur; onPick(); }
          if (!open) pickRoute(null);
        }
        if (addBtn) {
          addBtn.addEventListener('click', function () { setAdd(add.hidden); });
          document.getElementById('gxAddX').addEventListener('click', function () { setAdd(false); addBtn.focus(); });
          var ne = document.getElementById('gxNewEdits');
          if (ne) ne.addEventListener('click', function () { setAdd(true); var g = document.getElementById('gxShared'); if (g) g.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); });
          document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !add.hidden) { setAdd(false); addBtn.focus(); } });
        }

        // SOTA Maps routes inside the Add panel: click one to see it on the map, then Use this route
        var list = document.getElementById('gxSmp');
        function pickRoute(row) {
          if (smpSel) smpSel.classList.remove('sel');
          smpSel = row && row !== smpSel ? row : null;
          if (!smpSel) { if (!sel || sel.value === cur) clearPreview(); return; }
          smpSel.classList.add('sel');
          var k = smpSel.getAttribute('data-k'), t = routes[k], me = smpSel;
          if (t) drawPreview([t.preview]);
          else if (k.charAt(0) === 'e') fetch('summit_detail.php?id=' + SID + '&track_points=' + encodeURIComponent(k), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); }).then(function (d) { if (d.ok && smpSel === me) drawPreview(d.segs); }).catch(function () {});
        }
        // Edits by other users are listed by the page itself
        card.querySelectorAll('#gxShared .gx-smp-row').forEach(function (row) {
          row.querySelector('.gx-smp-pick').addEventListener('click', function () { pickRoute(row); });
        });
        function renderRoutes(d) {
          list.innerHTML = '';
          (d.routes || []).forEach(function (t) {
            var k = 's' + t.hdr; routes[k] = t;
            var inUse = t.hdr === CUR_HDR, linked = LINKED.indexOf(t.hdr) >= 0;
            var meta = [dist(t.km), climb(t.gain_m), t.callsign ? 'by ' + t.callsign : '', fmtDate(t.date)].filter(Boolean).join(' · ');
            var row = document.createElement('div');
            row.className = 'gx-smp-row'; row.setAttribute('data-k', k);
            row.innerHTML =
              '<button type="button" class="gx-smp-pick" aria-label="Show ' + esc(t.title || 'SOTA Maps route') + ' on the map">' +
                '<span class="gx-smp-t"><span>' + esc(t.name || t.title || 'SOTA Maps route') + '</span>' +
                  (inUse ? '<span class="gx-tag">In use</span>' : linked ? '<span class="gx-tag gx-tag-list">In your list</span>' : '') + '</span>' +
                '<span class="gx-smp-m" style="display:block;">' + esc(meta) + '</span>' +
                (t.notes ? '<span class="gx-smp-m" style="display:block;">' + esc(t.notes) + '</span>' : '') +
              '</button>' +
              '<div class="gx-smp-act">' +
                (inUse ? '<span class="gx-smp-m">This route is the track in use.</span>'
                       : '<form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" style="display:inline;"><input type="hidden" name="use_track" value="' + k + '"><button type="submit" class="btn btn-primary btn-sm">Use this route</button></form>') +
                '<a class="btn btn-ghost btn-sm" href="summit_detail.php?id=' + SID + '&track_download=' + k + '">Download</a>' +
              '</div>';
            row.querySelector('.gx-smp-pick').addEventListener('click', function () { pickRoute(row); });
            list.appendChild(row);
          });
          if (!list.children.length) list.innerHTML = '<div class="gx-smp-msg">' + (d.ok ? 'No routes on SOTA Maps for this summit yet.' : 'SOTA Maps could not be reached. Try again later, or upload a file below.') + '</div>';
          // Linked SOTA Maps routes show their real titles once the route list is in
          card.querySelectorAll('[data-hdr]').forEach(function (el) {
            var t = routes['s' + el.getAttribute('data-hdr')]; if (!t) return;
            var meta = ['SOTA Maps', t.callsign ? 'by ' + t.callsign : '', fmtDate(t.date), climb(t.gain_m), t.points + ' points'].filter(Boolean).join(' · ');
            if (el.getAttribute('data-named') !== '1') el.textContent = (t.title || 'SOTA Maps route') + ' · ' + dist(t.km);
            else meta += ' · ' + (t.title || '');
            if (el.tagName === 'OPTION') el.setAttribute('data-meta', meta);
            else document.getElementById('gxMeta').textContent = meta;
          });
          showMeta();
        }
        if (list) fetch('summit_detail.php?id=' + SID + '&track_routes=1', { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(renderRoutes)
          .catch(function () { list.innerHTML = '<div class="gx-smp-msg">SOTA Maps could not be reached. Try again later, or upload a file below.</div>'; });

        // "Route checked": the found route in use was checked, so the dashboard stops showing Verify
        var verBtn = document.getElementById('gxVerifyBtn');
        if (verBtn) verBtn.addEventListener('click', function () {
          verBtn.disabled = true;
          fetch('discovered_routes.php', { method: 'POST', credentials: 'same-origin',
                body: new URLSearchParams({ action: 'confirm', ref: <?= json_encode(strtoupper((string)$summit['sota_ref'])) ?>, summit_id: SID }) })
            .then(function (r) { return r.json(); })
            .then(function (j) {
              if (!j.ok) throw new Error(j.error);
              document.getElementById('gxVerify').innerHTML = '<span>Marked as checked. The dashboard no longer shows Verify for this summit.</span>';
            })
            .catch(function (e) { verBtn.disabled = false; verBtn.previousElementSibling.textContent = (e && e.message) || 'Could not save. Try again.'; });
        });

        // Auto-Discover: search for routes (find_routes.php, action=discover), then reload to show the top 3 above the map
        var autoBtn = document.getElementById('gxAutoBtn');
        if (autoBtn) {
          var STEPS = ['Searching the trails around the summit', 'Checking parking lots and trailheads nearby', 'Following each trail down to a road',
                       'Checking which roads a car can reach', 'Comparing the routes', 'Still searching: big mountains take longer'];
          autoBtn.addEventListener('click', function () {
            var run = document.getElementById('gxAutoRun'), err = document.getElementById('gxAutoErr'), t0 = Date.now();
            autoBtn.hidden = true; err.hidden = true; run.hidden = false;
            var svg = run.querySelector('svg');
            if (svg && window.matchMedia('(prefers-reduced-motion: reduce)').matches && svg.pauseAnimations) svg.pauseAnimations();
            var tick = setInterval(function () {
              var sec = Math.round((Date.now() - t0) / 1000);
              document.getElementById('gxAutoSec').textContent = sec;
              document.getElementById('gxAutoMsg').textContent = STEPS[Math.min(STEPS.length - 1, Math.floor(sec / 6))];
            }, 1000);
            fetch('find_routes.php', { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'discover', id: SID }) })
              .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Unexpected answer from the server (HTTP ' + r.status + ').' }; }); })
              .catch(function () { return { ok: false, error: 'The connection was lost during the search. Check your connection and try again.' }; })
              .then(function (j) {
                if (j.ok) {
                  document.getElementById('gxAutoMsg').textContent = j.status === 'none' ? 'No route found. Loading...' : 'Routes found. Loading...';
                  location.hash = 'dr-panel';
                  location.reload();
                  return;
                }
                clearInterval(tick);
                run.hidden = true; autoBtn.hidden = false;
                err.textContent = j.error || 'The search failed. Try again in a minute.';
                err.hidden = false;
              });
          });
        }
        // Opened from a Multi-Activate "!" (?discover=1): search at once if this summit was never searched, else show what was found
        if (new URLSearchParams(location.search).has('discover')) {
          if (autoBtn && <?= $gx_auto_st === null ? 'true' : 'false' ?>) autoBtn.click();
          if (!document.getElementById('dr-panel')) document.getElementById('gpx-card').scrollIntoView({ block: 'start' });
        }
        // If SOTA Maps has routes after all, "No GPX routes available" is not true: the summit just has none in use
        if (list && document.getElementById('gxAutoTitle')) {
          new MutationObserver(function () {
            if (list.querySelector('.gx-smp-row')) document.getElementById('gxAutoTitle').textContent = 'No GPX track in use yet';
          }).observe(list, { childList: true });
        }
      })();
      </script>

      <!-- Summit info -->
      <div class="card" style="margin-bottom:1rem;">
        <div style="font-size:0.72rem; font-weight:600; text-transform:uppercase; letter-spacing:0.08em; color:var(--ink-3); margin-bottom:0.875rem;">Summit Info</div>
        <div class="info-row">
          <span class="info-label">Elevation</span>
          <span class="info-val">
            <?php
              $elev_disp = convertElevation($summit['elevation_ft'], $user_units);
              echo number_format($elev_disp) . ' ' . getElevationUnit($user_units);
            ?>
          </span>
        </div>
        <div class="info-row">
          <span class="info-label">SOTA Points</span>
          <span class="info-val">
            <?= $summit['points'] ?> pts
            <?php if (!empty($summit['bonus_points']) && isWinterBonusSeasonActive($summit['latitude'])): ?>
                <span class="bonus-badge" data-tip="<?= htmlspecialchars(winterBonusSeasonText($summit['bonus_points'], $summit['latitude'])) ?>">+<?= $summit['bonus_points'] ?></span>
            <?php endif; ?>
          </span>
        </div>
        <div class="info-row">
          <span class="info-label">Coordinates</span>
          <span class="info-val" style="font-family:var(--font-mono); font-size:0.72rem;"><?= number_format((float)$summit['latitude'], 4) ?>°N, <?= number_format(abs((float)$summit['longitude']), 4) ?>°W</span>
        </div>
        <?php if ($distance_display_mi): ?>
        <div class="info-row">
          <span class="info-label">Distance (RT)</span>
          <span class="info-val"><?= number_format($distance_display_mi, 1) ?> <?= getDistanceUnit($user_units) ?> <span style="color:var(--ink-3); font-size:0.72rem;"><?= $distance_source ?></span></span>
        </div>
        <?php endif; ?>
        <?php if ($elevation_gain_display): ?>
        <div class="info-row">
          <span class="info-label">Elevation Gain</span>
          <span class="info-val"><?= number_format(convertElevation($elevation_gain_display, $user_units)) ?> <?= getElevationUnit($user_units) ?> <span style="color:var(--ink-3); font-size:0.72rem;"><?= $elevation_source ?></span></span>
        </div>
        <?php endif; ?>
        <div class="info-row">
          <span class="info-label">Added</span>
          <span class="info-val"><?= $summit['nominated_date'] ? date('M j, Y', strtotime($summit['nominated_date'])) : '—' ?></span>
        </div>
        <div class="info-row">
          <span class="info-label">Last Activated</span>
          <?php if ($last_global_activation && $last_global_activation['date']): ?>
            <span class="info-val">
              <span style="font-family:var(--font-mono); font-size:0.8rem;"><?= htmlspecialchars($last_global_activation['callsign']) ?></span>
              <span style="color:var(--ink-3); font-size:0.78rem; margin-left:0.3rem;"><?= gmdate('M j, Y', strtotime($last_global_activation['date'])) ?></span>
            </span>
          <?php else: ?>
            <span class="info-val">Never</span>
          <?php endif; ?>
        </div>
        <div class="info-row" style="border-bottom:none; padding-bottom:0;">
          <span class="info-label">By This Dashboard</span>
          <?php
            $last_group = $sota_member_activations[0] ?? null;
          ?>
          <?php if ($last_group && $last_group['date']): ?>
            <span class="info-val">
              <span style="font-family:var(--font-mono); font-size:0.8rem;"><?= htmlspecialchars($last_group['callsign']) ?></span>
              <span style="color:var(--ink-3); font-size:0.78rem; margin-left:0.3rem;"><?= gmdate('M j, Y', strtotime($last_group['date'])) ?></span>
            </span>
          <?php else: ?>
            <span class="info-val" style="color:var(--ink-4);">Never</span>
          <?php endif; ?>
        </div>
      </div>

    </div>
  </div>

  <!-- COMMUNITY NOTES -->
  <div id="community-notes" style="margin-top:1.5rem;">
    <div class="section-card">
    <?php if (!empty($summit['sota_ref'])): ?>
    <div class="adv-form-card" id="advisory-form">
      <div class="cn-section-head">
        <div class="cn-heading" style="margin:0; display:flex; align-items:center; gap:0.35rem;">
          <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
          Advisory Notices
        </div>
        <span class="cn-sub">A banner at the top of this summit, seen by everyone who opens it</span>
        <button type="button" class="btn btn-secondary btn-sm" id="advAddBtn" onclick="document.getElementById('advAddForm').style.display='block'; this.style.display='none'; document.getElementById('advMsg').focus();">+ Post an Advisory Notice</button>
      </div>
      <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" id="advAddForm" style="display:none; margin-top:0.25rem;">
        <div class="adv-levels" role="radiogroup" aria-label="Notice level">
          <?php foreach (advisory_levels() as $lk => $lv): ?>
          <label class="adv-level l-<?= $lk ?>">
            <input type="radio" name="advisory_level" value="<?= $lk ?>" required <?= $lk === 'caution' ? 'checked' : '' ?>>
            <span><?= htmlspecialchars($lv['label']) ?><small><?= htmlspecialchars($lv['hint']) ?></small></span>
          </label>
          <?php endforeach; ?>
        </div>
        <textarea class="form-textarea adv-msg-input" id="advMsg" name="advisory_message" rows="2" required maxlength="<?= ADVISORY_MAX_LEN ?>" placeholder="e.g. Summit is on private property, do not attempt. / Poison ivy all over the trail, wear long pants." style="font-size:0.9rem; resize:vertical;"></textarea>
        <div style="display:flex; gap:0.5rem; margin-top:0.5rem; justify-content:space-between; align-items:center; flex-wrap:wrap;">
          <span class="form-hint" style="margin:0;">Posted under your callsign. Only you can remove it later. Summit references (W6/CT-012), GPS coordinates and web addresses become links.</span>
          <span style="display:flex; gap:0.5rem;">
            <button type="button" class="btn btn-ghost btn-sm" onclick="document.getElementById('advAddForm').style.display='none'; document.getElementById('advAddBtn').style.display='';">Cancel</button>
            <button type="submit" name="add_advisory" value="1" class="btn btn-primary btn-sm">Save Advisory Notice</button>
          </span>
        </div>
      </form>
      <script>
      // Live "characters left" line under every Advisory Notice text box (new notice and Edit)
      document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('textarea.adv-msg-input').forEach(function (t) {
          const max = parseInt(t.getAttribute('maxlength'), 10) || <?= ADVISORY_MAX_LEN ?>;
          const c = document.createElement('div');
          c.className = 'adv-count';
          c.setAttribute('aria-live', 'polite');
          t.insertAdjacentElement('afterend', c);
          const upd = function () {
            const left = max - t.value.length;
            c.textContent = left + (left === 1 ? ' character left' : ' characters left') + ' (of ' + max + ')';
            c.classList.toggle('low', left <= 50 && left > 0);
            c.classList.toggle('none', left <= 0);
          };
          t.addEventListener('input', upd);
          if (t.form) t.form.addEventListener('reset', function () { setTimeout(upd, 0); });
          upd();
        });
      });
      </script>
      <?php if (!empty($advisories)): ?>
      <script>
      // Swap a notice in the list for its edit form (and back)
      function advEdit(id, open) {
        const f = document.getElementById('advEdit' + id);
        f.style.display = open ? 'block' : 'none';
        f.previousElementSibling.style.display = open ? 'none' : '';
        if (open) { const t = f.querySelector('textarea'); t.focus(); t.setSelectionRange(t.value.length, t.value.length); }
        else f.reset();
      }
      </script>
      <div class="adv-list">
        <?php foreach ($advisories as $adv):
            $can_remove = isAdminMode() || strcasecmp($adv['created_by'], $_SESSION['sota_callsign'] ?? '') === 0;
        ?>
        <div class="adv-item l-<?= htmlspecialchars($adv['level']) ?>">
          <div class="adv-item-body">
            <span class="adv-item-lvl"><?= htmlspecialchars(advisory_levels()[$adv['level']]['label'] ?? 'Notice') ?></span><?= advisory_message_html($db, $adv['message'], $_SESSION['sota_callsign'] ?? null) ?>
            <div class="adv-item-meta">Posted by <span style="font-family:var(--font-mono); font-weight:600;"><?= htmlspecialchars($adv['created_by']) ?></span> on <?= date('M j, Y', strtotime($adv['created_at'])) ?></div>
          </div>
          <?php if ($can_remove): ?>
          <div class="adv-item-actions">
            <button type="button" class="btn btn-secondary btn-sm" style="height:24px; padding:0 8px; font-size:0.72rem;" onclick="advEdit(<?= (int)$adv['id'] ?>, true)">Edit</button>
            <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" style="margin:0;" onsubmit="return confirm('Remove this Advisory Notice for everyone?');">
              <input type="hidden" name="advisory_id" value="<?= (int)$adv['id'] ?>">
              <button type="submit" name="remove_advisory" value="1" class="btn btn-danger btn-sm" style="height:24px; padding:0 8px; font-size:0.72rem;">Remove</button>
            </form>
          </div>
          <?php endif; ?>
        </div>
        <?php if ($can_remove): ?>
        <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" class="adv-edit l-<?= htmlspecialchars($adv['level']) ?>" id="advEdit<?= (int)$adv['id'] ?>" style="display:none;">
          <input type="hidden" name="advisory_id" value="<?= (int)$adv['id'] ?>">
          <div class="adv-levels" role="radiogroup" aria-label="Notice level">
            <?php foreach (advisory_levels() as $lk => $lv): ?>
            <label class="adv-level l-<?= $lk ?>">
              <input type="radio" name="advisory_level" value="<?= $lk ?>" required <?= $lk === $adv['level'] ? 'checked' : '' ?>>
              <span><?= htmlspecialchars($lv['label']) ?><small><?= htmlspecialchars($lv['hint']) ?></small></span>
            </label>
            <?php endforeach; ?>
          </div>
          <textarea class="form-textarea adv-msg-input" name="advisory_message" rows="2" required maxlength="<?= ADVISORY_MAX_LEN ?>" style="font-size:0.9rem; resize:vertical;"><?= htmlspecialchars($adv['message']) ?></textarea>
          <div style="display:flex; gap:0.5rem; margin-top:0.5rem; justify-content:flex-end;">
            <button type="button" class="btn btn-ghost btn-sm" onclick="advEdit(<?= (int)$adv['id'] ?>, false)">Cancel</button>
            <button type="submit" name="edit_advisory" value="1" class="btn btn-primary btn-sm">Save Changes</button>
          </div>
        </form>
        <?php endif; ?>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <div class="cn-private" style="margin:0 0 1rem;">
      <div class="cn-section-head">
        <div class="cn-heading" style="margin:0; display:flex; align-items:center; gap:0.35rem;">
          <svg width="11" height="11" viewBox="0 0 12 12" fill="none"><path d="M10 4H9V3a3 3 0 0 0-6 0v1H2a1 1 0 0 0-1 1v6a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1V5a1 1 0 0 0-1-1zM6 8.5a1 1 0 1 1 0-2 1 1 0 0 1 0 2zM7.5 4h-3V3a1.5 1.5 0 0 1 3 0v1z" fill="currentColor"/></svg>
          Your private notes
        </div>
        <span class="cn-sub">Visible to you and others on your dashboards</span>
        <button type="button" class="btn btn-secondary btn-sm" id="cnAddBtn" onclick="document.getElementById('cnAddForm').style.display='block'; this.style.display='none'; document.getElementById('cnNoteText').focus();">+ Add a private note</button>
      </div>

      <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" id="cnAddForm" style="display:none; margin-bottom:0.875rem;">
        <textarea class="form-textarea" id="cnNoteText" name="note" rows="3" required placeholder="Add a note about access, parking, trail conditions..." style="font-size:0.875rem; resize:vertical;"></textarea>
        <div style="display:flex; gap:0.5rem; margin-top:0.5rem; justify-content:flex-end;">
          <button type="button" class="btn btn-ghost btn-sm" onclick="document.getElementById('cnAddForm').style.display='none'; document.getElementById('cnAddBtn').style.display='';">Cancel</button>
          <button type="submit" name="add_note" class="btn btn-primary btn-sm">Save private note</button>
        </div>
      </form>

      <?php if (!empty($notes)): ?>
        <?php foreach ($notes as $note):
            $is_own_group = ($note['planning_group_id'] === null || $note['planning_group_id'] == $current_group['id']);
            $can_delete   = $is_own_group || ($note['user_callsign'] === $_SESSION['sota_callsign']);
            $from_other   = !$is_own_group && !empty($note['group_name']);
        ?>
          <div class="note-item">
            <?php if (!empty($note['is_public'])): ?>
              <div style="margin-bottom:4px;">
                <span class="tag tag-accent">Shared earlier</span>
                <?php if ($from_other): ?>
                  <span style="font-size:0.7rem; color:var(--ink-3); margin-left:4px;">from <?= htmlspecialchars($note['group_name']) ?></span>
                <?php endif; ?>
              </div>
            <?php endif; ?>
            <div class="note-text"><?= nl2br(htmlspecialchars($note['note'])) ?></div>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-top:4px;">
              <span class="note-meta">
                <?php if (!empty($note['user_callsign'])): ?>
                  <span style="font-family:var(--font-mono); font-weight:600;"><?= htmlspecialchars($note['user_callsign']) ?></span>
                  &middot;
                <?php endif; ?>
                <?= date('M j, Y g:ia', strtotime($note['created_at'])) ?>
              </span>
              <?php if ($can_delete): ?>
              <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" style="margin:0;" onsubmit="return confirm('Delete this note?');">
                <input type="hidden" name="note_id" value="<?= $note['id'] ?>">
                <button type="submit" name="delete_note" class="btn btn-danger btn-sm" style="height:24px; padding:0 8px; font-size:0.72rem;">Delete</button>
              </form>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      <?php else: ?>
        <p style="color:var(--ink-3); font-size:0.85rem;">No private notes yet.</p>
      <?php endif; ?>
    </div>

    <details class="cn-box">
      <summary class="cn-summary">
        <span class="section-title" style="margin:0; display:flex; align-items:center; gap:0.5rem; flex-wrap:wrap;">
          Community Notes
          <span style="font-size:0.7rem; font-weight:500; color:var(--ink-3); background:var(--bg-2); border:1px solid var(--border); border-radius:var(--r-sm); padding:0.1rem 0.45rem; white-space:nowrap;">Articles and links from other users</span>
        </span>
        <span style="display:inline-flex; align-items:center; gap:0.6rem;">
          <span id="cnCount" style="font-size:0.78rem; color:var(--ink-3);"></span>
          <svg class="cn-chevron" width="12" height="8" viewBox="0 0 10 6" fill="none"><path d="M1 1l4 4 4-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
        </span>
      </summary>

      <div style="margin-top:1.25rem;">
        <?php if (!empty($summit['sota_ref'])): ?>
        <div class="cn-section-head">
          <div class="cn-heading" style="margin:0;">Public articles and links</div>
          <a class="btn btn-secondary btn-sm" href="https://www.sotadata.org.uk/en/summits/article/new/<?= htmlspecialchars($summit['sota_ref']) ?>" target="_blank" rel="noopener noreferrer">+ Post an article on SOTA &#8599;</a>
        </div>
        <div id="sotaResourcesBody"><p style="color:var(--ink-3); font-size:0.875rem;">Loading articles and links...</p></div>
        <?php endif; ?>
      </div>
    </details>
    </div>
  </div>

  <!-- PLANNED ACTIVATIONS -->
  <div id="planned-activations" style="margin-top:0;">
    <div class="section-card">
      <div class="section-title" style="display:flex; align-items:center; gap:0.5rem; flex-wrap:wrap;">
        Planned Activations
        <span style="font-size:0.7rem; font-weight:500; color:var(--ink-3); background:var(--bg-2); border:1px solid var(--border); border-radius:var(--r-sm); padding:0.1rem 0.45rem; white-space:nowrap;">This dashboard</span>
      </div>

      <?php if (!empty($planned_activations_list)): ?>
        <?php foreach ($planned_activations_list as $pa):
          $invite_url = invite_url($db, $pa['id']);
        ?>
          <div style="background:var(--bg-2); border:1px solid var(--border); border-radius:var(--r-md); margin-bottom:0.625rem; overflow:hidden;">
            <div style="display:flex; justify-content:space-between; align-items:flex-start; padding:0.875rem; gap:1rem; flex-wrap:wrap;">
              <div>
                <div style="font-size:0.9rem; font-weight:600; color:var(--ink);"><?= date('D, M j, Y', strtotime($pa['planned_date'])) ?></div>
                <div style="font-size:0.8rem; color:var(--ink-3); margin-top:3px;">
                  Hike: <?= date('g:i A', strtotime($pa['hike_start_time'])) ?>
                  &middot; <?= $pa['activation_duration_min'] ?>m radio
                  &middot; <span style="font-family:var(--font-mono);"><?= htmlspecialchars($pa['callsigns']) ?></span>
                </div>
                <?php if ($pa['invitation_message']): ?>
                  <div style="font-size:0.78rem; color:var(--ink-2); margin-top:4px; font-style:italic;">"<?= htmlspecialchars(substr($pa['invitation_message'], 0, 100)) ?><?= strlen($pa['invitation_message']) > 100 ? '…' : '' ?>"</div>
                <?php endif; ?>
                <div style="display:flex; gap:0.5rem; margin-top:0.625rem; flex-wrap:wrap;">
                  <a href="<?= htmlspecialchars($invite_url) ?>" target="_blank" class="btn btn-accent btn-sm">View Invite</a>
                  <button type="button" onclick="copyInviteLink('<?= htmlspecialchars($invite_url, ENT_QUOTES) ?>')" class="btn btn-ghost btn-sm">Copy Link</button>
                  <a href="<?= htmlspecialchars(invite_ics_href($db, $pa['id'])) ?>" class="btn btn-ghost btn-sm">Add to Calendar</a>
                  <button type="button" onclick="togglePaEdit(<?= $pa['id'] ?>)" class="btn btn-ghost btn-sm">Edit</button>
                </div>
              </div>
              <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" style="margin:0; flex-shrink:0;" onsubmit="return confirm('Remove this planned activation?');">
                <input type="hidden" name="planned_activation_id" value="<?= $pa['id'] ?>">
                <button type="submit" name="delete_planned_activation" class="btn btn-danger btn-sm">×</button>
              </form>
            </div>

            <!-- Inline edit form -->
            <div id="pa-edit-<?= $pa['id'] ?>" style="display:none; padding:0.875rem; border-top:1px solid var(--border); background:var(--surface);">
              <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>">
                <input type="hidden" name="planned_activation_id" value="<?= $pa['id'] ?>">
                <div class="field-row-2" style="margin-bottom:0.75rem;">
                  <div class="form-group" style="margin:0;">
                    <label class="form-label">Date</label>
                    <input type="date" name="planned_date" class="form-input" required value="<?= htmlspecialchars($pa['planned_date']) ?>">
                  </div>
                  <div class="form-group" style="margin:0;">
                    <label class="form-label">Hike Start Time</label>
                    <input type="time" name="hike_start_time" class="form-input" value="<?= htmlspecialchars(substr($pa['hike_start_time'], 0, 5)) ?>">
                  </div>
                </div>
                <div class="form-group">
                  <label class="form-label">Callsigns</label>
                  <input type="text" name="planned_callsigns" class="form-input" required value="<?= htmlspecialchars($pa['callsigns']) ?>">
                </div>
                <div class="field-row-2" style="margin-bottom:0.75rem;">
                  <div class="form-group" style="margin:0;">
                    <label class="form-label">Activation Duration (min)</label>
                    <input type="number" name="activation_duration_min" class="form-input" min="15" max="480" required value="<?= (int)$pa['activation_duration_min'] ?>">
                  </div>
                  <div class="form-group" style="margin:0;">
                    <label class="form-label">Live GPS Location Sharable Link (optional)</label>
                    <input type="url" name="location_link" class="form-input" value="<?= htmlspecialchars($pa['location_link'] ?? '') ?>">
                  </div>
                </div>
                <div class="form-group">
                  <label class="form-label">Message for Guests (optional)</label>
                  <textarea name="invitation_message" class="form-textarea" rows="3"><?= htmlspecialchars($pa['invitation_message'] ?? '') ?></textarea>
                </div>
                <div class="form-group">
                  <label class="form-label">Parking &amp; Travel Notes (optional)</label>
                  <textarea name="travel_notes" class="form-textarea" rows="2"><?= htmlspecialchars($pa['travel_notes'] ?? '') ?></textarea>
                </div>
                <div style="display:flex; gap:0.5rem;">
                  <button type="submit" name="edit_planned_activation" class="btn btn-primary btn-sm">Save Changes</button>
                  <button type="button" onclick="togglePaEdit(<?= $pa['id'] ?>)" class="btn btn-ghost btn-sm">Cancel</button>
                </div>
              </form>
            </div>
          </div>
        <?php endforeach; ?>
        <div style="height:0.75rem;"></div>
      <?php endif; ?>

      <?php
        $sw_voted = false; $sw_votes = 0;
        try {
            $sw_votes = (int)$db->query("SELECT COUNT(*) FROM feature_votes WHERE feature_key = 'sotawatch_posting'")->fetchColumn();
            $sw_st = $db->prepare("SELECT 1 FROM feature_votes WHERE feature_key = 'sotawatch_posting' AND callsign = ?");
            $sw_st->execute([getCurrentCallsign()]);
            $sw_voted = (bool)$sw_st->fetchColumn();
        } catch (PDOException $e) { /* table not created yet */ }
      ?>
      <style>
        .sw-vote-btn { display:inline-flex; align-items:center; gap:0.4rem; height:30px; padding:0 0.75rem; border-radius:100px; border:1px dashed var(--border-2); background:transparent; color:var(--ink-4); font-family:var(--font-sans); font-size:0.775rem; font-weight:500; cursor:pointer; opacity:0.75; transition:all 0.15s; }
        .sw-vote-btn:hover { opacity:1; color:var(--accent); border-color:var(--accent-border); background:var(--accent-bg); }
        .sw-vote-btn.voted { opacity:1; border-style:solid; color:var(--accent-2); border-color:var(--accent-border); background:var(--accent-bg); }
        .sw-vote-btn.voted svg { fill:currentColor; }
      </style>
      <script>
      document.addEventListener('DOMContentLoaded', function () {
        var btn = document.getElementById('swVoteBtn'), label = document.getElementById('swVoteLabel');
        if (!btn) return;
        btn.addEventListener('click', function (e) {
          e.preventDefault(); e.stopPropagation();
          var voting = !btn.classList.contains('voted');
          var fd = new FormData();
          fd.append('feature', 'sotawatch_posting');
          fd.append('action', voting ? 'vote' : 'unvote');
          fetch('vote_feature.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
              if (!d.ok) return;
              btn.classList.toggle('voted', voting);
              btn.setAttribute('aria-pressed', voting ? 'true' : 'false');
              label.textContent = voting ? 'Thanks, you voted for this' : 'Vote for this feature';
            });
        });
      });
      </script>

      <details>
        <summary style="cursor:not-allowed; font-size:0.875rem; font-weight:600; color:var(--ink-3); margin-bottom:0.875rem; display:inline-flex; align-items:center; gap:0.5rem;">
          + Post an Alert to SOTAwatch
          <span style="font-size:0.65rem; font-weight:600; color:var(--orange); background:var(--orange-bg); border-radius:20px; padding:0.15rem 0.55rem; text-transform:uppercase; letter-spacing:0.05em;">Coming Soon</span>
          <button type="button" title="Want to post alerts and spots to SOTAwatch from here? Vote so we can prioritize it." id="swVoteBtn" class="sw-vote-btn<?= $sw_voted ? ' voted' : '' ?>" aria-pressed="<?= $sw_voted ? 'true' : 'false' ?>">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 10v12"/><path d="M15 5.88 14 10h5.83a2 2 0 0 1 1.92 2.56l-2.33 8A2 2 0 0 1 17.5 22H4a2 2 0 0 1-2-2v-8a2 2 0 0 1 2-2h2.76a2 2 0 0 0 1.79-1.11L12 2a3.13 3.13 0 0 1 3 3.88Z"/></svg>
          <span id="swVoteLabel"><?= $sw_voted ? 'Thanks, you voted for this' : 'Vote for this feature' ?></span>
        </button>
        </summary>
        <div style="background:var(--accent-bg); border:1px solid var(--accent-border); border-radius:var(--r-md); padding:0.7rem 0.875rem; margin-bottom:1rem; font-size:0.8rem; color:var(--accent-2); line-height:1.5;">
          <strong>Note:</strong> Posting alerts directly to SOTAwatch from SOTAplanner isn't live yet, we're waiting on write access from the SOTA team. These fields are a preview of what will be here.
        </div>
        <fieldset disabled style="border:none; padding:0; margin:0; opacity:0.55;">
          <div class="field-row-2" style="margin-bottom:1rem;">
            <div class="form-group" style="margin:0;">
              <label class="form-label">Activating Callsign</label>
              <input type="text" class="form-input" placeholder="KI6CR/P">
            </div>
            <div class="form-group" style="margin:0;">
              <label class="form-label">Poster Callsign</label>
              <input type="text" class="form-input" value="<?= htmlspecialchars(getCurrentCallsign()) ?>">
            </div>
          </div>
          <div class="field-row-2" style="margin-bottom:1rem;">
            <div class="form-group" style="margin:0;">
              <label class="form-label">Activation Date</label>
              <input type="date" class="form-input" value="<?= date('Y-m-d', strtotime('+7 days')) ?>">
            </div>
            <div class="form-group" style="margin:0;">
              <label class="form-label">Time (UTC)</label>
              <input type="time" class="form-input" value="14:00">
            </div>
          </div>
          <div class="form-group">
            <label class="form-label">Frequency &amp; Mode</label>
            <input type="text" class="form-input" placeholder="14.285-SSB, 7.032-CW" maxlength="40">
            <div class="form-hint">Combine each frequency and mode, comma-separated. Max 40 characters.</div>
          </div>
          <div class="form-group">
            <label class="form-label">Comments (optional)</label>
            <textarea class="form-textarea" rows="2" placeholder="CQ SOTA"></textarea>
          </div>
          <button type="button" class="btn btn-primary" disabled>Post Alert to SOTAwatch</button>
        </fieldset>
      </details>

      <details id="create-invite-details" style="margin-top:0.875rem; scroll-margin-top:72px;">
        <summary style="cursor:pointer; font-size:0.875rem; font-weight:600; color:var(--accent); margin-bottom:0.875rem; display:inline-flex; align-items:center; gap:0.4rem;">
          + Create an Invite to This Activation
        </summary>
        <div style="background:var(--accent-bg); border:1px solid var(--accent-border); border-radius:var(--r-md); padding:0.7rem 0.875rem; margin-bottom:1rem; font-size:0.8rem; color:var(--accent-2); line-height:1.5;">
          <strong>Note:</strong> This creates a shareable invite page for your own planning and guests, it doesn't post anything to SOTAwatch.
        </div>
        <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" style="margin-top:0;">
          <div class="field-row-2" style="margin-bottom:1rem;">
            <div class="form-group" style="margin:0;">
              <label class="form-label">Date</label>
              <input type="date" name="planned_date" class="form-input" required value="<?= date('Y-m-d', strtotime('+7 days')) ?>">
            </div>
            <div class="form-group" style="margin:0;">
              <label class="form-label">Hike Start Time</label>
              <input type="time" name="hike_start_time" class="form-input" value="07:00">
            </div>
          </div>
          <div class="form-group">
            <label class="form-label">Callsigns</label>
            <input type="text" name="planned_callsigns" class="form-input" placeholder="KI6CR/P, W6XX" required>
          </div>
          <div class="field-row-2" style="margin-bottom:1rem;">
            <div class="form-group" style="margin:0;">
              <label class="form-label">Activation Duration (min)</label>
              <input type="number" name="activation_duration_min" class="form-input" value="60" min="15" max="480" required>
            </div>
            <div class="form-group" style="margin:0;">
              <label class="form-label">Location Link (optional)</label>
              <input type="url" name="location_link" class="form-input" placeholder="https://...">
            </div>
          </div>
          <div class="form-group">
            <label class="form-label">Message for Guests (optional)</label>
            <textarea name="invitation_message" class="form-textarea" rows="3" placeholder="Join us for a SOTA activation!"></textarea>
          </div>
          <div class="form-group">
            <label class="form-label">Parking &amp; Travel Notes (optional)</label>
            <textarea name="travel_notes" class="form-textarea" rows="2" placeholder="Parking details, carpooling info..."></textarea>
          </div>
          <button type="submit" name="add_planned_activation" class="btn btn-primary">Create Invite</button>
        </form>
      </details>
    </div>
  </div>

  <!-- SOTAWATCH ALERTS -->
  <?php if (!empty($summit['sota_ref'])): ?>
  <div style="margin-top:1rem; margin-bottom:1rem;">
    <div class="section-card">
      <div class="section-title" style="display:flex; align-items:center; gap:0.5rem; flex-wrap:wrap;">
        SOTAwatch Alerts
        <span style="font-size:0.7rem; font-weight:500; color:var(--ink-3); background:var(--bg-2); border:1px solid var(--border); border-radius:var(--r-sm); padding:0.1rem 0.45rem; white-space:nowrap;">Community wide</span>
      </div>
      <div id="sotaAlertsBody">
      <?php if (!empty($sota_alerts)): ?>
        <div style="overflow-x:auto;">
          <table class="mini-table">
            <thead>
              <tr>
                <th>Date &amp; Time (your local time)</th>
                <th>Callsign</th>
                <th>Frequency / Mode</th>
                <th>Notes</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($sota_alerts as $al): ?>
                <tr>
                  <td style="white-space:nowrap; font-weight:500; color:var(--ink);">
                    <span class="alert-local-date" data-ts="<?= (int)strtotime($al['dateActivated']) ?>"><?= date('M j, Y', strtotime($al['dateActivated'])) ?></span>
                    <span class="alert-local-time" data-ts="<?= (int)strtotime($al['dateActivated']) ?>" style="color:var(--ink-3); font-size:0.78rem; display:block;"><?= gmdate('g:i A', strtotime($al['dateActivated'])) ?> UTC</span>
                  </td>
                  <td style="font-family:var(--font-mono); font-size:0.82rem; font-weight:600; color:var(--ink);">
                    <?= htmlspecialchars($al['activatingCallsign']) ?>
                    <?php if (!empty($al['activatorName'])): ?>
                      <span style="display:block; font-family:var(--font-sans); font-size:0.72rem; font-weight:400; color:var(--ink-3);"><?= htmlspecialchars($al['activatorName']) ?></span>
                    <?php endif; ?>
                  </td>
                  <td style="font-size:0.78rem; color:var(--ink-2);"><?= htmlspecialchars($al['frequency'] ?? '—') ?></td>
                  <td style="font-size:0.78rem; color:var(--ink-2);"><?= htmlspecialchars($al['comments'] ?? '') ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <p style="font-size:0.75rem; color:var(--ink-4); margin-top:0.75rem;">From SOTAwatch</p>
      <?php else: ?>
        <p style="color:var(--ink-3); font-size:0.875rem;">No upcoming activations posted on SOTAwatch for this summit.</p>
      <?php endif; ?>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <!-- ACTIVATION HISTORY -->
  <?php if (!empty($summit['sota_ref']) && $current_group): ?>
  <div style="margin-bottom:1rem;">
    <div class="section-card">
      <div class="section-title" style="display:flex; align-items:center; gap:0.5rem; flex-wrap:wrap;">
        Activation History
        <span style="font-size:0.7rem; font-weight:500; color:var(--ink-3); background:var(--bg-2); border:1px solid var(--border); border-radius:var(--r-sm); padding:0.1rem 0.45rem; white-space:nowrap;">Dashboard members only</span>
      </div>
      <?php if (!empty($sota_member_activations)): ?>
        <div style="overflow-x:auto;">
          <table class="mini-table">
            <thead>
              <tr>
                <th>Date</th>
                <th>Callsign</th>
                <th style="text-align:right;">QSOs</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($sota_member_activations as $sa): ?>
                <tr>
                  <td style="white-space:nowrap; font-weight:500; color:var(--ink);"><?= gmdate('M j, Y', strtotime($sa['date'])) ?></td>
                  <td style="font-family:var(--font-mono); font-size:0.78rem; color:var(--ink);"><?= htmlspecialchars($sa['callsign']) ?></td>
                  <td style="text-align:right; font-weight:600; color:var(--green);"><?= $sa['qsos'] ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <p style="font-size:0.75rem; color:var(--ink-4); margin-top:0.75rem;">
          Pulled from the SOTA database · refreshed every 24 hours
        </p>
      <?php elseif ($sota_member_activations === [] && !empty($summit['sota_ref'])): ?>
        <p style="color:var(--ink-3); font-size:0.875rem;">No activations by any dashboard members on record for this summit.</p>
      <?php else: ?>
        <p style="color:var(--ink-3); font-size:0.875rem;">Could not reach the SOTA API.</p>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <!-- CHANGE LOG -->
  <?php $change_log = summit_log_fetch($db, $summit_id, 100); ?>
  <?php if ($change_log !== null): ?>
  <div style="margin-top:1rem;">
    <details class="cl-box">
      <summary style="cursor:pointer; font-size:0.78rem; color:var(--ink-4); display:inline-flex; align-items:center; gap:0.35rem;">
        Change log<?= $change_log ? ' (' . count($change_log) . (count($change_log) >= 100 ? '+' : '') . ')' : '' ?>
      </summary>
      <div class="card" style="margin-top:0.75rem; padding:0;">
        <?php if (!$change_log): ?>
          <p style="padding:1rem 1.25rem; color:var(--ink-3); font-size:0.85rem;">No changes recorded yet. Edits made from now on will appear here.</p>
        <?php else: ?>
        <div style="overflow-x:auto;">
        <table class="cl-table">
          <thead><tr><th>When</th><th>Callsign</th><th>What</th><th>Was</th><th>Now</th></tr></thead>
          <tbody>
          <?php foreach ($change_log as $cl): ?>
            <tr>
              <td style="white-space:nowrap;"><?= htmlspecialchars(date('M j, Y g:i A', strtotime($cl['created_at']))) ?></td>
              <td style="font-family:var(--font-mono); font-weight:600;"><?= htmlspecialchars($cl['callsign']) ?></td>
              <td><?= htmlspecialchars($cl['field_label']) ?></td>
              <td class="cl-val"><?= ($cl['old_value'] === null || $cl['old_value'] === '') ? '<span class="cl-empty">empty</span>' : htmlspecialchars($cl['old_value']) ?></td>
              <td class="cl-val"><?= ($cl['new_value'] === null || $cl['new_value'] === '') ? '<span class="cl-empty">empty</span>' : htmlspecialchars($cl['new_value']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
        <?php endif; ?>
      </div>
    </details>
  </div>
  <?php endif; ?>

  <!-- DANGER ZONE -->
  <div style="margin-top:1rem; margin-bottom:1rem;">
    <details>
      <summary style="cursor:pointer; font-size:0.78rem; color:var(--ink-4); display:inline-flex; align-items:center; gap:0.35rem;">
        Danger zone
      </summary>
      <div style="margin-top:0.75rem; padding:1rem; background:var(--red-bg); border:1px solid #e8baba; border-radius:var(--r-md);">
        <div style="font-size:0.875rem; color:var(--red); font-weight:500; margin-bottom:0.75rem;">This will permanently remove this summit from your planning list.</div>
        <form method="POST" action="summit_detail.php?id=<?= (int)$summit['id'] ?>" onsubmit="return confirm('Remove this summit? This cannot be undone.');">
          <button type="submit" name="delete_summit" class="btn btn-danger">Remove Summit</button>
        </form>
      </div>
    </details>
  </div>

</div><!-- .page -->

<?php site_footer(); ?>

<script>
// ── Reset trailhead ─────────────────────────────────────────────────────────
function resetTrailhead() {
  if (!confirm('Clear the saved starting point coordinates?')) return;
  const f = document.createElement('form');
  f.method = 'POST';
  f.action = window.location.href;
  const i = document.createElement('input');
  i.type = 'hidden'; i.name = 'reset_trailhead'; i.value = '1';
  f.appendChild(i);
  document.body.appendChild(f);
  f.submit();
}

// ── Geocoder ────────────────────────────────────────────────────────────────
function geocodeAddress() {
  const address = document.getElementById('geocode_address').value.trim();
  if (!address) { alert('Please enter an address or coordinates'); return; }
  const form = document.getElementById('main-edit-form');
  const g = document.createElement('input'); g.type = 'hidden'; g.name = 'geocode_address'; g.value = '1'; form.appendChild(g);
  const a = document.createElement('input'); a.type = 'hidden'; a.name = 'trailhead_address'; a.value = address; form.appendChild(a);
  form.submit();
}

// ── Copy invite link ────────────────────────────────────────────────────────
// "Create Invite" at the top of the page jumps here: open the invite form so it is ready to fill in
function openCreateInvite() {
  var d = document.getElementById('create-invite-details');
  if (!d) return;
  d.open = true;
  setTimeout(function () { d.scrollIntoView({ behavior: 'smooth', block: 'start' }); }, 50);
}
if (window.location.hash === '#planned-activations') openCreateInvite();
window.addEventListener('hashchange', function () { if (window.location.hash === '#planned-activations') openCreateInvite(); });

function togglePaEdit(id) {
  var el = document.getElementById('pa-edit-' + id);
  el.style.display = el.style.display === 'none' ? 'block' : 'none';
}

function copyInviteLink(url) {
  if (navigator.clipboard) {
    navigator.clipboard.writeText(url).then(() => { alert('Link copied to clipboard!'); });
  } else {
    prompt('Copy this link:', url);
  }
}

// ── Leaflet map ─────────────────────────────────────────────────────────────
const sumLat  = <?= (float)$summit['latitude'] ?>;
const sumLng  = <?= (float)$summit['longitude'] ?>;
const trailLat = <?= $summit['trailhead_lat'] ? (float)$summit['trailhead_lat'] : 'null' ?>;
const trailLng = <?= $summit['trailhead_lng'] ? (float)$summit['trailhead_lng'] : 'null' ?>;

const map = L.map('summit-map').setView([sumLat, sumLng], 13);
window.summitMap = map;   // used by plug-in layers such as the discovered routes (dr_ui.js)

// ── Advisory Notice pins: red numbered pins for coordinates found in the notices ──
const advPins = <?= json_encode($adv_pins ?? []) ?>;
const advPinMarkers = [];
if (advPins.length) {
  // Same colours as the banners: Do not attempt red, Caution amber (dark number), Tip blue
  const advPinStyle = { danger: { fill: '#C03030', text: '#fff', label: 'Do not attempt' },
                        caution: { fill: '#F2A93B', text: '#1C1B19', label: 'Caution' },
                        tip: { fill: '#2B5CA0', text: '#fff', label: 'Tip' } };
  advPins.forEach(function (p, i) {
    const n = i + 1;
    const st = advPinStyle[p.level] || advPinStyle.tip;
    const icon = L.divIcon({
      className: 'adv-map-pin',
      html: '<svg width="30" height="40" viewBox="0 0 30 40"><path d="M15 1C7.3 1 1 7.2 1 14.9 1 25.3 15 39 15 39s14-13.7 14-24.1C29 7.2 22.7 1 15 1z" fill="' + st.fill + '" stroke="#fff" stroke-width="2"/>'
          + '<text x="15" y="19.5" text-anchor="middle" font-family="DM Sans, system-ui, sans-serif" font-size="13" font-weight="700" fill="' + st.text + '">' + n + '</text></svg>',
      iconSize: [30, 40], iconAnchor: [15, 39], popupAnchor: [0, -34]
    });
    const q = p.lat + ',' + p.lng;
    const m = L.marker([p.lat, p.lng], { icon: icon, zIndexOffset: 1000, title: 'Pin ' + n })
      .addTo(map)
      .bindTooltip('Pin ' + n + ' · ' + st.label, { direction: 'top', offset: [0, -36] })
      .bindPopup('<strong>Pin ' + n + '</strong> &middot; ' + st.label + ' (Advisory Notice)<br><span style="font-family:var(--font-mono);font-size:0.8rem;">' + q + '</span>'
          + '<br><a href="https://www.google.com/maps/search/?api=1&query=' + q + '" target="_blank" rel="noopener">Open in Google Maps &#8599;</a>');
    advPinMarkers.push(m);
  });
  // Map button: zoom out to show the summit and every advisory pin together
  const AdvPinCtl = L.Control.extend({
    options: { position: 'topleft' },
    onAdd: function () {
      const b = L.DomUtil.create('button', 'adv-pin-ctl');
      b.type = 'button';
      b.innerHTML = '<svg width="12" height="12" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a7 7 0 0 0-7 7c0 5.25 7 13 7 13s7-7.75 7-13a7 7 0 0 0-7-7z" fill="#4A4844"/><circle cx="12" cy="9" r="2.6" fill="#fff"/></svg> Advisory pins (' + advPins.length + ')';
      b.title = 'Zoom to show the summit and all Advisory Notice pins';
      L.DomEvent.disableClickPropagation(b);
      L.DomEvent.on(b, 'click', advPinsFit);
      return b;
    }
  });
  map.addControl(new AdvPinCtl());
}
function advPinsFit() {
  const pts = advPins.map(function (p) { return [p.lat, p.lng]; });
  pts.push([sumLat, sumLng]);
  map.fitBounds(L.latLngBounds(pts), { padding: [50, 50], maxZoom: 15 });
}
// Banner badge click: scroll to the map, centre on that pin and open its popup
function advPinFocus(n) {
  const m = advPinMarkers[n - 1];
  if (!m) return;
  document.getElementById('summit-map').scrollIntoView({ behavior: 'smooth', block: 'center' });
  setTimeout(function () { map.setView(m.getLatLng(), Math.max(map.getZoom(), 14)); m.openPopup(); }, 350);
}

const baseLayers = {
  street: L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '© <a href="https://openstreetmap.org">OpenStreetMap</a>', maxZoom: 19 }),
  topo:   L.tileLayer('https://{s}.tile.opentopomap.org/{z}/{x}/{y}.png',   { attribution: '© <a href="https://opentopomap.org">OpenTopoMap</a>',      maxZoom: 17 }),
  satellite: L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { attribution: '© Esri', maxZoom: 19 })
};
let activeBase = 'street';
baseLayers.street.addTo(map);

// Expand button as a Leaflet control so it renders above map tiles in all browsers
const EXPAND_ICON   = '<svg width="14" height="14" viewBox="0 0 14 14" fill="none"><path d="M1 5V1h4M9 1h4v4M13 9v4H9M5 13H1V9" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
const COLLAPSE_ICON = '<svg width="14" height="14" viewBox="0 0 14 14" fill="none"><path d="M5 1v4H1M13 5V1H9M9 13v-4h4M1 9v4h4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
const ExpandControl = L.Control.extend({
  onAdd: function() {
    const btn = L.DomUtil.create('button', 'btn-map-expand');
    btn.id = 'btn-map-expand';
    btn.type = 'button';
    btn.title = 'Expand map';
    btn.innerHTML = EXPAND_ICON;
    L.DomEvent.on(btn, 'click', L.DomEvent.stopPropagation);
    L.DomEvent.on(btn, 'click', function() { toggleMapExpand(); });
    return btn;
  }
});
new ExpandControl({ position: 'topright' }).addTo(map);
let gpxPolyline = null, activationZoneLayer = null;

function switchBase(name) {
  if (name === activeBase) return;
  map.removeLayer(baseLayers[activeBase]);
  baseLayers[name].addTo(map);
  if (gpxPolyline) gpxPolyline.bringToFront();
  if (activationZoneLayer) activationZoneLayer.bringToFront();
  activeBase = name;
  ['street','topo','satellite'].forEach(n => {
    const b = document.getElementById('btn-base-' + n);
    if (!b) return;
    b.className = 'btn btn-sm ' + (n === name ? 'btn-map-active' : 'btn-secondary');
  });
}

// Summit marker
L.circleMarker([sumLat, sumLng], { radius: 7, color: '#C03030', fillColor: '#C03030', fillOpacity: 0.9, weight: 2 })
  .bindPopup('<strong><?= htmlspecialchars(addslashes($summit['name'])) ?></strong><br><?= htmlspecialchars(addslashes($summit['sota_ref'] ?? '')) ?>')
  .addTo(map);

// Trailhead marker (kept in variable so right-click can replace it)
let trailheadMarker = null;
if (trailLat !== null && trailLng !== null) {
  trailheadMarker = L.circleMarker([trailLat, trailLng], { radius: 6, color: '#2D8653', fillColor: '#2D8653', fillOpacity: 0.9, weight: 2 })
    .bindPopup('Starting Point').addTo(map);
}

// ── Map expand toggle ────────────────────────────────────────────────────────
// Move backdrop and context menu to <body> so they're never inside a stacking context
document.body.appendChild(document.getElementById('map-backdrop'));
document.body.appendChild(document.getElementById('map-ctx-menu'));

let _mapWrapParent = null, _mapWrapNextSib = null;

function toggleMapExpand() {
  const wrap     = document.getElementById('map-wrap');
  const backdrop = document.getElementById('map-backdrop');
  const btn      = document.getElementById('btn-map-expand');
  const widget   = document.getElementById('float-widget');
  const expanded = wrap.classList.toggle('map-expanded');
  if (expanded) {
    _mapWrapParent  = wrap.parentNode;
    _mapWrapNextSib = wrap.nextSibling;
    document.body.appendChild(wrap);
    if (widget) widget.style.display = 'none';
  } else {
    if (_mapWrapParent) _mapWrapParent.insertBefore(wrap, _mapWrapNextSib);
    if (widget) widget.style.display = '';
  }
  backdrop.classList.toggle('active', expanded);
  if (btn) { btn.innerHTML = expanded ? COLLAPSE_ICON : EXPAND_ICON; btn.title = expanded ? 'Collapse map' : 'Expand map'; }
  setTimeout(() => map.invalidateSize(), 60);
}

document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') {
    if (document.getElementById('map-wrap').classList.contains('map-expanded')) toggleMapExpand();
    document.getElementById('map-ctx-menu').style.display = 'none';
  }
});

// ── Right-click context menu ──────────────────────────────────────────────────
let ctxLatLng = null;
const ctxMenu = document.getElementById('map-ctx-menu');

map.on('contextmenu', function(e) {
  e.originalEvent.preventDefault();
  ctxLatLng = e.latlng;
  const lat = parseFloat(e.latlng.lat.toFixed(6));
  const lng = parseFloat(e.latlng.lng.toFixed(6));
  document.getElementById('ctx-copy-coords').textContent = lat + ', ' + lng;
  const mapEl = document.getElementById('summit-map');
  const rect  = mapEl.getBoundingClientRect();
  const pt    = map.latLngToContainerPoint(e.latlng);
  // Position menu, keeping it within viewport
  const menuW = 200, menuH = 76;
  const left  = Math.min(rect.left + pt.x + 4, window.innerWidth  - menuW - 8);
  const top   = Math.min(rect.top  + pt.y + 4, window.innerHeight - menuH - 8);
  ctxMenu.style.left = left + 'px';
  ctxMenu.style.top  = top  + 'px';
  ctxMenu.style.display = 'block';
});

document.addEventListener('click', function() { ctxMenu.style.display = 'none'; });

// Copy summit reference to clipboard
function copySotaRef(el, ref) {
  navigator.clipboard.writeText(ref).then(function() {
    const tip = el.querySelector('.copied-tip');
    if (!tip) return;
    tip.classList.add('show');
    clearTimeout(el._copyTipTimer);
    el._copyTipTimer = setTimeout(function() { tip.classList.remove('show'); }, 1200);
  });
}

// Copy coordinates to clipboard
let _toastTimer = null;
document.getElementById('ctx-copy-coords').addEventListener('click', function() {
  const text = this.textContent;
  navigator.clipboard.writeText(text).then(function() {
    const toast = document.getElementById('coords-toast');
    toast.classList.add('show');
    clearTimeout(_toastTimer);
    _toastTimer = setTimeout(function() { toast.classList.remove('show'); }, 2000);
  });
});

document.getElementById('ctx-set-trailhead').addEventListener('click', function() {
  if (!ctxLatLng) return;
  ctxMenu.style.display = 'none';
  const lat = parseFloat(ctxLatLng.lat.toFixed(6));
  const lng = parseFloat(ctxLatLng.lng.toFixed(6));
  const coordStr = lat + ', ' + lng;

  // Move marker on map
  if (trailheadMarker) map.removeLayer(trailheadMarker);
  trailheadMarker = L.circleMarker([lat, lng], { radius: 6, color: '#2D8653', fillColor: '#2D8653', fillOpacity: 0.9, weight: 2 })
    .bindPopup('Starting Point').addTo(map);

  // Update the trailhead display section immediately, no page reload needed
  const setState   = document.getElementById('trailhead-set-state');
  const emptyState = document.getElementById('trailhead-empty-state');
  const coordDisp  = document.getElementById('trailhead-coords-display');
  const latHidden  = document.getElementById('trailhead-lat-hidden');
  const lngHidden  = document.getElementById('trailhead-lng-hidden');
  if (coordDisp)  coordDisp.textContent = coordStr;
  if (latHidden)  latHidden.value = lat;
  if (lngHidden)  lngHidden.value = lng;
  if (setState)   setState.style.display = 'block';
  if (emptyState) emptyState.style.display = 'none';

  // Sync all hidden inputs in other forms on the page (pipeline step forms)
  document.querySelectorAll('input[name="trailhead_lat"]').forEach(el => el.value = lat);
  document.querySelectorAll('input[name="trailhead_lng"]').forEach(el => el.value = lng);

  // Persist immediately via AJAX, no "Save Changes" needed
  const fd = new FormData();
  fd.append('set_trailhead', '1');
  fd.append('trailhead_lat', lat);
  fd.append('trailhead_lng', lng);
  fetch('summit_detail.php?id=<?= $summit_id ?>', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(d => {
      showMapToast(d.ok ? '✓ Starting point saved, no other save needed' : 'Error saving starting point');
      if (d.ok) showTravelRecalc();   // travel time was to the old starting point
    })
    .catch(() => showMapToast('Error saving starting point'));

  // Moving the pin counts as confirming, dismiss the validation banner
  const banner = document.getElementById('trailhead-validate-banner');
  if (banner) banner.remove();
});

// Swap the small refresh icon for the prominent Recalculate button in the Travel tile
function showTravelRecalc() {
  const btn = document.getElementById('travel-recalc-btn');
  const icon = document.getElementById('travel-recalc-icon');
  if (btn) btn.style.display = '';
  if (icon) icon.style.display = 'none';
}

function confirmTrailhead() {
  const lat = document.getElementById('trailhead-lat-hidden').value;
  const lng = document.getElementById('trailhead-lng-hidden').value;
  const fd = new FormData();
  fd.append('set_trailhead', '1');
  fd.append('trailhead_lat', lat);
  fd.append('trailhead_lng', lng);
  fetch('summit_detail.php?id=<?= $summit_id ?>', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(d => {
      if (d.ok) {
        const banner = document.getElementById('trailhead-validate-banner');
        if (banner) banner.remove();
        showMapToast('✓ Starting point confirmed');
      }
    })
    .catch(() => showMapToast('Error confirming starting point'));
}

function showMapToast(msg) {
  let t = document.getElementById('map-toast');
  if (!t) {
    t = document.createElement('div');
    t.id = 'map-toast';
    t.style.cssText = 'position:fixed;bottom:2rem;left:50%;transform:translateX(-50%);background:var(--ink);color:#fff;padding:0.5rem 1.1rem;border-radius:var(--r-md);font-size:0.85rem;font-weight:500;z-index:4000;transition:opacity 0.4s;pointer-events:none;';
    document.body.appendChild(t);
  }
  t.textContent = msg;
  t.style.opacity = '1';
  clearTimeout(t._timer);
  t._timer = setTimeout(() => { t.style.opacity = '0'; }, 2200);
}

// Cell coverage layers
const tileOpts = { opacity: 0.5, maxNativeZoom: 13, maxZoom: 20, crossOrigin: true, attribution: 'FCC Form 477' };
const carrierLayers = {
  tmobile: L.tileLayer('https://tiles.arcgis.com/tiles/YnOQrIGdN9JGtBh4/arcgis/rest/services/TMobile_LTE_Data/MapServer/tile/{z}/{y}/{x}', tileOpts),
  verizon: L.tileLayer('https://tiles.arcgis.com/tiles/YnOQrIGdN9JGtBh4/arcgis/rest/services/Verizon_LTE_Data/MapServer/tile/{z}/{y}/{x}', tileOpts),
  att:     L.tileLayer('https://tiles.arcgis.com/tiles/YnOQrIGdN9JGtBh4/arcgis/rest/services/ATT_Mobility_LTE_Data/MapServer/tile/{z}/{y}/{x}', tileOpts)
};
const carrierActive = { tmobile: false, verizon: false, att: false };
const carrierColors = { tmobile: '#E91E8C', verizon: '#CD040B', att: '#00A8E0' };
function toggleCarrier(name) {
  const btn = document.getElementById('btn-' + name);
  if (carrierActive[name]) {
    map.removeLayer(carrierLayers[name]); carrierActive[name] = false;
    btn.style.background = '#fff'; btn.style.color = carrierColors[name];
  } else {
    carrierLayers[name].addTo(map); carrierActive[name] = true;
    btn.style.background = carrierColors[name]; btn.style.color = '#fff';
  }
}

<?php if ($is_usa_summit && !empty($summit['sota_ref'])): ?>
// RFI layer from KM6AM's Summit RFI (code shared with the public /s/ page in rfi_ui.js)
RfiUi.init({ map: map, ref: <?= json_encode($summit['sota_ref']) ?>, lat: sumLat, lon: sumLng });
<?php endif; ?>

function initActivationZone(poly, source) {
  let coords;
  if (Array.isArray(poly[0]) && Array.isArray(poly[0][0]) && Array.isArray(poly[0][0][0])) coords = poly[0][0].map(c => [c[1], c[0]]);
  else if (Array.isArray(poly[0]) && Array.isArray(poly[0][0])) coords = poly[0].map(c => [c[1], c[0]]);
  else coords = poly.map(c => [c[1], c[0]]);
  activationZoneLayer = L.polygon(coords, { color: '#CC2200', fillColor: '#CC2200', fillOpacity: 0.18, weight: 2, dashArray: '5,4' })
    .bindPopup('<strong>SOTA Activation Zone</strong>').addTo(map);
  const zBtn = document.getElementById('btn-actzone');
  if (zBtn) { zBtn.disabled = false; zBtn.style.opacity = '1'; }
  const az = document.getElementById('az-methodology');
  if (az) {
    if (source === 'sotlas') {
      az.innerHTML = '<strong>Activation Zone:</strong> <span style="color:var(--green);">High-precision (~1m) terrain boundary</span> from <a href="https://sotl.as" target="_blank">SOTLAS</a>.';
    } else {
      az.innerHTML = '<strong>Activation Zone:</strong> <span style="color:var(--green);">Terrain-based boundary</span> from <a href="https://activation.zone" target="_blank">Activation.Zone</a> by N6ARA.';
    }
  }
}
function setActivationZoneFallback() {
  const az = document.getElementById('az-methodology');
  if (az) az.textContent = 'Activation Zone: API unavailable, showing estimated 50m radius.';
}
let azZoomed = false;
function toggleActivationZone() {
  const btn = document.getElementById('btn-actzone');
  if (!azZoomed) {
    if (!activationZoneLayer) return;
    map.fitBounds(activationZoneLayer.getBounds(), { padding: [40, 40] });
    azZoomed = true;
    btn.textContent = 'Full GPX Track';
  } else {
    if (gpxPolyline) {
      map.fitBounds(gpxPolyline.getBounds(), { padding: [50, 50] });
    } else {
      map.setView([sumLat, sumLng], 13);
    }
    azZoomed = false;
    btn.textContent = 'Activation Zone';
  }
}

<?php if ($gpx_data): ?>
fetch('load_gpx.php?id=<?= $gpx_data['id'] ?>')
  .then(r => r.text())
  .then(gpxText => {
    const parser = new DOMParser();
    const gpx = parser.parseFromString(gpxText, 'text/xml');
    const pts = gpx.querySelectorAll('trkpt, rtept');
    const coords = [], elevPts = [];
    pts.forEach(pt => {
      const lat = parseFloat(pt.getAttribute('lat')), lon = parseFloat(pt.getAttribute('lon'));
      coords.push([lat, lon]);
      const ele = pt.querySelector('ele');
      if (ele) elevPts.push([lat, lon, parseFloat(ele.textContent)]);
    });
    gpxPolyline = L.polyline(coords, { color: '#9B6328', weight: 3, opacity: 0.85 }).addTo(map);
    document.getElementById('track-key-hike').style.display = '';
    const elevState = drawElevationProfile(elevPts);
    if (elevState) setupElevMapHover(elevState, map);
    map.fitBounds(L.polyline(coords).getBounds(), { padding: [50, 50] });
    if (window._dismissGpxOverlay) { window._dismissGpxOverlay(); window._dismissGpxOverlay = null; }
    <?php if ($gpx_data['using_api'] && $gpx_data['activation_zone_polygon']): ?>
    initActivationZone(<?= $gpx_data['activation_zone_polygon'] ?>, <?= json_encode($gpx_data['activation_zone_method']) ?>);
    <?php elseif (!empty($summit['sota_ref'])): ?>
    fetch('activation_zone.php?sota_ref=<?= urlencode($summit['sota_ref']) ?>')
      .then(r => r.json())
      .then(data => { if (data.polygon) initActivationZone(data.polygon, data.source); else setActivationZoneFallback(); })
      .catch(() => setActivationZoneFallback());
    <?php endif; ?>
  });

function drawElevationProfile(elevPts) {
  const canvas = document.getElementById('elev-canvas');
  const note   = document.getElementById('elev-note');
  if (!canvas) return null;
  if (elevPts.length < 2) { if (note) note.textContent = 'No elevation data.'; return null; }
  if (elevPts.every(p => p[2] === 0)) { if (note) note.textContent = 'No elevation data in track.'; return null; }
  const W = Math.floor(canvas.getBoundingClientRect().width) || 600, H = 120;
  const dpr = window.devicePixelRatio || 1;
  canvas.width = W * dpr; canvas.height = H * dpr;
  const ctx = canvas.getContext('2d'); ctx.scale(dpr, dpr);
  let pts = elevPts;
  if (pts.length > 500) { const step = Math.ceil(pts.length / 500); pts = pts.filter((_, i) => i % step === 0 || i === pts.length - 1); }
  function hDist(lat1, lon1, lat2, lon2) {
    const R = 6371, r = Math.PI/180, dLat = (lat2-lat1)*r, dLon = (lon2-lon1)*r;
    const a = Math.sin(dLat/2)**2 + Math.cos(lat1*r)*Math.cos(lat2*r)*Math.sin(dLon/2)**2;
    return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1-a));
  }
  const useMetric = <?= $user_units === 'metric' ? 'true' : 'false' ?>;
  const eleConv = useMetric ? 1 : 3.28084, distConv = useMetric ? 1 : 0.621371;
  const eleUnit = useMetric ? 'm' : 'ft', distUnit = useMetric ? 'km' : 'mi';
  const data = []; let cumD = 0;
  for (let i = 0; i < pts.length; i++) {
    if (i > 0) cumD += hDist(pts[i-1][0], pts[i-1][1], pts[i][0], pts[i][1]);
    data.push({ d: cumD * distConv, e: pts[i][2] * eleConv, lat: pts[i][0], lon: pts[i][1] });
  }
  const eles = data.map(p => p.e), minE = Math.min(...eles), maxE = Math.max(...eles), maxD = data[data.length-1].d;
  const pad = {top:8,right:12,bottom:24,left:46}, plotW = W-pad.left-pad.right, plotH = H-pad.top-pad.bottom;
  const xS = d => pad.left + (d/maxD)*plotW;
  const yS = e => pad.top + (1-(e-minE)/((maxE-minE)||1))*plotH;
  const grad = ctx.createLinearGradient(0, pad.top, 0, pad.top+plotH);
  grad.addColorStop(0, 'rgba(43,142,142,0.32)'); grad.addColorStop(1, 'rgba(43,142,142,0.03)');
  ctx.beginPath(); ctx.moveTo(xS(data[0].d), pad.top+plotH);
  for (const p of data) ctx.lineTo(xS(p.d), yS(p.e));
  ctx.lineTo(xS(maxD), pad.top+plotH); ctx.closePath(); ctx.fillStyle = grad; ctx.fill();
  ctx.beginPath(); ctx.moveTo(xS(data[0].d), yS(data[0].e));
  for (const p of data) ctx.lineTo(xS(p.d), yS(p.e));
  ctx.strokeStyle = 'rgba(43,142,142,0.85)'; ctx.lineWidth = 1.5; ctx.stroke();
  ctx.fillStyle = '#8C8A86'; ctx.font = '10px DM Mono,monospace'; ctx.textAlign = 'right';
  [minE, (minE+maxE)/2, maxE].forEach(e => ctx.fillText(Math.round(e)+' '+eleUnit, pad.left-4, yS(e)+3));
  ctx.textAlign = 'center';
  [0, maxD/2, maxD].forEach(d => ctx.fillText(d.toFixed(1)+' '+distUnit, xS(d), H-4));
  return { data, xS, yS, W, H, pad, plotW, plotH, minE, maxE, maxD, eleUnit, distUnit };
}

function setupElevMapHover(s, mapRef) {
  const canvas = document.getElementById('elev-canvas');
  const note = document.getElementById('elev-note');
  let hoverMarker = null;
  canvas.addEventListener('mousemove', e => {
    const rect = canvas.getBoundingClientRect();
    const x = (e.clientX - rect.left) * (canvas.width / rect.width / (window.devicePixelRatio || 1));
    const d = ((x - s.pad.left) / s.plotW) * s.maxD;
    if (d < 0 || d > s.maxD) { if (note) note.textContent = 'Hover for elevation details'; return; }
    let closest = s.data[0], minDist = Infinity;
    for (const p of s.data) { const dd = Math.abs(p.d - d); if (dd < minDist) { minDist = dd; closest = p; } }
    if (note) note.textContent = Math.round(closest.e) + ' ' + s.eleUnit + ' @ ' + closest.d.toFixed(2) + ' ' + s.distUnit;
    if (!hoverMarker) hoverMarker = L.circleMarker([closest.lat, closest.lon], { radius: 5, color: '#9B6328', fillColor: '#9B6328', fillOpacity: 0.85, weight: 2 }).addTo(mapRef);
    else hoverMarker.setLatLng([closest.lat, closest.lon]);
  });
  canvas.addEventListener('mouseleave', () => {
    if (note) note.textContent = 'Hover for elevation details';
    if (hoverMarker) { mapRef.removeLayer(hoverMarker); hoverMarker = null; }
  });
}
<?php endif; ?>

<?php if (!$gpx_data && !empty($summit['sota_ref'])): ?>
// No GPX, fetch activation zone directly
fetch('activation_zone.php?sota_ref=<?= urlencode($summit['sota_ref']) ?>')
  .then(r => r.json())
  .then(data => { if (data.polygon) initActivationZone(data.polygon, data.source); else setActivationZoneFallback(); })
  .catch(() => setActivationZoneFallback());
<?php endif; ?>

// ── SOTA Maps GPX Import ────────────────────────────────────────────────────
const SOTAMAPS_SOTA_REF  = <?= json_encode($summit['sota_ref'] ?? '') ?>;
const SOTAMAPS_SUMMIT_ID = <?= intval($summit_id) ?>;
const SOTAMAPS_GROUP_ID  = <?= intval($current_group['id']) ?>;
const SOTAMAPS_HAS_GPX   = <?= !empty($gpx_data) ? 'true' : 'false' ?>;   // only warn about replacing when there is something to replace

function fetchSotaMaps(fetchBtn) {
  const resultEl = fetchBtn.closest('div').querySelector('#sotamaps-result')
                   || document.getElementById('sotamaps-result');

  if (!SOTAMAPS_SOTA_REF) {
    resultEl.style.display = 'block';
    resultEl.innerHTML = '<em style="font-size:0.8rem; color:var(--ink-3);">No SOTA reference set for this summit.</em>';
    return;
  }

  fetchBtn.disabled = true;
  fetchBtn.textContent = 'Checking…';
  resultEl.style.display = 'none';

  const url = 'import_sotamaps_gpx.php?action=list'
            + '&sota_ref=' + encodeURIComponent(SOTAMAPS_SOTA_REF)
            + '&summit_id=' + SOTAMAPS_SUMMIT_ID;

  fetch(url)
    .then(r => r.json())
    .then(data => {
      fetchBtn.disabled = false;
      fetchBtn.textContent = 'Import from SOTA Maps';
      resultEl.style.display = 'block';
      resultEl.innerHTML = renderTrackList(data);
    })
    .catch(() => {
      fetchBtn.disabled = false;
      fetchBtn.textContent = 'Import from SOTA Maps';
      resultEl.style.display = 'block';
      resultEl.innerHTML = '<span style="font-size:0.8rem; color:var(--red);">Network error, could not reach SOTA Maps API.</span>';
    });
}

function renderTrackList(data) {
  if (data.error)   return '<span style="font-size:0.8rem; color:var(--red);">Error: ' + escHtml(data.error) + '</span>';
  if (data.message) return '<em style="font-size:0.8rem; color:var(--ink-3);">' + escHtml(data.message) + '</em>';
  if (!data.tracks || data.tracks.length === 0)
    return '<em style="font-size:0.8rem; color:var(--ink-3);">No tracks found for this summit on SOTA Maps.</em>';

  let html = '<div style="display:flex;flex-direction:column;gap:0.4rem;">';
  for (const t of data.tracks) {
    const date  = t.posted_date ? t.posted_date.slice(0, 10) : '';
    const dist  = t.distance_km ? t.distance_km + ' km one-way' : '';
    const notes = t.notes ? '<div style="font-size:0.75rem;color:var(--ink-3);margin-top:2px;">' + escHtml(t.notes) + '</div>' : '';
    const meta  = [escHtml(t.callsign), escHtml(date), dist, t.point_count + ' pts'].filter(Boolean).join(' · ');
    html += `<div style="display:flex;align-items:flex-start;justify-content:space-between;gap:0.5rem;
                  padding:0.5rem 0.75rem;background:var(--surface);border:1px solid var(--border);border-radius:var(--r-sm);">
      <div>
        <div style="font-size:0.82rem;font-weight:500;color:var(--ink);">${escHtml(t.title)}</div>
        <div style="font-size:0.75rem;color:var(--ink-3);">${meta}</div>
        ${notes}
      </div>
      <button class="btn btn-accent btn-sm" style="flex-shrink:0;white-space:nowrap;"
              onclick="importSotaMapsTrack(${t.hdr_id}, this)">Use this route</button>
    </div>`;
  }
  html += '</div>';
  return html;
}

function importSotaMapsTrack(hdrId, btn) {
  if (SOTAMAPS_HAS_GPX && !confirm('Import this track? It will replace the GPX track this summit already has.')) return;
  btn.disabled = true;
  btn.textContent = 'Importing…';

  const body = new URLSearchParams({
    action:    'import',
    sota_ref:  SOTAMAPS_SOTA_REF,
    summit_id: SOTAMAPS_SUMMIT_ID,
    hdr_id:    hdrId
  });

  fetch('import_sotamaps_gpx.php', { method: 'POST', body })
    .then(r => r.json())
    .then(data => {
      if (data.success) {
        btn.textContent = 'Imported!';
        setTimeout(() => {
          window.location.href = <?= json_encode(summitUrl($summit_ref, $summit['planning_group_id'], 'gpx=1')) ?>;
        }, 800);
      } else {
        btn.disabled = false;
        btn.textContent = 'Import';
        alert('Import failed: ' + (data.error || 'Unknown error'));
      }
    })
    .catch(() => {
      btn.disabled = false;
      btn.textContent = 'Import';
      alert('Network error during import.');
    });
}

<?php if (trailhead_snap_due($db, $summit_id)): ?>
// A start point set from an imported track is still waiting for its OpenStreetMap trailhead or parking spot.
// Look it up now, in the background after the page has loaded; reload once only if the starting point moved.
window.addEventListener('load', function() {
  fetch('trailhead_snap.php', { method: 'POST', body: new URLSearchParams({ summit_id: <?= (int)$summit_id ?> }) })
    .then(r => r.json())
    .then(d => { if (d && d.result === 'moved') window.location.reload(); })
    .catch(() => {});
});
<?php endif; ?>

function escHtml(str) {
  return String(str ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

// ── Floating save / top widget ──────────────────────────────────────────────
// DOMContentLoaded ensures the widget div (placed after this script block) is in the DOM.
document.addEventListener('DOMContentLoaded', function() {
  const widget = document.getElementById('float-widget');
  if (!widget) return;
  function checkScroll() {
    const show = window.scrollY > 280;
    widget.style.opacity = show ? '1' : '0';
    widget.style.pointerEvents = show ? 'auto' : 'none';
  }
  window.addEventListener('scroll', checkScroll, { passive: true });
  checkScroll();
});

// Auto-dismiss flash
const flash = document.getElementById('flash-msg');
if (flash) setTimeout(() => { flash.style.transition = 'opacity 0.5s'; flash.style.opacity = '0'; setTimeout(() => flash.remove(), 500); }, 4000);

// User chip dropdown
(function() {
    var chip = document.getElementById('userChip');
    if (!chip) return;
    chip.addEventListener('click', function(e) { e.stopPropagation(); this.classList.toggle('open'); });
    document.addEventListener('click', function() { chip.classList.remove('open'); });
})();

// Mobile hamburger nav menu
(function() {
    var menu = document.getElementById('hamburgerMenu');
    if (!menu) return;
    var btn = menu.querySelector('.hamburger-btn');
    btn.addEventListener('click', function(e) { e.stopPropagation(); menu.classList.toggle('open'); });
    document.addEventListener('click', function() { menu.classList.remove('open'); });
})();


// ── Map overlay dismiss logic ─────────────────────────────────────────────────
(function() {
    const overlay = document.getElementById('gpx-loading-overlay');
    if (!overlay) return;
    const label = overlay.querySelector('.gpx-loading-label');
    function dismissOverlay() {
        overlay.classList.add('hidden');
        setTimeout(() => overlay.remove(), 500);
    }

    <?php if ($fetch_gpx_async && empty($gpx_data)): ?>
    // Nomination async path, fetch from SOTAmaps
    const fd = new FormData();
    fd.append('summit_id', '<?= $summit['id'] ?>');
    fetch('gpx_fetch.php', { method: 'POST', body: fd })
        .then(r => {
            if (!r.ok) return r.text().then(t => { throw new Error('HTTP ' + r.status + ': ' + t.substring(0, 200)); });
            return r.json();
        })
        .then(d => {
            if (d.status === 'found') {
                if (label) label.textContent = '✓ Community route found, loading map…';
                const svgEl = overlay.querySelector('.gpx-loading-svg');
                if (svgEl) svgEl.style.opacity = '0';
                setTimeout(() => window.location.replace(<?= json_encode(summitUrl($summit_ref, $summit['planning_group_id'], 'nominated=1')) ?>), 800);
            } else {
                console.log('gpx_fetch:', d.status, d.msg || '');
                dismissOverlay();
            }
        })
        .catch(err => {
            console.error('gpx_fetch error:', err);
            dismissOverlay();
        });

    <?php elseif ($show_nomination_overlay): ?>
    // Nomination fast path, track already linked, show briefly
    setTimeout(dismissOverlay, 2000);

    <?php elseif ($gpx_data): ?>
    // Normal load with GPX, dismissed by the GPX fetch/draw block above
    window._dismissGpxOverlay = dismissOverlay;
    setTimeout(dismissOverlay, 8000); // safety fallback

    <?php else: ?>
    // No GPX, dismiss when base tile layer finishes loading
    baseLayers.street.once('load', dismissOverlay);
    setTimeout(dismissOverlay, 5000); // safety fallback
    <?php endif; ?>
})();
</script>

<!-- Floating save / top widget -->
<div id="float-widget" style="
  position: fixed; bottom: 1.5rem; right: 1.5rem; z-index: 150;
  display: flex; flex-direction: column; gap: 0.5rem; align-items: flex-end;
  opacity: 0; pointer-events: none;
  transition: opacity 0.2s ease;
">
  <button type="submit" form="main-edit-form" name="update_summit" style="
    background: #6B6865; color: #fff; border: none;
    border-radius: var(--r-md); height: 40px; padding: 0 1.1rem;
    font-family: var(--font-sans); font-size: 0.875rem; font-weight: 600;
    cursor: pointer; white-space: nowrap;
    box-shadow: 0 4px 14px rgba(0,0,0,0.22);
    display: flex; align-items: center; gap: 0.4rem;
    transition: background 0.15s;
  " onmouseover="this.style.background='#5C5956'" onmouseout="this.style.background='#6B6865'">
    <svg width="13" height="13" viewBox="0 0 13 13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 8.5v1.5a1 1 0 01-1 1H3a1 1 0 01-1-1V8.5"/><polyline points="9,4.5 6.5,2 4,4.5"/><line x1="6.5" y1="2" x2="6.5" y2="8.5"/></svg>
    Save Changes
  </button>
  <button type="button" onclick="window.scrollTo({top:0,behavior:'smooth'})" style="
    background: var(--surface); color: var(--ink-2);
    border: 1px solid var(--border); border-radius: var(--r-md);
    height: 34px; padding: 0 0.875rem;
    font-family: var(--font-sans); font-size: 0.8rem; font-weight: 500;
    cursor: pointer; white-space: nowrap;
    box-shadow: 0 2px 8px rgba(0,0,0,0.1);
    display: flex; align-items: center; gap: 0.35rem;
    transition: background 0.15s;
  " onmouseover="this.style.background='var(--bg-2)'" onmouseout="this.style.background='var(--surface)'">
    <svg width="11" height="11" viewBox="0 0 11 11" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="2,7 5.5,3.5 9,7"/></svg>
    Back to Top
  </button>
</div>
<script>
(function() {
  var drop = document.querySelector('.gpx-drop');
  var input = document.getElementById('gpx-file-input');
  if (!drop || !input) return;

  drop.addEventListener('dragover', function(e) {
    e.preventDefault();
    e.stopPropagation();
    drop.classList.add('drag-over');
  });

  drop.addEventListener('dragenter', function(e) {
    e.preventDefault();
    e.stopPropagation();
    drop.classList.add('drag-over');
  });

  drop.addEventListener('dragleave', function(e) {
    e.stopPropagation();
    drop.classList.remove('drag-over');
  });

  drop.addEventListener('drop', function(e) {
    e.preventDefault();
    e.stopPropagation();
    drop.classList.remove('drag-over');
    var files = e.dataTransfer.files;
    if (!files || files.length === 0) return;
    var dt = new DataTransfer();
    dt.items.add(files[0]);
    input.files = dt.files;
    input.form.submit();
  });
})();
</script>
<script>
function startActTimeEdit() {
    document.getElementById('act-time-display').style.display = 'none';
    document.getElementById('act-time-sub').style.display = 'none';
    document.getElementById('act-time-edit').style.display = 'block';
    document.getElementById('act-time-input').focus();
    document.getElementById('act-time-input').select();
}
function cancelActTimeEdit() {
    document.getElementById('act-time-display').style.display = '';
    document.getElementById('act-time-sub').style.display = '';
    document.getElementById('act-time-edit').style.display = 'none';
}
function saveActTime() {
    var minutes = parseInt(document.getElementById('act-time-input').value, 10);
    if (isNaN(minutes) || minutes < 15 || minutes > 300) return;
    fetch('save_activation_time.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'minutes=' + encodeURIComponent(minutes)
    }).then(() => { window.location.reload(); });
}
</script>
<script>
// Download PDF: the Multi-Activate PDF built for this one summit (multi_activate_pdf.php)
function togglePdfMenu(force) {
    var menu = document.getElementById('pdfMenu');
    var open = force !== undefined ? force : !menu.classList.contains('open');
    menu.classList.toggle('open', open);
    document.getElementById('download-pdf-link').setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open) menu.querySelector('.pdf-menu-list button').focus();
}
document.addEventListener('click', function (e) {
    var menu = document.getElementById('pdfMenu');
    if (menu && !menu.contains(e.target)) togglePdfMenu(false);
});
document.addEventListener('keydown', function (e) {
    var menu = document.getElementById('pdfMenu');
    if (e.key === 'Escape' && menu && menu.classList.contains('open')) { togglePdfMenu(false); document.getElementById('download-pdf-link').focus(); }
});
function downloadSummitPdf(withDirections) {
    togglePdfMenu(false);
    window.location = 'multi_activate_pdf.php?' + new URLSearchParams({
        group: '<?= (int)$summit['planning_group_id'] ?>',
        ids: '<?= (int)$summit_id ?>',
        activation_time: '<?= (int)$tl_activation ?>',
        dir: withDirections ? '1' : '0',
    }).toString();
}
// Share button: copies this summit's public page link (every summit has one, nothing to set up)
function shareSummit(btn) {
  var url = btn.dataset.url, tip = btn.querySelector('.copied-tip');
  var done = function () {
    tip.classList.add('show');
    clearTimeout(btn._copyTipTimer);
    btn._copyTipTimer = setTimeout(function () { tip.classList.remove('show'); }, 1200);
  };
  // Older-browser fallback: copy through a temporary text box so no pop-up is needed
  var legacy = function () {
    var t = document.createElement('textarea');
    t.value = url; t.style.position = 'fixed'; t.style.opacity = '0';
    document.body.appendChild(t); t.select();
    var ok = false;
    try { ok = document.execCommand('copy'); } catch (e) {}
    document.body.removeChild(t);
    if (ok) done(); else window.prompt('Copy this link to share the summit:', url);
  };
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(url).then(done, legacy);
  } else {
    legacy();
  }
}
</script>
<script>
// Compact summit weather (Open-Meteo via summit_weather.php), loaded after render so it never slows the page
(function () {
  var q = new URLSearchParams({
    lat: <?= json_encode((float)$summit['latitude']) ?>,
    lon: <?= json_encode((float)$summit['longitude']) ?>,
    elev_m: <?= json_encode((int)round(($summit['elevation_ft'] ?? 0) * 0.3048)) ?>
  });
  // Full forecast page for this summit (elevation-adjusted), opened in a new tab
  var fcUrl = 'summit_forecast.php?' + new URLSearchParams({
    lat: q.get('lat'), lon: q.get('lon'), elev_m: q.get('elev_m'),
    name: <?= json_encode($summit['name'] ?? '') ?>, ref: <?= json_encode($summit['sota_ref'] ?? '') ?>
  });
  document.getElementById('wxMore').href = fcUrl;
  // The card is already on screen at full size; if the forecast fails, say so in place rather than hiding it
  function wxUnavailable() {
    var el = document.getElementById('wxNow');
    el.textContent = 'Forecast unavailable right now';
  }
  fetch('summit_weather.php?' + q).then(function (r) { return r.json(); }).then(function (d) {
    if (!d || d.error || !d.now) { wxUnavailable(); return; }
    var n = d.now;
    var nowEl = document.getElementById('wxNow');
    nowEl.style.color = ''; nowEl.style.fontWeight = '';
    nowEl.textContent = n.icon + ' ' + n.temp + ', ' + n.label;
    document.getElementById('wxWind').textContent = 'Feels ' + n.feels + ' · Wind ' + n.wind + ', gusts ' + n.gust;
    // Keep the placeholder tiles (and the card's height) if no daily rows came back
    if (d.days && d.days.length > 1) document.getElementById('wxDays').innerHTML = d.days.slice(1).map(function (x) {
      return '<a href="' + fcUrl + '" target="_blank" rel="noopener" title="' + x.label + ', max wind ' + x.wind + ', gusts ' + x.gust + '" style="display:flex; flex-direction:column; align-items:center; gap:0.15rem; padding:0.45rem 0.25rem; text-decoration:none; color:inherit; background:var(--bg); border:1px solid var(--border); border-radius:var(--r-md);">'
        + '<span style="font-size:0.68rem; font-weight:600; color:var(--ink-3); text-transform:uppercase; letter-spacing:0.05em;">' + x.day + '</span>'
        + '<span style="font-size:1.1rem; line-height:1.2;">' + x.icon + '</span>'
        + '<span style="font-size:0.74rem; font-weight:500; color:var(--ink);">' + x.hi + '<span style="color:var(--ink-3); font-weight:400;"> / ' + x.lo + '</span></span>'
        + '<span style="font-size:0.68rem; color:var(--ink-3);">💨 ' + x.wind + '</span>'
        + '</a>';
    }).join('');
  }).catch(wxUnavailable);
})();
</script>
<script>
// Show SOTA alert times in the viewer's own timezone (server values are UTC fallback)
document.querySelectorAll('.alert-local-date').forEach(function(el){
    var d = new Date(el.dataset.ts * 1000);
    el.textContent = d.toLocaleDateString('en-US', {month:'short', day:'numeric', year:'numeric'});
});
document.querySelectorAll('.alert-local-time').forEach(function(el){
    var d = new Date(el.dataset.ts * 1000);
    var t = d.toLocaleTimeString('en-US', {hour:'numeric', minute:'2-digit', timeZoneName:'short'});
    el.textContent = t;
});
</script>
<?php if (!empty($summit['sota_ref'])): ?>
<script>
// Refresh SOTAwatch alerts in the background so the page itself never waits on SOTAwatch
(function(){
    var body = document.getElementById('sotaAlertsBody');
    if (!body) return;
    function esc(t){ var d=document.createElement('div'); d.textContent=t==null?'':t; return d.innerHTML; }
    function render(alerts){
        if (!alerts.length) {
            body.innerHTML = '<p style="color:var(--ink-3); font-size:0.875rem;">No upcoming activations posted on SOTAwatch for this summit.</p>';
            return;
        }
        var rows = alerts.map(function(a){
            var d = new Date(a.ts*1000);
            var date = d.toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'});
            var time = d.toLocaleTimeString('en-US',{hour:'numeric',minute:'2-digit',timeZoneName:'short'});
            return '<tr><td style="white-space:nowrap; font-weight:500; color:var(--ink);">'+esc(date)+
              '<span style="color:var(--ink-3); font-size:0.78rem; display:block;">'+esc(time)+'</span></td>'+
              '<td style="font-family:var(--font-mono); font-size:0.82rem; font-weight:600; color:var(--ink);">'+esc(a.callsign)+
              (a.name?'<span style="display:block; font-family:var(--font-sans); font-size:0.72rem; font-weight:400; color:var(--ink-3);">'+esc(a.name)+'</span>':'')+'</td>'+
              '<td style="font-size:0.78rem; color:var(--ink-2);">'+esc(a.frequency||'\u2014')+'</td>'+
              '<td style="font-size:0.78rem; color:var(--ink-2);">'+esc(a.comments)+'</td></tr>';
        }).join('');
        body.innerHTML = '<div style="overflow-x:auto;"><table class="mini-table"><thead><tr><th>Date &amp; Time (your local time)</th><th>Callsign</th><th>Frequency / Mode</th><th>Notes</th></tr></thead><tbody>'+rows+'</tbody></table></div>'+
          '<p style="font-size:0.75rem; color:var(--ink-4); margin-top:0.75rem;">From SOTAwatch</p>';
    }
    fetch('sota_alerts_refresh.php?ref='+encodeURIComponent(<?= json_encode($summit['sota_ref']) ?>), {credentials:'same-origin'})
        .then(function(r){ return r.json(); })
        .then(function(j){ if (j && j.ok) render(j.alerts); })
        .catch(function(){});
})();
</script>
<?php endif; ?>
<?php if (!empty($summit['sota_ref'])): ?>
<script>
// Load SOTA articles and links in the background so the page itself never waits on SOTA
(function(){
    var body = document.getElementById('sotaResourcesBody');
    if (!body) return;
    function esc(t){ var d=document.createElement('div'); d.textContent=t==null?'':t; return d.innerHTML; }
    function render(items){
        if (!items.length) {
            body.innerHTML = '<p style="color:var(--ink-3); font-size:0.875rem;">No articles or links have been posted for this summit yet.</p>';
            return;
        }
        var html = items.map(function(r){
            var date = r.ts ? new Date(r.ts*1000).toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'}) : '';
            var meta = '<span class="cn-res-meta">'+esc(date)+(r.callsign&&date?' &middot; ':'')+(r.callsign?'<span style="font-family:var(--font-mono); font-weight:600;">'+esc(r.callsign)+'</span>':'')+'</span>';
            var title = esc(r.title||'Untitled');
            if (r.article) {
                return '<details class="cn-res"><summary><span class="cn-twisty">&#9654;</span>'+meta+'<span class="cn-res-title">'+title+'</span></summary>'+
                  '<div class="cn-res-body">'+r.article+'<p><a href="'+esc(r.url)+'" target="_blank" rel="noopener noreferrer">View on SOTA &#8599;</a></p></div></details>';
            }
            return '<div class="cn-res"><div class="cn-res-line"><span class="cn-twisty">&#9654;</span>'+meta+'<a class="cn-res-title" href="'+esc(r.url)+'" target="_blank" rel="noopener noreferrer">'+title+' &#8599;</a></div></div>';
        }).join('');
        body.innerHTML = html + '<p style="font-size:0.75rem; color:var(--ink-4); margin-top:0.75rem;">From SOTA</p>';
    }
    fetch('sota_resources_refresh.php?ref='+encodeURIComponent(<?= json_encode($summit['sota_ref']) ?>), {credentials:'same-origin'})
        .then(function(r){ return r.json(); })
        .then(function(j){
            if (!j || !j.ok) throw new Error('bad');
            render(j.items);
            var n = j.items.length;
            document.getElementById('cnCount').textContent = n ? n + ' article' + (n===1?'':'s') : '';
        })
        .catch(function(){ body.innerHTML = '<p style="color:var(--ink-3); font-size:0.875rem;">Could not load articles right now. Try again later.</p>'; });
})();
</script>
<?php endif; ?>
<script>
// Words too wide for their bar block are left out (the block's tooltip still has the name and time)
function fitBarLabels() {
  document.querySelectorAll('.time-bar-seg > span').forEach(function (t) {
    t.classList.remove('no-fit');
    if (t.offsetWidth + 6 > t.parentElement.clientWidth) t.classList.add('no-fit');
  });
}
window.addEventListener('load', fitBarLabels);
window.addEventListener('resize', fitBarLabels);
</script>
</body>
</html>
