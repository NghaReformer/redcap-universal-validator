<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * rights_delta_php.php: @UVDELTA for every kind of person (tag test 2026-12-12).
 *
 *   php tests/rights_delta_php.php [matrix.csv]
 *
 * Each check is one row: case, person, surface, expected, actual, result, evidence.
 * A secret earlier value is a number found nowhere else (61.237), so a plain text
 * search of the page source, an endpoint answer or a log entry shows a leak.
 */
require __DIR__ . '/rights_delta_base.php';
use INSPIRE\UniversalValidator\UniversalValidator;

$rows = []; $failed = 0;
function row($case, $person, $surface, $want, $got, $evidence = '') {
    global $rows, $failed;
    $norm = function ($v) use (&$norm) { if (is_array($v) && array_keys($v) !== range(0, count($v) - 1)) ksort($v); return $v; };
    $want = $norm($want); $got = $norm($got);
    $ok = $want === $got; if (!$ok) $failed++;
    $t = function ($v) { return is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR); };
    $rows[] = [$case, $person, $surface, $t($want), $t($got), $ok ? 'pass' : 'fail', $evidence ?: 'tests/rights_delta_php.php'];
    if (!$ok) fwrite(STDERR, "FAIL [$person] $case ($surface)\n   want " . $t($want) . "\n   got  " . $t($got) . "\n");
}

const SECRET = '61.237';      // saved at enrolment on the form "sec"
const PRIOR  = '70.4';        // saved at visit 1 on the form with the tag
shape([11 => ['enrol_arm_1', 1, ['en', 'sec'], null], 5 => ['visit1_arm_1', 1, ['vf', 'other'], null],
       7 => ['visit2_arm_1', 1, ['vf', 'other'], null], 6 => ['visit3_arm_1', 1, ['vf', 'other'], null]]);
$D = ['record_id' => fld('en'), 'w_en' => fld('en', '', 'number'),
    'w_sec' => fld('sec', '', 'number'), 'flag' => fld('sec', '', 'integer'),
    'w0'   => fld('vf', '', 'number'),
    'same' => fld('vf', '@UVDELTA={"vs":"[w0]","max":5,"unit":"kg","blockSave":"hard"}', 'number'),
    'prev' => fld('vf', '@UVDELTA={"vs":"previous-event","maxPct":10,"unit":"kg","blockSave":"hard"}', 'number'),
    'sec'  => fld('vf', '@UVDELTA={"vs":"[enrol_arm_1][w_sec]","max":5,"unit":"kg","blockSave":"hard"}', 'number'),
    'gate' => fld('vf', '@UVDELTA={"vs":"previous-event","max":5,"when":"[enrol_arm_1][flag]=\'1\'"}', 'number'),
    'gcmp' => fld('vf', '@UVDELTA={"vs":"previous-event","max":5,"when":"[enrol_arm_1][w_sec]<[gcmp]"}', 'number'),
    'o_w'  => fld('other', '', 'number')];
$ROWS = ['9' => [
    11 => ['record_id' => '9', 'w_en' => '60', 'w_sec' => SECRET, 'flag' => '1', 'redcap_data_access_group' => 'north'],
    5 => ['record_id' => '9', 'w0' => '70', 'same' => '71', 'prev' => PRIOR, 'sec' => '62', 'gate' => '70.9', 'gcmp' => '70.8'],
    7 => ['record_id' => '9', 'w0' => '70', 'same' => '80', 'prev' => '90', 'sec' => '99', 'gate' => '90', 'gcmp' => '90'],
]];
/** A classic project: the secret form is another form of the same event. */
$CD = ['record_id' => fld('en'), 'w_sec' => fld('sec', '', 'number'), 'flag' => fld('sec', '', 'integer'), 'w0' => fld('vf', '', 'number'),
    'sec' => fld('vf', '@UVDELTA={"vs":"[w_sec]","max":5,"unit":"kg","blockSave":"hard"}', 'number'),
    'gate' => fld('vf', '@UVDELTA={"vs":"[w0]","max":5,"blockSave":"hard","when":"[flag]=\'1\'"}', 'number')];
