/*
 * SOTAplanner GPX editor (beta). Page: gpx_editor.php, server: gpx_editor_api.php.
 *
 * The track is a list of pieces (GPX track segments); each piece is a list of points
 * [lat, lon, ele|null, time|null]. Every change goes through commit(label), which stores a full
 * copy in the undo history, so undo / redo / jump-to-step are just copies back.
 *
 * Tools: select (drag, insert, delete, split), draw (along trails via BRouter, straight, freehand),
 * erase (brush), crop (handles on the profile timeline and the map), fix (replace a section along
 * trails, straight or by hand), track tools (reverse, simplify,
 * terrain elevations, extend to summit, join pieces, add a file, clear).
 */
(function () {
  'use strict';
  const CFG = window.GPX_EDITOR_CFG;
  const METRIC = CFG.units === 'metric';
  const $ = (id) => document.getElementById(id);
  const TRACK_COLOR = '#9B6328';
  const SEL_COLOR = '#2B5CA0';

  // ── Small helpers ─────────────────────────────────────────────────────────
  const R_EARTH = 6371000, RAD = Math.PI / 180;
  function dist(a, b) {
    const dLat = (b[0] - a[0]) * RAD, dLon = (b[1] - a[1]) * RAD;
    const s = Math.sin(dLat / 2) ** 2 + Math.cos(a[0] * RAD) * Math.cos(b[0] * RAD) * Math.sin(dLon / 2) ** 2;
    return 2 * R_EARTH * Math.asin(Math.min(1, Math.sqrt(s)));
  }
  const r7 = (x) => Math.round(x * 1e7) / 1e7;
  const r1 = (x) => (x == null ? null : Math.round(x * 10) / 10);
  const pt = (lat, lon, ele) => [r7(lat), r7(lon), ele == null ? null : r1(ele), null];
  const clone = (segs) => segs.map((s) => s.map((p) => p.slice()));
  function fmtDist(m) {
    if (METRIC) return m < 1000 ? Math.round(m) + ' m' : (m / 1000).toFixed(2) + ' km';
    const mi = m / 1609.344;
    return mi < 0.1 ? Math.round(m * 3.28084) + ' ft' : mi.toFixed(2) + ' mi';
  }
  const fmtEle = (m) => (m == null ? '-' : METRIC ? Math.round(m) + ' m' : Math.round(m * 3.28084).toLocaleString() + ' ft');
  const esc = (t) => { const d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; };
  function toast(msg, ms) {
    const t = $('toast'); t.textContent = msg; t.classList.add('show');
    clearTimeout(t._h); t._h = setTimeout(() => t.classList.remove('show'), ms || 2600);
  }
  let busyCount = 0;
  function busy(on, text) {
    busyCount = Math.max(0, busyCount + (on ? 1 : -1));
    if (text) $('mapBusyText').textContent = text;
    $('mapBusy').classList.toggle('show', busyCount > 0);
    updateButtons();
  }

  function api(action, body) {
    const opts = { method: body ? 'POST' : 'GET', credentials: 'same-origin', headers: { 'X-GPX-Editor': '1' } };
    if (body) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
    return fetch('gpx_editor_api.php?summit=' + CFG.summitId + '&action=' + action, opts)
      .then((r) => r.json().catch(() => ({ ok: false, error: 'Server error (' + r.status + ')' })))
      .catch(() => ({ ok: false, error: 'Could not reach the server' }));
  }

  // One operation at a time (routing calls are async): clicks queue up in order.
  let queue = Promise.resolve();
  function enqueue(fn) {
    queue = queue.then(() => fn()).catch((e) => { console.error(e); toast('Something went wrong: ' + (e && e.message ? e.message : e)); });
    return queue;
  }

  // ── Track state and history ───────────────────────────────────────────────
  let segs = [];
  const hist = [];
  let hIdx = -1;
  let savedEntry = null;
  let version = 0;           // bumps on every change, invalidates the hit-test cache

  function commit(label) {
    fillGaps();
    hist.splice(hIdx + 1);
    hist.push({ label: label, segs: clone(segs), t: new Date() });
    if (hist.length > 100) { hist.splice(1, 1); }   // keep the opened track as step 1
    hIdx = hist.length - 1;
    changed();
  }
  function jumpTo(i) {
    if (i < 0 || i >= hist.length || busyCount) return;
    hIdx = i; segs = clone(hist[i].segs); clearTransient(); changed();
  }
  const undo = () => { if (!fixUndo()) jumpTo(hIdx - 1); };
  const redo = () => jumpTo(hIdx + 1);
  const isDirty = () => hist[hIdx] !== savedEntry;

  function changed() {
    version++;
    segs = segs.filter((s) => s.length > 0);
    if (sel && (!segs[sel.si] || !segs[sel.si][sel.pi])) sel = null;
    if (msel.size) { for (const k of msel) { const [si, pi] = k.split(':').map(Number); if (!segs[si] || !segs[si][pi]) msel.delete(k); } }
    render();
    renderStats();
    renderHistory();
    drawProfile();
    if (tool === 'crop') cropEnter();
    if (tool === 'tools') simplifyPreview();
    renderMoveSel();
    updateButtons();
  }
  function totalPoints() { let n = 0; for (const s of segs) n += s.length; return n; }
  function flat() { const out = []; segs.forEach((s, si) => s.forEach((p, pi) => out.push({ si: si, pi: pi, p: p }))); return out; }
  function firstPt() { return segs.length ? segs[0][0] : null; }
  function lastPt() { if (!segs.length) return null; const s = segs[segs.length - 1]; return s[s.length - 1]; }

  // ── Map ───────────────────────────────────────────────────────────────────
  const map = L.map('ge-map', { doubleClickZoom: false, zoomControl: false, boxZoom: false }).setView([CFG.summit.lat, CFG.summit.lon], 14);
  L.control.zoom({ position: 'bottomleft' }).addTo(map);   // top left holds the map layers, top right the Track card
  const bases = {
    topo: L.tileLayer('https://{s}.tile.opentopomap.org/{z}/{x}/{y}.png', { attribution: '&copy; <a href="https://opentopomap.org">OpenTopoMap</a> &copy; <a href="https://openstreetmap.org">OpenStreetMap</a>', maxNativeZoom: 17, maxZoom: 20 }),
    street: L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '&copy; <a href="https://openstreetmap.org">OpenStreetMap</a>', maxNativeZoom: 19, maxZoom: 20 }),
    satellite: L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { attribution: '&copy; Esri', maxNativeZoom: 19, maxZoom: 20 }),
  };
  let activeBase = 'topo';
  bases.topo.addTo(map);
  document.querySelectorAll('#baseSeg button').forEach((b) => b.addEventListener('click', () => {
    const n = b.dataset.base; if (n === activeBase) return;
    map.removeLayer(bases[activeBase]); bases[n].addTo(map); bases[n].bringToBack(); activeBase = n;
    document.querySelectorAll('#baseSeg button').forEach((x) => x.classList.toggle('on', x === b));
  }));
  const trailsLayer = L.tileLayer('https://tile.waymarkedtrails.org/hiking/{z}/{x}/{y}.png', { attribution: 'Trails &copy; <a href="https://hiking.waymarkedtrails.org">Waymarked Trails</a>', maxNativeZoom: 18, maxZoom: 20, opacity: 0.8 });
  $('lyrTrails').addEventListener('change', (e) => { e.target.checked ? trailsLayer.addTo(map) : map.removeLayer(trailsLayer); });

  const renderer = L.canvas({ padding: 0.3, tolerance: 4 });
  const ghostLayer = L.layerGroup().addTo(map);
  const trackLayer = L.layerGroup().addTo(map);
  const pointsLayer = L.layerGroup().addTo(map);
  const overlayLayer = L.layerGroup().addTo(map);   // tool previews (crop grey parts, fix route, erase marks)
  const fixedLayer = L.layerGroup().addTo(map);     // summit, start, endpoints

  // Summit, starting point, activation zone
  L.circleMarker([CFG.summit.lat, CFG.summit.lon], { radius: 7, color: '#fff', weight: 2, fillColor: '#C03030', fillOpacity: 1, interactive: true })
    .bindTooltip((CFG.summit.ref ? CFG.summit.ref + ' ' : '') + CFG.summit.name, { direction: 'top' }).addTo(map);
  let startMarker = null;
  function drawStartMarker() {
    if (startMarker) map.removeLayer(startMarker);
    if (!CFG.start) return;
    startMarker = L.circleMarker([CFG.start.lat, CFG.start.lon], { radius: 6, color: '#fff', weight: 2, fillColor: '#2D8653', fillOpacity: 1 })
      .bindTooltip('Starting point (saved on the summit)', { direction: 'top' }).addTo(map);
  }
  drawStartMarker();
  if (CFG.summit.ref) {
    fetch('activation_zone.php?sota_ref=' + encodeURIComponent(CFG.summit.ref), { credentials: 'same-origin' })
      .then((r) => r.json()).then((d) => {
        if (!d || !d.polygon) return;
        const poly = d.polygon; let c;
        if (Array.isArray(poly[0]) && Array.isArray(poly[0][0]) && Array.isArray(poly[0][0][0])) c = poly[0][0];
        else if (Array.isArray(poly[0]) && Array.isArray(poly[0][0])) c = poly[0];
        else c = poly;
        L.polygon(c.map((x) => [x[1], x[0]]), { color: '#CC2200', weight: 1.5, dashArray: '5,4', fillOpacity: 0.08, interactive: false }).addTo(map);
      }).catch(() => {});
  }

  // Parking and trailheads (OpenStreetMap list on our BRouter box)
  let parking = null; const parkingLayer = L.layerGroup();
  $('lyrParking').addEventListener('change', (e) => {
    if (!e.target.checked) { map.removeLayer(parkingLayer); return; }
    parkingLayer.addTo(map);
    if (parking) return;
    busy(true, 'Loading parking and trailheads');
    api('parking').then((d) => {
      busy(false);
      if (!d.ok) { toast(d.error || 'Could not load parking'); return; }
      parking = d.points;
      parking.forEach((p) => {
        const isT = p[0] === 'T';
        const label = (isT ? 'Trailhead' : 'Parking') + (p[3] ? ': ' + p[3] : '') + (p[4] && p[4] !== 'yes' && p[4] !== 'public' ? ' (access: ' + p[4] + ')' : '') + (p[5] === 'yes' ? ', fee' : '');
        L.circleMarker([p[1], p[2]], { radius: isT ? 6 : 5, color: '#fff', weight: 1.5, fillColor: isT ? '#2D8653' : '#2B5CA0', fillOpacity: 0.95, renderer: renderer })
          .bindTooltip(label, { className: 'pk-tip', direction: 'top' }).addTo(parkingLayer);
      });
      toast(parking.length + ' parking lots and trailheads within 8 km' + (d.partial ? ' (some map squares could not be loaded)' : ''));
    });
  });
  function snapToParking(latlng) {
    if (!parking || !map.hasLayer(parkingLayer)) return null;
    const m = map.latLngToContainerPoint(latlng);
    let best = null, bd = 14 * 14;
    for (const p of parking) {
      const q = map.latLngToContainerPoint([p[1], p[2]]);
      const d = (q.x - m.x) ** 2 + (q.y - m.y) ** 2;
      if (d < bd) { bd = d; best = p; }
    }
    return best ? L.latLng(best[1], best[2]) : null;
  }

  // ── Rendering ─────────────────────────────────────────────────────────────
  let segLines = [];
  let sel = null;           // selected point {si, pi}
  function render() {
    trackLayer.clearLayers(); fixedLayer.clearLayers();
    segLines = segs.map((s) => L.polyline(s.map((p) => [p[0], p[1]]), { renderer: renderer, color: TRACK_COLOR, weight: 4, opacity: 0.92, interactive: false }).addTo(trackLayer));
    for (let i = 1; i < segs.length; i++) {
      const a = segs[i - 1][segs[i - 1].length - 1], b = segs[i][0];
      L.polyline([[a[0], a[1]], [b[0], b[1]]], { renderer: renderer, color: '#8C8A86', weight: 2, dashArray: '3,6', interactive: false }).addTo(trackLayer);
    }
    const f = firstPt(), l = lastPt();
    if (f) L.circleMarker([f[0], f[1]], { radius: 7, color: '#fff', weight: 2, fillColor: '#2D8653', fillOpacity: 1, interactive: false, renderer: renderer }).addTo(fixedLayer);
    if (l && totalPoints() > 1) L.circleMarker([l[0], l[1]], { radius: 7, color: '#fff', weight: 2, fillColor: '#1C1B19', fillOpacity: 1, interactive: false, renderer: renderer }).addTo(fixedLayer);
    renderPoints();
    renderGhost();
    if (typeof renderAnchor === 'function') renderAnchor();
  }
  // During a drag only the moved piece's line and the dragged dot are redrawn
  let dragDot = null;
  function renderLight(si, pi) {
    if (segLines[si]) segLines[si].setLatLngs(segs[si].map((p) => [p[0], p[1]]));
    const p = segs[si][pi];
    if (!dragDot) dragDot = L.circleMarker([p[0], p[1]], { radius: 6, color: '#fff', weight: 2, fillColor: SEL_COLOR, fillOpacity: 1, interactive: false }).addTo(overlayLayer);
    else dragDot.setLatLng([p[0], p[1]]);
  }
  let showPoints = true;
  function renderPoints() {
    pointsLayer.clearLayers();
    if (!showPoints) { hintExtra = ''; return; }
    const b = map.getBounds().pad(0.1);
    const vis = [];
    for (let si = 0; si < segs.length; si++) for (let pi = 0; pi < segs[si].length; pi++) {
      const p = segs[si][pi]; if (b.contains([p[0], p[1]])) vis.push(p);
    }
    if (vis.length > 2500) { hintExtra = ' Zoom in to see single points.'; setHint(); return; }
    hintExtra = ''; setHint();
    for (const p of vis) L.circleMarker([p[0], p[1]], { radius: 3.5, color: TRACK_COLOR, weight: 1.5, fillColor: '#fff', fillOpacity: 1, interactive: false, renderer: renderer }).addTo(pointsLayer);
    if (sel && segs[sel.si] && segs[sel.si][sel.pi]) {
      const p = segs[sel.si][sel.pi];
      L.circleMarker([p[0], p[1]], { radius: 7, color: '#fff', weight: 2, fillColor: SEL_COLOR, fillOpacity: 1, interactive: false, renderer: renderer }).addTo(pointsLayer);
    }
  }
  map.on('moveend zoomend', () => { renderPoints(); });
  function togglePoints() { $('lyrPoints').checked = !$('lyrPoints').checked; setPoints(); }
  function setPoints() { showPoints = $('lyrPoints').checked; renderPoints(); setHint(); }
  $('lyrPoints').addEventListener('change', setPoints);
  let guideSegs = null;   // "Draw a new track": the track in use, shown as the guide line
  function renderGhost() {
    ghostLayer.clearLayers();
    if (!$('lyrOriginal').checked || !hist.length) return;
    const g = guideSegs || hist[0].segs;
    if (hIdx === 0 && !guideSegs) return;
    // The guide for a new track uses the summit page's brown track color, so it stands out from the map's dotted trails
    const st = guideSegs ? { color: '#9B6328', weight: 4, opacity: 0.6, dashArray: '8,8' } : { color: '#6E6C68', weight: 3, opacity: 0.45, dashArray: '2,6' };
    g.forEach((s) => L.polyline(s.map((p) => [p[0], p[1]]), Object.assign({ renderer: renderer, interactive: false }, st)).addTo(ghostLayer));
  }
  $('lyrOriginal').addEventListener('change', renderGhost);

  // ── Hit testing in projected pixels (cache per zoom level and track version) ──
  let projCache = null;
  function proj() {
    const z = map.getZoom();
    if (projCache && projCache.z === z && projCache.v === version) return projCache;
    const pts = [];
    segs.forEach((s, si) => s.forEach((p, pi) => { const q = map.project([p[0], p[1]], z); pts.push({ si: si, pi: pi, x: q.x, y: q.y }); }));
    projCache = { z: z, v: version, pts: pts };
    return projCache;
  }
  function hitPoint(latlng, maxPx) {
    const c = proj(), m = map.project(latlng, c.z);
    let best = null, bd = maxPx * maxPx;
    for (const q of c.pts) { const d = (q.x - m.x) ** 2 + (q.y - m.y) ** 2; if (d < bd) { bd = d; best = q; } }
    return best;
  }
  function hitLine(latlng, maxPx) {
    const c = proj(), m = map.project(latlng, c.z);
    let best = null, bd = maxPx * maxPx;
    for (let k = 1; k < c.pts.length; k++) {
      const a = c.pts[k - 1], b = c.pts[k];
      if (a.si !== b.si) continue;
      const vx = b.x - a.x, vy = b.y - a.y, len2 = vx * vx + vy * vy;
      let t = len2 ? ((m.x - a.x) * vx + (m.y - a.y) * vy) / len2 : 0;
      t = Math.max(0, Math.min(1, t));
      const px = a.x + t * vx, py = a.y + t * vy, d = (px - m.x) ** 2 + (py - m.y) ** 2;
      if (d < bd) { bd = d; best = { si: a.si, pi: a.pi, t: t, ll: map.unproject([px, py], c.z) }; }
    }
    return best;
  }
  // Nearest point on the track to a latlng (for crop handles and the fix tool)
  function nearestFlatIndex(latlng) {
    const c = proj(), m = map.project(latlng, c.z);
    let best = -1, bd = Infinity;
    c.pts.forEach((q, k) => { const d = (q.x - m.x) ** 2 + (q.y - m.y) ** 2; if (d < bd) { bd = d; best = k; } });
    return { k: best, px: Math.sqrt(bd) };
  }

  // ── Routing and elevation ─────────────────────────────────────────────────
  // Terrain heights from Open-Meteo, asked by the browser directly (free, no key, allows cross-site
  // calls; our DreamHost server often cannot reach it). Up to 100 points per call. If it fails or is
  // slow, we stop asking for 3 minutes and missing heights are filled from neighbouring points
  // (fillGaps), so editing never waits on it. Trail routes already carry BRouter's heights.
  let elevDownUntil = 0;
  async function elevationChunk(chunk) {
    if (Date.now() < elevDownUntil) return { ok: false };
    const lats = chunk.map((p) => p[0].toFixed(5)).join(','), lons = chunk.map((p) => p[1].toFixed(5)).join(',');
    try {
      const ctl = new AbortController(); const tm = setTimeout(() => ctl.abort(), 5000);
      const r = await fetch('https://api.open-meteo.com/v1/elevation?latitude=' + lats + '&longitude=' + lons, { signal: ctl.signal });
      clearTimeout(tm);
      if (r.ok) { const j = await r.json(); if (Array.isArray(j.elevation)) return { ok: true, ele: j.elevation.map((e) => (e == null ? null : r1(e))) }; }
    } catch (e) { /* treated as unavailable below */ }
    elevDownUntil = Date.now() + 180000;
    return { ok: false };
  }
  let elevWarned = 0;
  async function fillElevations(points, label) {
    const need = points.filter((p) => p[2] == null);
    if (!need.length) return true;
    if (need.length > 6000) { toast('Too many points for terrain elevations; simplify first.'); return false; }
    if (Date.now() < elevDownUntil) return false;
    busy(true, label || 'Getting elevations');
    let ok = true;
    for (let i = 0; i < need.length; i += 100) {
      const chunk = need.slice(i, i + 100);
      const r = await elevationChunk(chunk);
      if (!r.ok) { ok = false; break; }
      chunk.forEach((p, k) => { if (r.ele[k] != null) p[2] = r.ele[k]; });
      if (need.length > 100) $('mapBusyText').textContent = (label || 'Getting elevations') + ' ' + Math.min(100, Math.round((i + 100) / need.length * 100)) + '%';
    }
    busy(false);
    if (!ok && Date.now() - elevWarned > 60000) {
      elevWarned = Date.now();
      toast('The terrain elevation service is not answering, so new points get heights estimated from their neighbours. Use Track tools, Refresh elevations, later.', 6000);
    }
    return ok;
  }
  // Points still without a height get one from their neighbours along the piece (ends copy the nearest).
  function fillGaps() {
    for (const s of segs) {
      let known = -1;
      for (let i = 0; i < s.length; i++) {
        if (s[i][2] == null) continue;
        if (known === -1) { for (let k = 0; k < i; k++) s[k][2] = s[i][2]; }
        else if (i - known > 1) { for (let k = known + 1; k < i; k++) s[k][2] = r1(s[known][2] + (s[i][2] - s[known][2]) * (k - known) / (i - known)); }
        known = i;
      }
      if (known >= 0) for (let k = known + 1; k < s.length; k++) s[k][2] = s[known][2];
    }
  }
  // Remove out-and-back spurs: when the path comes back to a point it already passed, drop the loop.
  function despur(pts) {
    const out = [];
    for (const p of pts) {
      for (let j = out.length - 3; j >= Math.max(0, out.length - 600); j--) {
        if (dist(out[j], p) < 2.5) { out.length = j; break; }
      }
      out.push(p);
    }
    return out;
  }
  // Route along trails through 2 or more waypoints (chained in calls of up to 10 points).
  async function routeVia(wps) {
    let all = [];
    for (let i = 0; i < wps.length - 1; i += 9) {
      const chunk = wps.slice(i, Math.min(wps.length, i + 10));
      if (chunk.length < 2) break;
      const r = await api('route', { from: [chunk[0][0], chunk[0][1]], to: [chunk[chunk.length - 1][0], chunk[chunk.length - 1][1]],
        via: chunk.slice(1, -1).map((p) => [p[0], p[1]]) });
      if (!r.ok) return { ok: false, error: r.error };
      const pts = r.coords.map((c) => pt(c[0], c[1], c[2]));
      if (all.length && pts.length && dist(all[all.length - 1], pts[0]) < 1) pts.shift();
      all = all.concat(pts);
    }
    return { ok: true, pts: wps.length > 2 ? despur(all) : all };
  }
  // Straight line from a to b with a point every ~25 m (so terrain elevations follow the ground)
  function straight(a, b) {
    const d = dist(a, b), n = Math.min(200, Math.max(1, Math.round(d / 25)));
    const out = [];
    for (let i = 1; i <= n; i++) out.push(pt(a[0] + (b[0] - a[0]) * i / n, a[1] + (b[1] - a[1]) * i / n, null));
    return out;
  }
  // Path from anchor a (already in the track) to target b, excluding a, ending at b.
  async function pathBetween(a, b, snap) {
    if (!snap) return { pts: straight(a, b), snapped: false };
    busy(true, 'Routing along trails');
    const r = await routeVia([a, b]);
    busy(false);
    if (!r.ok || !r.pts.length) return { pts: straight(a, b), snapped: false, error: r.error || 'No route' };
    // Both ends off the trail: walking to the trail and back off it is longer than going straight
    if (dist(a, r.pts[0]) + dist(r.pts[r.pts.length - 1], b) >= dist(a, b)) return { pts: straight(a, b), snapped: false, offTrail: true };
    let pts = r.pts;
    if (dist(pts[0], a) < 3) pts = pts.slice(1);
    if (!pts.length || dist(pts[pts.length - 1], b) > 20) pts = pts.concat(straight(pts.length ? pts[pts.length - 1] : a, b));
    return { pts: pts, snapped: true };
  }

  // ── Tools ─────────────────────────────────────────────────────────────────
  let tool = 'select';
  let hintExtra = '';
  const HINTS = {
    select: 'Drag points to move them. Drag the line to add a point.',
    move: '',
    draw: '',
    erase: 'Press and drag over the track to erase. Hold Space to pan.',
    crop: 'Drag the handles on the bar above the elevation profile, or click the track, to trim the start or end.',
    fix: '',
    tools: 'Track tools are in the options panel.',
  };
  function setHint() {
    let h = HINTS[tool];
    if (tool === 'draw') {
      const how = drawSnap() ? ' The line follows the trails.' : ' Straight lines, no trail snapping.';
      const where = !totalPoints() || newPiece ? '' : ' Adds to the ' + (drawEnd === 'end' ? 'end' : 'start') + ' of the track (yellow ring).';
      if (drawMode === 'drag') h = 'Drag to draw: press, draw, let go.' + where + (drawSnap() ? ' Snaps to trails when you let go.' : '') + ' Space + drag pans.';
      else h = (totalPoints() && !newPiece ? 'Click points: each click adds a point.' : 'Click points: click where the track should start.') + where + (totalPoints() && !newPiece ? how : '');
      if (newPiece) h = 'Click where the separate piece should start.';
    }
    if (tool === 'move') h = msel.size ? 'Drag a selected point, or inside the loop, to move all ' + msel.size + ' together. Draw a new loop to pick others.' : 'Press and drag a loop around the points you want to move.';
    if (tool === 'fix') {
      h = fix.a == null ? 'Click the track where the bad part starts.' : fix.b == null ? 'Now click where the bad part ends.' :
        fix.mode === 'draw' ? 'Click to add bends or drag to sketch the new path between the blue points. Space + drag pans.' :
        'Red is removed, blue replaces it. Pick an option in the panel, then Replace.';
    }
    if (!segs.length && tool !== 'draw') h = 'No track yet. Choose Draw to make one.';
    $('mapHint').textContent = h + hintExtra;
  }
  function setCursor() {
    const wrap = $('mapWrap');
    wrap.classList.remove('cur-crosshair', 'cur-none', 'cur-pointer', 'cur-move', 'cur-pencil');
    if (tool === 'draw') wrap.classList.add(drawMode === 'drag' ? 'cur-pencil' : 'cur-crosshair');
    if (tool === 'fix') wrap.classList.add(fix.b != null && fix.mode === 'draw' ? 'cur-pencil' : 'cur-crosshair');
    if (tool === 'erase') wrap.classList.add('cur-none');
    if (tool === 'move') wrap.classList.add('cur-crosshair');
  }
  function setTool(t) {
    if (busyCount && t !== tool) { toast('Wait for the current step to finish'); return; }
    clearTransient();
    tool = t;
    document.querySelectorAll('.tool-btn').forEach((b) => b.classList.toggle('active', b.dataset.tool === t));
    document.querySelectorAll('.tool-pane').forEach((p) => p.classList.toggle('on', p.dataset.pane === t));
    $('toolPanel').scrollIntoView({ block: 'nearest' });
    $('profWrap').classList.toggle('cropping', t === 'crop');
    setCursor();
    if (t === 'crop') { if (segs.length) fitTrack(); cropEnter(); } else drawProfile();   // whole track in view, so the handles never pan the map
    cropCoach();
    if (t === 'tools') simplifyPreview();
    renderAnchor(); renderPoints(); setHint(); renderSel();
  }
  // On phones the options slide out next to the tools when a tool is picked
  const narrowQ = window.matchMedia('(max-width: 760px)');
  function setOptsOpen(open) {
    document.querySelector('.ge-body').classList.toggle('panel-open', open);
    $('btnPanel').classList.toggle('on', open);
  }
  document.querySelectorAll('.tool-btn').forEach((b) => b.addEventListener('click', () => {
    const again = b.dataset.tool === tool;
    setTool(b.dataset.tool);
    if (narrowQ.matches) setOptsOpen(again ? !document.querySelector('.ge-body').classList.contains('panel-open') : true);
  }));

  function clearTransient() {
    overlayLayer.clearLayers(); dragDot = null;
    moveClear();
    cropHandles.forEach((h) => map.removeLayer(h)); cropHandles = [];
    fixReset();
    $('brush').style.display = 'none';
    if (previewLine) { map.removeLayer(previewLine); previewLine = null; }
  }

  // ── Pointer handling: tools that need press-and-drag capture it before Leaflet pans ──
  const wrap = $('mapWrap');
  let spaceDown = false, gesture = null, suppressClick = false;
  function evPoint(e) {
    const t = e.touches && e.touches.length ? e.touches[0] : (e.changedTouches && e.changedTouches.length ? e.changedTouches[0] : e);
    const r = map.getContainer().getBoundingClientRect();
    return L.point(t.clientX - r.left, t.clientY - r.top);
  }
  const evLatLng = (e) => map.containerPointToLatLng(evPoint(e));
  function onDown(e) {
    if (spaceDown || busyCount) return;
    if (e.button !== undefined && e.button !== 0) return;
    if (e.target.closest('.leaflet-control, .map-layers, .info-card, .leaflet-marker-icon')) return;
    if (e.touches && e.touches.length > 1) return;
    const ll = evLatLng(e);
    let g = null;
    if (tool === 'select' && segs.length) {
      const hp = hitPoint(ll, 9);
      if (hp) g = { kind: 'move', si: hp.si, pi: hp.pi, insert: false };
      else {
        const hl = hitLine(ll, 7);
        if (hl) {
          const a = segs[hl.si][hl.pi], b = segs[hl.si][hl.pi + 1];
          const ele = a[2] != null && b[2] != null ? a[2] + (b[2] - a[2]) * hl.t : null;
          segs[hl.si].splice(hl.pi + 1, 0, pt(hl.ll.lat, hl.ll.lng, ele));
          version++;
          g = { kind: 'move', si: hl.si, pi: hl.pi + 1, insert: true };
        }
      }
    } else if ((tool === 'draw' && drawMode === 'drag') || (tool === 'fix' && fix.b != null && fix.mode === 'draw')) {
      g = { kind: tool === 'fix' ? 'fixsketch' : 'sketch', pts: [ll] };
      g.line = L.polyline([ll], { color: '#E6B84A', weight: 4, opacity: 0.95, interactive: false }).addTo(overlayLayer);
    } else if (tool === 'move' && segs.length) {
      const hp = hitPoint(ll, 9);
      const inSel = msel.size && ((hp && msel.has(hp.si + ':' + hp.pi)) || insideLasso(ll));
      if (inSel && !e.shiftKey) {
        g = { kind: 'groupmove', from: ll, orig: new Map(), lassoOrig: lassos.map((l) => l.slice()) };
        msel.forEach((k) => { const [si, pi] = k.split(':').map(Number); g.orig.set(k, [segs[si][pi][0], segs[si][pi][1]]); });
      } else {
        g = { kind: 'lasso', pts: [ll], add: e.shiftKey };
        g.line = L.polyline([ll], { color: '#E6B84A', weight: 2, dashArray: '5,5', interactive: false }).addTo(overlayLayer);
      }
    } else if (tool === 'erase' && segs.length) {
      g = { kind: 'erase', marked: new Set() };
      $('brush').style.display = 'block'; moveBrush(evPoint(e));   // touch has no hover, so show the circle here
      eraseAt(g, ll);
    }
    if (!g) return;
    g.start = evPoint(e); g.moved = false;
    gesture = g;
    e.stopPropagation();
    if (e.cancelable && e.type === 'touchstart') e.preventDefault();
    suppressClick = true;
    document.addEventListener('mousemove', onMove); document.addEventListener('mouseup', onUp);
    document.addEventListener('touchmove', onMove, { passive: false }); document.addEventListener('touchend', onUp);
  }
  function onMove(e) {
    const g = gesture; if (!g) return;
    if (e.cancelable) e.preventDefault();
    const cp = evPoint(e), ll = map.containerPointToLatLng(cp);
    if (!g.moved && cp.distanceTo(g.start) < 3) return;
    g.moved = true;
    if (g.kind === 'move') {
      const p = segs[g.si][g.pi]; p[0] = r7(ll.lat); p[1] = r7(ll.lng);
      renderLight(g.si, g.pi);
    } else if (g.kind === 'sketch' || g.kind === 'fixsketch') {
      const last = map.latLngToContainerPoint(g.pts[g.pts.length - 1]);
      if (cp.distanceTo(last) >= 6) { g.pts.push(ll); g.line.addLatLng(ll); }
    } else if (g.kind === 'erase') {
      moveBrush(cp); eraseAt(g, ll);
    } else if (g.kind === 'lasso') {
      const last = map.latLngToContainerPoint(g.pts[g.pts.length - 1]);
      if (cp.distanceTo(last) >= 4) { g.pts.push(ll); g.line.addLatLng(ll); }
    } else if (g.kind === 'groupmove') {
      g.dLat = ll.lat - g.from.lat; g.dLng = ll.lng - g.from.lng;
      g.orig.forEach((o, k) => { const [si, pi] = k.split(':').map(Number); segs[si][pi][0] = r7(o[0] + g.dLat); segs[si][pi][1] = r7(o[1] + g.dLng); });
      lassos = g.lassoOrig.map((poly) => poly.map((l) => L.latLng(l.lat + g.dLat, l.lng + g.dLng)));
      moveRenderSoon();
    }
  }
  function onUp(e) {
    document.removeEventListener('mousemove', onMove); document.removeEventListener('mouseup', onUp);
    document.removeEventListener('touchmove', onMove); document.removeEventListener('touchend', onUp);
    const g = gesture; gesture = null; if (!g) return;
    setTimeout(() => { suppressClick = false; }, 50);
    if (g.kind === 'move') {
      overlayLayer.clearLayers(); dragDot = null;
      if (g.moved) {
        const p = segs[g.si][g.pi]; p[2] = null;
        sel = { si: g.si, pi: g.pi };
        enqueue(async () => { await fillElevations([p]); commit(g.insert ? 'Added a point' : 'Moved a point'); });
      } else {
        if (g.insert) { segs[g.si].splice(g.pi, 1); version++; sel = null; }
        else sel = { si: g.si, pi: g.pi };
        render(); renderSel(); drawProfile();
      }
    } else if (g.kind === 'sketch') {
      overlayLayer.removeLayer(g.line);
      if (!g.moved) {   // a plain click in Drag to draw adds a point, like Click points
        const target = snapToParking(g.pts[0]) || g.pts[0];
        enqueue(() => drawClick(target));
      } else {
        const pts = g.pts.slice();
        const keep = L.polyline(pts, { color: '#E6B84A', weight: 4, opacity: 0.6, dashArray: '6,5', interactive: false }).addTo(overlayLayer);
        enqueue(() => finishSketch(pts).finally(() => overlayLayer.removeLayer(keep)));
      }
    } else if (g.kind === 'fixsketch') {
      overlayLayer.removeLayer(g.line);
      fixAddDrawn(g.moved ? g.pts : [g.pts[0]]);
    } else if (g.kind === 'erase') {
      if (e.type === 'touchend') $('brush').style.display = 'none';
      const marked = g.marked;
      enqueue(() => finishErase(marked));
    } else if (g.kind === 'lasso') {
      overlayLayer.removeLayer(g.line);
      if (!g.moved || g.pts.length < 3) { if (!g.add) moveClear(); renderMoveSel(); setHint(); return; }
      lassoSelect(g.pts, g.add);
    } else if (g.kind === 'groupmove') {
      if (!g.moved) return;
      version++;
      const moved = []; msel.forEach((k) => { const [si, pi] = k.split(':').map(Number); moved.push(segs[si][pi]); });
      if ($('moveEle').checked) moved.forEach((p) => { p[2] = null; });
      const n = moved.length;
      enqueue(async () => { if ($('moveEle').checked) await fillElevations(moved, n > 100 ? 'Getting elevations' : null); commit('Moved ' + n + ' point' + (n === 1 ? '' : 's') + ' together'); });
    }
  }
  wrap.addEventListener('mousedown', onDown, true);
  wrap.addEventListener('touchstart', onDown, { capture: true, passive: false });
  wrap.addEventListener('click', (e) => { if (suppressClick) { e.stopPropagation(); suppressClick = false; } }, true);

  // Hover feedback (cursor and eraser circle)
  let hoverRaf = 0;
  wrap.addEventListener('mousemove', (e) => {
    if (gesture) return;
    if (e.target.closest && e.target.closest('.info-card, .map-layers')) {
      $('brush').style.display = 'none';
      if (previewLine) { map.removeLayer(previewLine); previewLine = null; }
      return;
    }
    if (tool === 'erase') { $('brush').style.display = spaceDown ? 'none' : 'block'; moveBrush(evPoint(e)); }
    if (tool === 'draw') updatePreview(evLatLng(e));
    if (tool === 'move' && msel.size && !hoverRaf) {
      const ll = evLatLng(e), hp = hitPoint(ll, 9);
      wrap.classList.toggle('cur-move', (hp && msel.has(hp.si + ':' + hp.pi)) || insideLasso(ll));
    }
    if (tool !== 'select' || hoverRaf) return;
    hoverRaf = requestAnimationFrame(() => {
      hoverRaf = 0;
      if (!segs.length) return;
      const ll = evLatLng(e);
      wrap.classList.toggle('cur-move', !!hitPoint(ll, 9));
      wrap.classList.toggle('cur-pointer', !hitPoint(ll, 9) && !!hitLine(ll, 7));
    });
  });
  wrap.addEventListener('mouseleave', () => { $('brush').style.display = 'none'; if (previewLine) { map.removeLayer(previewLine); previewLine = null; } });

  document.addEventListener('keydown', (e) => {
    const inField = /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName) && e.target.type !== 'range' && e.target.type !== 'checkbox' && e.target.type !== 'radio';
    if ((e.metaKey || e.ctrlKey) && (e.key === 'z' || e.key === 'Z')) { if (inField) return; e.preventDefault(); e.shiftKey ? redo() : undo(); return; }
    if ((e.metaKey || e.ctrlKey) && (e.key === 'y')) { if (inField) return; e.preventDefault(); redo(); return; }
    if ((e.metaKey || e.ctrlKey) && e.key === 's') { e.preventDefault(); openSave(); return; }
    const modal = document.querySelector('.modal-back.show');
    if (modal) { if (e.key === 'Escape') { modal.id === 'leaveModal' ? closeLeave() : closeSave(); } return; }
    if (inField || e.metaKey || e.ctrlKey || e.altKey) return;
    if (e.target.closest && e.target.closest('.crop-grip')) return;   // arrow keys belong to the crop handle
    if (e.code === 'Space') {
      if (e.target.matches && e.target.matches('button:focus-visible, a:focus-visible, summary:focus-visible')) return;   // keyboard users press buttons with Space
      if (!spaceDown) { spaceDown = true; wrap.classList.add('space-pan'); $('brush').style.display = 'none'; }
      e.preventDefault(); return;
    }
    const k = e.key.toLowerCase();
    const keys = { v: 'select', m: 'move', d: 'draw', e: 'erase', c: 'crop', f: 'fix', t: 'tools' };
    if (keys[k]) { setTool(keys[k]); return; }
    if (k === 'p') { togglePoints(); return; }
    if (e.key === 'Enter' && tool === 'crop') { act('crop-apply'); return; }
    if ((e.key === 'Delete' || e.key === 'Backspace') && sel && tool === 'select') { e.preventDefault(); act('sel-delete'); return; }
    if ((e.key === 'Delete' || e.key === 'Backspace') && msel.size && tool === 'move') { e.preventDefault(); act('move-delete'); return; }
    if (e.key === 'Escape') {
      if (tool === 'fix') { clearTransient(); setHint(); setCursor(); return; }
      if (newPiece) { newPiece = false; setHint(); return; }
      if (tool === 'move' && msel.size) { moveClear(); setHint(); return; }
      sel = null; renderPoints(); renderSel();
    }
  });
  document.addEventListener('keyup', (e) => { if (e.code === 'Space') { spaceDown = false; wrap.classList.remove('space-pan'); } });

  // ── Select tool ───────────────────────────────────────────────────────────
  function renderSel() {
    const box = $('selBox');
    if (!sel || tool !== 'select' || !segs[sel.si] || !segs[sel.si][sel.pi]) { box.style.display = 'none'; return; }
    const p = segs[sel.si][sel.pi];
    const f = flat(); let k = 0, d = 0;
    for (let i = 0; i < f.length; i++) { if (i) d += dist(f[i - 1].p, f[i].p); if (f[i].si === sel.si && f[i].pi === sel.pi) { k = i; break; } }
    $('selInfo').innerHTML = 'Point ' + (k + 1) + ' of ' + f.length + (segs.length > 1 ? ' (piece ' + (sel.si + 1) + ')' : '') +
      '<br>' + p[0].toFixed(6) + ', ' + p[1].toFixed(6) + '<br>Elevation ' + fmtEle(p[2]) + ' · ' + fmtDist(d) + ' from start';
    box.style.display = '';
  }

  // ── Move tool: lasso a group of points, then drag them all together ──────────
  let msel = new Set();      // selected points as "piece:point" keys
  let lassos = [];           // the loops drawn (latlng lists), so a drag inside one moves the group
  const moveLayer = L.layerGroup().addTo(map);
  function pointInPoly(x, y, poly) {
    let inside = false;
    for (let i = 0, j = poly.length - 1; i < poly.length; j = i++) {
      const a = poly[i], b = poly[j];
      if ((a.y > y) !== (b.y > y) && x < (b.x - a.x) * (y - a.y) / (b.y - a.y) + a.x) inside = !inside;
    }
    return inside;
  }
  function insideLasso(ll) {
    if (!lassos.length) return false;
    const m = map.latLngToContainerPoint(ll);
    return lassos.some((poly) => pointInPoly(m.x, m.y, poly.map((l) => map.latLngToContainerPoint(l))));
  }
  function lassoSelect(lls, add) {
    const c = proj(), poly = lls.map((l) => map.project(l, c.z));
    if (!add) { msel = new Set(); lassos = []; }
    let n = 0;
    for (const q of c.pts) if (pointInPoly(q.x, q.y, poly)) { msel.add(q.si + ':' + q.pi); n++; }
    if (n) lassos.push(lls.slice());
    else if (!add) toast('No points inside that loop. Draw it around part of the track.');
    renderMoveSel(); setHint();
  }
  function moveClear() { msel = new Set(); lassos = []; if (typeof moveLayer !== 'undefined') moveLayer.clearLayers(); updateMoveInfo(); }
  function updateMoveInfo() {
    if (!$('moveInfo')) return;
    if (!msel.size) { $('moveInfo').textContent = 'Nothing selected yet.'; $('btnMoveDelete').disabled = true; return; }
    const pieces = new Set([...msel].map((k) => k.split(':')[0]));
    $('moveInfo').textContent = msel.size + ' point' + (msel.size === 1 ? '' : 's') + ' selected' + (pieces.size > 1 ? ' in ' + pieces.size + ' pieces' : '') + '.';
    $('btnMoveDelete').disabled = false;
  }
  function renderMoveSel() {
    moveLayer.clearLayers();
    updateMoveInfo();
    if (tool !== 'move' || !msel.size) return;
    lassos.forEach((poly) => L.polygon(poly, { color: '#E6B84A', weight: 1.5, dashArray: '5,5', fillColor: '#E6B84A', fillOpacity: 0.08, interactive: false }).addTo(moveLayer));
    let drawn = 0;
    for (const k of msel) {
      const [si, pi] = k.split(':').map(Number); const p = segs[si] && segs[si][pi]; if (!p) continue;
      if (++drawn > 4000) break;
      L.circleMarker([p[0], p[1]], { radius: 4.5, color: '#fff', weight: 1.5, fillColor: SEL_COLOR, fillOpacity: 1, interactive: false, renderer: renderer }).addTo(moveLayer);
    }
  }
  // While dragging: redraw only the moved pieces' lines and the selection, once per frame
  let moveRaf = 0;
  function moveRenderSoon() {
    if (moveRaf) return;
    moveRaf = requestAnimationFrame(() => {
      moveRaf = 0;
      const pieces = new Set([...msel].map((k) => +k.split(':')[0]));
      pieces.forEach((si) => { if (segLines[si]) segLines[si].setLatLngs(segs[si].map((p) => [p[0], p[1]])); });
      pointsLayer.clearLayers();
      renderMoveSel();
    });
  }

  // ── Draw tool ─────────────────────────────────────────────────────────────
  // Two ways to draw: "Click points" (each click adds a point, dragging pans the map) and
  // "Drag to draw" (press and drag to sketch; a plain click still adds a point). "Follow trails"
  // decides whether new lines are routed along trails or kept as straight lines / the raw sketch.
  let drawMode = 'click', drawEnd = 'end', newPiece = false, previewLine = null;
  const drawSnap = () => $('drawSnap').checked;
  const DRAW_HELP = {
    click: 'Click on the map to add each point. Dragging moves the map as usual.',
    drag: 'Press and drag to draw by hand, then let go. A single click still adds a point. Hold Space to move the map.',
  };
  function setDrawMode(m) {
    drawMode = m;
    document.querySelectorAll('#drawModeSeg button').forEach((b) => b.classList.toggle('on', b.dataset.mode === m));
    $('drawModeHelp').textContent = DRAW_HELP[m];
    if (previewLine) { map.removeLayer(previewLine); previewLine = null; }
    setCursor(); setHint();
  }
  document.querySelectorAll('#drawModeSeg button').forEach((b) => b.addEventListener('click', () => setDrawMode(b.dataset.mode)));
  $('drawSnap').addEventListener('change', setHint);
  document.querySelectorAll('#drawEndSeg button').forEach((b) => b.addEventListener('click', () => {
    drawEnd = b.dataset.end;
    document.querySelectorAll('#drawEndSeg button').forEach((x) => x.classList.toggle('on', x === b));
    renderAnchor(); setHint();
  }));
  function anchor() { return newPiece ? null : (drawEnd === 'end' ? lastPt() : firstPt()); }
  // Pulsing ring where the next drawn part joins the track
  const anchorLayer = L.layerGroup().addTo(map);
  function renderAnchor() {
    anchorLayer.clearLayers();
    const a = tool === 'draw' ? anchor() : null;
    if (!a) return;
    L.marker([a[0], a[1]], { interactive: false, keyboard: false, zIndexOffset: 1500,
      icon: L.divIcon({ className: '', html: '<div class="anchor-ring"></div>', iconSize: [22, 22], iconAnchor: [11, 11] }) }).addTo(anchorLayer);
  }
  function updatePreview(ll) {
    const a = anchor();
    if (!a || busyCount) { if (previewLine) { map.removeLayer(previewLine); previewLine = null; } return; }
    const pts = [[a[0], a[1]], [ll.lat, ll.lng]];
    if (!previewLine) previewLine = L.polyline(pts, { color: '#E6B84A', weight: 2, dashArray: '5,5', interactive: false }).addTo(map);
    else previewLine.setLatLngs(pts);
  }
  // Add new points (in order, starting after the anchor) to the chosen end, or as a new piece.
  function addPoints(pts, asNewPiece) {
    if (!pts.length) return;
    if (asNewPiece || !segs.length) { segs.push(pts); return; }
    if (drawEnd === 'end') segs[segs.length - 1].push(...pts);
    else segs[0].unshift(...pts.slice().reverse());
  }
  const pathLen = (pts) => { let d = 0; for (let i = 1; i < pts.length; i++) d += dist(pts[i - 1], pts[i]); return d; };
  map.on('click', (e) => {
    if (suppressClick) return;
    if (tool === 'draw' && drawMode === 'click') {
      const target = snapToParking(e.latlng) || e.latlng;
      enqueue(() => drawClick(target));
    } else if (tool === 'fix' && fix.b == null) {
      enqueue(() => fixClick(e.latlng));
    } else if (tool === 'crop' && cropFlat.length > 1) {   // click the track: the nearer handle jumps there
      const h = nearestFlatIndex(e.latlng);
      if (h.k < 0 || h.px > 20) { toast('Click on the track itself, or drag the handles on the bar above the profile'); return; }
      cropSet(Math.abs(h.k - cropA) <= Math.abs(h.k - cropB) ? 0 : 1, h.k, true);
    } else if (tool === 'select' && sel) {
      sel = null; renderPoints(); renderSel();
    }
  });
  async function drawClick(ll) {
    const b = pt(ll.lat, ll.lng, null);
    const a = anchor();
    if (!a) {
      await fillElevations([b]);
      addPoints([b], true); newPiece = false;
      commit(segs.length > 1 ? 'Started a separate piece' : 'Started the track');
      setHint(); return;
    }
    const r = await pathBetween(a, b, drawSnap());
    await fillElevations(r.pts);
    addPoints(r.pts, false);
    if (drawSnap() && !r.snapped) toast(r.offTrail ? 'Both points are off the trail, so a straight line was drawn.' : 'No trail connects there, so a straight line was drawn.');
    else if (r.snapped) {
      const straightD = dist(a, b), routeD = pathLen([a].concat(r.pts));
      if (straightD > 40 && routeD > Math.max(3 * straightD, straightD + 300)) {
        toast('That trail route is ' + (routeD / straightD).toFixed(1) + ' times longer than a straight line, so the trail may be missing from the map. If it looks wrong, press Cmd+Z and turn off Follow trails.', 8000);
      }
    }
    commit(r.snapped ? 'Drew along trails' : 'Drew a straight line');
    if (previewLine) { map.removeLayer(previewLine); previewLine = null; }
  }
  async function finishSketch(lls) {
    // Thin the sketch to points at least 8 m apart
    const raw = [];
    for (const ll of lls) { const p = pt(ll.lat, ll.lng, null); if (!raw.length || dist(raw[raw.length - 1], p) >= 8) raw.push(p); }
    if (raw.length < 2 && !anchor()) { toast('Drag a little further to draw a line'); return; }
    const a = anchor();
    let pts;
    let snapped = false;
    if (drawSnap()) {
      // Waypoints about every 200 m along the sketch, routed along trails
      const wps = a ? [a] : [raw[0]];
      let acc = 0;
      for (let i = 1; i < raw.length; i++) { acc += dist(raw[i - 1], raw[i]); if (acc >= 200) { wps.push(raw[i]); acc = 0; } }
      const end = raw[raw.length - 1];
      if (dist(wps[wps.length - 1], end) > 20) wps.push(end);
      if (wps.length >= 2) {
        busy(true, 'Snapping your drawing to trails');
        const r = await routeVia(wps);
        busy(false);
        if (r.ok && r.pts.length) {
          pts = r.pts; snapped = true;
          if (a && dist(pts[0], a) < 3) pts = pts.slice(1);
          if (!a) pts = [raw[0]].concat(dist(pts[0], raw[0]) < 3 ? pts.slice(1) : pts);
          const sketchD = pathLen((a ? [a] : []).concat(raw)), routeD = pathLen((a ? [a] : []).concat(pts));
          if (routeD > 2 * sketchD + 200) toast('Snapped to trails, the line is ' + (routeD / Math.max(sketchD, 1)).toFixed(1) + ' times longer than your drawing, so the trail may be missing from the map. If it looks wrong, press Cmd+Z and turn off Follow trails.', 8000);
        } else toast('Could not snap that drawing to trails, so it was kept as drawn.');
      }
    }
    if (!pts) pts = a ? straight(a, raw[0]).slice(0, -1).concat(raw) : raw;
    await fillElevations(pts, pts.length > 150 ? 'Getting elevations' : null);
    addPoints(pts, !a);
    newPiece = false;
    commit(snapped ? 'Drew by hand, along trails' : 'Drew by hand');
    setHint();
  }

  // ── Eraser ────────────────────────────────────────────────────────────────
  const brushPx = () => +$('brushSize').value;
  function moveBrush(cp) {
    const b = $('brush'), d = brushPx() * 2;
    b.style.width = d + 'px'; b.style.height = d + 'px'; b.style.left = cp.x + 'px'; b.style.top = cp.y + 'px';
  }
  $('brushSize').addEventListener('input', () => { $('brushOut').textContent = brushPx() * 2 + ' px'; });
  $('brushOut').textContent = brushPx() * 2 + ' px';
  function eraseAt(g, ll) {
    const c = proj(), m = map.project(ll, c.z), r2 = brushPx() ** 2;
    for (const q of c.pts) {
      if ((q.x - m.x) ** 2 + (q.y - m.y) ** 2 > r2) continue;
      const key = q.si + ':' + q.pi;
      if (g.marked.has(key)) continue;
      g.marked.add(key);
      const p = segs[q.si][q.pi];
      L.circleMarker([p[0], p[1]], { radius: 4, color: '#C03030', weight: 1, fillColor: '#C03030', fillOpacity: 0.9, interactive: false, renderer: renderer }).addTo(overlayLayer);
    }
  }
  async function finishErase(marked) {
    overlayLayer.clearLayers();
    if (!marked.size) return;
    const mode = document.querySelector('input[name=gapMode]:checked').value;
    const out = [];
    let joins = 0, failed = 0;
    for (let si = 0; si < segs.length; si++) {
      const runs = []; let cur = [];
      segs[si].forEach((p, pi) => {
        if (marked.has(si + ':' + pi)) { if (cur.length) { runs.push(cur); cur = []; } }
        else cur.push(p);
      });
      if (cur.length) runs.push(cur);
      if (!runs.length) continue;
      if (mode === 'gap') { runs.forEach((r) => out.push(r)); continue; }
      let merged = runs[0];
      for (let k = 1; k < runs.length; k++) {
        const a = merged[merged.length - 1], b = runs[k][0];
        let mid = [];
        if (mode === 'trail') {
          const r = await pathBetween(a, b, true);
          if (!r.snapped) failed++;
          mid = r.pts.slice(0, -1);
          if (r.pts.length && dist(r.pts[r.pts.length - 1], b) > 3) mid.push(r.pts[r.pts.length - 1]);
        } else mid = straight(a, b).slice(0, -1);
        joins++;
        merged = merged.concat(mid, runs[k]);
      }
      out.push(merged);
    }
    segs = out.filter((s) => s.length > 1 || out.length === 1);
    await fillElevations(flat().map((f) => f.p).filter((p) => p[2] == null));
    if (failed) toast(failed + ' gap' + (failed > 1 ? 's' : '') + ' had no trail between the ends, so a straight line was used.');
    commit('Erased ' + marked.size + ' point' + (marked.size === 1 ? '' : 's') + (joins ? ' and reconnected' : ''));
  }

  // ── Crop ──────────────────────────────────────────────────────────────────
  // Two trim handles, on the timeline bar above the elevation profile (like trimming a video) and on
  // the map. cropA / cropB are indexes into the flat point list; everything outside them is removed.
  let cropHandles = [];
  let cropFlat = [], cropCum = [], cropDragging = -1, cropA = 0, cropB = 0;
  function cropEnter() {
    overlayLayer.clearLayers();
    cropHandles.forEach((h) => map.removeLayer(h)); cropHandles = [];
    cropFlat = flat(); cropCum = [0];
    for (let i = 1; i < cropFlat.length; i++) cropCum.push(cropCum[i - 1] + dist(cropFlat[i - 1].p, cropFlat[i].p));
    const n = cropFlat.length;
    if (n < 2) { $('cropSummary').textContent = 'The track is too short to crop.'; drawProfile(); return; }
    cropA = 0; cropB = n - 1;
    const mk = (color) => L.marker([0, 0], { draggable: true, zIndexOffset: 2000,
      icon: L.divIcon({ className: '', html: '<div class="crop-handle" style="background:' + color + '"></div>', iconSize: [16, 16], iconAnchor: [8, 8] }) }).addTo(map);
    const hA = mk('#2D8653'), hB = mk('#C03030');
    hA.on('drag', (e) => { cropSet(0, nearestFlatIndex(e.latlng).k, false); });
    hB.on('drag', (e) => { cropSet(1, nearestFlatIndex(e.latlng).k, false); });
    hA.on('dragstart', () => { cropDragging = 0; }); hB.on('dragstart', () => { cropDragging = 1; });
    hA.on('dragend', () => { cropDragging = -1; cropUpdate(true); }); hB.on('dragend', () => { cropDragging = -1; cropUpdate(true); });
    cropHandles = [hA, hB];
    cropUpdate(true);
  }
  // Callout pointing at the handles, until one is moved for the first time
  let cropCoached = false;
  function cropCoach() {
    const on = tool === 'crop' && !cropCoached && cropFlat.length > 1;
    $('mapWrap').classList.toggle('coaching', on);
    $('profWrap').classList.toggle('coaching', on);
  }
  function cropSet(which, k, moveHandles) {
    if (cropFlat.length < 2 || k < 0) return;
    if (!cropCoached) { cropCoached = true; cropCoach(); }
    if (which === 0) cropA = Math.max(0, Math.min(k, cropB - 1));
    else cropB = Math.min(cropFlat.length - 1, Math.max(k, cropA + 1));
    cropUpdateSoon(moveHandles);
  }
  let cropRaf = 0, cropRafMove = false;
  function cropUpdateSoon(moveHandles) {
    cropRafMove = cropRafMove || moveHandles;
    if (cropRaf) return;
    cropRaf = requestAnimationFrame(() => { cropRaf = 0; const m = cropRafMove; cropRafMove = false; cropUpdate(m); });
  }
  function cropUpdate(moveHandles) {
    if (cropFlat.length < 2) return;
    const a = cropA, b = cropB;
    overlayLayer.clearLayers();
    const grey = (from, to) => {
      if (to <= from) return;
      let cur = [];
      for (let i = from; i <= to; i++) {
        if (i > from && cropFlat[i].si !== cropFlat[i - 1].si) { if (cur.length > 1) L.polyline(cur, { color: '#8C8A86', weight: 6, opacity: 0.85, interactive: false, renderer: renderer }).addTo(overlayLayer); cur = []; }
        cur.push([cropFlat[i].p[0], cropFlat[i].p[1]]);
      }
      if (cur.length > 1) L.polyline(cur, { color: '#8C8A86', weight: 6, opacity: 0.85, interactive: false, renderer: renderer }).addTo(overlayLayer);
    };
    grey(0, a); grey(b, cropFlat.length - 1);
    // Map handles sit on the track; the one being dragged follows the pointer until it is let go
    const pa = cropFlat[a].p, pb = cropFlat[b].p;
    if (cropHandles[0] && (moveHandles || cropDragging !== 0)) cropHandles[0].setLatLng([pa[0], pa[1]]);
    if (cropHandles[1] && (moveHandles || cropDragging !== 1)) cropHandles[1].setLatLng([pb[0], pb[1]]);
    const total = cropCum[cropCum.length - 1];
    $('cropAOut').textContent = a ? 'trims ' + fmtDist(cropCum[a]) + ' off the start' : 'not trimmed';
    $('cropBOut').textContent = b < cropFlat.length - 1 ? 'trims ' + fmtDist(total - cropCum[b]) + ' off the end' : 'not trimmed';
    $('cropSummary').textContent = 'Keeps ' + fmtDist(cropCum[b] - cropCum[a]) + ' of ' + fmtDist(total) + ', removes ' + (a + cropFlat.length - 1 - b) + ' points.';
    drawProfile();
  }
  function cropRange() { return tool === 'crop' && cropFlat.length > 1 ? [cropA, cropB] : null; }
  // Place the timeline handles over the profile (called by drawProfile)
  function placeCropUi(st) {
    if (!st || !cropRange()) return;
    const ui = $('cropUi');
    ui.style.left = st.pad.l + 'px'; ui.style.width = st.pw + 'px';
    const xa = st.xS(cropCum[cropA]) - st.pad.l, xb = st.xS(cropCum[cropB]) - st.pad.l;
    $('cropGripA').style.left = xa + 'px'; $('cropGripB').style.left = xb + 'px';
    $('cropKeep').style.left = xa + 'px'; $('cropKeep').style.width = Math.max(0, xb - xa) + 'px';
    const total = cropCum[cropCum.length - 1];
    $('cropLblA').textContent = cropA ? '-' + fmtDist(cropCum[cropA]) : '';
    $('cropLblB').textContent = cropB < cropFlat.length - 1 ? '-' + fmtDist(total - cropCum[cropB]) : '';
    $('cropGripA').querySelector('.tab').setAttribute('aria-valuetext', $('cropAOut').textContent);
    $('cropGripB').querySelector('.tab').setAttribute('aria-valuetext', $('cropBOut').textContent);
  }
  // Point index under an x position on the profile
  function cropIndexAtX(x) {
    const st = profState; if (!st) return -1;
    const d = Math.max(0, Math.min(1, (x - st.pad.l) / st.pw)) * st.maxD;
    let lo = 0, hi = cropCum.length - 1;
    while (hi - lo > 1) { const m = (lo + hi) >> 1; if (cropCum[m] < d) lo = m; else hi = m; }
    return d - cropCum[lo] <= cropCum[hi] - d ? lo : hi;
  }
  let cropPtr = -1;
  function cropPtrX(e) { return e.clientX - $('ge-prof').getBoundingClientRect().left; }
  $('cropUi').addEventListener('pointerdown', (e) => {
    if (!cropRange() || !profState) return;
    const x = cropPtrX(e), grip = e.target.closest('.crop-grip');
    if (grip) cropPtr = grip.id === 'cropGripA' ? 0 : 1;
    else {   // on the bar: the nearer handle jumps here
      const xa = profState.xS(cropCum[cropA]), xb = profState.xS(cropCum[cropB]);
      cropPtr = Math.abs(x - xa) < Math.abs(x - xb) ? 0 : Math.abs(x - xa) > Math.abs(x - xb) ? 1 : (x < xa ? 0 : 1);
    }
    e.preventDefault();
    try { e.target.setPointerCapture(e.pointerId); } catch (_) { /* older browsers */ }
    cropSet(cropPtr, cropIndexAtX(x), true);
  });
  $('cropUi').addEventListener('pointermove', (e) => {
    if (cropPtr < 0) return;
    cropSet(cropPtr, cropIndexAtX(cropPtrX(e)), true);
    // Show where the handle is on the map
    const k = cropPtr === 0 ? cropA : cropB, p = cropFlat[k] && cropFlat[k].p;
    if (p && !map.getBounds().contains([p[0], p[1]])) map.panTo([p[0], p[1]], { animate: false });
  });
  const cropPtrEnd = () => { cropPtr = -1; };
  $('cropUi').addEventListener('pointerup', cropPtrEnd);
  $('cropUi').addEventListener('pointercancel', cropPtrEnd);
  document.querySelectorAll('.crop-grip .tab').forEach((tab, which) => tab.addEventListener('keydown', (e) => {
    const step = e.shiftKey ? 10 : 1;
    if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
      e.preventDefault();
      cropSet(which, (which === 0 ? cropA : cropB) + (e.key === 'ArrowLeft' ? -step : step), true);
    } else if (e.key === 'Enter') { e.preventDefault(); act('crop-apply'); }
  }));
  function keepFlatRange(a, b) {
    const f = flat(); const keep = new Set();
    for (let i = a; i <= b; i++) keep.add(f[i].si + ':' + f[i].pi);
    segs = segs.map((s, si) => s.filter((p, pi) => keep.has(si + ':' + pi))).filter((s) => s.length);
  }

  // ── Fix a section ─────────────────────────────────────────────────────────
  // Click A and B on the track; the part between them (red) is replaced by one of: a route along
  // trails, a straight line, or a path the user draws (clicks and/or drags) from A to B (blue).
  let fix, fixSeq = 0;
  function fixReset() {
    fix = { a: null, b: null, id: ++fixSeq, mode: 'trail', route: null, routeErr: null, routing: false, drawPts: [], strokes: [], oldD: 0 };
    if (!$('fixChoose')) return;
    $('fixChoose').style.display = 'none'; $('fixCancelOnly').style.display = 'none';
    $('fixInfo').textContent = 'Step 1: click the start of the bad part.';
    document.querySelectorAll('#fixModeSeg button').forEach((b) => b.classList.toggle('on', b.dataset.mode === 'trail'));
  }
  fixReset();
  const FIX_HELP = {
    trail: 'Follows the trails on the map from one blue point to the other.',
    straight: 'A straight line between the two blue points. Best where no trail is mapped.',
    draw: 'Click on the map to add bends, or press and drag to sketch. The new part runs from the first blue point through your marks to the second. Hold Space to move the map.',
  };
  function flatIndexOf(si, pi) { let k = 0; for (let i = 0; i < si; i++) k += segs[i].length; return k + pi; }
  async function fixClick(ll) {
    if (!segs.length || fix.b != null) return;
    const h = nearestFlatIndex(ll);
    if (h.k < 0 || h.px > 20) { toast('Click on the track itself'); return; }
    const f = flat();
    if (fix.a == null) { fixSetA(h.k); return; }
    if (h.k === fix.a) return;
    fix.b = h.k;
    if (fix.a > fix.b) { const t = fix.a; fix.a = fix.b; fix.b = t; }
    let oldD = 0; for (let i = fix.a + 1; i <= fix.b; i++) oldD += dist(f[i - 1].p, f[i].p);
    fix.oldD = oldD;
    $('fixInfo').textContent = 'Step 3: choose what replaces the red part.';
    $('fixCancelOnly').style.display = 'none';
    $('fixChoose').style.display = '';
    setFixMode('trail');
    // Ask for the trail route straight away (it is the default choice)
    const id = fix.id;
    fix.routing = true; fixPreview();
    busy(true, 'Routing along trails');
    const r = await routeVia([f[fix.a].p, f[fix.b].p]);
    busy(false);
    if (fix.id !== id) return;   // cancelled meanwhile
    fix.routing = false;
    if (!r.ok || r.pts.length < 2) {
      fix.routeErr = r.error || 'no route';
      if (fix.mode === 'trail') setFixMode('straight');
    } else fix.route = r.pts;
    fixPreview();
  }
  function fixSetA(k) {
    const p = flat()[k].p;
    fix.a = k;
    L.circleMarker([p[0], p[1]], { radius: 7, color: '#fff', weight: 2, fillColor: SEL_COLOR, fillOpacity: 1, interactive: false }).addTo(overlayLayer);
    $('fixInfo').textContent = 'Step 2: click the end of the bad part.';
    $('fixCancelOnly').style.display = '';
    setHint(); updateButtons();
  }
  // Undo inside a fix that is not applied yet: last drawn stroke, then the second click, then the first
  function fixUndo() {
    if (tool !== 'fix' || fix.a == null || busyCount) return false;
    if (fix.mode === 'draw' && fix.strokes.length) { fix.drawPts.length = fix.strokes.pop(); fixPreview(); return true; }
    const a = fix.b != null ? fix.a : null;
    clearTransient();
    if (a != null) fixSetA(a);
    setCursor(); setHint(); updateButtons();
    return true;
  }
  function setFixMode(m) {
    fix.mode = m;
    document.querySelectorAll('#fixModeSeg button').forEach((b) => b.classList.toggle('on', b.dataset.mode === m));
    $('fixModeHelp').textContent = FIX_HELP[m];
    $('btnFixClear').style.display = m === 'draw' ? '' : 'none';
    setCursor(); setHint(); fixPreview();
  }
  document.querySelectorAll('#fixModeSeg button').forEach((b) => b.addEventListener('click', () => { if (fix.b != null) setFixMode(b.dataset.mode); }));
  function fixAddDrawn(lls) {
    fix.strokes.push(fix.drawPts.length);
    for (const ll of lls) {
      const p = pt(ll.lat, ll.lng, null);
      const last = fix.drawPts[fix.drawPts.length - 1];
      if (!last || dist(last, p) >= 6) fix.drawPts.push(p);
    }
    fixPreview();
  }
  // The new part as a list of points from A to B (both included), or null if there is none yet
  function fixNewLine() {
    const f = flat(), A = f[fix.a].p, B = f[fix.b].p;
    if (fix.mode === 'straight') return [A, B];
    if (fix.mode === 'draw') return [A].concat(fix.drawPts, [B]);
    if (!fix.route) return null;
    const r = fix.route.slice();
    if (dist(r[0], A) > 3) r.unshift(A);
    if (dist(r[r.length - 1], B) > 3) r.push(B);
    return r;
  }
  function fixPreview() {
    if (fix.a == null || fix.b == null) return;
    overlayLayer.clearLayers();
    const f = flat(), A = f[fix.a].p, B = f[fix.b].p;
    const oldLine = f.slice(fix.a, fix.b + 1).map((x) => [x.p[0], x.p[1]]);
    L.polyline(oldLine, { color: '#C03030', weight: 8, opacity: 0.55, interactive: false }).addTo(overlayLayer);
    const label = (ll, text, cls) => L.tooltip({ permanent: true, direction: 'center', className: 'fix-lbl ' + cls, interactive: false })
      .setLatLng(ll).setContent(text).addTo(overlayLayer);
    label(oldLine[Math.floor(oldLine.length / 2)], 'Removed', 'old');
    const nl = fixNewLine();
    let newText = '';
    if (nl) {
      const ll = nl.map((p) => [p[0], p[1]]);
      L.polyline(ll, { color: '#2B5CA0', weight: 5, opacity: 0.95, interactive: false, dashArray: fix.mode === 'draw' && !fix.drawPts.length ? '6,6' : null }).addTo(overlayLayer);
      if (fix.mode !== 'draw' || fix.drawPts.length) label(ll[Math.floor(ll.length / 2)], 'New', 'new');
      newText = fmtDist(pathLen(nl)) + (fix.mode === 'trail' ? ' along trails' : fix.mode === 'straight' ? ', straight line' : ', drawn by you');
      if (fix.mode === 'draw' && !fix.drawPts.length) newText = 'draw it on the map (now a straight line, ' + fmtDist(dist(A, B)) + ')';
    } else newText = fix.routing ? 'finding a route along trails...' : 'no trail route found';
    [A, B].forEach((p) => L.circleMarker([p[0], p[1]], { radius: 7, color: '#fff', weight: 2, fillColor: SEL_COLOR, fillOpacity: 1, interactive: false }).addTo(overlayLayer));
    $('fixOld').textContent = fmtDist(fix.oldD);
    $('fixNew').textContent = newText;
    // Warnings when the trail route looks wrong (trail missing from OpenStreetMap)
    const warn = [];
    if (fix.mode === 'trail' && fix.routeErr) warn.push('No trail route was found between these points (' + fix.routeErr + '). Use Straight line or Draw it myself.');
    if (fix.mode === 'trail' && fix.route) {
      const straightD = dist(A, B), routeD = pathLen(nl);
      if (straightD > 30 && routeD > Math.max(3 * straightD, straightD + 300)) warn.push('This trail route is ' + (routeD / straightD).toFixed(1) + ' times longer than a straight line between the points, so the real path is probably missing from the map. Straight line or Draw it myself is likely better here.');
      const gapA = dist(fix.route[0], A), gapB = dist(fix.route[fix.route.length - 1], B);
      if (Math.max(gapA, gapB) > 40) warn.push('There is no mapped trail right at ' + (gapA >= gapB ? 'the first' : 'the second') + ' blue point; the route joins one ' + fmtDist(Math.max(gapA, gapB)) + ' away, with a straight line to it.');
    }
    $('fixWarn').style.display = warn.length ? '' : 'none';
    $('fixWarn').innerHTML = warn.map(esc).join('<br>');
    $('btnFixApply').disabled = !nl;
  }
  async function fixApply() {
    if (fix.a == null || fix.b == null) return;
    const nl = fixNewLine(); if (!nl) return;
    const f = flat();
    const A = f[fix.a], B = f[fix.b];
    let mid;
    if (fix.mode === 'trail') mid = nl.slice(1, -1).map((p) => p.slice());
    else {   // straight pieces, densified so terrain heights follow the ground
      mid = [];
      for (let i = 1; i < nl.length; i++) mid = mid.concat(straight(nl[i - 1], nl[i]));
      mid.pop();   // drop B itself, it stays in the track
    }
    await fillElevations(mid);
    const label = fix.mode === 'trail' ? 'Re-routed a section along trails' : fix.mode === 'straight' ? 'Replaced a section with a straight line' : 'Redrew a section by hand';
    const merged = segs[A.si].slice(0, A.pi + 1).concat(mid, segs[B.si].slice(B.pi));
    segs = segs.slice(0, A.si).concat([merged], segs.slice(B.si + 1));
    clearTransient();
    commit(label);
    setCursor(); setHint();
  }

  // ── Track tools ───────────────────────────────────────────────────────────
  function simplifySeg(s, tol) {
    if (s.length < 3 || tol <= 0) return s.slice();
    const lat0 = s[0][0] * RAD, kx = Math.cos(lat0) * R_EARTH * RAD, ky = R_EARTH * RAD;
    const xy = s.map((p) => [p[1] * kx, p[0] * ky]);
    const keep = new Uint8Array(s.length); keep[0] = keep[s.length - 1] = 1;
    const stack = [[0, s.length - 1]];
    while (stack.length) {
      const [i, j] = stack.pop();
      const ax = xy[i][0], ay = xy[i][1], bx = xy[j][0], by = xy[j][1], vx = bx - ax, vy = by - ay, l2 = vx * vx + vy * vy;
      let md = -1, mk = -1;
      for (let k = i + 1; k < j; k++) {
        let t = l2 ? ((xy[k][0] - ax) * vx + (xy[k][1] - ay) * vy) / l2 : 0; t = Math.max(0, Math.min(1, t));
        const dx = ax + t * vx - xy[k][0], dy = ay + t * vy - xy[k][1], d = dx * dx + dy * dy;
        if (d > md) { md = d; mk = k; }
      }
      if (mk > 0 && md > tol * tol) { keep[mk] = 1; stack.push([i, mk], [mk, j]); }
    }
    return s.filter((_, k) => keep[k]);
  }
  function simplifyPreview() {
    const tol = +$('simpTol').value;
    $('simpOut').textContent = tol ? tol + ' m' : 'off';
    overlayLayer.clearLayers();
    if (!tol || !segs.length) { $('btnSimplify').disabled = true; $('simpInfo').textContent = 'Removes points that do not change the shape by more than this distance.'; return; }
    let n = 0; const before = totalPoints();
    segs.forEach((s) => { const r = simplifySeg(s, tol); n += r.length; L.polyline(r.map((p) => [p[0], p[1]]), { color: SEL_COLOR, weight: 2, interactive: false, renderer: renderer }).addTo(overlayLayer); });
    $('simpInfo').textContent = 'Keeps ' + n + ' of ' + before + ' points (blue line).';
    $('btnSimplify').disabled = n === before;
  }
  $('simpTol').addEventListener('input', simplifyPreview);

  $('addFile').addEventListener('change', (e) => {
    const file = e.target.files[0]; if (!file) return;
    const mode = document.querySelector('input[name=addMode]:checked').value;
    const rd = new FileReader();
    rd.onload = () => {
      const doc = new DOMParser().parseFromString(String(rd.result), 'text/xml');
      const read = (nodes) => Array.from(nodes).map((n) => {
        const ele = n.getElementsByTagName('ele')[0], time = n.getElementsByTagName('time')[0];
        return [r7(+n.getAttribute('lat')), r7(+n.getAttribute('lon')), ele ? r1(+ele.textContent) : null, time ? time.textContent.trim() : null];
      }).filter((p) => isFinite(p[0]) && isFinite(p[1]));
      let add = Array.from(doc.getElementsByTagName('trkseg')).map((s) => read(s.getElementsByTagName('trkpt'))).filter((s) => s.length);
      if (!add.length) { const r = read(doc.getElementsByTagName('rtept')); if (r.length) add = [r]; }
      if (!add.length) { toast('No track points found in that file'); return; }
      segs = mode === 'replace' ? add : segs.concat(add);
      commit((mode === 'replace' ? 'Replaced with ' : 'Added ') + file.name);
      fitTrack();
      e.target.value = '';
    };
    rd.readAsText(file);
  });

  async function act(name) {
    switch (name) {
      case 'sel-delete': if (!sel) return;
        segs[sel.si].splice(sel.pi, 1); sel = null; commit('Deleted a point'); renderSel(); return;
      case 'sel-split': {
        if (!sel) return; const s = segs[sel.si];
        if (sel.pi === 0 || sel.pi === s.length - 1) { toast('Pick a point in the middle of the track to split it'); return; }
        segs.splice(sel.si, 1, s.slice(0, sel.pi + 1), s.slice(sel.pi).map((p) => p.slice()));
        sel = null; commit('Split the track into two pieces'); renderSel(); return;
      }
      case 'sel-crop-before': if (!sel) return; keepFlatRange(flatIndexOf(sel.si, sel.pi), totalPoints() - 1); sel = null; commit('Removed everything before a point'); renderSel(); return;
      case 'sel-crop-after': if (!sel) return; keepFlatRange(0, flatIndexOf(sel.si, sel.pi)); sel = null; commit('Removed everything after a point'); renderSel(); return;
      case 'move-all': msel = new Set(); segs.forEach((s, si) => s.forEach((p, pi) => msel.add(si + ':' + pi))); lassos = []; renderMoveSel(); setHint(); return;
      case 'move-clear': moveClear(); setHint(); return;
      case 'move-delete': {
        if (!msel.size) { toast('Draw a loop around some points first'); return; }
        const n = msel.size, del = msel;
        segs = segs.map((s, si) => s.filter((p, pi) => !del.has(si + ':' + pi)));
        moveClear(); commit('Deleted ' + n + ' point' + (n === 1 ? '' : 's')); setHint(); return;
      }
      case 'new-piece': newPiece = true; setHint(); toast('Click on the map where the separate piece should start'); return;
      case 'crop-apply': { const r = cropRange(); if (!r || busyCount) return;
        if (r[0] === 0 && r[1] === totalPoints() - 1) { toast('Move a handle first'); return; }
        keepFlatRange(r[0], r[1]); commit('Cropped the track'); return; }
      case 'crop-reset': cropEnter(); return;
      case 'fix-apply': return enqueue(() => fixApply());
      case 'fix-clear-draw': fix.drawPts = []; fix.strokes = []; fixPreview(); return;
      case 'fix-cancel': clearTransient(); setCursor(); setHint(); return;
      case 'reverse': if (!segs.length) return;
        segs = segs.reverse().map((s) => s.reverse()); commit('Reversed direction'); return;
      case 'simplify': { const tol = +$('simpTol').value; if (!tol) return;
        const before = totalPoints(); segs = segs.map((s) => simplifySeg(s, tol));
        commit('Simplified (' + before + ' to ' + totalPoints() + ' points)'); $('simpTol').value = 0; simplifyPreview(); return; }
      case 'elevations': return enqueue(async () => {
        if (!segs.length) return;
        const copy = clone(segs); const pts = []; copy.forEach((s) => s.forEach((p) => { p[2] = null; pts.push(p); }));
        const ok = await fillElevations(pts, 'Getting terrain elevations');
        if (!ok) return;
        segs = copy; commit('Refreshed elevations from terrain data');
      });
      case 'to-summit': return enqueue(async () => {
        if (!segs.length) { toast('Draw a track first'); return; }
        const S = pt(CFG.summit.lat, CFG.summit.lon, CFG.summit.ele);
        const f = firstPt(), l = lastPt();
        const useEnd = dist(l, S) <= dist(f, S);
        const a = useEnd ? l : f;
        if (dist(a, S) < 15) { toast('The track already reaches the summit'); return; }
        const r = await pathBetween(a, S, true);
        await fillElevations(r.pts);
        const saved = drawEnd; drawEnd = useEnd ? 'end' : 'start'; addPoints(r.pts, false); drawEnd = saved;
        commit(r.snapped ? 'Extended to the summit along trails' : 'Extended to the summit (straight line)');
      });
      case 'join': return enqueue(async () => {
        if (segs.length < 2) { toast('The track is already one piece'); return; }
        let merged = segs[0]; let failed = 0;
        for (let i = 1; i < segs.length; i++) {
          const a = merged[merged.length - 1], b = segs[i][0];
          let mid = [];
          if (dist(a, b) > 3) { const r = await pathBetween(a, b, true); if (!r.snapped) failed++; mid = r.pts; if (mid.length && dist(mid[mid.length - 1], b) < 3) mid.pop(); }
          await fillElevations(mid);
          merged = merged.concat(mid, segs[i]);
        }
        segs = [merged];
        if (failed) toast('Some gaps had no trail between them, so straight lines were used.');
        commit('Joined the pieces');
      });
      case 'clear': if (!segs.length) return; segs = []; commit('Cleared the track'); setTool('draw'); return;
      case 'save-cancel': closeSave(); return;
      case 'save-confirm': return doSave(false);
      case 'save-exit': return doSave(true);
      case 'leave-stay': closeLeave(); return;
      case 'leave-discard': leave(); return;
      case 'leave-save': closeLeave(); openSave(); return;
    }
  }
  document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-act]'); if (!b) return;
    e.preventDefault(); act(b.dataset.act);
  });

  // ── Stats, profile, history ───────────────────────────────────────────────
  function trackStats(sg) {
    const f = []; sg.forEach((s) => s.forEach((p) => f.push(p)));
    let d = 0, gain = 0, loss = 0, hi = null, lo = null, ref = null;
    for (let i = 0; i < f.length; i++) {
      if (i) d += dist(f[i - 1], f[i]);
      const e = f[i][2]; if (e == null) continue;
      hi = hi == null ? e : Math.max(hi, e); lo = lo == null ? e : Math.min(lo, e);
      if (ref == null) ref = e; else if (e - ref >= 5) { gain += e - ref; ref = e; } else if (ref - e >= 5) { loss += ref - e; ref = e; }
    }
    return { d: d, gain: gain, loss: loss, hi: hi, lo: lo, n: f.length, pieces: sg.length };
  }
  function renderStats() {
    const s = trackStats(segs), o = hist.length ? trackStats(hist[0].segs) : null;
    const delta = (cur, base, fmt) => {
      if (!o || hIdx === 0 || !o.n) return '';
      const dv = cur - base; if (Math.abs(dv) < 0.5) return '';
      return '<div class="d ' + (dv > 0 ? 'up' : 'down') + '">' + (dv > 0 ? '+' : '-') + fmt(Math.abs(dv)) + ' vs opened</div>';
    };
    $('stats').innerHTML = [
      ['Distance', fmtDist(s.d), delta(s.d, o && o.d, fmtDist)],
      ['Points', s.n.toLocaleString(), delta(s.n, o && o.n, (x) => Math.round(x).toLocaleString())],
      ['Climb', fmtEle(s.gain), delta(s.gain, o && o.gain, fmtEle)],
      ['Descent', fmtEle(s.loss), delta(s.loss, o && o.loss, fmtEle)],
      ['Highest', fmtEle(s.hi), ''],
      ['Lowest', fmtEle(s.lo), ''],
    ].map((x) => '<div class="stat"><div class="k">' + x[0] + '</div><div class="v">' + x[1] + '</div>' + x[2] + '</div>').join('');
    $('statsMini').textContent = s.n ? fmtDist(s.d) + ' · ' + fmtEle(s.gain) + ' up' : 'No track yet';
    const w = $('gapWarn');
    if (segs.length > 1) {
      w.style.display = '';
      w.textContent = 'The track is in ' + segs.length + ' separate pieces. When saved, the gaps between them count as straight lines. Use Track tools, Join pieces, to connect them along trails.';
    } else w.style.display = 'none';
  }
  function renderHistory() {
    const ul = $('histList');
    ul.innerHTML = hist.map((h, i) => '<li data-i="' + i + '" class="' + (i === hIdx ? 'cur' : i > hIdx ? 'future' : '') + '"><span>' + esc(h.label) + '</span><span class="n">' + (i + 1) + '</span></li>').reverse().join('');
    ul.querySelectorAll('li').forEach((li) => li.addEventListener('click', () => jumpTo(+li.dataset.i)));
  }
  function updateButtons() {
    const b = busyCount > 0;
    $('btnUndo').disabled = b || (hIdx <= 0 && !(tool === 'fix' && fix.a != null));
    $('btnRedo').disabled = b || hIdx >= hist.length - 1;
    $('btnSave').disabled = b || !isDirty() || totalPoints() < 2;
    $('btnDownload').disabled = totalPoints() < 2;
    const ex = $('btnExit'), dirty = hist.length && isDirty();
    ex.textContent = dirty ? 'Cancel' : 'Exit editor';
    ex.title = dirty ? 'Leave without saving. The summit keeps its track exactly as it was.' : 'Go back to the summit page';
    const s = $('saveState');
    if (!hist.length) return;
    s.textContent = isDirty() ? 'Unsaved changes' : (savedEntry === hist[0] ? 'No changes yet' : 'All changes saved');
    s.classList.toggle('dirty', isDirty());
  }
  $('btnUndo').addEventListener('click', undo);
  $('btnRedo').addEventListener('click', redo);

  // Elevation profile: distance along the track (gaps included, as when saved)
  let profState = null, profDot = null;
  function drawProfile() {
    const cv = $('ge-prof'), rect = cv.getBoundingClientRect();
    const W = Math.floor(rect.width) || 600, H = Math.floor(rect.height) || 112, dpr = window.devicePixelRatio || 1;
    cv.width = W * dpr; cv.height = H * dpr;
    const ctx = cv.getContext('2d'); ctx.setTransform(dpr, 0, 0, dpr, 0, 0); ctx.clearRect(0, 0, W, H);
    const f = flat(); profState = null;
    const data = []; let d = 0;
    for (let i = 0; i < f.length; i++) { if (i) d += dist(f[i - 1].p, f[i].p); if (f[i].p[2] != null) data.push({ d: d, e: f[i].p[2], k: i }); }
    const eC = METRIC ? 1 : 3.28084, dC = METRIC ? 0.001 : 1 / 1609.344, eU = METRIC ? 'm' : 'ft', dU = METRIC ? 'km' : 'mi';
    const cr = cropRange();
    // In Crop the timeline bar sits above the plot
    const maxD = d || 1, pad = { t: cr ? 34 : 8, r: 14, b: 20, l: 52 }, pw = W - pad.l - pad.r, ph = H - pad.t - pad.b;
    const xS = (x) => pad.l + x / maxD * pw;
    profState = { data: data, f: f, xS: xS, pad: pad, pw: pw, maxD: maxD, eC: eC, dC: dC, eU: eU, dU: dU };
    if (cr) placeCropUi(profState);
    if (data.length < 2) {
      $('profNote').textContent = f.length ? 'No elevation data yet' : 'Elevation profile';
      if (f.length > 1) { ctx.fillStyle = '#8C8A86'; ctx.font = '11px DM Sans, sans-serif'; ctx.textAlign = 'center'; ctx.fillText('No elevations yet', pad.l + pw / 2, pad.t + ph / 2); }
      return;
    }
    let minE = Infinity, maxE = -Infinity; for (const p of data) { minE = Math.min(minE, p.e); maxE = Math.max(maxE, p.e); }
    const yS = (e) => pad.t + (1 - (e - minE) / ((maxE - minE) || 1)) * ph;
    const grad = ctx.createLinearGradient(0, pad.t, 0, pad.t + ph);
    grad.addColorStop(0, 'rgba(230,184,74,0.35)'); grad.addColorStop(1, 'rgba(230,184,74,0.03)');
    ctx.beginPath(); ctx.moveTo(xS(data[0].d), pad.t + ph);
    for (const p of data) ctx.lineTo(xS(p.d), yS(p.e));
    ctx.lineTo(xS(data[data.length - 1].d), pad.t + ph); ctx.closePath(); ctx.fillStyle = grad; ctx.fill();
    ctx.beginPath(); data.forEach((p, i) => (i ? ctx.lineTo(xS(p.d), yS(p.e)) : ctx.moveTo(xS(p.d), yS(p.e))));
    ctx.strokeStyle = '#E6B84A'; ctx.lineWidth = 1.5; ctx.stroke();
    if (cr) {   // trimmed parts greyed out
      const da = cropCum[cr[0]] || 0, db = cropCum[cr[1]] || maxD;
      ctx.fillStyle = 'rgba(20,19,17,0.72)';
      ctx.fillRect(pad.l, pad.t, xS(da) - pad.l, ph); ctx.fillRect(xS(db), pad.t, pad.l + pw - xS(db), ph);
    }
    ctx.fillStyle = '#A29F98'; ctx.font = '10px DM Mono, monospace'; ctx.textAlign = 'right';
    [minE, (minE + maxE) / 2, maxE].forEach((e) => ctx.fillText(Math.round(e * eC) + ' ' + eU, pad.l - 5, yS(e) + 3));
    ctx.textAlign = 'center';
    [0, maxD / 2, maxD].forEach((x) => ctx.fillText((x * dC).toFixed(2) + ' ' + dU, Math.min(Math.max(xS(x), pad.l + 20), W - 24), H - 5));
    if (sel && tool === 'select') {
      const k = flatIndexOf(sel.si, sel.pi), q = data.find((p) => p.k >= k);
      if (q) { ctx.strokeStyle = '#7FA8E0'; ctx.beginPath(); ctx.moveTo(xS(q.d), pad.t); ctx.lineTo(xS(q.d), pad.t + ph); ctx.stroke(); }
    }
    $('profNote').textContent = cr ? 'Drag the green and red handles on the bar above to trim the start or end' : 'Hover the profile to find a spot on the map';
  }
  $('ge-prof').addEventListener('mousemove', (e) => {
    const s = profState; if (!s || s.data.length < 2) return;
    const r = $('ge-prof').getBoundingClientRect(), x = e.clientX - r.left, d = (x - s.pad.l) / s.pw * s.maxD;
    if (d < 0 || d > s.maxD) return;
    let best = s.data[0]; for (const p of s.data) if (Math.abs(p.d - d) < Math.abs(best.d - d)) best = p;
    const p = s.f[best.k].p;
    $('profNote').textContent = Math.round(best.e * s.eC) + ' ' + s.eU + ' at ' + (best.d * s.dC).toFixed(2) + ' ' + s.dU + ' (point ' + (best.k + 1) + ')';
    if (!profDot) profDot = L.circleMarker([p[0], p[1]], { radius: 6, color: '#fff', weight: 2, fillColor: SEL_COLOR, fillOpacity: 1, interactive: false }).addTo(map);
    else profDot.setLatLng([p[0], p[1]]);
  });
  $('ge-prof').addEventListener('mouseleave', () => { if (profDot) { map.removeLayer(profDot); profDot = null; } if (profState) $('profNote').textContent = cropRange() ? 'Drag the green and red handles on the bar above to trim the start or end' : 'Hover the profile to find a spot on the map'; });
  // The map and profile follow their boxes (window resizes, the crop timeline, the side panel opening)
  if (window.ResizeObserver) {
    let roRaf = 0;
    new ResizeObserver(() => { cancelAnimationFrame(roRaf); roRaf = requestAnimationFrame(() => { map.invalidateSize({ pan: false }); drawProfile(); }); }).observe($('mapWrap'));
    new ResizeObserver(() => drawProfile()).observe($('profWrap'));
  } else window.addEventListener('resize', () => { drawProfile(); map.invalidateSize(); });
  $('btnPanel').addEventListener('click', () => setOptsOpen(!document.querySelector('.ge-body').classList.contains('panel-open')));
  $('btnOptsClose').addEventListener('click', () => setOptsOpen(false));

  // Track card (top right of the map): folds down to one line; remembered in this browser
  function setInfoMin(min) {
    $('infoCard').classList.toggle('min', min);
    $('infoHead').setAttribute('aria-expanded', min ? 'false' : 'true');
  }
  let infoMinPref = null;
  try { infoMinPref = localStorage.getItem('ge_info_min'); } catch (e) {}
  setInfoMin(infoMinPref === null ? narrowQ.matches : infoMinPref === '1');
  $('infoHead').addEventListener('click', () => {
    const min = !$('infoCard').classList.contains('min');
    setInfoMin(min);
    try { localStorage.setItem('ge_info_min', min ? '1' : '0'); } catch (e) {}
  });

  // ── Saved versions ────────────────────────────────────────────────────────
  let versions = [];
  function renderVersions() {
    const ul = $('verList');
    if (!versions.length) { ul.innerHTML = '<li class="meta">Nothing saved from the editor yet.</li>'; return; }
    ul.innerHTML = versions.map((v) => '<li><div>' + esc(v.label) + (v.current ? '<span class="cur-tag">Current</span>' : '') + '</div>' +
      '<div class="meta">' + [v.saved_at ? v.saved_at.slice(0, 16) : '', v.saved_by || '', v.km != null ? fmtDist(v.km * 1000) : '',
        v.points ? v.points + ' points' : ''].filter(Boolean).map(esc).join(' · ') + '</div>' +
      (!v.current && v.exists ? '<div class="btn-row" style="margin-top:0.35rem;" data-ver="' + v.i + '"><button class="btn btn-ghost btn-sm ver-restore">Restore this version</button></div>' : '') +
      (!v.exists ? '<div class="meta">File no longer on the server</div>' : '') + '</li>').join('');
    ul.querySelectorAll('.ver-restore').forEach((b) => b.addEventListener('click', () => {
      const row = b.parentNode, i = +row.dataset.ver;
      row.innerHTML = '<span class="meta" style="align-self:center;">Make this the summit\'s track again?</span><button class="btn btn-primary btn-sm ver-yes">Restore</button><button class="btn btn-ghost btn-sm ver-no">Cancel</button>';
      row.querySelector('.ver-no').addEventListener('click', renderVersions);
      row.querySelector('.ver-yes').addEventListener('click', () => {
        busy(true, 'Restoring');
        api('restore', { version: i }).then((d) => {
          busy(false);
          if (!d.ok) { toast(d.error || 'Could not restore'); renderVersions(); return; }
          leaving = true; location.reload();
        });
      });
    }));
  }

  // ── Save ──────────────────────────────────────────────────────────────────
  function lowEnd() {
    const f = firstPt(), l = lastPt(); if (!f) return null;
    if (f[2] != null && l[2] != null) return f[2] <= l[2] ? f : l;
    return f;
  }
  function openSave() {
    if ($('btnSave').disabled) return;
    const s = trackStats(segs);
    $('saveSummary').textContent = fmtDist(s.d) + ' · climb ' + fmtEle(s.gain) + ' · ' + s.n.toLocaleString() + ' points' + (segs.length > 1 ? ' · ' + segs.length + ' pieces' : '');
    const le = lowEnd();
    const far = !CFG.start || (le && dist(le, [CFG.start.lat, CFG.start.lon]) > 150);
    $('optStart').checked = !!far;
    $('optStartLabel').textContent = CFG.start ? 'Move the starting point to the low end of the track' + (le ? ' (' + fmtDist(dist(le, [CFG.start.lat, CFG.start.lon])) + ' from where it is now)' : '') : 'Set the starting point to the low end of the track';
    const warn = [];
    const f = flat();
    const timed = f.filter((x) => x.p[3]).length;
    if (timed && timed < f.length) warn.push('Some points have recorded times and some do not, so the times are left out of the saved file. Hike time is worked out from distance and climb either way.');
    if (segs.length > 1) warn.push('The gaps between the ' + segs.length + ' pieces will count as straight lines.');
    $('saveWarn').style.display = warn.length ? '' : 'none';
    $('saveWarn').innerHTML = warn.map(esc).join('<br>');
    $('saveModal').classList.add('show');
    $('btnSaveConfirm').focus();
  }
  function closeSave() { $('saveModal').classList.remove('show'); }
  $('btnSave').addEventListener('click', openSave);
  $('saveModal').addEventListener('click', (e) => { if (e.target === $('saveModal')) closeSave(); });
  async function doSave(exitAfter) {
    if (busyCount) return;
    const entry = hist[hIdx];
    $('btnSaveConfirm').disabled = true;
    busy(true, 'Saving');
    const d = await api('save', { segs: segs, use_for_planning: $('optPlanning').checked, set_start: $('optStart').checked, label: $('optLabel').value || (CFG.disc ? CFG.disc.label + ', edited' : CFG.fresh ? 'New track drawn in the GPX editor' : '') });
    busy(false);
    $('btnSaveConfirm').disabled = false;
    if (!d.ok) { toast(d.error || 'Could not save', 5000); return; }
    savedEntry = entry;
    if ($('optStart').checked) { const le = lowEnd(); if (le) { CFG.start = { lat: le[0], lon: le[1] }; drawStartMarker(); } }
    versions = d.versions || versions; renderVersions();
    closeSave(); $('optLabel').value = '';
    if (CFG.fresh) { CFG.fresh = false; CFG.disc = null; history.replaceState(null, '', location.pathname + '?id=' + CFG.summitId); }
    updateButtons();
    if (exitAfter) { leave(); return; }
    toast('Track saved. The summit page now uses it.');
  }

  // ── Leaving: Cancel / Exit editor / logo. Nothing is written until Save, so leaving without
  // saving keeps the summit's track exactly as it was. ──
  let leaveTarget = CFG.backUrl;
  function leave() { leaving = true; location.href = leaveTarget; }
  function requestLeave(target) {
    leaveTarget = target || CFG.backUrl;
    if (!hist.length || !isDirty()) { leave(); return; }
    const si = hist.indexOf(savedEntry), n = si >= 0 ? Math.abs(hIdx - si) : 0;
    $('leaveText').textContent = (n ? 'You have ' + n + ' unsaved change' + (n === 1 ? '' : 's') + '. ' : 'You have unsaved changes. ') +
      'If you leave now they are thrown away, and the summit keeps its track exactly as it was before.';
    $('leaveModal').classList.add('show');
    document.querySelector('#leaveModal [data-act=leave-stay]').focus();
  }
  function closeLeave() { $('leaveModal').classList.remove('show'); }
  $('btnExit').addEventListener('click', () => requestLeave(CFG.backUrl));
  $('topLogo').addEventListener('click', (e) => { e.preventDefault(); requestLeave('index.php'); });
  $('leaveModal').addEventListener('click', (e) => { if (e.target === $('leaveModal')) closeLeave(); });

  function download() {
    if (totalPoints() < 2) return;
    const x = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
    const name = (CFG.summit.ref ? CFG.summit.ref + ' ' : '') + CFG.summit.name;
    let out = '<?xml version="1.0" encoding="UTF-8"?>\n<gpx version="1.1" creator="SOTAplanner GPX editor" xmlns="http://www.topografix.com/GPX/1/1">\n  <trk><name>' + x(name) + '</name>\n';
    for (const s of segs) {
      out += '    <trkseg>\n';
      for (const p of s) out += '      <trkpt lat="' + p[0].toFixed(7) + '" lon="' + p[1].toFixed(7) + '">' + (p[2] != null ? '<ele>' + p[2].toFixed(1) + '</ele>' : '') + (p[3] ? '<time>' + x(p[3]) + '</time>' : '') + '</trkpt>\n';
      out += '    </trkseg>\n';
    }
    out += '  </trk>\n</gpx>\n';
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([out], { type: 'application/gpx+xml' }));
    a.download = CFG.download; document.body.appendChild(a); a.click();
    setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
  }
  $('btnDownload').addEventListener('click', download);

  let leaving = false;
  window.addEventListener('beforeunload', (e) => { if (!leaving && hist.length && isDirty()) { e.preventDefault(); e.returnValue = ''; } });

  function fitTrack() {
    const pts = flat().map((f) => [f.p[0], f.p[1]]);
    if (pts.length > 1) map.fitBounds(L.latLngBounds(pts).extend([CFG.summit.lat, CFG.summit.lon]), { padding: [40, 40] });
  }

  // ── Load ──────────────────────────────────────────────────────────────────
  setDrawMode('click');
  busy(true, 'Loading track');
  api('load').then((d) => {
    busy(false);
    if (!d.ok) { $('mapHint').textContent = d.error || 'Could not load the track'; toast(d.error || 'Could not load the track', 6000); return; }
    segs = CFG.fresh ? (CFG.disc ? clone(CFG.disc.segs) : []) : (d.segs || []);
    if (CFG.fresh) {
      const lbl = $('lyrOriginal').parentNode;
      if ((d.segs || []).length) { guideSegs = d.segs; lbl.lastChild.textContent = ' Track in use (guide)'; }
      else lbl.style.display = 'none';
    }
    versions = d.versions || [];
    hist.push({ label: CFG.disc ? 'Opened ' + CFG.disc.label : CFG.fresh ? 'Started a new track' : segs.length ? 'Opened ' + (d.global ? 'the community track' : 'the track') : 'Opened (no track yet)', segs: clone(segs), t: new Date() });
    hIdx = 0; savedEntry = CFG.disc ? null : hist[0];   // a discovered route is not on the dashboard yet, so it can be saved as it is
    changed(); renderVersions();
    if (segs.length) fitTrack(); else setTool('draw');
    if (guideSegs && !segs.length) map.fitBounds(L.latLngBounds(guideSegs.flat().map((p) => [p[0], p[1]])).extend([CFG.summit.lat, CFG.summit.lon]), { padding: [40, 40] });
    setHint();
  });
})();
