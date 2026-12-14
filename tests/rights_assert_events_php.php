<?php
/**
 * rights_assert_events_php.php - @UVASSERT with event and instance references
 * ([event][field], previous, first and last instance, bindings) for people who
 * may and may not open the form the other entry is on, on the page, in the
 * audit and in the scan; and who may start a Validation scan of such a rule.
 *
 *   php tests/rights_assert_events_php.php
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require __DIR__ . '/rights_assert_support.php';
REDCap::$admins = ['admin']; REDCap::$designers = ['designer'];
$J = function (array $r) { return '@UVASSERT=' . json_encode($r); };
$ev = [351 => 'enrol_arm_1', 352 => 'follow_arm_1', 353 => 'close_arm_1', 361 => 'other_arm_2'];
REDCap::$events = $ev; REDCap::$eventMappings = [];
$ef = [351 => ['enrol', 'visit'], 352 => ['visit', 'lab'], 353 => ['visit', 'lab'], 361 => ['enrol', 'visit']];
foreach ($ef as $e => $fs) foreach ($fs as $f) REDCap::$eventMappings[] = ['event_id' => $e, 'form' => $f];
$GLOBALS['Proj'] = (object) ['project_id' => RA_PID, 'longitudinal' => true, 'project' => ['missing_data_codes' => ''],
    'eventInfo' => array_map(function ($n) { return ['unique_event_name' => $n, 'arm_num' => (int) substr($n, -1)]; }, $ev), 'eventsForms' => $ef];
REDCap::$repeats = [352 => ['lab' => ''], 353 => ['lab' => '']];
// "enrol" holds the protected value; "visit" is at every event; "lab" repeats at follow and close
$base = ['base_w' => ['enrol', '', 'integer'], 'w' => ['visit', '', 'integer'], 'r' => ['lab', '', 'integer']];
$data = ['1' => [351 => ['record_id' => '1', 'base_w' => '4317', 'w' => '50', 'enrol_complete' => '2', 'visit_complete' => '2'],
    352 => ['record_id' => '1', 'w' => '60', 'visit_complete' => '2'], 353 => ['record_id' => '1', 'w' => '70', 'visit_complete' => '0'],
    'repeat_instances' => [352 => ['lab' => [1 => ['r' => '11', 'lab_complete' => '2'], 2 => ['r' => '12', 'lab_complete' => '2'], 4 => ['r' => '14', 'lab_complete' => '2']]]]]];
/* label => [host form, event, instance, assert, references, host value, bad?, value read, its form] */
$C = [
    'named event' => ['visit', 353, 1, '[h]<=[enrol_arm_1][base_w]', null, '5000', true, '4317', 'enrol'],
    'named event, rule holds' => ['visit', 353, 1, '[h]<=[enrol_arm_1][base_w]', null, '4317', false, '4317', 'enrol'],
    'first event' => ['visit', 353, 1, '[h]>[first-event-name][w]', null, '50', true, '50', 'visit'],
    'previous event' => ['visit', 353, 1, '[h]>[previous-event-name][w]', null, '60', true, '60', 'visit'],
    'previous instance is a gap (4 reads 3)' => ['lab', 352, 4, '[h]>[r][previous-instance]', null, '1', null, null, 'lab'],
    'previous instance' => ['lab', 352, 2, '[h]>[r][previous-instance]', null, '11', true, '11', 'lab'],
    'first instance' => ['lab', 352, 2, '[h]>[r][first-instance]', null, '11', true, '11', 'lab'],
    'last instance, from another form' => ['visit', 352, 1, '[h]>[r][last-instance]', null, '14', true, '14', 'lab'],
    'instance 1 has no previous' => ['lab', 352, 1, '[h]>[r][previous-instance]', null, '1', null, null, 'lab'],
    'all instances' => ['visit', 352, 1, '[h]>[r][all-instances]', null, '13', true, '14', 'lab'],
    'any instance' => ['visit', 352, 1, '[h]>[r][any-instance]', null, '11', true, '14', 'lab'],
    'average binding' => ['visit', 352, 1, '[h]<={avg}', ['avg' => ['field' => 'r', 'event' => 'follow_arm_1', 'aggregate' => 'average']], '13', true, '14', 'lab'],
    'event of another arm' => ['visit', 353, 1, '[h]<=[other_arm_2][base_w]', null, '5000', null, null, 'enrol'],
];
$lv = function ($form, $bar) { $f = ['enrol' => '130', 'visit' => '130', 'lab' => '130']; if ($bar) $f[$form] = '128'; return $f; };
$jobs = []; $meta = [];
foreach ($C as $label => $c) {
    list($form, $evt, $inst, $expr, $refs, $val, $bad, $read, $of) = $c;
    $spec = $base + ['h' => [$form, $J(['assert' => $expr, 'message' => 'M', 'blockSave' => 'hard'] + ($refs ? ['references' => $refs] : [])), 'integer']];
    $d = $data;
    if ($form === 'lab') $d['1']['repeat_instances'][$evt]['lab'][$inst]['h'] = $val; else $d['1'][$evt]['h'] = $val;
    foreach (['administrator' => ['P1', 'admin', null, false], 'designer' => ['P3', 'designer', ra_person($lv($of, false), null, ['design' => '1']), false], 'designer in a group' => ['P4', 'designer', ra_person($lv($of, false), 7, ['design' => '1']), false],
              'clerk' => ['P5', 'clerk', ra_person($lv($of, false)), false], 'clerk in a group' => ['P6', 'clerk', ra_person($lv($of, false), 7), false], 'role in a group, old codes' => ['P8', 'clerk', ra_person(['enrol' => '2', 'visit' => '1', 'lab' => '1'], 8, ['role_id' => 4]), false],
              'clerk who may not open the form read' => ['P11', 'clerk', ra_person($lv($of, true)), true], 'rights cannot be read' => ['P15', 'clerk', ra_person($lv($of, false)), 'throws'], 'survey respondent' => ['P16', null, null, 'survey']] as $who => list($P, $user, $rights, $bar)) {
        if ($bar === true && $of === $form) continue;   // the form with the tag itself
        $m = ra_mod(ra_dict($spec), $d, $user, $rights, ['enable-event-instance-refs' => true]);
        REDCap::$rightsThrows = $bar === 'throws';
        $p = ra_page($m, $form, '1', $bar === 'survey' ? 'survey' : 'form', $evt, $inst);
        $jobs["$label|$who"] = ra_job($p['cfg'], [['h', $val], ['w', '70'], ['r', '0']], [], true, ['h']);
        $meta["$label|$who"] = [$P, $bar, $bad, $read, strpos($p['raw'], '"' . $read . '"') !== false, ra_rule($p, 'h')];
        $m = ra_mod(ra_dict($spec), $d, $user, $rights, ['enable-event-instance-refs' => true]);
        REDCap::$rightsThrows = $bar === 'throws';
        list($i, $u) = ra_save($m, $form, '1', $evt, $inst, $bar === 'survey' ? 'hash' : null);
        ra_check("$label, $who: the audit", $P, 'audit', $bad ? ['h'] : [], ra_fields($i));
        REDCap::$rightsThrows = false;
    }
    $m = ra_mod(ra_dict($spec), $d, 'designer', ra_person($lv($of, false), null, ['design' => '1']), ['enable-event-instance-refs' => true]);
    ra_check("$label: the scan", 'P17', 'scan', $bad ? 1 : 0, count($m->scanProject(RA_PID)['violations']));
}
foreach (ra_doms($jobs) as $k => $st) {
    list($P, $bar, $bad, $read, $inPage, $rule) = $meta[$k]; $f = $st[0]['fields']['h'];
    $surface = $bar === 'survey' ? 'survey' : 'page';
    if ($read !== null) ra_check("$k: the saved value of the other entry in the page source", $P, $surface, $bar === false && $read !== '14' || $bar === false, $bar === false ? ($inPage || $read !== null && strpos(json_encode($rule), $read) !== false) : $inPage);
    if ($bad !== null) ra_check("$k: the page's verdict", $P, $surface, $bar === false ? ($bad ? 'true' : 'false') : null, $f['invalid']);
    ra_check("$k: never held (another entry is a snapshot)", $P, 'save', false, $st[0]['saveHeld']);
    if ($bar === 'throws') ra_check("$k: the page is sent no rule (its notice says that no check runs)", $P, 'page', null, $rule);
    if ($bar === true) ra_check("$k: the person is told it is left to the save", $P, 'page', true, strpos((string) ra_text($f['msg']), 'checked after the record is saved') !== false, (string) ra_text($f['msg']));
    if ($bar === 'survey') ra_check("$k: no field or event name shown to a respondent", $P, 'survey', false, (bool) preg_match('/arm_1|base_w|instance/', (string) $f['msg']));
}
// the yes/no channel of RT-S1, over events: [w] of the first event is the clerk's, [base_w] is barred
$spec = $base + ['h' => ['visit', $J(['assert' => '[enrol_arm_1][w]<=[enrol_arm_1][base_w]', 'message' => 'M'])]];
$ans = [];
foreach (['50', '4317', '4318'] as $try) {
    $d = $data; $d['1'][351]['w'] = $try; $d['1'][353]['h'] = 'x';
    $p = ra_page(ra_mod(ra_dict($spec), $d, 'clerk', ra_person($lv('enrol', true)), ['enable-event-instance-refs' => true]), 'visit', '1', 'form', 353);
    $ans[] = json_encode(ra_rule($p, 'h')['assertAst'] ?? null);
}
ra_check('clerk who may not open the form read: the answer does not follow the weight the clerk saved at the first event', 'P11', 'page', 1, count(array_unique($ans)), 'php/TemporalRules.php compile(), $denied && !$live');