$CROWS = ['9' => [3 => ['record_id' => '9', 'w_sec' => SECRET, 'flag' => '1', 'w0' => '70', 'sec' => '99', 'gate' => '90']]];
$LONG = function () { shape([11 => ['enrol_arm_1', 1, ['en', 'sec'], null], 5 => ['visit1_arm_1', 1, ['vf', 'other'], null],
       7 => ['visit2_arm_1', 1, ['vf', 'other'], null], 6 => ['visit3_arm_1', 1, ['vf', 'other'], null]]); };
$CLASSIC = function () { shape([3 => ['event_1_arm_1', 1, ['en', 'sec', 'vf'], null]]); };

/** What one page gives one person: the operand of each field, and whether a secret is in the source. */
$see = function ($ctx = 'form', array $settings = []) use ($D, $ROWS) {
    $p = pageOf(module($D, $ROWS, $settings), $ctx, '9', 'vf', 7);
    $op = []; foreach (['same', 'prev', 'sec', 'gate', 'gcmp'] as $f) {
        $r = ruleOn($p['cfg'], $f);
        $op[$f] = $r === null ? 'no rule' : (!empty($r['configError']) ? 'error' : (!empty($r['deferred']) ? 'deferred' : (isset($r['deltaVsOp']) ? implode(':', array_map('strval', $r['deltaVsOp'])) : 'none')));
    }
    $op['secret in source'] = strpos($p['html'], SECRET) !== false;
    return $op;
};
/** What a save of visit 2 finds, whoever makes it: the audit does not depend on the person. */
$saves = function ($hash = null) use ($D, $ROWS) {
    $m = module($D, $ROWS);
    $m->redcap_save_record(PID, '9', 'vf', 7, null, $hash, null, 1);
    $l = logged($m); $o = [];
    foreach ($l['found'] as $k => $f) $o[substr($k, strrpos($k, '|') + 1)] = $f[0]['reason'];
    ksort($o); $o['problems'] = count($l['problems']);
    $o['log names the secret'] = strpos(json_encode($m->logCalls), SECRET) !== false;
    return $o;
};
$ALLUP = ['gate' => 'up', 'gcmp' => 'up', 'prev' => 'up', 'same' => 'up', 'sec' => 'up', 'problems' => 0, 'log names the secret' => false];
$FULL = ['same' => 'ref:w0:', 'prev' => 'lit:' . PRIOR, 'sec' => 'lit:' . SECRET, 'gate' => 'lit:70.9', 'gcmp' => 'lit:70.8', 'secret in source' => true];
// no right to "sec": its value, and what a comparison with it says, stay on the server
// 2.8.0 (ASSERT-2): whether a "when" on that form holds is not told either
$BARRED = ['sec' => 'withheld', 'gcmp' => 'deferred', 'gate' => 'deferred', 'secret in source' => false] + $FULL;
// 2.7.4: a record of another group, and rights that cannot be read, give a page with no rule of the module
$NONE = ['same' => 'no rule', 'prev' => 'no rule', 'sec' => 'no rule', 'gate' => 'no rule', 'gcmp' => 'no rule', 'secret in source' => false];
$forms = function ($sec = '1', $vf = '1', $other = '1') { return ['en' => '1', 'sec' => $sec, 'vf' => $vf, 'other' => $other]; };
$rights = function (array $forms, $group = null, array $more = []) {
    return $more + ['forms' => $forms, 'group_id' => $group, 'expiration' => '', 'design' => '0', 'data_export_tool' => '1'];
};
$ROLE = ['role_id' => 5, 'role_name' => 'Data entry', 'unique_role_name' => 'U-527D39JXAC'];

