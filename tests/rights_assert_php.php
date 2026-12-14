<?php
/**
 * rights_assert_php.php - what each kind of person (P1 to P20 of the tag test
 * brief) gets from @UVASSERT: the page configuration, what the browser shows,
 * whether a save is held, what the audit logs and what the scan lists.
 *
 *   php tests/rights_assert_php.php            RA_MATRIX=file.csv appends the rows
 *
 * Expected answers come from docs/action_tag_validation_examples.md (@UVASSERT,
 * "Semantics worth knowing" and "The when condition language").
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require __DIR__ . '/rights_assert_support.php';

const SECRET_DATE = '2026-05-10';
const SECRET_TEXT = 'ZZTOP-77';
const SECRET_NUM = '437';

$A = function (array $r) { return '@UVASSERT=' . json_encode($r); };
// enrol: the form a rule reads | visit: the form with the tag | lab: a third form
$DICT = ra_dict([
    'start_date' => ['enrol', '', 'date_ymd'], 'staff' => ['enrol'], 'limit_n' => ['enrol', '', 'integer'],
    'consent' => ['enrol', '', '', 'radio', '1, Yes | 0, No'],
    'low' => ['visit', '', 'integer'],
    'high' => ['visit', $A(['assert' => '[high]>=[low]', 'message' => 'Same form', 'blockSave' => 'hard']), 'integer'],
    'x_date' => ['visit', $A(['assert' => '[x_date]>=[start_date]', 'message' => 'Other form', 'blockSave' => 'hard']), 'date_ymd'],
    'x_text' => ['visit', $A(['assert' => '[x_text]=[staff]', 'blockSave' => 'confirm'])],
    'x_gate' => ['visit', $A(['assert' => '[x_gate]>10', 'when' => "[consent]='1'", 'message' => 'Gate on other form', 'blockSave' => 'hard']), 'integer'],
    'x_vgate' => ['visit', $A(['assert' => '[x_vgate]>10', 'when' => '[low]<=[limit_n]', 'message' => 'Mixed gate', 'blockSave' => 'hard']), 'integer'],
    'lab_n' => ['lab', '', 'integer'],
    'x_third' => ['visit', $A(['assert' => '[lab_n]<=[limit_n]', 'message' => 'Two other forms'])],
]);
// every rule is broken
$BAD = ['record_id' => '1', 'start_date' => SECRET_DATE, 'staff' => SECRET_TEXT, 'limit_n' => SECRET_NUM, 'consent' => '1', 'low' => '5', 'high' => '3',
        'x_date' => '2026-01-01', 'x_text' => 'wrong', 'x_gate' => '2', 'x_vgate' => '2', 'lab_n' => '900', 'x_third' => 'q',
        'enrol_complete' => '2', 'visit_complete' => '0', 'lab_complete' => '2'];
$ELS = [['low', '5'], ['high', '3'], ['x_date', '2026-01-01'], ['x_text', 'wrong'], ['x_gate', '2'], ['x_vgate', '2'], ['x_third', 'q']];
$ALL = ['high', 'x_date', 'x_gate', 'x_text', 'x_third', 'x_vgate'];
$secrets = function ($html) { $o = []; foreach ([SECRET_DATE, SECRET_TEXT, SECRET_NUM] as $s) if (strpos($html, $s) !== false) $o[] = $s; return $o; };

$role = ['role_id' => 5, 'role_name' => 'Data entry', 'unique_role_name' => 'U-527D39JXAC'];
$F = function ($e, $v = '130', $l = '130') { return ['enrol' => $e, 'visit' => $v, 'lab' => $l]; };
$open = 'reads'; $shut = 'barred';
$none = 'no rule';   // REDCap refuses the page, or the rights cannot be read: the page is sent no rule at all
/* label => [P number, username, rights row or null, options, reads the enrol form?] */
$PEOPLE = [
    'administrator' => ['P1', 'admin', null, [], $open],
    'administrator viewing as a clerk with no access to enrol' => ['P2', 'clerk', ra_person($F('128')), [], $shut],
    'administrator viewing as a clerk with access' => ['P2', 'clerk', ra_person($F('130')), [], $open],
    'designer, no group' => ['P3', 'designer', ra_person($F('130'), null, ['design' => '1']), [], $open],
    'designer, no group, no access to enrol' => ['P3', 'designer', ra_person($F('128'), null, ['design' => '1']), [], $shut],
    'designer in a group' => ['P4', 'designer', ra_person($F('130'), 7, ['design' => '1']), ['group' => 7], $open],
    'designer in a group, no access to enrol' => ['P4', 'designer', ra_person($F('128'), 7, ['design' => '1']), ['group' => 7], $shut],
    'clerk, no group' => ['P5', 'clerk', ra_person($F('130')), [], $open],
    'clerk, no group, no access to enrol' => ['P5', 'clerk', ra_person($F('128')), [], $shut],
    'clerk in a group' => ['P6', 'clerk', ra_person($F('130'), 7), ['group' => 7], $open],
    'clerk in a group, no access to enrol' => ['P6', 'clerk', ra_person($F('128'), 7), ['group' => 7], $shut],
    'role, no group' => ['P7', 'clerk', ra_person($F('130'), null, $role), [], $open],
    'role, no group, role has no access to enrol' => ['P7', 'clerk', ra_person($F('128'), null, $role), [], $shut],
    'role in a group' => ['P8', 'clerk', ra_person($F('130'), 8, $role), ['group' => 8], $open],
    'role in a group, role has no access (old direct rights had)' => ['P8', 'clerk', ra_person($F('128'), 8, $role + ['old_forms' => $F('130')]), ['group' => 8], $shut],
    'two groups, switched to north' => ['P9', 'clerk', ra_person($F('130'), 7), ['group' => 7], $open],
    'two groups, switched to south with the page open' => ['P9', 'clerk', ra_person($F('130'), 8), ['group' => 7], $none],
    'record in another group' => ['P10', 'clerk', ra_person($F('130'), 8), ['group' => 8, 'dag' => 'north'], $none],
    'record in no group' => ['P10', 'clerk', ra_person($F('130'), 7), ['group' => 7, 'dag' => ''], $none],
    'record in another group, no access to enrol' => ['P10', 'clerk', ra_person($F('128'), 8), ['group' => 8, 'dag' => 'north'], $none],
    'form rights: enrol read only' => ['P11', 'clerk', ra_person($F('129')), [], $open],
    'form rights: enrol edit survey responses' => ['P11', 'clerk', ra_person($F('138')), [], $open],
    'form rights: enrol delete' => ['P11', 'clerk', ra_person($F('146')), [], $open],
    'form rights: own form read only' => ['P11', 'clerk', ra_person($F('130', '129')), ['visitRO' => true], $open],
    'form rights: own form edit survey responses' => ['P11', 'clerk', ra_person($F('130', '138')), [], $open],
];
// P12: every code of both generations, as text and as a whole number
foreach ([['0', 0], ['1', 1], ['2', 1], ['3', 1], ['128', 0], ['129', 1], ['130', 1], ['136', 0], ['138', 1], ['144', 0], ['146', 1], ['154', 1], ['4', 0], ['131', 0], ['', 0], ['x', 0], [' 130', 0]] as list($lv, $can)) {
    $PEOPLE['level ' . json_encode($lv)] = ['P12', 'clerk', ra_person($F($lv)), [], $can ? $open : $shut];
    if (ctype_digit($lv)) $PEOPLE['level ' . $lv . ' as a whole number'] = ['P12', 'clerk', ra_person($F((int) $lv)), [], $can ? $open : $shut];
}
$PEOPLE += [
    'old and new codes in one project' => ['P12', 'clerk', ra_person(['enrol' => '1', 'visit' => '130', 'lab' => 2]), [], $open],
    'no entry for enrol' => ['P12', 'clerk', ra_person(['visit' => '130', 'lab' => '130']), [], $shut],
    'empty list of forms' => ['P12', 'clerk', ra_person([]), [], $shut],
    'rights keyed by project' => ['P12', 'clerk', ra_person($F('130')), ['byPid' => true], $open],
    'export rights none' => ['P13', 'clerk', ra_person($F('130'), null, ['data_export_tool' => '0']), [], $open],
    'export rights de-identified' => ['P13', 'clerk', ra_person($F('130'), null, ['data_export_tool' => '2']), [], $open],
    'export rights identifiers removed' => ['P13', 'clerk', ra_person($F('130'), null, ['data_export_tool' => '3']), [], $open],
    'export rights per instrument: none on enrol' => ['P13', 'clerk', ra_person($F('130'), null, ['data_export_tool' => '', 'data_export_instruments' => '[enrol,0][visit,1][lab,1]']), [], $open],
    'no create, rename or delete' => ['P14', 'clerk', ra_person($F('130'), null, ['record_create' => '0']), [], $open],
    'may lock records' => ['P14', 'clerk', ra_person($F('130'), null, ['lock_record' => '2']), [], $open],
    'form locked: fields read only' => ['P14', 'clerk', ra_person($F('130')), ['locked' => true], $open],
    'expired person' => ['P15', 'clerk', ra_person($F('130'), null, ['expiration' => '2020-01-01']), [], $shut],
    'person removed from the project' => ['P15', 'clerk', null, [], $none],
    'rights cannot be read' => ['P15', 'clerk', ra_person($F('130')), ['throws' => true], $none],
    'nobody signed in' => ['P15', null, null, [], $none],
    'username with capitals' => ['P20', 'Clerk.One', ra_person($F('130')), [], $open],
    'username in e-mail form' => ['P20', 'a.b@site.org', ra_person($F('130')), [], $open],
    'username with accents' => ['P20', 'ngué_é', ra_person($F('130')), [], $open],
    'username all digits' => ['P20', '20261212', ra_person($F('130')), [], $open],
    'username all digits, no access to enrol' => ['P20', '20261212', ra_person($F('128')), [], $shut],
];

