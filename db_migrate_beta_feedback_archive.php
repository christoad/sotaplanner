<?php
// One-off migration (2027-01-01): the GPX editor left beta, so its tester feedback is archived.
// Adds beta_feedback.archived_at and archives every message there is now: kept in the database and in
// Admin Mode's "Archived" list on beta.php, hidden from testers' "Feedback you've sent".
// Additive and safe to run twice. Run from the server command line or in the browser with Admin Mode,
// then delete this file from the server.
require_once 'config.php';
if (PHP_SAPI !== 'cli') {
    session_start();
    if (!isAdminMode()) { http_response_code(403); die('Forbidden'); }
    header('Content-Type: text/plain');
}
$db = getDbConnection();

try {
    if ($db->query("SHOW COLUMNS FROM beta_feedback LIKE 'archived_at'")->fetch()) {
        echo "[SKIP] beta_feedback.archived_at already exists\n";
    } else {
        $db->exec("ALTER TABLE beta_feedback ADD COLUMN archived_at TIMESTAMP NULL DEFAULT NULL");
        echo "[OK] Added beta_feedback.archived_at\n";
        // Archive only on the run that adds the column, so a second run never archives newer feedback
        $n = $db->exec("UPDATE beta_feedback SET archived_at = NOW(), read_at = COALESCE(read_at, NOW()) WHERE archived_at IS NULL");
        echo "[OK] Archived $n message(s)\n";
    }
} catch (Exception $e) {
    echo "[ERROR] " . $e->getMessage() . "\n";
}
echo "\nDone. Delete db_migrate_beta_feedback_archive.php from the server now.\n";