// ---- P1 to P10, P14 and P20: who they are -----------------------------------------------
$PEOPLE = [   // label => [name, admin, design, rights, what the page gives]
    'P1 administrator' => ['admin', true, true, null, $FULL],
    'P1 administrator with a rights row that bars the form' => ['admin', true, true, $rights($forms('0')), $FULL],
    'P2 administrator viewing as a person with access' => ['viewed', false, false, $rights($forms()), $FULL],
    'P2 administrator viewing as a person barred from the form' => ['viewed', false, false, $rights($forms('0')), $BARRED],
    'P3 designer, no group' => ['dora', false, true, $rights($forms()), $FULL],
    'P3 designer barred from the form' => ['dora', false, true, $rights($forms('0')), $BARRED],
    'P4 designer in a group' => ['dora', false, true, $rights($forms(), 7), $FULL],
    'P5 clerk, no group' => ['clerk', false, false, $rights($forms()), $FULL],
    'P6 clerk in a group' => ['clerk', false, false, $rights($forms(), 7), $FULL],
    'P6 clerk in a group, barred from the form' => ['clerk', false, false, $rights($forms('0'), 7), $BARRED],
    'P7 role, no group' => ['clerk', false, false, $rights($forms(), null, $ROLE), $FULL],
    'P8 role in a group' => ['clerk', false, false, $rights($forms(), 7, $ROLE), $FULL],
    'P8 role that bars the form' => ['clerk', false, false, $rights($forms('0'), 7, $ROLE), $BARRED],
    'P9 group switched to the other' => ['clerk', false, false, $rights($forms(), 8), $NONE],
    'P14 no create, rename or delete right' => ['clerk', false, false, $rights($forms(), null, ['record_create' => '0', 'record_rename' => '0', 'record_delete' => '0']), $FULL],
    'P14 may lock and e-sign' => ['clerk', false, false, $rights($forms(), null, ['lock_record' => '2', 'lock_record_customize' => '1']), $FULL],
    'P13 export none' => ['clerk', false, false, $rights($forms(), null, ['data_export_tool' => '0', 'forms_export' => ['sec' => '0', 'vf' => '0']]), $FULL],
    'P13 export de-identified' => ['clerk', false, false, $rights($forms(), null, ['data_export_tool' => '2', 'forms_export' => ['sec' => '2', 'vf' => '2']]), $FULL],
    'P13 export without identifiers' => ['clerk', false, false, $rights($forms(), null, ['data_export_tool' => '3', 'forms_export' => ['sec' => '3', 'vf' => '3']]), $FULL],
    'P13 export full' => ['clerk', false, false, $rights($forms(), null, ['data_export_tool' => '1', 'forms_export' => ['sec' => '1', 'vf' => '1']]), $FULL],
    'P18 double data entry person 1' => ['clerk', false, false, $rights($forms(), null, ['double_data' => '1']), $FULL],
    'P18 double data entry person 2' => ['clerk', false, false, $rights($forms(), null, ['double_data' => '2']), $FULL],
];
foreach (['ANNA.Smith', 'anna@site.example.org', 'jösé', '12345', "o'neil", 'ＡＢ'] as $odd) {
    $PEOPLE['P20 username ' . $odd] = [$odd, false, false, $rights($forms()), $FULL];
    $PEOPLE['P20 username ' . $odd . ', barred from the form'] = [$odd, false, false, $rights($forms('0')), $BARRED];
}
foreach ($PEOPLE as $who => list($n, $adm, $des, $r, $want)) {
    person($n, $adm, $des, $r);
    row('what the form gives for five rules', $who, 'page', $want, $see());
    row('a save of five values past their limits', $who, 'save', $ALLUP, $saves());
}

