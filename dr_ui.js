/* Discovered routes panel on the summit page. Config in window.DR_CFG (discovered_routes_lib.php, dr_render_panel()).
 * Loads the summit's 3 shown routes from discovered_routes.php, draws them on the page's main map and lets the user
 * vote (Looks viable / Not viable) and pick one (Use this route). Globals: DRUI (card pieces shared with find_routes.js). */
window.DRUI = (function () {
  // Words, not numbers (Chris, 2026-12-20: percentages read as low and negative even for good routes).
  // The score says how likely people start here, not whether the route works: Low is "less common", never "bad".
  var LEVEL = { high: 'Usual start: likely', medium: 'Usual start: maybe', low: 'Less common start' };
  var SUMMIT = { high: 'One of these is probably the usual start', medium: 'One of these may be the usual start', low: 'Not sure any of these is the usual start' };
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  // "Usual start": how likely people start here (the confidence score, as a word).
  function level(band) {
    if (!band) return '';
    return '<span class="dr-level dr-level-' + band + '" title="How likely this is where people usually start, learned from recorded tracks">' + LEVEL[band] + '</span>';
  }
  function summitLevel(band) { return band ? '<span class="dr-summit-level dr-summit-level-' + band + '">' + SUMMIT[band] + '</span>' : ''; }
  // "Why this rating": the reasons behind the score; Admin Mode also sees the score itself, for tuning.
  function why(reasons, conf, showPct) {
    var items = (reasons || []).slice();
    if (showPct && conf != null) items.unshift('Score: ' + conf + '%');
    return items.length ? '<details class="dr-why"><summary>Why this rating</summary><ul>' + items.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul></details>' : '';
  }
  // Map check (dr_map_check() in discovered_routes_lib.php): parking, a road a car can reach, a path to the top.
  function check(chk) {
    if (!chk) return '';
    var head = chk.summary === 'pass' ? 'Map check: all ' + chk.of + ' OK'
      : chk.summary === 'fail' ? 'Map check: problem found'
      : 'Map check: ' + chk.yes + ' of ' + chk.of + ' OK, rest unknown';
    var items = Object.keys(chk.items).map(function (k) {
      var it = chk.items[k], cls = it.ok === true ? 'ok' : it.ok === false ? 'no' : 'unk';
      return '<li class="dr-ck-' + cls + '"><span class="dr-sr">' + (cls === 'ok' ? 'Yes: ' : cls === 'no' ? 'No: ' : 'Unknown: ') + '</span>' + esc(it.text) + '</li>';
    }).join('');
    return '<details class="dr-check dr-check-' + chk.summary + '"><summary>' + head + '</summary><ul>' + items + '</ul></details>';
  }
  // Status dot before the route name, colored by Map check: green all OK, amber something unknown, red a problem.
  var DOT = { pass: 'Map check: all OK', unknown: 'Map check: some unknown', fail: 'Map check: problem found' };
  function dot(chk) {
    if (!chk) return '';
    return '<span class="dr-dot dr-dot-' + chk.summary + '" role="img" aria-label="' + DOT[chk.summary] + '" title="' + DOT[chk.summary] + '"></span>';
  }
  return { esc: esc, level: level, summitLevel: summitLevel, why: why, check: check, dot: dot };
})();

