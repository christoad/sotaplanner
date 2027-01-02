<?php
/**
 * Seasonal bonus dates per SOTA region, read from each association's manual (ARM).
 *
 * SOTA's summit list gives each summit's bonus points but not when they apply. The dates are only
 * in the ARMs, listed per association at api2.sota.org.uk/api/associations/<CODE> (field `arm`)
 * and stored at storage.sota.org.uk/arms/<fileName>. Josh WU7H OK'd reading them (2027-01-01).
 * seasonal_bonus_cron.php re-checks every quarter and only re-reads a manual whose file or
 * version changed. Rules live outside every deploy so production and staging share them.
 *
 * Dashboard summits get their own dates from SOTA's summit history record
 * (api-db2.sota.org.uk/summits/history/<REF>), looked up once by the dashboard's background
 * refresh (sota_refresh.php) and saved in summits/. A saved answer is looked up again only when
 * the summit's bonus changes in SOTA's summit list, its association publishes a new manual
 * (the quarterly check deletes them), or it is a year old. The region table is the fallback.
 */

const SEASONAL_BONUS_DIR = '/home/chrisr069/sota_bonus';
const SEASONAL_BONUS_SUMMIT_MAX_AGE = 365 * 86400;   // safety net; change signals do the rest
const SEASONAL_BONUS_MONTHS = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/** rules.json: {"assocs": {"W6": {"file":..,"version":..,"updated":..,"status":..,"regions":{"*":["12-01","03-31"],"CD":[..]}}}} */
function seasonal_bonus_rules() {
    static $rules = null;
    if ($rules === null) {
        $j = @file_get_contents(SEASONAL_BONUS_DIR . '/rules.json');
        $rules = $j ? (json_decode($j, true)['assocs'] ?? []) : [];
    }
    return $rules;
}

/** [from "MM-DD", to "MM-DD"] for a summit reference like W6/SD-459, or null when unknown. */
function seasonal_bonus_dates($ref, $bonus_points = null) {
    $s = seasonal_bonus_summit($ref);   // the summit's own dates from SOTA, while they match its bonus
    if ($s && !empty($s['from']) && ($bonus_points === null || (int)$s['bonus'] === (int)$bonus_points)) return [$s['from'], $s['to']];
    if (!preg_match('~^([^/]+)/([^-]+)-~', (string)$ref, $m)) return null;
    $r = seasonal_bonus_rules()[$m[1]]['regions'] ?? [];
    return $r[$m[2]] ?? $r['*'] ?? null;
}

/** Badge hover text: "+3 seasonal bonus, 1 Dec to 31 Mar", or the general wording when the dates are unknown. */
function seasonalBonusText($bonus_points, $ref = null) {
    $d = $ref ? seasonal_bonus_dates($ref, $bonus_points) : null;
    if (!$d) return '+' . (int)$bonus_points . ' seasonal bonus, rules set by association';
    $fmt = function ($md) { [$mo, $dy] = array_map('intval', explode('-', $md)); return $dy . ' ' . SEASONAL_BONUS_MONTHS[$mo]; };
    return '+' . (int)$bonus_points . ' seasonal bonus, ' . $fmt($d[0]) . ' to ' . $fmt($d[1]);
}

// ── One summit's dates from SOTA's summit history ───────────────────────────

function seasonal_bonus_summit_file($ref) {
    return SEASONAL_BONUS_DIR . '/summits/' . preg_replace('/[^A-Za-z0-9-]/', '_', (string)$ref) . '.json';
}

/** Saved answer for a summit: {"bonus":3,"fetched":ts,"from":"06-15","to":"09-15"} (no from/to when SOTA gave none; "error" when the lookup failed), or null. */
function seasonal_bonus_summit($ref) {
    $j = @file_get_contents(seasonal_bonus_summit_file($ref));
    return $j ? json_decode($j, true) : null;
}

/**
 * Look the summit up in SOTA's summit history when there is no usable saved answer.
 * Lookups run one at a time across the whole server, at most one a second. True when it looked.
 */