// ---- P11 and P12: each rights level, on each form, in both code generations --------------
$LEVELS = [['0', false], ['1', true], ['2', true], ['3', true], [0, false], [1, true], [2, true], [3, true],
    ['128', false], ['129', true], ['130', true], ['136', false], ['137', true], ['138', true], ['144', false], ['145', true], ['146', true], ['152', false], ['154', true],
    [128, false], [129, true], [130, true], [138, true], [146, true], [154, true],
    ['131', false], ['127', false], ['999', false], ['', false], [null, false], ['view', false], [true, false], ['MISSING', false]];
foreach ($LEVELS as list($l, $reads)) {
    $name = json_encode($l) . ' (' . gettype($l) . ')';
    foreach (['1', '130'] as $gen) {   // the other forms in the old codes, then in the new ones: mixed in one project
        $f = ['en' => $gen, 'sec' => $l, 'vf' => $gen, 'other' => $gen];
        if ($l === 'MISSING') unset($f['sec']);
        person('clerk', false, false, $rights($f));
        row("level $name on the form of the earlier value, the others $gen", $reads ? 'P11b P12 may read it' : 'P11b P12 may not read it', 'page', $reads ? $FULL : $BARRED, $see());
    }
    // the classic path: "vs" on another form of the same event, and that form named in "when" alone
    $CLASSIC();
    person('clerk', false, false, $rights($l === 'MISSING' ? ['vf' => '130'] : ['sec' => $l, 'vf' => '130']));
    $p = pageOf(module($CD, $CROWS, ['enable-event-instance-refs' => false]), 'form', '9', 'vf', 3);
    $r = ruleOn($p['cfg'], 'sec');
    row("classic project: level $name on the form of the earlier value", $reads ? 'P11b P12 may read it' : 'P11b P12 may not read it', 'page',
        [$reads ? ['lit', SECRET] : ['withheld'], $reads], [$r['deltaVsOp'] ?? null, strpos($p['html'], SECRET) !== false]);
    $g = ruleOn($p['cfg'], 'gate');
    row("classic project: level $name on a form named only in \"when\": deferred when it may not be read (2.8.0)", 'P11c P12', 'page',
        [['ref', 'w0', null], !$reads], [$g['deltaVsOp'] ?? null, !empty($g['deferred'])]);
    $LONG();
}
person('clerk', false, false, $rights([]));
row('an empty form rights array: nothing of another entry is sent', 'P12', 'page', false, $see()['secret in source']);
person('clerk', false, false, ['group_id' => null]);
row('rights with no form list at all: nothing of another entry is sent', 'P12', 'page', false, $see()['secret in source']);
// the form with the tag itself
foreach ([['1', true], ['2', true], ['3', true], ['129', true], ['130', true], ['138', true], ['154', true]] as list($l, $reads)) {
    person('clerk', false, false, $rights($forms('1', $l)));
    row("level $l on the form with the tag", 'P11a', 'page', $FULL, $see());
}
// shared reference fields: a plain [field] only
$CLASSIC();
person('clerk', false, false, $rights(['vf' => '130', 'sec' => '128']));
$p = pageOf(module($CD, $CROWS, ['enable-event-instance-refs' => false, 'shared-reference-fields' => 'w_sec']), 'form', '9', 'vf', 3);
row('the project shares the field: the person barred from its form gets it (ex:5178)', 'P11b', 'page', ['lit', SECRET], ruleOn($p['cfg'], 'sec')['deltaVsOp'] ?? null);
$p = pageOf(module($CD, $CROWS, ['enable-event-instance-refs' => false, 'shared-reference-fields' => 'w_sec']), 'survey', '9', 'vf', 3);
row('...a survey never does', 'P16', 'survey', [false, false], [strpos($p['html'], SECRET) !== false, isset(ruleOn($p['cfg'], 'sec')['deltaVs'])]);
$LONG();
person('clerk', false, false, $rights($forms('0')));
row('...and, since 2.8.0, a reference with an event too', 'P11b', 'page', 'lit:' . SECRET, $see('form', ['shared-reference-fields' => 'w_sec'])['sec']);

