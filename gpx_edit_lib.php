<?php
/**
 * GPX editor: server side (beta, canSeeBeta() only).
 *
 * The editor page (gpx_editor.php + gpx_editor.js) edits a summit's track in the browser and
 * sends the finished points here to save. Rules:
 *   - A saved edit is always a NEW file in ge_store_dir(); nothing is ever overwritten in place.
 *     Global library files (from_global_library = 1, gpx_files/global/) are never touched.
 *   - Every version of a summit's track (the original before the first edit, then each save) is
 *     listed in a small JSON file in a private folder (ge_history_dir()), so any can be restored.
 *     No database change: the gpx_tracks row just points at whichever version is current.
 *   - Files are written to production's gpx_files folder even when saving from a staging site,
 *     because staging and production share one database: a path inside a staging folder would
 *     break when that staging copy is replaced.
 *
 * Points travel as compact arrays: [lat, lon, ele|null, time|null] (time is an ISO string).
 */

require_once __DIR__ . '/config.php';

const GE_MAX_POINTS = 30000;

/** Folder for edited tracks and their version lists (shared by production and staging). */
function ge_store_dir() {
    $prod = '/home/chrisr069/sotaplannerdotcom/gpx_files';
    $base = is_dir($prod) ? $prod . '/edited' : __DIR__ . '/gpx_files/edited';
    if (!is_dir($base)) @mkdir($base, 0755, true);
    return $base;
}

/** Version lists live outside every web root (they name callsigns and server paths). */
function ge_history_dir() {
    $dir = is_dir('/home/chrisr069') ? '/home/chrisr069/sota_gpx_edits' : __DIR__ . '/gpx_files/edited';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    return $dir;
}

function ge_history_path($summit_id, $group_id) {
    return ge_history_dir() . '/history_' . (int)$summit_id . '_g' . (int)$group_id . '.json';
}

function ge_history_load($summit_id, $group_id) {
    $p = ge_history_path($summit_id, $group_id);
    if (!is_readable($p)) return ['versions' => [], 'current' => null];
    $j = json_decode((string)@file_get_contents($p), true);
    if (!is_array($j) || !isset($j['versions'])) return ['versions' => [], 'current' => null];
    return $j;
}