function seasonal_bonus_summit_refresh($ref, $bonus_points) {
    if ((int)$bonus_points <= 0 || !preg_match('~^[A-Z0-9]+/[A-Z0-9]+-\d+$~i', (string)$ref)) return false;
    $stale = function () use ($ref, $bonus_points) {
        $s = seasonal_bonus_summit($ref);
        $age = time() - (int)($s['fetched'] ?? 0);
        return !$s || (int)$s['bonus'] !== (int)$bonus_points || $age > SEASONAL_BONUS_SUMMIT_MAX_AGE
            || (!empty($s['error']) && $age > 7 * 86400);   // failed lookups retry after a week
    };
    if (!$stale()) return false;
    @mkdir(SEASONAL_BONUS_DIR . '/summits', 0755, true);
    $lock = @fopen(SEASONAL_BONUS_DIR . '/summits/.lock', 'c+');
    if (!$lock || !flock($lock, LOCK_EX)) return false;
    try {
        if (!$stale()) return false;   // another request did it while we waited
        $wait = (float)stream_get_contents($lock) + 1 - microtime(true);
        if ($wait > 0) usleep((int)($wait * 1e6));
        $body = seasonal_bonus_get('https://api-db2.sota.org.uk/summits/history/' . strtoupper($ref), 15);
        ftruncate($lock, 0); rewind($lock); fwrite($lock, (string)microtime(true));
    } finally {
        flock($lock, LOCK_UN); fclose($lock);
    }
    $h = $body !== null ? json_decode($body, true) : null;
    if (is_array($h) && array_is_list($h)) $h = end($h) ?: null;
    $rec = ['bonus' => (int)$bonus_points, 'fetched' => time()];
    if (!is_array($h) || !isset($h['SeasonStartMonth'])) $rec['error'] = true;   // e.g. "Summit not found"
    elseif ((int)$h['SeasonStartMonth'] && (int)$h['SeasonEndMonth'] && (int)$h['SeasonStartDay'] && (int)$h['SeasonEndDay']) {
        $rec['from'] = sprintf('%02d-%02d', $h['SeasonStartMonth'], $h['SeasonStartDay']);
        $rec['to']   = sprintf('%02d-%02d', $h['SeasonEndMonth'], $h['SeasonEndDay']);
    }
    $f = seasonal_bonus_summit_file($ref);
    if (file_put_contents("$f.tmp", json_encode($rec))) rename("$f.tmp", $f);
    return true;
}

// ── Reading a manual ─────────────────────────────────────────────────────────

/** Month number from a month word in English, Spanish, Portuguese, French, German or Italian; 0 if not a month. */
function seasonal_bonus_month($word) {
    $w = strtolower(strtr($word, ['é' => 'e', 'É' => 'e', 'û' => 'u', 'ç' => 'c', 'ä' => 'a', 'Ä' => 'a']));
    foreach (['juin' => 6, 'juil' => 7, 'jan' => 1, 'ene' => 1, 'gen' => 1, 'feb' => 2, 'fev' => 2, 'mar' => 3,
              'apr' => 4, 'abr' => 4, 'avr' => 4, 'may' => 5, 'mai' => 5, 'mag' => 5, 'jun' => 6, 'giu' => 6,
              'jul' => 7, 'lug' => 7, 'aug' => 8, 'ago' => 8, 'aou' => 8, 'sep' => 9, 'set' => 9, 'oct' => 10,
              'out' => 10, 'okt' => 10, 'ott' => 10, 'nov' => 11, 'dec' => 12, 'dic' => 12, 'dez' => 12] as $p => $n) {
        if (str_starts_with($w, $p)) return $n;
    }
    return 0;
}

/**
 * Date ranges in the manual's "Bonus period dates" row, as [["12-01","03-15"], ...].
 * Returns [] when there is no such row. More than one range means dates differ by region,
 * which needs a person (seasonal_bonus_overrides.php).
 */
function seasonal_bonus_parse($text) {
    $L = preg_split('/\R/u', $text);
    $label = '/bonus\s+period\s+dates?|per[ií]odo\s+(?:do|de|para)\s+(?:b[oô]nus|puntaje)|periodo\s+de\s+b[oô]nus/iu';
    $rows = [];
    foreach ($L as $i => $l) if (preg_match($label, $l)) $rows[] = $i;
    if (!$rows) foreach ($L as $i => $l) if (preg_match('/bonus\s+period\s+\d/iu', $l)) $rows[] = $i;   // "Bonus period 1 December..."
    if (count($rows) !== 1) return [];          // none, or several (changelog mentions): let a person decide
    // The row plus its wrapped lines (indented into the value column)
    $win = $L[$rows[0]];
    for ($j = $rows[0] + 1; $j <= $rows[0] + 3 && isset($L[$j]) && preg_match('/^\s{15,}\S/u', $L[$j]); $j++) $win .= ' ' . $L[$j];
    $dates = [];
    $mw = '(?i:juin|juil|jan|ene|gen|feb|f[eé]v|mar|m[aä]r|apr|abr|avr|ma[yig]|jun|giu|jul|lug|aug|ago|ao[uû]|sep|set|oct|out|okt|ott|nov|d[eé]c|dic|dez)\p{L}*';
    preg_match_all("/(\\d{1,2})\\s*(?:st|nd|rd|th|er|°|º)?\\.?[\\s-]*(?:de\\s+|of\\s+)?($mw)|($mw)\\.?\\s+(\\d{1,2})(?:st|nd|rd|th)?\\b/u", $win, $mm, PREG_SET_ORDER);
    foreach ($mm as $m) {
        $day = $m[1] !== '' ? (int)$m[1] : (int)$m[4];
        $mon = seasonal_bonus_month($m[1] !== '' ? $m[2] : $m[3]);
        if ($mon && $day >= 1 && $day <= 31) $dates[] = sprintf('%02d-%02d', $mon, $day);
    }
    if (!$dates && preg_match("/($mw)\\s+(?:to|through|thru|until|-|–)\\s+($mw)/u", $win, $m)
        && ($a = seasonal_bonus_month($m[1])) && ($b = seasonal_bonus_month($m[2]))) {   // "June to August"
        $dates = [sprintf('%02d-01', $a), sprintf('%02d-%02d', $b, (int)date('t', mktime(0, 0, 0, $b, 1, 2027)))];
    }
    return count($dates) % 2 ? [] : array_chunk($dates, 2);
}

