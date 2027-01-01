<?php
define('APP_VERSION', '2026.12');

// Errors: shown on staging/dev and in CLI (cron logs), never shown to visitors on the live site,
// where they could reveal server paths and internals. They still go to the PHP error log there.
error_reporting(E_ALL);
ini_set('display_errors', (PHP_SAPI !== 'cli' && isProductionSite()) ? 0 : 1);
ini_set('log_errors', 1);

// Configure session for Safari/iOS compatibility
// Must be called BEFORE session_start()
if (!session_id()) {
    ini_set('session.cookie_httponly', 1);
    ini_set('session.use_only_cookies', 1);
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.cookie_secure', isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 1 : 0);
    ini_set('session.cookie_lifetime', 86400); // 24 hours
    // Keep sessions in a private folder instead of the shared server-wide /tmp (tens of thousands
    // of other tenants' files, and their cleanup runs can delete ours after only 24 minutes idle).
    $_sess_dir = '/home/chrisr069/sota_sessions';
    if (is_dir($_sess_dir) && is_writable($_sess_dir)) {
        ini_set('session.save_path', $_sess_dir);
        ini_set('session.gc_maxlifetime', 86400);
    }
    unset($_sess_dir);
}

// Load credentials from secrets file outside the web root.
// Works whether files live at domain root or in a subfolder.
$_secrets_path = file_exists(dirname(__DIR__) . '/sotaplanner_secrets.php')
    ? dirname(__DIR__) . '/sotaplanner_secrets.php'
    : dirname(dirname(__DIR__)) . '/sotaplanner_secrets.php';

if (!file_exists($_secrets_path)) {
    die("Configuration error: secrets file not found. Upload sotaplanner_secrets.php one level above the web root.");
}
require_once $_secrets_path;
unset($_secrets_path);

// Create database connection
function getDbConnection() {
    try {
        $conn = new PDO(
            "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false
            ]
        );
        return $conn;
    } catch(PDOException $e) {
        error_log("Connection failed: " . $e->getMessage());
        die("Database connection failed. Please check your configuration.");
    }
}

// Improved hike time calculation for SOTA activations with radio gear.
// $pace_multiplier: group pace scaling (1.0 = standard, 1.25 = relaxed, 0.8 = fast).
function calculateHikeTime($distance_mi, $elevation_gain_ft, $pace_multiplier = 1.0) {
    $time_for_distance = ($distance_mi / 2.5) * 60;
    $time_for_elevation = ($elevation_gain_ft / 1500) * 60;
    $total_time = $time_for_distance + $time_for_elevation;
    $total_time *= 1.10;
    $total_time *= max(0.5, min(2.0, (float)$pace_multiplier));
    return round($total_time);
}

// Helper function to format time in hours and minutes
/** User-facing name of a summit status. The stored value stays 'nominated' (renamed in the UI only, like Dashboard and Starting Point). */
function statusLabel($status) {
    $labels = ['nominated' => 'Needs Research', 'ready' => 'Ready'];
    return $labels[$status] ?? ucfirst((string)$status);
}

function formatTime($minutes) {
    if ($minutes < 60) {
        return $minutes . " min";
    }
    $hours = floor($minutes / 60);
    $mins = $minutes % 60;
    return $hours . "h " . $mins . "m";
}

// Distance Matrix / Directions do their own address lookup, which is weaker
// than the Geocoding API: business names like "Moby's Coffee Shop N Hollywood"
// geocode fine but come back NOT_FOUND as a Distance Matrix origin. So resolve
// free-text addresses to "lat,lng" first (cached per request). Coordinates pass
// through untouched; if geocoding fails the original text is used as before.
function resolveMapsPoint($point) {
    static $cache = [];
    $point = trim((string)$point);
    if ($point === '' || preg_match('/^-?\d+(\.\d+)?\s*,\s*-?\d+(\.\d+)?$/', $point)) {
        return $point;
    }
    if (!array_key_exists($point, $cache)) {
        $geo = geocodeAddress($point);
        $cache[$point] = $geo ? ($geo['lat'] . ',' . $geo['lng']) : $point;
    }
    return $cache[$point];
}

// Calculate drive time using Google Maps Distance Matrix API
function calculateDriveTime($origin_address, $dest_lat, $dest_lng, &$element_status = null) {
    if (GOOGLE_MAPS_API_KEY === 'YOUR_API_KEY_HERE') {
        return null;
    }

    $url = "https://maps.googleapis.com/maps/api/distancematrix/json?" . http_build_query([
        'origins'      => resolveMapsPoint($origin_address),
        'destinations' => $dest_lat . ',' . $dest_lng,
        'key'          => GOOGLE_MAPS_API_KEY,
        'units'        => 'imperial',
    ]);

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($http_code === 200 && $response) {
        $data = json_decode($response, true);
        $element_status = $data['rows'][0]['elements'][0]['status'] ?? null;

        if ($data['status'] === 'OK' && isset($data['rows'][0]['elements'][0]['duration'])) {
            return round($data['rows'][0]['elements'][0]['duration']['value'] / 60);
        }
        error_log("SOTA Maps Distance Matrix non-OK: top={$data['status']} element=$element_status dest=$dest_lat,$dest_lng");
        return null;
    }

    error_log("SOTA Maps Distance Matrix HTTP $http_code for dest=$dest_lat,$dest_lng");
    return null;
}

// Generalized drive-time lookup: both origin and destination can be a "lat,lng"
// string or a free-text address. Used for multi-activation legs where neither
// end is always the group's saved address (e.g. trailhead-to-trailhead).
function calculateDriveTimeBetween($origin, $destination, &$distance_mi = null) {
    if (GOOGLE_MAPS_API_KEY === 'YOUR_API_KEY_HERE') {
        return null;
    }

    $url = "https://maps.googleapis.com/maps/api/distancematrix/json?" . http_build_query([
        'origins'      => resolveMapsPoint($origin),
        'destinations' => resolveMapsPoint($destination),
        'key'          => GOOGLE_MAPS_API_KEY,
        'units'        => 'imperial',
    ]);

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($http_code === 200 && $response) {
        $data = json_decode($response, true);
        $element = $data['rows'][0]['elements'][0] ?? null;
        if (($data['status'] ?? '') === 'OK' && $element && ($element['status'] ?? '') === 'OK') {
            if (isset($element['distance']['value'])) {
                $distance_mi = round($element['distance']['value'] / 1609.344, 2);
            }
            return round($element['duration']['value'] / 60);
        }
        error_log("SOTA Maps Distance Matrix non-OK (between): top=" . ($data['status'] ?? '?') . " origin=$origin dest=$destination");
        return null;
    }

    error_log("SOTA Maps Distance Matrix HTTP $http_code (between) origin=$origin dest=$destination");
    return null;
}

// Geocode a free-text address to lat/lng using the server-side Maps key.
// Returns ['lat'=>float, 'lng'=>float, 'label'=>string] or null on failure.
// $status receives Google's status string (OK, ZERO_RESULTS, OVER_QUERY_LIMIT...)
// or 'UNAVAILABLE' if the request itself failed, so callers can tell "not found"
// apart from "couldn't check".
function geocodeAddress($address, &$status = null) {
    $status = 'UNAVAILABLE';
    if (!defined('GOOGLE_MAPS_API_KEY') || GOOGLE_MAPS_API_KEY === 'YOUR_API_KEY_HERE') {
        return null;
    }
    if (trim($address) === '') { $status = 'ZERO_RESULTS'; return null; }

    $url = 'https://maps.googleapis.com/maps/api/geocode/json?address=' . urlencode($address) . '&key=' . GOOGLE_MAPS_API_KEY;
    $resp = @file_get_contents($url);
    if (!$resp) return null;

    $geo = json_decode($resp, true);
    if ($geo) $status = $geo['status'] ?? 'UNAVAILABLE';
    if (!$geo || ($geo['status'] ?? '') !== 'OK' || empty($geo['results'])) {
        return null;
    }

    return [
        'lat'   => (float)$geo['results'][0]['geometry']['location']['lat'],
        'lng'   => (float)$geo['results'][0]['geometry']['location']['lng'],
        'label' => $geo['results'][0]['formatted_address'],
    ];
}