// ---- P15: expired, removed, unreadable ----------------------------------------------------
person('clerk', false, false, $rights($forms(), null, ['expiration' => '2020-01-01']));
row('rights that expired (REDCap turns the person away before the page): no other form is read', 'P15 expired', 'page', ['same' => 'ref:w0:', 'prev' => 'withheld', 'sec' => 'withheld', 'gate' => 'deferred', 'gcmp' => 'deferred', 'secret in source' => false], $see());
foreach (['P15 removed from the project' => [null, false], 'P15 rights that cannot be read' => [$rights($forms()), true]] as $who => list($r, $throws)) {
    person('clerk', false, false, $r, $throws);
    $got = $see();
    row('nothing of the form they may not be able to read', $who, 'page', false, $got['secret in source']);
    row('a save is audited in full', $who, 'save', $ALLUP, $saves());
    $p = pageOf(module($D, $ROWS), 'form', '9', 'vf', 7);
    row('the page carries no rule of the module (2.7.4); the save is still audited', $who, 'page', 'no rule', $got['prev']);
}

// ---- P10: record in another group, in none, moved ------------------------------------------
foreach (['in another group' => 'south', 'in no group' => '', 'moved while the page was open' => 'east'] as $w => $g) {
    $keep = $ROWS; $ROWS['9'][11]['redcap_data_access_group'] = $g;
    person('clerk', false, false, $rights($forms(), 7));
    $m = module($D, $ROWS); $m->redcap_save_record(PID, '9', 'vf', 7, 7, null, null, 1);
    row('a save of a record ' . $w . ': the five findings, no value of another entry in the log', 'P10', 'save', [5, false],
        [count(logged($m)['found']), strpos(json_encode($m->logCalls), SECRET) !== false]);
    $ROWS = $keep;
}

// ---- P16: surveys ---------------------------------------------------------------------------
$SURVEY = ['same' => 'ref:w0:', 'prev' => 'withheld', 'sec' => 'withheld', 'gate' => 'deferred', 'gcmp' => 'deferred', 'secret in source' => false];
foreach (['P16 respondent' => [null, false, null], 'P16 survey opened where an administrator is signed in' => ['admin', true, null],
          'P16 survey opened where a clerk is signed in' => ['clerk', false, $rights($forms())]] as $who => list($n, $adm, $r)) {
    person($n, $adm, false, $r);
    row('what the survey page gives for five rules', $who, 'survey', $SURVEY, $see('survey'));
    $h = pageOf(module($D, $ROWS), 'survey', '9', 'vf', 7);
    $src = json_encode($h['cfg']);
    row('the survey page source names no event, no other form and no earlier value', $who, 'survey', [],
        array_values(array_filter(['visit1_arm_1', 'enrol_arm_1', PRIOR, SECRET, 'w_sec', 'previous-event', 'flag'], function ($t) use ($src) { return strpos($src, $t) !== false; })));
    // 2.8.0: each rule whose "when" reads another form leaves the designer a note that the survey page does not judge it
    row('a respondent\'s save is audited in full', $who, 'save', ['problems' => 2] + $ALLUP, $saves('hash'));
}

// ---- the endpoint: any field, record, event ---------------------------------------------------
foreach (['P6 clerk barred from the form' => ['clerk', false, $rights($forms('0'), 8)], 'P16 respondent' => [null, false, null], 'P1 administrator' => ['admin', true, null]] as $who => list($n, $adm, $r)) {
    person($n, $adm, false, $r);
    $leak = [];
    foreach (['unique-check', 'exists-check', 'lookup-batch', 'scan-status', 'scan-findings'] as $act) foreach (['prev', 'sec', 'w_sec', 'gcmp'] as $f) {
        if ($adm && strpos($act, 'scan') === 0) continue;
        $pay = $act === 'lookup-batch' ? ['items' => [['action' => 'exists-check', 'payload' => ['field' => $f, 'values' => [$f => '90']]]]] : ['field' => $f, 'values' => [$f => '90'], 'run_id' => 1];
        try { $a = module($D, $ROWS)->redcap_module_ajax($act, $pay, PID, '9', 'vf', 7, 1, $n ? null : 'hash', null, null, '', '', $n, 8); } catch (\Throwable $e) { $a = $e->getMessage(); }
        $j = json_encode($a);
        if (strpos($j, SECRET) !== false || strpos($j, PRIOR) !== false) $leak[] = "$act $f: $j";
    }
    row('the endpoint called by hand for delta fields tells no earlier value', $who, 'ajax', [], $leak);
}

