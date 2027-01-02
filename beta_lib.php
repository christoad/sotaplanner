<?php
/**
 * Beta testers: one list of callsigns (managed in Admin Mode, Beta Testers tab) who get
 * early access to features before everyone else. Table: beta_testers (db_migrate_beta.php).
 *
 * isBetaTester()   true if the callsign is on the list (defaults to the signed-in user,
 *                  so while Admin Mode impersonates a tester you see what they see)
 * canSeeBeta()     what beta-only features should check: Admin Mode or a listed tester
 * userChipName()   the callsign markup for the top-right user chip; adds the BETA USER tag
 *                  and switches the chip to the beta color for listed testers
 */

/** Seconds a cached yes/no answer is reused from the session before asking the DB again. */
const BETA_CACHE_SECONDS = 300;

function isBetaTester($callsign = null) {
    $callsign = strtoupper(trim($callsign ?? (getCurrentCallsign() ?? '')));
    if ($callsign === '') return false;

    static $memo = [];
    if (array_key_exists($callsign, $memo)) return $memo[$callsign];

    // Session cache (5 min), so most page loads skip the extra DB connection.
    // Pages that already closed the session just re-check next time; harmless.
    $cached = $_SESSION['_beta_cache'][$callsign] ?? null;
    if (is_array($cached) && (time() - $cached['t']) < BETA_CACHE_SECONDS) {
        return $memo[$callsign] = (bool)$cached['v'];
    }

    try {
        $st = getDbConnection()->prepare("SELECT 1 FROM beta_testers WHERE callsign = ?");
        $st->execute([$callsign]);
        $is = (bool)$st->fetchColumn();
    } catch (Exception $e) {
        $is = false; // table not created yet: nobody is a tester
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['_beta_cache'][$callsign] = ['v' => $is ? 1 : 0, 't' => time()];
    }
    return $memo[$callsign] = $is;
}

/** Forget the cached answer for a callsign (Admin Mode calls this after adding or removing). */
function betaForget($callsign) {
    $callsign = strtoupper(trim($callsign));
    unset($_SESSION['_beta_cache'][$callsign]);
}

function canSeeBeta($callsign = null) {
    return isAdminMode() || !empty($_SESSION['_admin_mode_real_callsign']) || isBetaTester($callsign);
}

/** True while beta_features_list.php has at least one feature open for testing. */
function betaHasFeatureToTest() {
    static $yes = null;
    if ($yes === null) {
        $list = @include __DIR__ . '/beta_features_list.php';
        $yes = is_array($list) && (bool)array_filter($list, fn($f) => ($f['status'] ?? '') === 'testing');
    }
    return $yes;
}

/** The chip keeps its normal colors with a small grey BETA USER tag, and turns bright blue only while
 *  there is a feature to test (Chris, 2026-11-29: draw testers' attention only when there is something to do). */
