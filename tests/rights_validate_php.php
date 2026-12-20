<?php
/**
 * @UVALIDATE for every kind of person: what the page is told, what a save logs
 * and what a scan finds. The check needs no right at all, so each of them must
 * get the same verdict; only values of forms a person may not open are kept back.
 *   php tests/rights_validate_php.php
 * UV_MATRIX=<file> adds one line for each check run: case, person, surface,
 * expected, actual, result, evidence (tab separated).
 * The table runs with the form levels of REDCap before 15.6 (0 to 3) and since (128, 129, 130, +8, +16).
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require __DIR__ . '/rights_validate_host.php';
use INSPIRE\UniversalValidator\CheckCharacter;

$n = 0; $fail = 0;
function told($v) { return is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR); }
function row($case, $person, $surface, $want, $got) {
    global $n, $fail;
    $n++; $ok = $want === $got;
    if (!$ok) { $fail++; fwrite(STDERR, "FAIL $case [$person, $surface]: expected " . told($want) . ', got ' . told($got) . "\n"); }
    if ($f = getenv('UV_MATRIX')) file_put_contents($f, implode("\t", [$case, $person, $surface, substr(told($want), 0, 160), substr(told($got), 0, 160), $ok ? 'pass' : 'fail', 'tests/rights_validate_php.php']) . "\n", FILE_APPEND);
}

// ---- the project --------------------------------------------------------------
$GOOD = 'FC1-0589C'; $BAD = 'FC1-0589D';
$D = [
    'record_id' => uvp_f('t_main'), 'flag' => uvp_f('t_main'),
    'sid'    => uvp_f('t_main', '@UVALIDATE={"blockSave":"hard"}'),
    'good'   => uvp_f('t_main', '@UVALIDATE={"blockSave":"hard"}'),
    'pool'   => uvp_f('t_main', '@UVALIDATE={"type":"pooled","idLengths":[8],"blockSave":"confirm"}', 'notes'),
    'near'   => uvp_f('t_main', '@UVALIDATE={"when":"[flag]=\'1\'","blockSave":"hard"}'),
    'far'    => uvp_f('t_main', '@UVALIDATE={"when":"[kind]=\'SECRET-77\'","blockSave":"hard"}'),
    'farno'  => uvp_f('t_main', '@UVALIDATE={"when":"[kind]=\'OTHER\'","blockSave":"hard"}'),
    'mixed'  => uvp_f('t_main', '@UVALIDATE={"when":"[kind]<>[flag]","blockSave":"hard"}'),
    'two'    => uvp_f('t_main', '@UVALIDATE={"algorithm":"luhn","when":"[kind]=\'SECRET-77\'"} @UVALIDATE={"algorithm":"none","pattern":"FC[0-9]-[0-9]{4}[A-Z]"}'),
    'ro'     => uvp_f('t_main', '@READONLY @UVALIDATE={"blockSave":"hard"}'),
    'hid'    => uvp_f('t_main', '@HIDDEN @UVALIDATE={"blockSave":"hard"}'),
    'kind'   => uvp_f('t_secret'),
    'oid'    => uvp_f('t_other', '@UVALIDATE'),
];
$v = ['flag' => '1', 'sid' => $BAD, 'good' => $GOOD, 'pool' => "$GOOD $BAD", 'near' => $BAD, 'far' => $BAD, 'farno' => $BAD,
      'mixed' => $BAD, 'two' => $BAD, 'ro' => $BAD, 'hid' => $BAD, 'kind' => 'SECRET-77', 'oid' => $BAD];
$rec = function ($id, $dag) use ($v) { return [351 => ['record_id' => $id] + $v + ['redcap_data_access_group' => $dag]]; };
$DATA = ['1' => $rec('1', 'north'), '2' => $rec('2', 'south'), '3' => $rec('3', '')];

// What the docs promise for everybody (USER_GUIDE Part 5 and 7, examples "blockSave", "Fields on other instruments"):
$AUDIT = ['invalid-id-saved sid: check-character', 'invalid-id-saved pool: check-character', 'invalid-id-saved near: check-character',
    'invalid-id-saved far: check-character', 'invalid-id-saved mixed: check-character', 'invalid-id-saved two: check-character',
    'invalid-id-saved ro: check-character', 'invalid-id-saved hid: check-character'];
sort($AUDIT);

/** The page, put in words that do not depend on how the configuration is spelled. */
function pageSays($p) {
    $cfg = $p['cfg']; $o = [];
    foreach (['sid', 'near', 'far', 'farno', 'mixed', 'two'] as $f) {
        $r = uvp_rule($cfg, $f);
        if ($r === null) { $o[$f] = 'no rule'; continue; }
        if (!empty($r['deferred'])) { $o[$f] = 'not checked here' . (!empty($r['deferredWhy']) ? ' (says why)' : ''); continue; }
        $w = json_encode($r['whenAst'] ?? ($r['branches'][0]['whenAst'] ?? null));
        $o[$f] = ($r['blockSave'] ?? (isset($r['branches']) ? 'branches' : 'off')) . (!empty($r['snapshotFields']) || !empty($r['branches'][0]['snapshotFields']) ? ', saved value read' : '') . ($w === 'null' ? '' : ' when ' . $w);
    }
    $o['saved value of the other form in the page'] = strpos(preg_replace('/"when":"[^"]*"/', '', $p['html']), 'SECRET') !== false;
    $b = array_keys($cfg['scanFields'] ?? []); sort($b);
    $o['scan buttons'] = implode(' ', $b);   // the page itself leaves out a box it cannot write in
    return $o;
}
$PAGE = ['sid' => 'hard', 'near' => 'hard when ["cmp","=",["ref","flag",null],["lit","1"]]', 'far' => 'hard, saved value read when ["const",true]',
    'farno' => 'hard, saved value read when ["const",false]', 'mixed' => 'hard, saved value read when ["cmp","<>",["lit","SECRET-77"],["ref","flag",null]]',
    'two' => 'branches, saved value read when ["const",true]', 'saved value of the other form in the page' => true, 'scan buttons' => 'far farno good hid mixed near pool ro sid two'];
