<?php
// Import contributed GPX tracks into the global library (first use: AA6XA's CalTopo tracks, permission
// granted 2026-12-18). Command line only. Files always go to production's library folder, since the
// database is shared and production pages read the stored path:
//   php import_contrib_tracks.php <folder with manifest.json and the .gpx files> [--only=W6/NC-209,W6/SC-213]
// manifest.json: [{"ref","file","title","callsign"}, ...]. Summits already in the library are skipped.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/gpx_import_lib.php';

$dir  = rtrim($argv[1] ?? '', '/');
$only = [];
foreach (array_slice($argv, 2) as $a) if (strpos($a, '--only=') === 0) $only = array_filter(explode(',', strtoupper(substr($a, 7))));
$list = json_decode((string)@file_get_contents("$dir/manifest.json"), true);
if (!is_array($list)) exit("No readable manifest.json in '$dir'\n");

$db  = getDbConnection();
$lib = '/home/chrisr069/sotaplannerdotcom/gpx_files/global';
if (!is_dir($lib)) mkdir($lib, 0755, true);
$chk = $db->prepare("SELECT 1 FROM global_gpx_tracks WHERE sota_ref = ?");
$n = ['imported' => 0, 'skipped' => 0, 'errors' => 0];
foreach ($list as $t) {
    $ref = strtoupper(trim($t['ref'] ?? ''));
    if (!$ref || ($only && !in_array($ref, $only, true))) continue;
    $chk->execute([$ref]);
    if ($chk->fetch()) { echo "SKIP  $ref already in the library\n"; $n['skipped']++; continue; }
    $name = basename((string)$t['file']);
    $dest = "$lib/$name";
    if (!is_file("$dir/$name") || !copy("$dir/$name", $dest)) { echo "ERROR $ref could not copy $name\n"; $n['errors']++; continue; }
    $stats = analyze_gpx_track($dest, null);
    if (!$stats) { @unlink($dest); echo "ERROR $ref analysis failed\n"; $n['errors']++; continue; }
    try {
        $bf = global_gpx_add($db, $ref, $name, $dest, $stats, 'contrib', (string)$t['callsign'], (string)$t['title'], null);
        printf("OK    %s %.2f mi one way, %d ft climb, linked to %d dashboard(s)\n", $ref,
               $stats['total_distance'] * 0.621371, round($stats['elevation_gain'] * 3.28084), $bf);
        $n['imported']++;
    } catch (Exception $e) {
        @unlink($dest);
        echo "ERROR $ref " . $e->getMessage() . "\n"; $n['errors']++;
    }
}
echo "Done: {$n['imported']} imported, {$n['skipped']} skipped, {$n['errors']} errors\n";