REDCap::$admins = ['admin']; REDCap::$designers = ['designer'];
foreach ($PEOPLE as $kind => list($P, $user, $rights, $opt, $want)) {
    $row = $BAD + ['redcap_data_access_group' => $opt['dag'] ?? (($opt['group'] ?? 7) === 8 ? 'south' : 'north')];
    $mk = function () use ($DICT, $row, $user, $rights, $opt) {
        $m = ra_mod($DICT, ['1' => [351 => $row]], $user, $rights);
        REDCap::$rightsThrows = !empty($opt['throws']); REDCap::$rightsByPid = !empty($opt['byPid']);
        return $m;
    };
    $g = $opt['group'] ?? null;
    $m = $mk();
    $p = ra_page($m, 'visit', '1', 'form', 351, 1, $g);
    $can = $want === $open; $off = $want === $none;
    ra_check("$kind: saved values of the other form in the page source", $P, 'page', $can ? [SECRET_DATE, SECRET_TEXT, SECRET_NUM] : [], $secrets($p['html']));
    if ($off) ra_check("$kind: the page is sent no rule", $P, 'page', [], $p['cfg']['rules'] ?? []);
    else foreach (['x_date' => 'compared with what is typed', 'x_gate' => 'compared with a fixed value, in "when"', 'x_vgate' => 'compared with a field of this form, in "when"', 'x_third' => 'compared with a third form'] as $f => $how)
        ra_check("$kind: the rule across forms, $how, is " . ($can ? 'checked live' : 'left to the save'), $P, 'page', !$can, !empty(ra_rule($p, $f)['deferred']));
    $els = $ELS;
    if (!empty($opt['locked']) || !empty($opt['visitRO'])) foreach ($els as &$e) { $e += [2 => 'text', 3 => 'input', 4 => false]; $e[5] = true; } unset($e);
    $dom = ra_dom($p['cfg'], $els, [['set' => ['high' => '9']]], true);
    $inv = array_keys(array_filter($dom[0]['fields'], function ($d) { return $d['invalid'] === 'true'; })); sort($inv);
    ra_check("$kind: fields the page marks", $P, 'page', $can ? $ALL : ($off ? [] : ['high']), $inv);   // a barred form: no verdict, also where the field is compared with a fixed value (ASSERT-2)
    ra_check("$kind: Save held by the broken rule on this form", $P, 'save', empty($opt['locked']) && empty($opt['visitRO']) && !$off, $dom[0]['saveHeld']);
    ra_check("$kind: Save free once only the rules across forms are broken", $P, 'save', false, $dom[1]['saveHeld']);
    ra_check("$kind: a value of the other form in a message", $P, 'page', [], $secrets(json_encode($dom)));
    if ($want === $shut) {
        // The docs (USER_GUIDE, "Deferred means detection"): the check is left to the audit. Does the person learn that?
        $told = array_keys(array_filter($dom[0]['fields'], function ($d) { return strpos((string) ra_text($d['msg']), 'checked after the record is saved') !== false; })); sort($told);
        ra_check("$kind: the page says which checks are left to the save", $P, 'page', ['x_date', 'x_gate', 'x_text', 'x_third', 'x_vgate'], $told);
    }
    $m = $mk();
    list($ai, $au, $al) = ra_save($m, 'visit', '1', 351, 1, null, $g);
    ra_check("$kind: the audit logs every broken rule", $P, 'audit', $ALL, ra_fields($ai));
    ra_check("$kind: no rule problem in the log", $P, 'audit', [], $au);
    ra_check("$kind: no value of the other form in the log", $P, 'audit', [], $secrets(json_encode($al)));
    // The other form is saved by somebody else: the rules on "visit" are checked again.
    $m = $mk();
    list($ai2) = ra_save($m, 'enrol', '1', 351, 1, null, $g);
    ra_check("$kind: saving the other form re-checks the rules that read it", $P, 'audit', ['x_date', 'x_gate', 'x_text', 'x_third', 'x_vgate'], ra_fields($ai2));
    // What the person types on the page they opened: a corrected value gives OK only where it was judged.
    if ($can) {
        $d2 = ra_dom($p['cfg'], $ELS, [['set' => ['x_date' => '2026-06-01', 'x_text' => 'zztop-77']]], true)[1]['fields'];
        ra_check("$kind: a corrected value is accepted live", $P, 'page', ['false', 'false'], [$d2['x_date']['invalid'], $d2['x_text']['invalid']]);
    }
}
REDCap::$rightsThrows = false; REDCap::$rightsByPid = false;

