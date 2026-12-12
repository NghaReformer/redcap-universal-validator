<?php
/**
 * REDCap's two ways of writing a person's rights for a form.
 *
 *   php tests/form_rights_php.php [suite ...]
 *
 * Up to 15.5 the level is 0 no access, 1 view and edit, 2 read only, 3 edit
 * survey responses. From 15.6 it is 128 no access, 129 read only, 130 view and
 * edit, with 8 (edit survey responses) and 16 (delete) added to 130. The module
 * accepted 1, 2 and 3 only, so on REDCap 17 every person who is not an
 * administrator was refused: "Could not check whether this value is already
 * recorded just now", no value of another form in a condition, no validation
 * scan (REDCap 17.0.6, 2026-12-12). Every suite stubbed the old levels, so every
 * suite passed.
 *
 * Part 1 reads the levels one by one. Part 2 runs the suites that stub form
 * rights again, with each stubbed level written the new way: what a suite
 * expects of a person must not depend on which REDCap wrote the rights. A
 * suite is rewritten into a temporary file, never in the repository: its
 * literal levels, and what its stubs of getRights() and getUserRights() answer.
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../php/Faults.php';
require_once __DIR__ . '/../php/ScanPageView.php';

use INSPIRE\UniversalValidator\ScanPageView;

$n = 0;
$fail = 0;
function check($label, $cond)
{
    global $n, $fail;
    $n++;
    if (!$cond) {
        $fail++;
        fwrite(STDERR, "FAIL: $label\n");
    }
}

// ---- 1) the levels ------------------------------------------------------------
// [level, reads the form, may change it, is a level REDCap writes]
$levels = [
    // up to 15.5
    ['0', false, false, true], ['1', true, true, true], ['2', true, false, true], ['3', true, true, true],
    // from 15.6, as REDCap's API page lists them
    ['128', false, false, true], ['129', true, false, true], ['130', true, true, true],
    ['138', true, true, true], ['146', true, true, true], ['154', true, true, true],
    // what is added to a level adds to it: no access stays no access
    ['136', false, false, true], ['144', false, false, true], ['152', false, false, true],
    // written as whole numbers
    [0, false, false, true], [1, true, true, true], [2, true, false, true],
    [128, false, false, true], [129, true, false, true], [130, true, true, true],
    // an addition REDCap has not defined yet leaves the level under it standing
    ['162', true, true, true], ['161', true, false, true], ['160', false, false, true],
    // neither read only nor view and edit
    ['131', false, false, false], ['139', false, false, false], ['255', false, false, false],
    // no level of either kind
    ['4', false, false, false], ['8', false, false, false], ['16', false, false, false], ['10', false, false, false],
    ['18', false, false, false], ['100', false, false, false], ['101', false, false, false], ['102', false, false, false],
    ['125', false, false, false], ['126', false, false, false], ['127', false, false, false], ['256', false, false, false], ['258', false, false, false],
    ['386', false, false, false], ['1300', false, false, false],
    ['', false, false, false], [' 130', false, false, false], ['130 ', false, false, false], ["130\n", false, false, false],
    ['0130', false, false, false], ['+130', false, false, false], ['-130', false, false, false], ['130.0', false, false, false],
    ['1e2', false, false, false], ['0x82', false, false, false], ['x', false, false, false],
    ['view-edit', false, false, false],
    [null, false, false, false], [true, false, false, false], [false, false, false, false],
    [130.0, false, false, false], [1.0, false, false, false], [['130'], false, false, false],
    [-1, false, false, false], [-126, false, false, false], [256, false, false, false],
];
foreach ($levels as $l) {
    $as = json_encode($l[0]) . ' (' . gettype($l[0]) . ')';
    check('level ' . $as . ($l[1] ? ' reads' : ' does not read') . ' the form', ScanPageView::formLevelReads($l[0]) === $l[1]);
    check('level ' . $as . ($l[2] ? ' changes' : ' does not change') . ' the form', ScanPageView::formLevelEdits($l[0]) === $l[2]);
    check('level ' . $as . ' is' . ($l[3] ? '' : ' not') . ' one REDCap writes', ScanPageView::formLevelKnown($l[0]) === $l[3]);
}
// "Edit survey responses": 3 up to 15.5, 8 added to view and edit from 15.6.
foreach ([['3', true], [3, true], ['138', true], [138, true], ['154', true], ['170', true],
          ['0', false], ['1', false], ['2', false], ['128', false], ['129', false], ['130', false], ['146', false],
          ['136', false], ['137', false], ['139', false], ['8', false], ['11', false], ['', false], [null, false], [true, false], ['x', false]] as $l) {
    check('level ' . json_encode($l[0]) . ($l[1] ? ' edits' : ' does not edit') . ' survey responses',
        ScanPageView::formLevelEditsResponses($l[0]) === $l[1]);
}
foreach (range(0, 300) as $v) {
    if (ScanPageView::formLevelEdits($v) && !ScanPageView::formLevelReads($v)) check("level $v: a form that may be changed may be read", false);
    if (ScanPageView::formLevelReads($v) && !ScanPageView::formLevelKnown($v)) check("level $v: a level that reads is a known one", false);
}

// ---- 2) the suites, with the levels of REDCap 15.6 and later ------------------
/**
 * $src with the levels of REDCap 15.6, and how many places were changed: '1'
 * => '130' and the rest, in each 'forms' => [form => level] literal, and in
 * what its stubs of getRights() and getUserRights() answer, for the rights a
 * suite builds another way. Any other value is left as the suite wrote it.
 */
