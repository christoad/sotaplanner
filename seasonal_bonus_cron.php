<?php
/**
 * seasonal_bonus_cron.php: quarterly check of the seasonal bonus dates (see seasonal_bonus_lib.php).
 * Reads each bonus association's manual record from SOTA (about 150 requests, 2 s apart) and
 * re-reads only manuals that changed. "NEEDS REVIEW" lines in the Cron Activity Log mean a new
 * manual could not be read automatically: update seasonal_bonus_overrides.php for it.
 *
 * Cron (production, 5:00 AM on the 2nd of Jan, Apr, Jul, Oct, after the monthly summit list rebuild):
 *   0 5 2 1,4,7,10 * /usr/local/php83/bin/php /home/chrisr069/sotaplannerdotcom/seasonal_bonus_cron.php >> /home/chrisr069/sota_logs/gpx_cron.log 2>&1
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('This script may only be run from the command line.');
}
set_time_limit(0);
require_once __DIR__ . '/config.php';

foreach (seasonal_bonus_check(getDbConnection()) as $line) {
    echo '[' . date('Y-m-d H:i:s') . '] Seasonal bonus check: ' . $line . "\n";
}
