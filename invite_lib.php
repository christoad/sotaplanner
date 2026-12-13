<?php
/**
 * Activation invite links (privacy fix, 2026-12-01).
 *
 * Invites used to be opened by their row number (activation_invite.php?id=57), so anyone could
 * step through the numbers and see who was going where and when, plus any live tracking link.
 * Every invite now has a random share_token and the public link is activation_invite.php?t=<token>.
 *
 * Old ?id= links (Chris's choice): rows created before this change have legacy_id_link = 1 and
 * their ?id= link keeps working for guests until the activation date. Rows created by the new
 * code set legacy_id_link = 0, so a number never opens them. Dashboard members who open any
 * ?id= link are sent on to the token link.
 *
 * Columns added by db_migrate_invite_token.php: share_token CHAR(32) NULL UNIQUE,
 * legacy_id_link TINYINT(1) NOT NULL DEFAULT 1 (default 1 so rows that older code inserts
 * before this ships still count as old links).
 */

/** New random token (32 hex characters). */
function invite_new_token() {
    return bin2hex(random_bytes(16));
}

/** New route token: 8 lowercase letters and digits (36^8, about 2.8 trillion). Routes are not sensitive, so short links win. */
function multi_new_token() {
    $abc = 'abcdefghijklmnopqrstuvwxyz0123456789';
    $t = '';
    for ($i = 0; $i < 8; $i++) $t .= $abc[random_int(0, 35)];
    return $t;
}

/** The invite's (or, with $table = 'multi_activations', the route's) token, created on first use for older rows. Null if the column is missing. */
function invite_token($db, $pa_id, $table = 'planned_activations') {
    $table = $table === 'multi_activations' ? 'multi_activations' : 'planned_activations';
    try {
        $st = $db->prepare("SELECT share_token FROM $table WHERE id = ?");
        $st->execute([(int)$pa_id]);
        $tok = $st->fetchColumn();
        if ($tok === false) return null;           // no such invite
        if ($tok) return $tok;
        for ($i = 0; $i < 3; $i++) {
            $tok = $table === 'multi_activations' ? multi_new_token() : invite_new_token();
            try {
                $up = $db->prepare("UPDATE $table SET share_token = ? WHERE id = ? AND share_token IS NULL");
                $up->execute([$tok, (int)$pa_id]);
                if ($up->rowCount() === 1) return $tok;
                // Someone else set it at the same moment: read theirs
                $st->execute([(int)$pa_id]);
                $other = $st->fetchColumn();
                if ($other) return $other;
            } catch (PDOException $e) { /* duplicate token, try again */ }
        }
    } catch (PDOException $e) { /* column not created yet */ }
    return null;
}

/** Base URL of this copy of the site (production root or a staging folder), no trailing slash. */
function invite_site_base() {
    $scheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'sotaplanner.com') . $dir;
}

/** Full public invite URL. $peak_slug is cosmetic (shows the summit in the link). */
function invite_url($db, $pa_id, $peak_slug = '') {
    $tok = invite_token($db, $pa_id);
    $q = $tok ? 't=' . $tok : 'id=' . (int)$pa_id;
    if ($peak_slug !== '') $q .= '&peak=' . rawurlencode($peak_slug);
    return invite_site_base() . '/activation_invite.php?' . $q;
}

/** Relative calendar (.ics) link for an invite. */
function invite_ics_href($db, $pa_id) {
    $tok = invite_token($db, $pa_id);
    return 'activation_ics.php?' . ($tok ? 't=' . $tok : 'id=' . (int)$pa_id);
}

/**
 * Work out which invite this request may open, from ?t= or ?id=.
 * Returns the planned_activations id, or ['error' => 'not_found' | 'replaced'].
 * $page is the script name to redirect members to ('activation_invite.php' or 'activation_ics.php').
 */
