<?php
/**
 * Find routes (Chris, 2026-12-13): runs trail discovery again for one summit and shows every route it finds,
 * not only the 3 on the summit page, with search settings the user can change and run again, so their own
 * judgment can pick the best route. Opened from the GPX track box's Add panel and from the discovered routes
 * panel ("Find more options"). Same audience as discovered routes: dr_can_see() (Admin Mode, and beta testers once the beta switch is on, until launch).
 *
 *   GET  ?id=N                         the page
 *   GET  ?id=N&action=last             the user's latest search for this summit (saved file), if any
 *   POST action=run, id, max_km, source, spacing_km, profile    search now (15 to 90 s), save it, return it
 *   POST action=use, id, route         save that route as the summit's track (track history keeps the old one)
 *   POST action=discover, id           Auto-Discover on the summit page: search with the default settings and publish the
 *                                      result for the summit (all dashboards), so its Possible routes panel shows the top 3
 *
 * The latest search per user and summit is kept in sota_discovered/live/ (dr_live_path()), so "Use this route"
 * and "Edit in the GPX editor" (gpx_editor.php?disc=live-N) work on exactly what the user saw.
 */
require_once 'config.php';
require_once 'gpx_edit_lib.php';
require_once 'trail_discovery_lib.php';
require_once 'discovered_routes_lib.php';
const FR_RUNS_PER_HOUR = 10;   // searches per user per hour (each is about 130 BRouter calls, 15 to 25 s)
session_start();
requireLogin();

$db = getDbConnection();
$summit_id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
$st = $db->prepare("SELECT * FROM summits WHERE id = ?");
$st->execute([$summit_id]);
$summit = $st->fetch(PDO::FETCH_ASSOC);
$allowed = $summit && userCanAccessSummit($db, $summit) && !empty($summit['sota_ref']) && dr_can_see();
$action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
$callsign = getCurrentCallsign();
$user_units = getUserUnits($db);

if ($action === '') {
    if (!$allowed) { header('Location: ' . ($summit ? 'summit_detail.php?id=' . $summit_id : 'index.php')); exit; }
} else {
    session_write_close();   // a search takes up to a minute or more: never hold the session lock that long
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    if (!$allowed) fr_fail('Not found', 404);
}
$group_id = (int)$summit['planning_group_id'];
$back_url = 'summit_detail.php?id=' . $summit_id . '&group=' . $group_id;
$pg = $db->prepare("SELECT pace_multiplier FROM planning_groups WHERE id = ?");
$pg->execute([$group_id]);
$pace = (float)($pg->fetchColumn() ?: 1.0);

function fr_out($a) { echo json_encode($a); exit; }
function fr_fail($msg, $code = 400) { http_response_code($code); fr_out(['ok' => false, 'error' => $msg]); }

/** A saved search as the page shows it: every route, best score first, with the 3 picks and the summit page's routes marked. */
function fr_view(PDO $db, array $d, $pace) {
    $cands = $d['candidates'] ?? [];
    $order = array_keys($cands);
    dr_sort_routes($order, $cands);
    // Starts of the routes on the summit page (the published run), so the same places can be recognized here
    $pubStarts = [];
    $st = $db->prepare("SELECT file FROM discovered_summits WHERE sota_ref = ?");
    $st->execute([strtoupper($d['summit']['ref'])]);
    $pub = ($f = $st->fetchColumn()) ? dr_load_published($f) : null;
    foreach ($pub['shown'] ?? [] as $i) {
        if (isset($pub['candidates'][$i])) $pubStarts[] = [$pub['candidates'][$i]['lat'], $pub['candidates'][$i]['lon']];
    }
    $routes = [];
    foreach ($order as $n => $i) {
        $v = dr_route_view($cands[$i], $i, $n + 1, $pace);
        $v['top'] = in_array($i, $d['chosen'] ?? [], true);
        $v['unranked'] = !empty($cands[$i]['unranked']);
        $v['on_page'] = false;
        foreach ($pubStarts as $p) if (td_dist($p[0], $p[1], $v['lat'], $v['lon']) <= TD_CLUSTER_M) $v['on_page'] = true;
        $routes[] = $v;
    }
    return ['ok' => true, 'summit' => $d['summit'], 'settings' => $d['settings'], 'stats' => $d['stats'] ?? null,
            'confidence' => $d['confidence'] ?? null, 'band' => $d['band'] ?? null, 'searched_at' => $d['searched_at'] ?? null,
            'published' => (bool)$pub, 'routes' => $routes];
}

