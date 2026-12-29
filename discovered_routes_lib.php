<?php
/**
 * Discovered routes on the summit page (branch discovered-routes, started 2026-11-24).
 * Design notes: research/discovered-routes-picker.md.
 *
 * Trail discovery (trail_discovery_lib.php, Admin Mode) saves every candidate route of a test run as a gzip file.
 * "Publishing" a run (discovered_publish.php) copies its summits into discovered_summits / discovered_routes and
 * writes a slim copy of each file to sota_discovered/published/. The summit page panel reads them through
 * discovered_routes.php.
 *
 * Who sees it:
 *  - Launch switch app_settings 'discovered_routes_public' (OFF until Four Days in May 2027): when on, everyone.
 *  - Before launch: Admin Mode only, and on the summit page only while Admin Mode's "Discovery mode" is switched on
 *    (app_settings 'discovery_mode_<CALLSIGN>'), so the regular summit page stays exactly as it is otherwise.
 *
 * This file never edits trail discovery itself; it only reads the run files.
 */

const DR_SHOWN = 3;   // routes offered on the summit page

/* ───────────────────────── switches ───────────────────────── */

/** The page's own database connection when it gave one (dr_verify_ids, dr_render_panel), so reading the switches opens no second one. */
function dr_db(?PDO $use = null) {
    static $db = null;
    if ($use) $db = $use;
    return $db ?: ($db = getDbConnection());
}

function dr_setting($key) {
    try {
        $st = dr_db()->prepare("SELECT setting_value FROM app_settings WHERE setting_key = ?");
        $st->execute([$key]);
        return $st->fetchColumn();
    } catch (Throwable $e) { return false; }
}

/** The launch switch. Off until Four Days in May 2027. */
function dr_public() {
    static $v = null;
    if ($v === null) $v = dr_setting('discovered_routes_public') === '1';
    return $v;
}

/** Beta switch (Chris, 2026-12-20): beta testers see discovered routes and Find routes. Off until Chris turns it on
 *  (discovered_publish.php); the public launch switch stays off until Four Days in May 2027. */
function dr_beta() {
    static $v = null;
    if ($v === null) $v = dr_setting('discovered_routes_beta') === '1';
    return $v;
}

/** A beta tester (or Admin Mode, like every other beta feature) while the beta switch is on. With the switch off, Admin Mode
 *  still has its own Discovery mode switch. */
function dr_beta_user() {
    return dr_beta() && canSeeBeta();
}

/** May this user read discovered routes at all? */
function dr_can_see() {
    return dr_public() || isAdminMode() || dr_beta_user();
}

/** Tag next to discovered routes before launch: Discovery mode for Admin Mode, Beta for testers. */
function dr_tag_html() {
    if (dr_public()) return '';
    return (isAdminMode() && !dr_beta()) ? '<span class="dr-mode-tag" title="Only Admin Mode sees this until the launch switch is turned on">Discovery mode</span>'
                         : '<span class="dr-mode-tag" title="Only beta testers see this for now">Beta</span>';
}

/** Admin Mode's personal "Discovery mode" switch (remembered per callsign). */
function dr_mode_on() {
    static $v = null;
    if ($v === null) $v = isAdminMode() && dr_setting('discovery_mode_' . getCurrentCallsign()) === '1';
    return $v;
}

