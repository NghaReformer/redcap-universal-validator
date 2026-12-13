<?php
/**
 * rights_range_php.php - @UVRANGE for every kind of person, and the defects found on 2.6.2 (RANGE-1 and 4).
 * Runs the real module on the stub REDCap of rights_range_mock.php. The wide tables are reports/tag-tests-2026-12-12/range/probe/*.py
 * (people, rights_levels, surveys, xref, leak, locks, stale); this file keeps one check per behaviour.
 * Run: php tests/rights_range_php.php
 */
if (PHP_SAPI !== 'cli') exit;
$n = 0; $bad = 0;
function check($label, $ok, $got = null) { global $n, $bad; $n++; if (!$ok) { $bad++; echo 'FAIL: ' . $label . ($got === null ? '' : ' (got ' . json_encode($got) . ')') . "\n"; } }
function fld($form, $ann = '', $val = '', $type = 'text', $choices = '') { return ['form' => $form, 'ann' => $ann, 'validation' => $val, 'type' => $type, 'choices' => $choices]; }
$ref = ['reference' => 'who-wfa', 'sex' => '[sex]', 'male' => '1', 'female' => '2', 'age' => ['dob' => '[dob]', 'at' => '[visit_date]'], 'soft' => [-2, 2], 'hard' => [-5, 5],
    'return' => ['z' => '[wz]', 'lower' => '[wlo]', 'upper' => '[whi]']];
$dict = function (array $over = []) use ($ref) {
    return ['record_id' => fld('enrol'), 'sex' => fld('enrol', '', '', 'radio', '1, Male | 2, Female'), 'dob' => fld('enrol', '', 'date_ymd'), 'edate' => fld('enrol', '', 'date_ymd'),
        'visit_date' => fld('visit', '', 'date_ymd'), 'weight' => fld('visit', '@UVRANGE=' . json_encode($over + $ref), 'number_1dp'),
        'wz' => fld('visit', '@READONLY'), 'wlo' => fld('visit', '@READONLY'), 'whi' => fld('visit', '@READONLY')];
};
$row = ['record_id' => '1', 'sex' => '1', 'dob' => '2025-01-10', 'edate' => '2026-01-10', 'visit_date' => '2026-01-10', 'weight' => '6.6'];
$data = ['1' => ['351' => $row]];
$r = function ($v, $e) { return ['forms' => ['visit' => $v, 'enrol' => $e]]; };
$page = [['op' => 'page'], ['op' => 'save']];
$survey = [['op' => 'survey'], ['op' => 'save', 'hash' => 'HASH']];
$hb = '@UVRANGE={"soft":[13.5,17.5],"when":"[sex]=\'1\'"}';
$cases = [
    'edit both' => ['dict' => $dict(), 'data' => $data, 'user' => 'clerk', 'rights' => $r('130', '130'), 'do' => $page],
    'no right to enrol' => ['dict' => $dict(), 'data' => $data, 'user' => 'clerk', 'rights' => $r('130', '128'), 'do' => $page],
    'old codes' => ['dict' => $dict(), 'data' => $data, 'user' => 'clerk', 'rights' => $r('1', '0'), 'do' => $page],
    'view only' => ['dict' => $dict(), 'data' => $data, 'user' => 'clerk', 'rights' => $r('129', '129'), 'do' => $page],
    'survey, nobody signed in' => ['dict' => $dict(), 'data' => $data, 'user' => null, 'do' => $survey],
    'survey, a clerk without the form is signed in' => ['dict' => $dict(), 'data' => $data, 'user' => 'clerk', 'rights' => $r('128', '128'), 'do' => $survey],
    'survey, REDCap names the respondent' => ['dict' => $dict(), 'data' => $data, 'user' => '[survey respondent]', 'rights' => null, 'do' => $survey],
    'same tag on two forms' => ['dict' => ['record_id' => fld('enrol'), 'sex' => fld('enrol', '', '', 'radio', '1, Male | 2, Female'), 'hb1' => fld('enrol', $hb, 'number'), 'hb2' => fld('visit', $hb, 'number')],
        'data' => ['1' => ['351' => ['record_id' => '1', 'sex' => '1', 'hb1' => '14', 'hb2' => '12']]], 'user' => 'clerk', 'rights' => $r('130', '130'), 'do' => [['op' => 'save', 'form' => 'enrol']]],
];
$in = tempnam(sys_get_temp_dir(), 'uvr'); $out = $in . '.out';
file_put_contents($in, json_encode($cases));
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/rights_range_mock.php') . ' ' . escapeshellarg($in) . ' ' . escapeshellarg($out));
$o = json_decode((string) file_get_contents($out), true); unlink($in); unlink($out);
$wrote = function ($x) { $v = []; foreach ($x['saves'] as $s) foreach ($s as $ev) foreach ($ev as $f) $v += $f; return $v; };
$found = function ($x) { $v = []; foreach ($x['logs'] as $l) if ($l[0] === 'invalid-id-saved') $v[] = $l[1]['field'] . ' ' . $l[1]['reason']; return $v; };
$full = ['wz' => '-3.40', 'wlo' => '7.8', 'whi' => '11.9'];
foreach (['edit both' => [true, $full], 'no right to enrol' => [false, $full], 'old codes' => [false, $full], 'view only' => [true, []]] as $k => list($dob, $w)) {
    check($k . ': the date of birth is in the page only with a right to its form', (strpos($o[$k][0]['html'], '2025-01-10') !== false) === $dob);
    check($k . ': the save finds the low weight', $found($o[$k][1]) === ['weight soft-low'], $found($o[$k][1]));
    check($k . ': the returned values are written only into a form the person may edit', $wrote($o[$k][1]) == $w, $wrote($o[$k][1]));
}
foreach (['survey, nobody signed in', 'survey, a clerk without the form is signed in', 'survey, REDCap names the respondent'] as $k) {
    check($k . ': no date of birth in the page', strpos($o[$k][0]['html'], '2025-01-10') === false);
    check($k . ': the save finds the low weight', $found($o[$k][1]) === ['weight soft-low'], $found($o[$k][1]));
    check($k . ': the survey save writes the returned values (RANGE-1)', $wrote($o[$k][1]) == $full, $wrote($o[$k][1]));
}
check('saving the form of the input re-checks the same tag on another form (RANGE-4)', in_array('hb2 soft-low', $found($o['same tag on two forms'][0]), true), $found($o['same tag on two forms'][0]));
echo "rights_range_php: $n checks, $bad failure(s)\n";
exit($bad ? 1 : 0);
