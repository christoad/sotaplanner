<?php
// One-off migration (2026-12-12): private Multi-Activate share links (same scheme as invites).
//   multi_activations.share_token     8 character random token for multi_activate.php?t=... (NULL until first used)
//   multi_activations.legacy_id_link  1 = the old ?id= link still opens the route for anyone
//                                     (default 1 so every existing route, and rows inserted by older
//                                     code, keep working; new code sets 0)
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

step('Add multi_activations.share_token', function () use ($db) {
    if (has_col($db, 'multi_activations', 'share_token')) return 'already there, skipped';
    $db->exec("ALTER TABLE multi_activations ADD COLUMN share_token CHAR(8) NULL DEFAULT NULL, ADD UNIQUE KEY uq_ma_share_token (share_token)");
    return 'added';
});

step('Add multi_activations.legacy_id_link', function () use ($db) {
    if (has_col($db, 'multi_activations', 'legacy_id_link')) return 'already there, skipped';
    $db->exec("ALTER TABLE multi_activations ADD COLUMN legacy_id_link TINYINT(1) NOT NULL DEFAULT 1");
    return 'added';
});

echo "\nDone. Delete this file from the server now.\n";
