<?php
// Beta Features: what beta testers can try early and the test cases we'd like them to run.
// Content lives in beta_features_list.php. Only testers and Admin Mode can open this page.
// Testers send feedback from the form under each feature (table beta_feedback, see beta_lib.php);
// Admin Mode sees every message in the inbox at the top (#inbox), which marks them read.
require_once 'config.php';
session_start();
requireLogin();

$current_user = getCurrentCallsign();
if (!canSeeBeta()) {
    header('Location: index.php');
    exit;
}
// Feedback is always filed under the real person, also while Admin Mode views the site as a tester
$author   = $_SESSION['_admin_mode_real_callsign'] ?? $current_user;
$is_admin = isAdminMode();
session_write_close();

$db = getDbConnection();
$features = require __DIR__ . '/beta_features_list.php';
$testing  = array_values(array_filter($features, fn($f) => ($f['status'] ?? '') === 'testing'));
$next     = array_values(array_filter($features, fn($f) => ($f['status'] ?? '') === 'next'));
$h = fn($s) => htmlspecialchars((string)$s);
$by_key = [];
foreach ($features as $f) $by_key[$f['key']] = $f;

// ── Send feedback (POST, then back to the same spot on the page) ──
$fb_error = null; $fb_error_key = null; $fb_old = [];
$fb_table_ok = true;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fb_message'])) {
    $key = (string)($_POST['fb_feature'] ?? 'general');
    if ($key !== 'general' && !isset($by_key[$key])) $key = 'general';
    try {
        [$ok, $err] = betaFeedbackAdd($db, $author, $key === 'general' ? null : $key, $_POST['fb_case'] ?? null,
                                      $_POST['fb_message'] ?? '', $_POST['fb_page'] ?? null);
    } catch (Exception $e) {
        $ok = false; $err = 'Feedback could not be saved right now. Please reply to the beta email instead.';
    }
    if ($ok) {
        header('Location: beta.php?sent=' . urlencode($key) . '#fb-' . $key);
        exit;
    }
    $fb_error = $err; $fb_error_key = $key;
    $fb_old = ['message' => (string)($_POST['fb_message'] ?? ''), 'case' => (string)($_POST['fb_case'] ?? ''), 'page' => (string)($_POST['fb_page'] ?? '')];
}
// ── Edit or delete one of your own messages (to clarify or take it back) ──
$fb_edit_error = null; $fb_edit_id = 0; $fb_edit_old = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fb_delete_id'])) {
    try { betaFeedbackDelete($db, $author, (int)$_POST['fb_delete_id']); } catch (Exception $e) {}
    header('Location: beta.php?fb_done=deleted#fb-mine');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fb_edit_id'])) {
    $fb_edit_id = (int)$_POST['fb_edit_id'];
    try {
        [$ok, $err] = betaFeedbackEdit($db, $author, $fb_edit_id, $_POST['fb_edit_message'] ?? '');
    } catch (Exception $e) {
        $ok = false; $err = 'Your change could not be saved right now. Please try again later.';
    }
    if ($ok) {
        header('Location: beta.php?fb_done=edited#fb-mine');
        exit;
    }
    $fb_edit_error = $err; $fb_edit_old = (string)($_POST['fb_edit_message'] ?? '');
}
$fb_done = in_array($_GET['fb_done'] ?? '', ['edited', 'deleted'], true) ? $_GET['fb_done'] : '';
$fb_sent = preg_replace('/[^a-z0-9_]/', '', (string)($_GET['sent'] ?? ''));
// Where the tester came from (the GPX editor link passes the summit), stored with the message
$fb_ctx = $fb_old['page'] ?? mb_substr(trim((string)($_GET['ctx'] ?? '')), 0, 200);

// The tester's own messages (newest first)
$my_feedback = [];
try {
    $st = $db->prepare("SELECT * FROM beta_feedback WHERE callsign = ? AND archived_at IS NULL ORDER BY created_at DESC, id DESC LIMIT 30");
    $st->execute([$author]);
    $my_feedback = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) { $fb_table_ok = false; }

