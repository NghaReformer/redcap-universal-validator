<?php
/**
 * rights_assert_findings_php.php - one block per finding of the @UVASSERT report, each
 * with its control. A block fails while the defect is there. ASSERT-2 and ASSERT-6 were
 * questions about what the guide promised; the user decided both on 2026-12-14.
 *
 *   php tests/rights_assert_findings_php.php
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require __DIR__ . '/rights_assert_support.php';
REDCap::$admins = ['admin']; REDCap::$designers = ['designer'];
$J = function (array $r) { return '@UVASSERT=' . json_encode($r); };
$clerk = ra_person(['visit' => '130', 'barred' => '128', 'enrol' => '130']);
$says = function ($m, $value = 'x', $ctx = 'form') { return ra_dom(ra_page($m, 'visit', '1', $ctx)['cfg'], [['h', $value]], [], true)[0]; };

// ---- ASSERT-2: a comparison with a fixed value of a form the person may not open ----------------
$spec = ['arm' => ['barred', '', '', 'radio', '1, Placebo | 2, Treatment'], 'h' => ['visit', $J(['assert' => "[arm]='2'", 'message' => 'Not for this person'])]];
$saw = [];
foreach (['1', '2'] as $arm) {
    $m = ra_mod(ra_dict($spec), ['1' => [351 => ['record_id' => '1', 'arm' => $arm, 'h' => 'x']]], 'clerk', $clerk);
    $saw[] = ra_text($says($m)['fields']['h']['msg']);
}
ra_check('ASSERT-2: a clerk who may not open the form does not see whether a comparison with a fixed value holds', 'P11', 'page', 1, count(array_unique($saw)), json_encode($saw, JSON_UNESCAPED_UNICODE));
ra_check('ASSERT-2: the clerk reads that the check is made after the save', 'P11', 'page', true, strpos((string) $saw[0], 'checked after the record is saved') !== false, (string) $saw[0]);
ra_check('ASSERT-2 control: the audit logs the broken rule', 'P11', 'audit', [['h'], []], array_map(function ($arm) use ($spec, $clerk) {
    return ra_fields(ra_save(ra_mod(ra_dict($spec), ['1' => [351 => ['record_id' => '1', 'arm' => $arm, 'h' => 'x']]], 'clerk', $clerk), 'visit')[0]);
}, ['1', '2']));

// ---- ASSERT-3: the check is left to the save, and nobody says so ---------------------------------
$spec = ['low' => ['barred', '', 'integer'], 'h' => ['visit', $J(['assert' => '[h]>=[low]', 'message' => 'Too low', 'blockSave' => 'hard']), 'integer']];
$data = ['1' => [351 => ['record_id' => '1', 'low' => '437', 'h' => '400']]];
$full = ra_person(['visit' => '130', 'barred' => '130', 'enrol' => '130']);
ra_check('ASSERT-3 control: a clerk who may open the form sees the message', 'P5', 'page', true, strpos((string) $says(ra_mod(ra_dict($spec), $data, 'clerk', $full), '400')['fields']['h']['msg'], 'Too low') !== false);
$st = $says(ra_mod(ra_dict($spec), $data, 'clerk', $clerk), '400');
ra_check('ASSERT-3: a clerk who may not is told the check is made after the save', 'P11', 'page', true, stripos((string) ra_text($st['fields']['h']['msg']), 'saved') !== false, 'shown: ' . json_encode($st['fields']['h']['msg']));
list($i) = ra_save(ra_mod(ra_dict($spec), $data, 'clerk', $clerk), 'visit');
ra_check('ASSERT-3 control: the audit logs it', 'P11', 'audit', ['h'], ra_fields($i));

// ---- ASSERT-4: identical tags on two forms --------------------------------------------------------
foreach (['identical tags' => ['M', 'M'], 'control: another message' => ['M', 'M2']] as $n => list($m1, $m2)) {
    $spec = ['e' => ['enrol', $J(['assert' => '[v]>=[e]', 'message' => $m1]), 'date_ymd'], 'v' => ['visit', $J(['assert' => '[v]>=[e]', 'message' => $m2]), 'date_ymd']];
    $m = ra_mod(ra_dict($spec), ['1' => [351 => ['record_id' => '1', 'e' => '2026-06-09', 'v' => '2026-06-01']]], 'admin');
    list($i) = ra_save($m, 'enrol');
    ra_check("ASSERT-4, $n: saving the first form logs the field of the second too", 'P1', 'audit', ['e', 'v'], ra_fields($i));
    ra_check("ASSERT-4, $n: the scan", 'P17', 'scan', 2, count($m->scanProject(RA_PID)['violations']));
}

// ---- ASSERT-5: a correct pair on a repeating form is logged as "not checked" ---------------------
REDCap::$repeats = [351 => ['lab' => '']];
foreach (['control: no rule reads the saved form' => '', 'another rule reads the saved form' => $J(['assert' => '[lo]>=[v]', 'message' => 'M'])] as $n => $lo) {
    $spec = ['v' => ['visit', '', 'integer'], 'lo' => ['lab', $lo, 'integer'], 'hi' => ['lab', $J(['assert' => '[hi]>=[lo]', 'message' => 'M']), 'integer']];
    $mk = function ($v) use ($spec) { return ra_mod(ra_dict($spec), ['1' => [351 => ['record_id' => '1', 'v' => $v], 'repeat_instances' => [351 => ['lab' => [1 => ['lo' => '1', 'hi' => '2']]]]]], 'admin'); };
    list($i, $u) = ra_save($mk('1'), 'visit');
    ra_check("ASSERT-5, $n: saving \"visit\" logs no check that could not be made", 'P1', 'audit', [], array_map(function ($x) { return $x['fields'] . ': ' . substr($x['why'], 0, 60); }, $u));
    list($i, $u) = ra_save($mk('1'), 'lab');
    ra_check("ASSERT-5, $n, control: saving the form of the pair logs nothing", 'P1', 'audit', [0, 0], [count($i), count($u)]);
}
REDCap::$repeats = [];

// ---- ASSERT-6: a Missing Data Code in another event ----------------------------------------------
REDCap::$events = [351 => 'enrol_arm_1', 352 => 'follow_arm_1']; REDCap::$eventMappings = [];
foreach ([351, 352] as $e) foreach (['enrol', 'visit'] as $f) REDCap::$eventMappings[] = ['event_id' => $e, 'form' => $f];
Project::$codes = "UNK, Unknown";
$GLOBALS['Proj'] = (object) ['project_id' => RA_PID, 'longitudinal' => true, 'project' => ['missing_data_codes' => Project::$codes],
    'eventInfo' => [351 => ['unique_event_name' => 'enrol_arm_1', 'arm_num' => 1], 352 => ['unique_event_name' => 'follow_arm_1', 'arm_num' => 1]],
    'eventsForms' => [351 => ['enrol', 'visit'], 352 => ['enrol', 'visit']]];
foreach (['[h]<=[maxd]' => 'control: the same event', '[h]<=[enrol_arm_1][maxd]' => 'another event'] as $expr => $n) {
    $evt = $n === 'another event' ? 352 : 351;
    $rows = ['1' => [351 => ['record_id' => '1', 'maxd' => 'UNK'], 352 => ['record_id' => '1']]]; $rows['1'][$evt]['h'] = '5';
    $m = ra_mod(ra_dict(['maxd' => ['visit', '', 'integer'], 'h' => ['visit', $J(['assert' => $expr, 'message' => 'Too much']), 'integer']]), $rows, 'admin', null, ['enable-event-instance-refs' => true]);
    list($i) = ra_save($m, 'visit', '1', $evt);
    // Open question: the user guide says that a code in another event is read as it is written, so 5 against UNK is flagged.
    ra_check("ASSERT-6, $n, as documented: a largest dose marked UNK", 'P1', 'audit', $evt === 352 ? ['h'] : [], ra_fields($i));
}
ra_done('rights_assert_findings_php');