function ge_history_save($summit_id, $group_id, array $h) {
    $p = ge_history_path($summit_id, $group_id);
    $tmp = $p . '.tmp' . getmypid();
    if (@file_put_contents($tmp, json_encode($h, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) return false;
    return @rename($tmp, $p);
}

/** Versions as shown in the editor and the summit page's track list (newest first). */
function ge_versions_for_page($summit_id, $group_id) {
    $h = ge_history_load($summit_id, $group_id);
    $out = [];
    foreach ($h['versions'] as $i => $v) {
        $out[] = [
            'i'        => $i,
            'label'    => $v['label'] ?? 'Version',
            'kind'     => $v['kind'] ?? ge_track_kind($v['filename'] ?? '', !empty($v['from_global'])),
            'saved_at' => $v['saved_at'] ?? '',
            'saved_by' => $v['saved_by'] ?? '',
            'points'   => $v['points'] ?? null,
            'km'       => $v['km'] ?? null,
            'current'  => ($h['current'] === $i),
            'exists'   => !empty($v['file_path']) && is_readable($v['file_path']),
        ];
    }
    return array_reverse($out);
}

/** What sort of track a file is, from its name: edited, sotamaps, contrib (library track shared by an
 *  activator outside SOTA Maps, named ..._contrib_...), community (SOTA Maps library) or upload. */
function ge_track_kind($filename, $from_global) {
    if (strpos($filename, '_contrib_') !== false) return 'contrib';
    if ($from_global) return 'community';
    if (strpos($filename, 'edit_') === 0) return 'edited';
    if (strpos($filename, '_sotamaps_') !== false) return 'sotamaps';
    return 'upload';
}

/**
 * Track history outside the editor (2026-11-29, after an edited track was lost to Remove Track):
 * every track a summit's dashboard has used stays listed and restorable. Call ge_history_note_current()
 * BEFORE replacing or removing a summit's track (upload, SOTA Maps swap, remove), then
 * ge_history_add() for the new one, or ge_history_set_current(null) after a removal.
 * Track files are never deleted any more; they are small, and deleting one lost a user's work.
 */
function ge_history_note_current($db, $summit_id, $group_id) {
    $h = ge_history_load($summit_id, $group_id);
    $cur = $db->prepare("SELECT filename, file_path, from_global_library, num_points, total_distance, uploaded_date, uploaded_by FROM gpx_tracks WHERE summit_id = ? AND planning_group_id = ?");
    $cur->execute([(int)$summit_id, (int)$group_id]);
    $c = $cur->fetch(PDO::FETCH_ASSOC);
    if (!$c) return $h;
    $state = ge_track_state_capture($db, $summit_id, $group_id);
    $idx = null;
    foreach ($h['versions'] as $i => $v) {
        if (($v['file_path'] ?? '') === $c['file_path']) { $idx = $i; break; }
    }
    if ($idx === null) {
        $kind = ge_track_kind($c['filename'], !empty($c['from_global_library']));
        $labels = ['community' => 'Community track from SOTA Maps', 'sotamaps' => 'Route from SOTA Maps', 'contrib' => 'Community track',
                   'edited' => 'Edited track', 'upload' => 'Uploaded track'];
        $h['versions'][] = [
            'label'      => $h['versions'] ? $labels[$kind] : ($kind === 'community' ? 'Original (community track from SOTA Maps)' : ($kind === 'contrib' ? 'Original (community track)' : 'Original track')),
            'kind'       => $kind,
            'file_path'  => $c['file_path'],
            'filename'   => $c['filename'],
            'from_global'=> !empty($c['from_global_library']),
            'saved_at'   => $c['uploaded_date'] ?: '',
            'saved_by'   => (string)($c['uploaded_by'] ?? ''),
            'points'     => (int)$c['num_points'],
            'km'         => round((float)$c['total_distance'], 2),
        ];
        $idx = count($h['versions']) - 1;
    }
    if ($state) $h['versions'][$idx]['state'] = $state;
    // A track in use since before tracks kept their own start: work out once whether the start was placed by hand
    if (!array_key_exists('user_start', $h['versions'][$idx])) {
        $h['versions'][$idx]['user_start'] = ge_track_infer_user_start($db, $summit_id, $h, $idx);
    }
    $h['current'] = $idx;
    ge_history_save($summit_id, $group_id, $h);
    return $h;
}

/**
 * Each track keeps its own planning settings (Chris, 2026-12-09/10):
 * - its difficulty (drive-up, easy ... very hard), and the "use this track for planning" box and, when it is off,
 *   the hand-entered distance, climb and hike times
 *   ('state', saved whenever the dashboard moves off the track: ge_history_note_current runs before every switch,
 *   upload, edit and removal);
 * - its own starting point: the start calculated from the track, unless the user placed the start by hand while
 *   that track was in use ('user_start' = [lat, lng], recorded by ge_track_user_start_set()).
 * ge_track_state_apply() puts both back when the track is picked again from the track box.
 */
function ge_track_state_capture($db, $summit_id, $group_id) {
    $q = $db->prepare("SELECT s.hike_distance_mi, s.hike_elevation_gain_ft, s.hike_time_up_min, s.hike_time_down_min, s.difficulty, g.use_for_hike_time
                       FROM summits s JOIN gpx_tracks g ON g.summit_id = s.id AND g.planning_group_id = ?
                       WHERE s.id = ?");
    $q->execute([(int)$group_id, (int)$summit_id]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    $num = fn($x) => ($x === null || $x === '') ? null : (float)$x;
    return [
        'use'       => !empty($r['use_for_hike_time']),
        'dist_mi'   => $num($r['hike_distance_mi']),
        'gain_ft'   => $num($r['hike_elevation_gain_ft']),
        'up_min'    => $num($r['hike_time_up_min']),
        'down_min'  => $num($r['hike_time_down_min']),
        'difficulty'=> ($r['difficulty'] === null || $r['difficulty'] === '') ? null : (string)$r['difficulty'],
        'saved_at'  => date('Y-m-d H:i:s'),
    ];
}

/** The starting point calculated from a track file, as [lat, lon], or null. */
function ge_track_own_start($path) {
    static $cache = [];
    if (!$path) return null;
    if (array_key_exists($path, $cache)) return $cache[$path];
    $a = is_readable($path) ? analyze_gpx_track($path, null) : null;
    return $cache[$path] = ($a && !empty($a['trailhead_lat']) && !empty($a['trailhead_lon']))
        ? [(float)$a['trailhead_lat'], (float)$a['trailhead_lon']] : null;
}

function ge_dist_m(array $a, array $b) {
    $r = 6371000; $la1 = deg2rad($a[0]); $la2 = deg2rad($b[0]);
    $x = sin(($la2 - $la1) / 2) ** 2 + cos($la1) * cos($la2) * sin(deg2rad($b[1] - $a[1]) / 2) ** 2;
    return 2 * $r * asin(min(1, sqrt($x)));
}

/**
 * For a track in use before tracks kept their own start: the summit's start counts as placed by hand only when it was
 * set by hand and is not the calculated start of this track or of any other track in the list (then it is left over).
 */
function ge_track_infer_user_start($db, $summit_id, array $h, $idx) {
    $q = $db->prepare("SELECT trailhead_lat, trailhead_lng, trailhead_manual FROM summits WHERE id = ?");
    $q->execute([(int)$summit_id]);
    $s = $q->fetch(PDO::FETCH_ASSOC);
    if (!$s || empty($s['trailhead_lat']) || empty($s['trailhead_lng']) || empty($s['trailhead_manual'])) return null;
    $p = [(float)$s['trailhead_lat'], (float)$s['trailhead_lng']];
    foreach ($h['versions'] as $v) {
        $o = ge_track_own_start($v['file_path'] ?? '');
        if ($o && ge_dist_m($p, $o) < 60) return null;
    }
    return $p;
}

/** The user placed (or cleared, with nulls) the starting point by hand: it now belongs to the track in use. */
function ge_track_user_start_set($db, $summit_id, $group_id, $lat, $lng) {
    $q = $db->prepare("SELECT COUNT(*) FROM gpx_tracks WHERE summit_id = ? AND planning_group_id = ?");
    $q->execute([(int)$summit_id, (int)$group_id]);
    if (!(int)$q->fetchColumn()) return;
    $h = ge_history_note_current($db, $summit_id, $group_id);
    if ($h['current'] === null || !isset($h['versions'][$h['current']])) return;
    $h['versions'][$h['current']]['user_start'] = ($lat === null || $lng === null || $lat === '' || $lng === '') ? null : [(float)$lat, (float)$lng];
    ge_history_save($summit_id, $group_id, $h);
}

/**
 * Right after a track became the one in use: its "use for planning" box (and, when off, its hand-entered numbers)
 * as it was when last in use, and its own starting point (placed by hand, else calculated from the track).
 */
function ge_track_state_apply($db, array $summit, $group_id) {
    $summit_id = (int)$summit['id'];
    $h = ge_history_load($summit_id, $group_id);
    $i = $h['current'];
    if ($i === null || !isset($h['versions'][$i])) return;
    $v = $h['versions'][$i];
    $sets = []; $params = [];
    $st = $v['state'] ?? null;
    if (is_array($st)) {
        $use = !empty($st['use']) ? 1 : 0;
        $db->prepare("UPDATE gpx_tracks SET use_for_hike_time = ?, use_for_elevation = ? WHERE summit_id = ? AND planning_group_id = ?")
           ->execute([$use, $use, $summit_id, (int)$group_id]);
        if (!$use) {   // hand-entered numbers belong to this track
            $sets[] = 'hike_distance_mi = ?';       $params[] = $st['dist_mi'] ?? null;
            $sets[] = 'hike_elevation_gain_ft = ?'; $params[] = $st['gain_ft'] ?? null;
            $sets[] = 'hike_time_up_min = ?';       $params[] = isset($st['up_min']) ? (int)$st['up_min'] : null;
            $sets[] = 'hike_time_down_min = ?';     $params[] = isset($st['down_min']) ? (int)$st['down_min'] : null;
        }
        // Difficulty belongs to the track too (Chris, 2026-12-10: one track can be a drive-up, another a very hard hike)
        if (array_key_exists('difficulty', $st)) { $sets[] = 'difficulty = ?'; $params[] = $st['difficulty']; }
    }
    $start = (!empty($v['user_start']) && is_array($v['user_start'])) ? $v['user_start'] : ge_track_own_start($v['file_path'] ?? '');
    if ($start) {
        $sets[] = 'trailhead_lat = ?'; $params[] = $start[0];
        $sets[] = 'trailhead_lng = ?'; $params[] = $start[1];
        $sets[] = 'trailhead_manual = 1';
    }
    if (!$sets) return;
    $params[] = $summit_id;
    $db->prepare("UPDATE summits SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
}

/** Add a track that just became the summit's current one (an upload or a SOTA Maps route). */
function ge_history_add($summit_id, $group_id, array $v) {
    $h = ge_history_load($summit_id, $group_id);
    foreach ($h['versions'] as $i => $old) {
        if (($old['file_path'] ?? '') === ($v['file_path'] ?? '')) { $h['current'] = $i; ge_history_save($summit_id, $group_id, $h); return; }
    }
    $v += ['saved_at' => date('Y-m-d H:i:s'), 'saved_by' => (string)getCurrentCallsign(), 'from_global' => false];
    $v['kind'] = $v['kind'] ?? ge_track_kind($v['filename'] ?? '', !empty($v['from_global']));
    $v += ['user_start' => null];
    $h['versions'][] = $v;
    $h['current'] = count($h['versions']) - 1;
    ge_history_save($summit_id, $group_id, $h);
}

function ge_history_set_current($summit_id, $group_id, $index) {
    $h = ge_history_load($summit_id, $group_id);
    if (!$h['versions']) return;
    $h['current'] = $index;
    ge_history_save($summit_id, $group_id, $h);
}

/**
 * Read a GPX file as segments of compact points. Track segments are kept as they are;
 * a file with only route points (<rtept>) becomes one segment.
 */
function ge_read_segments($path) {
    if (!is_readable($path)) return [];
    $xml = @simplexml_load_file($path);
    if (!$xml) return [];
    $ns = $xml->getNamespaces(true);
    $default = $ns[''] ?? null;
    if ($default) $xml->registerXPathNamespace('g', $default);
    $q = function ($expr, $ctx = null) use ($xml, $default) {
        $node = $ctx ?: $xml;
        if ($default) $node->registerXPathNamespace('g', $default);
        $r = $node->xpath($default ? $expr : str_replace('g:', '', $expr));
        return $r ?: [];
    };
    $pt = function ($p) {
        $ele = isset($p->ele) && trim((string)$p->ele) !== '' ? round((float)$p->ele, 1) : null;
        $time = isset($p->time) && trim((string)$p->time) !== '' ? trim((string)$p->time) : null;
        return [round((float)$p['lat'], 7), round((float)$p['lon'], 7), $ele, $time];
    };
    $segs = [];
    foreach ($q('//g:trkseg') as $seg) {
        $pts = [];
        foreach ($q('g:trkpt', $seg) as $p) $pts[] = $pt($p);
        if ($pts) $segs[] = $pts;
    }
    if (!$segs) {
        $pts = [];
        foreach ($q('//g:rtept') as $p) $pts[] = $pt($p);
        if ($pts) $segs[] = $pts;
    }
    return $segs;
}

/**
 * Check and clean the segments sent by the browser. Returns [segs, error|null].
 * Times are kept only when every point has one and they never go backwards; otherwise all are
 * dropped (mixed or reordered times make analyze_gpx_track skip distance between points).
 */
function ge_clean_segments($raw) {
    if (!is_array($raw)) return [null, 'No track sent'];
    $segs = []; $total = 0; $all_timed = true; $last_t = null; $mono = true;
    foreach ($raw as $s) {
        if (!is_array($s)) continue;
        $pts = [];
        foreach ($s as $p) {
            if (!is_array($p) || count($p) < 2) continue;
            $lat = (float)$p[0]; $lon = (float)$p[1];
            if (!is_finite($lat) || !is_finite($lon) || $lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
                return [null, 'A point has coordinates out of range'];
            }
            $ele = (isset($p[2]) && $p[2] !== null && is_numeric($p[2])) ? round((float)$p[2], 1) : null;
            if ($ele !== null && ($ele < -500 || $ele > 9000)) $ele = null;
            $time = null;
            if (isset($p[3]) && is_string($p[3]) && $p[3] !== '') {
                $ts = strtotime($p[3]);
                if ($ts !== false) {
                    $time = gmdate('Y-m-d\TH:i:s\Z', $ts);
                    if ($last_t !== null && $ts < $last_t) $mono = false;
                    $last_t = $ts;
                }
            }
            if ($time === null) $all_timed = false;
            $pts[] = [round($lat, 7), round($lon, 7), $ele, $time];
            if (++$total > GE_MAX_POINTS) return [null, 'The track has more than ' . GE_MAX_POINTS . ' points. Use Simplify first.'];
        }
        if ($pts) $segs[] = $pts;
    }
    if ($total < 2) return [null, 'The track needs at least 2 points'];
    if (!$all_timed || !$mono) {
        foreach ($segs as &$s) foreach ($s as &$p) $p[3] = null;
        unset($s, $p);
    }
    return [$segs, null];
}

/** GPX 1.1 text for the segments. Elevation is filled from the neighbours when a point has none. */
function ge_build_gpx(array $segs, $name) {
    $x = function ($s) { return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8'); };
    $out  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $out .= '<gpx version="1.1" creator="SOTAplanner GPX editor" xmlns="http://www.topografix.com/GPX/1/1">' . "\n";
    $out .= '  <metadata><name>' . $x($name) . '</name><time>' . gmdate('Y-m-d\TH:i:s\Z') . '</time></metadata>' . "\n";
    $out .= '  <trk>' . "\n" . '    <name>' . $x($name) . '</name>' . "\n";
    foreach ($segs as $s) {
        $s = ge_fill_missing_ele($s);
        $out .= "    <trkseg>\n";
        foreach ($s as $p) {
            $out .= '      <trkpt lat="' . sprintf('%.7f', $p[0]) . '" lon="' . sprintf('%.7f', $p[1]) . '">';
            if ($p[2] !== null) $out .= '<ele>' . sprintf('%.1f', $p[2]) . '</ele>';
            if ($p[3] !== null) $out .= '<time>' . $x($p[3]) . '</time>';
            $out .= "</trkpt>\n";
        }
        $out .= "    </trkseg>\n";
    }
    $out .= "  </trk>\n</gpx>\n";
    return $out;
}

/** Fill points without elevation by linear interpolation along the segment (ends copy the nearest). */
function ge_fill_missing_ele(array $s) {
    $n = count($s);
    $known = [];
    for ($i = 0; $i < $n; $i++) if ($s[$i][2] !== null) $known[] = $i;
    if (!$known || count($known) === $n) return $s;
    for ($i = 0; $i < $n; $i++) {
        if ($s[$i][2] !== null) continue;
        $prev = null; $next = null;
        foreach ($known as $k) { if ($k < $i) $prev = $k; elseif ($k > $i) { $next = $k; break; } }
        if ($prev === null) $s[$i][2] = $s[$next][2];
        elseif ($next === null) $s[$i][2] = $s[$prev][2];
        else $s[$i][2] = round($s[$prev][2] + ($s[$next][2] - $s[$prev][2]) * ($i - $prev) / ($next - $prev), 1);
    }
    return $s;
}

/**
 * Point the summit's gpx_tracks row at $path (insert the row when there is none) and refresh the
 * stats the summit page and dashboard read. Returns ['ok'=>bool, 'error'?, 'stats'?].
 */
function ge_apply_file($db, array $summit, $group_id, $path, $filename, $from_global, array $opt) {
    $st = analyze_gpx_track($path, null);
    if (!$st) return ['ok' => false, 'error' => 'The saved file could not be read back as a track'];
    $use = !empty($opt['use_for_planning']) ? 1 : 0;
    $cs = getCurrentCallsign();
    $summit_id = (int)$summit['id'];

    $row = $db->prepare("SELECT id FROM gpx_tracks WHERE summit_id = ? AND planning_group_id = ?");
    $row->execute([$summit_id, $group_id]);
    $gid = $row->fetchColumn();

    $vals = [
        $filename, $path,
        $st['total_time'], $st['hiking_time'], $st['activation_time'], $st['rest_break_time'],
        $st['total_distance'], $st['hiking_distance'], $st['max_elevation'], $st['min_elevation'],
        $st['elevation_gain'], $st['elevation_loss'], $st['avg_speed'], $st['hiking_speed'],
        $st['num_points'], $st['summit_lat'], $st['summit_lon'],
        $use, $use, $st['track_type'] ?? 'round-trip', $from_global ? 1 : 0, $cs,
    ];
    if ($gid) {
        $db->prepare("
            UPDATE gpx_tracks SET
                filename = ?, file_path = ?,
                total_time = ?, hiking_time = ?, activation_time = ?, rest_break_time = ?,
                total_distance = ?, hiking_distance = ?, max_elevation = ?, min_elevation = ?,
                elevation_gain = ?, elevation_loss = ?, avg_speed = ?, hiking_speed = ?,
                num_points = ?, summit_lat = ?, summit_lon = ?,
                using_api = 0, activation_zone_polygon = NULL, activation_zone_method = 'none',
                use_for_hike_time = ?, use_for_elevation = ?, track_type = ?, from_global_library = ?,
                uploaded_by = ?, uploaded_date = NOW()
            WHERE id = ?
        ")->execute(array_merge($vals, [$gid]));
    } else {
        $db->prepare("
            INSERT INTO gpx_tracks (
                filename, file_path,
                total_time, hiking_time, activation_time, rest_break_time,
                total_distance, hiking_distance, max_elevation, min_elevation,
                elevation_gain, elevation_loss, avg_speed, hiking_speed,
                num_points, summit_lat, summit_lon,
                use_for_hike_time, use_for_elevation, track_type, from_global_library,
                uploaded_by, summit_id, planning_group_id,
                using_api, activation_zone_polygon, activation_zone_method, uploaded_date
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NULL, 'none', NOW())
        ")->execute(array_merge($vals, [$summit_id, $group_id]));
    }

    // Summit fields the dashboard falls back on, same rules as the summit page
    // (a one-way track is doubled for the round trip; a descent's climb is its loss).
    $sets = ['gpx_opted_out = 0'];
    $params = [];
    if ($use) {
        $one_way = in_array($st['track_type'], ['ascent', 'descent'], true);
        $sets[] = 'hike_distance_mi = ?';
        $params[] = round($st['total_distance'] * ($one_way ? 2 : 1) * 0.621371, 2);
        if ($st['elevation_gain'] > 0 || $st['elevation_loss'] > 0) {
            $sets[] = 'hike_elevation_gain_ft = ?';
            $params[] = round((($st['track_type'] === 'descent') ? $st['elevation_loss'] : $st['elevation_gain']) * 3.28084);
        }
        $sets[] = "gpx_source = 'user_upload'";
        $sets[] = "data_source = 'gpx'";
    }
    if (!empty($opt['set_start']) && !empty($st['trailhead_lat'])) {
        $sets[] = 'trailhead_lat = ?'; $params[] = $st['trailhead_lat'];
        $sets[] = 'trailhead_lng = ?'; $params[] = $st['trailhead_lon'];
        $sets[] = 'trailhead_manual = 1';
    }
    $params[] = $summit_id;
    $db->prepare("UPDATE summits SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);

    return ['ok' => true, 'stats' => $st];
}

/**
 * Save edited segments as a new version and make it current.
 * $opt: use_for_planning (bool), set_start (bool), name (string), label (string)
 */
function ge_save($db, array $summit, $group_id, array $segs, array $opt) {
    $summit_id = (int)$summit['id'];
    $dir = ge_store_dir();
    if (!is_dir($dir) || !is_writable($dir)) return ['ok' => false, 'error' => 'The track folder is not writable on the server'];

    // Remember what the summit has now (first edit, or a track uploaded since), so it can always be restored
    $h = ge_history_note_current($db, $summit_id, $group_id);

    $ref = preg_replace('/[^A-Za-z0-9]+/', '-', (string)($summit['sota_ref'] ?? '')) ?: ('summit' . $summit_id);
    $filename = 'edit_' . $ref . '_s' . $summit_id . '_g' . (int)$group_id . '_' . date('Ymd-His') . '.gpx';
    $path = $dir . '/' . $filename;
    $name = trim((string)($opt['name'] ?? '')) ?: trim(($summit['name'] ?? '') . ' ' . ($summit['sota_ref'] ?? ''));
    if (@file_put_contents($path, ge_build_gpx($segs, $name)) === false) {
        return ['ok' => false, 'error' => 'Could not write the track file'];
    }

    $r = ge_apply_file($db, $summit, $group_id, $path, $filename, false, $opt);
    if (!$r['ok']) { @unlink($path); return $r; }

    $npts = 0; foreach ($segs as $s) $npts += count($s);
    $h['versions'][] = [
        'label'      => trim((string)($opt['label'] ?? '')) ?: 'Edited in the GPX editor',
        'kind'       => 'edited',
        'file_path'  => $path,
        'filename'   => $filename,
        'from_global'=> false,
        'saved_at'   => date('Y-m-d H:i:s'),
        'saved_by'   => getCurrentCallsign(),
        'points'     => $npts,
        'km'         => round((float)$r['stats']['total_distance'], 2),
        'user_start' => null,
    ];
    $h['current'] = count($h['versions']) - 1;
    ge_history_save($summit_id, $group_id, $h);

    summit_log_event($db, $summit_id, 'GPX track', '', sprintf('Edited in the GPX editor (%d points, %.2f km)', $npts, $r['stats']['total_distance']));
    return ['ok' => true, 'stats' => $r['stats'], 'versions' => ge_versions_for_page($summit_id, $group_id)];
}

/** Make an earlier version current again. */
function ge_restore($db, array $summit, $group_id, $index, array $opt) {
    $summit_id = (int)$summit['id'];
    $h = ge_history_load($summit_id, $group_id);
    $v = $h['versions'][$index] ?? null;
    if (!$v) return ['ok' => false, 'error' => 'That version does not exist'];
    if (empty($v['file_path']) || !is_readable($v['file_path'])) return ['ok' => false, 'error' => 'That version\'s file is no longer on the server'];
    $r = ge_apply_file($db, $summit, $group_id, $v['file_path'], $v['filename'], !empty($v['from_global']), $opt);
    if (!$r['ok']) return $r;
    $h['current'] = (int)$index;
    ge_history_save($summit_id, $group_id, $h);
    summit_log_event($db, $summit_id, 'GPX track', '', 'Restored in the GPX editor: ' . ($v['label'] ?? 'earlier version'));
    return ['ok' => true, 'versions' => ge_versions_for_page($summit_id, $group_id)];
}

/** Elevations (m) for up to 100 points from Open-Meteo's terrain data (Copernicus DEM, 90 m). */
function ge_elevations(array $lats, array $lons) {
    $n = min(count($lats), count($lons), 100);
    if ($n < 1) return ['ok' => true, 'ele' => []];
    $la = []; $lo = [];
    for ($i = 0; $i < $n; $i++) {
        $a = (float)$lats[$i]; $b = (float)$lons[$i];
        if ($a < -90 || $a > 90 || $b < -180 || $b > 180) return ['ok' => false, 'error' => 'Coordinates out of range'];
        $la[] = round($a, 5); $lo[] = round($b, 5);
    }
    $url = 'https://api.open-meteo.com/v1/elevation?latitude=' . implode(',', $la) . '&longitude=' . implode(',', $lo);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 12,
                            CURLOPT_USERAGENT => 'SOTAplanner GPX editor']);
    $body = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = $body ? json_decode($body, true) : null;
    if ($http !== 200 || !isset($j['elevation']) || !is_array($j['elevation'])) {
        return ['ok' => false, 'error' => 'Elevation service unavailable'];
    }
    return ['ok' => true, 'ele' => array_map(fn($e) => $e === null ? null : round((float)$e, 1), $j['elevation'])];
}

// ── One track box on the summit page (2026-11-29) ─────────────────────────────
// The summit page offers one dropdown: the dashboard's own saved tracks (edits and uploads, kept in the
// history JSON) plus every route SOTA Maps has for the summit. SOTA Maps routes are not "saved": they
// can be downloaded again any time, so they come live from SOTA's API (cached here for 12 hours) and
// their GPX files are shared by every dashboard in gpx_files/sotamaps/. Users can give any track a short
// name (e.g. "Gate open") so a seasonal route is easy to switch to.

/** SOTA Maps routes for a summit, as SOTA's API returns them (with points). Cached 12 hours. */
function ge_smp_routes($sota_ref, $max_age = 43200) {
    $sota_ref = strtoupper(trim((string)$sota_ref));
    if ($sota_ref === '' || strpos($sota_ref, '/') === false) return ['ok' => false, 'routes' => []];
    $dir = ge_history_dir() . '/smp';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $cache = $dir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $sota_ref) . '.json';
    if (is_readable($cache) && time() - filemtime($cache) < $max_age) {
        $j = json_decode((string)@file_get_contents($cache), true);
        if (is_array($j)) return ['ok' => true, 'routes' => $j];
    }
    [$assoc, $code] = explode('/', $sota_ref, 2);
    $ch = curl_init('https://api-db2.sota.org.uk/smp/gpx/summit/' . rawurlencode($assoc) . '/' . rawurlencode($code));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 15,
                            CURLOPT_USERAGENT => 'SOTAPlanner/1.0']);
    $raw = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = ($http === 200 && $raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        // Serve an old copy rather than nothing when SOTA's API is down
        $j = is_readable($cache) ? json_decode((string)@file_get_contents($cache), true) : null;
        return is_array($j) ? ['ok' => true, 'routes' => $j, 'stale' => true] : ['ok' => false, 'routes' => []];
    }
    $tmp = $cache . '.tmp' . getmypid();
    if (@file_put_contents($tmp, json_encode($data)) !== false) @rename($tmp, $cache);
    return ['ok' => true, 'routes' => $data];
}

/** A SOTA Maps route's points in order, as [lat, lon, ele] (SOTA stores some heights in km). */
function ge_smp_points(array $route) {
    $pts = $route['points'] ?? [];
    usort($pts, fn($a, $b) => (int)($a['pt_index'] ?? 0) - (int)($b['pt_index'] ?? 0));
    $out = [];
    foreach ($pts as $p) {
        $lat = (float)($p['latitude'] ?? 0); $lon = (float)($p['longitude'] ?? 0);
        if (!$lat && !$lon) continue;
        $e = isset($p['altitude']) ? (float)$p['altitude'] : null;
        if ($e !== null && $e > 0 && $e < 9) $e *= 1000;
        $out[] = [$lat, $lon, $e];
    }
    return $out;
}

/** SOTA Maps hdr_id a track file came from (global library and imported copies are named ..._sotamaps_<id>...). */
function ge_hdr_from_filename($filename) {
    return preg_match('/_sotamaps_(\d+)/', (string)$filename, $m) ? (int)$m[1] : 0;
}

/** Shared GPX file for one SOTA Maps route (written once, then reused by every dashboard). */
function ge_smp_route_file($sota_ref, array $route) {
    $base = dirname(ge_store_dir()) . '/sotamaps';
    if (!is_dir($base)) @mkdir($base, 0755, true);
    $hdr = (int)($route['hdr_id'] ?? 0);
    $filename = preg_replace('/[^A-Za-z0-9_-]/', '_', strtoupper($sota_ref)) . '_sotamaps_' . $hdr . '.gpx';
    $path = $base . '/' . $filename;
    if (!is_readable($path)) {
        $seg = array_map(fn($p) => [$p[0], $p[1], $p[2], null], ge_smp_points($route));
        if (count($seg) < 2) return null;
        $name = trim(($route['track_title'] ?? $sota_ref) . (!empty($route['callsign']) ? ' (SOTA Maps, ' . strtoupper($route['callsign']) . ')' : ''));
        if (@file_put_contents($path, ge_build_gpx([$seg], $name)) === false) return null;
    }
    return ['path' => $path, 'filename' => $filename];
}

/** Short names users give tracks ("Gate open"), keyed "v<index>" for saved tracks and "s<hdr_id>" for SOTA Maps routes. */
function ge_track_names($summit_id, $group_id) {
    $h = ge_history_load($summit_id, $group_id);
    return is_array($h['names'] ?? null) ? $h['names'] : [];
}
function ge_track_name_set($summit_id, $group_id, $key, $name) {
    if (!preg_match('/^[vs]\d+$/', $key)) return false;
    $h = ge_history_load($summit_id, $group_id);
    $names = is_array($h['names'] ?? null) ? $h['names'] : [];
    $name = trim(preg_replace('/\s+/', ' ', (string)$name));
    if ($name === '') unset($names[$key]); else $names[$key] = mb_substr($name, 0, 40);
    $h['names'] = $names;
    return ge_history_save($summit_id, $group_id, $h);
}

/** Make one SOTA Maps route the summit's track (planning numbers come from it). */
function ge_use_smp_route($db, array $summit, $group_id, $hdr) {
    $r = ge_smp_routes($summit['sota_ref'] ?? '');
    $route = null;
    foreach ($r['routes'] as $t) if ((int)($t['hdr_id'] ?? 0) === (int)$hdr) { $route = $t; break; }
    if (!$route) return ['ok' => false, 'error' => 'That SOTA Maps route is no longer available'];
    $f = ge_smp_route_file($summit['sota_ref'], $route);
    if (!$f) return ['ok' => false, 'error' => 'Could not save that route on the server'];
    ge_history_note_current($db, (int)$summit['id'], $group_id);
    $res = ge_apply_file($db, $summit, $group_id, $f['path'], $f['filename'], false,
                         ['use_for_planning' => true, 'set_start' => empty($summit['trailhead_lat'])]);
    if (!$res['ok']) return $res;
    $label = 'SOTA Maps route' . (!empty($route['track_title']) ? ': ' . mb_substr($route['track_title'], 0, 50) : '') . (!empty($route['callsign']) ? ' by ' . strtoupper($route['callsign']) : '');
    ge_history_add((int)$summit['id'], $group_id, ['label' => $label, 'kind' => 'sotamaps', 'file_path' => $f['path'], 'filename' => $f['filename'],
                   'points' => (int)$res['stats']['num_points'], 'km' => round((float)$res['stats']['total_distance'], 2)]);
    summit_log_event($db, (int)$summit['id'], 'GPX track', '', 'Switched to ' . $label);
    return ['ok' => true];
}

/**
 * Edits shared with everyone (Chris, 2026-11-29: "edited GPX tracks should be available to all users on the site").
 * Every dashboard that has the same SOTA summit offers one edit: the edited track it uses now, else its newest edit.
 * Nothing changes on another dashboard until its user picks the edit (Add panel on the summit page).
 * Key "e<summit_id>-<index>" points at that dashboard's history entry.
 */
function ge_shared_edits($db, $sota_ref, $exclude_summit_id = 0) {
    if (!$sota_ref) return [];
    $st = $db->prepare("SELECT id, planning_group_id FROM summits WHERE sota_ref = ?");
    $st->execute([$sota_ref]);
    $out = []; $seen = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
        if ((int)$s['id'] === (int)$exclude_summit_id) continue;
        $h = ge_history_load((int)$s['id'], (int)$s['planning_group_id']);
        $pick = null;
        foreach ($h['versions'] as $i => $v) {
            $kind = $v['kind'] ?? ge_track_kind($v['filename'] ?? '', !empty($v['from_global']));
            if ($kind !== 'edited' || empty($v['file_path']) || !is_readable($v['file_path'])) continue;
            if (!empty($v['shared_from'])) continue;           // a copy of someone else's edit: list the original only
            if ($h['current'] === $i) { $pick = $i; break; }
            $pick = $i;                                         // newest edit so far
        }
        if ($pick === null) continue;
        $v = $h['versions'][$pick];
        if (isset($seen[$v['file_path']])) continue;
        $seen[$v['file_path']] = true;
        $names = is_array($h['names'] ?? null) ? $h['names'] : [];
        $out[] = ['key' => 'e' . (int)$s['id'] . '-' . $pick, 'file_path' => $v['file_path'], 'filename' => $v['filename'] ?? basename($v['file_path']),
                  'label' => $v['label'] ?? 'Edited track', 'name' => $names['v' . $pick] ?? '', 'by' => (string)($v['saved_by'] ?? ''),
                  'at' => (string)($v['saved_at'] ?? ''), 'km' => $v['km'] ?? null, 'points' => $v['points'] ?? null];
    }
    usort($out, fn($a, $b) => strcmp($b['at'], $a['at']));
    return $out;
}

/** One shared edit by key, only when it belongs to the same SOTA summit. */
function ge_shared_edit_get($db, $sota_ref, $key) {
    if (!$sota_ref || !preg_match('/^e(\d+)-(\d+)$/', (string)$key, $m)) return null;
    $st = $db->prepare("SELECT id, planning_group_id, sota_ref FROM summits WHERE id = ?");
    $st->execute([(int)$m[1]]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    if (!$s || strcasecmp((string)$s['sota_ref'], (string)$sota_ref) !== 0) return null;
    $v = ge_history_load((int)$s['id'], (int)$s['planning_group_id'])['versions'][(int)$m[2]] ?? null;
    if (!$v || ($v['kind'] ?? ge_track_kind($v['filename'] ?? '', !empty($v['from_global']))) !== 'edited' || empty($v['file_path']) || !is_readable($v['file_path'])) return null;
    return $v;
}

/** Use someone else's edit on this dashboard (their file is shared, never copied or changed). */
function ge_use_shared_edit($db, array $summit, $group_id, $key) {
    $v = ge_shared_edit_get($db, $summit['sota_ref'] ?? '', $key);
    if (!$v) return ['ok' => false, 'error' => 'That edited track is no longer available'];
    ge_history_note_current($db, (int)$summit['id'], $group_id);
    $res = ge_apply_file($db, $summit, $group_id, $v['file_path'], $v['filename'] ?? basename($v['file_path']), false,
                         ['use_for_planning' => true, 'set_start' => empty($summit['trailhead_lat'])]);
    if (!$res['ok']) return $res;
    $by = (string)($v['saved_by'] ?? '');
    ge_history_add((int)$summit['id'], $group_id, ['label' => mb_substr((string)($v['label'] ?? 'Edited track'), 0, 120), 'kind' => 'edited',
                   'file_path' => $v['file_path'], 'filename' => $v['filename'] ?? basename($v['file_path']),
                   'saved_by' => $by, 'saved_at' => (string)($v['saved_at'] ?? date('Y-m-d H:i:s')), 'shared_from' => (string)$key,
                   'points' => (int)$res['stats']['num_points'], 'km' => round((float)$res['stats']['total_distance'], 2)]);
    summit_log_event($db, (int)$summit['id'], 'GPX track', '', 'Switched to a track edited by ' . ($by ?: 'another user'));
    return ['ok' => true];
}

/** Every track file named in any summit's history (so cleanup tools never treat them as orphans). */
function ge_history_all_filenames() {
    $out = [];
    foreach (glob(ge_history_dir() . '/history_*.json') ?: [] as $p) {
        $j = json_decode((string)@file_get_contents($p), true);
        foreach (($j['versions'] ?? []) as $v) if (!empty($v['filename'])) $out[$v['filename']] = true;
    }
    return $out;
}