$BARRED = ['mixed' => 'not checked here (says why)', 'far' => 'not checked here (says why)', 'farno' => 'not checked here (says why)', 'two' => 'not checked here (says why)', 'saved value of the other form in the page' => false] + $PAGE;
// A record of another group, or a person whose rights cannot be read: no rule of the module is in the page.
$NONE = ['saved value of the other form in the page' => false, 'scan buttons' => ''] + array_fill_keys(array_keys($PAGE), 'no rule');

$levels = ['before 15.6' => ['none' => '0', 'read' => '2', 'edit' => '1', 'resp' => '3'], '15.6 and later' => ['none' => '128', 'read' => '129', 'edit' => '130', 'resp' => '138'],
    '15.6 as numbers' => ['none' => 128, 'read' => 129, 'edit' => 130, 'resp' => 138], '15.6 with delete' => ['none' => '128', 'read' => '129', 'edit' => '146', 'resp' => '154']];
foreach ($levels as $gen => $L) {
    $r = function (array $over = [], $group = null, array $more = []) use ($L) {
        $f = $over + ['t_main' => $L['edit'], 't_other' => $L['edit'], 't_secret' => $L['edit']];
        return ['forms' => array_filter($f, function ($x) { return $x !== 'gone'; }), 'group_id' => $group, 'expiration' => '', 'data_export_tool' => '1'] + $more;
    };
    $role = ['role_id' => 5, 'role_name' => 'Data entry', 'unique_role_name' => 'U-527D39JXAC'];
    // person => [options of the stand-in, the page they must get]
    $P = [
        'P1 administrator' => [['user' => 'admin'], $PAGE],
        'P2 administrator viewing as a user (the framework answers as that user)' => [['user' => 'clerk', 'rights' => $r()], $PAGE],
        'P3 designer, no group' => [['user' => 'dee', 'designers' => ['dee'], 'rights' => $r()], $PAGE],
        'P4 designer in a group' => [['user' => 'dee', 'designers' => ['dee'], 'rights' => $r([], 7)], $PAGE],
        'P5 no design rights, no group' => [['user' => 'clerk', 'rights' => $r()], $PAGE],
        'P6 no design rights, in a group' => [['user' => 'clerk', 'rights' => $r([], 7)], $PAGE],
        'P7 role, no group' => [['user' => 'clerk', 'rights' => $r([], null, $role)], $PAGE],
        'P8 role in a group, role bars the other form' => [['user' => 'clerk', 'rights' => $r(['t_secret' => $L['none']], 7, $role)], $BARRED],
        'P9 several groups, switched to the other' => [['user' => 'clerk', 'rights' => $r([], 8)], $NONE],
        'P11a this form read only' => [['user' => 'clerk', 'rights' => $r(['t_main' => $L['read']])], $PAGE],
        'P11a this form with edit survey responses' => [['user' => 'clerk', 'rights' => $r(['t_main' => $L['resp']])], $PAGE],
        'P11c when-form: none' => [['user' => 'clerk', 'rights' => $r(['t_secret' => $L['none']])], $BARRED],
        'P11c when-form: read only' => [['user' => 'clerk', 'rights' => $r(['t_secret' => $L['read']])], $PAGE],
        'P11c when-form: edit survey responses' => [['user' => 'clerk', 'rights' => $r(['t_secret' => $L['resp']])], $PAGE],
        'P12 when-form missing from the rights' => [['user' => 'clerk', 'rights' => $r(['t_secret' => 'gone'])], $BARRED],
        'P12 unknown code on the when-form' => [['user' => 'clerk', 'rights' => $r(['t_secret' => '77'])], $BARRED],
        'P12 no forms in the rights' => [['user' => 'clerk', 'rights' => ['forms' => [], 'group_id' => null]], $BARRED],
        'P13 no export rights' => [['user' => 'clerk', 'rights' => ['data_export_tool' => '0', 'data_export_instruments' => ['t_secret' => '0']] + $r()], $PAGE],
        'P14 locked form' => [['user' => 'clerk', 'rights' => $r(), 'locked' => true], $PAGE],
        'P14 locked record' => [['user' => 'clerk', 'rights' => $r(), 'recordLocked' => true], $PAGE],
        'P15 rights expired' => [['user' => 'clerk', 'rights' => ['expiration' => '2020-01-01'] + $r()], $BARRED],
        'P15 removed from the project' => [['user' => 'clerk'], $NONE],
        'P15 rights unreadable' => [['user' => 'clerk', 'rightsThrow' => true], $NONE],
        "P20 o'brien" => [['user' => "o'brien", 'rights' => $r()], $PAGE],
        'P20 e-mail address as name' => [['user' => 'a.b+c@x.org', 'rights' => $r()], $PAGE],
        'P20 mixed case' => [['user' => 'ClerK', 'rights' => $r()], $PAGE],
        'P20 100 characters' => [['user' => str_repeat('k', 100), 'rights' => $r()], $PAGE],
        'P20 only digits' => [['user' => '149', 'rights' => $r()], $PAGE],
    ];
    foreach ($P as $who => list($o, $want)) {
        $who2 = "$who ($gen)";
        $new = function () use ($D, $DATA, $o) { return uvp_mod($D, $DATA, $o); };
        $got = pageSays(uvp_page($new(), 't_main', '1'));
        foreach ($want as $k => $w) row("page: $k", $who2, 'page', $w, $got[$k]);
        $log = uvp_save($new(), 't_main', '1'); sort($log);
        row('save audit finds the 8 bad IDs', $who2, 'save', $AUDIT, $log);
        $s = uvp_scan($new());
        row('scan finds 9 bad IDs in each of 3 records', $who2, 'scan', ['complete', 27], [$s['status'], count($s['found'])]);
        $s = uvp_scan($new(), 7);
        row('scan kept to group 7 lists its record only', $who2, 'scan', ['complete', 9, '1'], [$s['status'], count($s['found']), implode(',', array_unique(array_map(function ($f) { return explode(' ', $f)[0]; }, $s['found'])))]);
    }
}