function invite_resolve($db, $page = 'activation_invite.php') {
    $t = isset($_GET['t']) ? strtolower(trim((string)$_GET['t'])) : '';
    if ($t !== '') {
        if (!preg_match('/^[0-9a-f]{32}$/', $t)) return ['error' => 'not_found'];
        try {
            $st = $db->prepare("SELECT id FROM planned_activations WHERE share_token = ?");
            $st->execute([$t]);
            $id = $st->fetchColumn();
        } catch (PDOException $e) { $id = false; }
        return $id ? (int)$id : ['error' => 'not_found'];
    }

    if (!isset($_GET['id'])) return ['error' => 'not_found'];
    $pa_id = (int)$_GET['id'];

    try {
        $st = $db->prepare("SELECT pa.id, pa.planned_date, pa.legacy_id_link, s.planning_group_id
                            FROM planned_activations pa JOIN summits s ON s.id = pa.summit_id
                            WHERE pa.id = ?");
        $st->execute([$pa_id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return $pa_id;   // columns not created yet: behave as before
    }
    if (!$row) return ['error' => 'not_found'];

    // Dashboard members are moved on to the private link
    if (session_status() === PHP_SESSION_NONE) @session_start();
    $member = userCanAccessSummit($db, ['planning_group_id' => $row['planning_group_id']]);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if ($member) {
        $tok = invite_token($db, $pa_id);
        if ($tok) {
            $q = $_GET;
            unset($q['id']);
            $q = array_merge(['t' => $tok], $q);
            header('Location: ' . $page . '?' . http_build_query($q), true, 302);
            exit;
        }
        return $pa_id;
    }

    // Guests: old links keep working until the activation date, then only the private link does
    if ((int)$row['legacy_id_link'] === 1 && $row['planned_date'] >= date('Y-m-d')) return $pa_id;
    return ['error' => 'replaced'];
}

/*
 * Multi-Activate share links (2026-12-12), same scheme as invites: multi_activate.php?t=<token>.
 * Routes saved before this have legacy_id_link = 1 and their ?id= link keeps opening for anyone.
 * Newer routes open by ?id= only for their dashboard's members (and Admin Mode).
 * Columns added by db_migrate_multi_token.php; until it runs, every route behaves as an old one.
 */

/** Query string that opens a route: 't=<token>', or 'id=N' if tokens are not available yet. */
function multi_share_query($db, $multi_id) {
    $tok = invite_token($db, $multi_id, 'multi_activations');
    return $tok ? 't=' . $tok : 'id=' . (int)$multi_id;
}

/** Call right after inserting a route: its number alone will not open it for guests. */
function multi_share_mark_new($db, $multi_id) {
    try {
        $db->prepare("UPDATE multi_activations SET legacy_id_link = 0 WHERE id = ?")->execute([(int)$multi_id]);
    } catch (PDOException $e) { /* column not created yet */ }
}

/** The multi_activations row this request may open from ?t= or ?id=, or null. Needs the session started. */
function multi_share_resolve($db) {
    $t = strtolower(trim((string)($_GET['t'] ?? '')));
    if ($t !== '') {
        if (!preg_match('/^[0-9a-z]{8}$/', $t)) return null;
        try {
            $st = $db->prepare("SELECT * FROM multi_activations WHERE share_token = ?");
            $st->execute([$t]);
        } catch (PDOException $e) { return null; }
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    $st = $db->prepare("SELECT * FROM multi_activations WHERE id = ?");
    $st->execute([(int)($_GET['id'] ?? 0)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    if ((int)($row['legacy_id_link'] ?? 1) === 1) return $row;
    return userCanAccessSummit($db, ['planning_group_id' => $row['planning_group_id']]) ? $row : null;
}

/** Simple page for an invite (or, with $kind 'route', a Multi-Activate route) that cannot be opened. */
function invite_error_page($kind) {
    http_response_code(404);
    $pages = [
        'replaced'  => ['This invite link has been replaced', 'Invitation pages now use private links. Ask the person who invited you for the new link.'],
        'not_found' => ['Invitation not found', 'This invitation does not exist or has been removed. Check the link with the person who sent it.'],
        // Usually a link copied from a member's address bar: new routes open by number only for their dashboard
        'route'     => ['This route can\'t be opened', 'It may have been removed, or this link only works for the route\'s own dashboard. Ask the person who shared it to send the link from the Share Link button on the route page.'],
    ];
    [$title, $msg] = $pages[$kind] ?? $pages['not_found'];
    ?><!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?= htmlspecialchars($title) ?> | SOTAplanner</title>
<link href="assets/fonts/fonts.css" rel="stylesheet">
<style>
body{font-family:'DM Sans',system-ui,sans-serif;text-align:center;padding:4rem 1.25rem 0;background:#F7F6F3;color:#1C1B19;margin:0;}
h1{font-size:1.5rem;font-weight:600;margin:1rem 0 0.75rem;}
p{color:#4A4844;max-width:32rem;margin:0 auto 1rem;line-height:1.5;}
a{color:#1C1B19;}
</style>
</head>
<body>
<img src="sota-planner-logo.svg?v=20261208" width="56" height="56" alt="SOTAplanner">
<h1><?= htmlspecialchars($title) ?></h1>
<p><?= htmlspecialchars($msg) ?></p>
<p><a href="index.php">Go to SOTAplanner</a></p>
<?php if (function_exists('site_footer')) site_footer(); ?>
</body>
</html>
<?php
    exit;
}
