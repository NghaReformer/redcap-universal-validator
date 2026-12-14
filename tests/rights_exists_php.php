<?php
/**
 * rights_exists_php.php - @UVEXISTS for every kind of person who meets it.
 *
 * Each case says what the documentation promises (docs/action_tag_validation_
 * examples.md, the line is beside it) and what the module did. A line that
 * starts "FAIL" is a difference between the two.
 *
 *   php tests/rights_exists_php.php            every case
 *   php tests/rights_exists_php.php scan       the parts whose name holds "scan"
 *
 * UV_WAITS=0 counts the cases that wait for another branch as failures too.
 * With UV_MATRIX=<file> each case is also written there as a line of matrix.csv.
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require __DIR__ . '/rights_exists_world.php';

$only = $argv[1] ?? '';
$matrix = getenv('UV_MATRIX') ?: null;
if ($matrix) file_put_contents($matrix, '');
$pass = $fail = 0;
/**
 * Cases that fail until another branch is merged: what they wait for => the
 * start of their name. They are counted apart and do not fail the run. Empty
 * this list when the branches are in.
 */
$waits = [
    'the rights of the other project are read as text (fix/view-as-no-account)' => 'other project: ',
    'EXISTS-7, rights that have expired (fix/view-as-no-account)' => 'expired: ',
];
$waiting = [];
if (getenv('UV_WAITS') === '0') $waits = [];
/** One case. $person: P1..P20. $surface: page, ajax, save, audit, scan, survey, import. */
function t($case, $person, $surface, $expected, $actual, $evidence = '') {
    global $pass, $fail, $matrix, $waits, $waiting;
    $e = is_string($expected) ? $expected : json_encode($expected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $a = is_string($actual) ? $actual : json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ok = $e === $a;
    $for = null;
    foreach ($ok ? [] : $waits as $what => $start) if (strpos($case, $start) === 0) $for = $what;
    if ($for !== null) $waiting[$for] = ($waiting[$for] ?? 0) + 1;
    else $ok ? $pass++ : $fail++;
    if (!$ok && $for === null) echo "FAIL [$person $surface] $case\n     expected $e\n     got      $a\n";
    if ($matrix) {
        $h = fopen($matrix, 'a');
        fputcsv($h, [$case, $person, $surface, $e, $a, $ok ? 'pass' : 'fail', $evidence !== '' ? $evidence : 'tests/rights_exists_php.php'], ',', '"', '');
        fclose($h);
    }
}
/** Whether to run this part: every one, or those whose name holds the argument. */
function part($name) {
    global $only;
    if ($only !== '' && stripos($name, $only) === false) return false;
    echo "== $name\n";
    return true;
}

/** The rights of a person: form levels, group, more. */
function may(array $forms = [], $group = null, array $more = []) {
    return $more + ['forms' => $forms + ['enrol' => '1', 'private' => '1', 'result' => '1', 'lab' => '1'], 'group_id' => $group, 'expiration' => '', 'design' => 0];
}
/** Short form of an answer: state, reason, record, values. */
function say($a) {
    if (!is_array($a)) return 'no answer';
    if (isset($a['error'])) return 'error: ' . $a['error'] . (isset($a['why']) ? ' (' . $a['why'] . ')' : '');
    return $a['state'] . (isset($a['why']) ? ': ' . $a['why'] : '') . (isset($a['record']) ? ' record ' . $a['record'] : '')
        . (isset($a['values']) ? ' values ' . json_encode($a['values'], JSON_UNESCAPED_UNICODE) : '');
}
const BARRED = 'unknown: you do not have access to every form this lookup reads';

if (session_status() !== PHP_SESSION_ACTIVE) @session_start();

/** The study most cases use: enrolment, a private form, a result form that looks people up. */
function study() {
    W::reset();
    W::$admins = ['admin'];
    W::$p[149] = project([
        'record_id' => fld('enrol'),
        'spec'    => fld('enrol'),
        'dob'     => fld('enrol', '', 'date_ymd'),
        'sex'     => fld('enrol', '', '', 'radio', '1, Male | 2, Female'),
        'hiv'     => fld('private', '', '', 'radio', '1, Positive | 2, Negative'),
        'r_plain' => fld('result', '@UVEXISTS={"in":"[spec]"}'),
        'r_where' => fld('result', '@UVEXISTS={"in":"[spec]","where":"[hiv] = \'1\'"}'),
        'r_match' => fld('result', '@UVEXISTS={"in":"[spec]","match":{"sex":"[r_sex]"}}'),
        'r_sex'   => fld('lab', '', '', 'radio', '1, Male | 2, Female'),
        'r_ret'   => fld('result', '@UVEXISTS={"in":"[spec]","return":{"dob":"[got_dob]"}}'),
        'got_dob' => fld('result', '@READONLY', 'date_ymd'),
        'r_mret'  => fld('result', '@UVEXISTS={"in":"[spec]","match":{"sex":"[r_sex]"},"return":{"dob":"[got_m]"}}'),
        'got_m'   => fld('result', '@READONLY', 'date_ymd'),
    ]);
    // Records 1 and 2 are positive, 3 negative. 1 and 3 are in north, 2 in south, 4 in no group.
    foreach ([['1', 'S-1', '1991-01-01', '1', '1', 7], ['2', 'S-2', '1992-02-02', '2', '1', 8],
              ['3', 'S-3', '1993-03-03', '1', '2', 7], ['4', 'S-4', '1994-04-04', '2', '2', null]] as $r) {
        W::put(149, $r[0], 351, ['record_id' => $r[0], 'spec' => $r[1], 'dob' => $r[2], 'sex' => $r[3], 'hiv' => $r[4]]);
        W::group(149, $r[0], $r[5]);
    }
}

require __DIR__ . '/rights_exists_cases.php';

foreach ($waiting as $what => $n) echo "$n cases wait: $what\n";
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