// ---- P10 records of other groups, of none, moved ---------------------------------
foreach (['1' => 'own group', '2' => 'another group', '3' => 'no group'] as $id => $w) {
    $m = uvp_mod($D, $DATA, ['user' => 'clerk', 'rights' => ['forms' => ['t_main' => '130', 't_secret' => '130'], 'group_id' => 7]]);
    $log = uvp_save($m, 't_main', (string) $id); sort($log);
    row('save audit finds the 8 bad IDs', "P10 record of $w", 'save', $AUDIT, $log);
}
// ---- P16 a survey: the rules, and nothing of the record --------------------------
foreach (['P16 respondent, nobody signed in' => ['user' => null], 'P16 browser where an administrator is signed in' => ['user' => 'admin']] as $who => $o) {
    $p = uvp_page(uvp_mod($D, $DATA, $o), 't_main', '1', true);
    row('page: the bad ID is checked and held', $who, 'survey', 'hard', uvp_rule($p['cfg'], 'sid')['blockSave'] ?? null);
    row('page: no saved value, condition, or field of another form', $who, 'survey', [false, false, false],
        [strpos($p['html'], 'SECRET') !== false, strpos($p['html'], '[kind]') !== false, strpos($p['html'], '"kind"') !== false]);
    row('page: a condition on another form is left to the save, true or false alike', $who, 'survey', [[true, ['const', true]], [true, ['const', true]]],
        array_map(function ($f) use ($p) { $r = uvp_rule($p['cfg'], $f); return [!empty($r['deferred']), $r['whenAst']]; }, ['far', 'farno']));
    $q = uvp_page(uvp_mod($D, $DATA, $o + ['settings' => ['shared-reference-fields' => 'kind']]), 't_main', '1', true);
    row('page: once the project shares the field, the condition settled on the server decides', $who, 'survey', [['const', true], ['const', false], false],
        [uvp_rule($q['cfg'], 'far')['whenAst'], uvp_rule($q['cfg'], 'farno')['whenAst'], strpos($q['html'], 'SECRET') !== false]);
    row('page: a condition that mixes both forms is not checked', $who, 'survey', true, !empty(uvp_rule($p['cfg'], 'mixed')['deferred']));
    $log = uvp_save(uvp_mod($D, $DATA, $o), 't_main', '1', 1, true); sort($log);
    // beside them, one line a rule tells the study team which rules the survey page says nothing about
    $hint = array_values(array_filter($log, function ($l) { return strpos($l, 'Shared reference fields') !== false; }));
    row('save audit finds the 8 bad IDs', $who, 'survey', $AUDIT, array_values(array_diff($log, $hint)));
    row('the log names the rules the survey page says nothing about', $who, 'survey', ['far', 'farno', 'mixed', 'two'],
        array_map(function ($l) { return preg_match('/^uvalidate-unconfigurable (\w+):/', $l, $x) ? $x[1] : $l; }, $hint));
}
// a survey that shows one section per page: the condition on the first page, the ID on the second
$PG = ['record_id' => uvp_f('t_main'), 'kind' => uvp_f('t_main'), 'sid' => uvp_f('t_main', '@UVALIDATE={"when":"[kind]=\'1\'","blockSave":"hard"}', 'text', '', ['section_header' => 'Page two']), 'near' => uvp_f('t_main', '@UVALIDATE={"blockSave":"hard"}')];
foreach (['1' => true, '2' => false, '' => false] as $kind => $on) foreach ([1, 2, null] as $page) {
    if ($page === null) unset($_GET['__page__']); else $_GET['__page__'] = (string) $page;
    $cfg = uvp_page(uvp_mod($PG, ['1' => [351 => ['record_id' => '1', 'kind' => (string) $kind]]], ['user' => null, 'bySection' => 't_main']), 't_main', '1', true)['cfg'];
    $r = uvp_rule($cfg, 'sid'); $n2 = uvp_rule($cfg, 'near');
    $want = $page === 2 ? ['const', $on] : null;
    $got = $r === null ? 'no rule' : (!empty($r['deferred']) ? 'not checked' : json_encode($r['whenAst'] ?? null));
    row("two-page survey, page " . json_encode($page) . ", condition answered '$kind'", 'P16 respondent, nobody signed in', 'survey', $page === 2 ? json_encode($want) : 'any', $page === 2 ? $got : 'any');
    row("two-page survey, page " . json_encode($page) . ": a rule with no condition is kept", 'P16 respondent, nobody signed in', 'survey', true, $page === 1 || $n2 !== null);
    if (getenv('UV_SHOW')) echo json_encode($page), " kind='$kind' ", $got, ' | near ', $n2 === null ? 'absent' : 'there', "\n";
}
unset($_GET['__page__']);
$log = uvp_save(uvp_mod($PG, ['1' => [351 => ['record_id' => '1', 'kind' => '1', 'sid' => 'FC1-0589D']]], ['user' => null, 'bySection' => 't_main']), 't_main', '1', 1, true);
if (getenv('UV_SHOW')) echo json_encode($log), "\n";
row('two-page survey: the save of page two is judged', 'P16 respondent, nobody signed in', 'audit', true, in_array('invalid-id-saved sid: check-character', $log, true));

