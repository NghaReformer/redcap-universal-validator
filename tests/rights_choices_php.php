<?php
/**
 * rights_choices_php.php — @UVCHOICES for every kind of person (P1 to P20 of
 * reports/tag-tests-2026-12-12/BRIEF.md).
 *
 * One project, one record, one set of rules. Each person opens the form, asks
 * the endpoint by hand, saves, and reads the scan. What a person is offered,
 * what the page source gives away and what the log keeps are compared with
 * docs/action_tag_validation_examples.md, not with the code.
 *
 *   php tests/rights_choices_php.php [--pages=FILE] [--matrix=FILE]
 *
 * --pages writes each person's page configuration as JSON for
 * reports/tag-tests-2026-12-12/choices/browser/rights_choices_js.cjs, which draws the form and reads what is offered.
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require __DIR__ . '/rights_choices_mock.php';
$opts = getopt('', ['pages:', 'matrix:']);

// ---- the persons ------------------------------------------------------------
$old = ['none' => '0', 'ro' => '2', 'edit' => '1', 'resp' => '3'];
$new = ['none' => '128', 'ro' => '129', 'edit' => '130', 'resp' => '138', 'del' => '146', 'all' => '154', 'n8' => '136', 'n16' => '144'];
$forms = function ($main, $other, $secret) { return ['t_main' => $main, 't_other' => $other, 't_secret' => $secret]; };
// reads = may the person read t_secret
$P = [
    'P1 administrator' => ['user' => 'admin', 'super' => true, 'reads' => true],
    'P2 administrator viewing as a user with no access to t_secret' => ['user' => 'real.person', 'forms' => $forms('130', '130', '128'), 'reads' => false],
    'P3 design rights, no group' => ['user' => 'des', 'design' => true, 'forms' => $forms('130', '130', '130'), 'reads' => true],
    'P4 design rights, in a group' => ['user' => 'desdag', 'design' => true, 'dag' => 7, 'forms' => $forms('130', '130', '130'), 'reads' => true],
    'P5 no design rights, no group' => ['user' => 'clerk', 'forms' => $forms('130', '130', '130'), 'reads' => true],
    'P6 no design rights, in a group' => ['user' => 'clerkdag', 'dag' => 7, 'forms' => $forms('130', '130', '130'), 'reads' => true],
    'P7 role, no group' => ['user' => 'role1', 'role' => 3, 'forms' => $forms('130', '130', '129'), 'reads' => true],
    'P8 role, in a group' => ['user' => 'role2', 'role' => 3, 'dag' => 7, 'forms' => $forms('130', '130', '129'), 'reads' => true],
    'P8 role that bars the form, whatever the old direct rights' => ['user' => 'role3', 'role' => 4, 'dag' => 7, 'forms' => $forms('130', '130', '128'), 'reads' => false],
    'P9 several groups, North now' => ['user' => 'multi', 'dag' => 7, 'forms' => $forms('130', '130', '130'), 'reads' => true],
    'P11 no access to t_secret (128)' => ['user' => 'p11a', 'forms' => $forms('130', '130', '128'), 'reads' => false],
    'P11 read only on t_secret (129)' => ['user' => 'p11b', 'forms' => $forms('130', '130', '129'), 'reads' => true],
    'P11 read only on t_main (129)' => ['user' => 'p11c', 'forms' => $forms('129', '130', '128'), 'reads' => false],
    'P11 edit survey responses (138)' => ['user' => 'p11d', 'forms' => $forms('138', '138', '138'), 'reads' => true],
    'P11 delete (146)' => ['user' => 'p11e', 'forms' => $forms('146', '146', '146'), 'reads' => true],
    'P12 old levels, all forms' => ['user' => 'p12a', 'forms' => $forms('1', '1', '1'), 'reads' => true],
    'P12 old levels, t_secret 0' => ['user' => 'p12b', 'forms' => $forms('1', '1', '0'), 'reads' => false],
    'P12 old levels, t_secret 2' => ['user' => 'p12c', 'forms' => $forms('1', '1', '2'), 'reads' => true],
    'P12 old levels, t_secret 3' => ['user' => 'p12d', 'forms' => $forms('1', '1', '3'), 'reads' => true],
    'P12 new levels as whole numbers' => ['user' => 'p12e', 'forms' => $forms(130, 130, 154), 'reads' => true],
    'P12 new 136 = no access + 8' => ['user' => 'p12f', 'forms' => $forms('130', '130', '136'), 'reads' => false],
    'P12 mixed, old edit and new none' => ['user' => 'p12g', 'forms' => $forms('1', '130', '128'), 'reads' => false],
    'P12 unknown level 4' => ['user' => 'p12h', 'forms' => $forms('130', '130', '4'), 'reads' => false],
    'P12 no entry for t_secret' => ['user' => 'p12i', 'forms' => ['t_main' => '130', 't_other' => '130'], 'reads' => false],
    'P12 empty array of forms' => ['user' => 'p12j', 'forms' => [], 'reads' => false],
    'P12 rights keyed by project' => ['user' => 'p12k', 'keyedByPid' => true, 'forms' => $forms('130', '130', '130'), 'reads' => true],
    'P13 no export rights' => ['user' => 'p13a', 'export' => '0', 'forms' => $forms('130', '130', '130'), 'reads' => true],
    'P13 de-identified export' => ['user' => 'p13b', 'export' => '2', 'forms' => $forms('130', '130', '130'), 'reads' => true],
    'P13 identifiers removed' => ['user' => 'p13c', 'export' => '3', 'forms' => $forms('130', '130', '128'), 'reads' => false],
    'P14 no create, rename or delete' => ['user' => 'p14a', 'create' => '0', 'forms' => $forms('130', '130', '130'), 'reads' => true],
    'P14 form locked' => ['user' => 'p14b', 'lock' => true, 'forms' => $forms('130', '130', '130'), 'reads' => true],
    'P15 expired person' => ['user' => 'p15a', 'expiration' => '2020-01-01', 'forms' => $forms('130', '130', '128'), 'reads' => false, 'noPage' => true],
    'P15 removed from the project' => ['user' => 'p15b', 'rights' => null, 'reads' => false, 'noPage' => true],
    'P15 rights cannot be read' => ['user' => 'p15c', 'rightsThrow' => true, 'reads' => false, 'noPage' => true],
    'P15 user cannot be read' => ['user' => 'p15d', 'userThrows' => true, 'reads' => false, 'noPage' => true],
    'P18 data entry person 1' => ['user' => 'dde1', 'record' => '1--1', 'forms' => $forms('130', '130', '130'), 'reads' => true],
    'P18 data entry person 2' => ['user' => 'dde2', 'record' => '1--2', 'forms' => $forms('130', '130', '128'), 'reads' => false],
    'P20 capitals' => ['user' => 'Jane.DOE', 'forms' => $forms('130', '130', '130'), 'reads' => true],
    'P20 e-mail form' => ['user' => 'a.b@chpr.example', 'forms' => $forms('130', '130', '128'), 'reads' => false],
    'P20 accents' => ['user' => 'zoé', 'forms' => $forms('130', '130', '130'), 'reads' => true],
    'P20 all digits' => ['user' => '12345', 'forms' => $forms('130', '130', '130'), 'reads' => true],
];

foreach ($P as $who => $p) {
    $r = isset($p['record']) ? $p['record'] : '1';
    $m = module($p, [$r => rec()]);
    if (!empty($p['lock'])) REDCap::$formLocked = true;
    $h = html($m, false, $r);
    $cfg = config($h);
    // A person whose rights cannot be read, on a saved record of a project with groups: whose record it is cannot be told.
    $page = empty($p['noPage']);
    check('page configuration only where the rights can be read', $who, 'page', $page ? 'a configuration' : 'none', $cfg === null ? 'none' : 'a configuration', ($cfg !== null) === $page);
    $pagesOut[$who] = ['person' => array_diff_key($p, ['rights' => 1]), 'config' => $cfg, 'readonly' => isset($p['forms']['t_main']) && in_array((string) $p['forms']['t_main'], ['129', '2'], true) || !empty($p['lock'])];

    // 1. Parent on this form: live for everybody, same two branches, hard.
    $x = ruleOf($cfg, 'region');
    $live = $x && empty($x['deferred']) && count($x['branches'] ?? []) === 2
        && json_encode($x['branches'][0]['whenAst'] ?? null) === '["cmp","=",["ref","country",null],["lit","1"]]'
        && ($x['branches'][0]['blockSave'] ?? null) === 'hard' && empty($x['branches'][0]['snapshotGate']);
    if ($page) check('parent on this form: the filter is live and hard', $who, 'page', 'live', $live ? 'live' : json_encode($x), $live);

    // 2. Parent on another form, fixed value: settled on the server, and told
    //    to a person who may read that form. Anybody else gets the rule as left
    //    to the save, the same page whatever the parent holds (ASSERT-2).
    $x = ruleOf($cfg, 'ward');
    $ast = [$x['branches'][0]['whenAst'] ?? null, $x['branches'][1]['whenAst'] ?? null];
    $ok = !empty($x['deferred']) === !$p['reads'] && $ast === [['const', true], ['const', !$p['reads']]];
    if ($page) check('parent on another form against a fixed value: settled on the server, told only with rights to its form', $who, 'page',
        $p['reads'] ? '[true,false]' : 'left to the save', json_encode($ast) . (empty($x['deferred']) ? '' : ', left to the save'), $ok);
    if ($page && $p['reads']) check('off-page parent is advisory', $who, 'page', 'advisory', !empty($x['branches'][0]['snapshotGate']) ? 'advisory' : 'blocks', !empty($x['branches'][0]['snapshotGate']));

    // 3. Parent on another form, compared with a field of this form: the
    //    saved value only for a person who may read that form.
    $x = ruleOf($cfg, 'bed');
    $has = strpos($h, '["lit","' . SECRET . '"]') !== false;
    $anywhere = strpos(str_replace('["lit","' . SECRET . '"]', '', $h), SECRET) !== false;
    check('the parent value is in the page only with rights to its form', $who, 'page', $p['reads'] ? 'present' : 'absent', $has ? 'present' : 'absent', $has === $p['reads']);
    check('the parent value is nowhere else in the page', $who, 'page', 'absent', $anywhere ? 'present' : 'absent', !$anywhere);
    if ($page) check('without rights the rule is deferred, with rights it is not', $who, 'page', $p['reads'] ? 'not deferred' : 'deferred',
        !empty($x['deferred']) ? 'deferred' : 'not deferred', !empty($x['deferred']) === !$p['reads']);
    // 4. Other forms' configuration errors only for a designer (LIVE-4).
    $bad = strpos($h, 't_bad') !== false;
    $des = !empty($p['super']) || !empty($p['design']);
    check('a set-up error of another form only for a designer', $who, 'page', $des ? 'listed' : 'not listed', $bad ? 'listed' : 'not listed', $bad === $des);

    // 5. The save: the audit judges the same three fields for everybody.
    $m = module($p, [$r => rec()]);
    $m->redcap_save_record(PID, $r, 't_main', 41, $p['dag'] ?? null, null, null, 1);
    $got = [];
    foreach (logs($m, 'invalid-id-saved') as $l) $got[] = $l[1]['field'] . '=' . $l[1]['value'] . ':' . $l[1]['reason'];
    sort($got);
    // o_note is on t_other and reads [country]: saving t_main re-checks it
    $want = ['bed=3:hidden-choice', 'o_note=2:hidden-choice', 'reach=9:hidden-choice', 'region=201:hidden-choice', 'ward=2:hidden-choice'];
    check('the audit logs each hidden choice saved', $who, 'audit', json_encode($want), json_encode($got), $got === $want);
    $errs = count(logs($m, 'uvalidate-audit-error')) + count(logs($m, 'uvalidate-page-error'));
    check('no audit error', $who, 'audit', '0', (string) $errs, $errs === 0);

    // 6. The endpoint, asked by hand: no verb answers about a choices field.
    $ans = [];
    foreach (['unique-check', 'exists-check', 'lookup-batch', 'choices-check', 'scan-findings'] as $verb) {
        foreach (['ward', 's_status', 's_code'] as $f) {
            $m = module($p, [$r => rec()]);
            try {
                $a = $m->redcap_module_ajax($verb, $verb === 'lookup-batch'
                    ? ['items' => [['action' => 'exists-check', 'payload' => ['field' => $f, 'value' => SECRET]]]]
                    : ['field' => $f, 'value' => SECRET], PID, $r, 't_main', 41, 1, null, null, null, 'x', 'x', $p['user'] ?? null, $p['dag'] ?? null);
            } catch (\Throwable $e) { $a = ['threw' => get_class($e)]; }
            $ans[] = json_encode($a);
        }
    }
    $leak = (bool) preg_grep('/' . SECRET . '|"(?:duplicate|found|count)":(?:true|[1-9])/', $ans);
    check('the endpoint gives nothing about the field, its parent or its value', $who, 'ajax', 'nothing', $leak ? json_encode($ans) : 'nothing', !$leak);
}

// ---- P10: record in another group, in none, moved while the page is open ------
foreach (['in another group' => 'south', 'in no group' => ''] as $how => $g) {
    $data = ['1' => rec(['redcap_data_access_group' => $g])];
    $p = ['user' => 'clerkdag', 'dag' => 7, 'forms' => $forms('130', '130', '130')];
    $m = module($p, $data);
    $h = html($m);
    check('record ' . $how . ': the page carries no value of it', 'P10', 'page', 'absent', strpos($h, SECRET) !== false ? 'present' : 'absent', strpos($h, SECRET) === false);
    $x = ruleOf(config($h), 'ward');
    $ast = json_encode([$x['branches'][0]['whenAst'] ?? null, $x['branches'][1]['whenAst'] ?? null, !empty($x['deferred'])]);
    check('record ' . $how . ': the page tells nothing of its parent value', 'P10', 'page', 'no true branch', $ast, strpos($ast, 'true') === false || strpos($ast, '["const",true]') === false);
}
{   // page built in North, record moved to South, then saved by the person in North
    $p = ['user' => 'clerkdag', 'dag' => 7, 'forms' => $forms('130', '130', '130')];
    $m = module($p, ['1' => rec(['redcap_data_access_group' => 'south'])]);
    REDCap::$confineTo = null;   // REDCap does not confine the read of the save hook to the record saved
    $m->redcap_save_record(PID, '1', 't_main', 41, 8, null, null, 1);
    $got = count(logs($m, 'invalid-id-saved'));
    check('record moved to another group while the page is open: the save is audited', 'P10', 'audit', '5', (string) $got, $got === 5);
    // and when the read IS confined, the module says it could not check, never silence
    $m = module($p, ['1' => rec(['redcap_data_access_group' => 'south'])]);
    $m->redcap_save_record(PID, '1', 't_main', 41, 8, null, null, 1);
    $got = count(logs($m, 'invalid-id-saved')); $err = count(logs($m, 'uvalidate-audit-error'));
    check('the same with a confined read: logged as not checked, never silent', 'P10', 'audit', 'an audit error', $got . ' findings, ' . $err . ' errors', $got > 0 || $err > 0);
}

// ---- P14: locked form and record: the saved hidden value is still on the page -----
// (drawn in reports/tag-tests-2026-12-12/choices/browser/rights_choices_js.cjs)

// ---- P16: survey respondents --------------------------------------------------
foreach (['respondent, nobody signed in' => [], 'respondent in a browser where an administrator is signed in' => ['user' => 'admin', 'super' => true]] as $who => $p) {
    $m = module($p);
    $h = html($m, true);
    $cfg = config($h);
    $pagesOut['P16 ' . $who] = ['person' => $p, 'config' => $cfg, 'survey' => true];
    check('survey: the saved value of a staff form is not in the page', 'P16 ' . $who, 'survey', 'absent', strpos($h, SECRET) !== false ? 'present' : 'absent', strpos($h, SECRET) === false);
    check('survey: no field name of a staff form in the page', 'P16 ' . $who, 'survey', 'absent', preg_match('/s_status|s_code|t_secret/', $h) ? 'present' : 'absent', !preg_match('/s_status|s_code|t_secret/', $h));
    $x = ruleOf($cfg, 'region');
    check('survey: the filter of this form is live', 'P16 ' . $who, 'survey', 'live', !empty($x['branches'][0]['whenAst']) && empty($x['deferred']) ? 'live' : json_encode($x), !empty($x['branches'][0]['whenAst']) && empty($x['deferred']));
    $m = module($p);
    $m->redcap_save_record(PID, '1', 't_main', 41, null, 'HASH', 5, 1);
    check('survey save: audited like a form', 'P16 ' . $who, 'audit', '5', (string) count(logs($m, 'invalid-id-saved')), count(logs($m, 'invalid-id-saved')) === 5);
}
// one section per page: parent on page 1, filtered field on page 2
{
    $dd = dict(); $dd['region']['section_header'] = 'Page 2';
    foreach (['1' => 'page 1', '2' => 'page 2', '' => 'page not told'] as $pg => $lab) {
        $m = module([]); REDCap::$dictionary = $dd; Project::$bySection = true;
        if ($pg !== '') $_GET['__page__'] = (string) $pg;
        $x = ruleOf(config(html($m, true)), 'region');
        $st = json_encode([$x['branches'][0]['whenAst'] ?? null, $x['branches'][1]['whenAst'] ?? null, !empty($x['deferred'])]);
        if ($pg === 2 || $pg === '2') check('survey page 2: the filter is settled from the saved answer of page 1', 'P16 multi-page', 'survey', 'true,false', $st, strpos($st, '[["const",true],["const",false]') === 0);
        if ($pg === '') check('survey page not told: the rule is deferred', 'P16 multi-page', 'survey', 'deferred', $st, !empty($x['deferred']));
    }
    unset($_GET['__page__']);
}

// ---- P17: paths with no page ----------------------------------------------------
foreach (['API or import, nobody signed in' => [], 'API user without rights to t_secret' => ['user' => 'api', 'forms' => $forms('130', '130', '128')]] as $who => $p) {
    $m = module($p); $m->projectIdReturn = null;
    $m->redcap_save_record(PID, '1', null, 41, null, null, null, 1);
    $f = array_map(function ($l) { return $l[1]['field']; }, logs($m, 'invalid-id-saved')); sort($f);
    check('a write with no page and no form named is audited', 'P17 ' . $who, 'import', '["bed","o_note","reach","region","ward"]', json_encode($f), $f === ['bed', 'o_note', 'reach', 'region', 'ward']);
}
foreach (['a designer who is not an administrator' => ['user' => 'des', 'design' => true, 'forms' => $forms('130', '130', '130')], 'an administrator' => ['user' => 'admin', 'super' => true]] as $who => $p) {
    $m = module($p);
    $s = $m->scanProject(PID);
    $got = [];
    foreach ($s['violations'] ?? [] as $v) $got[] = $v['field'] . ':' . ($v['reason'] ?? '');
    sort($got);
    check('the scan lists the five hidden choices', 'P17 ' . $who, 'scan', '5', json_encode($got), $got === ['bed:hidden-choice', 'o_note:hidden-choice', 'reach:hidden-choice', 'region:hidden-choice', 'ward:hidden-choice']);
    check('the scan shows no saved value of the parent', 'P17 ' . $who, 'scan', 'absent', strpos(json_encode($s), SECRET) !== false ? 'present' : 'absent', strpos(json_encode($s), SECRET) === false);
}

// ---- P19: project status ---------------------------------------------------------
foreach (['0' => 'development', '1' => 'production', '2' => 'analysis/cleanup', '3' => 'completed'] as $st => $lab) {
    Project::$status = (string) $st;
    $m = module($P['P5 no design rights, no group']);
    $x = ruleOf(config(html($m)), 'region');
    check('the filter is on the page', 'P19 ' . $lab, 'page', 'live', !empty($x['branches'][0]['whenAst']) ? 'live' : 'off', !empty($x['branches'][0]['whenAst']));
}
Project::$status = '0';

// ---- another event or instance ------------------------------------------------------
$evDict = function () {
    $dd = dict();
    $dd['ward']['field_annotation'] = '@UVCHOICES={"when":"[baseline_arm_1][s_status]=\'1\'","show":["1"],"blockSave":"hard"}';
    return $dd;
};
foreach (['P1 administrator' => true, 'P5 no design rights, no group' => true, 'P11 no access to t_secret (128)' => false, 'P12 old levels, t_secret 0' => false, 'P12 old levels, t_secret 2' => true] as $who => $reads) {
    $m = module($P[$who], ['1' => [41 => ['record_id' => '1', 's_status' => '1', 's_code' => SECRET], 42 => ['record_id' => '1', 'ward' => '2']]], ['enable-event-instance-refs' => '1']);
    REDCap::$dictionary = $evDict(); Project::$events = [41 => 'baseline_arm_1', 42 => 'visit_arm_1'];
    $h = html($m, false, '1', 't_main', 42);
    $x = ruleOf(config($h), 'ward');
    $def = !empty($x['deferred']);
    // EVENT-INSTANCE-REFERENCES.md, "Rights and surveys": a person who may read the form is sent the saved operand.
    // Anybody else is told nothing, and the rule is left to the save (ASSERT-2)
    $ast = json_encode($x['whenAst'] ?? null);
    $want = $reads ? '["temporal",["cmp","=",["lit","1"],["lit","1"]]]' : '["const",true]';
    check('parent in another event against a fixed value: settled only with rights to its form', $who, 'page', $want . ($reads ? ', not deferred' : ', deferred'), $ast . ($def ? ', deferred' : ', not deferred'), $def === !$reads && $ast === $want);
    $pagesOut['event ' . $who] = ['person' => $P[$who], 'config' => config($h)];
    $m = module($P[$who], ['1' => [41 => ['record_id' => '1', 's_status' => '1', 's_code' => SECRET], 42 => ['record_id' => '1', 'ward' => '2']]], ['enable-event-instance-refs' => '1']);
    REDCap::$dictionary = $evDict(); Project::$events = [41 => 'baseline_arm_1', 42 => 'visit_arm_1'];
    $m->redcap_save_record(PID, '1', 't_main', 42, null, null, null, 1);
    check('parent in another event: the audit logs the hidden choice', $who, 'audit', '1', (string) count(logs($m, 'invalid-id-saved')), count(logs($m, 'invalid-id-saved')) === 1);
}

// ---- P9: the person switches group while the page is open -----------------------------
$f5 = ['bed', 'o_note', 'reach', 'region', 'ward'];
$hiddenLogged = function ($m) { $f = array_map(function ($l) { return $l[1]['field']; }, logs($m, 'invalid-id-saved')); sort($f); return $f; };
$all3 = $forms('130', '130', '130');
foreach (['to no group' => null, 'to another group, read confined' => 8] as $how => $g) {
    $m = module(['user' => 'multi', 'dag' => 7, 'forms' => $all3]);
    html($m);
    REDCap::$person = ['user' => 'multi', 'forms' => $all3] + ($g ? ['dag' => $g] : []);
    REDCap::$confineTo = $g ? REDCap::getGroupNames(true, $g) : null;
    $m = new \INSPIRE\UniversalValidator\UniversalValidator(); $m->settings = ['log-values' => 'raw'];
    $m->redcap_save_record(PID, '1', 't_main', 41, $g, null, null, 1);
    $got = $hiddenLogged($m); $err = count(logs($m, 'uvalidate-audit-error'));
    check('group switched ' . $how . ' while the page is open: audited, or logged as not checked', 'P9', 'audit', $g ? 'an audit error' : json_encode($f5), $g ? $err . ' errors, ' . count($got) . ' findings' : json_encode($got), $g ? $err > 0 || $got === $f5 : $got === $f5);
}

// ---- P18: the merged record -----------------------------------------------------------------
$m = module(['user' => 'reviewer', 'forms' => $all3], ['1' => rec(), '1--1' => rec(['region' => '101']), '1--2' => rec(['region' => '102'])]);
$m->redcap_save_record(PID, '1', 't_main', 41, null, null, null, 1);
check('the merged record is audited on its own', 'P18 merged record', 'audit', json_encode($f5), json_encode($hiddenLogged($m)), $hiddenLogged($m) === $f5);
$s = $m->scanProject(PID); $by = [];
foreach ($s['violations'] as $v) $by[$v['record']] = (isset($by[$v['record']]) ? $by[$v['record']] : 0) + 1;
ksort($by);
check('the scan judges the three records apart (region is right in two)', 'P18 merged record', 'scan', '{"1":5,"1--1":4,"1--2":4}', json_encode($by), json_encode($by) === '{"1":5,"1--1":4,"1--2":4}');

// ---- record names, new record, failed reads ---------------------------------------------------
foreach (["O'Brien 1" => 'quote and space', 'é-ñ' => 'accents', '<b>x</b>' => 'HTML', str_repeat('9', 100) => '100 digits', '007' => 'leading zeros'] as $r => $lab) {
    $r = (string) $r; $m = module(['user' => 'clerk', 'forms' => $all3], [$r => rec(['record_id' => $r])]);
    $c = config(html($m, false, $r)); $m->logCalls = [];
    $m->redcap_save_record(PID, $r, 't_main', 41, null, null, null, 1);
    check('record name with ' . $lab . ': page and audit work', 'P5', 'audit', 'page, 5 findings', ($c ? 'page' : 'no page') . ', ' . count($hiddenLogged($m)) . ' findings', $c && $hiddenLogged($m) === $f5);
}
$m = module(['user' => 'clerk', 'forms' => $all3], []);
$c = config(html($m, false, null)); $x = ruleOf($c, 'ward'); $y = ruleOf($c, 'region');
check('new record: the filter on this form is live, the parent on another form is blank and filters nothing', 'P5', 'page', '[false,false], live', json_encode([$x['branches'][0]['whenAst'][1], $x['branches'][1]['whenAst'][1]]) . ', ' . (isset($y['branches'][0]['whenAst']) ? 'live' : 'off'),
    $x['branches'][0]['whenAst'] === ['const', false] && $x['branches'][1]['whenAst'] === ['const', false] && isset($y['branches'][0]['whenAst']));
$m = module(['user' => 'clerk', 'forms' => $all3]); REDCap::$dataThrows = true;
$h = html($m); $x = ruleOf(config($h), 'ward'); $y = ruleOf(config($h), 'region');
check('the saved values cannot be read: the rule says so, the others stay live, no error text in the page', 'P15 read fails', 'page', 'said, live, clean', (!empty($x['deferredWhy']) ? 'said' : 'silent') . ', ' . (isset($y['branches'][0]['whenAst']) ? 'live' : 'off') . ', ' . (strpos($h, 'SECRET123') === false ? 'clean' : 'leak'),
    !empty($x['deferredWhy']) && isset($y['branches'][0]['whenAst']) && strpos($h, 'SECRET123') === false);
$m = module(['user' => 'clerk', 'forms' => $all3]); REDCap::$dataThrows = true; $m->redcap_save_record(PID, '1', 't_main', 41, null, null, null, 1);
check('the save cannot be read back: logged as an audit error, the save goes on', 'P15 read fails', 'audit', '1', (string) count(logs($m, 'uvalidate-audit-error')), count(logs($m, 'uvalidate-audit-error')) === 1);

// ---- data shapes and neighbours ------------------------------------------------------------------
$T = '@UVCHOICES={"when":"[country]=\'1\'","show":["1"],"blockSave":"hard"}';
$one = function (array $a, array $row, $before = null, $inst = 1) use ($all3) {
    $m = module(['user' => 'clerk', 'forms' => $all3], ['1' => isset($row[41]) ? $row : [41 => $row + ['record_id' => '1']]]);
    REDCap::$dictionary = named(['record_id' => fld('t_main'), 'country' => fld('t_main', 'radio', '1, C | 2, N'), 'why' => fld('t_main'), 'a' => fld(...$a)]);
    if ($before) $before();
    $m->redcap_save_record(PID, '1', 't_main', 41, null, null, null, $inst);
    $out = [];
    foreach ($m->logCalls as $l) $out[] = $l[0] . ':' . (isset($l[1]['value']) ? $l[1]['value'] : '');
    return json_encode($out);
};
$bad2 = '["invalid-id-saved:2"]';
$miss = function ($c) { return function () use ($c) { Project::$missing = $c; }; };
$rep = function () { REDCap::$repeats = [41 => ['t_main' => '']]; };
$inst = [41 => ['record_id' => '1'], 'repeat_instances' => [41 => ['t_main' => [1 => ['country' => '2', 'a' => '2'], 2 => ['country' => '1', 'a' => '2'], 3 => ['country' => '1', 'a' => '1']]]]];
foreach ([
    ['a saved hidden choice', $bad2, $one(['t_main', 'dropdown', '1, A | 2, B', $T], ['country' => '1', 'a' => '2'])],
    ['Missing Data Code outside the list', '[]', $one(['t_main', 'dropdown', '1, A | 2, B', $T], ['country' => '1', 'a' => '-99'], $miss('-99, Unknown'))],
    ['Missing Data Code that is a choice, dropdown', '[]', $one(['t_main', 'dropdown', '1, A | 2, B', $T], ['country' => '1', 'a' => '2'], $miss('2, Unknown'))],
    ['Missing Data Code that is a choice, checkbox', '[]', $one(['t_main', 'checkbox', '1, A | 2, B', $T], ['country' => '1', 'a' => ['1' => '0', '2' => '1']], $miss('2, Unknown'))],
    ['the parent holds a Missing Data Code: no branch', '[]', $one(['t_main', 'dropdown', '1, A | 2, B', $T], ['country' => '-99', 'a' => '2'], $miss('-99, Unknown'))],
    ['a code that is no longer in the list', '[]', $one(['t_main', 'dropdown', '1, A | 2, B', $T], ['country' => '1', 'a' => '77'])],
    ['repeating form, instance 1, its own parent', '[]', $one(['t_main', 'dropdown', '1, A | 2, B', $T], $inst, $rep, 1)],
    ['repeating form, instance 2, its own parent', $bad2, $one(['t_main', 'dropdown', '1, A | 2, B', $T], $inst, $rep, 2)],
    ['repeating form, instance 3, its own parent', '[]', $one(['t_main', 'dropdown', '1, A | 2, B', $T], $inst, $rep, 3)],
    ['@UVJUSTIFY with a reason', '["uvalidate-justified:2"]', $one(['t_main', 'dropdown', '1, A | 2, B', $T . ' @UVJUSTIFY={"reason":"[why]"}'], ['country' => '1', 'a' => '2', 'why' => 'moved'])],
    ['@UVJUSTIFY without a reason', $bad2, $one(['t_main', 'dropdown', '1, A | 2, B', $T . ' @UVJUSTIFY={"reason":"[why]"}'], ['country' => '1', 'a' => '2'])],
    ['@READONLY', $bad2, $one(['t_main', 'dropdown', '1, A | 2, B', $T . ' @READONLY'], ['country' => '1', 'a' => '2'])],
    ['@DEFAULT is the hidden choice', $bad2, $one(['t_main', 'dropdown', '1, A | 2, B', $T . ' @DEFAULT="2"'], ['country' => '1', 'a' => '2'])],
    ['@UVREQUIRED, hidden answer', $bad2, $one(['t_main', 'dropdown', '1, A | 2, B', $T . ' @UVREQUIRED'], ['country' => '1', 'a' => '2'])],
] as $q) check('audit: ' . $q[0], 'P5', 'audit', $q[1], $q[2], $q[1] === $q[2]);

// ---- a withheld value must not change the page -------------------------------------------------------
// The same form for five saved values of the parent: without rights the page must be the same each time.
$pageFor = function (array $p, $survey, $when, $secret, $number) {
    $m = module($p, ['1' => [41 => ['record_id' => '1', 'country' => '1', 'code_here' => 'A', 'n_here' => '5', 'bed' => '2'] + ($secret === null ? [] : ['s_code' => $secret, 's_n' => $number])]]);
    REDCap::$dictionary = named(['record_id' => fld('t_main'), 'country' => fld('t_main', 'radio', '1, C | 2, N'), 'code_here' => fld('t_main'), 'n_here' => fld('t_main'),
        'bed' => fld('t_main', 'dropdown', '1, A | 2, B', '@UVCHOICES=' . json_encode(['when' => $when, 'show' => ['1'], 'blockSave' => 'hard'])), 's_code' => fld('t_secret'), 's_n' => fld('t_secret')]);
    return json_encode(config(html($m, $survey))['rules']);
};
foreach (['[s_code]=[code_here]', '[s_code]<>[code_here]', "[s_code]=[code_here] and [country]='1'", "[s_code]=[code_here] or [country]='1'", '[s_n]>[n_here]', 'not ([s_code]=[code_here])'] as $w)
    foreach (['P11 no access to t_secret (128)' => [['user' => 'barred', 'forms' => $forms('130', '130', '128')], false], 'P16 respondent' => [[], true]] as $who => $q) {
        $seen = [];
        foreach ([['A', '9'], ['B', '1'], ['', '9'], [null, null], [SECRET, '1']] as $v) $seen[$pageFor($q[0], $q[1], $w, $v[0], $v[1])] = 1;
        check('the page is the same whatever the withheld value is: ' . $w, $who, $q[1] ? 'survey' : 'page', '1 page', count($seen) . ' page', count($seen) === 1);
    }

if (isset($opts['pages'])) file_put_contents($opts['pages'], json_encode($pagesOut, JSON_UNESCAPED_UNICODE));
if (isset($opts['matrix'])) {
    $fh = fopen($opts['matrix'], 'w');
    fputcsv($fh, ['case', 'person', 'surface', 'expected', 'actual', 'result', 'evidence'], ',', '"', '');
    foreach ($rows as $row) fputcsv($fh, array_map(function ($v) { return mb_substr((string) $v, 0, 400); }, $row), ',', '"', '');
    fclose($fh);
}
echo "rights_choices_php: $n checks, $fail failure(s)\n";
exit($fail ? 1 : 0);