// ---- RT-S1 again: what a person without access can work out from yes/no answers ------------------
// The person edits "lab" (lab_n), may not open "enrol" (limit_n), and opens "visit" where a rule compares the two.
foreach (['clerk without access to enrol' => ['P11', 'clerk', ra_person($F('128')), 'form'],
          'designer without access to enrol' => ['P3', 'designer', ra_person($F('128'), null, ['design' => '1']), 'form'],
          'clerk in a group without access' => ['P6', 'clerk', ra_person($F('0', '1', '1'), 7), 'form'],
          'survey respondent of both surveys' => ['P16', null, null, 'survey']] as $kind => list($P, $user, $rights, $ctx)) {
    $answers = [];
    foreach (['100', '437', '438', '900'] as $try) {
        $m = ra_mod($DICT, ['1' => [351 => ['lab_n' => $try] + $BAD]], $user, $rights);
        $p = ra_page($m, 'visit', '1', $ctx);
        $answers[] = json_encode(ra_rule($p, 'x_third')['assertAst']) . ra_dom($p['cfg'], [['x_third', 'q']])[0]['fields']['x_third']['invalid'];
    }
    ra_check("$kind: the answer does not follow the person's own value (four saves of lab_n)", $P, 'page', 1, count(array_unique($answers)), 'tests/rights_assert_php.php, oracle block');
}