// Check a user-entered starting address before saving it, so a typo or vague
// entry doesn't silently produce blank travel times later. Returns
// ['ok'=>bool, 'found'=>formatted address or null, 'error'=>message or null].
// If Google can't be reached (quota, outage) the address is allowed through
// rather than blocking the user; 'found' is null in that case.
function validateStartingAddress($address) {
    $status = null;
    $geo = geocodeAddress($address, $status);
    if ($geo) {
        return ['ok' => true, 'found' => $geo['label'], 'error' => null, 'lat' => $geo['lat'], 'lng' => $geo['lng']];
    }
    if (in_array($status, ['ZERO_RESULTS', 'INVALID_REQUEST'], true)) {
        return ['ok' => false, 'found' => null,
                'error' => "Google Maps couldn't find \"" . $address . "\". Try a street address, cross streets with a city, or a zip code (for example \"10513 Burbank Blvd, North Hollywood CA\" or \"91601\"). Business names often can't be found."];
    }
    error_log("SOTA validateStartingAddress: geocode status=$status for '$address' (allowed through)");
    return ['ok' => true, 'found' => null, 'error' => null];
}

// Coordinates for a saved starting address (a row from the addresses table).
// Uses the lat/lng stored when the address was added; older rows without them
// are geocoded once and saved, so drive times never depend on a repeat lookup
// (Google's text lookup of business names can stop working from one day to
// the next). Returns ['lat','lng','label'] or null.
function addressGeo($db, $addr) {
    if (!$addr) return null;
    if (isset($addr['lat'], $addr['lng'])) {
        return ['lat' => (float)$addr['lat'], 'lng' => (float)$addr['lng'], 'label' => $addr['address']];
    }
    $geo = geocodeAddress($addr['address']);
    if ($geo && !empty($addr['id'])) {
        try {
            $db->prepare("UPDATE addresses SET lat = ?, lng = ? WHERE id = ?")
               ->execute([$geo['lat'], $geo['lng'], $addr['id']]);
        } catch (PDOException $e) {
            // lat/lng columns not migrated yet; still use the fresh lookup
        }
    }
    return $geo;
}

// Origin string for drive-time calls: stored "lat,lng" when available,
// otherwise the address text as a last resort.
function addressOrigin($db, $addr) {
    if (!$addr) return '';
    $geo = addressGeo($db, $addr);
    return $geo ? ($geo['lat'] . ',' . $geo['lng']) : $addr['address'];
}

// ── Per-address travel time cache (summit_drive_times) ─────────────────────
// summits.drive_time_min always holds the round-trip time for the dashboard's
// currently selected starting address (every page reads it). This table keeps
// the result for every address that has been used, so switching addresses
// restores earlier results instantly instead of re-querying Google.

// Where we drive to: the starting point (trailhead) if known, else the summit.
function driveDest($s) {
    if (!empty($s['trailhead_lat']) && !empty($s['trailhead_lng'])) {
        return [(float)$s['trailhead_lat'], (float)$s['trailhead_lng']];
    }
    return [(float)$s['latitude'], (float)$s['longitude']];
}

