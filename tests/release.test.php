<?php
/**
 * The four places a version lives must agree, and the manifest must stay
 * readable.
 *
 *     php tests/release.test.php
 *
 * No WordPress, no database, no network.
 *
 * Why this exists. Two separate ways to break a release have now happened:
 *
 *   1. The four version spots drifting apart. CLAUDE.md has warned about it
 *      since the beginning - WordPress loops forever trying to install an
 *      update it already has - and bt-catalog has a commit called "Fix
 *      version mismatch, zip declared the old version, causing an update
 *      loop".
 *   2. The 0.32.0 release prepended a changelog entry to manifest.json as
 *      though `changelog` were a list. It is one HTML string, so that one
 *      write exploded the whole history into 13,190 single-character entries
 *      and took the file from 14 KB to 120 KB. Nothing caught it: the version
 *      and the download URL stayed correct, so updates kept working and it
 *      looked fine from the outside until somebody opened the Updates panel.
 *      bt-portal and bt-halftoner were hit the same way on the same day.
 *
 *      Prepend with string concatenation:
 *          m['changelog'] = new_entry + m['changelog']
 */

$root = dirname(__DIR__);
$main = @file_get_contents($root . '/bt-catalog/bt-catalog.php');
$raw  = @file_get_contents($root . '/manifest.json');
if ($main === false || $raw === false) { fwrite(STDERR, "cannot read sources\n"); exit(1); }

$fails = 0;
function ok($label, $cond, $extra = null) {
    global $fails;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($extra !== null ? "   $extra" : '') . "\n";
    if (!$cond) $fails++;
}

/* ---- 1. the plugin header and the constant ---------------------------- */
preg_match('/^\s*\*?\s*Version:\s*([0-9][^\s*]*)/mi', $main, $mh);
preg_match("/define\(\s*'BT_CAT_VERSION'\s*,\s*'([^']+)'\s*\)/", $main, $mc);
$header = isset($mh[1]) ? trim($mh[1]) : '';
$const  = isset($mc[1]) ? trim($mc[1]) : '';

ok('plugin header carries a version', $header !== '', $header);
ok('BT_CAT_VERSION carries a version', $const !== '', $const);
ok('header and BT_CAT_VERSION agree', $header !== '' && $header === $const, "$header vs $const");

/* ---- 2. the manifest -------------------------------------------------- */
$man = json_decode($raw, true);
ok('manifest.json parses', is_array($man));
$mver = is_array($man) && isset($man['version']) ? (string) $man['version'] : '';
ok('manifest version matches the plugin', $mver === $header, "$mver vs $header");

/* The 0.5.1 bug, in one line: a changelog that is not a string. */
$log = is_array($man) && isset($man['changelog']) ? $man['changelog'] : null;
ok('changelog is one string, not a list  <-- the 0.32.0 bug', is_string($log),
   is_string($log) ? 'string' : gettype($log));
ok('changelog is not exploded into characters',
   is_string($log) && strlen($log) > 200 && strlen($raw) < 400000,
   'manifest is ' . strlen($raw) . ' bytes');
ok('changelog leads with this version',
   is_string($log) && strpos($log, '<h4>' . $header . '</h4>') === 0);

/* ---- 3. the download URL points at THIS version's zip ----------------- */
$url = is_array($man) && isset($man['download_url']) ? (string) $man['download_url'] : '';
ok('download_url names the versioned zip',
   $url !== '' && substr($url, -strlen("bt-catalog-$header.zip")) === "bt-catalog-$header.zip", $url);
ok('download_url is a raw.githubusercontent.com URL',
   strpos($url, 'https://raw.githubusercontent.com/') === 0);

/* ---- 4. both zips exist, and the version INSIDE the zip agrees -------- */
$versioned = $root . "/bt-catalog-$header.zip";
$plain     = $root . '/bt-catalog.zip';
ok("bt-catalog-$header.zip is built", file_exists($versioned));
ok('bt-catalog.zip is built', file_exists($plain));

if (!class_exists('ZipArchive')) {
    echo "  SKIP  version inside the zip (no ZipArchive)\n";
} else {
    foreach (array($versioned, $plain) as $zp) {
        if (!file_exists($zp)) continue;
        $name = basename($zp);
        $z = new ZipArchive();
        if ($z->open($zp) !== true) { ok("$name opens", false); continue; }
        $inside = $z->getFromName('bt-catalog/bt-catalog.php');
        $z->close();
        if ($inside === false) { ok("$name holds bt-catalog/bt-catalog.php", false); continue; }
        preg_match('/^\s*\*?\s*Version:\s*([0-9][^\s*]*)/mi', $inside, $zh);
        $zv = isset($zh[1]) ? trim($zh[1]) : '';
        ok("version inside $name matches", $zv === $header, "$zv vs $header");
    }
}

echo $fails ? "\n$fails FAILED\n" : "\nall passed\n";
exit($fails ? 1 : 0);