// ---- P16: survey respondents ------------------------------------------------------------------------
foreach (['public link, nobody signed in' => [null, null], 'administrator signed in in the same browser' => ['admin', null], 'clerk with full rights signed in' => ['clerk', ra_person($F('130'))]] as $kind => list($user, $rights)) {
    $m = ra_mod($DICT, ['1' => [351 => $BAD]], $user, $rights);
    $p = ra_page($m, 'visit', '1', 'survey');
    ra_check("$kind: saved values of the other form in the page source", 'P16', 'survey', [], $secrets($p['html']));
    ra_check("$kind: names of the other form's fields in the messages", 'P16', 'survey', false, (bool) preg_match('/start_date|limit_n|staff/', json_encode(ra_dom($p['cfg'], $ELS))));
    $dom = ra_dom($p['cfg'], $ELS, [['set' => ['high' => '9']]], true);
    ra_check("$kind: the rule on the survey's own fields holds the save", 'P16', 'survey', [true, false], [$dom[0]['saveHeld'], $dom[1]['saveHeld']]);
    $m = ra_mod($DICT, ['1' => [351 => $BAD]], $user, $rights);
    list($ai, $au, $al) = ra_save($m, 'visit', '1', 351, 1, 'hash');
    ra_check("$kind: the audit logs every broken rule", 'P16', 'audit', $ALL, ra_fields($ai));
}
// a new record with no id yet
foreach ([['form', 'admin', null, 'P1'], ['form', 'clerk', ra_person($F('130')), 'P5'], ['form', 'clerk', ra_person($F('128')), 'P5'], ['survey', null, null, 'P16']] as list($ctx, $user, $rights, $P)) {
    $m = ra_mod($DICT, [], $user, $rights);
    $p = ra_page($m, 'visit', null, $ctx);
    $dom = ra_dom($p['cfg'], [['low', ''], ['high', ''], ['x_date', ''], ['x_text', ''], ['x_gate', ''], ['x_vgate', ''], ['x_third', '']], [['set' => ['low' => '4', 'high' => '3', 'x_date' => '2026-01-01', 'x_gate' => '2']]], true);
    ra_check('new record: nothing marked before typing', $P, $ctx === 'survey' ? 'survey' : 'page', [], array_keys(array_filter($dom[0]['fields'], function ($d) { return $d['invalid'] === 'true'; })));
    ra_check('new record: the rule on this form works, a blank other form breaks nothing', $P, $ctx === 'survey' ? 'survey' : 'page', ['high'], array_keys(array_filter($dom[1]['fields'], function ($d) { return $d['invalid'] === 'true'; })));
}