// Remember a result ($rt null = Google found no road route, so we don't retry forever).
function saveDriveTimeCache($db, $summit, $addr, $rt) {
    if (!$addr || empty($summit['id'])) return;
    [$dlat, $dlng] = driveDest($summit);
    $geo = addressGeo($db, $addr);
    try {
        $db->prepare("REPLACE INTO summit_drive_times (summit_id, address_id, drive_time_min, origin_lat, origin_lng, dest_lat, dest_lng)
                      VALUES (?, ?, ?, ?, ?, ?, ?)")
           ->execute([$summit['id'], $addr['id'], $rt, $geo['lat'] ?? null, $geo['lng'] ?? null, $dlat, $dlng]);
    } catch (PDOException $e) {
        // table not migrated yet
    }
}

// Round-trip minutes from $addr to the summit, or null. Retries with the
// summit's own coordinates when the starting point isn't on a drivable road.
function calcSummitDriveRT($db, $summit, $addr) {
    [$dlat, $dlng] = driveDest($summit);
    $origin = addressOrigin($db, $addr);
    $status = null;
    $t = calculateDriveTime($origin, $dlat, $dlng, $status);
    if ($t === null && $status === 'ZERO_RESULTS' && !empty($summit['trailhead_lat'])
        && ($dlat != $summit['latitude'] || $dlng != $summit['longitude'])) {
        $t = calculateDriveTime($origin, $summit['latitude'], $summit['longitude']);
    }
    return $t === null ? null : $t * 2;
}

// Fetch cached rows for a group's summits at one address, keeping only the
// ones still valid (same origin and destination coordinates as now).
// Returns [summit_id => ['rt' => int|null]] for valid rows.
function validDriveTimeCache($db, $group_id, $addr) {
    $out = [];
    try {
        $geo = addressGeo($db, $addr);
        $stmt = $db->prepare("SELECT s.id, s.latitude, s.longitude, s.trailhead_lat, s.trailhead_lng,
                                     d.drive_time_min AS rt, d.origin_lat, d.origin_lng, d.dest_lat, d.dest_lng
                              FROM summits s
                              JOIN summit_drive_times d ON d.summit_id = s.id AND d.address_id = ?
                              WHERE s.planning_group_id = ?");
        $stmt->execute([$addr['id'], $group_id]);
        foreach ($stmt->fetchAll() as $r) {
            [$dlat, $dlng] = driveDest($r);
            if (abs($dlat - $r['dest_lat']) < 0.0001 && abs($dlng - $r['dest_lng']) < 0.0001
                && $geo && $r['origin_lat'] !== null
                && abs($geo['lat'] - $r['origin_lat']) < 0.0001 && abs($geo['lng'] - $r['origin_lng']) < 0.0001) {
                $out[(int)$r['id']] = ['rt' => $r['rt'] === null ? null : (int)$r['rt']];
            }
        }
    } catch (PDOException $e) {
        // table not migrated yet
    }
    return $out;
}

// Called when the starting address changes: load cached times into
// summits.drive_time_min and blank the rest (they are recalculated in the
// background by drive_time_refresh.php, never left showing another address's time).
function applyCachedDriveTimes($db, $group_id, $addr) {
    $valid = validDriveTimeCache($db, $group_id, $addr);
    $stmt = $db->prepare("SELECT id FROM summits WHERE planning_group_id = ?");
    $stmt->execute([$group_id]);
    $upd = $db->prepare("UPDATE summits SET drive_time_min = ? WHERE id = ?");
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $upd->execute([isset($valid[(int)$id]) ? $valid[(int)$id]['rt'] : null, $id]);
    }
}

// Turn-by-turn driving directions between two points (each a "lat,lng" string
// or a free-text address) via the Directions API. Used only for the offline
// multi-activation PDF export; the interactive drive-time estimates elsewhere
// use the cheaper Distance Matrix API instead. Returns null on failure so
// callers can fall back to a distance/time-only summary.
function getDirectionsSteps($origin, $destination) {
    if (!defined('GOOGLE_MAPS_API_KEY') || GOOGLE_MAPS_API_KEY === 'YOUR_API_KEY_HERE') {
        return null;
    }

    $url = "https://maps.googleapis.com/maps/api/directions/json?" . http_build_query([
        'origin'      => resolveMapsPoint($origin),
        'destination' => resolveMapsPoint($destination),
        'key'         => GOOGLE_MAPS_API_KEY,
        'units'       => 'imperial',
    ]);

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($http_code !== 200 || !$response) {
        error_log("SOTA Maps Directions HTTP $http_code origin=$origin dest=$destination");
        return null;
    }

    $data = json_decode($response, true);
    $route = $data['routes'][0] ?? null;
    $leg = $route['legs'][0] ?? null;
    if (($data['status'] ?? '') !== 'OK' || !$leg) {
        error_log("SOTA Maps Directions non-OK: " . ($data['status'] ?? '?') . " origin=$origin dest=$destination");
        return null;
    }

    $steps = [];
    foreach ($leg['steps'] as $step) {
        $instruction = trim(html_entity_decode(strip_tags(str_replace('<', ' <', $step['html_instructions'] ?? '')), ENT_QUOTES));
        $instruction = preg_replace('/\s+/', ' ', $instruction);
        if ($instruction === '') continue;
        $steps[] = [
            'instruction' => $instruction,
            'distance'    => $step['distance']['text'] ?? '',
            'duration'    => $step['duration']['text'] ?? '',
        ];
    }

    return [
        'distance_mi'  => round(($leg['distance']['value'] ?? 0) / 1609.344, 2),
        'duration_min' => round(($leg['duration']['value'] ?? 0) / 60),
        'steps'        => $steps,
    ];
}

// Get currently selected address for current planning group
function getSelectedAddress($db) {
    $current_group = getCurrentPlanningGroup($db);
    if (!$current_group) {
        return null;
    }
    
    $setting_key = 'selected_address_group_' . $current_group['id'];
    
    $stmt = $db->prepare("SELECT setting_value FROM app_settings WHERE setting_key = ?");
    $stmt->execute([$setting_key]);
    $result = $stmt->fetch();
    
    if ($result) {
        $address_id = $result['setting_value'];
        $stmt = $db->prepare("SELECT * FROM addresses WHERE id = ? AND planning_group_id = ?");
        $stmt->execute([$address_id, $current_group['id']]);
        return $stmt->fetch();
    }
    
    return null;
}

// Get current planning group from SESSION (validates membership)
function getCurrentPlanningGroup($db) {
    if (!isset($_SESSION['current_planning_group_id'])) {
        return null;
    }

    $group_id = $_SESSION['current_planning_group_id'];
    $callsign = getCurrentCallsign();

    if ($callsign) {
        // Verify user has access to this group
        $stmt = $db->prepare("
            SELECT pg.* FROM planning_groups pg
            LEFT JOIN planning_group_members pgm ON pg.id = pgm.planning_group_id
            WHERE pg.id = ? AND (pg.owner_callsign = ? OR pgm.callsign = ?)
            LIMIT 1
        ");
        $stmt->execute([$group_id, $callsign, $callsign]);
    } else {
        $stmt = $db->prepare("SELECT * FROM planning_groups WHERE id = ?");
        $stmt->execute([$group_id]);
    }

    $group = $stmt->fetch();
    if (!$group) {
        // Group not accessible, clear it from session
        unset($_SESSION['current_planning_group_id']);
        return null;
    }
    return $group;
}

// Set current planning group in SESSION
function setCurrentPlanningGroup($group_id) {
    $_SESSION['current_planning_group_id'] = $group_id;
}

// Returns 'imperial' for US/Canada callsigns, 'metric' for everyone else.
function detectUnitsFromCallsign($callsign) {
    $cs = strtoupper(trim($callsign));
    if (preg_match('/^[WKNA]\d/', $cs)) return 'imperial'; // US
    if (preg_match('/^V[EA]\d/', $cs)) return 'imperial';  // Canada
    return 'metric';
}

// Returns the logged-in user's preferred units. Reads from user_settings,
// auto-detects from callsign on first use, and caches in session.
function getUserUnits(PDO $db) {
    if (isset($_SESSION['user_units'])) return $_SESSION['user_units'];

    $cs = getCurrentCallsign();
    if (!$cs) return 'imperial';

    $row = $db->prepare("SELECT units FROM user_settings WHERE user_callsign = ?");
    $row->execute([$cs]);
    $row = $row->fetch();

    if ($row && !empty($row['units'])) {
        $_SESSION['user_units'] = $row['units'];
        return $row['units'];
    }

    // First time: detect from callsign and persist
    $units = detectUnitsFromCallsign($cs);
    $db->prepare("
        INSERT INTO user_settings (user_callsign, units) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE units = IF(units IS NULL OR units = '', VALUES(units), units)
    ")->execute([$cs, $units]);
    $_SESSION['user_units'] = $units;
    return $units;
}

// Convert distance based on group's units preference
function convertDistance($miles, $units) {
    if ($units === 'metric') {
        return round($miles * 1.60934, 2);
    }
    return $miles;
}

// Convert elevation based on group's units preference
function convertElevation($feet, $units) {
    if ($units === 'metric') {
        return round($feet * 0.3048);
    }
    return $feet;
}

// Get unit labels
function getDistanceUnit($units) {
    return $units === 'metric' ? 'km' : 'mi';
}

function getElevationUnit($units) {
    return $units === 'metric' ? 'm' : 'ft';
}

/**
 * Whether today falls within the approximate hemisphere-based winter bonus
 * window (Dec 1 - Mar 15 Northern, Jun 1 - Sep 15 Southern). SOTA doesn't
 * publish a single source for each association's exact date range, so this
 * is used to decide whether to show the bonus badge at all rather than
 * showing it year-round. Mirrored in JS as winterBonusSeasonActive() in
 * nominate.php.
 */
function isWinterBonusSeasonActive($latitude) {
    $md = (int)date('n') * 100 + (int)date('j');
    if ($latitude !== null && (float)$latitude < 0) {
        return $md >= 601 && $md <= 915;
    }
    return $md >= 1201 || $md <= 315;
}

/**
 * Tooltip text for a summit's winter bonus badge. SOTA doesn't publish a single
 * source for each association's exact winter bonus date range (~200 associations
 * each set their own in their own Association Reference Manual), so this gives a
 * hemisphere-based default rather than a false-precision guess per association.
 */
function winterBonusSeasonText($bonus_points, $latitude) {
    $season = $latitude !== null && (float)$latitude < 0
        ? 'June 1 – September 15 (Southern Hemisphere winter)'
        : 'December 1 – March 15 (Northern Hemisphere winter)';
    $pts = (int)$bonus_points;
    $label = $pts === 1 ? 'point' : 'points';
    return "+{$pts} winter bonus {$label}, typically awarded {$season}. Exact dates are set by this summit's SOTA association.";
}

/** True on the live site (sotaplanner.com). Staging and any other host are "dev mode":
 *  the passwordless callsign sign-in on login.php only exists there, never on production. */
function isProductionSite() {
    return str_ends_with(strtolower($_SERVER['HTTP_HOST'] ?? ''), 'sotaplanner.com');
}

// ── Authentication helpers ─────────────────────────────────────────────────

/** True when the signed-in user may see and change this summit row: they own or belong to the
 *  summit's dashboard, or they are in Admin Mode. $summit is a summits row (needs
 *  planning_group_id) or a summit id. Every page that takes a summit id from the request must
 *  check this before reading or changing the summit (IDs are sequential and easy to guess). */
function userCanAccessSummit($db, $summit) {
    if (isAdminMode()) return true;
    $cs = getCurrentCallsign();
    if (!$cs) return false;
    if (!is_array($summit)) {
        $st = $db->prepare("SELECT planning_group_id FROM summits WHERE id = ?");
        $st->execute([(int)$summit]);
        $summit = $st->fetch(PDO::FETCH_ASSOC);
        if (!$summit) return false;
    }
    $st = $db->prepare("
        SELECT 1 FROM planning_groups pg
        LEFT JOIN planning_group_members pgm ON pgm.planning_group_id = pg.id AND pgm.callsign = ?
        WHERE pg.id = ? AND (pg.owner_callsign = ? OR pgm.callsign IS NOT NULL)
        LIMIT 1
    ");
    $st->execute([$cs, (int)($summit['planning_group_id'] ?? 0), $cs]);
    return (bool)$st->fetchColumn();
}

/** Folder the site runs in: "/" on production, "/sotaplanner-a/" on a staging slot. */
function appBasePath(): string {
    return rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/') . '/';
}

/**
 * A summit's address, /summits/W6/SD-459 (same shape as SOTLAS). summit_route.php opens the viewer's
 * own copy when they have one, else the public page. $group_id adds ?dashboard=N only when it is not
 * the current dashboard. $extra is more query ("&saved=1", "saved=1") and/or a "#fragment".
 */
function summitUrl(string $ref, $group_id = null, string $extra = ''): string {
    $q = [];
    if ($group_id && (int)$group_id !== (int)($_SESSION['current_planning_group_id'] ?? 0)) $q[] = 'dashboard=' . (int)$group_id;
    $frag = '';
    if (($h = strpos($extra, '#')) !== false) { $frag = substr($extra, $h); $extra = substr($extra, 0, $h); }
    if (($extra = ltrim($extra, '?&')) !== '') $q[] = $extra;
    $parts = array_map('rawurlencode', explode('/', strtoupper(trim($ref)), 2));
    return appBasePath() . 'summits/' . implode('/', $parts) . ($q ? '?' . implode('&', $q) : '') . $frag;
}

/** Clean a web address a user typed before saving it: only http(s) links are kept, a bare
 *  "www.example.com/..." gets https:// added, anything else (javascript:, data:, ...) becomes null. */
function cleanUserUrl($url) {
    $url = trim((string)$url);
    if ($url === '') return null;
    if (preg_match('#^https?://#i', $url)) return $url;
    if (!preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) return 'https://' . ltrim($url, '/');
    return null;
}

/** Escaped value for an href attribute holding a user-supplied link. Returns '#' for anything
 *  that is not an http(s) address, so an old saved "javascript:" link can never run. */
function safeHref($url) {
    $url = cleanUserUrl($url);
    return $url !== null ? htmlspecialchars($url, ENT_QUOTES) : '#';
}
/** True when the browser says this request came from another website (a link or redirect
 *  on someone else's page). Actions that change data from a plain link must refuse those,
 *  so another site cannot make a signed-in user's browser add or change things.
 *  Typed addresses, bookmarks and our own pages are never refused. */
function isCrossSiteRequest() {
    $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
    if ($site !== '') return $site === 'cross-site';
    $ref = $_SERVER['HTTP_REFERER'] ?? '';
    if ($ref === '') return false;
    $ref_host = strtolower((string)parse_url($ref, PHP_URL_HOST));
    $our_host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
    $base = fn($h) => preg_replace('/^www\./', '', $h);
    return $ref_host !== '' && $base($ref_host) !== $base($our_host);
}

/** Redirect to login if no authenticated callsign in session. */
function requireLogin() {
    if (!isset($_SESSION['sota_callsign'])) {
        $redirect = urlencode(basename($_SERVER['PHP_SELF']));
        header('Location: login.php?redirect=' . $redirect);
        exit;
    }
    recordDailyVisit();
}

/** Note that the signed-in user was active today (one row per callsign per day, used by the
 *  Admin Mode returning-users dashboard). Runs at most once per session per day, and never
 *  while KI6CR is impersonating someone. */
function recordDailyVisit() {
    $today = date('Y-m-d');
    if (($_SESSION['_visit_logged'] ?? '') === $today) return;
    $_SESSION['_visit_logged'] = $today;
    if (!empty($_SESSION['_admin_mode_real_callsign'])) return;
    try {
        getDbConnection()->prepare("INSERT IGNORE INTO user_visits (callsign, visit_date) VALUES (?, ?)")
            ->execute([$_SESSION['sota_callsign'], $today]);
    } catch (Exception $e) { /* table may not exist yet, run db_migrate.php */ }
}

/** Return the currently authenticated callsign, or null. */
function getCurrentCallsign() {
    return $_SESSION['sota_callsign'] ?? null;
}

/** True if the current user has Admin Mode access to all groups. */
function isAdminMode() {
    return getCurrentCallsign() === 'KI6CR';
}

/** Podcast/demo helper: when Admin Mode's "Demo onboarding" switch is on, KI6CR is
 *  walked through the first-time-user onboarding wizard on every login. */
function isDemoOnboarding($db, $callsign = null) {
    $callsign = $callsign ?? getCurrentCallsign();
    if ($callsign !== 'KI6CR') return false;
    $stmt = $db->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'demo_onboarding_mode'");
    $stmt->execute();
    return $stmt->fetchColumn() === '1';
}

/** Rename a callsign across all tables, used when an SSO user confirms a different
 *  callsign than their SOTA account username. */
function updateUserCallsign($db, $oldCallsign, $newCallsign) {
    $tables = [
        ["UPDATE planning_groups SET owner_callsign=? WHERE owner_callsign=?",          [$newCallsign, $oldCallsign]],
        ["UPDATE planning_group_members SET callsign=? WHERE callsign=?",                [$newCallsign, $oldCallsign]],
        ["UPDATE planning_group_members SET invited_by=? WHERE invited_by=?",            [$newCallsign, $oldCallsign]],
        ["UPDATE summit_notes SET user_callsign=? WHERE user_callsign=?",                [$newCallsign, $oldCallsign]],
        ["UPDATE user_settings SET user_callsign=? WHERE user_callsign=?",               [$newCallsign, $oldCallsign]],
    ];
    foreach ($tables as [$sql, $params]) {
        $db->prepare($sql)->execute($params);
    }
    try {
        $db->prepare("UPDATE users SET callsign=? WHERE callsign=?")->execute([$newCallsign, $oldCallsign]);
    } catch (PDOException $e) {
        // New callsign already has a users row, remove the stale old row instead
        $db->prepare("DELETE FROM users WHERE callsign=?")->execute([$oldCallsign]);
    }
    $_SESSION['sota_callsign'] = $newCallsign;
}

// ── Planning group helpers ─────────────────────────────────────────────────

/** Return all planning groups the current user owns or is a member of. */
function getAllPlanningGroups($db) {
    $callsign = getCurrentCallsign();
    if (!$callsign) return [];

    $stmt = $db->prepare("
        SELECT DISTINCT pg.*
        FROM planning_groups pg
        LEFT JOIN planning_group_members pgm ON pg.id = pgm.planning_group_id
        WHERE pg.owner_callsign = :cs OR pgm.callsign = :cs2
        ORDER BY pg.id ASC
    ");
    $stmt->execute([':cs' => $callsign, ':cs2' => $callsign]);
    return $stmt->fetchAll();
}

// ── SOTA API activation history (shared by summit_detail.php and the
//    background dashboard sync) ──────────────────────────────────────────────

/** True if the cached activation list for a summit ref is still within the 24h TTL. */
function sotaActivationsCacheIsFresh($db, string $sota_ref): bool {
    $cache_key = 'sota_activations_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $sota_ref);
    $stmt = $db->prepare("SELECT updated_at FROM app_settings WHERE setting_key = ?");
    $stmt->execute([$cache_key]);
    $row = $stmt->fetch();
    return $row && (time() - strtotime($row['updated_at'])) < 86400;
}

/** Return the full list of official SOTA activations for a summit ref, using a
 *  24h cache in app_settings. Pass $allow_live_fetch = false to only use the
 *  cache (for rate-limiting bulk callers). Returns null on cache miss + no fetch,
 *  or if the SOTA API call fails. */
// Record a dashboard member's activation on a summit row. A newer date is stored; and whenever
// the stored activation is from this year the status is Activated, even if it was set back by hand.
// Returns true when the row changed.
function markSummitActivated($db, $summit_id, string $date, $callsign): bool {
    $a = $db->prepare("UPDATE summits SET last_activated_date = ?, activated_by = ?, status = 'activated'
                       WHERE id = ? AND (last_activated_date IS NULL OR last_activated_date < ?)");
    $a->execute([$date, $callsign, $summit_id, $date]);
    $old = $db->prepare("SELECT status FROM summits WHERE id = ?");
    $old->execute([$summit_id]);
    $old = $old->fetchColumn();
    $b = $db->prepare("UPDATE summits SET status = 'activated'
                       WHERE id = ? AND status <> 'activated' AND YEAR(last_activated_date) = YEAR(UTC_TIMESTAMP())");
    $b->execute([$summit_id]);
    if ($b->rowCount() > 0) {
        require_once __DIR__ . '/summit_changelog_lib.php';
        summit_log_event($db, $summit_id, 'Status', $old, 'activated', 'SOTA log');
    }
    return $a->rowCount() > 0 || $b->rowCount() > 0;
}

function fetchSotaActivations($db, string $sota_ref, bool $allow_live_fetch = true): ?array {
    $cache_key = 'sota_activations_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $sota_ref);
    $cache_stmt = $db->prepare("SELECT setting_value, updated_at FROM app_settings WHERE setting_key = ?");
    $cache_stmt->execute([$cache_key]);
    $cache_row = $cache_stmt->fetch();

    if ($cache_row && (time() - strtotime($cache_row['updated_at'])) < 86400) {
        $decoded = json_decode($cache_row['setting_value'], true);
        return is_array($decoded) ? $decoded : null;
    }

    if (!$allow_live_fetch) return null;

    $ref_parts = explode('/', $sota_ref, 2);
    if (count($ref_parts) !== 2) return null;

    $api_url = 'https://api2.sota.org.uk/api/activations/' . urlencode($ref_parts[0]) . '/' . urlencode($ref_parts[1]);
    $ctx = stream_context_create(['http' => ['timeout' => 4, 'ignore_errors' => true,
        'header' => "Accept: application/json\r\nUser-Agent: SOTAplanner/1.0\r\n"]]);
    $raw = @file_get_contents($api_url, false, $ctx);
    $fetched = $raw === false ? null : json_decode($raw, true);
    if (!is_array($fetched)) {
        // SOTA API slow or down: serve the stale copy if we have one, and push the next
        // retry ~15 minutes out so every page view doesn't wait on the timeout again.
        if ($cache_row) {
            $db->prepare("UPDATE app_settings SET updated_at = NOW() - INTERVAL 85500 SECOND WHERE setting_key = ?")
               ->execute([$cache_key]);
            $stale = json_decode($cache_row['setting_value'], true);
            return is_array($stale) ? $stale : null;
        }
        return null;
    }

    $db->prepare("INSERT INTO app_settings (setting_key, setting_value, updated_at)
        VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=NOW()")
       ->execute([$cache_key, json_encode($fetched)]);

    return $fetched;
}

/** Returns every home callsign for a dashboard's owner + members, including
 *  each member's additional callsigns (e.g. a separate DX license held in
 *  another country) from their user profile, for matching against SOTA
 *  activation logs via sotaCallsignMatchesHome(). */
function getGroupHomeCallsigns($db, int $group_id): array {
    $stmt = $db->prepare("
        SELECT callsign FROM planning_group_members WHERE planning_group_id = ?
        UNION
        SELECT owner_callsign FROM planning_groups WHERE id = ?
    ");
    $stmt->execute([$group_id, $group_id]);
    $callsigns = array_map('strtoupper', array_column($stmt->fetchAll(), 'callsign'));
    if (empty($callsigns)) return [];

    $placeholders = implode(',', array_fill(0, count($callsigns), '?'));
    $ustmt = $db->prepare("SELECT additional_callsigns FROM users WHERE callsign IN ($placeholders)");
    $ustmt->execute($callsigns);
    foreach ($ustmt->fetchAll() as $row) {
        if (empty($row['additional_callsigns'])) continue;
        foreach (explode(',', $row['additional_callsigns']) as $extra) {
            $extra = strtoupper(trim($extra));
            if ($extra !== '') $callsigns[] = $extra;
        }
    }
    return array_values(array_unique($callsigns));
}

/** Match an operating callsign (as logged on an activation, e.g. "KI6CR/P" or
 *  "HB9/KI6CR/P" for a DX trip needing only a prefix/suffix change) against a
 *  list of home callsigns. Splits on "/" and checks each segment for an exact
 *  match, since a portable suffix or country prefix can appear on either side
 *  and can't be reliably guessed from format alone. A vacation callsign that's
 *  an entirely new license (no shared segment) correctly won't match. Returns
 *  the matched home callsign, or null. */
function sotaCallsignMatchesHome(string $opCallsign, array $homeCallsigns): ?string {
    $opCallsign = strtoupper(trim($opCallsign));
    if ($opCallsign === '') return null;
    foreach (explode('/', $opCallsign) as $part) {
        if (in_array($part, $homeCallsigns, true)) return $part;
    }
    return null;
}

// GPX PROCESSING FUNCTIONS
// Elevation gain/loss (meters) from a list of elevations, ignoring wobble smaller than
// $threshold_m. Summing every tiny up-step counts GPS/terrain-model noise as climbing and
// roughly doubles the gain on a typical track; a point only counts once it is at least
// $threshold_m above/below the last counted one (5 m matches apps like Gaia GPS).
function gpx_smoothed_gain_loss(array $eles, $threshold_m = 5.0) {
    $gain = 0.0; $loss = 0.0;
    if (count($eles) < 2) return [$gain, $loss];
    $ref = $eles[0];
    foreach ($eles as $e) {
        $d = $e - $ref;
        if ($d >= $threshold_m) { $gain += $d; $ref = $e; }
        elseif ($d <= -$threshold_m) { $loss += -$d; $ref = $e; }
    }
    return [$gain, $loss];
}

function analyze_gpx_track($gpx_file_path, $summit_ref = null) {
    $stationary_threshold = 0.3;
    $activation_zone_radius = 50;
    $rest_threshold_seconds = 180;
    
    $gpx_content = @file_get_contents($gpx_file_path);
    if (!$gpx_content) return null;
    
    $xml = @simplexml_load_string($gpx_content);
    if (!$xml) return null;
    
    $xml->registerXPathNamespace('gpx', 'http://www.topografix.com/GPX/1/1');

    // Support both track points (<trkpt>) and route points (<rtept>)
    $trackpoints = $xml->xpath('//gpx:trkpt');
    if (!$trackpoints || count($trackpoints) < 2) {
        $trackpoints = $xml->xpath('//gpx:rtept');
    }

    if (!$trackpoints || count($trackpoints) < 2) return null;

    $points = [];
    $max_elevation = -999999;
    $min_elevation = 999999;
    $summit_lat = null;
    $summit_lon = null;

    // Detect real timestamps: points must have parseable times that actually differ.
    // Some apps (e.g. Gaia GPS routes) stamp every point with the same time, treat as route-only.
    $has_timestamps = false;
    $sample = array_slice($trackpoints, 0, min(10, count($trackpoints)));
    $sampled_times = [];
    foreach ($sample as $sp) {
        $t = strtotime((string)$sp->time);
        if ($t !== false && !empty((string)$sp->time)) {
            $sampled_times[] = $t;
        }
    }
    if (count($sampled_times) >= 2 && count(array_unique($sampled_times)) > 1) {
        $has_timestamps = true;
    }

    foreach ($trackpoints as $point) {
        $lat = floatval($point['lat']);
        $lon = floatval($point['lon']);
        $ele = floatval($point->ele);
        $time = $has_timestamps ? strtotime((string)$point->time) : 0;

        $points[] = [
            'lat' => $lat,
            'lon' => $lon,
            'ele' => $ele,
            'time' => $time
        ];
        
        if ($ele > $max_elevation) {
            $max_elevation = $ele;
            $summit_lat = $lat;
            $summit_lon = $lon;
        }
        if ($ele < $min_elevation) {
            $min_elevation = $ele;
        }
    }
    
    $activation_zone_polygon = null;
    $using_api = false;
    $activation_zone_method = 'radius';
    
    if ($summit_ref) {
        $sota_api_url = 'https://api2.sota.org.uk/api/summits/' . urlencode($summit_ref);
        $sota_response = @file_get_contents($sota_api_url);
        
        if ($sota_response) {
            $sota_data = json_decode($sota_response, true);
            if ($sota_data && isset($sota_data['latitude'])) {
                $summit_lat = floatval($sota_data['latitude']);
                $summit_lon = floatval($sota_data['longitude']);
                $max_elevation = floatval($sota_data['altM']);
            }
        }
        
        $api_result = get_activation_zone_from_api($summit_ref, $summit_lat, $summit_lon, $max_elevation);
        if ($api_result && isset($api_result['polygon'])) {
            $activation_zone_polygon = $api_result['polygon'];
            $using_api = true;
            $activation_zone_method = $api_result['source'] ?? 'api';
        }
    }
    
    $total_time = 0;
    $hiking_time = 0;
    $activation_time = 0;
    $rest_break_time = 0;
    $total_distance = 0;
    $hiking_distance = 0;
    $elevation_gain = 0;
    $elevation_loss = 0;
    [$elevation_gain, $elevation_loss] = gpx_smoothed_gain_loss(array_column($points, 'ele'));
    
    $current_rest_start = null;
    $current_rest_duration = 0;
    
    for ($i = 1; $i < count($points); $i++) {
        $prev_point = $points[$i - 1];
        $curr_point = $points[$i];
        
        $distance = haversine_distance(
            $prev_point['lat'], $prev_point['lon'],
            $curr_point['lat'], $curr_point['lon']
        );
        
        $time_diff = $has_timestamps ? ($curr_point['time'] - $prev_point['time']) : 0;
        // Repeated or backwards times (rounded to the minute, edited tracks): still part of the route, no speed to measure
        if ($has_timestamps && $time_diff <= 0) { $total_distance += $distance; continue; }
        
        $speed = ($has_timestamps && $time_diff > 0) ? ($distance / 1000) / ($time_diff / 3600) : 0;
        
        $in_activation_zone = false;
        
        if ($using_api && $activation_zone_polygon) {
            $polygon_coords = is_array($activation_zone_polygon[0][0]) 
                ? $activation_zone_polygon[0] 
                : $activation_zone_polygon;
            $in_activation_zone = point_in_polygon(
                $curr_point['lat'], $curr_point['lon'], $polygon_coords
            );
        } else {
            $dist_from_summit = haversine_distance(
                $summit_lat, $summit_lon,
                $curr_point['lat'], $curr_point['lon']
            );
            $in_activation_zone = ($dist_from_summit <= $activation_zone_radius);
        }
        
        $total_distance += $distance;
        $total_time += $time_diff;
        
        $is_stationary = ($speed <= $stationary_threshold);
        
        if ($in_activation_zone) {
            $activation_time += $time_diff;
            $current_rest_start = null;
            $current_rest_duration = 0;
        } else if ($is_stationary) {
            if ($current_rest_start === null) {
                $current_rest_start = $prev_point['time'];
                $current_rest_duration = $time_diff;
            } else {
                $current_rest_duration += $time_diff;
            }
            
            $hiking_time += $time_diff;
            
            $was_below = ($current_rest_duration - $time_diff) < $rest_threshold_seconds;
            $is_above = $current_rest_duration >= $rest_threshold_seconds;
            
            if ($was_below && $is_above) {
                $rest_break_time += $current_rest_duration;
            } else if ($is_above) {
                $rest_break_time += $time_diff;
            }
        } else {
            $hiking_time += $time_diff;
            $hiking_distance += $distance;
            $current_rest_start = null;
            $current_rest_duration = 0;
        }
    }
    
    $avg_speed = $total_time > 0 ? ($total_distance / 1000) / ($total_time / 3600) : 0;
    $hiking_speed = $hiking_time > 0 ? ($hiking_distance / 1000) / ($hiking_time / 3600) : 0;

    // Auto-detect track type from start/end elevation vs. the elevation range.
    // Threshold: if an endpoint is within 25% of the range from min (low) or max (high),
    // it qualifies as "low" or "high". ascent = low→high, descent = high→low, else round-trip.
    $detected_track_type = 'round-trip';
    // Default to first point, overridden below if elevation data is reliable
    $detected_trailhead_lat = count($points) > 0 ? $points[0]['lat'] : null;
    $detected_trailhead_lon = count($points) > 0 ? $points[0]['lon'] : null;
    if (count($points) >= 2 && ($max_elevation - $min_elevation) > 5) {
        $ele_range = $max_elevation - $min_elevation;
        $threshold = $ele_range * 0.25;
        $start_ele = $points[0]['ele'];
        $end_ele   = $points[count($points) - 1]['ele'];

        $start_is_low  = ($start_ele - $min_elevation) <= $threshold;
        $start_is_high = ($max_elevation - $start_ele) <= $threshold;
        $end_is_low    = ($end_ele   - $min_elevation) <= $threshold;
        $end_is_high   = ($max_elevation - $end_ele)   <= $threshold;

        if ($start_is_low && $end_is_high) {
            $detected_track_type = 'ascent';
            $detected_trailhead_lat = $points[0]['lat'];
            $detected_trailhead_lon = $points[0]['lon'];
        } elseif ($start_is_high && $end_is_low) {
            $detected_track_type = 'descent';
            $detected_trailhead_lat = $points[count($points) - 1]['lat'];
            $detected_trailhead_lon = $points[count($points) - 1]['lon'];
        } else {
            $detected_track_type = 'round-trip';
            // Trailhead is whichever end is lower elevation
            if ($start_ele <= $end_ele) {
                $detected_trailhead_lat = $points[0]['lat'];
                $detected_trailhead_lon = $points[0]['lon'];
            } else {
                $detected_trailhead_lat = $points[count($points) - 1]['lat'];
                $detected_trailhead_lon = $points[count($points) - 1]['lon'];
            }
        }
    }

    return [
        'total_time' => $total_time,
        'hiking_time' => $hiking_time,
        'activation_time' => $activation_time,
        'rest_break_time' => $rest_break_time,
        'total_distance' => $total_distance / 1000,
        'hiking_distance' => $hiking_distance / 1000,
        'max_elevation' => $max_elevation,
        'min_elevation' => $min_elevation,
        'elevation_gain' => $elevation_gain,
        'elevation_loss' => $elevation_loss,
        'avg_speed' => $avg_speed,
        'hiking_speed' => $hiking_speed,
        'num_points' => count($points),
        'summit_lat' => $summit_lat,
        'summit_lon' => $summit_lon,
        'using_api' => $using_api,
        'activation_zone_polygon' => $activation_zone_polygon ? json_encode($activation_zone_polygon) : null,
        'activation_zone_method' => $activation_zone_method,
        'has_timestamps' => $has_timestamps,
        'track_type' => $detected_track_type,
        'trailhead_lat' => $detected_trailhead_lat,
        'trailhead_lon' => $detected_trailhead_lon,
    ];
}

// Returns the best available activation zone polygon for a summit, preferring
// SOTLAS's high-precision (~1m) terrain-derived boundary (az.sotl.as) and falling
// back to the older SRTM-based Activation.Zone API. Result is cached permanently
// in activation_zone_cache since these boundaries don't change once computed.
function get_activation_zone_from_api($summit_ref, $lat, $lon, $elevation) {
    $ref_key = strtoupper(trim($summit_ref));
    $db = getDbConnection();

    $stmt = $db->prepare("SELECT polygon, source FROM activation_zone_cache WHERE sota_ref = ?");
    $stmt->execute([$ref_key]);
    $cached = $stmt->fetch();
    if ($cached) {
        $polygon = json_decode($cached['polygon'], true);
        if ($polygon) return ['polygon' => $polygon, 'source' => $cached['source']];
    }

    $result = get_sotlas_az_polygon($ref_key);
    $source = 'sotlas';

    if (!$result) {
        $result = _get_activation_zone_from_activationzone_api($ref_key, $lat, $lon, $elevation);
        $source = 'activation_zone';
    }

    if (!$result || !isset($result['polygon'])) return null;

    // last_sotlas_check is set here too since a SOTLAS lookup was just attempted above
    // (whether or not it succeeded), the upgrade cron uses it to avoid re-checking
    // a summit we already just confirmed has no SOTLAS boundary yet.
    $stmt = $db->prepare("
        INSERT INTO activation_zone_cache (sota_ref, polygon, source, last_sotlas_check)
        VALUES (?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE polygon = VALUES(polygon), source = VALUES(source), fetched_at = CURRENT_TIMESTAMP, last_sotlas_check = NOW()
    ");
    $stmt->execute([$ref_key, json_encode($result['polygon']), $source]);

    return ['polygon' => $result['polygon'], 'source' => $source];
}

// SOTLAS high-precision activation zone (az.sotl.as), returns null if unavailable
// for this summit. Note: the object storage behind az.sotl.as returns HTTP 403
// (not 404) when no polygon exists, so any non-200 response is treated as "not found".
function get_sotlas_az_polygon($summit_ref) {
    $parts = explode('/', $summit_ref, 2);
    if (count($parts) !== 2) return null;
    $assoc = $parts[0];

    $region_parts = explode('-', $parts[1], 2);
    if (count($region_parts) !== 2) return null;
    $region = $region_parts[0];
    $number = $region_parts[1];

    $url = 'https://az.sotl.as/' . rawurlencode($assoc) . '/' . rawurlencode($region) . '/' . rawurlencode($number) . '.geojson';

    $context = stream_context_create(['http' => [
        'method'        => 'GET',
        'header'        => "Accept: application/json\r\n",
        'timeout'       => 10,
        'user_agent'    => 'SOTAPlanner/1.0',
        'ignore_errors' => true,
    ]]);

    $raw = @file_get_contents($url, false, $context);
    if ($raw === false || $raw === '') return null;

    $status_line = $http_response_header[0] ?? '';
    if (!preg_match('/\s200\s/', $status_line)) return null;

    $data = json_decode($raw, true);
    if (!$data) return null;

    $coords = $data['geometry']['coordinates']
        ?? $data['coordinates']
        ?? $data['features'][0]['geometry']['coordinates']
        ?? null;

    return $coords ? ['polygon' => $coords] : null;
}

// SRTM-based Activation.Zone API (api.activation.zone), fallback when SOTLAS has no boundary
function _get_activation_zone_from_activationzone_api($summit_ref, $lat, $lon, $elevation) {
    // API requires the dash removed from the summit code (W6/CT-170 → W6/CT170)
    $ref_clean = str_replace('-', '', $summit_ref);

    $payload = json_encode([
        'summit_ref'            => $ref_clean,
        'summit_lat'            => floatval($lat),
        'summit_long'           => floatval($lon),
        'summit_alt'            => intval(round($elevation)), // must be integer meters
        'deg_delta'             => 0.040,   // matches activation.zone web UI default (~4.4km search radius)
        'sota_summit_alt_thres' => 25,      // SOTA rule: 25m vertical drop defines zone
    ]);

    $context = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\nAccept: application/json\r\n",
        'content'       => $payload,
        'timeout'       => 15,
        'user_agent'    => 'SOTAPlanner/1.0',
        'ignore_errors' => true,
    ]]);

    $raw = @file_get_contents('https://api.activation.zone', false, $context);
    if (!$raw) return null;

    $data = json_decode($raw, true);
    if (!$data) return null;

    $polygon = _extract_az_polygon($data);
    return $polygon ? ['polygon' => $polygon] : null;
}

// Parse all known response shapes from api.activation.zone
function _extract_az_polygon($data) {
    // Top-level coordinates or geometry
    if (isset($data['coordinates'])) return $data['coordinates'];
    if (isset($data['geometry']['coordinates'])) return $data['geometry']['coordinates'];

    if (!isset($data['az'])) return null;
    $az = $data['az'];

    if (is_array($az)) {
        if (isset($az['coordinates']))            return $az['coordinates'];
        if (isset($az['geometry']['coordinates'])) return $az['geometry']['coordinates'];
        if (isset($az[0]['geometry']['coordinates'])) return $az[0]['geometry']['coordinates'];
        // Direct coordinate array [[lon,lat], ...]
        if (isset($az[0]) && is_array($az[0])) return $az;
    }

    if (is_string($az)) {
        // WKT: POLYGON ((lon lat, lon lat, ...))
        if (preg_match('/POLYGON\s*\(\(([^)]+)\)\)/i', $az, $m)) {
            $coords = [];
            foreach (explode(',', $m[1]) as $pair) {
                $parts = preg_split('/\s+/', trim($pair));
                if (count($parts) >= 2) {
                    $coords[] = [floatval($parts[0]), floatval($parts[1])]; // [lon, lat] GeoJSON order
                }
            }
            if ($coords) return [$coords]; // wrap to match GeoJSON Polygon coordinates format
        }
        // JSON-encoded string
        $decoded = json_decode($az, true);
        if ($decoded) {
            if (isset($decoded['coordinates']))            return $decoded['coordinates'];
            if (isset($decoded['geometry']['coordinates'])) return $decoded['geometry']['coordinates'];
        }
    }

    return null;
}

// Downsample a GPX file's track points for lightweight map display.
function extractGpxPath($filepath, $maxPoints = 250) {
    if (!$filepath || !file_exists($filepath)) return null;
    $content = @file_get_contents($filepath);
    if (!$content) return null;
    preg_match_all('/lat="([\d.\-]+)"\s+lon="([\d.\-]+)"/i', $content, $m);
    if (empty($m[1])) return null;
    $total = count($m[1]);
    $pts = [];
    $step = max(1, (int)ceil($total / $maxPoints));
    for ($i = 0; $i < $total; $i += $step) {
        $pts[] = [(float)$m[1][$i], (float)$m[2][$i]];
    }
    if (($i - $step) < ($total - 1)) {
        $pts[] = [(float)$m[1][$total-1], (float)$m[2][$total-1]];
    }
    return $pts;
}

function haversine_distance($lat1, $lon1, $lat2, $lon2) {
    $earth_radius = 6371000;
    
    $lat1 = deg2rad($lat1);
    $lon1 = deg2rad($lon1);
    $lat2 = deg2rad($lat2);
    $lon2 = deg2rad($lon2);
    
    $dlat = $lat2 - $lat1;
    $dlon = $lon2 - $lon1;
    
    $a = sin($dlat/2) * sin($dlat/2) + 
         cos($lat1) * cos($lat2) * 
         sin($dlon/2) * sin($dlon/2);
    
    $c = 2 * atan2(sqrt($a), sqrt(1-$a));
    
    return $earth_radius * $c;
}

function point_in_polygon($lat, $lon, $polygon) {
    $num_vertices = count($polygon);
    $inside = false;
    
    $p1lat = $polygon[0][1];
    $p1lon = $polygon[0][0];
    
    for ($i = 1; $i <= $num_vertices; $i++) {
        $p2lat = $polygon[$i % $num_vertices][1];
        $p2lon = $polygon[$i % $num_vertices][0];
        
        if ($lat > min($p1lat, $p2lat)) {
            if ($lat <= max($p1lat, $p2lat)) {
                if ($lon <= max($p1lon, $p2lon)) {
                    if ($p1lat != $p2lat) {
                        $xinters = ($lat - $p1lat) * ($p2lon - $p1lon) / ($p2lat - $p1lat) + $p1lon;
                    }
                    if ($p1lon == $p2lon || $lon <= $xinters) {
                        $inside = !$inside;
                    }
                }
            }
        }
        $p1lat = $p2lat;
        $p1lon = $p2lon;
    }
    
    return $inside;
}

function logActivity($db, $event_type, $subject = '', $detail = '', $group_name = '') {
    $callsign   = $_SESSION['sota_callsign']   ?? '?';
    $login_type = $_SESSION['sota_login_type'] ?? 'unknown';
    $ip         = $_SERVER['REMOTE_ADDR']      ?? '';

    try {
        $db->prepare("
            INSERT INTO activity_log (callsign, login_type, event_type, subject, detail, group_name, ip_address)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ")->execute([$callsign, $login_type, $event_type,
                     substr($subject, 0, 255), substr($detail, 0, 255),
                     substr($group_name, 0, 255), $ip]);
        // Privacy policy promise: IP addresses are kept for 90 days, then cleared (the event stays).
        // Done now and then here instead of in a cron so every copy of the site keeps to it.
        if (mt_rand(1, 50) === 1) {
            $db->exec("UPDATE activity_log SET ip_address = NULL WHERE ip_address IS NOT NULL AND event_time < NOW() - INTERVAL 90 DAY");
        }
    } catch (PDOException $e) { /* table may not exist yet, run db_migrate.php */ }

    // Flat log file outside web root, survives DB resets. No IP address here (it is never trimmed).
    $log_path = dirname(__DIR__) . '/logs/sotaplanner_activity.log';
    @mkdir(dirname($log_path), 0750, true);
    @file_put_contents(
        $log_path,
        implode("\t", [date('Y-m-d H:i:s'), $callsign, $login_type, $event_type, $subject, $detail, $group_name]) . "\n",
        FILE_APPEND | LOCK_EX
    );
}

// Keeps trail_data_growth_log in sync with the same 3-bucket "community trail
// data" definition login.php uses for its stat: GPX library tracks with a
// trailhead, drive-up summits, and manually-researched summits. Re-running this
// is cheap and idempotent (INSERT IGNORE + UNIQUE sota_ref), so no hooks are
// needed elsewhere, new data from any source (cron imports, nominations, manual
// edits) gets picked up the next time this runs. Gated to once/24h via app_settings.
function reconcileTrailDataGrowthLog($db) {
    $row = $db->query("SELECT updated_at FROM app_settings WHERE setting_key = 'trail_data_log_reconciled_at'")->fetch();
    if ($row && strtotime($row['updated_at']) > time() - 86400) return;

    try {
        $db->exec("
            INSERT IGNORE INTO trail_data_growth_log (sota_ref, name, points, latitude, longitude, source, first_seen_date)
            SELECT g.sota_ref, MAX(s.name), MAX(s.points), MAX(g.summit_lat), MAX(g.summit_lon), 'gpx_track', MIN(g.imported_at)
            FROM global_gpx_tracks g
            LEFT JOIN summits s ON s.sota_ref = g.sota_ref
            WHERE g.trailhead_lat IS NOT NULL AND g.trailhead_lon IS NOT NULL
            GROUP BY g.sota_ref
        ");
        $db->exec("
            INSERT IGNORE INTO trail_data_growth_log (sota_ref, name, points, latitude, longitude, source, first_seen_date)
            SELECT sota_ref, MAX(name), MAX(points), MAX(latitude), MAX(longitude), 'drive_up', COALESCE(MIN(nominated_date), NOW())
            FROM summits
            WHERE difficulty = 'drive-up' AND sota_ref IS NOT NULL AND sota_ref != ''
              AND CONVERT(sota_ref USING utf8mb4) COLLATE utf8mb4_general_ci NOT IN
                  (SELECT CONVERT(sota_ref USING utf8mb4) COLLATE utf8mb4_general_ci FROM trail_data_growth_log)
            GROUP BY sota_ref
        ");
        $db->exec("
            INSERT IGNORE INTO trail_data_growth_log (sota_ref, name, points, latitude, longitude, source, first_seen_date)
            SELECT sota_ref, MAX(name), MAX(points), MAX(latitude), MAX(longitude), 'manual_research', COALESCE(MIN(nominated_date), NOW())
            FROM summits
            WHERE sota_ref IS NOT NULL AND sota_ref != ''
              AND trailhead_lat IS NOT NULL AND trailhead_lng IS NOT NULL
              AND (hike_distance_mi IS NOT NULL OR hike_time_up_min IS NOT NULL OR hike_elevation_gain_ft IS NOT NULL)
              AND difficulty != 'drive-up'
              AND CONVERT(sota_ref USING utf8mb4) COLLATE utf8mb4_general_ci NOT IN
                  (SELECT CONVERT(sota_ref USING utf8mb4) COLLATE utf8mb4_general_ci FROM trail_data_growth_log)
            GROUP BY sota_ref
        ");
        $db->prepare("
            INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('trail_data_log_reconciled_at', '1', NOW())
            ON DUPLICATE KEY UPDATE setting_value = '1', updated_at = NOW()
        ")->execute();
    } catch (PDOException $e) { /* table may not exist yet, run db_migrate.php */ }
}

function format_time_duration($seconds) {
    if ($seconds < 60) {
        return $seconds . 's';
    }
    
    $hours = floor($seconds / 3600);
    $minutes = floor(($seconds % 3600) / 60);
    
    if ($hours > 0) {
        return $hours . 'h ' . $minutes . 'm';
    }
    
    return $minutes . 'm';
}

// Beta tester list (Admin Mode) and the BETA tag on the user chip
require_once __DIR__ . "/beta_lib.php";

// Shared footer: safety note, legal links, accessibility helpers (site_footer())
require_once __DIR__ . "/site_footer.php";
