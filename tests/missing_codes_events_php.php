<?php
/**
 * missing_codes_events_php.php - ASSERT-6: a Missing Data Code in another event or
 * instance is read as one in the same event is. "<", ">", "<=" and ">=" give no answer,
 * "=" and "<>" read the code as it is written.
 *
 * The rule within one event is the answer sheet: the same comparison, with the second
 * value in another event, in another instance, behind a name in "references", in a set
 * of instances, or live on the page beside a reference, must give the same verdict in
 * the save audit, in the scan and in the browser. Each is tried as "assert", under
 * "not" and as "when", with the code on either side and on both. Then what an expected
 * list says about sets with a code among their members, typed dates, elapsed time and a
 * project without codes.
 *
 *   php tests/missing_codes_events_php.php
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require __DIR__ . '/rights_assert_support.php';
REDCap::$admins = ['admin'];
REDCap::$events = [351 => 'enrol_arm_1', 352 => 'follow_arm_1'];
REDCap::$eventMappings = []; $ef = [];
foreach ([351, 352] as $e) foreach (['enrol', 'visit', 'lab'] as $f) { REDCap::$eventMappings[] = ['event_id' => $e, 'form' => $f]; $ef[$e][] = $f; }
REDCap::$repeats = [352 => ['lab' => '']];
$codes = function ($text) use ($ef) {
    Project::$codes = $text;
    $GLOBALS['Proj'] = (object) ['project_id' => RA_PID, 'longitudinal' => true, 'project' => ['missing_data_codes' => $text],
        'eventInfo' => array_map(function ($n) { return ['unique_event_name' => $n, 'arm_num' => 1]; }, REDCap::$events), 'eventsForms' => $ef];
};
$codes("UNK, Unknown\n-99, Refused");

$OPS = ['<', '>=', '=', '<>'];   // with the other way round and under "not" all six
$TYPES = [   // validation => [values of the field on this form, values of the other one]
    'integer' => [['5', 'UNK'], ['4', '5', '6', 'UNK', '-99', '']],
    'number_1dp_comma_decimal' => [['5,5', 'UNK'], ['4,5', '5,5', '6,5', 'UNK']],
    'date_ymd' => [['2026-05-05', 'UNK'], ['2026-05-04', '2026-05-05', '2026-05-06', 'UNK']],
    '' => [['b', 'UNK'], ['a', 'b', 'c', 'UNK']],
];
$x = ['field' => 'x', 'event' => 'enrol_arm_1'];
/* layout => [the comparison (Y: this form, OP), "references", where the second value is saved] */
$LAYOUTS = [
    'another event' => ['[y] OP [enrol_arm_1][x]', null, 'event'],
    'another event, the other way round' => ['[enrol_arm_1][x] PO [y]', null, 'event'],
    'a name in "references"' => ['[y] OP {v}', ['v' => $x], 'event'],
    'any of one instance' => ['[y] OP [r][any-instance]', null, 'instance'],
    'all of one instance' => ['[y] OP [r][all-instances]', null, 'instance'],
    'the last instance' => ['[y] OP [r][last-instance]', null, 'instance'],
    'live on the page, beside a reference' => ["[y] OP [x] and [enrol_arm_1][k]=''", null, 'here'],
];
$FLIP = ['<' => '>', '>' => '<', '<=' => '>=', '>=' => '<=', '=' => '=', '<>' => '<>'];
$WRAP = ['"assert"' => function ($c) { return ['assert' => $c]; }, '"assert" under "not"' => function ($c) { return ['assert' => "not($c)"]; },
    '"when"' => function ($c) { return ['when' => $c, 'assert' => "[h]='never'"]; }];