// ---- P17 no page at all: import, API, the app, a cron ----------------------------
foreach (['P17 no user (API, cron)' => ['user' => null], 'P17 import by a person barred from every form' => ['user' => 'clerk', 'rights' => ['forms' => ['t_main' => '128', 't_secret' => '128'], 'group_id' => 7]]] as $who => $o) {
    $m = uvp_mod($D, $DATA, $o); $m->projectIdReturn = null;
    $log = uvp_save($m, 't_main', '1'); sort($log);
    row('save audit finds the 8 bad IDs', $who, 'import', $AUDIT, $log);
}
// ---- P18 double data entry: records 5--1, 5--2 and the merged 5 ------------------
$DDE = ['5--1' => $rec('5--1', ''), '5--2' => $rec('5--2', ''), '5' => $rec('5', '')];
foreach ($DDE as $id => $_) {
    $log = uvp_save(uvp_mod($D, $DDE, ['user' => 'clerk', 'rights' => ['forms' => ['t_main' => '1', 't_secret' => '1'], 'group_id' => null, 'double_data' => '1']]), 't_main', (string) $id); sort($log);
    row('save audit finds the 8 bad IDs', "P18 record $id", 'save', $AUDIT, $log);
    $p = pageSays(uvp_page(uvp_mod($D, $DDE), 't_main', (string) $id));
    row('page: far', "P18 record $id", 'page', $PAGE['far'], $p['far']);
}
// ---- repeating forms and events: each instance by its own value ------------------
$RD = ['record_id' => uvp_f('t_main'), 'rid' => uvp_f('t_rep', '@UVALIDATE={"when":"[rk]=\'1\'"}'), 'rk' => uvp_f('t_rep')];
$RDATA = ['1' => [351 => ['record_id' => '1'], 'repeat_instances' => [351 => ['t_rep' => [1 => ['rid' => $GOOD, 'rk' => '1'], 2 => ['rid' => $BAD, 'rk' => '1'], 3 => ['rid' => $BAD, 'rk' => '0'], 11 => ['rid' => $BAD, 'rk' => '1']]]]]];
foreach ([1 => [], 2 => ['invalid-id-saved rid: check-character'], 3 => [], 11 => ['invalid-id-saved rid: check-character'], 12 => []] as $i => $want) {
    row("repeating form, instance $i", 'P1 administrator', 'save', $want, uvp_save(uvp_mod($RD, $RDATA, ['repeats' => [351 => ['t_rep' => '']]]), 't_rep', '1', $i));
}
row('repeating form, every instance', 'P1 administrator', 'scan', ['1 rid: check-character', '1 rid: check-character'], uvp_scan(uvp_mod($RD, $RDATA, ['repeats' => [351 => ['t_rep' => '']]]))['found']);
$RE = ['1' => [351 => ['record_id' => '1'], 'repeat_instances' => [352 => ['' => [1 => ['rid' => $BAD, 'rk' => '1'], 2 => ['rid' => $GOOD, 'rk' => '1']]]]]];
$oE = ['repeats' => [352 => ''], 'events' => [351 => 'enrolment_arm_1', 352 => 'visit_arm_1']];
row('repeating event, instance 1', 'P1 administrator', 'save', ['invalid-id-saved rid: check-character'], uvp_save(uvp_mod($RD, $RE, $oE), 't_rep', '1', 1, false, 352));
row('repeating event, instance 2', 'P1 administrator', 'save', [], uvp_save(uvp_mod($RD, $RE, $oE), 't_rep', '1', 2, false, 352));