function newLevels($src, &$count)
{
    $map = '$f = function ($v, $forms = false) use (&$f) {'
        . ' if ($forms) { foreach ($v as $k => $l) if ((is_string($l) || is_int($l)) && preg_match(\'/^[0-3]\\z/\', (string) $l)) $v[$k] = [\'128\', \'130\', \'129\', \'138\'][(int) $l]; return $v; }'
        . ' foreach ($v as $k => $x) if (is_array($x)) $v[$k] = $f($x, $k === \'forms\'); return $v; };';
    $stubs = 0;
    $src = preg_replace_callback('/public\s+(static\s+)?function\s+(getRights|getUserRights)\s*\(([^)]*)\)/', function ($m) use ($map) {
        $static = $m[1] !== '';
        return 'public ' . $m[1] . 'function ' . $m[2] . '(...$a) { $r = ' . ($static ? 'self::' : '$this->') . $m[2] . 'AsWritten(...$a); '
            . $map . ' return is_array($r) ? $f($r) : $r; }' . "\n"
            . 'public ' . $m[1] . 'function ' . $m[2] . 'AsWritten(' . $m[3] . ')';
    }, $src, -1, $stubs);
    $to = ['0' => '128', '1' => '130', '2' => '129', '3' => '138'];
    $count = $stubs;
    return preg_replace_callback('/([\'"]forms[\'"]\s*=>\s*\[)([^\[\]]*)(\])/', function ($m) use ($to, &$count) {
        $in = preg_replace_callback('/(=>\s*)([\'"]?)([0-3])\2(?=\s*(?:,|$))/', function ($p) use ($to, &$count) {
            $count++;
            return $p[1] . $p[2] . $to[$p[3]] . $p[2];
        }, $m[2]);
        return $m[1] . $in . $m[3];
    }, $src);
}

/** How many suites run at once. */
$jobs = max(1, (int) (getenv('UV_JOBS') ?: 4));
$only = array_slice(isset($argv) ? $argv : [], 1);
$waiting = [];
$levelsWritten = 0;
foreach (glob(__DIR__ . '/*_php.php') as $file) {
    $name = basename($file, '.php');
    if ($file === __FILE__ || $name === basename(__FILE__, '.php') || ($only && !in_array($name, $only, true))) continue;
    $src = newLevels(file_get_contents($file), $count);
    if ($count === 0) continue;
    $levelsWritten += $count;
    // The suite finds the module and its helpers from its own folder.
    $waiting[] = ['name' => $name, 'count' => $count, 'src' => str_replace('__DIR__', var_export(__DIR__, true), $src)];
}
$suites = count($waiting);
foreach ($only as $name) {
    check('the suite ' . $name . ' is there and stubs form rights', in_array($name, array_column($waiting, 'name'), true));
}
$running = [];
// Written files go with the run, also one that is stopped half way.
$written = [];
$folder = sys_get_temp_dir() . '/uvfr-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir($folder, 0700);
register_shutdown_function(function () use (&$written, $folder) {
    foreach ($written as $f) @unlink($f);
    @rmdir($folder);
});
while ($waiting || $running) {
    while ($waiting && count($running) < $jobs) {
        $s = array_shift($waiting);
        // Under its own name: a suite may look for the file a stub threw in.
        $s['file'] = $folder . '/' . $s['name'] . '.php';
        $s['out'] = $folder . '/' . $s['name'] . '.out';
        array_push($written, $s['file'], $s['out']);
        file_put_contents($s['file'], $s['src']);
        unset($s['src']);
        $s['proc'] = proc_open(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($s['file']),
            [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', $s['out'], 'w'], 2 => ['file', $s['out'], 'a']], $pipes);
        $running[] = $s;
    }
    foreach ($running as $i => $s) {
        $st = is_resource($s['proc']) ? proc_get_status($s['proc']) : ['running' => false, 'exitcode' => 127];
        if ($st['running']) continue;
        if (is_resource($s['proc'])) proc_close($s['proc']);
        unset($running[$i]);
        $out = preg_split('/\R/', trim((string) file_get_contents($s['out'])));
        $bad = array_values(array_filter($out, function ($l) { return strpos($l, 'FAIL') !== false; }));
        // A suite says how many checks it ran: one that ended early says nothing.
        $said = (bool) preg_grep('/\d+ (checks|PASS|passed)|ALL PASS|checks passed/i', $out);
        check($s['name'] . ' holds with the levels of REDCap 15.6 and later (' . $s['count'] . ' rewritten; exit ' . $st['exitcode'] . '; '
            . count($bad) . ' failing): ' . implode(' | ', array_slice($bad ? $bad : $out, 0, 3)), $st['exitcode'] === 0 && $said && !$bad);
    }
    usleep(20000);
}
if (!$only) {
    // A suite written another way would leave this run without a word.
    check('the suites that stub form rights were found (got ' . $suites . ', ' . $levelsWritten . ' places)', $suites >= 45 && $levelsWritten >= 250);
}

echo "form_rights_php: $n checks, $fail failure(s), $suites suites run with the levels of REDCap 15.6 and later\n";
exit($fail ? 1 : 0);