$world = function ($rule, $refs, $val, $y, $v, $at) {
    $ann = '@UVASSERT=' . json_encode($rule + ['message' => 'M', 'blockSave' => 'hard'] + ($refs ? ['references' => $refs] : []));
    $dict = ra_dict(['k' => ['enrol'], 'x' => ['visit', '', $val], 'y' => ['visit', '', $val], 'h' => ['visit', $ann], 'r' => ['lab', '', $val]]);
    $rows = ['1' => [351 => ['record_id' => '1', 'enrol_complete' => '2', 'visit_complete' => '2', 'x' => $at === 'event' ? $v : ''], 352 => ['record_id' => '1', 'x' => $at === 'here' ? $v : '', 'y' => $y, 'h' => 'z', 'visit_complete' => '2']]];
    if ($at === 'instance') foreach ((array) $v as $n => $one) $rows['1']['repeat_instances'][352]['lab'][$n + 1] = ['r' => $one, 'lab_complete' => '2'];
    return ra_mod($dict, $rows, 'admin', null, ['enable-event-instance-refs' => true]);
};
/** [the save audit, the scan, the number of rules that could not be judged] */
$judge = function (...$w) use ($world) {
    list($bad, $un) = ra_save($world(...$w), 'visit', '1', 352);
    return [ra_fields($bad) === ['h'], count($world(...$w)->scanProject(RA_PID)['violations']) === 1, count($un)];
};
$jobs = []; $want = []; $sheets = [];
foreach ($TYPES as $val => list($ys, $vs)) foreach ($LAYOUTS as $layout => list($text, $refs, $at)) {
    $off = []; $seen = 0;
    foreach ($WRAP as $role => $wrap) foreach ($OPS as $op) foreach ($ys as $y) foreach ($vs as $v) {
        $sheet = $sheets["$val|$role|$op|$y|$v"] = $sheets["$val|$role|$op|$y|$v"] ?? $judge($wrap("[y] $op [x]"), null, $val, $y, $v, 'here');
        $rule = $wrap(strtr($text, ['OP' => $op, 'PO' => $FLIP[$op]]));
        $got = $judge($rule, $refs, $val, $y, $v, $at);
        $seen++;
        $say = "$role $op, " . json_encode([$y, $v]);
        if ($got !== $sheet) $off[] = $say . ': ' . json_encode($got) . ', within one event ' . json_encode($sheet);
        $m = $world($rule, $refs, $val, $y, $v, $at);
        $jobs["$val|$layout|$say"] = ra_job(ra_page($m, 'visit', '1', 'form', 352)['cfg'], [['h', 'z'], ['x', $at === 'here' ? $v : ''], ['y', $y]], [], true, ['h']);
        $want["$val|$layout|$say"] = $sheet[0];
    }
    ra_check("$layout, " . ($val === '' ? 'text' : $val) . ": the audit and the scan judge $seen comparisons as within one event", 'P1', 'audit', [], $off);
}
$off = [];
foreach (ra_doms($jobs) as $key => $st) {
    list($val, $layout, $say) = explode('|', $key, 3);
    $shown = $st[0]['fields']['h']['invalid'] === 'true';
    if ($shown !== $want[$key]) $off["$layout, " . ($val === '' ? 'text' : $val)][] = "$say: " . json_encode($shown);
}
foreach ($TYPES as $val => $_) foreach ($LAYOUTS as $layout => $_l) {
    $k = "$layout, " . ($val === '' ? 'text' : $val);
    ra_check("$k: the page judges as the audit", 'P1', 'page', [], $off[$k] ?? []);
}

