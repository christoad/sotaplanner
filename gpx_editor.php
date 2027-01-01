<?php
/**
 * GPX editor (beta: canSeeBeta() only). Full-screen track editor opened from the summit page's
 * "Edit track" button. All editing happens in the browser (gpx_editor.js); trail snapping,
 * terrain elevations, saving and restoring go through gpx_editor_api.php. Server rules
 * (new file per save, versions kept, global library files never touched) are in gpx_edit_lib.php.
 */
require_once 'config.php';
require_once 'discovered_routes_lib.php';
session_start();
requireLogin();

$db = getDbConnection();
$summit_id = (int)($_GET['id'] ?? 0);
$st = $db->prepare("SELECT * FROM summits WHERE id = ?");
$st->execute([$summit_id]);
$summit = $st->fetch(PDO::FETCH_ASSOC);
if (!$summit || !userCanAccessSummit($db, $summit)) { header('Location: index.php'); exit; }
$group_id = (int)$summit['planning_group_id'];
$back_url = summitUrl($summit['sota_ref'], $group_id);
if (!canSeeBeta()) { header('Location: ' . $back_url); exit; }
$user_units = getUserUnits($db);
$callsign = getCurrentCallsign();
session_write_close();

$cfg = [
    'summitId' => $summit_id,
    'fresh'    => !empty($_GET['new']),
    // "Edit in the GPX editor" on a discovered route: that route is the starting track (only while it is the published one)
    // disc=<run>-<route> is a published route (Auto-Discover runs are negative); disc=live-<route> one from the user's latest Find routes search
    'disc'     => (!empty($_GET['new']) && preg_match('/^(-?\d+|live)-(\d+)$/', (string)($_GET['disc'] ?? ''), $dm) && !empty($summit['sota_ref']))
                  ? ($dm[1] === 'live' ? dr_editor_live_route($summit, $callsign, $dm[2]) : dr_editor_route($db, $summit['sota_ref'], $dm[1], $dm[2]))
                  : null,   // "Draw a new track": start on an empty map; the track in use stays in the list
    'units'    => $user_units === 'metric' ? 'metric' : 'imperial',
    'backUrl'  => $back_url,
    'summit'   => ['lat' => (float)$summit['latitude'], 'lon' => (float)$summit['longitude'],
                   'name' => (string)$summit['name'], 'ref' => (string)($summit['sota_ref'] ?? ''),
                   'ele' => $summit['elevation_m'] !== null ? (float)$summit['elevation_m'] : null],
    'start'    => ($summit['trailhead_lat'] && $summit['trailhead_lng'])
                   ? ['lat' => (float)$summit['trailhead_lat'], 'lon' => (float)$summit['trailhead_lng']] : null,
    'feedback' => 'beta.php?ctx=' . rawurlencode('GPX editor, ' . trim(($summit['sota_ref'] ?? '') . ' ' . $summit['name']) . ' (summit ' . $summit_id . ')') . '#fb-gpx_editor',
    'download' => preg_replace('/[^a-zA-Z0-9]+/', '-', ($summit['name'] ?: 'summit') . ' ' . ($summit['sota_ref'] ?? '')) . '-edited.gpx',
];
$v = fn($f) => @filemtime(__DIR__ . '/' . $f);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Edit track · <?= htmlspecialchars(($summit['sota_ref'] ? $summit['sota_ref'] . ' ' : '') . $summit['name']) ?> · SOTAplanner</title>
<link rel="icon" href="sota-planner-logo.svg?v=20261208">
<link href="assets/fonts/fonts.css" rel="stylesheet">
<link rel="stylesheet" href="assets/vendor/leaflet-1.9.4/leaflet.css">
<script src="assets/vendor/leaflet-1.9.4/leaflet.js"></script>
<style>
:root {
  /* Edit mode has its own dark workshop palette (same token names as Alpine Precision, so every
     component follows it). The map keeps its normal colours and stays the brightest thing on screen. */
  --bg:#1B1A18; --bg-2:#2A2825; --bg-3:#34322E; --ink:#F3F1EC; --ink-2:#D6D3CC; --ink-3:#A29F98; --ink-4:#76736D;
  --accent:oklch(72% 0.14 65); --accent-2:oklch(80% 0.12 70); --accent-bg:oklch(32% 0.06 60); --accent-border:oklch(48% 0.09 62);
  --green:oklch(72% 0.13 155); --green-bg:oklch(30% 0.05 155); --orange:oklch(76% 0.13 62); --orange-bg:oklch(32% 0.06 60);
  --red:oklch(70% 0.16 22); --red-bg:oklch(30% 0.07 22); --blue:oklch(74% 0.11 240); --blue-bg:oklch(30% 0.05 240);
  --surface:#232220; --border:#3A3833; --border-2:#4B4943;
  --font-sans:'DM Sans', system-ui, sans-serif; --font-mono:'DM Mono','Courier New',monospace;
  --r-sm:4px; --r-md:8px; --r-lg:12px;
  --sp-1:0.25rem; --sp-2:0.5rem; --sp-3:0.75rem; --sp-4:1rem; --sp-6:1.5rem; --sp-8:2rem;
  --shadow-sm:0 1px 3px rgba(0,0,0,0.35); --shadow-md:0 4px 12px rgba(0,0,0,0.4); --shadow-lg:0 8px 28px rgba(0,0,0,0.5);
  --cta:linear-gradient(135deg, #E6B84A 0%, #D4A574 100%);
}
*,*::before,*::after { box-sizing:border-box; margin:0; padding:0; }
html { font-size:16px; -webkit-font-smoothing:antialiased; }
body { font-family:var(--font-sans); background:var(--bg); color:var(--ink); line-height:1.5; height:100vh; height:100dvh; overflow:hidden; }
button { font-family:inherit; }

.ge-app { display:grid; grid-template-rows:56px minmax(0,1fr); grid-template-columns:minmax(0,1fr); height:100vh; height:100dvh; }
.topbar { background:var(--surface); border-bottom:1px solid var(--border); height:56px; display:flex; align-items:center; padding:0 var(--sp-4); gap:var(--sp-3); z-index:1000; min-width:0; overflow:hidden; }
.topbar-logo { display:flex; align-items:center; gap:var(--sp-2); text-decoration:none; color:var(--ink); font-weight:600; font-size:0.95rem; flex-shrink:0; }
.topbar-divider { width:1px; height:20px; background:var(--border); flex-shrink:0; }
.ge-title { display:flex; align-items:baseline; gap:var(--sp-2); min-width:0; overflow:hidden; white-space:nowrap; }
.ge-title .ref { font-family:var(--font-mono); font-size:0.8rem; color:var(--ink-3); }
.ge-title .name { font-weight:600; font-size:0.95rem; overflow:hidden; text-overflow:ellipsis; }
.beta-tag { font-size:0.6rem; font-weight:700; letter-spacing:0.08em; color:var(--blue); background:var(--blue-bg); border-radius:var(--r-sm); padding:0.05rem 0.35rem; align-self:center; }
.topbar-right { display:flex; align-items:center; gap:var(--sp-2); margin-left:auto; flex-shrink:0; }
.save-state { font-size:0.75rem; color:var(--ink-3); white-space:nowrap; }
.save-state.dirty { color:var(--orange); font-weight:600; }

.btn { display:inline-flex; align-items:center; justify-content:center; gap:var(--sp-2); padding:0 var(--sp-4); height:36px; border-radius:var(--r-md); font-size:0.875rem; font-weight:500; cursor:pointer; border:none; transition:background 0.15s, box-shadow 0.15s, transform 0.1s; text-decoration:none; white-space:nowrap; line-height:1; color:var(--ink-2); }
.btn:active { transform:scale(0.98); }
.btn:disabled { opacity:0.4; cursor:default; transform:none; }
.btn-primary { background:var(--ink); color:#fff; }
.btn-primary:hover:not(:disabled) { background:var(--ink-2); }
.btn-ghost { background:transparent; color:var(--ink-2); border:1px solid var(--border); }
.btn-ghost:hover:not(:disabled) { background:var(--bg-2); color:var(--ink); }
.btn-sm { height:30px; padding:0 var(--sp-3); font-size:0.8rem; }
.btn-icon { width:36px; padding:0; }
.btn-danger { background:var(--red-bg); color:var(--red); border:1px solid oklch(85% 0.08 22); }
.btn-full { width:100%; }

.ge-body { display:grid; grid-template-columns:76px 280px minmax(0,1fr); min-height:0; position:relative; }
.ge-rail { background:var(--surface); border-right:1px solid var(--border); display:flex; flex-direction:column; align-items:stretch; padding:var(--sp-2) var(--sp-1); gap:2px; overflow-y:auto; }
.tool-btn { display:flex; flex-direction:column; align-items:center; gap:3px; padding:0.55rem 0.2rem; border-radius:var(--r-md); border:1px solid transparent; background:transparent; color:var(--ink-2); cursor:pointer; font-size:0.68rem; font-weight:500; line-height:1.15; text-align:center; }
.tool-btn:hover { background:var(--bg-2); color:var(--ink); }
.tool-btn.active { background:var(--ink); color:#fff; }
.tool-btn svg { width:20px; height:20px; }
.tool-btn kbd { font-family:var(--font-mono); font-size:0.6rem; opacity:0.55; }
.rail-sep { height:1px; background:var(--border); margin:var(--sp-2) var(--sp-2); }

.ge-main { display:flex; flex-direction:column; min-width:0; min-height:0; position:relative; }
.ge-map-wrap { position:relative; flex:1; min-height:0; }
#ge-map { position:absolute; inset:0; background:var(--bg-2); }
.ge-map-wrap.space-pan, .ge-map-wrap.space-pan .leaflet-container { cursor:grab !important; }
.cur-crosshair .leaflet-container { cursor:crosshair; }
.cur-none .leaflet-container { cursor:none; }
.cur-pointer .leaflet-container { cursor:pointer; }
.cur-move .leaflet-container { cursor:move; }
.cur-pencil .leaflet-container { cursor:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='24' height='24' viewBox='0 0 24 24'%3E%3Cpath d='M16.5 3.5a2.1 2.1 0 0 1 3 3L8 18l-4 1 1-4z' fill='%23E6B84A' stroke='%231C1B19' stroke-width='1.6' stroke-linejoin='round'/%3E%3C/svg%3E") 3 21, crosshair; }
.anchor-ring { width:22px; height:22px; border-radius:50%; border:3px solid #E6B84A; box-shadow:0 0 0 2px rgba(0,0,0,0.35); animation:ring 1.4s ease-out infinite; }
@keyframes ring { 0% { transform:scale(0.7); opacity:1; } 100% { transform:scale(1.5); opacity:0.25; } }
@media (prefers-reduced-motion: reduce) { .anchor-ring { animation:none; } }
/* Crop: until a handle is first moved, a callout points down at the handles and they pulse */
.crop-coach { position:absolute; bottom:12px; left:50%; transform:translateX(-50%); z-index:810; display:none; flex-direction:column; align-items:center; gap:2px; pointer-events:none; }
.crop-coach .bubble { background:#E6B84A; color:#1C1B19; font-weight:700; font-size:0.9rem; padding:0.55rem 1rem; border-radius:var(--r-md); box-shadow:0 4px 16px rgba(0,0,0,0.45); text-align:center; max-width:min(440px, 80vw); line-height:1.35; }
.crop-coach svg { color:#E6B84A; filter:drop-shadow(0 2px 3px rgba(0,0,0,0.5)); animation:coachBob 1.1s ease-in-out infinite; }
.ge-map-wrap.coaching .crop-coach { display:flex; }
.ge-map-wrap.coaching .map-hint { display:none; }
.ge-profile.coaching .crop-grip .tab { animation:gripPulse 1.1s ease-in-out infinite; }
@keyframes coachBob { 50% { transform:translateY(5px); } }
@keyframes gripPulse { 50% { box-shadow:0 0 0 6px rgba(230,184,74,0.75); } }
@media (prefers-reduced-motion: reduce) { .crop-coach svg, .ge-profile.coaching .crop-grip .tab { animation:none; } }
.leaflet-tooltip.fix-lbl { font-size:0.7rem; font-weight:700; letter-spacing:0.04em; border:none; color:#fff; padding:0.1rem 0.45rem; box-shadow:0 1px 3px rgba(0,0,0,0.4); }
.leaflet-tooltip.fix-lbl::before { display:none; }
.leaflet-tooltip.fix-lbl.old { background:#C03030; } .leaflet-tooltip.fix-lbl.new { background:#2B5CA0; }
.legend { display:flex; flex-direction:column; gap:0.25rem; margin-top:var(--sp-3); font-size:0.8rem; color:var(--ink-2); }
.legend .sw { display:inline-block; width:18px; height:5px; border-radius:3px; vertical-align:middle; margin-right:0.45rem; }
.legend .sw.old { background:#C03030; } .legend .sw.new { background:#5B8FD6; }
.legend b { font-weight:600; color:var(--ink); }
.map-layers { position:absolute; top:10px; left:10px; z-index:800; display:flex; flex-direction:column; gap:6px; align-items:flex-start; }
.seg { display:inline-flex; background:var(--surface); border:1px solid var(--border-2); border-radius:var(--r-md); overflow:hidden; box-shadow:var(--shadow-sm); }
.seg button { border:none; background:transparent; padding:0.3rem 0.65rem; font-size:0.75rem; font-weight:500; color:var(--ink-2); cursor:pointer; }
.seg button + button { border-left:1px solid var(--border); }
.seg button.on { background:var(--ink); color:#fff; }
.layer-toggles { background:var(--surface); border:1px solid var(--border-2); border-radius:var(--r-md); box-shadow:var(--shadow-sm); padding:0.35rem 0.6rem; display:flex; flex-direction:column; gap:2px; }
.layer-toggles label { font-size:0.75rem; color:var(--ink-2); display:flex; align-items:center; gap:0.4rem; cursor:pointer; white-space:nowrap; }
.map-hint { position:absolute; bottom:14px; left:50%; transform:translateX(-50%); z-index:800; background:rgba(28,27,25,0.86); color:#fff; font-size:0.78rem; padding:0.35rem 0.8rem; border-radius:100px; pointer-events:none; max-width:min(560px, calc(100% - 200px)); text-align:center; }
.map-busy { position:absolute; bottom:52px; left:50%; transform:translateX(-50%); z-index:800; background:var(--surface); border:1px solid var(--border-2); box-shadow:var(--shadow-md); font-size:0.78rem; padding:0.35rem 0.8rem; border-radius:100px; display:none; align-items:center; gap:0.5rem; }
.map-busy.show { display:flex; }
.spin { width:12px; height:12px; border:2px solid var(--border-2); border-top-color:var(--accent); border-radius:50%; animation:spin 0.8s linear infinite; }
@keyframes spin { to { transform:rotate(360deg); } }
.brush { position:absolute; z-index:850; border:2px solid var(--red); background:oklch(52% 0.16 22 / 0.12); border-radius:50%; pointer-events:none; display:none; transform:translate(-50%,-50%); }

.ge-profile { height:132px; flex-shrink:0; background:var(--surface); border-top:1px solid var(--border); position:relative; }
#ge-prof { display:block; width:100%; height:112px; cursor:crosshair; }
.ge-profile.cropping { height:172px; }
.ge-profile.cropping #ge-prof { height:152px; cursor:default; }
/* Crop timeline: a bar across the top of the profile with two trim handles, like a video editor */
.crop-ui { position:absolute; top:0; left:0; height:152px; pointer-events:none; display:none; }
.ge-profile.cropping .crop-ui { display:block; }
.crop-strip { position:absolute; left:0; right:0; top:5px; height:20px; border-radius:5px; background:var(--bg-3); pointer-events:auto; cursor:pointer; }
.crop-keep { position:absolute; top:5px; height:20px; background:oklch(72% 0.14 65 / 0.35); border-top:2px solid #E6B84A; border-bottom:2px solid #E6B84A; pointer-events:none; }
.crop-grip { position:absolute; top:0; bottom:0; width:0; pointer-events:none; }
.crop-grip::before { content:''; position:absolute; top:25px; bottom:20px; left:-1px; width:2px; background:currentColor; }
.crop-grip .tab { position:absolute; top:1px; width:16px; height:28px; border-radius:4px; background:currentColor; pointer-events:auto; cursor:ew-resize; box-shadow:0 1px 4px rgba(0,0,0,0.5); outline:none; }
.crop-grip .tab::after { content:''; position:absolute; left:5px; top:7px; width:6px; height:14px; border-left:2px solid rgba(255,255,255,0.85); border-right:2px solid rgba(255,255,255,0.85); box-sizing:border-box; }
.crop-grip .tab:focus-visible { box-shadow:0 0 0 3px #fff; }
.crop-grip .hit { position:absolute; top:28px; bottom:20px; left:-8px; width:16px; pointer-events:auto; cursor:ew-resize; }
.crop-grip.a { color:#2D8653; } .crop-grip.a .tab { left:-16px; border-radius:4px 0 0 4px; }
.crop-grip.b { color:#C03030; } .crop-grip.b .tab { left:0; border-radius:0 4px 4px 0; }
.crop-lbl { position:absolute; top:7px; font-size:0.68rem; font-family:var(--font-mono); color:var(--ink); white-space:nowrap; pointer-events:none; }
.crop-grip.a .crop-lbl { left:6px; } .crop-grip.b .crop-lbl { right:6px; }
.prof-note { font-size:0.7rem; color:var(--ink-3); padding:0 var(--sp-3); height:20px; line-height:20px; font-family:var(--font-mono); }

.ge-opts { background:var(--surface); border-right:1px solid var(--border); overflow-y:auto; display:flex; flex-direction:column; min-height:0; }
.ge-opts .pnl:last-child { margin-top:auto; border-bottom:none; }
.ge-opts .help a { color:inherit; text-decoration:underline; text-underline-offset:2px; }
.opts-close { display:none; }
/* Track card: floating on the map, top right; folds down to one line */
.info-card { position:absolute; top:10px; right:10px; z-index:820; width:272px; max-height:calc(100% - 20px); display:flex; flex-direction:column; background:var(--surface); border:1px solid var(--border-2); border-radius:var(--r-lg); box-shadow:var(--shadow-md); overflow:hidden; }
.info-head { display:flex; align-items:center; gap:0.5rem; width:100%; padding:0.5rem 0.75rem; background:transparent; border:none; color:var(--ink); cursor:pointer; text-align:left; flex-shrink:0; }
.info-head .t { font-size:0.7rem; font-weight:600; text-transform:uppercase; letter-spacing:0.07em; color:var(--ink-3); }
.info-head .mini { font-size:0.8rem; font-weight:600; font-variant-numeric:tabular-nums; margin-left:auto; white-space:nowrap; }
.info-head .chev { flex-shrink:0; color:var(--ink-3); transition:transform 0.15s; }
.info-card:not(.min) .info-head .mini { display:none; }
.info-card:not(.min) .info-head .chev { margin-left:auto; transform:rotate(180deg); }
.info-body { overflow-y:auto; padding:0 0.75rem 0.6rem; border-top:1px solid var(--border); }
.info-card.min .info-body { display:none; }
.info-body .stat-grid { grid-template-columns:1fr 1fr 1fr; gap:0.4rem 0.5rem; padding-top:0.6rem; }
.info-body .stat .v { font-size:0.85rem; }
.info-body .stat .k { font-size:0.6rem; }
.info-body .stat .d { font-size:0.6rem; }
.info-sec { border-top:1px solid var(--border); margin-top:0.6rem; padding-top:0.15rem; }
.info-sec summary { list-style:none; cursor:pointer; font-size:0.68rem; font-weight:600; text-transform:uppercase; letter-spacing:0.07em; color:var(--ink-3); padding:0.4rem 0; display:flex; align-items:center; gap:0.4rem; }
.info-sec summary::-webkit-details-marker { display:none; }
.info-sec summary::before { content:''; width:0; height:0; border-left:4px solid currentColor; border-top:4px solid transparent; border-bottom:4px solid transparent; transition:transform 0.15s; }
.info-sec[open] summary::before { transform:rotate(90deg); }
.info-sec summary .sub { font-weight:400; text-transform:none; letter-spacing:0; color:var(--ink-4); margin-left:auto; }
.info-body .hist-list { max-height:170px; }
.info-body .ver-list { max-height:200px; overflow-y:auto; }
.pnl { padding:var(--sp-4); border-bottom:1px solid var(--border); }
.pnl h3 { font-size:0.7rem; font-weight:600; text-transform:uppercase; letter-spacing:0.07em; color:var(--ink-3); margin-bottom:var(--sp-3); display:flex; align-items:center; justify-content:space-between; }
.pnl h2 { font-size:1rem; font-weight:600; margin-bottom:0.3rem; }
.pnl p, .help { font-size:0.8rem; color:var(--ink-2); line-height:1.45; }
.help { color:var(--ink-3); font-size:0.76rem; margin-top:0.4rem; }
.opt-row { margin-top:var(--sp-3); }
.opt-label { font-size:0.7rem; font-weight:600; color:var(--ink-3); text-transform:uppercase; letter-spacing:0.05em; margin-bottom:0.3rem; display:block; }
.radio-list label, .chk { display:flex; align-items:flex-start; gap:0.45rem; font-size:0.8rem; color:var(--ink-2); cursor:pointer; margin-bottom:0.3rem; line-height:1.35; }
.radio-list input, .chk input { margin-top:0.15rem; }
input[type=range] { width:100%; accent-color:var(--ink); }
.btn-row { display:flex; gap:var(--sp-2); flex-wrap:wrap; margin-top:var(--sp-3); }
.readout { font-family:var(--font-mono); font-size:0.78rem; color:var(--ink-2); }
.stat-grid { display:grid; grid-template-columns:1fr 1fr; gap:var(--sp-2) var(--sp-3); }
.stat .k { font-size:0.68rem; color:var(--ink-3); text-transform:uppercase; letter-spacing:0.05em; }
.stat .v { font-size:0.95rem; font-weight:600; font-variant-numeric:tabular-nums; }
.stat .d { font-size:0.68rem; color:var(--ink-3); font-family:var(--font-mono); }
.stat .d.up { color:var(--orange); } .stat .d.down { color:var(--green); }
.hist-list { list-style:none; max-height:220px; overflow-y:auto; border:1px solid var(--border); border-radius:var(--r-md); }
.hist-list li { font-size:0.78rem; padding:0.35rem 0.6rem; cursor:pointer; border-bottom:1px solid var(--bg-2); display:flex; justify-content:space-between; gap:0.5rem; color:var(--ink-2); }
.hist-list li:last-child { border-bottom:none; }
.hist-list li:hover { background:var(--bg-2); }
.hist-list li.cur { background:var(--accent-bg); color:var(--ink); font-weight:600; }
.hist-list li.future { color:var(--ink-4); }
.hist-list li .n { font-family:var(--font-mono); font-size:0.7rem; color:var(--ink-4); }
.ver-list { list-style:none; }
.ver-list li { padding:0.5rem 0; border-bottom:1px solid var(--bg-2); font-size:0.8rem; }
.ver-list li:last-child { border-bottom:none; }
.ver-list .meta { color:var(--ink-3); font-size:0.72rem; }
.ver-list .cur-tag { font-size:0.6rem; font-weight:700; letter-spacing:0.06em; text-transform:uppercase; color:var(--green); background:var(--green-bg); border-radius:var(--r-sm); padding:0.05rem 0.35rem; margin-left:0.3rem; }
.sel-box { background:var(--bg); border:1px solid var(--border); border-radius:var(--r-md); padding:var(--sp-3); margin-top:var(--sp-3); }
.warn { background:var(--orange-bg); color:oklch(42% 0.12 58); border:1px solid oklch(85% 0.08 58); border-radius:var(--r-md); padding:0.5rem 0.65rem; font-size:0.76rem; margin-top:var(--sp-3); }
.tool-pane { display:none; }
.tool-pane.on { display:block; }
kbd.k { font-family:var(--font-mono); font-size:0.68rem; background:var(--bg-2); border:1px solid var(--border-2); border-radius:3px; padding:0 0.25rem; }

.modal-back { position:fixed; inset:0; background:rgba(28,27,25,0.4); z-index:3000; display:none; align-items:center; justify-content:center; padding:var(--sp-4); }
.modal-back.show { display:flex; }
.modal { background:var(--surface); border-radius:var(--r-lg); box-shadow:var(--shadow-lg); width:min(460px,100%); padding:var(--sp-6); }
.modal h2 { font-size:1.1rem; margin-bottom:var(--sp-3); }
.toast { position:fixed; bottom:2rem; left:50%; transform:translateX(-50%); background:var(--ink); color:#fff; padding:0.5rem 1.1rem; border-radius:var(--r-md); font-size:0.85rem; font-weight:500; z-index:4000; opacity:0; transition:opacity 0.3s; pointer-events:none; max-width:90vw; text-align:center; }
.toast.show { opacity:1; }
.leaflet-tooltip.pk-tip { font-size:0.75rem; }
.crop-handle { width:16px; height:16px; border-radius:50%; border:3px solid #fff; box-shadow:0 1px 4px rgba(0,0,0,0.4); }


/* Edit mode chrome */
body { color-scheme:dark; }
.topbar { background:#141311; border-bottom:1px solid #000; box-shadow:inset 0 3px 0 0 #E6B84A; }
.topbar-logo img { filter:invert(1); }
.mode-tag { display:inline-flex; align-items:center; gap:0.35rem; font-size:0.66rem; font-weight:700; letter-spacing:0.1em; color:#1C1B19; background:var(--cta); border-radius:100px; padding:0.2rem 0.6rem; flex-shrink:0; }
.mode-tag::before { content:''; width:6px; height:6px; border-radius:50%; background:#1C1B19; animation:pulse 1.6s ease-in-out infinite; }
@keyframes pulse { 50% { opacity:0.25; } }
@media (prefers-reduced-motion: reduce) { .mode-tag::before { animation:none; } }
.btn-primary { background:var(--cta); color:#1C1B19; font-weight:700; }
.btn-primary:hover:not(:disabled) { background:var(--cta); filter:brightness(1.07); }
.btn-primary:disabled { background:var(--bg-3); color:var(--ink-3); filter:none; }
.tool-btn.active { background:var(--cta); color:#1C1B19; }
.seg button.on { background:var(--accent); color:#1C1B19; }
.ge-rail { background:#141311; border-right-color:#000; }
.ge-opts { background:var(--surface); border-right-color:#000; }
.info-card { border-color:#000; }
.ge-profile { background:#141311; border-top-color:#000; }
.hist-list li.cur { color:var(--accent-2); }
input[type=range], input[type=checkbox], input[type=radio] { accent-color:#E6B84A; }
input[type=text], input[type=file] { background:var(--bg); color:var(--ink); border-color:var(--border-2); }
.toast { background:#F3F1EC; color:#1C1B19; }
.warn { background:var(--orange-bg); color:var(--orange); border-color:var(--accent-border); }
.map-hint { background:rgba(20,19,17,0.9); border:1px solid #E6B84A; }
#ge-map { outline:none; }
.ge-map-wrap { box-shadow:inset 0 0 0 2px #E6B84A; }
.leaflet-container { font-family:var(--font-sans); }

#btnPanel { display:none; }
.narrow-only { display:none; }
@media (max-width: 1280px) {
  .topbar-logo span, .save-state { display:none; }
}
@media (max-width: 1100px) {
  #btnDownload, #btnFeedback { display:none; }
  .narrow-only { display:flex; }
  .ge-body { overflow:hidden; }
  .ge-body { grid-template-columns:68px 240px minmax(0,1fr); }
  .info-card { width:240px; }
}
@media (max-width: 760px) {
  .topbar { padding:0 var(--sp-2); gap:var(--sp-2); }
  .topbar-divider, .ge-title .ref, .mode-tag { display:none; }
  .ge-body { grid-template-columns:56px minmax(0,1fr); }
  .ge-opts { position:absolute; top:0; left:56px; bottom:0; width:min(290px, calc(100vw - 72px)); z-index:1500; transform:translateX(calc(-100% - 56px)); transition:transform 0.2s ease; box-shadow:var(--shadow-lg); }
  .ge-body.panel-open .ge-opts { transform:none; }
  .opts-close { display:inline-flex; position:absolute; top:8px; right:8px; }
  #btnPanel { display:inline-flex; }
  #btnPanel.on { background:var(--bg-3); color:var(--ink); }
  .info-card { width:min(230px, calc(100% - 20px)); }
  .info-sec summary .sub { display:none; }
  .tool-btn { font-size:0.6rem; padding:0.45rem 0.1rem; }
  .tool-btn kbd { display:none; }
  .map-hint { max-width:80%; font-size:0.72rem; }
}
</style>
</head>
<body>
<div class="ge-app">
  <header class="topbar">
    <a href="index.php" class="topbar-logo" id="topLogo"><img src="sota-planner-logo.svg?v=20261208" width="28" height="28" alt=""><span>SOTAplanner</span></a>
    <div class="topbar-divider"></div>
    <div class="ge-title">
      <?php if ($summit['sota_ref']): ?><span class="ref"><?= htmlspecialchars($summit['sota_ref']) ?></span><?php endif; ?>
      <span class="name"><?= htmlspecialchars($summit['name']) ?></span>
      <span class="beta-tag">BETA</span>
    </div>
    <span class="mode-tag">EDIT MODE</span>
    <div class="topbar-right">
      <span class="save-state" id="saveState">Loading track</span>
      <button class="btn btn-ghost btn-icon" id="btnUndo" title="Undo (Cmd+Z)" disabled>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 14 4 9l5-5"/><path d="M4 9h11a5 5 0 0 1 0 10h-3"/></svg>
      </button>
      <button class="btn btn-ghost btn-icon" id="btnRedo" title="Redo (Shift+Cmd+Z)" disabled>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 14 5-5-5-5"/><path d="M20 9H9a5 5 0 0 0 0 10h3"/></svg>
      </button>
      <button class="btn btn-ghost btn-sm" id="btnDownload" title="Download the track as it is now">Download</button>
      <a class="btn btn-ghost btn-sm" id="btnFeedback" href="<?= htmlspecialchars($cfg['feedback']) ?>" target="_blank" rel="noopener" title="Tell us what worked and what did not (opens the Beta Features page in a new tab)">Feedback</a>
      <button class="btn btn-ghost btn-sm" id="btnExit" title="Go back to the summit page">Exit editor</button>
      <button class="btn btn-primary btn-sm" id="btnSave" disabled>Save track</button>
      <button class="btn btn-ghost btn-sm" id="btnPanel" title="Show or hide the tool options">Options</button>
    </div>
  </header>

  <div class="ge-body">
    <nav class="ge-rail" aria-label="Editing tools">
      <button class="tool-btn active" data-tool="select" title="Select and move points (V)">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><path d="M5 3l13 8-6 1.5L9 19z"/></svg>Select<kbd>V</kbd></button>
      <button class="tool-btn" data-tool="move" title="Move a group: draw a loop around points, then drag them together (M)">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="9" rx="8.5" ry="5.5" stroke-dasharray="3 2.6"/><path d="M8.5 14c-.6 2.2-2.2 3.8-4.5 4.6"/><circle cx="9.5" cy="8.5" r="1.1" fill="currentColor"/><circle cx="14" cy="9.5" r="1.1" fill="currentColor"/></svg>Move<kbd>M</kbd></button>
      <button class="tool-btn" data-tool="draw" title="Draw: click points or drag to draw, following trails (D)">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L8 18l-4 1 1-4z"/><path d="M14.5 5.5l3 3"/></svg>Draw<kbd>D</kbd></button>
      <button class="tool-btn" data-tool="erase" title="Eraser: wipe out part of the track (E)">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 20H8.5L3.6 15.1a2 2 0 0 1 0-2.8L13 2.9a2 2 0 0 1 2.8 0l4.3 4.3a2 2 0 0 1 0 2.8L11 19"/><path d="M8 10.5l6 6"/></svg>Erase<kbd>E</kbd></button>
      <button class="tool-btn" data-tool="crop" title="Crop: trim the start or end (C)">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2v14a2 2 0 0 0 2 2h14"/><path d="M18 22V8a2 2 0 0 0-2-2H2"/></svg>Crop<kbd>C</kbd></button>
      <button class="tool-btn" data-tool="fix" title="Fix a section: replace a bad part along trails, with a straight line or by hand (F)">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="5" cy="18" r="2"/><circle cx="19" cy="6" r="2"/><path d="M7 18h4a4 4 0 0 0 4-4v-4a4 4 0 0 1 4-4"/></svg>Fix section<kbd>F</kbd></button>
      <div class="rail-sep"></div>
      <button class="tool-btn" data-tool="tools" title="Reverse, simplify, elevations, join, add a file (T)">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.5 2.5-2.4-.6-.6-2.4z"/></svg>Track tools<kbd>T</kbd></button>
    </nav>

    <aside class="ge-opts" aria-label="Tool options">
      <div class="pnl" id="toolPanel" style="position:relative;">
        <button class="btn btn-ghost btn-sm btn-icon opts-close" id="btnOptsClose" title="Hide the options" aria-label="Hide the options"><svg width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden="true"><path d="M2 2l8 8M10 2l-8 8" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg></button>
        <div class="tool-pane on" data-pane="select">
          <h2>Select and move</h2>
          <p>Drag a point to move it. Drag the line between points to add a new point. Click a point to select it.</p>
          <p class="help">Hold <kbd class="k">Space</kbd> and drag to pan in any tool. <kbd class="k">Delete</kbd> removes the selected point.</p>
          <div id="selBox" class="sel-box" style="display:none;">
            <div class="readout" id="selInfo"></div>
            <div class="btn-row">
              <button class="btn btn-ghost btn-sm" data-act="sel-delete">Delete point</button>
              <button class="btn btn-ghost btn-sm" data-act="sel-split">Split here</button>
              <button class="btn btn-ghost btn-sm" data-act="sel-crop-before">Remove all before</button>
              <button class="btn btn-ghost btn-sm" data-act="sel-crop-after">Remove all after</button>
            </div>
          </div>
        </div>

        <div class="tool-pane" data-pane="move">
          <h2>Move a group of points</h2>
          <p>Press and drag a loop around the points you want. Then drag any selected point, or anywhere inside the loop, to move them all together.</p>
          <p class="help">Hold <kbd class="k">Shift</kbd> while drawing to add more points to the selection. Click an empty spot to clear it. Hold <kbd class="k">Space</kbd> and drag to pan.</p>
          <div class="sel-box">
            <div class="readout" id="moveInfo">Nothing selected yet.</div>
            <div class="btn-row">
              <button class="btn btn-ghost btn-sm" data-act="move-all">Select all</button>
              <button class="btn btn-ghost btn-sm" data-act="move-clear">Clear selection</button>
              <button class="btn btn-ghost btn-sm" data-act="move-delete" id="btnMoveDelete">Delete selected</button>
            </div>
            <label class="chk" style="margin-top:var(--sp-3);"><input type="checkbox" id="moveEle" checked> Update elevations from terrain after a move</label>
          </div>
        </div>

        <div class="tool-pane" data-pane="draw">
          <h2>Draw</h2>
          <div class="opt-row">
            <span class="opt-label">How to draw</span>
            <div class="seg" id="drawModeSeg" style="box-shadow:none;">
              <button data-mode="click" class="on">Click points</button><button data-mode="drag">Drag to draw</button>
            </div>
            <p class="help" id="drawModeHelp"></p>
          </div>
          <div class="opt-row">
            <label class="chk"><input type="checkbox" id="drawSnap" checked> <span><strong>Follow trails</strong><br><span class="help" style="margin:0;">The line follows the trails on the map. Turn this off where no trail is mapped, to get straight lines or exactly what you sketch.</span></span></label>
          </div>
          <div class="opt-row">
            <span class="opt-label">Add to</span>
            <div class="seg" id="drawEndSeg" style="box-shadow:none;">
              <button data-end="end" class="on">End of track</button><button data-end="start">Start of track</button>
            </div>
            <p class="help">The pulsing yellow ring on the map shows where the next part joins.</p>
          </div>
          <div class="btn-row">
            <button class="btn btn-ghost btn-sm" data-act="new-piece" id="btnNewPiece">Start a separate piece</button>
          </div>
          <p class="help">Clicking near a parking or trailhead marker (map layer) snaps to it. Hold <kbd class="k">Space</kbd> and drag to pan.</p>
        </div>

        <div class="tool-pane" data-pane="erase">
          <h2>Eraser</h2>
          <p>Press and drag over the part of the track you want to wipe out. The red points are removed when you let go.</p>
          <div class="opt-row">
            <span class="opt-label">Eraser size <span class="readout" id="brushOut"></span></span>
            <input type="range" aria-label="Eraser size" id="brushSize" min="8" max="80" value="24">
          </div>
          <div class="opt-row">
            <span class="opt-label">When a middle section is erased</span>
            <div class="radio-list">
              <label><input type="radio" name="gapMode" value="straight" checked> Reconnect with a straight line</label>
              <label><input type="radio" name="gapMode" value="trail"> Reconnect along trails (when the erased part strayed off the trail)</label>
              <label><input type="radio" name="gapMode" value="gap"> Leave a gap (two separate pieces)</label>
            </div>
          </div>
        </div>

        <div class="tool-pane" data-pane="crop">
          <h2>Crop</h2>
          <p>Drag the green and red handles on the bar at the top of the elevation profile, like trimming a video. Grey parts are removed. You can also click a spot on the track to move the nearer handle there, or drag the handles on the map.</p>
          <div class="opt-row readout" style="line-height:1.6;">
            <div><span style="color:#5FB383;">Start:</span> <span id="cropAOut"></span></div>
            <div><span style="color:#E07A7A;">End:</span> <span id="cropBOut"></span></div>
          </div>
          <div class="readout" id="cropSummary" style="margin-top:0.5rem;"></div>
          <div class="btn-row">
            <button class="btn btn-primary btn-sm" data-act="crop-apply">Apply crop</button>
            <button class="btn btn-ghost btn-sm" data-act="crop-reset">Reset</button>
          </div>
          <p class="help">Tip: a long flat tail at the end of the profile is usually the drive home. Arrow keys move a selected handle one point at a time.</p>
        </div>

        <div class="tool-pane" data-pane="fix">
          <h2>Fix a section</h2>
          <p>Click the track where the bad part starts, then where it ends. Then choose what replaces it.</p>
          <div class="sel-box">
            <div class="readout" id="fixInfo">Step 1: click the start of the bad part.</div>
            <div id="fixChoose" style="display:none;">
              <span class="opt-label" style="margin-top:var(--sp-3);">Replace the red part with</span>
              <div class="seg" id="fixModeSeg" style="box-shadow:none;">
                <button data-mode="trail" class="on">Along trails</button><button data-mode="straight">Straight line</button><button data-mode="draw">Draw it myself</button>
              </div>
              <p class="help" id="fixModeHelp"></p>
              <div class="legend">
                <div><span class="sw old"></span>Red, removed: <b id="fixOld"></b></div>
                <div><span class="sw new"></span>Blue, the new part: <b id="fixNew"></b></div>
              </div>
              <div class="warn" id="fixWarn" style="display:none;"></div>
              <div class="btn-row">
                <button class="btn btn-primary btn-sm" data-act="fix-apply" id="btnFixApply">Replace the red part</button>
                <button class="btn btn-ghost btn-sm" data-act="fix-clear-draw" id="btnFixClear" style="display:none;">Clear my line</button>
                <button class="btn btn-ghost btn-sm" data-act="fix-cancel">Cancel</button>
              </div>
            </div>
            <div class="btn-row" id="fixCancelOnly" style="display:none;"><button class="btn btn-ghost btn-sm" data-act="fix-cancel">Start over</button></div>
          </div>
        </div>

        <div class="tool-pane" data-pane="tools">
          <h2>Track tools</h2>
          <div class="btn-row" style="margin-top:0.25rem;">
            <button class="btn btn-ghost btn-sm" data-act="reverse">Reverse direction</button>
            <button class="btn btn-ghost btn-sm" data-act="to-summit">Extend to summit</button>
            <button class="btn btn-ghost btn-sm" data-act="join">Join pieces</button>
          </div>
          <div class="opt-row" style="margin-top:var(--sp-4);">
            <span class="opt-label">Simplify (fewer points) <span class="readout" id="simpOut"></span></span>
            <input type="range" aria-label="Simplify amount" id="simpTol" min="0" max="30" step="1" value="0">
            <div class="help" id="simpInfo">Removes points that do not change the shape by more than this distance.</div>
            <div class="btn-row"><button class="btn btn-ghost btn-sm" data-act="simplify" id="btnSimplify" disabled>Apply simplify</button></div>
          </div>
          <div class="opt-row" style="margin-top:var(--sp-4);">
            <span class="opt-label">Elevation</span>
            <p class="help" style="margin-top:0;">Replace every point's elevation with terrain data. Useful for drawn tracks or tracks with bad GPS heights.</p>
            <div class="btn-row"><button class="btn btn-ghost btn-sm" data-act="elevations">Refresh elevations</button></div>
          </div>
          <div class="opt-row" style="margin-top:var(--sp-4);">
            <span class="opt-label">Add a GPX file</span>
            <input type="file" aria-label="Add a GPX file" id="addFile" accept=".gpx" style="font-size:0.78rem; width:100%;">
            <div class="radio-list" style="margin-top:0.4rem;">
              <label><input type="radio" name="addMode" value="add" checked> Add it as another piece</label>
              <label><input type="radio" name="addMode" value="replace"> Replace the current track</label>
            </div>
          </div>
          <div class="btn-row" style="margin-top:var(--sp-4);">
            <button class="btn btn-danger btn-sm" data-act="clear">Clear the whole track</button>
          </div>
        </div>
      </div>

      <div class="pnl narrow-only" style="gap:var(--sp-2); flex-wrap:wrap;">
        <button class="btn btn-ghost btn-sm" onclick="document.getElementById('btnDownload').click()">Download GPX</button>
        <a class="btn btn-ghost btn-sm" href="<?= htmlspecialchars($cfg['feedback']) ?>" target="_blank" rel="noopener">Send feedback</a>
      </div>
      <div class="pnl" style="border-bottom:none;">
        <p class="help" style="margin-top:0;"><strong>Safety:</strong> <?= htmlspecialchars(safety_disclaimer_text()) ?></p>
        <p class="help">Map data &copy; OpenStreetMap contributors. Trail routing by our BRouter server, elevations from Open-Meteo (Copernicus DEM). <a href="terms.php" target="_blank" rel="noopener">Terms</a> &middot; <a href="privacy.php" target="_blank" rel="noopener">Privacy</a> &middot; <a href="accessibility.php" target="_blank" rel="noopener">Accessibility</a></p>
      </div>
    </aside>

    <main class="ge-main">
      <div class="ge-map-wrap" id="mapWrap">
        <div id="ge-map"></div>
        <div class="map-hint" id="mapHint">Loading track</div>
        <div class="crop-coach" id="cropCoach" aria-live="polite">
          <div class="bubble">Drag the <span style="color:#1E6B40;">green</span> and <span style="color:#A02424;">red</span> handles on the bar below to trim the start or end of the track</div>
          <svg width="28" height="22" viewBox="0 0 28 22" aria-hidden="true"><path d="M14 22 0 4V0h28v4z" fill="currentColor"/></svg>
        </div>
        <div class="map-busy" id="mapBusy"><span class="spin"></span><span id="mapBusyText">Working</span></div>
        <div class="brush" id="brush"></div>
        <div class="info-card" id="infoCard">
          <button class="info-head" id="infoHead" aria-expanded="true" title="Show or hide the track numbers">
            <span class="t">Track</span><span class="mini" id="statsMini"></span>
            <svg class="chev" width="10" height="6" viewBox="0 0 10 6" fill="none" aria-hidden="true"><path d="M1 1l4 4 4-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </button>
          <div class="info-body">
            <div class="stat-grid" id="stats"></div>
            <div class="warn" id="gapWarn" style="display:none;"></div>
            <details class="info-sec" open>
              <summary>Edit history <span class="sub">click a step to go back</span></summary>
              <ul class="hist-list" id="histList"></ul>
            </details>
            <details class="info-sec">
              <summary>Saved versions</summary>
              <ul class="ver-list" id="verList"><li class="meta">Nothing saved from the editor yet.</li></ul>
              <p class="help">Every save keeps the earlier versions, so the track as it was before editing can always be restored.</p>
            </details>
          </div>
        </div>
        <div class="map-layers">
          <div class="seg" id="baseSeg">
            <button data-base="topo" class="on">Topo</button><button data-base="street">Street</button><button data-base="satellite">Satellite</button>
          </div>
          <div class="layer-toggles">
            <label title="Show or hide the track's points (P)"><input type="checkbox" id="lyrPoints" checked> Track points <kbd class="k">P</kbd></label>
            <label><input type="checkbox" id="lyrTrails"> Hiking trails</label>
            <label><input type="checkbox" id="lyrParking"> Parking and trailheads</label>
            <label><input type="checkbox" id="lyrOriginal" checked> Track as opened</label>
          </div>
        </div>
      </div>
      <div class="ge-profile" id="profWrap">
        <canvas id="ge-prof"></canvas>
        <div class="crop-ui" id="cropUi">
          <div class="crop-strip" id="cropStrip"></div>
          <div class="crop-keep" id="cropKeep"></div>
          <div class="crop-grip a" id="cropGripA"><span class="tab" tabindex="0" role="slider" aria-label="New start of the track"></span><span class="hit"></span><span class="crop-lbl" id="cropLblA"></span></div>
          <div class="crop-grip b" id="cropGripB"><span class="tab" tabindex="0" role="slider" aria-label="New end of the track"></span><span class="hit"></span><span class="crop-lbl" id="cropLblB"></span></div>
        </div>
        <div class="prof-note" id="profNote">Elevation profile</div>
      </div>
    </main>

  </div>
</div>

<div class="modal-back" id="saveModal">
  <div class="modal" role="dialog" aria-modal="true" aria-labelledby="saveTitle">
    <h2 id="saveTitle">Save this track</h2>
    <div class="readout" id="saveSummary" style="margin-bottom:var(--sp-3);"></div>
    <label class="chk"><input type="checkbox" id="optPlanning" checked> Use this track for planning (distance, climb and hike time)</label>
    <label class="chk"><input type="checkbox" id="optStart"> <span id="optStartLabel">Move the starting point to the low end of the track</span></label>
    <div class="opt-row">
      <span class="opt-label">Note for this version (optional)</span>
      <input type="text" aria-label="Note for this saved version" id="optLabel" maxlength="80" placeholder="e.g. Trimmed the drive home" style="width:100%; padding:0.5rem 0.65rem; border:1px solid var(--border); border-radius:var(--r-md); font-family:var(--font-sans); font-size:0.85rem;">
    </div>
    <div class="warn" id="saveWarn" style="display:none;"></div>
    <p class="help">The summit keeps every earlier version. You can restore the original from Saved versions at any time.
      Your edit (with your callsign and note) is also offered to every SOTAplanner user who has this summit. It only replaces their track if they choose it.</p>
    <div class="btn-row" style="justify-content:flex-end; margin-top:var(--sp-4);">
      <button class="btn btn-ghost" data-act="save-cancel">Cancel</button>
      <button class="btn btn-ghost" data-act="save-exit" id="btnSaveExit">Save and exit</button>
      <button class="btn btn-primary" data-act="save-confirm" id="btnSaveConfirm">Save</button>
    </div>
  </div>
</div>

<div class="modal-back" id="leaveModal">
  <div class="modal" role="dialog" aria-modal="true" aria-labelledby="leaveTitle">
    <h2 id="leaveTitle">Leave without saving?</h2>
    <p id="leaveText" style="font-size:0.88rem; color:var(--ink-2);"></p>
    <div class="btn-row" style="justify-content:flex-end; margin-top:var(--sp-4);">
      <button class="btn btn-ghost" data-act="leave-stay">Keep editing</button>
      <button class="btn btn-danger" data-act="leave-discard">Discard changes</button>
      <button class="btn btn-primary" data-act="leave-save">Save first</button>
    </div>
  </div>
</div>
<div class="toast" id="toast"></div>

<script>window.GPX_EDITOR_CFG = <?= json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="gpx_editor.js?v=<?= $v('gpx_editor.js') ?>"></script>
<?php site_a11y_assets(); ?>
</body>
</html>