if ($action === 'last') {
    // The user's own search from the last hour; otherwise the routes found ahead of time for the summit page (no new
    // search, so reviewing many VERIFY summits costs no BRouter calls and no searches from the hourly limit).
    $d = dr_live_load($summit_id, $callsign);
    if (!$d || time() - (int)strtotime((string)($d['searched_at'] ?? '')) >= 3600) {
        $st = $db->prepare("SELECT file FROM discovered_summits WHERE sota_ref = ? AND status = 'found'");
        $st->execute([strtoupper($summit['sota_ref'])]);
        $pub = ($f = $st->fetchColumn()) ? dr_load_published($f) : null;
        if ($pub && !empty($pub['candidates'])) {
            $d = ['ok' => true, 'precomputed' => true, 'chosen' => $pub['shown'] ?? []] + $pub;
            dr_live_save($summit_id, $callsign, $d);   // so Use this route and the editor link work on exactly these routes
        } elseif ($d) {
            $d = null;   // an old search of the user's own: search again
        }
    }
    if (!$d) fr_out(['ok' => true, 'none' => true]);
    fr_out(['precomputed' => !empty($d['precomputed'])] + fr_view($db, $d, $pace));
}

if ($action === 'run' || $action === 'use' || $action === 'discover') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fr_fail('POST required', 405);
    if (isCrossSiteRequest()) fr_fail('Refused', 403);
}

// Someone already found routes for this summit (another dashboard, or a second tab): nothing to search
if ($action === 'discover' && dr_published_status($db, $summit['sota_ref']) === 'found') fr_out(['ok' => true, 'status' => 'found']);

if ($action === 'run' || $action === 'discover') {
    // One search at a time per user: each one sends a few hundred route requests to our BRouter server.
    // Plus an hourly limit (FR_RUNS_PER_HOUR, Admin Mode exempt) so testers cannot run the AWS box's CPU credits down.
    $lockFile = dirname(dr_live_path($summit_id, $callsign)) . '/' . preg_replace('/[^A-Z0-9]/', '', strtoupper($callsign)) . '.lock';
    if (!is_dir(dirname($lockFile))) @mkdir(dirname($lockFile), 0750, true);
    $lock = @fopen($lockFile, 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) fr_fail('A search is already running. Wait for it to finish, then try again.', 429);
    $runsFile = substr($lockFile, 0, -5) . '.runs.json';   // times of this user's searches in the last hour (read and written under the lock)
    $recent = array_values(array_filter(json_decode((string)@file_get_contents($runsFile), true) ?: [], fn($t) => is_int($t) && $t > time() - 3600));
    if (!isAdminMode() && count($recent) >= FR_RUNS_PER_HOUR) {
        $wait = max(1, (int)ceil(($recent[0] + 3600 - time()) / 60));
        fr_fail('You have run ' . FR_RUNS_PER_HOUR . ' searches in the last hour, the most allowed for now. Try again in ' . $wait . ' min.', 429);
    }
    // One search at a time for everyone: BRouter allows 20 requests a second from our one address and a search sends
    // about 14, so two at once get refused calls and thin results. A second search waits its turn (up to 60 s).
    $shared = @fopen(dirname($lockFile) . '/_brouter_search.lock', 'c');
    for ($i = 0; $shared && !flock($shared, LOCK_EX | LOCK_NB); $i++) {
        if ($i >= 60) fr_fail('Another search is running on the route server. Try again in a minute.', 429);
        sleep(1);
    }
    if (!$shared) fr_fail('Could not start the search on the server', 500);
    // Someone else's search for this same summit may have finished while we waited
    if ($action === 'discover' && dr_published_status($db, $summit['sota_ref']) === 'found') fr_out(['ok' => true, 'status' => 'found']);
    $in = [];
    foreach (['max_km', 'spacing_km', 'source', 'profile'] as $k) if (isset($_POST[$k])) $in[$k] = $_POST[$k];
    $d = td_discover($summit['sota_ref'], $in);   // td_clean_settings() keeps every setting to its allowed values
    if (empty($d['ok'])) fr_fail($d['error'] ?? 'The search failed', 502);
    $recent[] = time();   // counted only when the search worked: a failed one does not use up the hour
    @file_put_contents($runsFile, json_encode($recent));
    $d['searched_at'] = date('c');
    $d['searched_by'] = $callsign;
    if (!dr_live_save($summit_id, $callsign, $d)) fr_fail('Could not save the search on the server', 500);
    if ($action === 'discover') {
        $r = dr_publish_one($db, $d, dr_ondemand_run_id(), json_encode($d['settings'] ?? null), date('Y-m-d H:i:s'), $callsign);
        flock($lock, LOCK_UN);
        if (!$r['ok']) fr_fail('Routes were found but could not be saved: ' . $r['error'], 500);
        logActivity($db, 'Auto-Discover', $summit['name'], $summit['sota_ref'] . ': ' . $r['routes'] . ' routes found');
        fr_out(['ok' => true, 'status' => $r['routes'] ? 'found' : 'none', 'routes' => $r['routes']]);
    }
    flock($lock, LOCK_UN);
    fr_out(fr_view($db, $d, $pace));
}

