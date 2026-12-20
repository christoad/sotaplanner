/* Find routes page (find_routes.php). Config in window.FR_CFG. Runs trail discovery for the summit, lists every
 * route with Map check and Usual start, draws them on the map, and lets the user sort, filter and re-run the search
 * with other settings. Card pieces (Map check, Usual start) come from dr_ui.js (window.DRUI). */
(function () {
  var C = window.FR_CFG, esc = DRUI.esc;
  var TOP = ['#7B4FB0', '#2F6DB5', '#2E8A5A'];   // the 3 picks, same colors as the summit page panel
  var OTHER = '#37474F';   // dark slate: brown would vanish among the topo map's roads
  var el = function (id) { return document.getElementById(id); };
  var data = null, layers = {}, hover = null, active = null, confirmUse = null, timer = null, map = null, routeGroup = null;

  function dist(m) { return C.units === 'metric' ? (m / 1000).toFixed(m < 10000 ? 1 : 0) + ' km' : (m / 1609.344).toFixed(1) + ' mi'; }
  function climb(m) { return C.units === 'metric' ? Math.round(m).toLocaleString() + ' m' : Math.round(m * 3.28084).toLocaleString() + ' ft'; }
  function dur(min) { min = Math.round(min); if (min < 60) return min + ' min'; var h = Math.floor(min / 60), m = min % 60; return h + ' h' + (m ? ' ' + m + ' min' : ''); }
  function ago(iso) {
    var s = Math.max(0, (Date.now() - new Date(iso).getTime()) / 1000);
    return s < 90 ? 'just now' : s < 5400 ? Math.round(s / 60) + ' min ago' : s < 129600 ? Math.round(s / 3600) + ' h ago' : Math.round(s / 86400) + ' days ago';
  }
  function color(r) { var t = topIndex(r); return t >= 0 ? TOP[t] : OTHER; }
  function topIndex(r) { return data ? data.topNos.indexOf(r.no) : -1; }
  function status(html, err) { var s = el('fr-status'); s.innerHTML = html; s.classList.toggle('err', !!err); }

  /* ───────── map ───────── */
  map = L.map('fr-map', { zoomControl: true }).setView([C.lat, C.lon], 13);
  var base = {
    'Topo': L.tileLayer('https://{s}.tile.opentopomap.org/{z}/{x}/{y}.png', { attribution: '&copy; <a href="https://opentopomap.org">OpenTopoMap</a>, &copy; OpenStreetMap contributors', maxZoom: 17 }),
    'Street': L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '&copy; <a href="https://openstreetmap.org">OpenStreetMap</a> contributors', maxZoom: 19 }),
    'Satellite': L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { attribution: '&copy; Esri', maxZoom: 19 })
  };
  base.Topo.addTo(map);
  L.control.layers(base, null, { position: 'topright' }).addTo(map);
  L.circleMarker([C.lat, C.lon], { radius: 7, color: '#fff', weight: 2, fillColor: '#C0392B', fillOpacity: 1 }).addTo(map)
    .bindTooltip(esc(C.ref + ' ' + C.name));
  var searchCircle = null;

  function pin(col, text) {
    return L.divIcon({ className: '', html: '<div class="dr-pin" style="background:' + col + '">' + text + '</div>', iconSize: [22, 22], iconAnchor: [11, 11] });
  }
  function drawMap() {
    if (routeGroup) routeGroup.remove();
    routeGroup = L.layerGroup().addTo(map);
    layers = {};
    if (searchCircle) searchCircle.remove();
    searchCircle = L.circle([C.lat, C.lon], { radius: data.settings.max_km * 1000, color: '#6B6964', weight: 1, dashArray: '4 6', fill: false, interactive: false }).addTo(map);
    var bounds = L.latLngBounds([[C.lat, C.lon]]);
    // Others first so the 3 picks sit on top
    data.routes.slice().sort(function (a, b) { return (topIndex(a) >= 0) - (topIndex(b) >= 0); }).forEach(function (r) {
      var col = color(r), isTop = topIndex(r) >= 0, g = L.featureGroup(), it = { g: g, lines: [], marks: [] };
      var line = r.route.map(function (p) { return [p[0], p[1]]; });
      var add = function (pts, st) { var l = L.polyline(pts, st).addTo(g); it.lines.push({ l: l, w: st.weight, o: st.opacity }); return l; };
      add(line, { color: col, weight: isTop ? 4 : 3, opacity: isTop ? 0.9 : 0.7 }).bindTooltip('Route ' + r.rank + ': ' + esc(r.label), { sticky: true });
      if (r.offtrail && line.length) add([line[line.length - 1], [C.lat, C.lon]], { color: col, weight: 3, opacity: 0.8, dashArray: '4 6' });
      var mk = L.marker([r.lat, r.lon], { icon: pin(col, r.rank), zIndexOffset: isTop ? 600 : 300 }).addTo(g)
        .bindTooltip('Route ' + r.rank + ' starts here: ' + esc(r.label));
      it.marks.push(mk);
      if (r.closed) {
        it.closed = L.polyline(r.closed.route.map(function (p) { return [p[0], p[1]]; }), { color: col, weight: 3, opacity: 0.6, dashArray: '8 7' })
          .bindTooltip('Route ' + r.rank + ' if the dirt road is gated: start at the ' + esc(r.closed.label.toLowerCase()), { sticky: true });
      }
      g.on('mouseover', function () { hover = r.no; restyle(); });
      g.on('mouseout', function () { hover = null; restyle(); });
      g.on('click', function () { select(r.no, true); });
      g.addTo(routeGroup);
      layers[r.no] = it;
      bounds.extend(g.getBounds());
    });
    map.fitBounds(bounds, { padding: [30, 30], maxZoom: 15 });
  }
  function restyle() {
    var f = hover !== null ? hover : active;
    Object.keys(layers).forEach(function (k) {
      var it = layers[k], on = +k === f, dim = f !== null && !on;
      it.lines.forEach(function (x) { x.l.setStyle({ weight: on ? x.w + 3 : x.w, opacity: dim ? x.o * 0.2 : (on ? 1 : x.o) }); });
      it.marks.forEach(function (m) { m.setOpacity(dim ? 0.3 : 1); });
      if (it.closed) { if (on) it.closed.addTo(it.g); else it.closed.remove(); }   // gated-road walk only for the highlighted route
      if (on) it.g.eachLayer(function (l) { if (l.bringToFront) l.bringToFront(); });
    });
    document.querySelectorAll('#fr-list .dr-card').forEach(function (c) {
      var n = +c.dataset.no;
      c.classList.toggle('dr-active', n === active);
      c.classList.toggle('dr-hl', n === f);
      c.classList.toggle('dr-dim', f !== null && n !== f);
    });
  }
  function select(no, fromMap) {
    active = active === no ? null : no;
    restyle();
    if (active === null) return;
    if (fromMap) {
      var card = document.querySelector('#fr-list .dr-card[data-no="' + no + '"]');
      if (card) card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    } else {
      map.fitBounds(layers[no].g.getBounds().extend([C.lat, C.lon]), { padding: [30, 30], maxZoom: 15 });
      if (window.innerWidth <= 900) el('fr-map').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  }

  /* ───────── list ───────── */
  var CHECK_ORDER = { pass: 0, unknown: 1, fail: 2 };
  function visible() {
    var onlyPass = el('fr-f-check').checked, noDirt = el('fr-f-dirt').checked, sort = el('fr-sort').value;
    var list = data.routes.filter(function (r) {
      return (!onlyPass || r.check.summary === 'pass') && (!noDirt || r.kind !== 'dirt');
    });
    var by = {
      score: function (a, b) { return a.rank - b.rank; },
      time: function (a, b) { return a.rt_min - b.rt_min || a.rank - b.rank; },
      climb: function (a, b) { return a.gain_m - b.gain_m || a.rank - b.rank; },
      check: function (a, b) { return CHECK_ORDER[a.check.summary] - CHECK_ORDER[b.check.summary] || b.check.yes - a.check.yes || a.rank - b.rank; }
    };
    return list.sort(by[sort]);
  }
  function renderList() {
    var list = visible(), html = '';
    el('fr-count').textContent = list.length === data.routes.length ? data.routes.length + ' routes' : list.length + ' of ' + data.routes.length + ' routes';
    if (!data.routes.length) {
      el('fr-list').innerHTML = '<div class="fr-empty">No route from a road or parking spot reaches this summit within ' + data.settings.max_km + ' km. Try a longer search distance, or Roads only.</div>';
      return;
    }
    if (!list.length) { el('fr-list').innerHTML = '<div class="fr-empty">No route matches these filters.</div>'; return; }
    list.forEach(function (r) {
      var col = color(r), ti = topIndex(r), tags = [];
      if (ti >= 0) tags.push('<span class="fr-tag fr-tag-top">Top pick</span>');
      if (r.on_page) tags.push('<span class="fr-tag">On the summit page</span>');
      var lines = [];
      if (r.driveup) lines.push('<div class="dr-line dr-line-warn">A dirt road reaches the summit. Whether it is open to cars is unknown.</div>');
      if (r.sac >= 3) lines.push('<div class="dr-line dr-line-warn">Includes demanding or alpine trail (SAC ' + r.sac + ').</div>');
      if (r.closed) lines.push('<div class="dr-line">If the dirt road is gated: park at the ' + esc(r.closed.label.toLowerCase()) + ' and add about ' + dur(r.closed.extra_min) + ' each way.</div>');
      var why = DRUI.why(r.reasons, r.confidence, C.admin);
      var act;
      if (confirmUse === r.no) {
        act = '<div class="dr-confirm-row"><span>Use this route as the summit\'s track? The track in use now stays in the track list.</span>' +
          '<span class="dr-confirm-btns"><button type="button" class="btn btn-primary btn-sm" data-act="use-yes">Yes, use it</button><button type="button" class="btn btn-ghost btn-sm" data-act="use-no">Cancel</button></span></div>';
      } else {
        act = '<div class="fr-btns"><button type="button" class="btn btn-primary btn-sm" data-act="use">Use this route</button>' +
          (C.editor ? '<a class="dr-edit" href="' + esc(C.editor + '&disc=live-' + r.no) + '">Edit in the GPX editor</a>' : '') + '</div>';
      }
      html += '<div class="dr-card' + (active === r.no ? ' dr-active' : '') + '" data-no="' + r.no + '" style="--dr-color:' + col + '">' +
        '<div class="dr-card-top"><span class="dr-card-name" style="color:' + col + '">' + DRUI.dot(r.check) + 'Route ' + r.rank + '</span>' + DRUI.level(r.band) + '</div>' +
        (tags.length ? '<div class="fr-tags">' + tags.join('') + '</div>' : '') +
        '<div class="dr-start">' + esc(r.label) + '</div>' +
        '<div class="dr-stats"><span><b>' + dist(r.dist_m * 2) + '</b> round trip</span><span><b>' + climb(r.gain_m) + '</b> climb</span><span><b>' + dur(r.rt_min) + '</b> hike</span></div>' +
        DRUI.check(r.check) + lines.join('') + why + '<div class="dr-actions">' + act + '</div></div>';
    });
    el('fr-list').innerHTML = html;
    restyle();
  }
  el('fr-list').addEventListener('mouseover', function (e) {
    var c = e.target.closest('.dr-card'), n = c ? +c.dataset.no : null;
    if (n !== hover) { hover = n; restyle(); }
  });
  el('fr-list').addEventListener('mouseleave', function () { if (hover !== null) { hover = null; restyle(); } });
  el('fr-list').addEventListener('click', function (e) {
    var card = e.target.closest('.dr-card');
    if (!card || e.target.closest('summary, a')) return;
    var no = +card.dataset.no, btn = e.target.closest('[data-act]');
    if (!btn) { select(no, false); return; }
    var act = btn.dataset.act;
    if (act === 'use') { confirmUse = no; renderList(); }
    else if (act === 'use-no') { confirmUse = null; renderList(); }
    else if (act === 'use-yes') {
      btn.disabled = true; btn.textContent = 'Saving...';
      post({ action: 'use', id: C.summitId, route: no }).then(function (j) {
        if (!j.ok) { confirmUse = null; renderList(); status(esc(j.error), true); return; }
        location.href = j.redirect;
      });
    }
  });
  ['fr-sort', 'fr-f-check', 'fr-f-dirt'].forEach(function (id) { el(id).addEventListener('change', renderList); });

  /* ───────── search ───────── */
  function post(params) {
    return fetch('find_routes.php', { method: 'POST', body: new URLSearchParams(params), credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Unexpected answer from the server (HTTP ' + r.status + ')' }; }); })
      .catch(function () { return { ok: false, error: 'No answer from the server. Check the connection and try again.' }; });
  }
  function show(j) {
    data = j;
    data.topNos = j.routes.filter(function (r) { return r.top; }).sort(function (a, b) { return a.rank - b.rank; }).map(function (r) { return r.no; });
    active = null; hover = null; confirmUse = null;
    var s = j.settings || C.defaults;
    el('fr-dist').value = String(s.max_km); el('fr-src').value = s.source; el('fr-sp').value = String(s.spacing_km); el('fr-prof').value = s.profile;
    el('fr-listbar').hidden = !j.routes.length;
    var st = j.stats || {};
    status(j.precomputed
      ? 'Showing the ' + j.routes.length + ' route' + (j.routes.length === 1 ? '' : 's') + ' found ahead of time' + (j.searched_at ? ' (searched ' + ago(j.searched_at) + ')' : '') +
        '. The 3 on the summit page are in color. Change the search and click Run search to look again.'
      : 'Found ' + j.routes.length + ' route' + (j.routes.length === 1 ? '' : 's') + (st.seconds ? ' in ' + Math.round(st.seconds) + ' s' : '') +
        (j.searched_at ? ', searched ' + ago(j.searched_at) : '') + '. The 3 top picks are in color.');
    drawMap();
    renderList();
  }
  function run() {
    var f = el('fr-form'), btn = el('fr-run'), t0 = Date.now();
    btn.disabled = true;
    clearInterval(timer);
    var tick = function () { status('<span class="fr-spin" aria-hidden="true"></span>Searching around the summit. This takes about 15 seconds to a minute and a half: ' + Math.round((Date.now() - t0) / 1000) + ' s'); };
    tick(); timer = setInterval(tick, 1000);
    var p = { action: 'run', id: C.summitId };
    new FormData(f).forEach(function (v, k) { p[k] = v; });
    post(p).then(function (j) {
      clearInterval(timer); btn.disabled = false;
      if (!j.ok) { status(esc(j.error || 'The search failed.'), true); return; }
      show(j);
    });
  }
  el('fr-form').addEventListener('submit', function (e) { e.preventDefault(); run(); });

  // Start with the defaults; show the last search if it is under an hour old, or the routes found ahead of time, otherwise search now.
  el('fr-dist').value = String(C.defaults.max_km); el('fr-src').value = C.defaults.source;
  el('fr-sp').value = String(C.defaults.spacing_km); el('fr-prof').value = C.defaults.profile;
  fetch('find_routes.php?action=last&id=' + C.summitId, { credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (j) {
      if (j.ok && !j.none) show(j);
      else run();
    })
    .catch(run);
})();
