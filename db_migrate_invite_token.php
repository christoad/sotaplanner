<?php
// One-off migration (2026-12-01): private invite links.
//   planned_activations.share_token     random token for activation_invite.php?t=... (NULL until first used)
//   planned_activations.legacy_id_link  1 = old ?id= link still opens it for guests until its date
//                                       (default 1 so rows inserted by older code count as old links;
//                                       the new code inserts 0)
// Also clears IP addresses older than 90 days from activity_log (privacy policy promise).
// Additive and safe to run twice. Run from the server command line or in Admin Mode, then delete this file.
require_once 'config.php';

if (PHP_SAPI !== 'cli') {
    session_start();
    if (!isAdminMode()) { http_response_code(403); die('Forbidden'); }
    header('Content-Type: text/plain');
}

$db = getDbConnection();

function step($label, $fn) {
    try {
        $result = $fn();
        echo "[OK] $label" . ($result ? ": $result" : '') . "\n";
    } catch (Exception $e) {
        echo "[ERROR] $label: " . $e->getMessage() . "\n";
    }
}

function has_col($db, $table, $col) {
    $st = $db->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $st->execute([$table, $col]);
    return (bool)$st->fetch();
}

step('Add planned_activations.share_token', function () use ($db) {
    if (has_col($db, 'planned_activations', 'share_token')) return 'already there, skipped';
    $db->exec("ALTER TABLE planned_activations ADD COLUMN share_token CHAR(32) NULL DEFAULT NULL, ADD UNIQUE KEY uq_pa_share_token (share_token)");
    return 'added';
});

step('Add planned_activations.legacy_id_link', function () use ($db) {
    if (has_col($db, 'planned_activations', 'legacy_id_link')) return 'already there, skipped';
    $db->exec("ALTER TABLE planned_activations ADD COLUMN legacy_id_link TINYINT(1) NOT NULL DEFAULT 1");
    return 'added';
});

step('Clear IP addresses older than 90 days from activity_log', function () use ($db) {
    $n = $db->exec("UPDATE activity_log SET ip_address = NULL WHERE ip_address IS NOT NULL AND event_time < NOW() - INTERVAL 90 DAY");
    return "$n rows cleared";
});

echo "\nDone. Delete this file from the server now.\n";