function userChipName($callsign) {
    $cs = htmlspecialchars($callsign ?? '');
    if (!isBetaTester($callsign)) return '<span>' . $cs . '</span>';
    $active = betaHasFeatureToTest();

    static $css_done = false;
    $css = '';
    if (!$css_done) {
        $css_done = true;
        $css = '<style>
.user-chip:has(.chip-beta-tag) { padding-top: 0.2rem; padding-bottom: 0.2rem; }
.chip-name-stack { display: inline-flex; flex-direction: column; align-items: center; line-height: 1.1; }
.chip-beta-tag {
  font-size: 0.55rem; font-weight: 700; letter-spacing: 0.1em; text-transform: uppercase;
  background: var(--bg-3, #E5E2DA); color: var(--ink-3, #8C8A86);
  border-radius: 3px; padding: 0.05rem 0.3rem; margin-top: 2px; white-space: nowrap;
}
.user-chip:has(.chip-beta-active) {
  background: oklch(55% 0.17 245); border-color: oklch(48% 0.17 245); color: #fff;
  box-shadow: 0 0 0 3px oklch(55% 0.17 245 / 0.2);
}
.user-chip:has(.chip-beta-active):hover { background: oklch(50% 0.17 245); }
.chip-beta-active .chip-beta-tag { background: #fff; color: oklch(48% 0.17 245); }
</style>';
    }
    $title = $active ? 'There is a beta feature for you to test: open Beta Features in this menu' : 'Beta tester: you get new features early';
    return $css . '<span class="chip-name-stack' . ($active ? ' chip-beta-active' : '') . '" title="' . $title . '">'
         . '<span class="chip-callsign">' . $cs . '</span>'
         . '<span class="chip-beta-tag">' . ($active ? 'New to test' : 'Beta User') . '</span></span>';
}

/** "Beta Features" link for the user chip menu; empty for everyone who can't see beta features. */
function betaMenuLink() {
    return canSeeBeta() ? '<a href="beta.php">Beta Features</a>' : '';
}

// ── Tester feedback (form on beta.php; inbox for Admin Mode at beta.php#inbox) ──
// Table beta_feedback (db_migrate_beta_feedback.php). read_at is set when Admin Mode opens the inbox.
// archived_at (set when a feature leaves beta): kept for Admin Mode, hidden from testers.

const BETA_FEEDBACK_MAX_LEN  = 4000;
const BETA_FEEDBACK_PER_HOUR = 20;

/** Store one message. Returns [true, null] or [false, 'reason']. */
function betaFeedbackAdd($db, $callsign, $feature_key, $test_case, $message, $page = null) {
    $message = trim(str_replace("\r\n", "\n", (string)$message));
    if ($message === '') return [false, 'Write a few words first.'];
    if (mb_strlen($message) > BETA_FEEDBACK_MAX_LEN) return [false, 'That is too long (' . BETA_FEEDBACK_MAX_LEN . ' characters at most).'];
    $st = $db->prepare("SELECT COUNT(*) FROM beta_feedback WHERE callsign = ? AND created_at > NOW() - INTERVAL 1 HOUR");
    $st->execute([$callsign]);
    if ((int)$st->fetchColumn() >= BETA_FEEDBACK_PER_HOUR) return [false, 'That is a lot of feedback in one hour. Thank you! Please wait a little before sending more.'];
    $feature_key = $feature_key !== null && $feature_key !== '' ? preg_replace('/[^a-z0-9_]/', '', $feature_key) : null;
    $test_case   = $test_case !== null && $test_case !== '' && (int)$test_case > 0 ? (int)$test_case : null;
    $db->prepare("INSERT INTO beta_feedback (callsign, feature_key, test_case, message, page, user_agent) VALUES (?, ?, ?, ?, ?, ?)")
       ->execute([$callsign, $feature_key, $test_case, $message,
                  $page !== null ? mb_substr((string)$page, 0, 255) : null,
                  mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]);
    return [true, null];
}

/** A tester changes one of their own messages. It shows as new (and Edited) in the Admin Mode inbox again. */
function betaFeedbackEdit($db, $callsign, $id, $message) {
    $message = trim(str_replace("\r\n", "\n", (string)$message));
    if ($message === '') return [false, 'Write a few words first, or delete the message instead.'];
    if (mb_strlen($message) > BETA_FEEDBACK_MAX_LEN) return [false, 'That is too long (' . BETA_FEEDBACK_MAX_LEN . ' characters at most).'];
    $st = $db->prepare("UPDATE beta_feedback SET message = ?, edited_at = NOW(), read_at = NULL WHERE id = ? AND callsign = ? AND archived_at IS NULL");
    $st->execute([$message, (int)$id, $callsign]);
    return $st->rowCount() ? [true, null] : [false, 'That message could not be found.'];
}

/** A tester deletes one of their own messages. */
function betaFeedbackDelete($db, $callsign, $id) {
    $st = $db->prepare("DELETE FROM beta_feedback WHERE id = ? AND callsign = ? AND archived_at IS NULL");
    $st->execute([(int)$id, $callsign]);
    return $st->rowCount() > 0;
}

/** Number of messages Admin Mode has not seen yet (0 when the table is missing). */
function betaFeedbackUnreadCount($db = null) {
    static $n = null;
    if ($n !== null) return $n;
    try {
        $n = (int)($db ?: getDbConnection())->query("SELECT COUNT(*) FROM beta_feedback WHERE read_at IS NULL AND archived_at IS NULL")->fetchColumn();
    } catch (Exception $e) { $n = 0; }
    return $n;
}

/** Blue bar under the topbar, Admin Mode only, while there is unread tester feedback. */
function betaFeedbackBanner() {
    if (!isAdminMode()) return '';
    $n = betaFeedbackUnreadCount();
    if ($n < 1) return '';
    return '<a href="beta.php#inbox" style="display:flex; align-items:center; justify-content:center; gap:0.6rem; '
         . 'background:oklch(52% 0.12 240); color:#fff; text-decoration:none; padding:0.55rem 1rem; font-family:\'DM Sans\', system-ui, sans-serif; '
         . 'font-size:0.86rem; font-weight:500; line-height:1.3; text-align:center;">'
         . '<span style="font-size:0.6rem; font-weight:700; letter-spacing:0.1em; background:#fff; color:oklch(45% 0.12 240); border-radius:3px; padding:0.1rem 0.35rem;">BETA</span>'
         . '<span>' . $n . ' new feedback message' . ($n === 1 ? '' : 's') . ' from beta testers</span>'
         . '<span style="font-weight:700; text-decoration:underline; text-underline-offset:2px;">Read feedback</span>'
         . '</a>';
}