(function () {
  var C = window.DR_CFG;
  if (!C || !document.getElementById('dr-panel')) return;
  var COLORS = ['#7B4FB0', '#2F6DB5', '#2E8A5A'];   // purple, blue, green: none close to the page's brown community track
  var data = null, map = null, layers = {}, active = null, confirmUse = null;
  var el = function (id) { return document.getElementById(id); };

  var esc = DRUI.esc;
  function dist(m) {
    return C.units === 'metric' ? (m / 1000).toFixed(m < 10000 ? 1 : 0) + ' km' : (m / 1609.344).toFixed(1) + ' mi';
  }
  function climb(m) {
    return C.units === 'metric' ? Math.round(m).toLocaleString() + ' m' : Math.round(m * 3.28084).toLocaleString() + ' ft';
  }
  function dur(min) {
    min = Math.round(min);
    if (min < 60) return min + ' min';
    var h = Math.floor(min / 60), m = min % 60;
    return h + ' h' + (m ? ' ' + m + ' min' : '');
  }
  function level(band) { return DRUI.level(band); }

  function post(params) {
    var body = new URLSearchParams(params);
    return fetch('discovered_routes.php', { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Unexpected answer from the server (HTTP ' + r.status + ')' }; }); });
  }

  /* ───────── map: drawn on the page's main map (window.summitMap) ───────── */
  // Hovering a card or a route line highlights that route (thick, full color) and fades the others,
  // like the Multi-Activate page. Clicking a card zooms to its route and keeps it highlighted.
  var hover = null, ownTrack = null;
  function pin(color, text) {
    return L.divIcon({ className: '', html: '<div class="dr-pin" style="background:' + color + '">' + text + '</div>', iconSize: [22, 22], iconAnchor: [11, 11] });
  }
  function whenMap(cb) {
    if (window.summitMap) return cb(window.summitMap);
    var tries = 0, t = setInterval(function () {
      if (window.summitMap || ++tries > 100) { clearInterval(t); if (window.summitMap) cb(window.summitMap); }
    }, 100);
  }
  // The summit's own route (brown line) loads separately and zooms the map to itself; refit once it is there.
  function ownLine() { try { return typeof gpxPolyline !== 'undefined' ? gpxPolyline : null; } catch (e) { return null; } }
  function addLine(g, item, pts, style) {
    var l = L.polyline(pts, style).addTo(g);
    item.lines.push({ l: l, w: style.weight, o: style.opacity });
    return l;
  }
  function addMarker(g, item, ll, opts) {
    var m = L.marker(ll, opts).addTo(g);
    item.marks.push(m);
    return m;
  }
  function drawMap(m) {
    map = m;
    var bounds = L.latLngBounds([[C.lat, C.lon]]);
    var pk = L.layerGroup();
    (data.parking || []).forEach(function (p) {
      var t = p.k === 'T';
      var tip = (t ? 'Trailhead' : 'Parking') + (p.name ? ': ' + p.name : '') + (p.access && p.access !== 'yes' ? ' (access: ' + p.access + ')' : '') + (p.fee === 'yes' ? ', fee' : '');
      L.marker([p.lat, p.lon], { icon: L.divIcon({ className: '', html: '<div class="dr-pk" style="background:' + (t ? '#2E8A5A' : '#2F6DB5') + '">' + (t ? 'T' : 'P') + '</div>', iconSize: [16, 16], iconAnchor: [8, 8] }), zIndexOffset: -500 })
        .bindTooltip(esc(tip)).addTo(pk);
    });
    pk.addTo(map);
    data.routes.forEach(function (r, i) {
      var col = COLORS[i % COLORS.length], g = L.featureGroup(), item = { group: g, lines: [], marks: [] };
      var line = r.route.map(function (p) { return [p[0], p[1]]; });
      item.main = addLine(g, item, line, { color: col, weight: 4, opacity: 0.9 });
      item.main.bindTooltip('Route ' + r.rank + ': ' + esc(r.label), { sticky: true });
      if (r.offtrail && line.length) {
        addLine(g, item, [line[line.length - 1], [C.lat, C.lon]], { color: col, weight: 3, opacity: 0.9, dashArray: '4 6' })
          .bindTooltip('Route ' + r.rank + ': no mapped path to the top, straight line off trail', { sticky: true });
      }
      addMarker(g, item, [r.lat, r.lon], { icon: pin(col, r.rank), zIndexOffset: 500 }).bindTooltip('Route ' + r.rank + ' starts here: ' + esc(r.label));
      if (r.closed) {
        var cl = r.closed.route.map(function (p) { return [p[0], p[1]]; });
        addLine(g, item, cl, { color: col, weight: 3, opacity: 0.55, dashArray: '8 7' })
          .bindTooltip('Route ' + r.rank + ' if the dirt road is gated', { sticky: true });
        addMarker(g, item, [r.closed.lat, r.closed.lon], { icon: L.divIcon({ className: '', html: '<div class="dr-sq" style="background:' + col + '"></div>', iconSize: [14, 14], iconAnchor: [7, 7] }) })
          .bindTooltip('Route ' + r.rank + ' if the dirt road is gated: ' + esc(r.closed.label));
      }
      g.on('mouseover', function () { hover = i; restyle(); });
      g.on('mouseout', function () { hover = null; restyle(); });
      g.on('click', function () { select(i); });
      g.addTo(map);
      layers[i] = item;
      bounds.extend(g.getBounds());
    });
    var fit = function () {
      var b = L.latLngBounds(bounds.getSouthWest(), bounds.getNorthEast()), own = ownLine();
      if (own) b.extend(own.getBounds());
      map.fitBounds(b, { padding: [30, 30], maxZoom: 15 });
    };
    fit();
    if (C.ownRoute && !ownLine()) {
      var n = 0, t = setInterval(function () {
        if (ownLine() || ++n > 60) { clearInterval(t); if (ownLine()) setTimeout(fit, 50); }
      }, 250);
    }
    var lg = '<span class="dr-legend-lead">On the map below:</span>';
    data.routes.forEach(function (r, i) { lg += '<span><i style="border-color:' + COLORS[i] + '"></i>Route ' + r.rank + '</span>'; });
    if (data.routes.some(function (r) { return r.closed; })) lg += '<span><i class="dash" style="border-color:var(--ink-3)"></i>If the dirt road is gated</span>';
    if (C.ownRoute) lg += '<span><i style="border-color:#9B6328"></i>Route already on this summit</span>';
    if ((data.parking || []).length) lg += '<span>P parking, T trailhead (OpenStreetMap)</span>';
    el('dr-legend').innerHTML = lg;
  }
  // Highlight the hovered route, else the clicked one, else show all routes normally.
  function restyle() {
    var f = hover !== null ? hover : active;
    if (map) Object.keys(layers).forEach(function (k) {
      var it = layers[k], on = +k === f, dim = (f !== null && !on) || (f === null && nv(+k));
      it.lines.forEach(function (x) {
        x.l.setStyle({ weight: on ? x.w + 3 : x.w, opacity: dim ? x.o * 0.22 : (on ? 1 : x.o) });
      });
      it.marks.forEach(function (mk) { mk.setOpacity(dim ? 0.35 : 1); });
      if (on) it.group.bringToFront();
    });
    var own = map && ownLine();
    if (own) own.setStyle({ opacity: f !== null ? 0.3 : 0.85 });
    document.querySelectorAll('.dr-card').forEach(function (c) {
      var i = +c.dataset.i;
      c.classList.toggle('dr-active', i === active);
      c.classList.toggle('dr-hl', i === f);
      c.classList.toggle('dr-dim', f !== null && i !== f);
    });
  }
  // Did this user mark route i Not viable? Its card turns grey and its line stays faint (Chris, 2026-12-20).
  function nv(i) { var v = data && data.votes, r = data && data.routes[i]; return !!(v && v.mine && r && v.mine[r.no] === 'not_viable'); }
  function select(i) {
    active = active === i ? null : i;
    restyle();
    if (active !== null && map) {
      map.fitBounds(layers[active].group.getBounds().extend([C.lat, C.lon]), { padding: [30, 30], maxZoom: 15 });
      var mapEl = document.getElementById('summit-map');
      if (mapEl) {
        var rc = mapEl.getBoundingClientRect();
        if (rc.top > window.innerHeight - 120 || rc.bottom < 80) mapEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
    }
  }

  /* ───────── cards ───────── */
  function renderNotice() {
    var v = data.votes || {}, n = el('dr-notice'), html = '';
    var used = v.used && C.usingDiscovered ? data.routes.filter(function (r) { return r.no === v.used.no; })[0] : null;
    // A found route in use is flagged in the GPX track box ("Route checked"), not here
    if (v.none) {
      html = '<div class="dr-notice dr-notice-info"><span>' + esc(v.none.by) + ' marked none of these routes as working for this dashboard, so it no longer shows Pick route.</span>' +
        '<button type="button" class="btn btn-ghost btn-sm" id="dr-none-undo">Undo</button></div>';
    } else if (C.ownRoute) {
      html = '<div class="dr-notice dr-notice-info">This summit already has a route of its own (the brown line on the map). Discovered routes are shown next to it because Discovery mode is on.</div>';
    }
    n.innerHTML = html;
    // "None of these work" (button in the row under the cards): only while this dashboard has no route in use and has not said so yet
    var none = el('dr-none');
    if (none) {
      none.hidden = !!(v.none || used || C.ownRoute);
      none.onclick = function () { setNone('none', none); };
    }
    var undo = el('dr-none-undo');
    if (undo) undo.onclick = function () { setNone('none_undo', undo); };
  }
  function setNone(action, btn) {
    btn.disabled = true;
    post({ action: action, ref: C.ref, summit_id: C.summitId }).then(function (j) {
      btn.disabled = false;
      if (!j.ok) { alertBox(j.error); return; }
      data.votes = j.votes; renderNotice();
    });
  }
    function alertBox(msg) {
    el('dr-notice').innerHTML = '<div class="dr-notice dr-notice-review">' + esc(msg || 'Something went wrong.') + '</div>';
  }
  function renderCards() {
    var v = data.votes || { counts: {}, mine: {} };
    var usedNo = v.used && C.usingDiscovered ? v.used.no : null;
    var html = '';
    data.routes.forEach(function (r, i) {
      var cnt = (v.counts && v.counts[r.no]) || {}, mine = v.mine && v.mine[r.no];
      var lines = [];
      if (r.driveup) lines.push('<div class="dr-line dr-line-warn">A dirt road reaches the summit. Whether it is open to cars is unknown.</div>');
      if (r.offtrail_m > 120) lines.push('<div class="dr-line dr-line-warn">No mapped path for the last ' + dist(r.offtrail_m) + ': off trail to the top.</div>');
      if (r.sac >= 3) lines.push('<div class="dr-line dr-line-warn">Includes demanding or alpine trail (SAC ' + r.sac + ').</div>');
      if (r.near_lot) lines.push('<div class="dr-line">' + (r.near_lot.k === 'T' ? 'Mapped trailhead' : 'Mapped parking') + (r.near_lot.name ? ' (' + esc(r.near_lot.name) + ')' : '') +
        ' ' + Math.round(r.near_lot.d) + ' m from this starting point, not on the route.</div>');
      if (r.closed) lines.push('<div class="dr-line">If the dirt road is gated: park at the ' + esc(r.closed.label.toLowerCase()) + ' and add about ' + dur(r.closed.extra_min) + ' each way.</div>');
      var why = data.god ? DRUI.why(r.reasons, r.confidence, true) : '';
      var useBtn;
      if (usedNo === r.no) useBtn = '<div class="dr-in-use">In use on this dashboard</div>';
      else if (confirmUse === i) useBtn = '<div class="dr-confirm-row"><span>' + (C.ownRoute || C.usingDiscovered ? 'Replace the current route?' : 'Fill in hike data from this route?') +
        '</span><span class="dr-confirm-btns"><button type="button" class="btn btn-primary btn-sm" data-act="use-yes">Yes, use it</button><button type="button" class="btn btn-ghost btn-sm" data-act="use-no">Cancel</button></span></div>';
      else useBtn = '<button type="button" class="btn btn-primary btn-sm dr-use" data-act="use">Use this route</button>';
      html += '<div class="dr-card' + (usedNo === r.no ? ' dr-used' : '') + (mine === 'not_viable' ? ' dr-nv' : '') + (active === i ? ' dr-active' : '') + '" data-i="' + i + '" style="--dr-color:' + COLORS[i] + '">' +
        '<div class="dr-card-top"><span class="dr-card-name" style="color:' + COLORS[i] + '">' + DRUI.dot(r.check) + 'Route ' + r.rank + '</span>' + level(r.band, r.confidence) + '</div>' +
        '<div class="dr-start">' + esc(r.label) + '</div>' +
        '<div class="dr-stats"><span><b>' + dist(r.dist_m * 2) + '</b> round trip</span><span><b>' + climb(r.gain_m) + '</b> climb</span><span><b>' + dur(r.rt_min) + '</b> hike</span></div>' +
        DRUI.check(r.check) + lines.join('') + why +
        '<div class="dr-actions">' +
          '<div class="dr-votes">' +
            '<button type="button" class="dr-vote dr-yes" data-act="viable" aria-pressed="' + (mine === 'viable') + '">Looks viable' + (cnt.viable ? ' <span class="dr-count">' + cnt.viable + '</span>' : '') + '</button>' +
            '<button type="button" class="dr-vote dr-no" data-act="not_viable" aria-pressed="' + (mine === 'not_viable') + '">Not viable' + (cnt.not_viable ? ' <span class="dr-count">' + cnt.not_viable + '</span>' : '') + '</button>' +
          '</div>' +
          useBtn +
          (C.editor ? '<a class="dr-edit" href="' + esc(C.editor + '&disc=' + data.run_id + '-' + r.no) + '">Edit in the GPX editor</a>' : '') +
        '</div></div>';
    });
    el('dr-cards').innerHTML = html;
    restyle();
    // All shown routes marked Not viable: point to the full list of routes found
    var allNv = data.routes.length > 0 && data.routes.every(function (r, i) { return nv(i); });
    var all = el('dr-all'), lead = el('dr-more-lead');
    if (all) {
      all.className = 'btn btn-sm ' + (allNv ? 'btn-primary' : 'btn-ghost');
      all.textContent = data.n_routes > data.routes.length ? 'See all ' + data.n_routes + ' routes found' : 'See all routes found';
      lead.textContent = allNv ? 'None of the top ' + data.routes.length + ' work?' : 'None of these fit?';
      all.parentNode.classList.toggle('dr-more-nv', allNv);
    }
  }
  el('dr-cards').addEventListener('mouseover', function (e) {
    var card = e.target.closest('.dr-card'), i = card ? +card.dataset.i : null;
    if (i !== hover) { hover = i; restyle(); }
  });
  el('dr-cards').addEventListener('mouseleave', function () { if (hover !== null) { hover = null; restyle(); } });
  el('dr-cards').addEventListener('click', function (e) {
    var card = e.target.closest('.dr-card');
    if (!card) return;
    var i = +card.dataset.i, r = data.routes[i], btn = e.target.closest('[data-act]');
    if (!btn) { select(i); return; }
    var act = btn.dataset.act;
    if (act === 'viable' || act === 'not_viable') {
      var verdict = btn.getAttribute('aria-pressed') === 'true' ? 'clear' : act;
      btn.disabled = true;
      post({ action: 'vote', ref: C.ref, run: data.run_id, route: r.no, verdict: verdict }).then(function (j) {
        if (!j.ok) { alertBox(j.error); btn.disabled = false; return; }
        data.votes = j.votes; renderCards();
      });
    } else if (act === 'use') { confirmUse = i; renderCards(); }
    else if (act === 'use-no') { confirmUse = null; renderCards(); }
    else if (act === 'use-yes') {
      btn.disabled = true; btn.textContent = 'Saving...';
      post({ action: 'use', ref: C.ref, summit_id: C.summitId, run: data.run_id, route: r.no }).then(function (j) {
        if (!j.ok) { confirmUse = null; renderCards(); alertBox(j.error); return; }
        location.reload();
      });
    }
  });

  /* ───────── load ───────── */
  fetch('discovered_routes.php?ref=' + encodeURIComponent(C.ref) + '&summit_id=' + C.summitId, { credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (j) {
      if (!j.ok) { el('dr-cards').innerHTML = '<div class="dr-empty">' + esc(j.error || 'Could not load the routes.') + '</div>'; return; }
      data = j;
      if (!j.routes || !j.routes.length) {
        el('dr-cards').innerHTML = '<div class="dr-empty">' + (j.status === 'none' ? 'Trail discovery searched this summit and found no route to a road or parking spot. It stays Needs Research.' : 'No discovered routes for this summit.') + '</div>';
        var more = el('dr-more-lead');
        if (more) more.parentNode.style.display = 'none';   // nothing to list or reject
        return;
      }
      if (j.band) el('dr-summit-conf').innerHTML = DRUI.summitLevel(j.band) + (j.god && j.confidence != null ? ' <span class="dr-pct">(' + j.confidence + '%)</span>' : '');
      renderNotice();
      renderCards();
      whenMap(drawMap);
    })
    .catch(function () { el('dr-cards').innerHTML = '<div class="dr-empty">Could not load the routes.</div>'; });
})();