// ---- what the list says, where the rule within one event has no counterpart ----
$say = function ($rule, $refs, $val, $y, $v, $at) use ($judge, $world) {
    $m = $world($rule, $refs, $val, $y, $v, $at);
    $p = ra_dom(ra_page($m, 'visit', '1', 'form', 352)['cfg'], [['h', 'z'], ['x', ''], ['y', $y]], [], true)[0]['fields']['h']['invalid'] === 'true';
    $j = $judge($rule, $refs, $val, $y, $v, $at);
    return [$j[0], $j[1], $p, $j[2]];
};
$holds = [false, false, false, 0]; $broken = [true, true, true, 0];
foreach ([
    ['a code among the members: the others decide, and one breaks "all"', '[y]<=[r][all-instances]', ['9', 'UNK', '4'], $broken],
    ['a code among the members: the others decide, and all hold', '[y]<=[r][all-instances]', ['9', 'UNK', '6'], $holds],
    ['a code gives no answer, so "any" holds, as a blank member does', '[y]>[r][any-instance]', ['9', 'UNK'], $holds],
    ['a blank member, for comparison', '[y]>[r][any-instance]', ['9', ''], $holds],
    ['"=" still finds the code', "[r][any-instance]='UNK'", ['9', 'UNK'], $holds],
    ['"<>" still finds the code', "[r][all-instances]<>'UNK'", ['9', 'UNK'], $broken],
    ['one rule asks the same set both ways', "[y]<=[r][all-instances] and [r][any-instance]='UNK'", ['9', 'UNK'], $holds],
    ['one rule asks the same set both ways, "=" first', "[r][all-instances]<>'UNK' or [y]<=[r][all-instances]", ['9', 'UNK'], $holds],
    ['two codes', '[y]<=[r][all-instances]', ['-99', 'UNK'], $holds],
] as list($name, $assert, $members, $is)) ra_check("a set of instances: $name", 'P1', 'audit', $is, $say(['assert' => $assert], null, 'integer', '5', $members, 'instance'));
$date = ['a' => ['field' => 'y', 'type' => 'date'], 'd' => ['field' => 'x', 'event' => 'enrol_arm_1', 'type' => 'date']];
$days = ['e' => ['field' => 'y', 'type' => 'date', 'elapsedFrom' => '[enrol_arm_1][x]', 'unit' => 'days']];
$back = ['e' => ['field' => 'x', 'event' => 'enrol_arm_1', 'type' => 'date', 'elapsedFrom' => '[y]', 'unit' => 'days']];
foreach ([
    ['a typed date marked with a code', '{a}<={d}', $date, 'UNK', $holds], ['a typed date that breaks the rule', '{a}<={d}', $date, '2026-05-01', $broken],
    ['elapsed time from a code', '{e}>=1', $days, 'UNK', $holds], ['elapsed time from a date', '{e}>=1', $days, '2026-05-05', $broken],
    ['elapsed time to a code', '{e}>=1', $back, 'UNK', $holds], ['elapsed time to a date', '{e}>=1', $back, '2026-05-05', $broken],
] as list($name, $assert, $refs, $v, $is)) ra_check("$name", 'P1', 'audit', $is, $say(['assert' => $assert], $refs, 'date_ymd', '2026-05-05', $v, 'event'));
ra_check('a typed date marked with a code on this page', 'P1', 'audit', $holds, $say(['assert' => '{a}<={d}'], $date, 'date_ymd', 'UNK', '2026-05-01', 'event'));
ra_check('elapsed time to a date marked with a code on this page', 'P1', 'audit', $holds, $say(['assert' => '{e}>=1'], $days, 'date_ymd', 'UNK', '2026-05-05', 'event'));
// a code typed into a date on the page is a date not entered: the page says what it says of a blank one
foreach (['UNK', ''] as $typed) {
    $p = ra_page($world(['assert' => '{a}<={d}'], $date, 'date_ymd', $typed, '2026-05-01', 'event'), 'visit', '1', 'form', 352);
    $msg = ra_text(ra_dom($p['cfg'], [['h', 'z'], ['x', ''], ['y', $typed]], [], true)[0]['fields']['h']['msg']);
    ra_check('a typed date, ' . ($typed === '' ? 'blank' : 'a code') . ' on this page: the rule holds', 'P1', 'page', '✓ OK.', $msg);
}
// a project without codes compares the text, as it always did
$codes('');
ra_check('control, a project without codes: UNK is a text, and no number is at most a text', 'P1', 'audit', $broken, $say(['assert' => '[y]<=[enrol_arm_1][x]'], null, 'integer', '5', 'UNK', 'event'));
ra_check('control, a project without codes: a set with a text', 'P1', 'audit', $broken, $say(['assert' => '[y]<=[r][all-instances]'], null, 'integer', '5', ['9', 'UNK'], 'instance'));
ra_done('missing_codes_events_php');