function dr_set_mode($on) {
    $db = getDbConnection();
    $db->prepare("INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
       ->execute(['discovery_mode_' . getCurrentCallsign(), $on ? '1' : '0']);
}

/** Does the summit page show the panel? Public after launch; before that Admin Mode with Discovery mode on, or beta testers. */
function dr_panel_on() {
    return dr_public() || dr_mode_on() || dr_beta_user();
}

/** User chip menu item for Admin Mode: switches Discovery mode on or off and comes back to this page. */
function dr_menu_link() {
    if (!isAdminMode()) return '';
    $on = dr_mode_on();
    $back = $_SERVER['REQUEST_URI'] ?? 'index.php';
    $href = 'discovered_routes.php?action=mode&on=' . ($on ? '0' : '1') . '&back=' . rawurlencode($back);
    return '<a href="' . htmlspecialchars($href) . '">Discovery mode: ' . ($on ? 'On' : 'Off') . '</a>';
}

/* ───────────────────────── files ───────────────────────── */

/** Private folder shared by production and staging, one level above the web roots (same as trail discovery). */
function dr_store_dir() {
    $home = file_exists(dirname(__DIR__) . '/sotaplanner_secrets.php') ? dirname(__DIR__) : dirname(dirname(__DIR__));
    return $home . '/sota_discovered';
}

function dr_ref_file($ref) {
    return preg_replace('/[^A-Z0-9_-]/', '_', strtoupper($ref)) . '.json.gz';
}

/** A trail discovery run file ('runs/<run>/<REF>.json.gz'), read only. */
function dr_load_run_file($rel) {
    if (!preg_match('#^runs/\d+/[A-Z0-9_-]+\.json\.gz$#', (string)$rel)) return null;
    $raw = @file_get_contents(dr_store_dir() . '/' . $rel);
    if ($raw === false) return null;
    $j = json_decode((string)@gzdecode($raw), true);
    return is_array($j) ? $j : null;
}

function dr_load_published($rel) {
    if (!preg_match('#^published/[A-Z0-9_-]+\.json\.gz$#', (string)$rel)) return null;
    $raw = @file_get_contents(dr_store_dir() . '/' . $rel);
    if ($raw === false) return null;
    $j = json_decode((string)@gzdecode($raw), true);
    return is_array($j) ? $j : null;
}

/* ───────────────────────── labels ───────────────────────── */

/** paved, dirt, lot or trailhead (a mapped lot wins over the road it sits on). */
function dr_start_kind(array $c) {
    if (!empty($c['lot'])) return ($c['lot']['k'] ?? '') === 'T' ? 'trailhead' : 'lot';
    return in_array($c['cls'] ?? '', ['paved', 'dirt'], true) ? $c['cls'] : 'walk';
}

/** Plain-English name of a route's starting point. */
function dr_start_label(array $c) {
    $lotName = trim((string)($c['lot']['name'] ?? ''));
    switch (dr_start_kind($c)) {
        case 'trailhead': return $lotName !== '' ? 'Trailhead: ' . $lotName : 'Mapped trailhead';
        case 'lot':       return $lotName !== '' ? 'Parking: ' . $lotName : 'Mapped parking lot';
        case 'dirt':      return 'Dirt road' . dr_road_suffix($c['road'] ?? '');
        case 'paved':     return 'Paved road' . dr_road_suffix($c['road'] ?? '');
    }
    return 'Path end';
}

/** "unclassified, asphalt" → " (unclassified)": just the road class, which is what people recognise. */
function dr_road_suffix($road) {
    $first = trim(explode(',', (string)$road)[0]);
    $names = ['residential' => 'residential street', 'unclassified' => 'minor road', 'track' => 'track', 'service' => 'service road',
              'tertiary' => 'local road', 'secondary' => 'main road', 'primary' => 'highway', 'trunk' => 'highway'];
    return $first !== '' ? ' (' . ($names[$first] ?? str_replace('_', ' ', $first)) . ')' : '';
}

/** Three levels (Chris, 2026-11-24): same cut points as trail discovery's summit bands. */
function dr_band($conf) {
    if ($conf === null) return null;
    return $conf >= 70 ? 'high' : ($conf >= 40 ? 'medium' : 'low');
}

/* ───────────────────────── publishing ───────────────────────── */

/**
 * The 3 routes to show, highest confidence first. Uses the run's own pick when it has one,
 * otherwise the 3 highest confidence routes.
 */
function dr_pick(array $d) {
    $cands = $d['candidates'] ?? [];
    $pick = array_values(array_filter((array)($d['chosen'] ?? []), fn($i) => isset($cands[$i])));
    if (!$pick) $pick = array_keys($cands);
    dr_sort_routes($pick, $cands);
    return array_slice($pick, 0, DR_SHOWN);
}

/**
 * Display order of routes: highest confidence first, but a dirt road that reaches (nearly) to the summit
 * ('unranked', td_unranked()) always comes after the real hikes, so a maybe-gated road is never Route 1
 * (Chris, 2026-12-20, after Mt. Carmel W1/HH-002 showed a 0 minute gravel path as Route 1).
 */
function dr_sort_routes(array &$idx, array $cands) {
    usort($idx, fn($a, $b) => (int)!empty($cands[$a]['unranked']) <=> (int)!empty($cands[$b]['unranked'])
        ?: ($cands[$b]['confidence'] ?? 0) <=> ($cands[$a]['confidence'] ?? 0) ?: $a <=> $b);
}

/** Run id of a summit published by Auto-Discover: minus the time of the search, so each one is unique and votes on an
 *  earlier result never land on the routes of a later one (votes are keyed by summit, run and route number). */
function dr_ondemand_run_id() { return -time(); }

/**
 * Publish every summit of one trail discovery run. A summit published earlier (from any run) is replaced;
 * the run files themselves are never touched, so they remain the history.
 * Returns ['published' => n, 'replaced' => n, 'none' => n, 'skipped' => n, 'errors' => [..]].
 */
function dr_publish_run(PDO $db, $run_id, $by, ?callable $progress = null) {
    $run_id = (int)$run_id;
    $out = ['published' => 0, 'replaced' => 0, 'none' => 0, 'skipped' => 0, 'routes' => 0, 'errors' => []];
    $dir = dr_store_dir() . '/published';
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) { $out['errors'][] = 'Cannot create ' . $dir; return $out; }

    $rows = $db->prepare("SELECT sota_ref, file, created_at FROM trail_disc_results WHERE run_id = ? AND status = 'ok' AND file IS NOT NULL ORDER BY sota_ref");
    $rows->execute([$run_id]);
    $rows = $rows->fetchAll();
    $settings = $db->prepare("SELECT settings_json FROM trail_disc_runs WHERE id = ?");
    $settings->execute([$run_id]);
    $settings = $settings->fetchColumn() ?: null;

    foreach ($rows as $n => $row) {
        $d = dr_load_run_file($row['file']);
        if (!$d || empty($d['ok'])) { $out['skipped']++; continue; }
        $r = dr_publish_one($db, $d, $run_id, $settings, $row['created_at'], $by, $row['sota_ref']);
        if (!$r['ok']) { $out['errors'][] = $r['error']; continue; }
        $out['published']++;
        $out['routes'] += $r['routes'];
        if ($r['replaced']) $out['replaced']++;
        if (!$r['routes']) $out['none']++;
        if ($progress) $progress($n + 1, count($rows), $r['ref']);
    }
    return $out;
}