// Admin Mode inbox: everything, newest first; opening the page marks it read
$inbox = []; $inbox_archived = []; $inbox_new = 0; $inbox_people = 0;
if ($is_admin && $fb_table_ok) {
    $all = $db->query("SELECT f.*, b.email FROM beta_feedback f LEFT JOIN beta_testers b ON b.callsign = f.callsign
                       ORDER BY f.created_at DESC, f.id DESC LIMIT 1000")->fetchAll(PDO::FETCH_ASSOC);
    $inbox          = array_values(array_filter($all, fn($r) => empty($r['archived_at'])));
    $inbox_archived = array_values(array_filter($all, fn($r) => !empty($r['archived_at'])));
    $inbox_new = count(array_filter($inbox, fn($r) => $r['read_at'] === null));
    $inbox_people = count(array_unique(array_column($inbox, 'callsign')));
    if ($inbox_new) {
        $max_id = max(array_map('intval', array_column($inbox, 'id')));
        $db->prepare("UPDATE beta_feedback SET read_at = NOW() WHERE read_at IS NULL AND id <= ?")->execute([$max_id]);
    }
}

/** "GPX editor · Test case 2: Draw a track" for one message */
$fb_about = function ($r) use ($by_key) {
    $f = $r['feature_key'] ? ($by_key[$r['feature_key']] ?? null) : null;
    $s = $f ? $f['name'] : ($r['feature_key'] ? $r['feature_key'] : 'General');
    if ($r['test_case']) {
        $c = $f['cases'][(int)$r['test_case'] - 1] ?? null;
        $s .= ' · Test case ' . (int)$r['test_case'] . ($c ? ': ' . $c['title'] : '');
    }
    return $s;
};

/** The feedback form for one feature ('general' for the catch-all box) */
$fb_form = function ($key, $cases) use ($h, $fb_error, $fb_error_key, $fb_old, $fb_sent, $fb_ctx, $fb_table_ok) {
    $mine = $fb_error_key === $key;
    ob_start(); ?>
    <div class="fb" id="fb-<?= $h($key) ?>">
      <?php if ($fb_sent === $key): ?>
        <div class="fb-sent">Thanks, your feedback was sent to Chris. Send more any time. To add to it or fix it, use Edit under <a href="#fb-mine">Feedback you've sent</a>.</div>
      <?php endif; ?>
      <?php if ($mine && $fb_error): ?>
        <div class="fb-error"><?= $h($fb_error) ?></div>
      <?php endif; ?>
      <?php if (!$fb_table_ok): ?>
        <p class="fb-hint">The feedback form is not switched on yet. Please reply to the beta email for now.</p>
      <?php else: ?>
      <form method="POST" action="beta.php#fb-<?= $h($key) ?>">
        <input type="hidden" name="fb_feature" value="<?= $h($key) ?>">
        <input type="hidden" name="fb_page" value="<?= $h($fb_ctx) ?>">
        <?php if ($cases): ?>
          <label class="fb-label" for="fb-case-<?= $h($key) ?>">About</label>
          <select class="fb-input" name="fb_case" id="fb-case-<?= $h($key) ?>">
            <option value="">The feature in general</option>
            <?php foreach ($cases as $i => $c): ?>
              <option value="<?= $i + 1 ?>" <?= $mine && (string)($i + 1) === ($fb_old['case'] ?? '') ? 'selected' : '' ?>>Test case <?= $i + 1 ?>: <?= $h($c['title']) ?></option>
            <?php endforeach; ?>
          </select>
        <?php endif; ?>
        <label class="fb-label" for="fb-msg-<?= $h($key) ?>">Your feedback</label>
        <textarea class="fb-input fb-msg" name="fb_message" id="fb-msg-<?= $h($key) ?>" rows="4" maxlength="<?= BETA_FEEDBACK_MAX_LEN ?>" required
                  placeholder="What did you try, what happened, and what did you expect? Ideas are welcome too."><?= $mine ? $h($fb_old['message'] ?? '') : '' ?></textarea>
        <div class="fb-foot">
          <span class="fb-count" data-max="<?= BETA_FEEDBACK_MAX_LEN ?>"></span>
          <button type="submit" class="btn btn-send">Send feedback</button>
        </div>
      </form>
      <?php endif; ?>
    </div>
    <?php return ob_get_clean();
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Beta Features | SOTA Planner</title>
  <link href="assets/fonts/fonts.css" rel="stylesheet">
  <style>
    :root {
      --bg:            #F7F6F3;
      --bg-2:          #EFEDE8;
      --bg-3:          #E5E2DA;
      --ink:           #1C1B19;
      --ink-2:         #4A4844;
      --ink-3:         #6B6964;
      --ink-4:         #73706B;
      --accent:        oklch(52% 0.13 50);
      --accent-2:      oklch(44% 0.13 50);
      --accent-bg:     oklch(96% 0.04 65);
      --accent-border: oklch(84% 0.08 65);
      --green:         oklch(52% 0.13 155);
      --green-bg:      oklch(95% 0.04 155);
      --blue:          oklch(52% 0.12 240);
      --blue-bg:       oklch(95% 0.04 240);
      --surface:       #FFFFFF;
      --border:        #E5E2DA;
      --border-2:      #D4D0C8;
      --font-sans:     'DM Sans', system-ui, sans-serif;
      --font-mono:     'DM Mono', 'Courier New', monospace;
      --r-sm: 4px; --r-md: 8px; --r-lg: 12px;
      --shadow-sm: 0 1px 3px rgba(28,27,25,0.07), 0 1px 2px rgba(28,27,25,0.05);
    }
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    html { font-size: 16px; -webkit-font-smoothing: antialiased; }
    body { font-family: var(--font-sans); background: var(--bg); color: var(--ink); line-height: 1.5; min-height: 100vh; }
    a { color: var(--accent-2); }

    .topbar {
      background: var(--surface); border-bottom: 1px solid var(--border);
      height: 56px; display: flex; align-items: center;
      padding: 0 2rem; gap: 1rem; position: sticky; top: 0; z-index: 100;
    }
    .topbar-logo {
      display: flex; align-items: center; gap: 0.75rem;
      text-decoration: none; color: var(--ink);
      font-weight: 600; font-size: 0.95rem; letter-spacing: -0.01em; flex-shrink: 0;
    }
    .topbar-logo:hover { color: var(--ink); }
    .topbar-logo .logo-mark { width: 32px; height: 32px; flex-shrink: 0; }
    .topbar-divider { width: 1px; height: 20px; background: var(--border); flex-shrink: 0; }
    .topbar-nav { display: flex; align-items: center; gap: 0.25rem; }
    .topbar-nav a {
      color: var(--ink-3); font-size: 0.875rem; font-weight: 500;
      padding: 0.5rem 0.75rem; border-radius: var(--r-sm);
      transition: color 0.15s, background 0.15s; text-decoration: none;
    }
    .topbar-nav a:hover { color: var(--ink); background: var(--bg-2); }
    .topbar-right { display: flex; align-items: center; gap: 0.75rem; margin-left: auto; flex-shrink: 0; }
    .user-chip {
      position: relative; display: flex; align-items: center; gap: 0.35rem;
      cursor: pointer; padding: 0.25rem 0.6rem; border-radius: var(--r-sm);
      font-size: 0.8rem; font-weight: 600; color: var(--ink-2);
      border: 1px solid var(--border); background: var(--bg); user-select: none;
    }
    .user-chip:hover { background: var(--bg-2); }
    .user-chip-chevron { transition: transform 0.15s; }
    .user-chip.open .user-chip-chevron { transform: rotate(180deg); }
    .user-dropdown {
      display: none; position: absolute; top: calc(100% + 6px); right: 0;
      background: #fff; border: 1px solid var(--border); border-radius: var(--r-sm);
      box-shadow: 0 4px 16px rgba(0,0,0,0.10); min-width: 130px; overflow: hidden; z-index: 200;
    }
    .user-chip.open .user-dropdown { display: block; }
    .user-dropdown a {
      display: block; padding: 0.6rem 1rem;
      font-size: 0.82rem; font-weight: 500; color: var(--ink-2); text-decoration: none;
    }
    .user-dropdown a:hover { background: var(--bg-2); color: var(--ink); }

    .page { padding: 2rem; max-width: 760px; margin: 0 auto; }
    .page-header { margin-bottom: 1.5rem; }
    .page-header h1 { font-size: 1.375rem; font-weight: 600; letter-spacing: -0.02em; margin-bottom: 0.25rem; }
    .page-header p  { font-size: 0.9rem; color: var(--ink-2); max-width: 600px; }

    .section-label {
      font-size: 0.72rem; font-weight: 700; text-transform: uppercase;
      letter-spacing: 0.08em; color: var(--ink-3); margin: 2rem 0 0.75rem;
    }

    .card {
      background: var(--surface); border: 1px solid var(--border);
      border-radius: var(--r-lg); box-shadow: var(--shadow-sm);
      padding: 1.25rem 1.5rem; margin-bottom: 1rem;
    }
    .card-info { background: var(--blue-bg); border-color: oklch(85% 0.06 240); box-shadow: none; }
    .card-info h2 { font-size: 0.95rem; font-weight: 600; color: var(--blue); margin-bottom: 0.4rem; }
    .card-info ul { padding-left: 1.1rem; font-size: 0.86rem; color: var(--ink-2); }
    .card-info li { margin: 0.2rem 0; }

    .feat-head { display: flex; align-items: center; gap: 0.6rem; flex-wrap: wrap; margin-bottom: 0.4rem; }
    .feat-head h2 { font-size: 1.1rem; font-weight: 600; letter-spacing: -0.01em; }
    .tag {
      display: inline-block; font-size: 0.62rem; font-weight: 700; border-radius: var(--r-sm);
      padding: 0.12rem 0.4rem; text-transform: uppercase; letter-spacing: 0.08em; white-space: nowrap;
    }
    .tag-beta { background: var(--blue); color: #fff; }
    .tag-next { background: var(--bg-3); color: var(--ink-3); }
    .feat-since { font-size: 0.78rem; color: var(--ink-3); }
    .feat-summary { font-size: 0.9rem; color: var(--ink-2); }

    .btn {
      display: inline-flex; align-items: center; justify-content: center; gap: 0.5rem;
      height: 34px; padding: 0 1rem; border-radius: var(--r-md);
      background: var(--ink); color: #fff; font-family: var(--font-sans);
      font-size: 0.85rem; font-weight: 500; text-decoration: none; margin-top: 0.9rem;
    }
    .btn:hover { background: var(--ink-2); color: #fff; }

    .sub-label { font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: var(--ink-3); margin: 1.25rem 0 0.5rem; }
    .focus-list { padding-left: 1.1rem; font-size: 0.88rem; color: var(--ink-2); }
    .focus-list li { margin: 0.2rem 0; }

    .case { border: 1px solid var(--border); border-radius: var(--r-md); margin-bottom: 0.6rem; background: var(--bg); }
    .case summary {
      list-style: none; cursor: pointer; display: flex; align-items: center; gap: 0.65rem;
      padding: 0.7rem 0.9rem; font-size: 0.9rem; font-weight: 600;
    }
    .case summary::-webkit-details-marker { display: none; }
    .case-num {
      flex-shrink: 0; width: 1.6rem; height: 1.6rem; border-radius: 50%;
      display: inline-flex; align-items: center; justify-content: center;
      background: var(--surface); border: 1px solid var(--border-2);
      font-family: var(--font-mono); font-size: 0.72rem; color: var(--ink-2);
    }
    .case-title { flex: 1; }
    .case-chevron { flex-shrink: 0; color: var(--ink-3); transition: transform 0.15s; }
    .case[open] .case-chevron { transform: rotate(180deg); }
    .case.done .case-num { background: var(--green); border-color: var(--green); color: #fff; }
    .case.done .case-title { color: var(--ink-3); }
    .case-body { padding: 0 0.9rem 0.9rem 3.15rem; font-size: 0.88rem; color: var(--ink-2); }
    .case-body ol { padding-left: 1.1rem; }
    .case-body li { margin: 0.25rem 0; }
    .case-expect {
      margin-top: 0.7rem; padding: 0.55rem 0.75rem; border-radius: var(--r-sm);
      background: var(--green-bg); color: var(--ink-2); font-size: 0.85rem;
    }
    .case-expect strong { color: var(--green); }
    .case-done { display: inline-flex; align-items: center; gap: 0.4rem; margin-top: 0.7rem; font-size: 0.82rem; color: var(--ink-3); cursor: pointer; }

    .empty { text-align: center; padding: 1.75rem 1rem; color: var(--ink-3); font-size: 0.9rem; }

    /* Feedback form */
    .fb { margin-top: 1.25rem; padding-top: 1rem; border-top: 1px solid var(--border); scroll-margin-top: 80px; }
    .fb-label { display: block; font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: var(--ink-3); margin: 0.6rem 0 0.3rem; }
    .fb-input {
      width: 100%; padding: 0.55rem 0.7rem; border: 1px solid var(--border-2); border-radius: var(--r-md);
      font-family: var(--font-sans); font-size: 0.88rem; color: var(--ink); background: var(--surface); outline: none;
    }
    .fb-input:focus { border-color: var(--blue); box-shadow: 0 0 0 3px var(--blue-bg); }
    textarea.fb-input { resize: vertical; min-height: 96px; line-height: 1.45; }
    .fb-foot { display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-top: 0.6rem; }
    .fb-count { font-size: 0.75rem; color: var(--ink-3); }
    .btn-send { margin-top: 0; border: none; cursor: pointer; background: var(--blue); }
    .btn-send:hover { background: oklch(46% 0.12 240); }
    .fb-sent { background: var(--green-bg); color: var(--green); border: 1px solid oklch(85% 0.07 155); border-radius: var(--r-md); padding: 0.55rem 0.75rem; font-size: 0.86rem; font-weight: 500; margin-bottom: 0.5rem; }
    .fb-error { background: oklch(96% 0.04 22); color: oklch(52% 0.16 22); border: 1px solid oklch(85% 0.08 22); border-radius: var(--r-md); padding: 0.55rem 0.75rem; font-size: 0.86rem; font-weight: 500; margin-bottom: 0.5rem; }
    .fb-hint { font-size: 0.85rem; color: var(--ink-3); }

    /* Feedback lists (the tester's own, and the Admin Mode inbox) */
    .fb-list { list-style: none; }
    .fb-item { padding: 0.85rem 0; border-bottom: 1px solid var(--border); }
    .fb-item:first-child { padding-top: 0.2rem; }
    .fb-item:last-child { border-bottom: none; padding-bottom: 0.2rem; }
    .fb-meta { display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; font-size: 0.78rem; color: var(--ink-3); margin-bottom: 0.3rem; }
    .fb-who { font-family: var(--font-mono); font-weight: 600; font-size: 0.85rem; color: var(--ink); }
    .fb-about { background: var(--bg-2); color: var(--ink-2); border-radius: var(--r-sm); padding: 0.05rem 0.4rem; font-weight: 500; }
    .fb-new { background: var(--blue); color: #fff; font-size: 0.6rem; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; border-radius: 3px; padding: 0.08rem 0.35rem; }
    .feat-video { position: relative; width: 100%; aspect-ratio: 16 / 9; margin: 0.25rem 0 0.4rem; border-radius: var(--r-md); overflow: hidden; background: #141311; border: 1px solid var(--border); }
    .feat-video iframe { position: absolute; inset: 0; width: 100%; height: 100%; border: 0; }
    .feat-video-cap { font-size: 0.8rem; color: var(--ink-3); margin-bottom: 1rem; }
    .fb-text { font-size: 0.9rem; color: var(--ink); white-space: pre-wrap; overflow-wrap: anywhere; }
    .fb-text[hidden], .fb-editf[hidden] { display: none; }
    .fb-edited { background: var(--orange-bg); color: oklch(45% 0.12 58); font-size: 0.6rem; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; border-radius: 3px; padding: 0.08rem 0.35rem; }
    .fb-own { margin-left: auto; display: inline-flex; align-items: center; gap: 0.15rem; }
    .fb-own form { display: inline; }
    .fb-link { border: none; background: none; cursor: pointer; font-family: var(--font-sans); font-size: 0.78rem; font-weight: 500; color: var(--blue); padding: 0.15rem 0.35rem; border-radius: var(--r-sm); }
    .fb-link:hover { background: var(--blue-bg); }
    .fb-link-del { color: var(--ink-3); }
    .fb-link-del:hover { color: oklch(52% 0.16 22); background: oklch(96% 0.04 22); }
    .fb-editf { margin-top: 0.4rem; }
    .btn-ghost-sm { margin-top: 0; cursor: pointer; background: transparent; color: var(--ink-2); border: 1px solid var(--border); }
    .btn-ghost-sm:hover { background: var(--bg-2); color: var(--ink); }
    .fb-extra { font-size: 0.75rem; color: var(--ink-3); margin-top: 0.3rem; }
    .fb-extra a { color: var(--blue); }
    .card-inbox { border-color: oklch(80% 0.08 240); box-shadow: 0 0 0 3px var(--blue-bg); scroll-margin-top: 80px; }
    .inbox-head { display: flex; align-items: baseline; justify-content: space-between; gap: 1rem; flex-wrap: wrap; margin-bottom: 0.75rem; }
    .inbox-head h2 { font-size: 1.1rem; font-weight: 600; }
    .inbox-head span { font-size: 0.8rem; color: var(--ink-3); }
    .fb-archive { margin-top: 0.75rem; border-top: 1px solid var(--border); padding-top: 0.6rem; }
    .fb-archive summary { cursor: pointer; font-size: 0.85rem; font-weight: 600; color: var(--ink-2); padding: 0.2rem 0; }

    @media (max-width: 640px) {
      .topbar { padding: 0 1rem; }
      .topbar-nav, .topbar-divider { display: none; }
      .page { padding: 1.25rem 1rem; }
      .case-body { padding-left: 0.9rem; }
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
  <div class="topbar-nav">
    <a href="index.php">Dashboard</a>
    <a href="planning_groups.php">Manage Dashboards</a>
  </div>
  <div class="topbar-right">
    <div class="user-chip" onclick="this.classList.toggle('open')" id="userChip">
      <?= userChipName($current_user) ?>
      <svg class="user-chip-chevron" width="10" height="6" viewBox="0 0 10 6" fill="none">
        <path d="M1 1l4 4 4-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
      </svg>
      <div class="user-dropdown">
        <?php if ($current_user === 'KI6CR' || !empty($_SESSION['_admin_mode_real_callsign'])): ?>
          <a href="admin_mode.php">Admin Mode</a>
        <?php endif; ?>
        <?= betaMenuLink() ?>
        <a href="user_settings.php">Settings</a>
        <a href="logout.php">Sign Out</a>
      </div>
    </div>
  </div>
</nav>

<div class="page">

  <div class="page-header">
    <h1>Beta Features</h1>
    <p>Thanks for helping test SOTAplanner. These features are open to you before everyone else, and your feedback decides what changes before they go public.</p>
  </div>

  <div class="card card-info">
    <h2>How beta testing works</h2>
    <ul>
      <li>Beta features can change, look unfinished or break. That's expected; it's what we want to find.</li>
      <li>Your dashboards, summits and tracks are safe. Beta features never change anyone else's data.</li>
      <li>Work through the test cases below, then try the feature your own way too. Anything confusing is worth reporting.</li>
      <li>Send feedback with the box under each feature: pick the test case, say what you did and what happened. It goes straight to Chris (KI6CR). To send a screenshot, reply to the beta testing email.</li>
    </ul>
  </div>

  <?php if ($is_admin): ?>
    <div class="section-label">Feedback from testers</div>
    <div class="card card-inbox" id="inbox">
      <div class="inbox-head">
        <h2>Inbox</h2>
        <span><?php if (!$fb_table_ok): ?>Feedback table not created yet (db_migrate_beta_feedback.php)<?php else: ?>
          <?= count($inbox) ?> message<?= count($inbox) === 1 ? '' : 's' ?> from <?= $inbox_people ?> tester<?= $inbox_people === 1 ? '' : 's' ?><?= $inbox_new ? ', ' . $inbox_new . ' new' : '' ?>
        <?php endif; ?></span>
      </div>
      <?php if ($fb_table_ok && !$inbox): ?>
        <div class="empty"><?= $inbox_archived ? 'No new feedback. Older feedback is under Archived below.' : 'No feedback yet.' ?> Messages from testers show up here, and a blue bar at the top of the site tells you when new ones arrive.</div>
      <?php endif; ?>
      <?php foreach (['' => $inbox, 'archived' => $inbox_archived] as $grp => $rows): if (!$rows) continue; ?>
      <?php if ($grp): ?><details class="fb-archive"><summary>Archived (<?= count($rows) ?>), from features that left beta</summary><?php endif; ?>
      <ul class="fb-list">
        <?php foreach ($rows as $r): ?>
          <li class="fb-item">
            <div class="fb-meta">
              <span class="fb-who"><?= $h($r['callsign']) ?></span>
              <span><?= $h(date('M j, Y g:i a', strtotime($r['created_at']))) ?></span>
              <span class="fb-about"><?= $h($fb_about($r)) ?></span>
              <?php if ($r['read_at'] === null): ?><span class="fb-new">New</span><?php endif; ?>
              <?php if (!empty($r['edited_at'])): ?><span class="fb-edited">Edited <?= $h(date('M j g:i a', strtotime($r['edited_at']))) ?></span><?php endif; ?>
            </div>
            <div class="fb-text"><?= $h($r['message']) ?></div>
            <?php $extra = [];
              if (!empty($r['page'])) $extra[] = 'From: ' . $h($r['page']);
              if (!empty($r['email'])) $extra[] = '<a href="mailto:' . $h($r['email']) . '?subject=' . rawurlencode('Your SOTAplanner beta feedback') . '">Reply by email</a>';
              if (!empty($r['user_agent'])) {
                  $ua = $r['user_agent'];
                  $br = preg_match('/Edg\//', $ua) ? 'Edge' : (preg_match('/Firefox\//', $ua) ? 'Firefox' : (preg_match('/Chrome\//', $ua) ? 'Chrome' : (preg_match('/Safari\//', $ua) ? 'Safari' : '')));
                  $os = preg_match('/iPhone|iPad/', $ua) ? 'iPhone/iPad' : (preg_match('/Android/', $ua) ? 'Android' : (preg_match('/Mac OS X/', $ua) ? 'Mac' : (preg_match('/Windows/', $ua) ? 'Windows' : '')));
                  $dev = implode(' on ', array_filter([$br, $os]));
                  if ($dev !== '') $extra[] = $h($dev);
              }
            ?>
            <?php if ($extra): ?><div class="fb-extra"><?= implode(' · ', $extra) ?></div><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php if ($grp): ?></details><?php endif; ?>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <div class="section-label">Ready to test</div>
  <?php if (!$testing): ?>
    <div class="card"><div class="empty">Nothing to test right now. You'll get an email when the next feature is ready for you.</div></div>
  <?php endif; ?>

  <?php foreach ($testing as $f): $key = preg_replace('/[^a-z0-9_]/', '', $f['key']); ?>
    <div class="card">
      <div class="feat-head">
        <h2><?= $h($f['name']) ?></h2>
        <span class="tag tag-beta">Beta</span>
        <?php if (!empty($f['since'])): ?>
          <span class="feat-since">Open to testers since <?= date('M j, Y', strtotime($f['since'])) ?></span>
        <?php endif; ?>
      </div>
      <p class="feat-summary"><?= $h($f['summary']) ?></p>
      <?php if (!empty($f['video']['youtube']) && preg_match('/^[A-Za-z0-9_-]{6,20}$/', $f['video']['youtube'])): ?>
        <div class="feat-video">
          <iframe src="https://www.youtube-nocookie.com/embed/<?= $h($f['video']['youtube']) ?>?rel=0" title="<?= $h($f['video']['title'] ?? 'Video walkthrough') ?>"
                  loading="lazy" allow="accelerometer; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen></iframe>
        </div>
        <?php if (!empty($f['video']['title'])): ?><p class="feat-video-cap"><?= $h($f['video']['title']) ?> &middot; <a href="https://youtu.be/<?= $h($f['video']['youtube']) ?>" target="_blank" rel="noopener">Open on YouTube</a></p><?php endif; ?>
      <?php endif; ?>
      <?php if (!empty($f['where']['url'])): ?>
        <a class="btn" href="<?= $h($f['where']['url']) ?>"><?= $h($f['where']['text'] ?? 'Try it') ?></a>
      <?php endif; ?>

      <?php if (!empty($f['focus'])): ?>
        <div class="sub-label">What we'd like to know</div>
        <ul class="focus-list">
          <?php foreach ($f['focus'] as $q): ?><li><?= $h($q) ?></li><?php endforeach; ?>
        </ul>
      <?php endif; ?>

      <?php if (!empty($f['cases'])): ?>
        <div class="sub-label">Test cases (<?= count($f['cases']) ?>)</div>
        <?php foreach ($f['cases'] as $i => $c): $n = $i + 1; $cid = $key . '-' . $n; ?>
          <details class="case" data-case="<?= $h($cid) ?>">
            <summary>
              <span class="case-num"><?= $n ?></span>
              <span class="case-title"><?= $h($c['title']) ?></span>
              <svg class="case-chevron" width="12" height="8" viewBox="0 0 10 6" fill="none"><path d="M1 1l4 4 4-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </summary>
            <div class="case-body">
              <ol>
                <?php foreach ($c['steps'] as $s): ?><li><?= $h($s) ?></li><?php endforeach; ?>
              </ol>
              <?php if (!empty($c['expect'])): ?>
                <div class="case-expect"><strong>What should happen:</strong> <?= $h($c['expect']) ?></div>
              <?php endif; ?>
              <label class="case-done"><input type="checkbox" class="case-check"> I've done this one</label>
            </div>
          </details>
        <?php endforeach; ?>
      <?php endif; ?>

      <div class="sub-label" style="margin-bottom:0;">Send feedback about the <?= $h($f['name']) ?></div>
      <?= $fb_form($key, $f['cases'] ?? []) ?>
    </div>
  <?php endforeach; ?>

  <div class="card">
    <div class="feat-head"><h2>Anything else</h2></div>
    <p class="feat-summary">Found a problem somewhere else on the site, or have an idea? Tell us here.</p>
    <?= $fb_form('general', []) ?>
  </div>

  <?php if ($my_feedback || $fb_done): ?>
    <div class="section-label" id="fb-mine">Feedback you've sent</div>
    <div class="card">
      <?php if ($fb_done === 'edited'): ?><div class="fb-sent">Your change was saved and sent to Chris.</div><?php endif; ?>
      <?php if ($fb_done === 'deleted'): ?><div class="fb-sent">That message was deleted.</div><?php endif; ?>
      <?php if (!$my_feedback): ?><p class="fb-hint">Nothing here any more.</p><?php endif; ?>
      <ul class="fb-list">
        <?php foreach ($my_feedback as $r): $rid = (int)$r['id']; $editing = $fb_edit_id === $rid && $fb_edit_error; ?>
          <li class="fb-item" id="fb-m<?= $rid ?>">
            <div class="fb-meta">
              <span><?= $h(date('M j, Y g:i a', strtotime($r['created_at']))) ?></span>
              <span class="fb-about"><?= $h($fb_about($r)) ?></span>
              <?php if (!empty($r['edited_at'])): ?><span class="fb-edited">Edited</span><?php endif; ?>
              <span class="fb-own">
                <button type="button" class="fb-link" data-edit="<?= $rid ?>">Edit</button>
                <form method="POST" onsubmit="return confirm('Delete this message? Chris will no longer see it.')">
                  <input type="hidden" name="fb_delete_id" value="<?= $rid ?>">
                  <button type="submit" class="fb-link fb-link-del">Delete</button>
                </form>
              </span>
            </div>
            <div class="fb-text"<?= $editing ? ' hidden' : '' ?>><?= $h($r['message']) ?></div>
            <form method="POST" class="fb-editf" action="beta.php#fb-m<?= $rid ?>"<?= $editing ? '' : ' hidden' ?>>
              <?php if ($editing): ?><div class="fb-error"><?= $h($fb_edit_error) ?></div><?php endif; ?>
              <input type="hidden" name="fb_edit_id" value="<?= $rid ?>">
              <textarea class="fb-input fb-msg" name="fb_edit_message" rows="4" maxlength="<?= BETA_FEEDBACK_MAX_LEN ?>" required aria-label="Edit your feedback"><?= $h($editing ? $fb_edit_old : $r['message']) ?></textarea>
              <div class="fb-foot">
                <span class="fb-count" data-max="<?= BETA_FEEDBACK_MAX_LEN ?>"></span>
                <span style="display:flex; gap:0.4rem;">
                  <button type="button" class="btn btn-ghost-sm" data-cancel="<?= $rid ?>">Cancel</button>
                  <button type="submit" class="btn btn-send">Save changes</button>
                </span>
              </div>
            </form>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <?php if ($next): ?>
    <div class="section-label">Coming next</div>
    <?php foreach ($next as $f): ?>
      <div class="card">
        <div class="feat-head">
          <h2><?= $h($f['name']) ?></h2>
          <span class="tag tag-next">Coming soon</span>
        </div>
        <p class="feat-summary"><?= $h($f['summary']) ?></p>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>

</div>

<?php site_footer(); ?>

<script>
document.addEventListener('click', function (e) {
  var chip = document.getElementById('userChip');
  if (chip && !chip.contains(e.target)) chip.classList.remove('open');
});

// Feedback boxes: characters-left counter, and no double sends
document.querySelectorAll('.fb form').forEach(function (form) {
  var ta = form.querySelector('.fb-msg'), out = form.querySelector('.fb-count');
  var max = +out.getAttribute('data-max');
  function upd() { var left = max - ta.value.length; out.textContent = left < 500 ? left + ' characters left' : ''; }
  ta.addEventListener('input', upd); upd();
  form.addEventListener('submit', function () { var b = form.querySelector('.btn-send'); b.disabled = true; b.textContent = 'Sending...'; });
});
// Your own messages: Edit opens the text in place, Cancel puts it back
document.querySelectorAll('.fb-editf').forEach(function (form) {
  var li = form.closest('.fb-item'), text = li.querySelector('.fb-text'), ta = form.querySelector('.fb-msg'), out = form.querySelector('.fb-count');
  var orig = ta.value, max = +out.getAttribute('data-max');
  function upd() { var left = max - ta.value.length; out.textContent = left < 500 ? left + ' characters left' : ''; }
  ta.addEventListener('input', upd); upd();
  li.querySelector('[data-edit]').addEventListener('click', function () {
    text.hidden = true; form.hidden = false; ta.focus(); ta.setSelectionRange(ta.value.length, ta.value.length);
  });
  form.querySelector('[data-cancel]').addEventListener('click', function () {
    ta.value = orig; upd(); form.hidden = true; text.hidden = false;
    var err = form.querySelector('.fb-error'); if (err) err.remove();
  });
  form.addEventListener('submit', function () { var b = form.querySelector('.btn-send'); b.disabled = true; b.textContent = 'Saving...'; });
});
// Open the matching test case's feedback box when coming from a feature (beta.php?ctx=...#fb-key)
if (location.hash.indexOf('#fb-') === 0) {
  var t = document.getElementById(location.hash.slice(1));
  if (t) { var ta = t.querySelector('.fb-msg'); if (ta && !/[?&]sent=/.test(location.search)) setTimeout(function () { ta.focus({ preventScroll: true }); }, 200); }
}

// "I've done this one" ticks are remembered in this browser only, for the tester's own tracking.
(function () {
  var KEY = 'sp_beta_done';
  var done = {};
  try { done = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { done = {}; }
  document.querySelectorAll('.case').forEach(function (el) {
    var id = el.getAttribute('data-case');
    var box = el.querySelector('.case-check');
    if (done[id]) { el.classList.add('done'); box.checked = true; }
    box.addEventListener('change', function () {
      el.classList.toggle('done', box.checked);
      if (box.checked) done[id] = 1; else delete done[id];
      try { localStorage.setItem(KEY, JSON.stringify(done)); } catch (e) {}
    });
  });
})();
</script>
</body>
</html>