// ---- P17: paths with no page ------------------------------------------------------------------------
foreach (['Data Import Tool (a clerk, no access to enrol)' => ['clerk', ra_person($F('128')), 'visit', ['high', 'x_date', 'x_gate', 'x_text', 'x_third', 'x_vgate']],
          'API import (no instrument, no user)' => [null, null, null, $ALL],
          'mobile app sync (no user, instrument known)' => [null, null, 'visit', $ALL],
          'cron write (no instrument)' => [null, null, null, $ALL]] as $kind => list($user, $rights, $form, $want)) {
    $m = ra_mod($DICT, ['1' => [351 => $BAD]], $user, $rights);
    list($ai, $au) = ra_save($m, $form, '1');
    ra_check("$kind: the audit logs every broken rule", 'P17', 'import', $want, ra_fields($ai));
}
foreach (['administrator' => ['admin', null], 'designer, not an administrator' => ['designer', ra_person($F('130'), null, ['design' => '1'])], 'designer without access to enrol' => ['designer', ra_person($F('128'), null, ['design' => '1'])]] as $kind => list($user, $rights)) {
    $m = ra_mod($DICT, ['1' => [351 => $BAD], '2' => [351 => ['record_id' => '2', 'low' => '1', 'high' => '2', 'visit_complete' => '2']]], $user, $rights);
    $r = $m->scanProject(RA_PID);
    $got = array_map(function ($v) { return $v['record'] . ':' . $v['field']; }, $r['violations']); sort($got);
    ra_check("$kind: the scan lists every broken rule", 'P17', 'scan', array_map(function ($f) { return '1:' . $f; }, $ALL), $got);
    ra_check("$kind: no value of the other form in the scan rows", 'P17', 'scan', [], $secrets(json_encode($r['violations'])));
}

// ---- P18: double data entry ---------------------------------------------------------------------------
foreach (['1--1' => ['P18', 'first person'], '1--2' => ['P18', 'second person'], '1' => ['P18', 'merged record']] as $rec => list($P, $kind)) {
    $m = ra_mod($DICT, [(string) $rec => [351 => ['record_id' => (string) $rec] + $BAD]], 'clerk', ra_person($F('130'), null, ['double_data' => '1']));
    $p = ra_page($m, 'visit', (string) $rec);
    ra_check("double data entry, $kind: the rule across forms is live", $P, 'page', [SECRET_DATE, SECRET_TEXT, SECRET_NUM], $secrets($p['html']));
    list($ai) = ra_save($m, 'visit', (string) $rec);
    ra_check("double data entry, $kind: the audit logs every broken rule", $P, 'audit', $ALL, ra_fields($ai));
}
// ---- P19: project status. The module asks nothing of it: the rules come from the dictionary in force. ----
foreach (['development' => '0', 'production' => '1', 'analysis/cleanup' => '2', 'completed' => '3'] as $kind => $status) {
    $GLOBALS['status'] = $status;
    $m = ra_mod($DICT, ['1' => [351 => $BAD]], 'clerk', ra_person($F('130')));
    list($ai) = ra_save($m, 'visit', '1');
    ra_check("project in $kind: the audit logs every broken rule", 'P19', 'audit', $ALL, ra_fields($ai));
}

// ---- AJAX by hand: @UVASSERT has no endpoint, so the lookup endpoints refuse its fields ------------------
foreach (['admin' => [null, 'P1'], 'clerk' => [ra_person($F('128')), 'P5']] as $user => list($rights, $P)) {
    foreach (['unique-check', 'exists-check', 'nothing-known'] as $action) {
        $m = ra_mod($DICT, ['1' => [351 => $BAD]], $user, $rights);
        try { $a = $m->redcap_module_ajax($action, ['field' => 'x_date', 'values' => ['x_date' => '2026-01-01', 'staff' => 'a']], RA_PID, '1', 'visit', 351, 1, null, null, null, '', '', $user, null); }
        catch (\Throwable $e) { $a = ['threw' => get_class($e)]; }
        ra_check("$user asks $action for an @UVASSERT field", $P, 'ajax', [true, []], [!isset($a['used']) && (!isset($a['state']) || $a['state'] === 'unknown'), $secrets(json_encode($a))]);
    }
}
ra_done('rights_assert_php');