if ($action === 'use') {
    $d = dr_live_load($summit_id, $callsign);
    $no = (int)($_POST['route'] ?? -1);
    $c = $d['candidates'][$no] ?? null;
    if (!$c) fr_fail('This search is no longer the latest one. Reload the page.', 409);
    $pts = array_map(fn($p) => [round((float)$p[0], 6), round((float)$p[1], 6), isset($p[2]) ? (float)$p[2] : null, null], dr_route_points($d, $c));
    $label = 'Found route: ' . dr_start_label($c);
    // Saved like a GPX editor save: a new file, the track in use stays in the track box list, hike data and start follow it
    $r = ge_save($db, $summit, $group_id, [$pts], ['use_for_planning' => true, 'set_start' => true, 'label' => $label,
                 'name' => trim($summit['name'] . ' ' . $summit['sota_ref']) . ', found route']);
    if (empty($r['ok'])) fr_fail($r['error'] ?? 'Could not save the route', 500);
    try {   // ground truth for refitting the score (run 0 = a Find routes search)
        $db->prepare("INSERT INTO discovered_route_votes (sota_ref, run_id, route_no, start_lat, start_lon, callsign, planning_group_id, verdict)
                      VALUES (?, 0, ?, ?, ?, ?, ?, 'used')")
           ->execute([strtoupper($summit['sota_ref']), $no, $c['lat'], $c['lon'], $callsign, $group_id]);
    } catch (Throwable $e) { /* the route is saved; a missing vote only loses a data point */ }
    logActivity($db, 'Found route used', $summit['name'], $summit['sota_ref'], '');
    fr_out(['ok' => true, 'redirect' => $back_url]);
}

if ($action !== '') fr_fail('Unknown action');

$cfg = [
    'summitId' => $summit_id, 'ref' => strtoupper($summit['sota_ref']), 'name' => (string)$summit['name'],
    'lat' => (float)$summit['latitude'], 'lon' => (float)$summit['longitude'],
    'units' => $user_units === 'metric' ? 'metric' : 'imperial', 'backUrl' => $back_url,
    'editor' => canSeeBeta() ? 'gpx_editor.php?id=' . $summit_id . '&new=1' : null,
    'defaults' => td_default_settings(), 'admin' => isAdminMode(),
];
$v = fn($f) => @filemtime(__DIR__ . '/' . $f);
$title = trim($summit['sota_ref'] . ' ' . $summit['name']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Find routes: <?= htmlspecialchars($title) ?> | SOTAplanner</title>
  <link rel="icon" href="sota-planner-logo.svg?v=20261208" type="image/svg+xml">
  <link href="assets/fonts/fonts.css" rel="stylesheet">
  <link rel="stylesheet" href="assets/vendor/leaflet-1.9.4/leaflet.css">
  <script src="assets/vendor/leaflet-1.9.4/leaflet.js"></script>
  <link rel="stylesheet" href="dr_ui.css?v=<?= $v('dr_ui.css') ?>">
  <style>
    :root {
      --bg: #F7F6F3; --bg-2: #EFEDE8; --bg-3: #E5E2DA; --ink: #1C1B19; --ink-2: #4A4844; --ink-3: #6B6964; --ink-4: #73706B;
      --accent: oklch(52% 0.13 50); --accent-2: oklch(44% 0.13 50); --accent-bg: oklch(96% 0.04 65); --accent-border: oklch(84% 0.08 65);
      --green: oklch(52% 0.13 155); --green-bg: oklch(95% 0.04 155); --orange: oklch(62% 0.14 58); --orange-bg: oklch(96% 0.05 58);
      --red: oklch(52% 0.16 22); --red-bg: oklch(96% 0.04 22); --blue: oklch(52% 0.12 240); --blue-bg: oklch(95% 0.04 240);
      --surface: #FFFFFF; --border: #E5E2DA; --border-2: #D4D0C8;
      --font-sans: 'DM Sans', system-ui, sans-serif; --font-mono: 'DM Mono', 'Courier New', monospace;
      --r-sm: 4px; --r-md: 8px; --r-lg: 12px;
      --shadow-sm: 0 1px 3px rgba(28,27,25,0.07), 0 1px 2px rgba(28,27,25,0.05);
    }
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    html { font-size: 16px; -webkit-font-smoothing: antialiased; }
    body { font-family: var(--font-sans); background: var(--bg); color: var(--ink); line-height: 1.5; min-height: 100vh; }
    a { color: var(--accent-2); }
    .topbar { background: var(--surface); border-bottom: 1px solid var(--border); height: 56px; display: flex; align-items: center; padding: 0 2rem; gap: 1rem; position: sticky; top: 0; z-index: 1000; }
    .topbar-logo { display: flex; align-items: center; gap: 0.75rem; text-decoration: none; color: var(--ink); font-weight: 600; font-size: 0.95rem; letter-spacing: -0.01em; flex-shrink: 0; }
    .topbar-logo .logo-mark { width: 32px; height: 32px; flex-shrink: 0; }
    .topbar-divider { width: 1px; height: 20px; background: var(--border); flex-shrink: 0; }
    .topbar-nav a { color: var(--ink-3); font-size: 0.875rem; font-weight: 500; padding: 0.5rem 0.75rem; border-radius: var(--r-sm); text-decoration: none; white-space: nowrap; }
    .topbar-nav a:hover { color: var(--ink); background: var(--bg-2); }
    .btn { display: inline-flex; align-items: center; justify-content: center; gap: 0.5rem; padding: 0 1rem; height: 36px; border-radius: var(--r-md); font-family: var(--font-sans); font-size: 0.875rem; font-weight: 500; cursor: pointer; border: none; text-decoration: none; white-space: nowrap; line-height: 1; }
    .btn:disabled { opacity: 0.55; cursor: default; }
    .btn-primary { background: var(--ink); color: #fff; }
    .btn-primary:hover:not(:disabled) { background: var(--ink-2); }
    .btn-ghost { background: transparent; color: var(--ink-2); border: 1px solid var(--border); }
    .btn-ghost:hover { background: var(--bg-2); color: var(--ink); }
    .btn-sm { height: 30px; padding: 0 0.75rem; font-size: 0.8rem; }

    .fr-head { padding: 1.1rem 2rem 0.6rem; display: flex; align-items: flex-end; gap: 1rem; flex-wrap: wrap; }
    .fr-head h1 { font-size: 1.3rem; font-weight: 600; letter-spacing: -0.02em; }
    .fr-head .fr-summit { font-size: 0.9rem; color: var(--ink-2); }
    .fr-intro { padding: 0 2rem; font-size: 0.82rem; color: var(--ink-2); max-width: 900px; }
    .fr-controls { margin: 0.8rem 2rem 0; background: var(--surface); border: 1px solid var(--border); border-radius: var(--r-lg); padding: 0.75rem 1rem; display: flex; align-items: flex-end; gap: 0.8rem 1rem; flex-wrap: wrap; }
    .fr-field { display: flex; flex-direction: column; gap: 0.2rem; }
    .fr-field label { font-size: 0.68rem; font-weight: 600; color: var(--ink-3); text-transform: uppercase; letter-spacing: 0.05em; }
    .fr-field select { height: 34px; border: 1px solid var(--border-2); border-radius: var(--r-md); background: var(--surface); font: 500 0.84rem var(--font-sans); color: var(--ink); padding: 0 0.5rem; }
    .fr-status { font-size: 0.8rem; color: var(--ink-3); flex-basis: 100%; min-height: 1.2em; }
    .fr-status.err { color: var(--red); }
    .fr-main { display: grid; grid-template-columns: minmax(330px, 420px) 1fr; gap: 1rem; padding: 0.9rem 2rem 1.5rem; align-items: start; }
    .fr-listbar { display: flex; align-items: center; gap: 0.5rem 0.8rem; flex-wrap: wrap; font-size: 0.78rem; color: var(--ink-2); margin-bottom: 0.6rem; }
    .fr-listbar select { height: 28px; border: 1px solid var(--border-2); border-radius: var(--r-md); background: var(--surface); font: 500 0.78rem var(--font-sans); padding: 0 0.35rem; }
    .fr-listbar label { display: inline-flex; align-items: center; gap: 0.3rem; cursor: pointer; }
    .fr-count { margin-left: auto; color: var(--ink-3); }
    .fr-list { display: flex; flex-direction: column; gap: 0.55rem; }
    .fr-tags { display: flex; gap: 0.3rem; flex-wrap: wrap; }
    .fr-tag { font-size: 0.6rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em; border-radius: var(--r-sm); padding: 0.08rem 0.35rem; background: var(--bg-2); color: var(--ink-2); }
    .fr-tag-top { background: var(--accent-bg); color: var(--accent-2); }
    .fr-btns { display: flex; align-items: center; gap: 0.4rem; flex-wrap: wrap; }
    .fr-mapwrap { position: sticky; top: 72px; }
    #fr-map { height: calc(100vh - 100px); min-height: 420px; border-radius: var(--r-lg); border: 1px solid var(--border); background: var(--bg-2); }
    .fr-empty { font-size: 0.85rem; color: var(--ink-2); background: var(--surface); border: 1px solid var(--border); border-radius: var(--r-lg); padding: 1rem; }
    .fr-spin { display: inline-block; width: 12px; height: 12px; border: 2px solid var(--border-2); border-top-color: var(--ink-2); border-radius: 50%; animation: frspin 0.8s linear infinite; vertical-align: -1px; margin-right: 0.35rem; }
    @keyframes frspin { to { transform: rotate(360deg); } }
    @media (prefers-reduced-motion: reduce) { .fr-spin { animation: none; } }
    @media (max-width: 900px) {
      .topbar { padding: 0 1rem; }
      .topbar-nav, .topbar-divider { display: none; }
      .fr-head, .fr-intro { padding-left: 1rem; padding-right: 1rem; }
      .fr-controls { margin: 0.7rem 1rem 0; }
      .fr-field { flex: 1 1 45%; }
      .fr-field select { font-size: 16px; }   /* no zoom on iPhone */
      .fr-main { grid-template-columns: 1fr; padding: 0.8rem 1rem 1.2rem; }
      .fr-mapwrap { position: static; order: -1; }
      #fr-map { height: 48vh; min-height: 300px; }
    }
  </style>
</head>
<body>
<nav class="topbar">
  <a href="index.php" class="topbar-logo">
    <span class="logo-mark"><img src="sota-planner-logo.svg?v=20261208" width="32" height="32" alt=""></span>
    <span>SOTAplanner</span>
  </a>
  <div class="topbar-divider"></div>
  <div class="topbar-nav"><a href="<?= htmlspecialchars($back_url) ?>">Back to <?= htmlspecialchars($summit['name'] ?: $summit['sota_ref']) ?></a></div>
</nav>

<div class="fr-head">
  <div>
    <h1>Find routes</h1>
    <div class="fr-summit"><?= htmlspecialchars($title) ?></div>
  </div>
  <?= dr_tag_html() ?>
  <a class="btn btn-ghost btn-sm" href="<?= htmlspecialchars($back_url) ?>" style="margin-left:auto;">Back to the summit</a>
</div>
<p class="fr-intro">Searches the trails and roads on OpenStreetMap for every way from a road or parking spot to the summit. Change the search and run it again, then pick the route that looks right to you. <strong>Map check</strong> says whether the map shows parking, a road a car can reach and a path to the top; the dot by each route shows it at a glance (green all OK, amber something unknown, red a problem). <strong>Usual start</strong> says how likely people start there, learned from recorded tracks: a less common start can still be a fine route. Computer generated, not verified.</p>

<form class="fr-controls" id="fr-form">
  <div class="fr-field"><label for="fr-dist">Search distance</label>
    <select id="fr-dist" name="max_km">
      <?php foreach ([4, 6, 8, 10, 12] as $km): ?><option value="<?= $km ?>"><?= $km ?> km (<?= round($km * 0.621371, 1) ?> mi) from the summit</option><?php endforeach; ?>
    </select></div>
  <div class="fr-field"><label for="fr-src">Start from</label>
    <select id="fr-src" name="source">
      <option value="both">Roads and mapped parking</option>
      <option value="parking">Mapped parking and trailheads only</option>
      <option value="probes">Roads only (search rings)</option>
    </select></div>
  <div class="fr-field"><label for="fr-sp">Search detail</label>
    <select id="fr-sp" name="spacing_km">
      <option value="0.75">Fine (slower)</option>
      <option value="1">Normal</option>
      <option value="1.5">Coarse (faster)</option>
    </select></div>
  <div class="fr-field"><label for="fr-prof">Paths</label>
    <select id="fr-prof" name="profile">
      <option value="hiking-mountain">Hiking and mountain trails</option>
      <option value="trekking">Easier paths and tracks</option>
    </select></div>
  <button type="submit" class="btn btn-primary" id="fr-run">Run search</button>
  <div class="fr-status" id="fr-status" role="status" aria-live="polite"></div>
</form>

<div class="fr-main">
  <div>
    <div class="fr-listbar" id="fr-listbar" hidden>
      <label>Sort <select id="fr-sort">
        <option value="score">Usual start</option>
        <option value="time">Shortest hike</option>
        <option value="climb">Least climb</option>
        <option value="check">Map check</option>
      </select></label>
      <label><input type="checkbox" id="fr-f-check"> Map check passed</label>
      <label><input type="checkbox" id="fr-f-dirt"> No dirt road starts</label>
      <span class="fr-count" id="fr-count"></span>
    </div>
    <div class="fr-list" id="fr-list"></div>
  </div>
  <div class="fr-mapwrap"><div id="fr-map" role="region" aria-label="Map of the routes found"></div></div>
</div>
<p class="dr-credit" style="padding:0 2rem 1rem;">Routes computed with BRouter from OpenStreetMap data. Parking and trailheads &copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap contributors</a> (ODbL).</p>

<script>window.FR_CFG = <?= json_encode($cfg) ?>;</script>
<script src="dr_ui.js?v=<?= $v('dr_ui.js') ?>"></script>
<script src="find_routes.js?v=<?= $v('find_routes.js') ?>"></script>
<?php site_footer(); ?>
</body>
</html>