// who may start a scan of a rule that reads a form
$ann = $J(['assert' => '[h]<=[base_w]', 'message' => 'M']);
foreach (['designer with every form' => ['P3', ra_person($lv('enrol', false), null, ['design' => '1']), true], 'designer barred from the form read' => ['P3', ra_person($lv('enrol', true), null, ['design' => '1']), false],
          'designer with old codes' => ['P12', ra_person(['enrol' => '1', 'visit' => '1', 'lab' => '1'], null, ['design' => '1']), true], 'clerk without design rights' => ['P5', ra_person($lv('enrol', false)), false],
          'designer without export rights' => ['P13', ra_person($lv('enrol', false), null, ['design' => '1', 'data_export_tool' => '0']), false]] as $who => list($P, $rights, $may)) {
    $user = $rights['design'] === '1' ? 'designer' : 'clerk';
    $m = ra_mod(ra_dict($base + ['h' => ['visit', $ann, 'integer']]), $data, $user, $rights);
    $ctx = $m->durableScanContext(RA_PID, ['generation' => 1, 'runSeq' => 1], null);
    $forms = array_values(array_unique(array_filter($ctx['ownership'])));
    $r = \INSPIRE\UniversalValidator\ScanPageView::normalizeRights($rights, $m->getUser());
    $a = \INSPIRE\UniversalValidator\Scan\ScanAuthorization::mayStart($r, $forms, []);
    ra_check("$who may start a scan of a rule that reads another form", $P, 'scan', $may, !empty($a['ok']), (string) ($a['why'] ?? $a['error'] ?? ''));
}
ra_done('rights_assert_events_php');
