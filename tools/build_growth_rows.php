<?php
/**
 * tools/build_growth_rows.php - write the rows script of each bundled growth
 * table (PRF-7).
 *
 * A form whose growth check may read any row of a table used to carry the
 * whole table, 46 to 92 KB of JSON, inline on every view. For a bundled
 * table the page now names a script instead (GrowthReference::pageIndex,
 * rowsPath), which the browser caches across forms and visits. This writes
 * those scripts: one per table file of data/references/index.json, named by
 * the first 16 hex digits of the file's SHA-256, filing the rows that
 * GrowthReference::table() reads under the full SHA-256 in
 * window.INSPIRE_UV_GROWTH_ROWS, where js/engine.js looks for them.
 *
 * Each script is a copy of its table, so it says in its first lines whose
 * numbers they are and under which licence (RNG-4): the table's "source" in
 * index.json ("title", "publisher", "license", "from", "commit",
 * "licenseFile", "modified"). A bundled table without those, or whose licence
 * file is not there, stops the build: a copy must not travel without its
 * notice. "modified" is the date, YYYY-MM-DD, on which the source's files were
 * last changed into the module's layout: a licence such as the GPL asks a
 * changed copy to say that it was changed, and when (GPL-3 section 5a).
 *
 * Run it after adding or changing a bundled table, and commit js/growth/.
 * CI runs it with --check, which writes nothing and fails when a script is
 * missing, differs from what this would write, or belongs to no table.
 *
 * Usage: php tools/build_growth_rows.php [--check]
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../php/GrowthReference.php';

use INSPIRE\UniversalValidator\GrowthReference;

$check = in_array('--check', array_slice($argv, 1), true);
$root = dirname(__DIR__);
$dir = $root . '/js/growth';

$catalog = GrowthReference::catalog(null);
if ($catalog['problems']) {
    fwrite(STDERR, "the bundled references have problems:\n  " . implode("\n  ", $catalog['problems']) . "\n");
    exit(1);
}

// The notice a copy of a table carries: where the numbers come from and the
// licence they stay under, read from the table's source in index.json.
$index = json_decode((string) file_get_contents(GrowthReference::bundledDir() . '/index.json'), true);
$sources = (is_array($index) && isset($index['sources']) && is_array($index['sources'])) ? $index['sources'] : [];
$notice = function ($id, array $entry) use ($sources) {
    $key = isset($entry['source']) && is_string($entry['source']) ? $entry['source'] : '';
    $s = isset($sources[$key]) && is_array($sources[$key]) ? $sources[$key] : [];
    foreach (['title', 'publisher', 'license', 'from', 'licenseFile'] as $k) {
        if (!isset($s[$k]) || !is_string($s[$k]) || trim($s[$k]) === '' || !GrowthReference::oneLine($s[$k]) || strpos($s[$k], '*/') !== false) {
            fwrite(STDERR, 'the bundled reference "' . $id . '" has no usable "' . $k . '" in its source "' . $key
                . "\" in index.json, so its rows script would carry no licence notice\n");
            exit(1);
        }
    }
    if (!is_file(GrowthReference::bundledDir() . '/' . $s['licenseFile'])) {
        fwrite(STDERR, 'the licence file data/references/' . $s['licenseFile'] . ' of the bundled reference "' . $id . "\" is missing\n");
        exit(1);
    }
    $m = isset($s['modified']) && is_string($s['modified']) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $s['modified'], $d) ? $d : null;
    if ($m === null || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        fwrite(STDERR, 'the bundled reference "' . $id . '" has no "modified" date (YYYY-MM-DD) in its source "' . $key
            . "\" in index.json, so its rows script could not say when the source's numbers were changed into this layout\n");
        exit(1);
    }
    $commit = isset($s['commit']) && is_string($s['commit']) && preg_match('/^[0-9a-f]{7,64}$/D', $s['commit']) ? ' (commit ' . $s['commit'] . ')' : '';
    return "   These numbers are not under the module's MIT licence. They are a table of\n"
        . '   ' . $s['title'] . ', ' . $s['publisher'] . ",\n"
        . '   taken from ' . $s['from'] . $commit . ",\n"
        . '   modified on ' . $s['modified'] . " (put into the module's layout; the numbers are unchanged),\n"
        . '   and stay under its licence, ' . $s['license'] . ': data/references/' . $s['licenseFile'] . ".\n"
        . "   data/NOTICE.md says more.";
};

$want = [];  // file name => script text
foreach ($catalog['references'] as $id => $entry) {
    $path = GrowthReference::rowsPath($entry['sha256']);
    if (isset($want[basename($path)])) continue;  // two entries may share one file
    // every row checked: GrowthReference::table() trusts a bundled table by
    // its SHA-256 from here on (RNG-6)
    try {
        $table = GrowthReference::verified($entry);
    } catch (\RuntimeException $e) {
        fwrite(STDERR, 'the bundled reference "' . $id . '" cannot be used: ' . $e->getMessage() . "\n");
        exit(1);
    }
    $rows = ['scale' => $table['scale'], 'first' => $table['first'], 'male' => $table['male'], 'female' => $table['female']];
    $json = json_encode($rows);
    if ($json === false) {
        fwrite(STDERR, 'the rows of ' . $entry['file'] . " cannot be written as JSON\n");
        exit(1);
    }
    $want[basename($path)] = "/* The rows of data/references/" . $entry['file'] . " for the growth checks on a page\n"
        . "   (PRF-7). js/engine.js reads them under the table's SHA-256. Written by\n"
        . "   tools/build_growth_rows.php; do not edit.\n\n"
        . $notice($id, $entry) . " */\n"
        . '(window.INSPIRE_UV_GROWTH_ROWS = window.INSPIRE_UV_GROWTH_ROWS || {})["' . $entry['sha256'] . '"] = ' . $json . ";\n";
}
ksort($want);

$have = [];
foreach (is_dir($dir) ? scandir($dir) : [] as $f) {
    if (substr($f, -3) === '.js') $have[$f] = file_get_contents($dir . '/' . $f);
}

if ($check) {
    $bad = [];
    foreach ($want as $f => $text) {
        if (!isset($have[$f])) $bad[] = 'js/growth/' . $f . ' is missing';
        elseif ($have[$f] !== $text) $bad[] = 'js/growth/' . $f . ' differs from its table';
    }
    foreach ($have as $f => $text) {
        if (!isset($want[$f])) $bad[] = 'js/growth/' . $f . ' belongs to no bundled table';
    }
    if ($bad) {
        fwrite(STDERR, implode("\n", $bad) . "\nRun php tools/build_growth_rows.php and commit js/growth/.\n");
        exit(1);
    }
    echo count($want) . " rows scripts match their tables\n";
    exit(0);
}

if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
    fwrite(STDERR, "cannot create js/growth\n");
    exit(1);
}
foreach ($have as $f => $text) {
    if (!isset($want[$f])) unlink($dir . '/' . $f);
}
foreach ($want as $f => $text) {
    if (!isset($have[$f]) || $have[$f] !== $text) file_put_contents($dir . '/' . $f, $text);
}
echo 'wrote ' . count($want) . " rows scripts to js/growth\n";
