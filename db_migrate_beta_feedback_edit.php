<?php
// One-off migration: testers can edit their beta feedback (beta.php), so Admin Mode's inbox can show "Edited".
// Additive and safe to run twice. Run from the server command line (php db_migrate_beta_feedback_edit.php)
// or in the browser with Admin Mode, then delete this file from the server.
require_once 'config.php';
if (PHP_SAPI !== 'cli') {
    session_start();
    if (!isAdminMode()) { http_response_code(403); die('Forbidden'); }
}

$db = getDbConnection();
if (PHP_SAPI !== 'cli') header('Content-Type: text/plain');

try {
    $has = $db->query("SHOW COLUMNS FROM beta_feedback LIKE 'edited_at'")->fetch();
    if ($has) {
        echo "[SKIP] beta_feedback.edited_at already exists\n";
    } else {
        $db->exec("ALTER TABLE beta_feedback ADD COLUMN edited_at TIMESTAMP NULL DEFAULT NULL AFTER created_at");
        echo "[OK] Added beta_feedback.edited_at\n";
    }
} catch (Exception $e) {
    echo "[ERROR] beta_feedback.edited_at: " . $e->getMessage() . "\n";
}

echo "\nDone. Delete db_migrate_beta_feedback_edit.php from the server now.\n";