// ── Quarterly check ──────────────────────────────────────────────────────────

/**
 * Re-check every association that has bonus summits: fetch its manual record, and only when the
 * manual's file or version changed, download and read it again. Returns log lines.
 */
function seasonal_bonus_check(PDO $db, $delay_s = 2) {
    $overrides = require __DIR__ . '/seasonal_bonus_overrides.php';
    $path = SEASONAL_BONUS_DIR . '/rules.json';
    $old = json_decode((string)@file_get_contents($path), true)['assocs'] ?? [];
    @mkdir(SEASONAL_BONUS_DIR . '/arms', 0755, true);
    $codes = $db->query("SELECT DISTINCT SUBSTRING_INDEX(code, '/', 1) FROM sota_summit_index WHERE bonus > 0 ORDER BY 1")
                ->fetchAll(PDO::FETCH_COLUMN);
    $new = []; $log = []; $changed = 0;
    foreach ($codes as $a) {
        sleep($delay_s);
        $rec = seasonal_bonus_get('https://api2.sota.org.uk/api/associations/' . rawurlencode($a));
        $arms = $rec !== null ? (json_decode($rec, true)['arm'] ?? null) : null;
        if ($arms === null) { if (isset($old[$a])) $new[$a] = $old[$a]; $log[] = "$a: SOTA record not available, kept as before"; continue; }
        if (!$arms) { $new[$a] = ['status' => 'no manual listed']; continue; }
        $en = array_values(array_filter($arms, fn($x) => in_array(strtolower($x['language'] ?? ''), ['english', 'en'])));
        $arm = ($en ?: $arms)[0];
        $same = isset($old[$a]['file']) && $old[$a]['file'] === $arm['fileName'] && (float)$old[$a]['version'] === (float)$arm['versionNumber']
             && ($old[$a]['updated'] ?? '') === ($arm['lastUpdated'] ?? '');
        if (isset($old[$a]['file']) && !$same) {   // new manual: dashboard summits look their dates up again
            $gone = 0;
            foreach (glob(SEASONAL_BONUS_DIR . '/summits/' . preg_replace('/[^A-Za-z0-9-]/', '_', $a) . '_*.json') ?: [] as $f) $gone += (int)@unlink($f);
            if ($gone) $log[] = "$a: $gone saved summit dates cleared, they will be looked up again";
        }
        $entry = ['file' => $arm['fileName'], 'version' => $arm['versionNumber'], 'updated' => $arm['lastUpdated'] ?? ''];
        // Hand-read dates count only for the exact manual they were read from
        $ov = $overrides[$a] ?? null;
        if ($ov && $ov['file'] === $arm['fileName'] && (float)$ov['version'] === (float)$arm['versionNumber']) {
            $new[$a] = $entry + ['status' => 'read by hand', 'regions' => $ov['regions']];
            continue;
        }
        if ($same) { $new[$a] = $old[$a]; continue; }
        $changed++;
        sleep($delay_s);
        $pdf = SEASONAL_BONUS_DIR . '/arms/' . preg_replace('/[^A-Za-z0-9._-]/', '_', $a) . '.pdf';
        $file = str_contains($arm['fileName'], '%') ? $arm['fileName'] : rawurlencode($arm['fileName']);
        $bytes = seasonal_bonus_get('https://storage.sota.org.uk/arms/' . $file);
        $ranges = [];
        if ($bytes !== null && str_starts_with($bytes, '%PDF') && file_put_contents($pdf, $bytes)) {
            $ranges = seasonal_bonus_parse((string)shell_exec('pdftotext -layout ' . escapeshellarg($pdf) . ' - 2>/dev/null'));
        }
        if (count($ranges) === 1) {
            $new[$a] = $entry + ['status' => 'read automatically', 'regions' => ['*' => $ranges[0]]];
            $log[] = "$a: new manual ({$arm['fileName']} v{$arm['versionNumber']}), bonus " . implode(' to ', $ranges[0]);
        } else {
            $new[$a] = $entry + ['status' => 'needs a person'];   // badge falls back to "rules set by association"
            $log[] = "$a: NEEDS REVIEW, new manual ({$arm['fileName']} v{$arm['versionNumber']}) could not be read automatically";
        }
    }
    file_put_contents($path . '.tmp', json_encode(['checked' => date('c'), 'assocs' => $new], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    rename($path . '.tmp', $path);
    array_unshift($log, count($codes) . " associations checked, $changed with a new or changed manual");
    return $log;
}

/** GET with a timeout; body or null. */
function seasonal_bonus_get($url, $timeout = 60) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_FOLLOWLOCATION => true,
                            CURLOPT_USERAGENT => 'SOTAplanner seasonal bonus check']);
    $body = curl_exec($ch);
    $ok = $body !== false && curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
    curl_close($ch);
    return $ok ? $body : null;
}
