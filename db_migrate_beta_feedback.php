<?php
// One-off migration: beta tester feedback (form on beta.php, inbox for Admin Mode).
// Additive and safe to run twice. Run from the server command line (php db_migrate_beta_feedback.php)
// or in the browser with Admin Mode, then delete this file from the server.
require_once 'config.php';
if (PHP_SAPI !== 'cli') {
    session_start();
    if (!isAdminMode()) { http_response_code(403); die('Forbidden'); }
}

$db = getDbConnection();
if (PHP_SAPI !== 'cli') header('Content-Type: text/plain');

try {
    $db->exec("CREATE TABLE IF NOT EXISTS beta_feedback (
        id INT AUTO_INCREMENT PRIMARY KEY,
        callsign VARCHAR(20) NOT NULL,
        feature_key VARCHAR(40) NULL,
        test_case SMALLINT NULL,
        message TEXT NOT NULL,
        page VARCHAR(255) NULL,
        user_agent VARCHAR(255) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        read_at TIMESTAMP NULL DEFAULT NULL,
        INDEX idx_created (created_at),
        INDEX idx_read (read_at),
        INDEX idx_callsign (callsign)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $n = (int)$db->query("SELECT COUNT(*) FROM beta_feedback")->fetchColumn();
    echo "[OK] Create beta_feedback: ready ($n rows)\n";
} catch (Exception $e) {
    echo "[ERROR] Create beta_feedback: " . $e->getMessage() . "\n";
}

echo "\nDone. Delete db_migrate_beta_feedback.php from the server now.\n";