/**
 * Publish one summit's trail discovery result ($d from td_discover() or a run file), replacing whatever was published
 * for it before. Used by dr_publish_run() and by Auto-Discover on the summit page (find_routes.php, run id dr_ondemand_run_id()).
 * Returns ['ok' => bool, 'ref', 'routes' => n, 'replaced' => bool, 'error'].
 */
function dr_publish_one(PDO $db, array $d, $run_id, $settings_json, $searched_at, $by, $ref = '') {
    $ref = strtoupper($d['summit']['ref'] ?? $ref);
    $cands = array_values($d['candidates'] ?? []);
    $d['candidates'] = $cands;
    $shown = dr_pick($d);
    $slim = [];
    foreach ($cands as $c) {
        $slim[] = array_intersect_key($c, array_flip(['cls', 'lat', 'lon', 'road', 'hits', 'dist_m', 'gain_m', 'drop_m', 'time_min',
            'summit_gap_m', 'offtrail_m', 'sac', 'route', 'lot', 'closed', 'driveup', 'unranked', 'car', 'car_blocked', 'pk_m', 'pkT_m', 'confidence', 'reasons']));
    }
    $conf = isset($d['confidence']) ? (int)$d['confidence'] : null;
    $pub = [
        'ref' => $ref, 'run_id' => $run_id, 'summit' => $d['summit'], 'settings' => $d['settings'] ?? null,
        'confidence' => $conf, 'band' => $d['band'] ?? dr_band($conf), 'shown' => $shown, 'candidates' => $slim,
        'searched_at' => $searched_at, 'published_at' => date('c'),
    ];
    $dir = dr_store_dir() . '/published';
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) return ['ok' => false, 'ref' => $ref, 'error' => 'Cannot create ' . $dir];
    // One file per run, so a failed database step below never leaves the rows pointing at a file with other routes in it
    $rel = 'published/' . substr(dr_ref_file($ref), 0, -8) . '_R' . (int)$run_id . '.json.gz';
    if (@file_put_contents(dr_store_dir() . '/' . $rel, gzencode(json_encode($pub), 6)) === false) {
        return ['ok' => false, 'ref' => $ref, 'error' => $ref . ': could not write file'];
    }
    try {
        $db->beginTransaction();
        $had = $db->prepare("SELECT file FROM discovered_summits WHERE sota_ref = ?");
        $had->execute([$ref]);
        $oldRel = $had->fetchColumn();
        $wasThere = $oldRel !== false;
        $db->prepare("DELETE FROM discovered_routes WHERE sota_ref = ?")->execute([$ref]);
        $db->prepare("REPLACE INTO discovered_summits (sota_ref, run_id, summit_conf, band, n_routes, status, searched_at, settings_json, file, published_by)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute([$ref, $run_id, $conf, $pub['band'], count($cands), $cands ? 'found' : 'none', $searched_at, $settings_json, $rel, $by]);
        $insR = $db->prepare("INSERT INTO discovered_routes (sota_ref, route_no, run_id, start_lat, start_lon, start_kind, start_name, dist_m, gain_m,
                              time_min, confidence, rank_shown, drive_up, has_closed_fallback, file) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($cands as $i => $c) {
            $rank = array_search($i, $shown, true);
            $insR->execute([$ref, $i, $run_id, round((float)$c['lat'], 6), round((float)$c['lon'], 6), dr_start_kind($c),
                mb_substr(dr_start_label($c), 0, 200), (int)$c['dist_m'], (int)$c['gain_m'], (int)$c['time_min'],
                isset($c['confidence']) ? (int)$c['confidence'] : null, $rank === false ? null : $rank + 1,
                !empty($c['driveup']) ? 1 : 0, !empty($c['closed']) ? 1 : 0, $rel]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if (isset($oldRel) && $oldRel !== $rel) @unlink(dr_store_dir() . '/' . $rel);   // the old rows still point at their own file
        return ['ok' => false, 'ref' => $ref, 'error' => $ref . ': ' . $e->getMessage()];
    }
    if ($oldRel && $oldRel !== $rel) @unlink(dr_store_dir() . '/' . $oldRel);   // nothing points at the replaced file now
    return ['ok' => true, 'ref' => $ref, 'routes' => count($cands), 'replaced' => $wasThere, 'error' => null];
}

/** Published discovery status of a summit: 'found', 'none' (searched, nothing found) or null (never published). */
function dr_published_status(PDO $db, $ref) {
    try {
        $st = $db->prepare("SELECT status FROM discovered_summits WHERE sota_ref = ?");
        $st->execute([strtoupper((string)$ref)]);
        return $st->fetchColumn() ?: null;
    } catch (Throwable $e) { return null; }
}

/* ───────────────────────── summit page ───────────────────────── */

/** Is this GPX row one we wrote from a discovered route? */
function dr_is_discovered_gpx($gpx_data) {
    return $gpx_data && strpos((string)($gpx_data['filename'] ?? ''), 'disc_') === 0;
}

/**
 * The panel on summit_detail.php. Renders a placeholder; dr_ui.js loads the routes from discovered_routes.php
 * after the page has loaded, so the summit page is never slowed down by it.
 */
function dr_render_panel(PDO $db, array $summit, $gpx_data, $current_group, $units) {
    dr_db($db);
    if (!dr_panel_on() || empty($summit['sota_ref'])) return;
    $st = $db->prepare("SELECT run_id, n_routes, status FROM discovered_summits WHERE sota_ref = ?");
    try { $st->execute([strtoupper($summit['sota_ref'])]); $ds = $st->fetch(); }
    catch (Throwable $e) { $ds = false; }   // tables not migrated yet

    $ownRoute = $gpx_data && !dr_is_discovered_gpx($gpx_data);
    // Only for summits with no track and no hike data: once a route is in use (a found one included) the tiles go away and
    // more routes are under + Add in the track box (Chris, 2026-12-20). Admin Mode's Discovery mode still shows them next to
    // the summit's own track for comparison, but only while the beta switch is off, so with it on Admin Mode sees what testers see.
    $hasOwnData = $gpx_data || !empty($summit['hike_distance_mi']) || ($summit['difficulty'] ?? '') === 'drive-up';   // Drive Up: no hike to find
    if ($hasOwnData && !(dr_mode_on() && !dr_beta())) return;

    $v = fn($f) => @filemtime(__DIR__ . '/' . $f);
    echo '<link rel="stylesheet" href="dr_ui.css?v=' . $v('dr_ui.css') . '">';
    if (!$ds) {
        if (!isAdminMode() || dr_beta()) return;   // nothing published here: the track box offers Auto-Discover (Discover routes)
        echo '<div class="dr-panel dr-panel-empty"><span class="dr-mode-tag">Discovery mode</span> No discovered routes for this summit yet. '
           . 'Publish a trail discovery run that includes it (Admin Mode, <a href="discovered_publish.php">Publish discovered routes</a>).</div>';
        return;
    }
    // The routes are drawn on the page's main map (dr_ui.js), which already shows the summit's own route in brown.
    $cfg = [
        'ref' => strtoupper($summit['sota_ref']), 'summitId' => (int)$summit['id'], 'groupId' => (int)($current_group['id'] ?? 0),
        'lat' => (float)$summit['latitude'], 'lon' => (float)$summit['longitude'], 'units' => $units === 'metric' ? 'metric' : 'imperial',
        'pace' => (float)($current_group['pace_multiplier'] ?? 1.0), 'ownRoute' => $ownRoute,
        'editor' => canSeeBeta() ? 'gpx_editor.php?id=' . (int)$summit['id'] . '&new=1' : null,
        'usingDiscovered' => dr_is_discovered_gpx($gpx_data),
        'godMode' => isAdminMode(), 'public' => dr_public(),
    ];
    ?>
<div class="dr-panel" id="dr-panel">
  <div class="dr-head">
    <div class="dr-title-row">
      <h3 class="dr-title">Possible routes</h3>
      <span class="dr-sub">Computer generated, not verified</span>
      <?= dr_tag_html() ?>
    </div>
    <div class="dr-summit-conf" id="dr-summit-conf"></div>
  </div>
  <div id="dr-notice"></div>
  <div id="dr-legend" class="dr-legend"></div>
  <div id="dr-cards" class="dr-cards"><div class="dr-loading">Loading discovered routes...</div></div>
  <div class="dr-more">
    <span id="dr-more-lead">None of these fit?</span>
    <a class="btn btn-ghost btn-sm" id="dr-all" href="find_routes.php?id=<?= (int)$summit['id'] ?>">See all routes found</a>
    <button type="button" class="btn btn-ghost btn-sm" id="dr-none" hidden>None of these work</button>
    <?php if (canSeeBeta()): ?>
      <a class="btn btn-ghost btn-sm" href="gpx_editor.php?id=<?= (int)$summit['id'] ?>&amp;new=1">Draw my own</a>
      <span class="dr-more-hint">Or edit one of the routes above in the GPX editor, or upload a GPX file in the track box.</span>
    <?php else: ?>
      <span class="dr-more-hint">Upload your own GPX in the track box, or set the Starting Point on the map.</span>
    <?php endif; ?>
  </div>
  <div class="dr-credit">Routes computed with BRouter from OpenStreetMap data. Parking and trailheads &copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap contributors</a> (ODbL).</div>
</div>
<script>window.DR_CFG = <?= json_encode($cfg) ?>;</script>
<script src="dr_ui.js?v=<?= $v('dr_ui.js') ?>"></script>
<?php
}

/* ───────────────────────── reading for the endpoint ───────────────────────── */

/** The 3 shown routes of a summit with everything the panel needs. Null when nothing is published. */
function dr_summit_payload(PDO $db, $ref, $pace = 1.0) {
    $st = $db->prepare("SELECT * FROM discovered_summits WHERE sota_ref = ?");
    $st->execute([$ref]);
    $ds = $st->fetch();
    if (!$ds) return null;
    $pub = $ds['file'] ? dr_load_published($ds['file']) : null;
    if (!$pub) return ['ref' => $ref, 'status' => 'missing_file', 'routes' => []];
    $routes = [];
    foreach ($pub['shown'] as $rank => $i) {
        if (isset($pub['candidates'][$i])) $routes[] = dr_route_view($pub['candidates'][$i], $i, $rank + 1, $pace);
    }
    return [
        'ref' => $ref, 'status' => $ds['status'], 'run_id' => (int)$ds['run_id'], 'summit' => $pub['summit'],
        'confidence' => $ds['summit_conf'] === null ? null : (int)$ds['summit_conf'], 'band' => $ds['band'] ?: dr_band($ds['summit_conf']),
        'n_routes' => (int)$ds['n_routes'], 'searched_at' => $ds['searched_at'], 'routes' => $routes,
    ];
}

/**
 * One route as the panel and Find routes show it. $no: index in the run's candidates; $rank: number shown on the card.
 */
function dr_route_view(array $c, $no, $rank, $pace = 1.0) {
    $rt_mi = 2 * $c['dist_m'] / 1609.344;
    return [
        'no' => $no, 'rank' => $rank, 'kind' => dr_start_kind($c), 'label' => dr_start_label($c),
        'lat' => $c['lat'], 'lon' => $c['lon'], 'dist_m' => (int)$c['dist_m'], 'gain_m' => (int)$c['gain_m'],
        'up_min' => (int)$c['time_min'],
        // Same formula and pace as the summit page, on the round trip, so "Use this route" shows the same time afterwards
        'rt_min' => (int)calculateHikeTime($rt_mi, $c['gain_m'] * 3.28084, $pace),
        'offtrail_m' => (int)($c['offtrail_m'] ?? 0), 'sac' => (int)($c['sac'] ?? 0), 'driveup' => !empty($c['driveup']),
        'confidence' => isset($c['confidence']) ? (int)$c['confidence'] : null, 'band' => dr_band($c['confidence'] ?? null),
        'reasons' => $c['reasons'] ?? [], 'route' => $c['route'],
        // Off-trail finish: no mapped way reaches the top, so the last stretch is a straight line to the summit.
        'offtrail' => (int)($c['offtrail_m'] ?? 0) > 0,
        'check' => dr_map_check($c),
        'closed' => !empty($c['closed']) ? [
            'lat' => $c['closed']['lat'], 'lon' => $c['closed']['lon'], 'label' => 'Paved road' . dr_road_suffix($c['closed']['road'] ?? ''),
            'dist_m' => (int)$c['closed']['dist_m'], 'gain_m' => (int)$c['closed']['gain_m'],
            'extra_min' => (int)$c['closed']['extra_min'], 'route' => $c['closed']['route'],
        ] : null,
    ];
}

/**
 * Map check (Chris, 2026-12-13): does the route work on the map, whether or not it is where people usually start?
 * The confidence score answers "is this the usual start"; this answers "can you park, drive there and walk to the top".
 * Each item: [true = yes, false = no, null = the map cannot tell, text]. Summary: 'pass', 'unknown' or 'fail'.
 */
function dr_map_check(array $c) {
    $pk = $c['pk_m'] ?? null;
    if (!empty($c['lot']) || ($pk !== null && $pk <= 150)) $park = [true, 'Mapped parking at the start'];
    elseif ($pk !== null && $pk <= 400)                      $park = [true, 'Mapped parking ' . (int)$pk . ' m from the start'];
    else                                                     $park = [null, 'No mapped parking: roadside, or a lot not on the map'];

    if (!empty($c['lot']))               $road = [true, 'Reached by road (mapped lot)'];
    elseif (($c['cls'] ?? '') === 'paved') $road = [true, 'Starts on a paved road'];
    elseif (($c['car'] ?? null) === 'ok') $road = [true, 'Dirt road a car can reach on the map'];
    else                                 $road = [null, 'Dirt road: gates and closures are not on the map'];

    $off = (int)($c['offtrail_m'] ?? 0);
    $top = $off > 120 ? [false, 'Last ' . $off . ' m off trail: no mapped path to the top'] : [true, 'Mapped path all the way to the top'];

    $items = ['park' => $park, 'road' => $road, 'top' => $top];
    $vals = array_column($items, 0);
    $sum = in_array(false, $vals, true) ? 'fail' : (in_array(null, $vals, true) ? 'unknown' : 'pass');
    return ['summary' => $sum, 'yes' => count(array_filter($vals, fn($v) => $v === true)), 'of' => count($items),
            'items' => array_map(fn($x) => ['ok' => $x[0], 'text' => $x[1]], $items)];
}

/* ───────────────────────── Find routes (live searches) ───────────────────────── */

/** Latest Find routes search of one user for one summit: sota_discovered/live/<summit>_<CALLSIGN>.json.gz */
function dr_live_path($summit_id, $callsign) {
    return dr_store_dir() . '/live/' . (int)$summit_id . '_' . preg_replace('/[^A-Z0-9]/', '', strtoupper((string)$callsign)) . '.json.gz';
}

function dr_live_save($summit_id, $callsign, array $d) {
    $f = dr_live_path($summit_id, $callsign);
    if (!is_dir(dirname($f)) && !@mkdir(dirname($f), 0750, true)) return false;
    return @file_put_contents($f, gzencode(json_encode($d), 6)) !== false;
}

function dr_live_load($summit_id, $callsign) {
    $raw = @file_get_contents(dr_live_path($summit_id, $callsign));
    if ($raw === false) return null;
    $j = json_decode((string)@gzdecode($raw), true);
    return is_array($j) && !empty($j['ok']) ? $j : null;
}

/** One route of the user's latest Find routes search, as GPX editor segments, or null. */
function dr_editor_live_route(array $summit, $callsign, $no) {
    if (!dr_can_see()) return null;
    $d = dr_live_load($summit['id'], $callsign);
    $c = $d['candidates'][(int)$no] ?? null;
    if (!$c) return null;
    $pts = array_map(fn($p) => [round((float)$p[0], 6), round((float)$p[1], 6), isset($p[2]) ? (float)$p[2] : null, null], dr_route_points($d, $c));
    return ['label' => 'Found route: ' . dr_start_label($c), 'segs' => [$pts]];
}

/** Votes on one summit's routes: counts for everyone, plus this user's own and this dashboard's use. */
function dr_votes(PDO $db, $ref, $run_id, $callsign, $group_id) {
    $out = ['counts' => [], 'mine' => [], 'used' => null, 'none' => null];
    $st = $db->prepare("SELECT route_no, verdict, callsign, planning_group_id, created_at FROM discovered_route_votes WHERE sota_ref = ? AND run_id = ? ORDER BY id");
    $st->execute([$ref, $run_id]);
    foreach ($st->fetchAll() as $v) {
        $no = (int)$v['route_no'];
        if (in_array($v['verdict'], ['viable', 'not_viable'], true)) {
            $out['counts'][$no][$v['verdict']] = ($out['counts'][$no][$v['verdict']] ?? 0) + 1;
            if (strcasecmp($v['callsign'], $callsign) === 0) $out['mine'][$no] = $v['verdict'];
        } elseif ((int)$v['planning_group_id'] === (int)$group_id) {
            if ($v['verdict'] === 'used') { $out['used'] = ['no' => $no, 'by' => $v['callsign'], 'at' => $v['created_at']]; }
            if ($v['verdict'] === 'none_viable') $out['none'] = ['by' => $v['callsign'], 'at' => $v['created_at']];
        }
    }
    return $out;
}

/** Points of one discovered route [lat, lon, ele], with the summit added for an off-trail finish. */
function dr_route_points(array $pub, array $c) {
    $pts = $c['route'];
    if ((int)($c['offtrail_m'] ?? 0) > 0) {
        $s = $pub['summit'];
        $pts[] = [(float)$s['lat'], (float)$s['lon'], !empty($s['alt_ft']) ? (int)round($s['alt_ft'] / 3.28084) : null];
    }
    return $pts;
}

/** One currently published route for the GPX editor ("Edit in the GPX editor"): label and segments, or null. */
function dr_editor_route(PDO $db, $ref, $run, $no) {
    if (!dr_can_see()) return null;
    $st = $db->prepare("SELECT r.rank_shown, s.file FROM discovered_routes r JOIN discovered_summits s ON s.sota_ref = r.sota_ref
                        WHERE r.sota_ref = ? AND r.route_no = ? AND r.run_id = ? AND s.run_id = ?");
    $st->execute([strtoupper((string)$ref), (int)$no, (int)$run, (int)$run]);
    $row = $st->fetch();
    $pub = $row ? dr_load_published($row['file']) : null;
    $c = $pub['candidates'][(int)$no] ?? null;
    if (!$c) return null;
    $pts = array_map(fn($p) => [round((float)$p[0], 6), round((float)$p[1], 6), isset($p[2]) ? (float)$p[2] : null, null], dr_route_points($pub, $c));
    return ['label' => 'Discovered route ' . ($row['rank_shown'] ?: (int)$no + 1), 'segs' => [$pts]];
}

/** GPX 1.1 text for one discovered route (route only, no timestamps). */
function dr_route_gpx(array $pub, array $c, $no) {
    $pts = dr_route_points($pub, $c);
    $s = $pub['summit'];
    $name = 'Discovered route ' . ($no + 1) . ' to ' . $s['ref'] . (!empty($s['name']) ? ' ' . $s['name'] : '');
    $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
       . '<gpx version="1.1" creator="SOTAplanner trail discovery" xmlns="http://www.topografix.com/GPX/1/1">' . "\n"
       . '<metadata><name>' . htmlspecialchars($name, ENT_XML1) . '</name>'
       . '<desc>Computer generated, not verified. Routed with BRouter on OpenStreetMap data (c) OpenStreetMap contributors, ODbL. Run '
       . (int)$pub['run_id'] . '.</desc></metadata>' . "\n"
       . '<trk><name>' . htmlspecialchars($name, ENT_XML1) . '</name><trkseg>' . "\n";
    foreach ($pts as $p) {
        $x .= '<trkpt lat="' . round((float)$p[0], 6) . '" lon="' . round((float)$p[1], 6) . '">'
            . (isset($p[2]) && $p[2] !== null ? '<ele>' . (int)$p[2] . '</ele>' : '') . "</trkpt>\n";
    }
    return $x . "</trkseg></trk>\n</gpx>\n";
}

/**
 * Dashboard status pills for found routes (Chris, 2026-12-20), id => 'pick' or 'verify':
 * - pick:   routes were found, the dashboard has no track or hand-entered distance yet, and nobody on the dashboard
 *           has used a found route or marked "none of these work".
 * - verify: the track in use is a found route someone on the dashboard used (panel "Use this route" writes a disc_ file,
 *           Find routes saves one labeled "Found route: ..."), and nobody confirmed it since. Activated this year wins on the page.
 * Worked out on every page load, never stored: production shares the database and has no such status.
 * Only while the panel is on (Admin Mode Discovery mode, beta testers with the beta switch, or launch).
 */
function dr_verify_ids(PDO $db, array $summits, $group_id) {
    dr_db($db);
    if (!dr_panel_on()) return [];
    $byRef = []; $withTrack = [];
    foreach ($summits as $s) {
        if (empty($s['sota_ref'])) continue;
        if (!empty($s['gpx_file_path'])) { $withTrack[strtoupper($s['sota_ref'])][(int)$s['id']] = basename($s['gpx_file_path']); continue; }
        if ((float)($s['hike_distance_mi'] ?? 0) > 0 || ($s['difficulty'] ?? '') === 'drive-up') continue;   // Drive Up: no Pick route
        $byRef[strtoupper($s['sota_ref'])][] = (int)$s['id'];
    }
    $ids = [];
    try {
        if ($byRef) {
            $refs = array_keys($byRef);
            $ph = implode(',', array_fill(0, count($refs), '?'));
            $st = $db->prepare("SELECT ds.sota_ref FROM discovered_summits ds WHERE ds.status = 'found' AND ds.sota_ref IN ($ph)
                                AND NOT EXISTS (SELECT 1 FROM discovered_route_votes v WHERE v.sota_ref = ds.sota_ref AND v.planning_group_id = ?
                                                AND v.verdict IN ('used', 'none_viable'))");
            $st->execute(array_merge($refs, [(int)$group_id]));
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $ref) foreach ($byRef[$ref] as $id) $ids[$id] = 'pick';
        }
        if ($withTrack) {
            $refs = array_keys($withTrack);
            $ph = implode(',', array_fill(0, count($refs), '?'));
            $st = $db->prepare("SELECT DISTINCT v.sota_ref FROM discovered_route_votes v WHERE v.planning_group_id = ? AND v.verdict = 'used' AND v.sota_ref IN ($ph)
                                AND NOT EXISTS (SELECT 1 FROM discovered_route_votes c WHERE c.sota_ref = v.sota_ref AND c.planning_group_id = v.planning_group_id
                                                AND c.verdict = 'confirmed' AND c.created_at >= v.created_at)");
            $st->execute(array_merge([(int)$group_id], $refs));
            $used = $st->fetchAll(PDO::FETCH_COLUMN);
            if ($used) require_once __DIR__ . '/gpx_edit_lib.php';
            foreach ($used as $ref) foreach ($withTrack[$ref] as $id => $file) {
                $found = strpos($file, 'disc_') === 0;
                if (!$found) foreach (ge_history_load($id, $group_id)['versions'] as $v) {   // only summits where a found route was used
                    if (($v['filename'] ?? basename($v['file_path'] ?? '')) === $file) { $found = strpos((string)($v['label'] ?? ''), 'Found route') === 0; break; }
                }
                if ($found) $ids[$id] = 'verify';
            }
        }
    } catch (Throwable $e) { return $ids; }   // tables not there: no pills
    return $ids;
}