// ---- P17: paths with no page ------------------------------------------------------------------
person(null, false, false, null);
$m = module($D, $ROWS); $m->redcap_save_record(PID, '9', null, 7, null, null, null, 1);
row('a save with no instrument (API, import, cron)', 'P17 import or API where REDCap runs the save hook', 'import', 5, count(logged($m)['found']));
$sc = function () use ($D, $ROWS) { $o = []; foreach (module($D, $ROWS)->scanProject(PID)['violations'] as $v) if ($v['type'] === 'delta') $o[] = $v['event_id'] . ' ' . $v['field'] . ' ' . $v['reason']; sort($o); return $o; };
row('the scan finds what the save found', 'P17 scan', 'scan', ['7 gate up', '7 gcmp up', '7 prev up', '7 same up', '7 sec up'], $sc());
$m = module($D, $ROWS); $ctx = $m->durableScanContext(PID, ['generation' => null]);
$got = $ctx['read'](['9']);
$dur = $m->durableEvaluateRecord($ctx['plan'], PID, '9', $got['data']['9'], 1, str_repeat('k', 32), $ctx['plan']['ruleIds']);
$txt = json_encode($dur, JSON_PARTIAL_OUTPUT_ON_ERROR);
row('the stored scan, as pages/scan.php runs it, finds the same five and stores no value of the earlier entry', 'P17 scan', 'scan', [5, false],
    [count($dur['findings'] ?? $dur), strpos($txt, SECRET) !== false]);
// who may run and read a scan that reads a form: every form a rule reads counts
$plan = new \ReflectionMethod(UniversalValidator::class, 'scanPlan'); $plan->setAccessible(true);
$mayScan = function ($rights, $dict = null) use ($plan, $D, $ROWS) {
    $own = $plan->invoke(module($dict ?: $D, $ROWS), PID, [])['ownership'];
    $a = \INSPIRE\UniversalValidator\Scan\ScanAuthorization::mayStart($rights, array_values(array_unique(array_filter($own))), in_array(null, $own, true));
    return [$a['ok'], $a['ok'] ? '' : (string) $a['why']];
};
$noSec = 'this scan reads instrument(s) you do not have access to, so the whole report is refused rather than quietly narrowed: sec';
$des = function ($sec, $group = null, array $more = []) use ($rights, $forms) { return $rights($forms($sec), $group, $more + ['design' => '1', 'forms_export' => ['en' => '1', 'sec' => '1', 'vf' => '1', 'other' => '1']]); };
foreach ($LEVELS as list($l, $reads)) {
    $r = $des($l); if ($l === 'MISSING') unset($r['forms']['sec']);
    row('who may start a scan: level ' . json_encode($l) . ' (' . gettype($l) . ') on the form of the earlier value', 'P3 P11b P12', 'scan', $reads ? [true, ''] : [false, $noSec], $mayScan($r));
}
row('who may start a scan: an administrator with no rights row', 'P1', 'scan', [true, ''], $mayScan(['superUser' => true, 'design' => '1', 'group_id' => null, 'data_export_tool' => '1']));
row('who may start a scan: a designer in a group (the group check follows in ScanService)', 'P4', 'scan', [true, ''], $mayScan($des('1', 7)));
row('who may start a scan: no design right', 'P5 P6 P7 P8', 'scan', [false, 'you need project design rights to use the validation scan'], $mayScan($rights($forms())));
foreach (['0', '2', '3'] as $x) row("who may start a scan: export level $x on the form of the earlier value", 'P13', 'scan', false,
    $mayScan($des('1', null, ['data_export_tool' => '1', 'forms_export' => ['en' => '1', 'sec' => $x, 'vf' => '1', 'other' => '1']]))[0]);