// ---- Missing Data Codes ----------------------------------------------------------
$MD = ['record_id' => uvp_f('t_main'), 'a' => uvp_f('t_main', '@UVALIDATE'), 'b' => uvp_f('t_main', '@UVALIDATE={"type":"pooled"}')];
foreach ([['NASK', [], 'the code itself'], ['nask', ['invalid-id-saved a: check-character', 'invalid-id-saved b: no-id;junk'], 'the code in another case'], ['NASK ', null, 'the code with a space']] as list($val, $want, $w)) {
    $log = uvp_save(uvp_mod($MD, ['1' => [351 => ['record_id' => '1', 'a' => $val, 'b' => $val]]], ['missing' => "NASK, Not asked\n-99, Unknown"]), 't_main');
    if ($want !== null) row("Missing Data Code: $w", 'P1 administrator', 'save', $want, $log);
}

// ---- the same tag on two forms: a save of the condition's form judges both (VALIDATE-2) ----
$same = '@UVALIDATE={"when":"[kind]=\'1\'"}';
$TWO = ['record_id' => uvp_f('t_main'), 'kind' => uvp_f('t_main'), 'a' => uvp_f('t_main', $same), 'b' => uvp_f('t_secret', $same), 'c' => uvp_f('t_secret', '@UVALIDATE={"when":"[kind]=\'1\'","note":"x"}')];
foreach (['1' => ['invalid-id-saved a: check-character', 'invalid-id-saved b: check-character', 'invalid-id-saved c: check-character'], '2' => []] as $kind => $want) {
    $val = ['1' => [351 => ['record_id' => '1', 'kind' => (string) $kind, 'a' => $BAD, 'b' => $BAD, 'c' => $BAD, 't_main_complete' => '2', 't_secret_complete' => '2']]];
    foreach (['P1 administrator' => [], 'P13 barred from the other form' => ['user' => 'clerk', 'rights' => ['forms' => ['t_main' => '130', 't_secret' => '128'], 'group_id' => null]]] as $who => $o) {
        $log = uvp_save(uvp_mod($TWO, $val, $o), 't_main', '1');
        $got = []; foreach ($log as $l) { list($m, $rest) = explode(' ', $l, 2); list($fs, $why) = explode(': ', $rest, 2); foreach (explode(', ', $fs) as $x) $got[] = "$m $x: $why"; }
        sort($got);
        row("the same tag on two forms, condition $kind", $who, 'save', $want, $got);
    }
}
echo "rights_validate_php: $n checks, $fail failure(s)\n";
exit($fail ? 1 : 0);
