<?php
require_once 'config.php';
session_start();
requireLogin();

$callsign      = $_SESSION['sota_callsign'] ?? '';
$real_callsign = $_SESSION['_admin_mode_real_callsign'] ?? '';

// Only KI6CR may access (even while impersonating)
if ($callsign !== 'KI6CR' && $real_callsign !== 'KI6CR') {
    header('Location: index.php');
    exit;
}

$db      = getDbConnection();
$message = '';
$error   = '';

// ── POST HANDLERS ────────────────────────────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Exit impersonation
    if (isset($_POST['exit_impersonate'])) {
        $_SESSION['sota_callsign'] = 'KI6CR';
        unset($_SESSION['_admin_mode_real_callsign']);
        header('Location: admin_mode.php');
        exit;
    }

    // Impersonate a callsign
    if (isset($_POST['impersonate'])) {
        $target = strtoupper(trim($_POST['target_callsign'] ?? ''));
        if ($target && $target !== 'KI6CR' && preg_match('/^[A-Z0-9]{3,10}$/', $target)) {
            $_SESSION['_admin_mode_real_callsign'] = 'KI6CR';
            $_SESSION['sota_callsign']           = $target;
            $stmt = $db->prepare("
                SELECT pg.id FROM planning_groups pg
                LEFT JOIN planning_group_members pgm ON pg.id = pgm.planning_group_id
                WHERE pg.owner_callsign = ? OR pgm.callsign = ?
                ORDER BY pg.id ASC LIMIT 1
            ");
            $stmt->execute([$target, $target]);
            $gid = $stmt->fetchColumn();
            if ($gid) $_SESSION['current_planning_group_id'] = $gid;
            else       unset($_SESSION['current_planning_group_id']);
            header('Location: index.php');
            exit;
        } else {
            $error = "Invalid callsign.";
        }
    }

    // Demo onboarding mode (podcast/demo): KI6CR sees the new-user wizard on every login
    if (isset($_POST['demo_onboarding_on'])) {
        $db->prepare("INSERT INTO app_settings (setting_key, setting_value) VALUES ('demo_onboarding_mode', '1') ON DUPLICATE KEY UPDATE setting_value = '1'")->execute();
        $message = 'Demo mode is ON. Sign out, then log in from the login screen to start the new-user wizard.';
    }
    if (isset($_POST['demo_onboarding_off'])) {
        $db->prepare("DELETE FROM app_settings WHERE setting_key = 'demo_onboarding_mode'")->execute();
        unset($_SESSION['demo_onboarding_active'], $_SESSION['onboarding_crew_done']);
        // Back to the oldest dashboard KI6CR owns
        $stmt = $db->prepare("SELECT id FROM planning_groups WHERE owner_callsign = 'KI6CR' ORDER BY id ASC LIMIT 1");
        $stmt->execute();
        $gid = $stmt->fetchColumn();
        if ($gid) $_SESSION['current_planning_group_id'] = $gid;
        header('Location: index.php');
        exit;
    }

    // Post sitewide banner
    if (isset($_POST['post_banner'])) {
        $text = trim($_POST['banner_text'] ?? '');
        $type = in_array($_POST['banner_type'] ?? '', ['info', 'success', 'error']) ? $_POST['banner_type'] : 'info';
        if ($text) {
            $db->prepare("INSERT INTO app_settings (setting_key, setting_value) VALUES ('sitewide_banner', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
               ->execute([json_encode(['text' => $text, 'type' => $type])]);
            $message = "Banner posted.";
        } else {
            $error = "Banner text cannot be empty.";
        }
    }

    // Clear banner
    if (isset($_POST['clear_banner'])) {
        $db->prepare("DELETE FROM app_settings WHERE setting_key = 'sitewide_banner'")->execute();
        $message = "Banner cleared.";
    }

    // Beta testers: add, or update the email and note of someone already on the list
    if (isset($_POST['beta_save'])) {
        $bcs   = strtoupper(trim($_POST['beta_callsign'] ?? ''));
        $email = trim($_POST['beta_email'] ?? '');
        $note  = trim($_POST['beta_note'] ?? '');
        if (!preg_match('/^[A-Z0-9]{3,10}$/', $bcs)) {
            $error = "Enter a valid callsign (3 to 10 letters and numbers).";
        } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = "That email address doesn't look right.";
        } else {
            try {
                $existed = $db->prepare("SELECT 1 FROM beta_testers WHERE callsign = ?");
                $existed->execute([$bcs]);
                $existed = (bool)$existed->fetchColumn();
                $db->prepare("INSERT INTO beta_testers (callsign, email, note, added_by) VALUES (?, ?, ?, ?)
                              ON DUPLICATE KEY UPDATE email = VALUES(email), note = VALUES(note)")
                   ->execute([$bcs, $email !== '' ? $email : null, $note !== '' ? mb_substr($note, 0, 500) : null, $real_callsign ?: $callsign]);
                betaForget($bcs);
                $message = $existed ? "Updated beta tester $bcs." : "Added $bcs to the beta testers.";
            } catch (PDOException $e) {
                $error = "Could not save. Has db_migrate_beta.php been run? (" . $e->getMessage() . ")";
            }
        }
        if (!$error) { header('Location: admin_mode.php?tab=beta&msg=' . urlencode($message)); exit; }
    }
    if (isset($_POST['beta_remove'])) {
        $bcs = strtoupper(trim($_POST['beta_callsign'] ?? ''));
        try {
            $db->prepare("DELETE FROM beta_testers WHERE callsign = ?")->execute([$bcs]);
            betaForget($bcs);
            header('Location: admin_mode.php?tab=beta&msg=' . urlencode("Removed $bcs from the beta testers."));
            exit;
        } catch (PDOException $e) {
            $error = "Could not remove: " . $e->getMessage();
        }
    }

    // Delete planning group (cascade)
    if (isset($_POST['delete_group'])) {
        $gid = (int)$_POST['group_id'];
        if ($gid && $_POST['confirm_delete'] === 'yes') {
            $stmt = $db->prepare("SELECT id FROM summits WHERE planning_group_id = ?");
            $stmt->execute([$gid]);
            $sids = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if (!empty($sids)) {
                $ph = implode(',', array_fill(0, count($sids), '?'));
                $db->prepare("DELETE FROM summit_notes WHERE summit_id IN ($ph)")->execute($sids);
                $db->prepare("DELETE FROM gpx_tracks WHERE summit_id IN ($ph)")->execute($sids);
            }
            $db->prepare("DELETE FROM activations WHERE planning_group_id = ?")->execute([$gid]);
            $db->prepare("DELETE FROM addresses WHERE planning_group_id = ?")->execute([$gid]);
            $db->prepare("DELETE FROM app_settings WHERE setting_key = ?")->execute(["selected_address_group_$gid"]);
            $db->prepare("DELETE FROM summits WHERE planning_group_id = ?")->execute([$gid]);
            $db->prepare("DELETE FROM planning_group_members WHERE planning_group_id = ?")->execute([$gid]);
            $db->prepare("DELETE FROM planning_groups WHERE id = ?")->execute([$gid]);
            $message = "Dashboard deleted.";
        }
    }

    // Delete user entirely (remove from all groups + delete owned groups)
    if (isset($_POST['remove_user'])) {
        $target_cs = strtoupper(trim($_POST['target_callsign'] ?? ''));
        if ($target_cs && $target_cs !== 'KI6CR') {
            // Cascade-delete all groups owned by this user
            $owned = $db->prepare("SELECT id FROM planning_groups WHERE owner_callsign = ?");
            $owned->execute([$target_cs]);
            foreach ($owned->fetchAll(PDO::FETCH_COLUMN) as $gid) {
                $stmt = $db->prepare("SELECT id FROM summits WHERE planning_group_id = ?");
                $stmt->execute([$gid]);
                $sids = $stmt->fetchAll(PDO::FETCH_COLUMN);
                if (!empty($sids)) {
                    $ph = implode(',', array_fill(0, count($sids), '?'));
                    $db->prepare("DELETE FROM summit_notes WHERE summit_id IN ($ph)")->execute($sids);
                    $db->prepare("DELETE FROM gpx_tracks WHERE summit_id IN ($ph)")->execute($sids);
                }
                $db->prepare("DELETE FROM activations WHERE planning_group_id = ?")->execute([$gid]);
                $db->prepare("DELETE FROM addresses WHERE planning_group_id = ?")->execute([$gid]);
                $db->prepare("DELETE FROM app_settings WHERE setting_key = ?")->execute(["selected_address_group_$gid"]);
                $db->prepare("DELETE FROM summits WHERE planning_group_id = ?")->execute([$gid]);
                $db->prepare("DELETE FROM planning_group_members WHERE planning_group_id = ?")->execute([$gid]);
                $db->prepare("DELETE FROM planning_groups WHERE id = ?")->execute([$gid]);
            }
            // Remove from any groups they're a member of
            $db->prepare("DELETE FROM planning_group_members WHERE callsign = ?")->execute([$target_cs]);
            $message = "Deleted $target_cs and all their groups.";
        } else {
            $error = "Cannot remove KI6CR.";
        }
    }

    // Add member to a group
    if (isset($_POST['add_member_to_group'])) {
        $gid    = (int)$_POST['group_id'];
        $new_cs = strtoupper(trim($_POST['new_callsign'] ?? ''));
        if ($gid && $new_cs && preg_match('/^[A-Z0-9]{3,10}$/', $new_cs)) {
            $db->prepare("INSERT IGNORE INTO planning_group_members (planning_group_id, callsign, role, invited_by) VALUES (?, ?, 'member', 'KI6CR')")
               ->execute([$gid, $new_cs]);
            $message = "Added $new_cs to group.";
        } else {
            $error = "Invalid callsign or group.";
        }
    }

    // Transfer ownership
    if (isset($_POST['transfer_ownership'])) {
        $gid       = (int)$_POST['group_id'];
        $new_owner = strtoupper(trim($_POST['new_owner'] ?? ''));
        if ($gid && $new_owner && preg_match('/^[A-Z0-9]{3,10}$/', $new_owner)) {
            $stmt = $db->prepare("SELECT owner_callsign FROM planning_groups WHERE id = ?");
            $stmt->execute([$gid]);
            $old_owner = $stmt->fetchColumn();
            $db->prepare("UPDATE planning_groups SET owner_callsign = ? WHERE id = ?")->execute([$new_owner, $gid]);
            if ($old_owner) $db->prepare("UPDATE planning_group_members SET role = 'member' WHERE planning_group_id = ? AND callsign = ?")->execute([$gid, $old_owner]);
            $db->prepare("INSERT INTO planning_group_members (planning_group_id, callsign, role) VALUES (?, ?, 'owner') ON DUPLICATE KEY UPDATE role = 'owner'")->execute([$gid, $new_owner]);
            $message = "Ownership transferred to $new_owner.";
        } else {
            $error = "Invalid callsign or group.";
        }
    }

    // Clear drive times for a group
    if (isset($_POST['clear_drive_times'])) {
        $gid = (int)$_POST['group_id'];
        if ($gid) {
            $db->prepare("UPDATE summits SET drive_time_min = NULL WHERE planning_group_id = ?")->execute([$gid]);
            $message = "Travel times cleared, they'll recalculate on next visit.";
        }
    }

    // Delete orphaned GPX files
    if (isset($_POST['delete_orphaned_gpx'])) {
        $files   = $_POST['orphaned_files'] ?? [];
        $deleted = 0;
        foreach ($files as $f) {
            $path = __DIR__ . '/gpx_files/' . basename($f);
            if (file_exists($path)) { unlink($path); $deleted++; }
        }
        $message = "Deleted $deleted orphaned GPX file(s).";
    }
}

// ── DATA ─────────────────────────────────────────────────────────────────────

$stats = [
    // Same definition as the Users tab's "All Users" list: on a dashboard AND has completed SOTA SSO login.
    'users'           => $db->query("SELECT COUNT(DISTINCT u.callsign) FROM (SELECT callsign FROM planning_group_members UNION SELECT owner_callsign FROM planning_groups) cs INNER JOIN users u ON u.callsign = cs.callsign AND u.sso_sub IS NOT NULL")->fetchColumn(),
    'invited_only'    => $db->query("SELECT COUNT(DISTINCT cs.callsign) FROM (SELECT callsign FROM planning_group_members UNION SELECT owner_callsign FROM planning_groups) cs LEFT JOIN users u ON u.callsign = cs.callsign AND u.sso_sub IS NOT NULL WHERE u.callsign IS NULL")->fetchColumn(),
    'groups'          => $db->query("SELECT COUNT(*) FROM planning_groups")->fetchColumn(),
    'summits'         => $db->query("SELECT COUNT(*) FROM summits")->fetchColumn(),
    'activations'     => $db->query("SELECT COUNT(*) FROM activations")->fetchColumn(),
    'gpx_tracks'      => $db->query("SELECT COUNT(*) FROM gpx_tracks")->fetchColumn(),
    'global_gpx'      => $db->query("SELECT COUNT(*) FROM global_gpx_tracks")->fetchColumn(),
];

// ── GPX import progress stats ────────────────────────────────────────────────
require_once __DIR__ . '/sota_cache_helper.php';

// Cache the total summit count in app_settings (re-read gz file at most once/day)
$gpx_total_cache = 0;
$cached_total_row = $db->query("SELECT setting_value, updated_at FROM app_settings WHERE setting_key = 'sota_cache_summit_count'")->fetch();
if ($cached_total_row && strtotime($cached_total_row['updated_at']) > time() - 86400) {
    $gpx_total_cache = (int)$cached_total_row['setting_value'];
} else {
    // Read from gz file, 2MB, fast enough to do once a day
    if (file_exists(SOTA_CACHE_FILE)) {
        $gz = @gzopen(SOTA_CACHE_FILE, 'rb');
        if ($gz) {
            $n = 0;
            while (!gzeof($gz)) {
                $l = gzgets($gz, 512);
                if (!$l) continue;
                $parts = explode('|', rtrim($l, "\r\n"), 2);
                if (isset($parts[0]) && strpos($parts[0], '/') !== false) $n++;
            }
            gzclose($gz);
            $gpx_total_cache = $n;
            $db->prepare("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('sota_cache_summit_count', ?, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()")->execute([$n]);
        }
    }
}

$drive_up_count = (int)$db->query("SELECT COUNT(DISTINCT sota_ref) FROM summits WHERE difficulty = 'drive-up' AND sota_ref IS NOT NULL AND sota_ref != '' AND sota_ref NOT IN (SELECT sota_ref FROM global_gpx_tracks)")->fetchColumn();
$gpx_progress = [
    'total'       => $gpx_total_cache,
    'checked'     => (int)$db->query("SELECT COUNT(DISTINCT sota_ref) FROM (SELECT sota_ref FROM global_gpx_checked UNION SELECT sota_ref FROM global_gpx_tracks) AS combined")->fetchColumn(),
    'has_track'   => (int)$db->query("SELECT COUNT(*) FROM global_gpx_tracks")->fetchColumn() + $drive_up_count,
    'no_track'    => (int)$db->query("SELECT COUNT(*) FROM global_gpx_checked WHERE tracks_found = 0")->fetchColumn(),
    'has_trail'   => (int)$db->query("SELECT COUNT(*) FROM global_gpx_tracks WHERE trailhead_lat IS NOT NULL AND trailhead_lon IS NOT NULL")->fetchColumn() + $drive_up_count,
];
$gpx_progress['remaining']  = max(0, $gpx_progress['total'] - $gpx_progress['checked']);
$gpx_progress['pct']        = $gpx_progress['total'] > 0 ? round($gpx_progress['checked'] / $gpx_progress['total'] * 100, 1) : 0;
$gpx_progress['trail_pct']  = $gpx_progress['has_track'] > 0 ? round($gpx_progress['has_trail'] / $gpx_progress['has_track'] * 100, 1) : 0;

// Recheck cycle stats (weekly retry job progress)
$recheck_fresh = (int)$db->query("SELECT COUNT(*) FROM global_gpx_checked WHERE tracks_found = 0 AND last_checked >= DATE_SUB(NOW(), INTERVAL 30 DAY)")->fetchColumn();
$recheck_stale = max(0, $gpx_progress['no_track'] - $recheck_fresh);
$recheck_pct   = $gpx_progress['no_track'] > 0 ? round($recheck_fresh / $gpx_progress['no_track'] * 100, 1) : 0;
$last_retry_raw = $db->query("SELECT setting_value FROM app_settings WHERE setting_key = 'last_retry_run'")->fetchColumn();
$last_retry = $last_retry_raw ? json_decode($last_retry_raw, true) : null;

$banner_raw     = $db->query("SELECT setting_value FROM app_settings WHERE setting_key = 'sitewide_banner'")->fetchColumn();
$current_banner = $banner_raw ? json_decode($banner_raw, true) : null;

$groups = $db->query("
    SELECT pg.*,
           COUNT(DISTINCT pgm.callsign) as member_count,
           COUNT(DISTINCT s.id)         as summit_count,
           COUNT(DISTINCT addr.id)      as address_count,
           SUM(CASE WHEN s.drive_time_min IS NULL AND s.trailhead_lat IS NOT NULL THEN 1 ELSE 0 END) as missing_drive
    FROM planning_groups pg
    LEFT JOIN planning_group_members pgm ON pgm.planning_group_id = pg.id
    LEFT JOIN summits s    ON s.planning_group_id    = pg.id
    LEFT JOIN addresses addr ON addr.planning_group_id = pg.id
    GROUP BY pg.id
    ORDER BY pg.created_at DESC
")->fetchAll();

$gm_map = [];
foreach ($db->query("SELECT planning_group_id, callsign, role FROM planning_group_members ORDER BY role DESC, callsign")->fetchAll() as $r) {
    $gm_map[$r['planning_group_id']][] = $r;
}

// Only callsigns that have actually completed SOTA SSO login (users.sso_sub is set on every
// SSO callback) show up here, early-access-only callsigns are excluded.
$users_raw = $db->query("
    SELECT cs.callsign,
           GROUP_CONCAT(DISTINCT pg.name ORDER BY pg.name SEPARATOR ', ') as group_names,
           COUNT(DISTINCT pgm2.planning_group_id) as group_count
    FROM (
        SELECT DISTINCT callsign FROM planning_group_members
        UNION
        SELECT DISTINCT owner_callsign FROM planning_groups
    ) cs
    INNER JOIN users u ON u.callsign = cs.callsign AND u.sso_sub IS NOT NULL
    LEFT JOIN planning_group_members pgm2 ON pgm2.callsign = cs.callsign
    LEFT JOIN planning_groups pg ON pgm2.planning_group_id = pg.id
    GROUP BY cs.callsign
    ORDER BY cs.callsign
")->fetchAll();

$la_rows = $db->query("
    SELECT actor, MAX(event_time) as last_activity FROM (
        SELECT CONVERT(nominated_by USING utf8mb4) COLLATE utf8mb4_general_ci AS actor, MAX(created_at) AS event_time FROM summits WHERE nominated_by IS NOT NULL GROUP BY nominated_by
        UNION ALL
        SELECT CONVERT(user_callsign USING utf8mb4) COLLATE utf8mb4_general_ci, MAX(created_at) FROM summit_notes GROUP BY user_callsign
        UNION ALL
        SELECT CONVERT(uploaded_by USING utf8mb4) COLLATE utf8mb4_general_ci, MAX(uploaded_date) FROM gpx_tracks WHERE uploaded_by IS NOT NULL GROUP BY uploaded_by
    ) a GROUP BY actor
")->fetchAll();
$last_activity = [];
foreach ($la_rows as $r) $last_activity[$r['actor']] = $r['last_activity'];

// activity_log captures a broader, fresher set of events (edits, trailhead changes,
// activation scheduling, etc.), merge it in, keeping whichever timestamp is newer.
try {
    $al_rows = $db->query("
        SELECT callsign AS actor, MAX(event_time) AS last_activity
        FROM activity_log
        GROUP BY callsign
    ")->fetchAll();
    foreach ($al_rows as $r) {
        if (!isset($last_activity[$r['actor']]) || strtotime($r['last_activity']) > strtotime($last_activity[$r['actor']])) {
            $last_activity[$r['actor']] = $r['last_activity'];
        }
    }
} catch (PDOException $e) {
    // activity_log table not yet created, fall back to the derived query above
}

// Try the structured activity_log table first; fall back to derived query if table doesn't exist yet
try {
    $activity_feed = $db->query("
        SELECT event_time, callsign AS actor, login_type, event_type, subject, detail, group_name
        FROM activity_log
        ORDER BY event_time DESC
        LIMIT 200
    ")->fetchAll();
    $activity_feed_source = 'log';
} catch (PDOException $e) {
    // Table not yet created, run db_migrate.php
    $activity_feed = [];
    $activity_feed_source = 'none';
}

// ── Returning-user stats + feature votes (Users tab) ───────────────────────
$visit_stats = null; $vote_rows = []; $vote_total = 0; $weekly_active = [];
if (($_GET['tab'] ?? '') === 'users') {
    try {
        $visit_users = $db->query("
            SELECT callsign, MIN(visit_date) AS first_seen, MAX(visit_date) AS last_seen,
                   COUNT(*) AS days_active,
                   SUM(visit_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)) AS days_30
            FROM user_visits WHERE callsign NOT IN ('KI6CR', 'ZZ1ZZZ', 'ZZ9TST')
            GROUP BY callsign ORDER BY days_active DESC, last_seen DESC
        ")->fetchAll();
        $total = count($visit_users);
        $once = $few = $regular = 0; $active7 = $active30 = 0; $eligible = $came_back = 0;
        // Whole days, counted in UTC so a daylight saving change never makes a day 23 or 25 hours.
        $dayNum = function ($ymd) { return intdiv(strtotime($ymd . ' 00:00:00 UTC'), 86400); };
        $today = $dayNum(date('Y-m-d'));
        foreach ($visit_users as &$vu) {
            $d = (int)$vu['days_active'];
            $vu['tier'] = $d >= 4 ? 'Regular' : ($d >= 2 ? 'Returning' : 'One-time');
            if ($d >= 4) $regular++; elseif ($d >= 2) $few++; else $once++;
            $age = $today - $dayNum($vu['last_seen']);
            if ($age <= 7) $active7++;
            if ($age <= 30) $active30++;
            if ($today - $dayNum($vu['first_seen']) >= 7) { $eligible++; if ($d >= 2) $came_back++; }
        }
        unset($vu);
        $visit_stats = compact('total', 'once', 'few', 'regular', 'active7', 'active30', 'eligible', 'came_back');
        $visit_stats['users'] = $visit_users;
        $visit_stats['tracking_since'] = $db->query("SELECT MIN(visit_date) FROM user_visits")->fetchColumn();

        // Stat cards over time: the same numbers worked out as they stood at the end of
        // every day since tracking began, rebuilt from user_visits (one row per person per day).
        $by_day = [];
        foreach ($db->query("
            SELECT callsign, visit_date FROM user_visits
            WHERE callsign NOT IN ('KI6CR', 'ZZ1ZZZ', 'ZZ9TST') ORDER BY visit_date
        ")->fetchAll(PDO::FETCH_NUM) as [$h_cs, $h_date]) {
            $by_day[$dayNum($h_date)][] = $h_cs;
        }
        $history = [];
        if ($by_day) {
            $h_cnt = $h_first = $h_last = [];
            for ($dn = min(array_keys($by_day)); $dn <= $today; $dn++) {
                foreach ($by_day[$dn] ?? [] as $h_cs) {
                    $h_cnt[$h_cs] = ($h_cnt[$h_cs] ?? 0) + 1;
                    if (!isset($h_first[$h_cs])) $h_first[$h_cs] = $dn;
                    $h_last[$h_cs] = $dn;
                }
                $o = $f = $r = $a7 = $a30 = $el = $cb = 0;
                foreach ($h_cnt as $h_cs => $n) {
                    if ($n >= 4) $r++; elseif ($n >= 2) $f++; else $o++;
                    if ($dn - $h_last[$h_cs] <= 7) $a7++;
                    if ($dn - $h_last[$h_cs] <= 30) $a30++;
                    if ($dn - $h_first[$h_cs] >= 7) { $el++; if ($n >= 2) $cb++; }
                }
                $history[] = [gmdate('Y-m-d', $dn * 86400), count($h_cnt), $o, $f, $r, $a7, $a30, $el ? round($cb / $el * 100, 1) : null];
            }
        }
        $visit_stats['history'] = $history;
        $wk = $db->query("
            SELECT YEARWEEK(visit_date, 1) AS yw, MIN(visit_date) AS wk_start, COUNT(DISTINCT callsign) AS n
            FROM user_visits WHERE callsign NOT IN ('KI6CR', 'ZZ1ZZZ', 'ZZ9TST') AND visit_date >= DATE_SUB(CURDATE(), INTERVAL 8 WEEK)
            GROUP BY yw ORDER BY yw
        ")->fetchAll();
        foreach ($wk as $w) $weekly_active[] = $w;
    } catch (PDOException $e) { $visit_stats = null; }
    try {
        $vote_rows = $db->query("
            SELECT feature_key, COUNT(*) AS votes, GROUP_CONCAT(callsign ORDER BY created_at SEPARATOR ', ') AS voters, MAX(created_at) AS latest
            FROM feature_votes GROUP BY feature_key ORDER BY votes DESC
        ")->fetchAll();
        foreach ($vote_rows as $vr) $vote_total += (int)$vr['votes'];
    } catch (PDOException $e) { $vote_rows = []; }
}

// ── Cron log reader ──────────────────────────────────────────────────────────
$cron_log_path   = file_exists(dirname(__DIR__) . '/sota_logs/gpx_cron.log')
    ? dirname(__DIR__) . '/sota_logs/gpx_cron.log'
    : dirname(dirname(__DIR__)) . '/sota_logs/gpx_cron.log';
$cron_log_lines  = [];
$cron_last_run   = null;
$cron_last_stats = null;
if (file_exists($cron_log_path) && is_readable($cron_log_path)) {
    $fsize = filesize($cron_log_path);
    $read  = min($fsize, 40960); // tail last 40 KB
    $fh    = fopen($cron_log_path, 'rb');
    fseek($fh, -$read, SEEK_END);
    $chunk = fread($fh, $read);
    fclose($fh);
    $raw_lines = explode("\n", $chunk);
    if ($fsize > $read && count($raw_lines) > 1) array_shift($raw_lines); // drop partial first line
    $cron_log_lines = array_slice(array_values(array_filter($raw_lines, fn($l) => $l !== '')), -180);
    foreach (array_reverse($cron_log_lines) as $line) {
        if (preg_match('/\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] ((?:Done|Nothing to process|GPX cron|Trailhead cron).+)/', $line, $m)) {
            if (!$cron_last_run) { $cron_last_run = $m[1]; $cron_last_stats = $m[2]; }
        }
        if (preg_match('/\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] (?:Done|Nothing to process)/', $line, $m)) {
            $cron_last_run   = $m[1];
            $cron_last_stats = trim(substr($line, strpos($line, '] ') + 2));
            break;
        }
    }
}

$gpx_dir      = __DIR__ . '/gpx_files';
$orphaned_gpx = [];
if (is_dir($gpx_dir)) {
    $db_files = array_flip($db->query("SELECT filename FROM gpx_tracks")->fetchAll(PDO::FETCH_COLUMN));
    // Tracks kept in a summit's track history (removed or replaced, still restorable) are not orphans
    require_once __DIR__ . '/gpx_edit_lib.php';
    $db_files += ge_history_all_filenames();
    foreach (glob($gpx_dir . '/*.gpx') as $path) {
        $fname = basename($path);
        if (!isset($db_files[$fname]))
            $orphaned_gpx[] = ['filename' => $fname, 'size' => filesize($path), 'mtime' => filemtime($path)];
    }
}

$active_tab = $_GET['tab'] ?? 'overview';
$tabs = ['overview' => 'Overview', 'users' => 'Users', 'beta' => 'Beta Testers', 'groups' => 'Dashboards', 'activity' => 'Activity', 'data' => 'Data Tools', 'cleanup' => 'Cleanup', 'api' => 'API Status', 'server' => 'AWS Server'];

if (!$message && !$error && isset($_GET['msg'])) $message = mb_substr((string)$_GET['msg'], 0, 200);

// ── Beta testers (Beta Testers tab) ────────────────────────────────────────
$beta_rows = []; $beta_table_missing = false; $beta_edit = null;
if ($active_tab === 'beta') {
    try {
        $beta_rows = $db->query("
            SELECT b.callsign, b.email, b.note, b.added_at,
                   (SELECT 1 FROM users u WHERE u.callsign = b.callsign AND u.sso_sub IS NOT NULL LIMIT 1) AS signed_in,
                   (SELECT MAX(v.visit_date) FROM user_visits v WHERE v.callsign = b.callsign) AS last_seen
            FROM beta_testers b ORDER BY b.callsign
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $beta_table_missing = true;
    }
    $edit_cs = strtoupper(trim($_GET['edit'] ?? ''));
    foreach ($beta_rows as $br) if ($br['callsign'] === $edit_cs) $beta_edit = $br;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Admin Mode: SOTA Planner</title>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:ital,opsz,wght@0,9..40,300;0,9..40,400;0,9..40,500;0,9..40,600;1,9..40,400&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet">
<style>
:root {
  --bg:            #F7F6F3;
  --bg-2:          #EFEDE8;
  --bg-3:          #E5E2DA;
  --ink:           #1C1B19;
  --ink-2:         #4A4844;
  --ink-3:         #8C8A86;
  --ink-4:         #B8B5B0;
  --accent:        oklch(52% 0.13 50);
  --accent-2:      oklch(44% 0.13 50);
  --accent-bg:     oklch(96% 0.04 65);
  --accent-border: oklch(84% 0.08 65);
  --green:         oklch(52% 0.13 155);
  --green-bg:      oklch(95% 0.04 155);
  --orange:        oklch(62% 0.14 58);
  --orange-bg:     oklch(96% 0.05 58);
  --red:           oklch(52% 0.16 22);
  --red-bg:        oklch(96% 0.04 22);
  --blue:          oklch(52% 0.12 240);
  --blue-bg:       oklch(95% 0.04 240);
  --surface:       #FFFFFF;
  --border:        #E5E2DA;
  --border-2:      #D4D0C8;
  --font-sans:     'DM Sans', system-ui, sans-serif;
  --font-mono:     'DM Mono', 'Courier New', monospace;
  --r-sm: 4px; --r-md: 8px; --r-lg: 12px; --r-xl: 16px;
  --sp-1: 0.25rem; --sp-2: 0.5rem; --sp-3: 0.75rem; --sp-4: 1rem;
  --sp-5: 1.25rem; --sp-6: 1.5rem; --sp-8: 2rem; --sp-10: 2.5rem;
  --sp-12: 3rem;
  --shadow-sm: 0 1px 3px rgba(28,27,25,0.07), 0 1px 2px rgba(28,27,25,0.05);
  --shadow-md: 0 4px 12px rgba(28,27,25,0.08), 0 2px 4px rgba(28,27,25,0.05);
}
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html { font-size: 16px; -webkit-font-smoothing: antialiased; }
body { font-family: var(--font-sans); background: var(--bg); color: var(--ink); line-height: 1.5; min-height: 100vh; }

/* Topbar */
.topbar { background: var(--surface); border-bottom: 1px solid var(--border); height: 56px; display: flex; align-items: center; padding: 0 var(--sp-8); gap: var(--sp-4); position: sticky; top: 0; z-index: 100; }
.topbar-logo { display: flex; align-items: center; gap: var(--sp-3); text-decoration: none; color: var(--ink); font-weight: 600; font-size: 0.95rem; letter-spacing: -0.01em; flex-shrink: 0; }
.topbar-logo:hover { text-decoration: none; color: var(--ink); }
.topbar-logo .logo-mark { width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; }
.topbar-divider { width: 1px; height: 20px; background: var(--border); flex-shrink: 0; }
.admin-badge { background: var(--ink); color: #fff; font-size: 0.7rem; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; padding: 0.2rem 0.55rem; border-radius: var(--r-sm); }
.topbar-right { margin-left: auto; display: flex; align-items: center; gap: var(--sp-3); }
.btn-sm-ghost { display: inline-flex; align-items: center; gap: 0.35rem; height: 30px; padding: 0 var(--sp-3); border-radius: var(--r-md); font-family: var(--font-sans); font-size: 0.8rem; font-weight: 500; cursor: pointer; border: 1px solid var(--border); background: transparent; color: var(--ink-2); transition: background 0.15s; text-decoration: none; }
.btn-sm-ghost:hover { background: var(--bg-2); color: var(--ink); }

/* Impersonation bar */
.impersonate-bar { background: oklch(52% 0.16 22); color: #fff; text-align: center; padding: 0.5rem 1rem; font-size: 0.82rem; font-weight: 600; display: flex; align-items: center; justify-content: center; gap: 1rem; }
.impersonate-bar button { background: rgba(255,255,255,0.2); border: 1px solid rgba(255,255,255,0.4); color: #fff; padding: 0.2rem 0.75rem; border-radius: var(--r-sm); font-size: 0.78rem; font-weight: 600; cursor: pointer; }
.impersonate-bar button:hover { background: rgba(255,255,255,0.3); }

/* Page */
.page { padding: var(--sp-8); max-width: 1100px; margin: 0 auto; }

.tag { display:inline-block; font-size:0.65rem; font-weight:600; border-radius:var(--r-sm); padding:0.1rem 0.4rem; text-transform:uppercase; letter-spacing:0.05em; }
.tag-new { background:var(--green-bg); color:var(--green); }
.tag-improve { background:var(--blue-bg); color:var(--blue); }
.tag-accent { background:var(--accent-bg); color:var(--accent); }
/* Tabs */
.tab-bar { display: flex; gap: 2px; border-bottom: 1px solid var(--border); margin-bottom: var(--sp-8); overflow-x: auto; }
.tab-btn { flex-shrink: 0; }
.tab-btn { display: inline-flex; align-items: center; padding: 0.6rem 1rem; font-size: 0.875rem; font-weight: 500; color: var(--ink-3); border: none; background: none; cursor: pointer; border-bottom: 2px solid transparent; margin-bottom: -1px; font-family: var(--font-sans); text-decoration: none; transition: color 0.12s, border-color 0.12s; }
.tab-btn:hover { color: var(--ink); }
.tab-btn.active { color: var(--ink); border-bottom-color: var(--ink); }

/* Stats */
.stats-grid { display: grid; grid-template-columns: repeat(5, 1fr); gap: var(--sp-4); margin-bottom: var(--sp-8); }
.stat-card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--r-lg); padding: var(--sp-5); box-shadow: var(--shadow-sm); }
.stat-num { font-size: 2rem; font-weight: 700; color: var(--ink); line-height: 1; }
.stat-label { font-size: 0.75rem; font-weight: 600; color: var(--ink-3); text-transform: uppercase; letter-spacing: 0.06em; margin-top: 0.25rem; }

/* Section headings */
.section-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: var(--sp-4); }
.section-head h2 { font-size: 1.05rem; font-weight: 600; }
.section-head p  { font-size: 0.8rem; color: var(--ink-3); margin-top: 2px; }

/* Cards */
.card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--r-lg); padding: var(--sp-6); box-shadow: var(--shadow-sm); margin-bottom: var(--sp-5); }
.card-accent { background: var(--accent-bg); border: 1px solid var(--accent-border); border-radius: var(--r-lg); padding: var(--sp-5); margin-bottom: var(--sp-5); }

/* Table */
.data-table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
.data-table th { text-align: left; font-size: 0.72rem; font-weight: 600; color: var(--ink-3); text-transform: uppercase; letter-spacing: 0.06em; padding: 0.5rem 0.75rem; border-bottom: 1px solid var(--border); white-space: nowrap; }
.data-table td { padding: 0.65rem 0.75rem; border-bottom: 1px solid var(--border); vertical-align: middle; }
.data-table tr:last-child td { border-bottom: none; }
.data-table tr:hover td { background: var(--bg); }
.mono { font-family: var(--font-mono); font-size: 0.82rem; }
.muted { color: var(--ink-3); }
.text-right { text-align: right; }

/* Buttons */
.btn { display: inline-flex; align-items: center; justify-content: center; gap: var(--sp-2); padding: 0 var(--sp-4); height: 36px; border-radius: var(--r-md); font-family: var(--font-sans); font-size: 0.875rem; font-weight: 500; cursor: pointer; border: none; transition: background 0.15s; text-decoration: none; white-space: nowrap; }
.btn:active { transform: scale(0.98); }
.btn-primary { background: var(--ink); color: #fff; }
.btn-primary:hover { background: var(--ink-2); color: #fff; }
.btn-ghost { background: transparent; color: var(--ink-2); border: 1px solid var(--border); }
.btn-ghost:hover { background: var(--bg-2); color: var(--ink); }
.btn-danger { background: var(--red-bg); color: var(--red); border: 1px solid oklch(85% 0.08 22); }
.btn-danger:hover { background: oklch(93% 0.05 22); }
.btn-sm { height: 28px; padding: 0 var(--sp-3); font-size: 0.78rem; }

/* Form */
.form-row { display: flex; gap: var(--sp-3); align-items: flex-end; flex-wrap: wrap; }
.form-group { display: flex; flex-direction: column; gap: 0.3rem; }
.form-label { font-size: 0.72rem; font-weight: 600; color: var(--ink-3); text-transform: uppercase; letter-spacing: 0.05em; }
.form-input { padding: 0.5rem 0.65rem; border: 1px solid var(--border); border-radius: var(--r-md); font-family: var(--font-sans); font-size: 0.875rem; color: var(--ink); background: var(--surface); outline: none; min-width: 180px; }
.form-input:focus { border-color: var(--accent); }
select.form-input { cursor: pointer; }

/* Messages */
.msg { display: flex; align-items: center; gap: var(--sp-4); padding: var(--sp-3) var(--sp-4); border-radius: var(--r-md); font-size: 0.875rem; font-weight: 500; margin-bottom: var(--sp-5); }
.msg-success { background: var(--green-bg); color: var(--green); border: 1px solid oklch(85% 0.07 155); }
.msg-error   { background: var(--red-bg);   color: var(--red);   border: 1px solid oklch(85% 0.08 22); }

/* Badge */
.badge { display: inline-block; font-size: 0.68rem; font-weight: 600; border-radius: 20px; padding: 0.12rem 0.5rem; text-transform: uppercase; letter-spacing: 0.05em; }
.badge-owner  { background: var(--accent-bg); color: var(--accent-2); }
.badge-member { background: var(--bg-3); color: var(--ink-3); }

/* Inline action form */
.inline-form { display: inline; }

/* Activity feed */
.feed-row { display: flex; gap: var(--sp-3); padding: 0.6rem 0; border-bottom: 1px solid var(--border); align-items: baseline; font-size: 0.85rem; }
.feed-row:last-child { border-bottom: none; }
.feed-type { font-size: 0.7rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em; color: var(--ink-4); min-width: 90px; }
.feed-subject { color: var(--ink); flex: 1; }
.feed-actor { font-family: var(--font-mono); font-size: 0.78rem; color: var(--ink-3); }
.feed-group { font-size: 0.78rem; color: var(--ink-4); }
.feed-time { font-size: 0.75rem; color: var(--ink-4); white-space: nowrap; min-width: 100px; text-align: right; }

/* Banner preview */
.banner-preview { border: 1px dashed var(--border-2); border-radius: var(--r-md); padding: var(--sp-3) var(--sp-4); margin-top: var(--sp-3); font-size: 0.875rem; }

/* Empty state */
.empty { text-align: center; padding: var(--sp-8); color: var(--ink-3); font-size: 0.875rem; }
</style>
</head>
<body>

<!-- Topbar -->
<nav class="topbar">
    <a href="index.php" class="topbar-logo">
        <span class="logo-mark"><img src="sota-planner-logo.svg" width="32" height="32" alt=""></span>
        <span>SOTAplanner</span>
    </a>
    <div class="topbar-divider"></div>
    <span class="admin-badge">Admin Mode</span>
    <a href="index.php" class="btn-sm-ghost" style="margin-left:.5rem;">← Dashboard</a>
    <div class="topbar-right">
        <?php if ($real_callsign === 'KI6CR'): ?>
            <form method="POST" class="inline-form">
                <button type="submit" name="exit_impersonate" class="btn btn-sm btn-danger">Exit impersonation</button>
            </form>
        <?php endif; ?>
    </div>
</nav>
<?= betaFeedbackBanner() ?>

<?php if ($real_callsign === 'KI6CR'): ?>
<div class="impersonate-bar">
    ⚠️ You are currently impersonating <strong><?= htmlspecialchars($callsign) ?></strong>.
    <form method="POST" class="inline-form">
        <button type="submit" name="exit_impersonate">Exit &amp; return to Admin Mode</button>
    </form>
</div>
<?php endif; ?>

<div class="page">

    <?php if ($message): ?>
        <div class="msg msg-success">✓ <?= htmlspecialchars($message) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="msg msg-error">✕ <?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <!-- Tab bar -->
    <div class="tab-bar">
        <?php foreach ($tabs as $key => $label): ?>
            <a href="?tab=<?= $key ?>" class="tab-btn <?= $active_tab === $key ? 'active' : '' ?>"><?= $label ?></a>
        <?php endforeach; ?>
    </div>

    <!-- ── OVERVIEW ── -->
    <?php if ($active_tab === 'overview'): ?>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-num"><?= $stats['users'] ?></div>
                <div class="stat-label">Users</div>
                <?php if ($stats['invited_only'] > 0): ?><div style="font-size:0.7rem; color:var(--ink-3); margin-top:0.25rem;">+<?= (int)$stats['invited_only'] ?> invited, not signed in</div><?php endif; ?>
            </div>
            <div class="stat-card">
                <div class="stat-num"><?= $stats['groups'] ?></div>
                <div class="stat-label">Dashboards</div>
            </div>
            <div class="stat-card">
                <div class="stat-num"><?= $stats['summits'] ?></div>
                <div class="stat-label">Summits</div>
            </div>
            <div class="stat-card">
                <div class="stat-num"><?= $stats['gpx_tracks'] ?></div>
                <div class="stat-label">GPX Tracks</div>
            </div>
            <div class="stat-card">
                <div class="stat-num"><?= $stats['global_gpx'] ?></div>
                <div class="stat-label">Community Routes</div>
            </div>
        </div>

        <!-- Site Notice -->
        <div class="section-head">
            <div>
                <h2>Sitewide Notice</h2>
                <p>Posts a banner on the dashboard and Manage Dashboards page for all logged-in users.</p>
            </div>
        </div>
        <div class="card">
            <?php if ($current_banner && !empty($current_banner['text'])): ?>
                <div style="display:flex; align-items:center; justify-content:space-between; gap:1rem; margin-bottom:var(--sp-4); padding:var(--sp-3) var(--sp-4); background:var(--<?= htmlspecialchars($current_banner['type'] === 'success' ? 'green' : ($current_banner['type'] === 'error' ? 'red' : 'accent')) ?>-bg); border:1px solid var(--border); border-radius:var(--r-md);">
                    <span style="font-size:0.875rem; font-weight:500;"><?= htmlspecialchars($current_banner['text']) ?></span>
                    <form method="POST" class="inline-form">
                        <button type="submit" name="clear_banner" class="btn btn-sm btn-danger">Clear Banner</button>
                    </form>
                </div>
            <?php else: ?>
                <p style="font-size:0.85rem; color:var(--ink-3); margin-bottom:var(--sp-4);">No active banner.</p>
            <?php endif; ?>
            <form method="POST">
                <div class="form-row">
                    <div class="form-group" style="flex:1; min-width:260px;">
                        <label class="form-label">Banner Text</label>
                        <input type="text" name="banner_text" class="form-input" placeholder="e.g. Maintenance tonight at 10 PM Pacific" style="width:100%;">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Type</label>
                        <select name="banner_type" class="form-input">
                            <option value="info">Info</option>
                            <option value="success">Success</option>
                            <option value="error">Alert</option>
                        </select>
                    </div>
                    <button type="submit" name="post_banner" class="btn btn-primary">Post Banner</button>
                </div>
            </form>
        </div>

        <!-- Demo onboarding -->
        <?php $demo_on = isDemoOnboarding($db, 'KI6CR'); ?>
        <div class="section-head">
            <div>
                <h2>Demo Onboarding Mode</h2>
                <p>For demos: while on, every KI6CR login runs the new-user wizard from step 1. Turn it on, sign out, then log in from the login screen. Your real dashboards and settings are not touched; the wizard creates a separate new dashboard each run.</p>
            </div>
        </div>
        <div class="card">
            <form method="POST">
                <?php if ($demo_on): ?>
                    <p style="font-size:0.875rem; margin-bottom:var(--sp-3);"><strong style="color:var(--green);">Demo mode is ON.</strong></p>
                    <a href="logout.php" class="btn btn-ghost">Sign out now</a>
                    <button type="submit" name="demo_onboarding_off" class="btn btn-primary">Turn off and return to my dashboard</button>
                <?php else: ?>
                    <p style="font-size:0.875rem; color:var(--ink-3); margin-bottom:var(--sp-3);">Demo mode is off.</p>
                    <button type="submit" name="demo_onboarding_on" class="btn btn-primary">Turn on demo mode</button>
                <?php endif; ?>
            </form>
        </div>

        <!-- Impersonate -->
        <div class="section-head" style="margin-top:var(--sp-6);">
            <div>
                <h2>Impersonate User</h2>
                <p>Log in as any callsign to see their exact view. You'll be redirected to their dashboard.</p>
            </div>
        </div>
        <div class="card">
            <form method="POST">
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Callsign</label>
                        <input type="text" name="target_callsign" class="form-input" placeholder="e.g. W7XYZ" autocapitalize="characters" style="width:160px;">
                    </div>
                    <button type="submit" name="impersonate" class="btn btn-ghost" onclick="return confirm('Impersonate this user? You\'ll see the site as them.')">Impersonate →</button>
                </div>
            </form>
        </div>

    <!-- ── USERS ── -->
    <?php elseif ($active_tab === 'users'): ?>

        <?php
        $feature_labels = ['sotawatch_posting' => 'Post alerts and spots to SOTAwatch'];
        ?>
        <div class="section-head">
            <div>
                <h2>Feature Votes</h2>
                <p>Users click the thumbs-up on features that are still "Coming Soon"</p>
            </div>
        </div>
        <div class="card" style="padding:1rem 1.25rem; margin-bottom:var(--sp-8);">
            <?php if (empty($vote_rows)): ?>
                <div class="muted" style="font-size:0.85rem;">No votes yet (or run db_migrate.php if the table is missing).</div>
            <?php else: foreach ($vote_rows as $vr): ?>
                <div style="display:flex; align-items:baseline; gap:1rem; padding:0.4rem 0; flex-wrap:wrap;">
                    <div style="font-size:1.6rem; font-weight:600; min-width:2.5rem;"><?= (int)$vr['votes'] ?></div>
                    <div style="flex:1; min-width:200px;">
                        <div style="font-weight:600;"><?= htmlspecialchars($feature_labels[$vr['feature_key']] ?? $vr['feature_key']) ?></div>
                        <div class="muted mono" style="font-size:0.75rem;"><?= htmlspecialchars($vr['voters']) ?></div>
                    </div>
                    <div class="muted" style="font-size:0.75rem;">Latest <?= date('M j, Y', strtotime($vr['latest'])) ?></div>
                </div>
            <?php endforeach; endif; ?>
        </div>

        <div class="section-head">
            <div>
                <h2>Returning Users</h2>
                <p>Distinct days each person used the site (you and the ZZ1ZZZ and ZZ9TST test accounts are excluded)<?= !empty($visit_stats['tracking_since']) ? '. Data since ' . date('M j, Y', strtotime($visit_stats['tracking_since'])) : '' ?></p>
            </div>
        </div>
        <?php if (!$visit_stats): ?>
            <div class="card"><div class="empty">Visit tracking table not created yet. Run db_migrate.php.</div></div>
        <?php else: $vs = $visit_stats; $pct = function($n, $d) { return $d > 0 ? round($n / $d * 100) . '%' : '-'; }; ?>
        <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:var(--sp-3); margin-bottom:var(--sp-4);">
            <?php foreach ([
                [$vs['total'], 'People tracked'],
                [$vs['once'], 'Came once, never back'],
                [$vs['few'], 'Returning (2-3 days)'],
                [$vs['regular'], 'Regulars (4+ days)'],
                [$vs['active7'], 'Active last 7 days'],
                [$vs['active30'], 'Active last 30 days'],
                [$pct($vs['came_back'], $vs['eligible']), 'Came back (joined 7+ days ago)'],
            ] as [$num, $lbl]): ?>
            <div class="card" style="padding:0.9rem 1rem;">
                <div style="font-size:1.6rem; font-weight:600; line-height:1.1;"><?= $num ?></div>
                <div class="muted" style="font-size:0.75rem; margin-top:0.2rem;"><?= $lbl ?></div>
            </div>
            <?php endforeach; ?>
        </div>

        <?php if (count($vs['history']) >= 2): ?>
        <style>
        .uh-card { padding: var(--sp-4) var(--sp-4) var(--sp-3); margin-bottom: var(--sp-4); }
        .uh-head { display: flex; align-items: center; justify-content: space-between; gap: var(--sp-3); flex-wrap: wrap; margin-bottom: var(--sp-3); }
        .uh-title { font-size: 0.72rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.06em; color: var(--ink-3); }
        .uh-ranges { display: flex; gap: var(--sp-1); }
        .uh-range { height: 26px; padding: 0 var(--sp-3); border-radius: 100px; font: 500 0.75rem var(--font-sans); background: var(--surface); border: 1px solid var(--border-2); color: var(--ink-2); cursor: pointer; }
        .uh-range:hover { background: var(--bg-2); color: var(--ink); }
        .uh-range[aria-pressed="true"] { background: var(--ink); border-color: var(--ink); color: #fff; }
        .uh-chips { display: flex; flex-wrap: wrap; gap: var(--sp-2); margin-bottom: var(--sp-3); }
        .uh-all { height: 30px; min-width: 76px; padding: 0 var(--sp-3); border-radius: 100px; font: 600 0.75rem var(--font-sans); background: var(--surface); border: 1px solid var(--border-2); color: var(--ink-2); cursor: pointer; }
        .uh-all:hover { background: var(--bg-2); color: var(--ink); }
        .uh-all:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
        .uh-chip { display: inline-flex; align-items: center; gap: 0.45rem; height: 30px; padding: 0 0.7rem; border-radius: 100px; font: 500 0.78rem var(--font-sans); background: var(--surface); border: 1px solid var(--border-2); color: var(--ink-2); cursor: pointer; transition: background 0.12s, border-color 0.12s, color 0.12s; }
        .uh-chip:hover { background: var(--bg-2); color: var(--ink); }
        .uh-chip .sw { width: 10px; height: 10px; border-radius: 3px; flex-shrink: 0; }
        .uh-chip .v { font-weight: 600; color: var(--ink); }
        .uh-chip[aria-pressed="false"] { color: var(--ink-4); border-style: dashed; }
        .uh-chip[aria-pressed="false"] .sw { background: transparent !important; box-shadow: inset 0 0 0 1.5px var(--ink-4); }
        .uh-chip[aria-pressed="false"] .v { color: var(--ink-4); }
        .uh-chip:focus-visible, .uh-range:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
        .uh-chart { position: relative; }
        .uh-empty { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; font-size: 0.85rem; color: var(--ink-3); }
        .uh-tip { position: absolute; pointer-events: none; display: none; background: var(--surface); border: 1px solid var(--border); border-radius: var(--r-md); box-shadow: var(--shadow-md); padding: 0.45rem 0.65rem; font-size: 0.78rem; white-space: nowrap; z-index: 5; }
        .uh-tip .d { color: var(--ink-3); margin-bottom: 0.2rem; }
        .uh-tip .row { display: flex; align-items: center; gap: 0.45rem; color: var(--ink-2); line-height: 1.55; }
        .uh-tip .row .sw { width: 8px; height: 8px; border-radius: 2px; }
        .uh-tip .row b { margin-left: auto; padding-left: 0.9rem; color: var(--ink); font-weight: 600; }
        .uh-note { font-size: 0.72rem; color: var(--ink-3); margin-top: var(--sp-2); }
        </style>
        <div class="card uh-card">
            <div class="uh-head">
                <div class="uh-title">Stat cards over time</div>
                <div class="uh-ranges" role="group" aria-label="Time range">
                    <button type="button" class="uh-range" data-days="30" aria-pressed="false">30 days</button>
                    <button type="button" class="uh-range" data-days="90" aria-pressed="false">90 days</button>
                    <button type="button" class="uh-range" data-days="0" aria-pressed="true">All</button>
                </div>
            </div>
            <div class="uh-chips" id="uhChips" role="group" aria-label="Lines to show"></div>
            <div class="uh-chart" id="uhCounts" style="height:280px;" role="img" aria-label="People tracked, one-time, returning, regular, and active users per day since <?= htmlspecialchars(date('M j, Y', strtotime($vs['history'][0][0]))) ?>"></div>
            <div class="uh-note">Click a name to show or hide its line; the scale adjusts to the lines shown. Each day shows the cards as they stood at the end of that day.</div>
        </div>
        <div class="card uh-card">
            <div class="uh-head">
                <div class="uh-title">Came back (joined 7+ days ago)</div>
            </div>
            <div class="uh-chart" id="uhPct" style="height:170px;" role="img" aria-label="Share of people who came back on a second day, among those who joined at least 7 days earlier"></div>
            <div class="uh-note">A percentage, so it has its own chart rather than sharing the headcount scale. Starts 7 days after tracking began.</div>
        </div>
        <script>
        (function () {
            var hist = <?= json_encode($vs['history']) ?>;
            // Fixed colour per card (never reassigned when lines are hidden).
            var SERIES = [
                {key: 'total',    col: 1, label: 'People tracked',         color: '#2a78d6'},
                {key: 'once',     col: 2, label: 'Came once, never back',  color: '#eb6834'},
                {key: 'few',      col: 3, label: 'Returning (2-3 days)',   color: '#1baf7a'},
                {key: 'regular',  col: 4, label: 'Regulars (4+ days)',     color: '#eda100'},
                {key: 'active7',  col: 5, label: 'Active last 7 days',     color: '#e87ba4'},
                {key: 'active30', col: 6, label: 'Active last 30 days',    color: '#008300'}
            ];
            var PCT = [{key: 'cameback', col: 7, label: 'Came back', color: '#2a78d6'}];
            var NS = 'http://www.w3.org/2000/svg';
            var MONTHS = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
            var css = getComputedStyle(document.documentElement);
            var C = {grid: css.getPropertyValue('--border').trim(), axis: css.getPropertyValue('--ink-3').trim(),
                     base: css.getPropertyValue('--border-2').trim(), ink: css.getPropertyValue('--ink-2').trim(), surface: '#fff'};
            var store = {get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
                         set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) {} }};

            var hidden = {};
            try { (JSON.parse(store.get('adminUsersChartHidden') || '[]') || []).forEach(function (k) { hidden[k] = true; }); } catch (e) {}
            var rangeDays = parseInt(store.get('adminUsersChartRange') || '0', 10) || 0;

            function label(ymd, withYear) {
                var p = ymd.split('-');
                return MONTHS[+p[1] - 1] + ' ' + (+p[2]) + (withYear ? ', ' + p[0] : '');
            }
            function el(name, attrs, parent) {
                var e = document.createElementNS(NS, name);
                for (var k in attrs) e.setAttribute(k, attrs[k]);
                if (parent) parent.appendChild(e);
                return e;
            }
            function niceStep(raw) {
                var p = Math.pow(10, Math.floor(Math.log10(raw))), f = raw / p;
                return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 2.5 ? 2.5 : f <= 5 ? 5 : 10) * p;
            }
            function fmt(v, pct) { return v === null ? '-' : (pct ? Math.round(v) + '%' : String(v)); }

            // opts: {box, series, pct, fixedMax}
            function draw(o) {
                var box = o.box;
                box.innerHTML = '';
                var rows = rangeDays ? hist.slice(-rangeDays) : hist;
                var shown = o.series.filter(function (s) { return !hidden[s.key]; });
                var W = box.clientWidth, H = box.clientHeight;
                var m = {l: 40, r: 34, t: 12, b: 26};
                var pw = W - m.l - m.r, ph = H - m.t - m.b;
                var n = rows.length;
                var x = function (i) { return m.l + (n > 1 ? i / (n - 1) : 0.5) * pw; };

                // Scale fits only the lines currently shown, over the chosen range.
                var vmax = 0;
                shown.forEach(function (s) { rows.forEach(function (r) { if (r[s.col] !== null && r[s.col] > vmax) vmax = r[s.col]; }); });
                var step, ymax;
                if (o.fixedMax) { step = o.fixedMax / 4; ymax = o.fixedMax; }
                else { step = niceStep(Math.max(vmax, 4) / 4); if (step < 1) step = 1; ymax = Math.ceil(Math.max(vmax, 1) / step) * step; if (ymax === vmax) ymax += step; }
                var y = function (v) { return m.t + ph - v / ymax * ph; };

                var svg = el('svg', {width: W, height: H, 'aria-hidden': 'true'}, box);
                svg.style.fontFamily = 'var(--font-sans)';
                for (var v = 0; v <= ymax + 1e-9; v += step) {
                    el('line', {x1: m.l, x2: W - m.r, y1: y(v), y2: y(v), stroke: v === 0 ? C.base : C.grid, 'stroke-width': 1}, svg);
                    el('text', {x: m.l - 8, y: y(v) + 4, 'text-anchor': 'end', 'font-size': 11, fill: C.axis}, svg).textContent = o.pct ? Math.round(v) + '%' : Math.round(v * 10) / 10;
                }
                // Date labels, thinned to fit.
                var every = Math.max(1, Math.ceil(n / Math.max(1, Math.floor(pw / 64))));
                for (var i = 0; i < n; i += every) {
                    el('text', {x: x(i), y: H - 6, 'text-anchor': i === 0 ? 'start' : 'middle', 'font-size': 11, fill: C.axis}, svg).textContent = label(rows[i][0]);
                }

                if (!shown.length) {
                    var em = document.createElement('div');
                    em.className = 'uh-empty';
                    em.textContent = 'Pick at least one line above.';
                    box.appendChild(em);
                    return;
                }

                var ends = [];
                shown.forEach(function (s) {
                    var d = '', pen = false;
                    rows.forEach(function (r, i) {
                        if (r[s.col] === null) { pen = false; return; }
                        d += (pen ? 'L' : 'M') + x(i).toFixed(1) + ',' + y(r[s.col]).toFixed(1);
                        pen = true;
                    });
                    el('path', {d: d, fill: 'none', stroke: s.color, 'stroke-width': 2, 'stroke-linejoin': 'round', 'stroke-linecap': 'round'}, svg);
                    var last = rows[n - 1][s.col];
                    if (last !== null) {
                        el('circle', {cx: x(n - 1), cy: y(last), r: 4, fill: s.color, stroke: C.surface, 'stroke-width': 2}, svg);
                        ends.push({y: y(last), text: fmt(last, o.pct)});
                    }
                });
                // Latest value at the end of each line, nudged apart so labels never overlap.
                ends.sort(function (a, b) { return a.y - b.y; });
                for (var k = 1; k < ends.length; k++) if (ends[k].y - ends[k - 1].y < 13) ends[k].y = ends[k - 1].y + 13;
                ends.forEach(function (e) {
                    el('text', {x: x(n - 1) + 8, y: e.y + 4, 'font-size': 11, 'font-weight': 600, fill: C.ink}, svg).textContent = e.text;
                });

                var tip = document.createElement('div');
                tip.className = 'uh-tip';
                box.appendChild(tip);
                var cross = el('line', {y1: m.t, y2: m.t + ph, stroke: C.axis, 'stroke-width': 1, visibility: 'hidden'}, svg);
                var dots = shown.map(function (s) { return el('circle', {r: 4, fill: s.color, stroke: C.surface, 'stroke-width': 2, visibility: 'hidden'}, svg); });
                var hit = el('rect', {x: m.l - 6, y: 0, width: pw + 12, height: H, fill: 'transparent'}, svg);

                function show(clientX) {
                    var bx = box.getBoundingClientRect();
                    var i = n > 1 ? Math.round((clientX - bx.left - m.l) / pw * (n - 1)) : 0;
                    i = Math.max(0, Math.min(n - 1, i));
                    var px = x(i), r = rows[i], topY = H;
                    cross.setAttribute('x1', px); cross.setAttribute('x2', px); cross.setAttribute('visibility', 'visible');
                    var lines = [];
                    shown.forEach(function (s, j) {
                        var val = r[s.col];
                        if (val === null) { dots[j].setAttribute('visibility', 'hidden'); }
                        else {
                            dots[j].setAttribute('cx', px); dots[j].setAttribute('cy', y(val)); dots[j].setAttribute('visibility', 'visible');
                            topY = Math.min(topY, y(val));
                        }
                        lines.push({s: s, v: val});
                    });
                    lines.sort(function (a, b) { return (b.v === null ? -1 : b.v) - (a.v === null ? -1 : a.v); });
                    tip.innerHTML = '<div class="d">' + label(r[0], true) + '</div>' + lines.map(function (l) {
                        return '<div class="row"><span class="sw" style="background:' + l.s.color + '"></span>' + l.s.label + '<b>' + fmt(l.v, o.pct) + '</b></div>';
                    }).join('');
                    tip.style.display = 'block';
                    var tx = px + 14;
                    if (tx + tip.offsetWidth > W) tx = px - 14 - tip.offsetWidth;
                    tip.style.left = Math.max(0, tx) + 'px';
                    tip.style.top = Math.max(0, Math.min(H - tip.offsetHeight, topY - tip.offsetHeight / 2)) + 'px';
                }
                function hide() {
                    cross.setAttribute('visibility', 'hidden');
                    dots.forEach(function (d) { d.setAttribute('visibility', 'hidden'); });
                    tip.style.display = 'none';
                }
                hit.addEventListener('mousemove', function (e) { show(e.clientX); });
                hit.addEventListener('mouseleave', hide);
                hit.addEventListener('touchstart', function (e) { show(e.touches[0].clientX); }, {passive: true});
                hit.addEventListener('touchmove', function (e) { show(e.touches[0].clientX); }, {passive: true});
            }

            var countsBox = document.getElementById('uhCounts'), pctBox = document.getElementById('uhPct');
            function drawAll() {
                draw({box: countsBox, series: SERIES});
                draw({box: pctBox, series: PCT, pct: true, fixedMax: 100});
            }

            // Toggle chips (also the legend): swatch, name, latest value.
            var chipBox = document.getElementById('uhChips'), latest = hist[hist.length - 1];
            var chips = {};
            // One button that shows every line, or hides them all when they are all showing.
            var allBtn = document.createElement('button');
            allBtn.type = 'button';
            allBtn.className = 'uh-all';
            chipBox.appendChild(allBtn);
            function syncChips() {
                var anyHidden = false;
                SERIES.forEach(function (s) {
                    chips[s.key].setAttribute('aria-pressed', hidden[s.key] ? 'false' : 'true');
                    if (hidden[s.key]) anyHidden = true;
                });
                allBtn.textContent = anyHidden ? 'Show all' : 'Hide all';
                store.set('adminUsersChartHidden', JSON.stringify(Object.keys(hidden).filter(function (k) { return hidden[k]; })));
                draw({box: countsBox, series: SERIES});
            }
            SERIES.forEach(function (s) {
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'uh-chip';
                b.innerHTML = '<span class="sw" style="background:' + s.color + '"></span><span>' + s.label + '</span><span class="v">' + latest[s.col] + '</span>';
                b.addEventListener('click', function () { hidden[s.key] = !hidden[s.key]; syncChips(); });
                chips[s.key] = b;
                chipBox.appendChild(b);
            });
            allBtn.addEventListener('click', function () {
                var hideAll = allBtn.textContent === 'Hide all';
                SERIES.forEach(function (s) { hidden[s.key] = hideAll; });
                syncChips();
            });
            syncChips();

            var rangeBtns = document.querySelectorAll('.uh-range');
            function markRange() {
                rangeBtns.forEach(function (b) { b.setAttribute('aria-pressed', +b.dataset.days === rangeDays ? 'true' : 'false'); });
            }
            rangeBtns.forEach(function (b) {
                b.addEventListener('click', function () {
                    rangeDays = +b.dataset.days;
                    store.set('adminUsersChartRange', String(rangeDays));
                    markRange();
                    drawAll();
                });
            });
            if ([0, 30, 90].indexOf(rangeDays) < 0) rangeDays = 0;
            markRange();
            drawAll();
            var resizeTimer;
            window.addEventListener('resize', function () { clearTimeout(resizeTimer); resizeTimer = setTimeout(drawAll, 150); });
        })();
        </script>
        <?php endif; ?>

        <?php if ($weekly_active): $maxw = max(array_column($weekly_active, 'n')); ?>
        <div class="card" style="padding:1rem 1.25rem; margin-bottom:var(--sp-4);">
            <div class="muted" style="font-size:0.72rem; font-weight:600; text-transform:uppercase; letter-spacing:0.06em; margin-bottom:0.6rem;">Unique users per week</div>
            <div style="display:flex; align-items:flex-end; gap:8px; height:110px;">
                <?php foreach ($weekly_active as $w): ?>
                <div style="flex:1; display:flex; flex-direction:column; align-items:center; justify-content:flex-end; height:100%;">
                    <div style="font-size:0.75rem; font-weight:600; margin-bottom:2px;"><?= (int)$w['n'] ?></div>
                    <div style="width:100%; max-width:48px; background:var(--accent); border-radius:3px 3px 0 0; height:<?= max(4, round($w['n'] / $maxw * 70)) ?>px;"></div>
                    <div class="muted" style="font-size:0.65rem; margin-top:4px; white-space:nowrap;"><?= date('M j', strtotime($w['wk_start'])) ?></div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="card" style="padding:0; overflow:hidden; margin-bottom:var(--sp-8);">
            <table class="data-table">
                <thead><tr><th>Callsign</th><th>Type</th><th>Days active</th><th>Last 30 days</th><th>First seen</th><th>Last seen</th></tr></thead>
                <tbody>
                <?php foreach ($vs['users'] as $vu): ?>
                    <tr>
                        <td class="mono"><?= htmlspecialchars($vu['callsign']) ?></td>
                        <td><span class="tag <?= $vu['tier'] === 'Regular' ? 'tag-new' : ($vu['tier'] === 'Returning' ? 'tag-improve' : 'tag-accent') ?>"><?= $vu['tier'] ?></span></td>
                        <td><?= (int)$vu['days_active'] ?></td>
                        <td><?= (int)$vu['days_30'] ?></td>
                        <td class="muted" style="font-size:0.8rem;"><?= date('M j, Y', strtotime($vu['first_seen'])) ?></td>
                        <td class="muted" style="font-size:0.8rem;"><?= date('M j, Y', strtotime($vu['last_seen'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <div class="section-head">
            <div>
                <h2>All Users</h2>
                <p><?= count($users_raw) ?> callsigns signed in via SOTA SSO</p>
            </div>
        </div>
        <div class="card" style="padding:0; overflow:hidden;">
            <?php if (empty($users_raw)): ?>
                <div class="empty">No SSO users yet.</div>
            <?php else: ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Callsign</th>
                        <th>Dashboards</th>
                        <th>Last Activity</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users_raw as $u): ?>
                    <tr>
                        <td class="mono"><?= htmlspecialchars($u['callsign']) ?></td>
                        <td style="font-size:0.8rem; color:var(--ink-2); max-width:300px;"><?= htmlspecialchars($u['group_names'] ?? '—') ?></td>
                        <td class="muted" style="font-size:0.8rem;">
                            <?= isset($last_activity[$u['callsign']]) ? date('M j, Y', strtotime($last_activity[$u['callsign']])) : '—' ?>
                        </td>
                        <td class="text-right" style="white-space:nowrap;">
                            <form method="POST" class="inline-form">
                                <input type="hidden" name="target_callsign" value="<?= htmlspecialchars($u['callsign']) ?>">
                                <button type="submit" name="impersonate" class="btn btn-sm btn-ghost">View as</button>
                            </form>
                            &nbsp;
                            <?php if ($u['callsign'] !== 'KI6CR'): ?>
                            <form method="POST" class="inline-form">
                                <input type="hidden" name="target_callsign" value="<?= htmlspecialchars($u['callsign']) ?>">
                                <button type="submit" name="remove_user" class="btn btn-sm btn-danger"
                                    onclick="return confirm('Delete <?= htmlspecialchars($u['callsign']) ?> and all their groups? This cannot be undone.')">Delete</button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>

        <?php
        $invited_rows = $db->query("
            SELECT cs.callsign,
                   GROUP_CONCAT(DISTINCT CONCAT(pg.name, ' (', pg.owner_callsign, ')') ORDER BY pg.name SEPARATOR ', ') AS group_names
            FROM (SELECT callsign FROM planning_group_members UNION SELECT owner_callsign FROM planning_groups) cs
            LEFT JOIN users u ON u.callsign = cs.callsign AND u.sso_sub IS NOT NULL
            LEFT JOIN planning_group_members pgm ON pgm.callsign = cs.callsign
            LEFT JOIN planning_groups pg ON pg.id = pgm.planning_group_id
            WHERE u.callsign IS NULL
            GROUP BY cs.callsign
            ORDER BY cs.callsign
        ")->fetchAll();
        ?>
        <div class="section-head" style="margin-top:var(--sp-8);">
            <div>
                <h2>Invited, Not Signed In</h2>
                <p><?= count($invited_rows) ?> callsigns are on a dashboard but have never completed SOTA SSO login</p>
            </div>
            <?php if ($invited_rows): ?>
            <button type="button" class="btn btn-sm btn-ghost" id="qrz-btn" onclick="qrzLookupAll()">Look up on QRZ</button>
            <?php endif; ?>
        </div>
        <div class="card" style="padding:0; overflow:hidden;">
            <?php if (empty($invited_rows)): ?>
                <div class="empty">Everyone on a dashboard has signed in.</div>
            <?php else: ?>
            <table class="data-table">
                <thead><tr><th>Callsign</th><th>On dashboard (owner)</th><th>QRZ name</th><th>QRZ email</th><th>Location</th></tr></thead>
                <tbody>
                <?php foreach ($invited_rows as $ir): ?>
                    <tr data-qrz-row="<?= htmlspecialchars($ir['callsign']) ?>">
                        <td class="mono"><?= htmlspecialchars($ir['callsign']) ?></td>
                        <td style="font-size:0.8rem; color:var(--ink-2); max-width:300px;"><?= htmlspecialchars($ir['group_names'] ?? '') ?></td>
                        <td class="qrz-name muted" style="font-size:0.8rem;"></td>
                        <td class="qrz-email mono" style="font-size:0.8rem;"></td>
                        <td class="qrz-loc muted" style="font-size:0.8rem;"></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
        <div id="qrz-status" class="muted" style="font-size:0.8rem; margin-top:0.5rem;">Results are shown here only and are not saved anywhere.</div>
        <script>
        function qrzLookupAll() {
            var btn = document.getElementById('qrz-btn'), status = document.getElementById('qrz-status');
            btn.disabled = true; btn.textContent = 'Looking up...';
            status.textContent = 'Asking QRZ, this takes a few seconds.';
            fetch('admin_qrz_lookup.php', { method: 'POST' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    btn.disabled = false; btn.textContent = 'Look up again';
                    if (!d.ok) { status.textContent = 'QRZ lookup failed: ' + d.error; return; }
                    var found = 0, withEmail = 0;
                    Object.keys(d.results).forEach(function (cs) {
                        var row = document.querySelector('[data-qrz-row="' + cs + '"]');
                        if (!row) return;
                        var r = d.results[cs];
                        if (!r.ok) {
                            row.querySelector('.qrz-name').textContent = r.error;
                            return;
                        }
                        found++;
                        row.querySelector('.qrz-name').textContent = r.name || '';
                        row.querySelector('.qrz-loc').textContent = r.location || '';
                        if (r.email) { withEmail++; row.querySelector('.qrz-email').textContent = r.email; }
                        else row.querySelector('.qrz-email').textContent = 'none published';
                    });
                    status.textContent = found + ' found on QRZ, ' + withEmail + ' with an email.';
                })
                .catch(function () { btn.disabled = false; btn.textContent = 'Look up on QRZ'; status.textContent = 'Request failed.'; });
        }
        </script>

    <!-- ── GROUPS ── -->
    <?php elseif ($active_tab === 'beta'): ?>

        <div class="section-head">
            <div>
                <h2>Beta Testers</h2>
                <p>These callsigns get new features before everyone else. Their badge in the top right turns blue with a BETA tag. Testers see <a href="beta.php">the Beta Features page</a> in their badge menu; its features and test cases are listed in beta_features_list.php. Feedback testers send from that page is in <a href="beta.php#inbox">the feedback inbox</a><?php $bfn = betaFeedbackUnreadCount($db); if ($bfn): ?> (<?= $bfn ?> new)<?php endif; ?>.</p>
            </div>
        </div>

        <?php if ($beta_table_missing): ?>
            <div class="card"><div class="empty">The beta tester table hasn't been created yet. Run db_migrate_beta.php.</div></div>
        <?php else: ?>

        <div class="card">
            <form method="POST" class="form-row">
                <div class="form-group">
                    <label class="form-label" for="beta_callsign">Callsign</label>
                    <input class="form-input mono" id="beta_callsign" name="beta_callsign" required maxlength="10"
                           style="min-width:120px; width:120px; text-transform:uppercase;"
                           value="<?= htmlspecialchars($beta_edit['callsign'] ?? '') ?>" <?= $beta_edit ? 'readonly' : '' ?>>
                </div>
                <div class="form-group" style="flex:1; min-width:200px;">
                    <label class="form-label" for="beta_email">Email (optional)</label>
                    <input class="form-input" type="email" id="beta_email" name="beta_email" maxlength="255"
                           value="<?= htmlspecialchars($beta_edit['email'] ?? '') ?>">
                </div>
                <div class="form-group" style="flex:2; min-width:220px;">
                    <label class="form-label" for="beta_note">Note (optional)</label>
                    <input class="form-input" id="beta_note" name="beta_note" maxlength="500"
                           placeholder="e.g. GPX editor, hikes a lot in NorCal"
                           value="<?= htmlspecialchars($beta_edit['note'] ?? '') ?>">
                </div>
                <button type="submit" name="beta_save" class="btn btn-primary"><?= $beta_edit ? 'Save changes' : 'Add tester' ?></button>
                <?php if ($beta_edit): ?>
                    <a href="admin_mode.php?tab=beta" class="btn btn-ghost">Cancel</a>
                <?php endif; ?>
            </form>
            <p class="muted" style="font-size:0.78rem; margin-top:var(--sp-3);">
                The site never gets email addresses from SOTA sign-in, so add them here if you want to email testers.
                Changes show up for the tester within about 5 minutes.
            </p>
        </div>

        <?php if (empty($beta_rows)): ?>
            <div class="card"><div class="empty">No beta testers yet. Add a callsign above.</div></div>
        <?php else:
            $beta_emails = array_values(array_filter(array_column($beta_rows, 'email'))); ?>
        <div class="card" style="padding:0; overflow-x:auto;">
            <table class="data-table">
                <thead><tr><th>Callsign</th><th>Email</th><th>Note</th><th>Signed in</th><th>Last seen</th><th>Added</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($beta_rows as $br): ?>
                    <tr>
                        <td class="mono"><?= htmlspecialchars($br['callsign']) ?></td>
                        <td><?php if ($br['email']): ?><a href="mailto:<?= htmlspecialchars($br['email']) ?>"><?= htmlspecialchars($br['email']) ?></a><?php else: ?><span class="muted">-</span><?php endif; ?></td>
                        <td style="font-size:0.82rem;"><?= $br['note'] ? htmlspecialchars($br['note']) : '<span class="muted">-</span>' ?></td>
                        <td><?= $br['signed_in'] ? '<span class="tag tag-new">Yes</span>' : '<span class="tag tag-accent">Not yet</span>' ?></td>
                        <td class="muted" style="font-size:0.8rem;"><?= $br['last_seen'] ? date('M j, Y', strtotime($br['last_seen'])) : '-' ?></td>
                        <td class="muted" style="font-size:0.8rem;"><?= date('M j, Y', strtotime($br['added_at'])) ?></td>
                        <td class="text-right" style="white-space:nowrap;">
                            <a href="admin_mode.php?tab=beta&amp;edit=<?= urlencode($br['callsign']) ?>" class="btn btn-ghost btn-sm">Edit</a>
                            <form method="POST" class="inline-form" onsubmit="return confirm('Remove <?= htmlspecialchars($br['callsign']) ?> from the beta testers?');">
                                <input type="hidden" name="beta_callsign" value="<?= htmlspecialchars($br['callsign']) ?>">
                                <button type="submit" name="beta_remove" class="btn btn-danger btn-sm">Remove</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="muted" style="font-size:0.8rem;">
            <?= count($beta_rows) ?> tester<?= count($beta_rows) === 1 ? '' : 's' ?>, <?= count($beta_emails) ?> with an email address.
            <?php if ($beta_emails): ?>
                <a href="mailto:?bcc=<?= htmlspecialchars(implode(',', array_map('rawurlencode', $beta_emails))) ?>&amp;subject=<?= rawurlencode('SOTAplanner beta') ?>">Email all testers (BCC)</a>
            <?php endif; ?>
        </p>
        <?php if ($beta_emails): ?>
        <div class="card" style="margin-top:var(--sp-4);">
            <div style="display:flex; align-items:center; justify-content:space-between; gap:var(--sp-3); margin-bottom:var(--sp-2);">
                <strong style="font-size:0.9rem;">All tester emails (<?= count($beta_emails) ?>)</strong>
                <button type="button" class="btn btn-primary btn-sm" id="betaEmailsCopy">Copy</button>
            </div>
            <textarea id="betaEmails" class="form-input" readonly rows="3" style="width:100%; font-family:var(--font-mono); font-size:0.8rem; resize:vertical;" onclick="this.select()"><?= htmlspecialchars(implode(', ', $beta_emails)) ?></textarea>
            <p class="muted" style="font-size:0.78rem; margin-top:var(--sp-2);">Paste into the BCC field of a new email so testers don't see each other's addresses.</p>
        </div>
        <script>
        (function () {
            var b = document.getElementById('betaEmailsCopy'), t = document.getElementById('betaEmails');
            b.addEventListener('click', function () {
                t.select();
                var done = function () { b.textContent = 'Copied'; setTimeout(function () { b.textContent = 'Copy'; }, 1800); };
                if (navigator.clipboard) navigator.clipboard.writeText(t.value).then(done, function () { document.execCommand('copy'); done(); });
                else { document.execCommand('copy'); done(); }
            });
        })();
        </script>
        <?php endif; ?>
        <?php endif; ?>
        <?php endif; ?>

    <?php elseif ($active_tab === 'groups'): ?>

        <div class="section-head">
            <div>
                <h2>All Dashboards</h2>
                <p><?= count($groups) ?> dashboards</p>
            </div>
        </div>

        <?php foreach ($groups as $g): ?>
        <div class="card" style="margin-bottom:var(--sp-4);">
            <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:var(--sp-4); margin-bottom:var(--sp-4);">
                <div>
                    <div style="font-weight:600; font-size:1rem;"><?= htmlspecialchars($g['name']) ?></div>
                    <div style="font-size:0.8rem; color:var(--ink-3); margin-top:2px;">
                        Owner: <span class="mono" style="color:var(--ink-2);"><?= htmlspecialchars($g['owner_callsign'] ?? '—') ?></span>
                        &nbsp;·&nbsp; <span id="member-count-<?= $g['id'] ?>"><?= $g['member_count'] ?> member<?= $g['member_count'] != 1 ? 's' : '' ?></span>
                        &nbsp;·&nbsp; <?= $g['summit_count'] ?> summit<?= $g['summit_count'] != 1 ? 's' : '' ?>
                        &nbsp;·&nbsp; <?= $g['address_count'] ?> address<?= $g['address_count'] != 1 ? 'es' : '' ?>
                        &nbsp;·&nbsp; <?= $g['units'] ?>
                        <?php if ($g['created_at']): ?>
                            &nbsp;·&nbsp; Created <?= date('M j, Y', strtotime($g['created_at'])) ?>
                        <?php endif; ?>
                    </div>
                    <div id="members-<?= $g['id'] ?>" style="margin-top:var(--sp-2); display:flex; gap:var(--sp-2); flex-wrap:wrap;">
                        <?php foreach ($gm_map[$g['id']] ?? [] as $m): ?>
                            <span class="badge <?= $m['role'] === 'owner' ? 'badge-owner' : 'badge-member' ?>">
                                <?= htmlspecialchars($m['callsign']) ?>
                            </span>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div style="display:flex; gap:var(--sp-2); flex-shrink:0; flex-wrap:wrap; justify-content:flex-end;">
                    <!-- Clear drive times -->
                    <?php if ($g['missing_drive'] > 0): ?>
                    <form method="POST" class="inline-form">
                        <input type="hidden" name="group_id" value="<?= $g['id'] ?>">
                        <button type="submit" name="clear_drive_times" class="btn btn-sm btn-ghost" onclick="return confirm('Clear all travel times for this group?')">
                            Clear travel times (<?= (int)$g['missing_drive'] ?> missing)
                        </button>
                    </form>
                    <?php else: ?>
                    <form method="POST" class="inline-form">
                        <input type="hidden" name="group_id" value="<?= $g['id'] ?>">
                        <button type="submit" name="clear_drive_times" class="btn btn-sm btn-ghost" onclick="return confirm('Clear all travel times for this group so they recalculate?')">
                            Reset travel times
                        </button>
                    </form>
                    <?php endif; ?>
                    <!-- Delete -->
                    <form method="POST" class="inline-form">
                        <input type="hidden" name="group_id" value="<?= $g['id'] ?>">
                        <input type="hidden" name="confirm_delete" value="yes">
                        <button type="submit" name="delete_group" class="btn btn-sm btn-danger"
                            onclick="return confirm('DELETE group \"<?= htmlspecialchars(addslashes($g['name'])) ?>\" and ALL its data? This cannot be undone.')">
                            Delete group
                        </button>
                    </form>
                </div>
            </div>

            <!-- Add member & transfer ownership -->
            <div style="display:flex; gap:var(--sp-6); flex-wrap:wrap; padding-top:var(--sp-4); border-top:1px solid var(--border);">
                <form method="POST" class="js-add-member-form" data-group-id="<?= $g['id'] ?>" style="display:flex; gap:var(--sp-2); align-items:flex-end;">
                    <input type="hidden" name="group_id" value="<?= $g['id'] ?>">
                    <div class="form-group">
                        <label class="form-label">Add Member</label>
                        <input type="text" name="new_callsign" class="form-input" placeholder="Callsign" autocapitalize="characters" style="width:130px;">
                    </div>
                    <button type="submit" name="add_member_to_group" class="btn btn-sm btn-ghost">Add</button>
                    <span class="add-member-status" style="font-size:0.8rem;"></span>
                </form>
                <form method="POST" style="display:flex; gap:var(--sp-2); align-items:flex-end;">
                    <input type="hidden" name="group_id" value="<?= $g['id'] ?>">
                    <div class="form-group">
                        <label class="form-label">Transfer Ownership To</label>
                        <input type="text" name="new_owner" class="form-input" placeholder="Callsign" autocapitalize="characters" style="width:130px;">
                    </div>
                    <button type="submit" name="transfer_ownership" class="btn btn-sm btn-ghost"
                        onclick="return confirm('Transfer ownership of this dashboard?')">Transfer</button>
                </form>
            </div>
        </div>
        <?php endforeach; ?>

        <?php if (empty($groups)): ?>
            <div class="empty">No dashboards yet.</div>
        <?php endif; ?>

    <!-- ── ACTIVITY ── -->
    <?php elseif ($active_tab === 'activity'): ?>

        <div class="section-head">
            <div>
                <h2>Activity Log</h2>
                <p>Last 200 logged events, includes callsign and login method. Persistent log file also at <code>~/logs/sotaplanner_activity.log</code>.</p>
            </div>
        </div>
        <?php if ($activity_feed_source === 'none'): ?>
        <div class="card" style="background:var(--orange-bg); border-color:var(--orange);">
            <strong style="color:var(--orange);">activity_log table not yet created.</strong>
            Run <a href="db_migrate.php" style="color:var(--orange);">db_migrate.php</a> to create it, then events will be tracked here.
        </div>
        <?php else: ?>
        <div class="card">
            <?php if (empty($activity_feed)): ?>
                <div class="empty">No events logged yet. Activity will appear here as users make changes.</div>
            <?php else: ?>
                <?php foreach ($activity_feed as $ev): ?>
                <div class="feed-row">
                    <span class="feed-type"><?= htmlspecialchars($ev['event_type']) ?></span>
                    <span class="feed-subject">
                        <?= htmlspecialchars($ev['subject']) ?>
                        <?php if (!empty($ev['detail']) && $ev['detail'] !== $ev['subject']): ?>
                            <span class="muted" style="font-size:0.78rem;">: <?= htmlspecialchars($ev['detail']) ?></span>
                        <?php endif; ?>
                    </span>
                    <span class="feed-actor" title="<?= htmlspecialchars($ev['login_type'] ?? '') ?>">
                        <?= htmlspecialchars($ev['actor']) ?>
                        <?php if (!empty($ev['login_type']) && $ev['login_type'] === 'sota_oauth'): ?>
                            <span style="font-size:0.65rem; color:var(--green); font-weight:600; margin-left:3px;">SSO</span>
                        <?php endif; ?>
                    </span>
                    <span class="feed-group"><?= htmlspecialchars($ev['group_name']) ?></span>
                    <span class="feed-time"><?= $ev['event_time'] ? date('M j, g:ia', strtotime($ev['event_time'])) : '—' ?></span>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php endif; ?>

    <!-- ── DATA TOOLS ── -->
    <?php elseif ($active_tab === 'data'): ?>

        <div class="section-head">
            <div>
                <h2>Data Pre-population Tools</h2>
                <p>Import community data from external sources into the global library. Run on production only.</p>
            </div>
            <a href="admin_gpx_map.php" class="btn btn-ghost btn-sm">&#x1F5FA; GPX Coverage Map</a>
        </div>

        <!-- GPX Import Progress -->
        <?php
        $pct = $gpx_progress['pct'];
        $remaining = $gpx_progress['remaining'];
        $is_done = $remaining === 0 && $gpx_progress['total'] > 0;
        $bar_color = $is_done ? 'var(--green)' : 'var(--accent)';
        ?>
        <div class="card" style="margin-bottom:var(--sp-4);">
            <div style="display:flex; align-items:center; justify-content:space-between; gap:var(--sp-4); margin-bottom:var(--sp-4);">
                <div style="font-weight:600; font-size:1rem;">Initial Import Progress</div>
                <?php if ($is_done): ?>
                    <span style="font-size:0.78rem; font-weight:700; color:var(--green); background:var(--green-bg); border:1px solid oklch(85% 0.07 155); border-radius:20px; padding:0.2rem 0.7rem;">Complete</span>
                <?php else: ?>
                    <span style="font-size:0.78rem; font-weight:600; color:var(--accent-2); background:var(--accent-bg); border:1px solid var(--accent-border); border-radius:20px; padding:0.2rem 0.7rem;">In progress</span>
                <?php endif; ?>
            </div>

            <!-- Progress bar -->
            <div style="background:var(--bg-3); border-radius:100px; height:10px; margin-bottom:var(--sp-4); overflow:hidden;">
                <div style="background:<?= $bar_color ?>; width:<?= $pct ?>%; height:100%; border-radius:100px; transition:width 0.3s;"></div>
            </div>

            <!-- Stat grid -->
            <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(130px,1fr)); gap:var(--sp-3);">
                <div style="background:var(--bg); border:1px solid var(--border); border-radius:var(--r-md); padding:0.75rem 1rem;">
                    <div style="font-size:1.3rem; font-weight:700; color:var(--ink); line-height:1.1;"><?= number_format($gpx_progress['checked']) ?></div>
                    <div style="font-size:0.72rem; color:var(--ink-3); font-weight:600; text-transform:uppercase; letter-spacing:0.05em; margin-top:0.25rem;">Checked</div>
                    <div style="font-size:0.75rem; color:var(--ink-3); margin-top:0.1rem;"><?= $pct ?>% of <?= number_format($gpx_progress['total']) ?></div>
                </div>
                <div style="background:var(--bg); border:1px solid var(--border); border-radius:var(--r-md); padding:0.75rem 1rem;">
                    <div style="font-size:1.3rem; font-weight:700; color:var(--green); line-height:1.1;"><?= number_format($gpx_progress['has_track']) ?></div>
                    <div style="font-size:0.72rem; color:var(--ink-3); font-weight:600; text-transform:uppercase; letter-spacing:0.05em; margin-top:0.25rem;">With Route</div>
                    <div style="font-size:0.75rem; color:var(--ink-3); margin-top:0.1rem;">community GPX found</div>
                </div>
                <div style="background:var(--bg); border:1px solid var(--border); border-radius:var(--r-md); padding:0.75rem 1rem;">
                    <div style="font-size:1.3rem; font-weight:700; color:var(--ink-3); line-height:1.1;"><?= number_format($gpx_progress['no_track']) ?></div>
                    <div style="font-size:0.72rem; color:var(--ink-3); font-weight:600; text-transform:uppercase; letter-spacing:0.05em; margin-top:0.25rem;">No Route</div>
                    <div style="font-size:0.75rem; color:var(--ink-3); margin-top:0.1rem;">nothing on SOTAmaps</div>
                </div>
                <div style="background:var(--bg); border:1px solid var(--border); border-radius:var(--r-md); padding:0.75rem 1rem;">
                    <div style="font-size:1.3rem; font-weight:700; color:var(--blue); line-height:1.1;"><?= number_format($gpx_progress['has_trail']) ?></div>
                    <div style="font-size:0.72rem; color:var(--ink-3); font-weight:600; text-transform:uppercase; letter-spacing:0.05em; margin-top:0.25rem;">With Starting Point</div>
                    <div style="font-size:0.75rem; color:var(--ink-3); margin-top:0.1rem;"><?= $gpx_progress['trail_pct'] ?>% of routes</div>
                </div>
                <div style="background:<?= $is_done ? 'var(--green-bg)' : 'var(--accent-bg)' ?>; border:1px solid <?= $is_done ? 'oklch(85% 0.07 155)' : 'var(--accent-border)' ?>; border-radius:var(--r-md); padding:0.75rem 1rem;">
                    <div style="font-size:1.3rem; font-weight:700; color:<?= $is_done ? 'var(--green)' : 'var(--accent)' ?>; line-height:1.1;"><?= number_format($remaining) ?></div>
                    <div style="font-size:0.72rem; color:var(--ink-3); font-weight:600; text-transform:uppercase; letter-spacing:0.05em; margin-top:0.25rem;"><?= $is_done ? 'Done!' : 'Remaining' ?></div>
                    <div style="font-size:0.75rem; color:var(--ink-3); margin-top:0.1rem;"><?= $is_done ? 'Enable cron jobs ↓' : 'use Batch GPX Import →' ?></div>
                </div>
            </div>

            <?php if (!$is_done && $remaining > 0): ?>
            <div style="margin-top:var(--sp-3); font-size:0.8rem; color:var(--ink-3); line-height:1.5;">
                Use the <strong>Batch GPX Import</strong> tool below to continue. When Remaining reaches 0, run <strong>Starting Point Lookup</strong> once, then enable the three DreamHost cron jobs.
            </div>
            <?php endif; ?>
        </div>

        <!-- Weekly Recheck Progress -->
        <?php
        $no_track_total = $gpx_progress['no_track'];
        $with_route     = $gpx_progress['has_track'];
        $checked_total  = $gpx_progress['checked'];
        $route_pct_seg  = $checked_total > 0 ? round($with_route / $checked_total * 100, 1) : 0;
        $fresh_pct_seg  = $checked_total > 0 ? round($recheck_fresh / $checked_total * 100, 1) : 0;
        $stale_pct_seg  = $checked_total > 0 ? round($recheck_stale / $checked_total * 100, 1) : 0;
        ?>
        <div class="card" style="margin-bottom:var(--sp-4);">
            <div style="display:flex; align-items:center; justify-content:space-between; gap:var(--sp-4); margin-bottom:var(--sp-4);">
                <div>
                    <div style="font-weight:600; font-size:1rem;">Weekly Recheck Progress</div>
                    <div style="font-size:0.78rem; color:var(--ink-3); margin-top:0.2rem;">Saturday cron re-checks no-route summits for newly uploaded community tracks</div>
                </div>
                <?php if ($last_retry): ?>
                <div style="text-align:right; font-size:0.75rem; color:var(--ink-3); flex-shrink:0;">
                    <div style="font-weight:600; color:var(--ink-2);">Last run <?= date('M j', $last_retry['ts']) ?></div>
                    <div><?= number_format($last_retry['processed']) ?> checked &middot; <?= number_format($last_retry['found']) ?> new routes</div>
                </div>
                <?php else: ?>
                <div style="font-size:0.75rem; color:var(--ink-4); flex-shrink:0;">No retry run yet</div>
                <?php endif; ?>
            </div>

            <!-- Segmented bar: with route (green) | rechecked-no-route (gray) | stale (light) -->
            <div style="background:var(--bg-3); border-radius:100px; height:12px; margin-bottom:var(--sp-4); overflow:hidden; display:flex;">
                <div style="background:var(--green); width:<?= $route_pct_seg ?>%; height:100%;" title="With route: <?= number_format($with_route) ?>"></div>
                <div style="background:var(--ink-4); width:<?= $fresh_pct_seg ?>%; height:100%;" title="Rechecked, no route: <?= number_format($recheck_fresh) ?>"></div>
                <div style="background:var(--bg-3); width:<?= $stale_pct_seg ?>%; height:100%;" title="Not yet rechecked: <?= number_format($recheck_stale) ?>"></div>
            </div>

            <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(130px,1fr)); gap:var(--sp-3); margin-bottom:var(--sp-3);">
                <div style="background:var(--green-bg); border:1px solid oklch(85% 0.07 155); border-radius:var(--r-md); padding:0.75rem 1rem;">
                    <div style="font-size:1.3rem; font-weight:700; color:var(--green); line-height:1.1;"><?= number_format($with_route) ?></div>
                    <div style="font-size:0.72rem; color:var(--ink-3); font-weight:600; text-transform:uppercase; letter-spacing:0.05em; margin-top:0.25rem;">With Route</div>
                    <div style="font-size:0.75rem; color:var(--ink-3); margin-top:0.1rem;">community GPX found</div>
                </div>
                <div style="background:var(--bg); border:1px solid var(--border); border-radius:var(--r-md); padding:0.75rem 1rem;">
                    <div style="font-size:1.3rem; font-weight:700; color:var(--ink-2); line-height:1.1;"><?= number_format($recheck_fresh) ?></div>
                    <div style="font-size:0.72rem; color:var(--ink-3); font-weight:600; text-transform:uppercase; letter-spacing:0.05em; margin-top:0.25rem;">Rechecked</div>
                    <div style="font-size:0.75rem; color:var(--ink-3); margin-top:0.1rem;"><?= $recheck_pct ?>% of no-route summits</div>
                </div>
                <div style="background:var(--bg); border:1px solid var(--border); border-radius:var(--r-md); padding:0.75rem 1rem;">
                    <div style="font-size:1.3rem; font-weight:700; color:var(--ink-4); line-height:1.1;"><?= number_format($recheck_stale) ?></div>
                    <div style="font-size:0.72rem; color:var(--ink-3); font-weight:600; text-transform:uppercase; letter-spacing:0.05em; margin-top:0.25rem;">Awaiting Recheck</div>
                    <div style="font-size:0.75rem; color:var(--ink-3); margin-top:0.1rem;">~<?= ceil($recheck_stale / 10000) ?> Saturdays at 10k/run</div>
                </div>
            </div>

            <!-- Legend -->
            <div style="display:flex; gap:var(--sp-4); flex-wrap:wrap;">
                <div style="display:flex; align-items:center; gap:6px; font-size:0.75rem; color:var(--ink-3);">
                    <div style="width:10px; height:10px; border-radius:2px; background:var(--green); flex-shrink:0;"></div> With route
                </div>
                <div style="display:flex; align-items:center; gap:6px; font-size:0.75rem; color:var(--ink-3);">
                    <div style="width:10px; height:10px; border-radius:2px; background:var(--ink-4); flex-shrink:0;"></div> Rechecked, no route found (last 30 days)
                </div>
                <div style="display:flex; align-items:center; gap:6px; font-size:0.75rem; color:var(--ink-3);">
                    <div style="width:10px; height:10px; border-radius:2px; background:var(--border); flex-shrink:0;"></div> Not yet rechecked (>30 days old)
                </div>
            </div>
        </div>

        <div class="card" style="margin-bottom:var(--sp-4);">
            <div style="display:flex; align-items:flex-start; justify-content:space-between; gap:var(--sp-6);">
                <div>
                    <div style="font-weight:600; font-size:1rem; margin-bottom:0.3rem;">Batch GPX Import</div>
                    <div style="font-size:0.85rem; color:var(--ink-2); line-height:1.55;">
                        Imports community-submitted trail routes from the SOTA Mapping Project into the global GPX library.
                        Pick any SOTA association (W6, W7O, G, VK, etc.), load the queue, and run.
                        Routes appear automatically when users nominate matching summits.
                    </div>
                    <div style="font-size:0.78rem; color:var(--ink-3); margin-top:0.5rem;"><?= $stats['global_gpx'] ?> community routes in library so far</div>
                </div>
                <a href="admin_batch_gpx.php" class="btn btn-primary" style="flex-shrink:0;">Open →</a>
            </div>
        </div>

        <div class="card" style="margin-bottom:var(--sp-4);">
            <div style="display:flex; align-items:flex-start; justify-content:space-between; gap:var(--sp-6);">
                <div>
                    <div style="font-weight:600; font-size:1rem; margin-bottom:0.3rem;">GPX Library Browser</div>
                    <div style="font-size:0.85rem; color:var(--ink-2); line-height:1.55;">
                        Browse all community routes in the global library. Filter by association, search by summit reference,
                        and remove individual entries to re-queue them for re-import.
                    </div>
                </div>
                <a href="admin_gpx_library.php" class="btn btn-primary" style="flex-shrink:0;">Open →</a>
            </div>
        </div>

        <div class="card" style="margin-bottom:var(--sp-4);">
            <div style="display:flex; align-items:flex-start; justify-content:space-between; gap:var(--sp-6);">
                <div>
                    <div style="font-weight:600; font-size:1rem; margin-bottom:0.3rem;">Starting Point Lookup (OpenStreetMap)</div>
                    <div style="font-size:0.85rem; color:var(--ink-2); line-height:1.55;">
                        For summits that are missing starting point coordinates, queries OpenStreetMap for nearby trailheads and
                        parking areas. Once a starting point is found, travel time calculations unlock automatically for that summit.
                    </div>
                </div>
                <a href="admin_trailhead_osm.php" class="btn btn-primary" style="flex-shrink:0;">Open →</a>
            </div>
        </div>

        <div class="card" style="margin-bottom:var(--sp-4);">
            <div style="display:flex; align-items:flex-start; justify-content:space-between; gap:var(--sp-6);">
                <div>
                    <div style="font-weight:600; font-size:1rem; margin-bottom:0.3rem;">Hiking Path Finder (BRouter)</div>
                    <div style="font-size:0.85rem; color:var(--ink-2); line-height:1.55;">
                        Route between two summits (cached permanently, with hike time each way). To find routes and starting points for one
                        summit, use Trail Discovery below.
                    </div>
                </div>
                <div style="display:flex; gap:var(--sp-2); flex-shrink:0;">
                    <a href="brouter_test.php" class="btn btn-ghost">Test bench</a>
                    <a href="brouter_paths.php" class="btn btn-primary">Open →</a>
                </div>
            </div>
        </div>

        <div class="card" style="margin-bottom:var(--sp-4);">
            <div style="display:flex; align-items:flex-start; justify-content:space-between; gap:var(--sp-6);">
                <div>
                    <div style="font-weight:600; font-size:1rem; margin-bottom:0.3rem;">Trail Discovery (BRouter, test phase)</div>
                    <div style="font-size:0.85rem; color:var(--ink-2); line-height:1.55;">
                        Searches outward from a summit in rings of probe points and finds hiking routes down to a paved road (or a dirt road
                        when no paved start exists), using only our BRouter server. Test runs score each result against the community track
                        for a region's summits. Use the one-summit box for any summit, with or without a track. Results stay private until the Four Days in May 2027 launch.
                    </div>
                </div>
                <a href="trail_discovery.php" class="btn btn-primary" style="flex-shrink:0;">Open →</a>
            </div>
        </div>

        <!-- Cron Activity Log -->
        <div class="section-head" style="margin-top:var(--sp-8);">
            <div>
                <h2>Cron Activity Log</h2>
                <p>Output from the automated GPX and starting point cron jobs.</p>
            </div>
            <a href="admin_mode.php?tab=data" class="btn btn-ghost btn-sm">Refresh</a>
        </div>

        <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:var(--sp-3); margin-bottom:var(--sp-4);">
            <div style="background:var(--surface); border:1px solid var(--border); border-radius:var(--r-md); padding:0.75rem 1rem;">
                <div style="font-size:0.72rem; font-weight:700; color:var(--ink-3); text-transform:uppercase; letter-spacing:0.06em; margin-bottom:0.35rem;">Nightly · 12:05am</div>
                <div style="font-size:0.82rem; font-weight:600; color:var(--ink); margin-bottom:0.2rem;">New Summit Check</div>
                <div style="font-size:0.77rem; color:var(--ink-3); line-height:1.4;">Checks up to 500 summits added to SOTA since last run. Near-zero work in steady state.</div>
            </div>
            <div style="background:var(--surface); border:1px solid var(--border); border-radius:var(--r-md); padding:0.75rem 1rem;">
                <div style="font-size:0.72rem; font-weight:700; color:var(--ink-3); text-transform:uppercase; letter-spacing:0.06em; margin-bottom:0.35rem;">Nightly · 1:00am</div>
                <div style="font-size:0.82rem; font-weight:600; color:var(--ink); margin-bottom:0.2rem;">Starting Point Lookup</div>
                <div style="font-size:0.77rem; color:var(--ink-3); line-height:1.4;">Queries OpenStreetMap for starting point/parking coordinates for any new routes without one.</div>
            </div>
            <div style="background:var(--surface); border:1px solid var(--border); border-radius:var(--r-md); padding:0.75rem 1rem;">
                <div style="font-size:0.72rem; font-weight:700; color:var(--green); text-transform:uppercase; letter-spacing:0.06em; margin-bottom:0.35rem;">Saturday · 12:30am</div>
                <div style="font-size:0.82rem; font-weight:600; color:var(--ink); margin-bottom:0.2rem;">Weekly Recheck</div>
                <div style="font-size:0.77rem; color:var(--ink-3); line-height:1.4;">Re-checks 10,000 no-route summits against SOTAmaps in case community tracks have been uploaded. ~4hr run.</div>
            </div>
        </div>

        <?php if (empty($cron_log_lines)): ?>
        <div class="card" style="margin-bottom:var(--sp-4);">
            <div style="font-size:0.85rem; color:var(--ink-3);">No log file yet, the log appears here once the cron job has run for the first time.</div>
        </div>
        <?php else: ?>
        <div class="card" style="padding:0; margin-bottom:var(--sp-4);">
            <?php if ($cron_last_run): ?>
            <div style="padding:0.6rem 1rem; border-bottom:1px solid var(--border); display:flex; align-items:center; gap:1rem; flex-wrap:wrap;">
                <span style="font-size:0.78rem; font-weight:600; color:var(--ink-3); text-transform:uppercase; letter-spacing:0.05em;">Last run</span>
                <span style="font-size:0.82rem; color:var(--ink-2); font-family:var(--font-mono);"><?= htmlspecialchars($cron_last_run) ?></span>
                <?php if ($cron_last_stats): ?>
                <span style="font-size:0.82rem; color:var(--ink-3);"><?= htmlspecialchars($cron_last_stats) ?></span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <div id="cron-log-box" style="background:#1a1a1a; border-radius:0 0 var(--r-lg) var(--r-lg); font-family:var(--font-mono); font-size:0.74rem; line-height:1.65; padding:0.9rem 1rem; max-height:420px; overflow-y:auto;">
                <?php foreach ($cron_log_lines as $line):
                    $esc = htmlspecialchars($line);
                    if (str_contains($line, '✓') || str_contains($line, 'Done —') || str_contains($line, 'Done:')) $c = '#4ade80';
                    elseif (str_contains($line, '✗') || str_contains($line, 'Error')) $c = '#f87171';
                    elseif (str_contains($line, '⏭') || str_contains($line, 'Capped')) $c = '#facc15';
                    elseif (str_contains($line, '·') || str_contains($line, 'no tracks')) $c = '#888';
                    elseif (str_contains($line, str_repeat('-', 20))) $c = '#333';
                    else $c = '#60a5fa';
                ?>
                <div style="color:<?= $c ?>"><?= $esc ?></div>
                <?php endforeach; ?>
            </div>
        </div>
        <script>
        (function(){ var b = document.getElementById('cron-log-box'); if(b) b.scrollTop = b.scrollHeight; })();
        </script>
        <?php endif; ?>

    <!-- ── CLEANUP ── -->
    <?php elseif ($active_tab === 'cleanup'): ?>

        <!-- Orphaned GPX -->
        <div class="section-head">
            <div>
                <h2>Orphaned GPX Files</h2>
                <p>Files on disk with no matching database record.</p>
            </div>
        </div>
        <div class="card" style="padding:0; overflow:hidden; margin-bottom:var(--sp-8);">
            <?php if (empty($orphaned_gpx)): ?>
                <div class="empty">No orphaned files found.</div>
            <?php else: ?>
            <form method="POST">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th style="width:32px;"><input type="checkbox" id="gpx-all" onchange="document.querySelectorAll('.gpx-cb').forEach(c=>c.checked=this.checked)"></th>
                            <th>Filename</th>
                            <th>Size</th>
                            <th>Modified</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($orphaned_gpx as $f): ?>
                        <tr>
                            <td><input type="checkbox" class="gpx-cb" name="orphaned_files[]" value="<?= htmlspecialchars($f['filename']) ?>"></td>
                            <td class="mono"><?= htmlspecialchars($f['filename']) ?></td>
                            <td class="muted"><?= round($f['size'] / 1024) ?> KB</td>
                            <td class="muted"><?= date('M j, Y', $f['mtime']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <div style="padding:var(--sp-4); border-top:1px solid var(--border);">
                    <button type="submit" name="delete_orphaned_gpx" class="btn btn-danger"
                        onclick="return confirm('Delete selected GPX files? This cannot be undone.')">Delete Selected</button>
                </div>
            </form>
            <?php endif; ?>
        </div>

        <!-- Missing drive times -->
        <div class="section-head">
            <div>
                <h2>Travel Time Coverage</h2>
                <p>Summits with starting point coordinates but no travel time calculated yet.</p>
            </div>
        </div>
        <div class="card" style="padding:0; overflow:hidden;">
            <?php
            $drive_gaps = $db->query("
                SELECT pg.id, pg.name as group_name, COUNT(*) as count
                FROM summits s
                JOIN planning_groups pg ON s.planning_group_id = pg.id
                WHERE s.drive_time_min IS NULL AND s.trailhead_lat IS NOT NULL
                GROUP BY pg.id, pg.name
            ")->fetchAll();
            ?>
            <?php if (empty($drive_gaps)): ?>
                <div class="empty">All starting points have travel times calculated.</div>
            <?php else: ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Dashboard</th>
                        <th>Summits missing travel time</th>
                        <th class="text-right">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($drive_gaps as $g): ?>
                    <tr>
                        <td><?= htmlspecialchars($g['group_name']) ?></td>
                        <td><?= $g['count'] ?></td>
                        <td class="text-right">
                            <form method="POST" class="inline-form">
                                <input type="hidden" name="group_id" value="<?= $g['id'] ?>">
                                <button type="submit" name="clear_drive_times" class="btn btn-sm btn-ghost"
                                    onclick="return confirm('Reset all travel times for this group?')">Reset all travel times</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>

    <!-- ── AWS SERVER ── -->
    <?php elseif ($active_tab === 'server'): ?>

        <?php
        require_once __DIR__ . '/aws_stats_lib.php';
        $aws_rows   = aws_stats_history($db, 30);
        $aws_status = aws_stats_status($db);
        $aws_latest = $aws_rows[0] ?? null;
        $aws_health = function ($failed) {
            if ($failed === null) return ['Unknown', 'var(--ink-3)'];
            return (int)$failed === 0 ? ['Healthy', 'var(--green)'] : ['Failing', 'var(--red)'];
        };
        ?>

        <div class="section-head">
            <div>
                <h2>BRouter AWS Server</h2>
                <p>Checked four times a day (4 AM, 10 AM, 4 PM and 10 PM Pacific). Each value is the 5-minute average AWS reported at that moment.</p>
            </div>
        </div>

        <?php if (($aws_status['ok'] ?? true) === false): ?>
            <div class="msg msg-error">The last check failed: <?= htmlspecialchars($aws_status['error'] ?? 'unknown error') ?></div>
        <?php endif; ?>

        <?php if (!$aws_latest): ?>
            <div class="card">No readings yet. The first one arrives at the next scheduled check.</div>
        <?php else: ?>
            <?php
            [$aws_health_text, $aws_health_color] = $aws_health($aws_latest['status_failed']);
            $aws_tiles = [
                ['CPU', $aws_latest['cpu_pct'] === null ? '-' : number_format((float)$aws_latest['cpu_pct'], 1) . '%', ''],
                ['CPU Credits', $aws_latest['cpu_credit_balance'] === null ? '-' : number_format((float)$aws_latest['cpu_credit_balance']), 'Full at 576'],
                ['Network In', aws_stats_rate($aws_latest['net_in_bps']), ''],
                ['Network Out', aws_stats_rate($aws_latest['net_out_bps']), ''],
                ['Disk Read', aws_stats_rate($aws_latest['disk_read_bps']), ''],
                ['Disk Write', aws_stats_rate($aws_latest['disk_write_bps']), $aws_latest['disk_size_gb'] ? (int)$aws_latest['disk_size_gb'] . ' GB volume' : ''],
            ];
            ?>
            <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(160px,1fr)); gap:var(--sp-3); margin-bottom:var(--sp-3);">
                <div class="stat-card">
                    <div class="stat-num" style="font-size:1.5rem; color:<?= $aws_health_color ?>;"><?= $aws_health_text ?></div>
                    <div class="stat-label">AWS Health Checks</div>
                </div>
                <?php foreach ($aws_tiles as [$aws_label, $aws_value, $aws_note]): ?>
                    <div class="stat-card">
                        <div class="stat-num" style="font-size:1.5rem;"><?= htmlspecialchars($aws_value) ?></div>
                        <div class="stat-label"><?= htmlspecialchars($aws_label) ?></div>
                        <?php if ($aws_note !== ''): ?><div style="font-size:0.7rem; color:var(--ink-3); margin-top:0.25rem;"><?= htmlspecialchars($aws_note) ?></div><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <p style="font-size:0.8rem; color:var(--ink-3); margin-bottom:var(--sp-8);">
                Latest reading taken <?= htmlspecialchars(date('M j, Y g:i A', strtotime($aws_latest['fetched_at']))) ?> Pacific. AWS does not report how full the disk is, only its activity.
            </p>

            <?php
            $aws_la = new DateTimeZone('America/Los_Angeles');
            $aws_points = [];
            foreach (array_reverse($aws_rows) as $aws_row) {
                if ($aws_row['cpu_credit_balance'] === null) continue;
                $aws_when = new DateTime($aws_row['fetched_at'], $aws_la);
                $aws_points[] = [
                    't' => $aws_when->getTimestamp(),
                    'v' => round((float)$aws_row['cpu_credit_balance']),
                    'day' => $aws_when->format('M j'),
                    'label' => $aws_when->format('M j, g:i A'),
                ];
            }
            ?>
            <div class="section-head">
                <div>
                    <h2>CPU Credit Balance</h2>
                    <p>Last 30 days. The server earns 24 credits an hour, spends them when it runs above about 20% CPU, and stops filling at 576.</p>
                </div>
            </div>
            <div class="card" style="padding:var(--sp-4) var(--sp-4) var(--sp-3);">
                <div id="awsCreditChart" style="position:relative; height:240px;"
                     role="img" aria-label="CPU credit balance over the last 30 days; latest <?= $aws_points ? end($aws_points)['v'] : 'unknown' ?> of 576"></div>
                <?php if (count($aws_points) < 2): ?>
                    <p style="font-size:0.75rem; color:var(--ink-3); margin-top:var(--sp-2);">The line fills in as readings arrive, four a day.</p>
                <?php endif; ?>
            </div>
            <script>
            (function () {
                var points = <?= json_encode($aws_points) ?>;
                var box = document.getElementById('awsCreditChart');
                if (!box || !points.length) return;
                var NS = 'http://www.w3.org/2000/svg';
                var FULL = 576, YMAX = 600;
                var css = getComputedStyle(document.documentElement);
                var c = {
                    line: css.getPropertyValue('--accent').trim(),
                    grid: css.getPropertyValue('--border').trim(),
                    axis: css.getPropertyValue('--ink-3').trim(),
                    ink: css.getPropertyValue('--ink').trim(),
                    surface: '#fff'
                };
                var tip = document.createElement('div');
                tip.style.cssText = 'position:absolute; pointer-events:none; display:none; background:var(--surface); border:1px solid var(--border); border-radius:var(--r-md); box-shadow:var(--shadow-md); padding:0.4rem 0.6rem; font-size:0.78rem; white-space:nowrap; z-index:5;';

                function el(name, attrs, parent) {
                    var e = document.createElementNS(NS, name);
                    for (var k in attrs) e.setAttribute(k, attrs[k]);
                    if (parent) parent.appendChild(e);
                    return e;
                }

                function draw() {
                    box.innerHTML = '';
                    tip.style.display = 'none';
                    box.appendChild(tip);
                    var W = box.clientWidth, H = box.clientHeight;
                    var m = {l: 40, r: 12, t: 12, b: 26};
                    var pw = W - m.l - m.r, ph = H - m.t - m.b;
                    var t0 = points[0].t, t1 = points[points.length - 1].t;
                    if (t1 - t0 < 86400) { t0 -= 43200; t1 += 43200; }
                    var x = function (t) { return m.l + (t - t0) / (t1 - t0) * pw; };
                    var y = function (v) { return m.t + ph - v / YMAX * ph; };
                    var svg = el('svg', {width: W, height: H, 'aria-hidden': 'true'}, box);
                    svg.style.fontFamily = 'var(--font-sans)';

                    [0, 100, 200, 300, 400, 500].forEach(function (v) {
                        el('line', {x1: m.l, x2: W - m.r, y1: y(v), y2: y(v), stroke: c.grid, 'stroke-width': 1}, svg);
                        el('text', {x: m.l - 8, y: y(v) + 4, 'text-anchor': 'end', 'font-size': 11, fill: c.axis}, svg).textContent = v;
                    });
                    el('line', {x1: m.l, x2: W - m.r, y1: y(FULL), y2: y(FULL), stroke: c.axis, 'stroke-width': 1, 'stroke-dasharray': '4 4'}, svg);
                    el('text', {x: W - m.r, y: y(FULL) - 5, 'text-anchor': 'end', 'font-size': 11, fill: c.axis}, svg).textContent = 'Full (576)';

                    // Day labels: first reading of each day, thinned to fit.
                    var days = [];
                    points.forEach(function (p, i) { if (i === 0 || p.day !== points[i - 1].day) days.push(p); });
                    var step = Math.max(1, Math.ceil(days.length / Math.max(1, Math.floor(pw / 70))));
                    days.forEach(function (p, i) {
                        if (i % step) return;
                        el('text', {x: x(p.t), y: H - 6, 'text-anchor': 'middle', 'font-size': 11, fill: c.axis}, svg).textContent = p.day;
                    });

                    if (points.length > 1) {
                        el('polyline', {
                            points: points.map(function (p) { return x(p.t) + ',' + y(p.v); }).join(' '),
                            fill: 'none', stroke: c.line, 'stroke-width': 2, 'stroke-linejoin': 'round', 'stroke-linecap': 'round'
                        }, svg);
                    }
                    var last = points[points.length - 1];
                    el('circle', {cx: x(last.t), cy: y(last.v), r: 4, fill: c.line, stroke: c.surface, 'stroke-width': 2}, svg);

                    var cross = el('line', {y1: m.t, y2: m.t + ph, stroke: c.axis, 'stroke-width': 1, visibility: 'hidden'}, svg);
                    var dot = el('circle', {r: 4, fill: c.line, stroke: c.surface, 'stroke-width': 2, visibility: 'hidden'}, svg);
                    var hit = el('rect', {x: m.l, y: 0, width: pw, height: H, fill: 'transparent'}, svg);

                    function show(clientX) {
                        var bx = box.getBoundingClientRect();
                        var mx = clientX - bx.left, best = points[0];
                        points.forEach(function (p) { if (Math.abs(x(p.t) - mx) < Math.abs(x(best.t) - mx)) best = p; });
                        var px = x(best.t), py = y(best.v);
                        cross.setAttribute('x1', px); cross.setAttribute('x2', px); cross.setAttribute('visibility', 'visible');
                        dot.setAttribute('cx', px); dot.setAttribute('cy', py); dot.setAttribute('visibility', 'visible');
                        tip.innerHTML = '<div style="color:var(--ink-3);">' + best.label + '</div><div style="font-weight:600; color:var(--ink);">' + best.v + ' credits</div>';
                        tip.style.display = 'block';
                        var tx = px + 12;
                        if (tx + tip.offsetWidth > W) tx = px - 12 - tip.offsetWidth;
                        tip.style.left = Math.max(0, tx) + 'px';
                        tip.style.top = Math.max(0, py - tip.offsetHeight - 8) + 'px';
                    }
                    function hide() {
                        cross.setAttribute('visibility', 'hidden'); dot.setAttribute('visibility', 'hidden'); tip.style.display = 'none';
                    }
                    hit.addEventListener('mousemove', function (e) { show(e.clientX); });
                    hit.addEventListener('mouseleave', hide);
                    hit.addEventListener('touchstart', function (e) { show(e.touches[0].clientX); }, {passive: true});
                    hit.addEventListener('touchmove', function (e) { show(e.touches[0].clientX); }, {passive: true});
                }

                draw();
                var resizeTimer;
                window.addEventListener('resize', function () { clearTimeout(resizeTimer); resizeTimer = setTimeout(draw, 150); });
            })();
            </script>

            <div class="section-head" style="margin-top:var(--sp-8);">
                <div>
                    <h2>Recent Readings</h2>
                    <p>The last <?= min(12, count($aws_rows)) ?> <?= min(12, count($aws_rows)) === 1 ? 'reading' : 'readings' ?>, newest first.</p>
                </div>
            </div>
            <div class="card" style="padding:0; overflow-x:auto;">
                <table class="data-table">
                    <thead>
                        <tr><th>Taken</th><th>Health</th><th>CPU</th><th>Credits</th><th>Net In</th><th>Net Out</th><th>Disk Read</th><th>Disk Write</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_slice($aws_rows, 0, 12) as $aws_row): ?>
                            <?php [$aws_row_text, $aws_row_color] = $aws_health($aws_row['status_failed']); ?>
                            <tr>
                                <td style="white-space:nowrap;"><?= htmlspecialchars(date('M j, g:i A', strtotime($aws_row['fetched_at']))) ?></td>
                                <td style="color:<?= $aws_row_color ?>; font-weight:600;"><?= $aws_row_text ?></td>
                                <td><?= $aws_row['cpu_pct'] === null ? '-' : number_format((float)$aws_row['cpu_pct'], 1) . '%' ?></td>
                                <td><?= $aws_row['cpu_credit_balance'] === null ? '-' : number_format((float)$aws_row['cpu_credit_balance']) ?></td>
                                <td style="white-space:nowrap;"><?= aws_stats_rate($aws_row['net_in_bps']) ?></td>
                                <td style="white-space:nowrap;"><?= aws_stats_rate($aws_row['net_out_bps']) ?></td>
                                <td style="white-space:nowrap;"><?= aws_stats_rate($aws_row['disk_read_bps']) ?></td>
                                <td style="white-space:nowrap;"><?= aws_stats_rate($aws_row['disk_write_bps']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

    <!-- ── API STATUS ── -->
    <?php elseif ($active_tab === 'api'): ?>

        <?php
        // ── Server-side API tests ────────────────────────────────────────────
        $key = defined('GOOGLE_MAPS_API_KEY') ? GOOGLE_MAPS_API_KEY : '';

        function gm_curl_get($url) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_USERAGENT      => 'SOTAPlanner/1.0',
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch);
            curl_close($ch);
            return ['body' => $body, 'code' => $code, 'err' => $err];
        }

        // Test 1: Geocoding API
        $geo = null; $geo_ok = false; $geo_msg = '';
        if ($key && $key !== 'YOUR_API_KEY_HERE') {
            $r = gm_curl_get("https://maps.googleapis.com/maps/api/geocode/json?" . http_build_query([
                'address' => 'Portland, Oregon, USA',
                'key'     => $key,
            ]));
            if ($r['err']) {
                $geo_msg = "cURL error: " . $r['err'];
            } else {
                $geo = json_decode($r['body'], true);
                if ($geo && $geo['status'] === 'OK') {
                    $geo_ok  = true;
                    $loc     = $geo['results'][0]['geometry']['location'];
                    $geo_msg = "OK: Portland, OR resolved to {$loc['lat']}, {$loc['lng']}";
                } else {
                    $geo_msg = "Status: " . ($geo['status'] ?? 'unknown');
                    if (!empty($geo['error_message'])) $geo_msg .= ": " . $geo['error_message'];
                }
            }
        } else {
            $geo_msg = "API key not configured";
        }

        // Test 2: Distance Matrix API
        $dm = null; $dm_ok = false; $dm_msg = '';
        if ($key && $key !== 'YOUR_API_KEY_HERE') {
            $r = gm_curl_get("https://maps.googleapis.com/maps/api/distancematrix/json?" . http_build_query([
                'origins'      => 'Portland, Oregon, USA',
                'destinations' => '45.3732,-121.6959',   // Mt Hood summit
                'mode'         => 'driving',
                'key'          => $key,
            ]));
            if ($r['err']) {
                $dm_msg = "cURL error: " . $r['err'];
            } else {
                $dm = json_decode($r['body'], true);
                if ($dm && $dm['status'] === 'OK') {
                    $elem = $dm['rows'][0]['elements'][0] ?? [];
                    if (($elem['status'] ?? '') === 'OK') {
                        $dm_ok  = true;
                        $dur    = $elem['duration']['text'] ?? '?';
                        $dist   = $elem['distance']['text'] ?? '?';
                        $dm_msg = "OK: Portland to Mt Hood: $dist, $dur";
                    } else {
                        $dm_msg = "Row status: " . ($elem['status'] ?? 'unknown');
                    }
                } else {
                    $dm_msg = "Status: " . ($dm['status'] ?? 'unknown');
                    if (!empty($dm['error_message'])) $dm_msg .= ": " . $dm['error_message'];
                }
            }
        } else {
            $dm_msg = "API key not configured";
        }
        ?>

        <div class="section-head">
            <div>
                <h2>Google Maps API Diagnostics</h2>
                <p>Live checks for every Maps API used by SOTA Planner. Server-side tests run on page load; browser test runs in your browser tab.</p>
            </div>
            <a href="https://console.cloud.google.com/apis/credentials" target="_blank" class="btn btn-ghost btn-sm">Google Cloud Console →</a>
        </div>

        <!-- API Key cards -->
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:var(--sp-4); margin-bottom:var(--sp-4);">
            <div class="card">
                <div style="font-size:0.75rem; font-weight:600; color:var(--ink-3); text-transform:uppercase; letter-spacing:0.06em; margin-bottom:0.4rem;">Server Key (Geocoding + Distance Matrix)</div>
                <?php if ($key && $key !== 'YOUR_API_KEY_HERE'): ?>
                    <div class="mono" style="font-size:0.9rem; color:var(--ink-2);"><?= htmlspecialchars(substr($key, 0, 8)) ?>...<?= htmlspecialchars(substr($key, -6)) ?></div>
                    <div style="font-size:0.78rem; color:var(--ink-3); margin-top:0.4rem;">Application restrictions: None &nbsp;·&nbsp; API restrictions: Geocoding + Distance Matrix</div>
                <?php else: ?>
                    <div style="color:var(--red);">Not configured</div>
                <?php endif; ?>
            </div>
            <div class="card">
                <div style="font-size:0.75rem; font-weight:600; color:var(--ink-3); text-transform:uppercase; letter-spacing:0.06em; margin-bottom:0.4rem;">Browser Key (Maps JavaScript API)</div>
                <?php $bkey = defined('GOOGLE_MAPS_BROWSER_KEY') ? GOOGLE_MAPS_BROWSER_KEY : ''; ?>
                <?php if ($bkey): ?>
                    <div class="mono" style="font-size:0.9rem; color:var(--ink-2);"><?= htmlspecialchars(substr($bkey, 0, 8)) ?>...<?= htmlspecialchars(substr($bkey, -6)) ?></div>
                    <div style="font-size:0.78rem; color:var(--ink-3); margin-top:0.4rem;">Application restrictions: HTTP referrers (3 domains) &nbsp;·&nbsp; API restrictions: Maps JS only</div>
                <?php else: ?>
                    <div style="color:var(--red);">Not configured: add GOOGLE_MAPS_BROWSER_KEY to sotaplanner_secrets.php</div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Server-side test results -->
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:var(--sp-4); margin-bottom:var(--sp-4);">

            <div class="card">
                <div style="display:flex; align-items:center; gap:0.5rem; margin-bottom:0.5rem;">
                    <span style="font-size:1.25rem;"><?= $geo_ok ? '✅' : '❌' ?></span>
                    <div style="font-weight:600;">Geocoding API</div>
                    <span style="margin-left:auto; font-size:0.72rem; font-weight:600; color:<?= $geo_ok ? 'var(--green)' : 'var(--red)' ?>; text-transform:uppercase; letter-spacing:0.05em;"><?= $geo_ok ? 'PASS' : 'FAIL' ?></span>
                </div>
                <div style="font-size:0.82rem; color:var(--ink-2); line-height:1.5;"><?= htmlspecialchars($geo_msg) ?></div>
                <div style="font-size:0.75rem; color:var(--ink-3); margin-top:0.5rem;">Used for: converting starting addresses to lat/lng</div>
            </div>

            <div class="card">
                <div style="display:flex; align-items:center; gap:0.5rem; margin-bottom:0.5rem;">
                    <span style="font-size:1.25rem;"><?= $dm_ok ? '✅' : '❌' ?></span>
                    <div style="font-weight:600;">Distance Matrix API</div>
                    <span style="margin-left:auto; font-size:0.72rem; font-weight:600; color:<?= $dm_ok ? 'var(--green)' : 'var(--red)' ?>; text-transform:uppercase; letter-spacing:0.05em;"><?= $dm_ok ? 'PASS' : 'FAIL' ?></span>
                </div>
                <div style="font-size:0.82rem; color:var(--ink-2); line-height:1.5;"><?= htmlspecialchars($dm_msg) ?></div>
                <div style="font-size:0.75rem; color:var(--ink-3); margin-top:0.5rem;">Used for: travel time from home to starting point</div>
            </div>

        </div>

        <!-- Browser / JS API test -->
        <div class="card" style="margin-bottom:var(--sp-4);">
            <div style="display:flex; align-items:center; gap:0.5rem; margin-bottom:0.75rem;">
                <div style="font-weight:600;">Maps JavaScript API</div>
                <span id="js-status-badge" style="margin-left:auto; font-size:0.72rem; font-weight:600; color:var(--ink-3); text-transform:uppercase; letter-spacing:0.05em;">LOADING…</span>
            </div>
            <div id="js-status-msg" style="font-size:0.82rem; color:var(--ink-2); margin-bottom:0.75rem;">Initialising map, watch for auth errors below.</div>
            <div id="map-test-container" style="width:100%; height:220px; border-radius:var(--r-md); overflow:hidden; background:var(--bg-2); border:1px solid var(--border);">
                <div id="map-test" style="width:100%; height:100%;"></div>
            </div>
            <div style="font-size:0.75rem; color:var(--ink-3); margin-top:0.5rem;">
                Used for: interactive maps on summit detail and activation invite pages &nbsp;·&nbsp;
                Referrer restrictions must allow <code>*.sotaplanner.com/*</code> and <code>*.ki6cr.com/*</code>
            </div>
        </div>

        <!-- Troubleshooting checklist -->
        <div class="card">
            <div style="font-weight:600; margin-bottom:0.75rem;">Common failure causes &amp; fixes</div>
            <table style="width:100%; font-size:0.83rem; border-collapse:collapse;">
                <tbody>
                    <tr style="border-bottom:1px solid var(--border);">
                        <td style="padding:0.55rem 0.5rem 0.55rem 0; width:50%; font-weight:500;">Geocoding or Distance Matrix fails with <code>REQUEST_DENIED</code></td>
                        <td style="padding:0.55rem 0; color:var(--ink-2);">Billing not enabled, or those APIs not activated in Google Cloud. <a href="https://console.cloud.google.com/apis/library" target="_blank" style="color:var(--accent);">Enable APIs →</a></td>
                    </tr>
                    <tr style="border-bottom:1px solid var(--border);">
                        <td style="padding:0.55rem 0.5rem 0.55rem 0; font-weight:500;">JS map shows "This page can't load Google Maps correctly"</td>
                        <td style="padding:0.55rem 0; color:var(--ink-2);">The key's HTTP referrer allowlist is missing the site domains. Add <code>*.sotaplanner.com/*</code> and <code>*.ki6cr.com/*</code> in the key's "Application restrictions." <a href="https://console.cloud.google.com/apis/credentials" target="_blank" style="color:var(--accent);">Edit key →</a></td>
                    </tr>
                    <tr style="border-bottom:1px solid var(--border);">
                        <td style="padding:0.55rem 0.5rem 0.55rem 0; font-weight:500;">Maps JS API works here (admin_mode) but not on other pages</td>
                        <td style="padding:0.55rem 0; color:var(--ink-2);">This admin page loads the map from the server domain. Other pages may be blocked if the referrer allowlist doesn't include all domains.</td>
                    </tr>
                    <tr>
                        <td style="padding:0.55rem 0.5rem 0.55rem 0; font-weight:500;">Everything was working, then suddenly stopped</td>
                        <td style="padding:0.55rem 0; color:var(--ink-2);">Most common cause: billing lapsed, quota exceeded, or Google auto-rotated / revoked the key. Check <a href="https://console.cloud.google.com/billing" target="_blank" style="color:var(--accent);">Billing →</a> and <a href="https://console.cloud.google.com/apis/dashboard" target="_blank" style="color:var(--accent);">API dashboard →</a> for errors.</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <script>
        var mapPassed = false;

        function setJsFail(msg) {
            if (mapPassed) return;
            document.getElementById('js-status-badge').textContent = 'FAIL';
            document.getElementById('js-status-badge').style.color = 'var(--red)';
            document.getElementById('js-status-msg').textContent = '❌ ' + msg;
            document.getElementById('js-status-msg').style.color = 'var(--red)';
            document.getElementById('map-test-container').style.background = 'var(--red-bg)';
        }

        window.gm_authfailure = function() {
            setJsFail('Auth failure: the Maps JavaScript API rejected the key. ' +
                'Likely a referrer restriction blocking this domain, billing disabled, ' +
                'or the Maps JS API is not enabled for this key.');
        };

        function initMap() {
            try {
                var map = new google.maps.Map(document.getElementById('map-test'), {
                    center: { lat: 45.37, lng: -121.70 },
                    zoom: 9,
                    mapTypeId: 'terrain',
                    disableDefaultUI: true,
                    gestureHandling: 'none',
                });
                // Only mark PASS when tiles actually load, not just when the Map object is created
                google.maps.event.addListenerOnce(map, 'tilesloaded', function() {
                    mapPassed = true;
                    document.getElementById('js-status-badge').textContent = 'PASS';
                    document.getElementById('js-status-badge').style.color = 'var(--green)';
                    document.getElementById('js-status-msg').textContent =
                        '✅ Maps JavaScript API loaded successfully, tiles rendered.';
                    document.getElementById('js-status-msg').style.color = 'var(--green)';
                });
                // Timeout fallback, if tiles never load, something failed silently
                setTimeout(function() {
                    if (!mapPassed) {
                        setJsFail('Map tiles never loaded (timed out after 8 s). ' +
                            'This usually means a referrer restriction or billing issue.');
                    }
                }, 8000);
            } catch(e) {
                setJsFail('JS error: ' + e.message);
            }
        }
        </script>
        <script src="https://maps.googleapis.com/maps/api/js?key=<?= htmlspecialchars(defined('GOOGLE_MAPS_BROWSER_KEY') ? GOOGLE_MAPS_BROWSER_KEY : GOOGLE_MAPS_API_KEY) ?>&callback=initMap&loading=async"
                async defer
                onerror="document.getElementById('js-status-badge').textContent='ERROR';document.getElementById('js-status-msg').textContent='❌ Script failed to load: check network or API key.';">
        </script>

    <?php endif; ?>

</div><!-- /page -->

<footer style="text-align:center; padding:1.5rem 1rem; color:var(--ink-4); font-size:0.78rem;">
    SOTA Planner &nbsp;·&nbsp; <a href="changelog.php" style="color:var(--ink-4); text-decoration:none;">v<?= APP_VERSION ?></a>
    &nbsp;·&nbsp; <a href="about.php#credits" style="color:var(--ink-4); text-decoration:none;">Credits</a> &nbsp;·&nbsp; <a href="https://sotaplanner.com" style="color:var(--ink-4); text-decoration:none;">sotaplanner.com</a>
</footer>

<script>
document.querySelectorAll('.js-add-member-form').forEach(function(form) {
    form.addEventListener('submit', function(e) {
        e.preventDefault();
        var groupId    = form.dataset.groupId;
        var input      = form.querySelector('input[name="new_callsign"]');
        var button     = form.querySelector('button[name="add_member_to_group"]');
        var statusEl   = form.querySelector('.add-member-status');
        var callsign   = (input.value || '').trim();

        if (!callsign) return;

        button.disabled = true;
        statusEl.textContent = '';
        statusEl.style.color = '';

        fetch('admin_mode_add_member.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'group_id=' + encodeURIComponent(groupId) + '&new_callsign=' + encodeURIComponent(callsign)
        })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            button.disabled = false;
            if (!data.ok) {
                statusEl.textContent = data.error || 'Error adding member.';
                statusEl.style.color = 'var(--red)';
                return;
            }
            statusEl.textContent = data.already_member ? 'Already a member' : 'Added';
            statusEl.style.color = 'var(--green)';
            input.value = '';

            if (!data.already_member) {
                var badges = document.getElementById('members-' + groupId);
                if (badges) {
                    var span = document.createElement('span');
                    span.className = 'badge badge-member';
                    span.textContent = data.callsign;
                    badges.appendChild(span);
                }
                var countEl = document.getElementById('member-count-' + groupId);
                if (countEl) {
                    countEl.textContent = data.member_count + ' member' + (data.member_count != 1 ? 's' : '');
                }
            }

            setTimeout(function() { statusEl.textContent = ''; }, 3000);
        })
        .catch(function() {
            button.disabled = false;
            statusEl.textContent = 'Network error.';
            statusEl.style.color = 'var(--red)';
        });
    });
});
</script>
</body>
</html>