row('who may start a scan: rights that cannot be read', 'P15', 'scan', [false, 'your rights could not be read, so the scan was not run'], $mayScan(null));
// the form is read only by "when", and only by a tag on another visit's field
$only = ['record_id' => fld('en'), 'flag' => fld('sec', '', 'integer'), 'w' => fld('vf', '@UVDELTA={"vs":"previous-event","max":5,"when":"[enrol_arm_1][flag]=\'1\'"}', 'number')];
row('who may start a scan: the barred form is named only in "when"', 'P3 P11c', 'scan', [false, $noSec], $mayScan($des('128'), $only));

// ---- P18: double data entry keeps one copy of a record per person ("9--1", "9--2") and the merged "9" ----
foreach (['1' => '9--1', '2' => '9--2'] as $dde => $rec) {
    person('clerk', false, false, $rights($forms(), null, ['double_data' => $dde]));
    $two = ['9--1' => $ROWS['9'], '9--2' => $ROWS['9'], '9' => $ROWS['9']];
    foreach (['9--1' => '70.1', '9--2' => '70.2', '9' => '70.3'] as $k => $v) $two[$k][5]['prev'] = $v;
    $p = pageOf(module($D, $two), 'form', $rec, 'vf', 7);
    row("double data entry person $dde: the earlier value of their own copy", 'P18', 'page', ['lit', $dde === 1 ? '70.1' : '70.2'], ruleOn($p['cfg'], 'prev')['deltaVsOp'] ?? null);
    $m = module($D, $two); $m->redcap_save_record(PID, $rec, 'vf', 7, null, null, null, 1);
    row("double data entry person $dde: the save of their own copy", 'P18', 'save', 5, count(logged($m)['found']));
}
person('admin', true, true, null);
$m = module($D, ['9' => $ROWS['9']]); $m->redcap_save_record(PID, '9', null, 7, null, null, null, 1);
row('the merged record, saved with no instrument', 'P18', 'save', 5, count(logged($m)['found']));

// ---- two tabs: visit 1 is corrected while visit 2 is open ----
$late = $ROWS; $late['9'][5]['prev'] = '89.5';
person('clerk', false, false, $rights($forms()));
$m = module($D, $late); $m->redcap_save_record(PID, '9', 'vf', 7, null, null, null, 1);
row('visit 1 corrected to 89.5 in another tab: the check after the save uses 89.5, not the 70.4 the page was opened with', 'P5 two tabs', 'save', false,
    isset(logged($m)['found']['7|1|prev']));

// ---- P19: project status ----------------------------------------------------------------------
foreach (['0' => 'development', '1' => 'production', '2' => 'analysis or cleanup', '3' => 'completed'] as $st => $w) {
    $GLOBALS['status'] = (int) $st; $GLOBALS['draft_mode'] = $st === '1' ? 1 : 0;
    person('clerk', false, false, $rights($forms()));
    row('the page in a project in ' . $w, 'P19', 'page', $FULL, $see());
    row('the save in a project in ' . $w, 'P19', 'save', $ALLUP, $saves());
}

if (isset($argv[1])) { $h = fopen($argv[1], 'w'); foreach ($rows as $r) fputcsv($h, $r, ',', '"', ''); fclose($h); }
printf("rights_delta_php: %d checks, %d failure(s)\n", count($rows), $failed);
exit($failed ? 1 : 0);
