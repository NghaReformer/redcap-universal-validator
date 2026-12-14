<?php
/**
 * rights_unique_db.php - @UVUNIQUE for every kind of person, over a real
 * database (tests/rights_unique_world.php), 2026-12-12.
 *
 * Expected answers come from docs/action_tag_validation_examples.md
 * ("@UVUNIQUE - no duplicates across records") and README.md, worked out by
 * expectAnswer() below, which shares no code with the module.
 *
 * Run:  dbtest.sh my80 unique D:/.../worktree tests/rights_unique_db.php [case ...]
 * Writes one row per check to tests/out_unique/matrix_<engine>.csv.
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/rights_unique_world.php';

$n = 0; $fail = 0; $CASE = ''; $ROWS = [];
function row($person, $surface, $what, $expected, $actual, $evidence = '', $knownTag = null) {
    global $n, $fail, $CASE, $ROWS;
    $n++;
    $e = is_string($expected) ? $expected : json_encode($expected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $a = is_string($actual) ? $actual : json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ok = $e === $a;
    if (!$ok) { $fail++; fwrite(STDERR, "FAIL [$CASE] $person/$surface: $what\n   expected $e\n   actual   $a\n"); }
    $ROWS[] = [$CASE . ': ' . $what, $person, $surface, $e, $a, $ok ? 'pass' : 'fail', 'tests/rights_unique_db.php ' . $CASE . ($evidence !== '' ? ' ' . $evidence : '')];
    return $ok;
}

W::connect();
W::schema();
W::$system = [];
@session_id('uvunique' . getmypid()); @session_start();

/** "used by 3" / "used" / "free" / "unknown: why" / "refused: why" of an answer. */
function say($a) {
    if (!is_array($a)) return 'nothing';
    if (isset($a['error'])) return 'refused' . (isset($a['why']) ? ': ' . $a['why'] : ' (' . $a['error'] . ')');
    if (!empty($a['unknown'])) return 'unknown' . (isset($a['why']) ? ': ' . $a['why'] : '');
    if (!array_key_exists('used', $a)) return 'odd ' . json_encode($a);
    return $a['used'] ? 'used' . (($a['record'] ?? null) !== null ? ' by ' . $a['record'] : '') . (isset($a['field']) ? ' in ' . $a['field'] : '') : 'free';
}
const NO_FORM = 'refused: you do not have access to every form this lookup reads';
const NO_GROUP = 'refused: this record is not in your Data Access Group';
const NO_RIGHTS = 'refused: your rights to the forms this lookup reads could not be read just now';

/** The basic project: the tag on "result", its companions on "enrol". */
function basic(array $tags = []) {
    W::$db->begin_transaction();
    W::wipe();
    W::dict([
        'record_id' => fld('enrol'), 'site' => fld('enrol'), 'alt' => fld('enrol'), 'gate' => fld('enrol'),
        'tok'  => fld('result', $tags['tok'] ?? '@UVUNIQUE'),
        'tokw' => fld('result', $tags['tokw'] ?? '@UVUNIQUE={"with":["site"]}'),
        'toka' => fld('result', $tags['toka'] ?? '@UVUNIQUE={"also":["alt"]}'),
        'tokd' => fld('result', $tags['tokd'] ?? '@UVUNIQUE={"scope":"dag"}'),
        'tokm' => fld('result', $tags['tokm'] ?? '@UVUNIQUE={"max":2}'),
        'tokv' => fld('result', $tags['tokv'] ?? '@UVUNIQUE={"when":"[gate]=\'1\'"}'),
        'other_note' => fld('other'),
    ]);
    // records 1,3 north; 2,5 south; 4,6 in no group
    $e = [];
    foreach ([1 => 7, 2 => 8, 3 => 7, 4 => null, 5 => 8, 6 => null] as $r => $g) {
        $e[] = [$r, 351, 1, $g, ['site' => $r % 2 ? 'A' : 'B', 'alt' => "ALT-$r", 'gate' => '1', 'tok' => "T-$r", 'tokw' => $r === 1 && !in_array($GLOBALS['CASE'], ['persons', 'forged'], true) ? 'W-1' : 'W', 'toka' => "X-$r",
                'tokd' => "D-$r", 'tokm' => "M-$r", 'tokv' => "V-$r"]];
    }
    W::bulk($e);
    W::$db->commit();
}
function person($group = null, array $forms = [], array $more = [], $gen = 'new') {
    $f = $forms + ['enrol' => 1, 'result' => 1, 'other' => 1];
    if ($gen === 'new') foreach ($f as $k => $v) if (in_array($v, [0, 1, 2, 3], true)) $f[$k] = [0 => '128', 1 => '130', 2 => '129', 3 => '138'][$v];
    if ($gen === 'int') foreach ($f as $k => $v) if (in_array($v, [0, 1, 2, 3], true)) $f[$k] = [0 => 128, 1 => 130, 2 => 129, 3 => 138][$v];
    if ($gen === 'old') foreach ($f as $k => $v) if (is_int($v)) $f[$k] = (string) $v;
    return $more + ['username' => '', 'expiration' => '', 'group_id' => $group === null ? '' : (string) $group, 'role_id' => null, 'forms' => $f, 'design' => '0',
        'data_export_tool' => '1', 'forms_export' => ['enrol' => '1', 'result' => '1', 'other' => '1'], 'record_create' => '1', 'record_rename' => '0', 'record_delete' => '0'];
}

$CASES = [];

/* ---- every kind of person: what each field's question answers, what the save logs, what the page holds ---- */
$CASES['persons'] = function () {
    $role = ['role_id' => '5', 'role_name' => 'Data entry', 'unique_role_name' => 'U-527D39JXAC'];
    // what a person in no group, or an administrator, is told about record 1
    $full = ['tok' => ['used by 3', 'used by 2', 'used by 4', 'free'], 'tokw' => ['used by 3'], 'toka' => ['used by 2 in alt'], 'tokd' => ['used by 3', 'free'],
             'tokm' => ['free', 'used'], 'tokv' => ['used by 3']];
    $north = ['tok' => ['used by 3', 'used', 'used', 'free'], 'toka' => ['used']] + $full;
    $barredEnrol = ['tokw' => [NO_FORM], 'toka' => [NO_FORM]];
    $P = [
        ['P1', 'administrator', 'admin', person(), $full],
        ['P1', 'administrator with a group in the rights row', 'admin', person(7), $full],
        ['P3', 'designer, no group', 'designer', person(null, [], ['design' => '1']), $full],
        ['P4', 'designer in a group', 'designer', person(7, [], ['design' => '1']), $north],
        ['P5', 'no design rights, no group', 'clerk', person(), $full],
        ['P6', 'no design rights, in a group', 'clerk', person(7), $north],
        ['P7', 'rights from a role', 'clerk', person(null, [], $role), $full],
        ['P8', 'rights from a role, in a group', 'clerk', person(7, [], $role), $north],
        ['P11a', 'tagged form read only', 'clerk', person(null, ['result' => 2]), $full],
        ['P11a', 'tagged form with survey responses', 'clerk', person(null, ['result' => 3]), $full],
        ['P11b', 'no access to the form of "with" and "also"', 'clerk', person(null, ['enrol' => 0]), $barredEnrol + ['tokv' => ['used by 3']] + $full],
        ['P11b', 'the same, in a group', 'clerk', person(7, ['enrol' => 0]), $barredEnrol + $north],
        ['P11b', 'read only on the form of "with" and "also"', 'clerk', person(null, ['enrol' => 2]), $full],
        ['P11c', 'no access to an unrelated form', 'clerk', person(null, ['other' => 0]), $full],
        ['P13', 'no export rights', 'clerk', person(null, [], ['data_export_tool' => '0', 'forms_export' => ['enrol' => '0', 'result' => '0', 'other' => '0']]), $full],
        ['P13', 'de-identified export only', 'clerk', person(null, [], ['data_export_tool' => '2', 'forms_export' => ['enrol' => '2', 'result' => '2', 'other' => '2']]), $full],
        ['P14', 'no create, rename, delete', 'clerk', person(null, [], ['record_create' => '0']), $full],
        ['P20', 'username with capitals and dots', 'Clerk.One', person(), $full],
        ['P20', 'e-mail username', 'c.l@example.org', person(), $full],
        ['P20', 'accented username', "cl\u{e9}rk", person(), $full],
        ['P20', 'username of digits', '12345', person(), $full],
        ['P20', 'username of digits, in a group', '12345', person(7), $north],
    ];
    foreach (['new', 'int', 'old'] as $gen) {
        foreach ([[false, true], [true, true], [false, false], [true, false]] as $ci => list($confine, $column)) {
            if ($gen !== 'new' && $ci > 0) continue;
            foreach ($P as list($p, $who, $user, $rights, $want)) {
                basic();
                if ($gen !== 'new') {
                    foreach ($rights['forms'] as $k => $v) $rights['forms'][$k] = $gen === 'int' ? (int) $v : ['128' => '0', '129' => '2', '130' => '1', '138' => '3'][$v];
                }
                W::$rights = [$user => $rights]; W::$user = $user; W::$confine = $confine; W::$groupColumn = $column;
                $ev = "rights=$gen confine=" . (int) $confine . ' column=' . (int) $column;
                $ask = function ($f, $v, $with = []) { $_SESSION = []; return say(ask(module(), $f, [$f => $v] + $with, '1', 'result')); };
                $got = [
                    'tok' => [$ask('tok', 't-3 '), $ask('tok', 'T-2'), $ask('tok', 'T-4'), $ask('tok', 'T-1')],
                    'tokw' => [$ask('tokw', 'W')],              // site is on enrol: read from the record
                    'toka' => [$ask('toka', 'ALT-2')],
                    'tokd' => [$ask('tokd', 'D-3'), $ask('tokd', 'D-2')],
                    'tokv' => [$ask('tokv', 'V-3')],
                ];
                // tokm: one other holder is fine, two are not
                W::put(5, ['tokm' => 'M-3']);
                $got['tokm'] = [$ask('tokm', 'M-2'), $ask('tokm', 'M-3')];
                foreach ($got as $f => $g) row($p, 'ajax', "$who: [$f]", $want[$f], $g, $ev);
                // the save audit does not depend on who saved
                W::put(1, ['tok' => 'T-2', 'tokw' => 'W', 'toka' => 'ALT-2', 'tokd' => 'D-3', 'tokm' => 'M-3', 'tokv' => 'V-2']);
                $log = findings(saved(module(), '1', 'result'));
                row($p, 'audit', "$who: duplicates saved are logged", ['tok' => 'duplicate-value', 'tokw' => 'duplicate-value', 'toka' => 'duplicate-value',
                    'tokd' => 'duplicate-value', 'tokm' => 'over-limit', 'tokv' => 'duplicate-value'], $log, $ev);
                $_SESSION = $_SESSION;
                ob_start(); module()->redcap_every_page_top(W::$pid); $notice = ob_get_clean();
                $barred = isset($want['toka'][0]) && $want['toka'][0] === NO_FORM;      // "also" and "with" on a form this person may not open
                row($p, 'page', "$who: the next page says so, names no other record" . ($barred ? ', and tells nothing about a lookup that reads a barred form' : ''), $barred ? 'told, 4 lines, no other record' : 'told, 6 lines, no other record',
                    (strpos($notice, 'already recorded in another record') !== false ? 'told' : 'not told') . ', ' . substr_count($notice, '<li>') . ' lines, '
                    . (preg_match('/Record <b>[2-6]</', $notice) ? 'OTHER RECORD' : 'no other record'), $ev);
                // the page: each rule there, nothing of the others' records in it
                $c = page(module(), '1', 'result');
                $fields = [];
                foreach ($c['rules'] ?? [] as $r) if (($r['type'] ?? '') === 'unique') $fields = array_merge($fields, $r['fields']);
                sort($fields);
                row($p, 'page', "$who: rules on the page", ['tok', 'toka', 'tokd', 'tokm', 'tokv', 'tokw'], $fields, $ev);
                row($p, 'page', "$who: the page holds no value of another record", 'none', preg_match('/[TDXMV]-[2-6]|ALT-[2-6]/', json_encode($c)) ? 'A VALUE OF ANOTHER RECORD' : 'none', $ev);
            }
        }
    }
    // the tagged form itself barred
    foreach (['new', 'old'] as $gen) {
        basic(); W::$rights = ['clerk' => person(null, ['result' => 0], [], $gen)]; W::$user = 'clerk';
        row('P11a', 'ajax', 'no access to the form with the tag', NO_FORM, say(ask(module(), 'tok', ['tok' => 'T-3'], '1', 'result')), "rights=$gen");
    }
};

/* ---- P12: odd level codes ---- */
$CASES['levels'] = function () {
    $read = ['1' => 1, '2' => 1, '3' => 1, '129' => 1, '130' => 1, '138' => 1, '146' => 1, '154' => 1, '0' => 0, '128' => 0, '136' => 0, '144' => 0, '152' => 0];
    foreach ($read as $code => $ok) foreach ([(string) $code, (int) $code] as $c) {
        basic(); W::$rights = ['clerk' => person()]; W::$user = 'clerk';
        W::$rights['clerk']['forms']['result'] = $c;
        row('P12', 'ajax', 'form level ' . json_encode($c), $ok ? 'used by 3' : NO_FORM, say(ask(module(), 'tok', ['tok' => 'T-3'], '1', 'result')));
    }
    foreach (['131', '8', '', null, 'x', 4, [], true] as $c) {
        basic(); W::$rights = ['clerk' => person()]; W::$user = 'clerk';
        W::$rights['clerk']['forms']['result'] = $c;
        $a = say(ask(module(), 'tok', ['tok' => 'T-3'], '1', 'result'));
        row('P12', 'ajax', 'unknown form level ' . json_encode($c) . ' grants nothing and says the version is not known', 'refused, told',
            strpos($a, 'refused') === 0 && strpos($a, 'this version of REDCap') !== false ? 'refused, told' : $a);
    }
    // mixed codes in one project, a missing key, an empty list
    basic(); W::$user = 'clerk'; W::$rights = ['clerk' => person()];
    W::$rights['clerk']['forms'] = ['enrol' => '1', 'result' => 130, 'other' => '128'];
    row('P12', 'ajax', 'both generations in one person', 'used by 3', say(ask(module(), 'tokw', ['tokw' => 'W'], '1', 'result')));
    W::$rights['clerk']['forms'] = ['enrol' => '130'];
    row('P12', 'ajax', 'the form has no key in the rights', NO_FORM, say(ask(module(), 'tok', ['tok' => 'T-3'], '1', 'result')));
    W::$rights['clerk']['forms'] = [];
    row('P12', 'ajax', 'an empty list of forms', NO_FORM, say(ask(module(), 'tok', ['tok' => 'T-3'], '1', 'result')));
};

/* ---- P15: expired, removed, unreadable ---- */
$CASES['gone'] = function () {
    basic(); W::$user = 'clerk'; W::$rights = [];
    row('P15', 'ajax', 'person removed from the project', NO_RIGHTS, say(ask(module(), 'tok', ['tok' => 'T-3'], '1', 'result')));
    W::$rights = ['clerk' => person(7, [], ['expiration' => '2020-01-01'])];
    $a = say(ask(module(), 'tok', ['tok' => 'T-2'], '1', 'result'));
    row('P15', 'ajax', 'expired person in a group is never told another group\'s record', 'no record named', strpos($a, 'by 2') !== false ? $a : 'no record named', "answer: $a");
    W::$rights = ['clerk' => person(7)]; W::$rightsThrow = true;
    row('P15', 'ajax', 'rights that cannot be read', NO_RIGHTS, say(ask(module(), 'tok', ['tok' => 'T-3'], '1', 'result')));
    W::$rightsThrow = false;
};

/* ---- P9/P10: groups ---- */
$CASES['groups'] = function () {
    foreach ([false, true] as $confine) foreach ([true, false] as $column) {
        $ev = 'confine=' . (int) $confine . ' column=' . (int) $column;
        $as = function ($g) use ($confine, $column) { W::$user = 'clerk'; W::$rights = ['clerk' => person($g)]; W::$confine = $confine; W::$groupColumn = $column; $_SESSION = []; };
        $q = function ($f, $v, $rec, array $o = []) { return say(ask(module(), $f, [$f => $v], $rec, 'result', $o)); };
        basic(); $as(7);
        row('P10', 'ajax', 'record of another group, asked by hand', NO_GROUP, $q('tok', 'T-3', '2'), $ev);
        row('P10', 'ajax', 'record in no group, asked by hand', NO_GROUP, $q('tok', 'T-3', '4'), $ev);
        row('P10', 'ajax', 'a new record', 'used by 3', $q('tok', 'T-3', '99', ['payload' => ['newRecord' => true]]), $ev);
        row('P10', 'ajax', 'new record, scope dag: own group', 'used by 3', $q('tokd', 'D-3', '99', ['payload' => ['newRecord' => true]]), $ev);
        row('P10', 'ajax', 'new record, scope dag: other group', 'free', $q('tokd', 'D-2', '99', ['payload' => ['newRecord' => true]]), $ev);
        row('P10', 'ajax', 'new record whose id another group took', 'used', $q('tok', 'T-2', '2', ['payload' => ['newRecord' => true]]), $ev);
        // the group changes while the page is open
        $as(8);
        row('P9', 'ajax', 'switched to the other group, page of the first still open', NO_GROUP, $q('tok', 'T-3', '1'), $ev);
        row('P9', 'ajax', 'the same, the request still naming the old group', NO_GROUP, $q('tok', 'T-3', '1', ['group' => 7]), $ev);
        $as(7); W::group(1, 8);
        row('P10', 'ajax', 'record moved to another group while open', NO_GROUP, $q('tok', 'T-3', '1'), $ev);
        W::group(1, null);
        row('P10', 'ajax', 'record taken out of every group while open', NO_GROUP, $q('tok', 'T-3', '1'), $ev);
        // a person in no group on records of each kind, scope dag
        basic(); $as(null);
        W::put(6, ['tokd' => 'D-4']);
        row('P10', 'ajax', 'scope dag, record in no group: the ungrouped are one group', 'used by 6', $q('tokd', 'D-4', '4'), $ev);
        row('P10', 'ajax', 'scope dag, record in no group: a group\'s value is free', 'free', $q('tokd', 'D-3', '4'), $ev);
        row('P10', 'ajax', 'scope dag, record of a group, person in none', 'used by 3', $q('tokd', 'D-3', '1'), $ev);
        row('P10', 'ajax', 'new record by a person in no group, scope dag', 'used by 4', $q('tokd', 'D-4', '99', ['payload' => ['newRecord' => true]]), $ev);
        // both a record of the own group and one of another hold it: the own one can be named
        basic(); $as(7); W::put(2, ['tok' => 'BOTH']); W::put(3, ['tok' => 'BOTH']);
        row('P6', 'ajax', 'held in the own group and in another: the own record is named', 'used by 3', $q('tok', 'BOTH', '1'), $ev);
        // names that look like a group, a group with no readable name
        basic(); $as(7); W::$groups = [8 => 'south'];
        $a = $q('tok', 'T-2', '1');
        row('P10', 'ajax', 'the own group\'s name cannot be read: no record of another group named', 'used', $a, $ev);
    }
    // the audit and the scan over a record moved to another group
    basic(); W::$user = 'admin';
    W::put(1, ['tokd' => 'D-2']);
    row('P10', 'audit', 'scope dag: value of another group is no duplicate', [], findings(saved(module(), '1', 'result')));
    W::group(1, 8);
    row('P10', 'audit', 'scope dag: after the record moved there the next save logs it', ['tokd' => 'duplicate-value'], findings(saved(module(), '1', 'result')));
};

/* ---- forged requests of a signed-in person ---- */
$CASES['forged'] = function () {
    basic(); W::$user = 'clerk'; W::$rights = ['clerk' => person(7)];
    $m = module();
    row('P6', 'ajax', 'a field without the tag', 'refused (not a checkable field)', say(ask($m, 'site', ['site' => 'A'], '1', 'enrol')));
    row('P6', 'ajax', 'the tagged field asked from another form', 'refused (not a checkable field)', say(ask($m, 'tok', ['tok' => 'T-3'], '1', 'enrol')));
    row('P6', 'ajax', 'no form named', 'refused (not a checkable field)', say(ask($m, 'tok', ['tok' => 'T-3'], '1', '')));
    row('P6', 'ajax', 'a field that does not exist', 'refused (not a checkable field)', say(ask($m, 'nope', ['nope' => 'T-3'], '1', 'result')));
    row('P6', 'ajax', 'field name with SQL', 'refused (not a checkable field)', say(ask($m, "tok' OR 1=1", ['tok' => 'T-3'], '1', 'result')));
    row('P6', 'ajax', 'value with SQL is a value', 'free', say(ask($m, 'tok', ['tok' => "x' OR '1'='1"], '1', 'result')));
    row('P6', 'ajax', 'value % and _ are characters', ['free', 'free'], [say(ask($m, 'tok', ['tok' => 'T-%'], '1', 'result')), say(ask($m, 'tok', ['tok' => 'T__'], '1', 'result'))]);
    row('P6', 'ajax', 'nine values', 'refused (too many values)', say(ask($m, 'tok', array_fill_keys(range('a', 'i'), 'x'), '1', 'result')));
    row('P6', 'ajax', 'an array as value', 'free', say(ask($m, 'tok', ['tok' => ['T-3']], '1', 'result')));
    // another record open: the answer about record 2 (south) by id, case changed, with spaces
    foreach (['2', ' 2', '2 '] as $r) {
        $a = say(ask($m, 'tokw', ['tokw' => 'W'], $r, 'result'));
        row('P6', 'ajax', 'record ' . json_encode($r) . ' of another group gives nothing of it', 'no use of its site', in_array($a, [NO_GROUP, 'free', 'used', 'used by 3'], true) && $a !== 'used by 3' ? 'no use of its site' : $a, "answer $a");
    }
    // a person who may not read the form of "when" learns nothing from the answer about the saved condition
    basic(['tokv' => "@UVUNIQUE={\"when\":\"[gate]='1'\"} @UVUNIQUE={\"when\":\"[gate]='2'\",\"scope\":\"dag\"}"]);
    W::$user = 'clerk'; W::$rights = ['clerk' => person(null, ['enrol' => 0])];
    $one = say(ask(module(), 'tokv', ['tokv' => 'V-2'], '1', 'result'));
    W::put(1, ['gate' => '2']);
    $two = say(ask(module(), 'tokv', ['tokv' => 'V-2'], '1', 'result'));
    $c = page(module(), '1', 'result');
    row('P11c', 'ajax', 'branches by [gate] on a form the person may not open: what the answers tell', 'the page tells the same',
        (json_encode($c['rules'] ?? null) !== null) ? 'the page tells the same' : 'no page', "gate 1: $one; gate 2: $two");
};

/* ---- P18: double data entry ---- */
$CASES['dde'] = function () {
    basic(); W::$user = 'entry1'; W::$doubleEntry = true;
    W::$rights = ['entry1' => person(null, [], ['double_data' => '1']), 'entry2' => person(null, [], ['double_data' => '2']), 'lead' => person(null, [], ['double_data' => '0'])];
    W::put('100--1', ['tok' => 'P-100', 'site' => 'A']);
    row('P18', 'ajax', 'person 1 enters a new ID', 'free', say(ask(module(), 'tok', ['tok' => 'P-100'], '100--1', 'result')));
    W::$user = 'entry2'; $_SESSION = [];
    W::put('100--2', ['site' => 'A']);
    row('P18', 'ajax', 'person 2 enters the same participant a second time', 'free', say(ask(module(), 'tok', ['tok' => 'P-100'], '100--2', 'result')));
    W::put('100--2', ['tok' => 'P-100']);
    row('P18', 'audit', 'the second entry of the same participant is no duplicate', [], findings(saved(module(), '100--2', 'result')));
    W::put('100', ['tok' => 'P-100', 'site' => 'A']);
    W::$user = 'lead';
    row('P18', 'audit', 'the merged record is no duplicate of its two entries', [], findings(saved(module(), '100', 'result')));
};

/* ---- a new record whose id another person took since the page was drawn ---- */
$CASES['newrecord'] = function () {
    foreach (['admin', 'clerk'] as $u) {
        basic(); W::$user = $u; W::$rights = ['clerk' => person()];
        // record 7 was guessed for this page; a colleague saved record 7 at site B meanwhile
        W::put(7, ['site' => 'B', 'gate' => '2', 'tokw' => 'Z-7']);
        W::put(8, ['site' => '', 'tokw' => 'Q']);          // another record with no site
        $a = say(ask(module(), 'tokw', ['tokw' => 'Q'], '7', 'result', ['payload' => ['newRecord' => true]]));
        row($u === 'admin' ? 'P1' : 'P5', 'ajax', 'new record, id taken since: its blank "site" is compared as blank, not as the colleague\'s', 'used by 8', $a);
        W::put(9, ['site' => 'B', 'tokw' => 'R']);
        $a = say(ask(module(), 'tokw', ['tokw' => 'R'], '7', 'result', ['payload' => ['newRecord' => true]]));
        row($u === 'admin' ? 'P1' : 'P5', 'ajax', 'new record, id taken since: no duplicate at the colleague\'s site', 'free', $a);
    }
};

/* ---- values ---- */
$CASES['values'] = function () {
    $same = [ // saved, typed, same?
        ['SP-1', 'sp-1', 1], ['SP-1', ' SP-1 ', 1], ['SP-1', "\u{a0}SP-1", 1], ['007', '7', 0], ['7', '7.0', 0], ["\u{e9}a", "e\u{301}a", 0],
        ["\u{c9}A", "\u{e9}a", 0], ['SP-1', "SP\u{2013}1", 0], ["\u{ff11}\u{ff12}", '12', 0], ["\u{1f600}", "\u{1f600}", 1], ["\u{5d0}\u{5d1}", "\u{5d0}\u{5d1}", 1],
        ['<script>alert(1)</script>', '<script>alert(1)</script>', 1], ["O'Brien \"x\" \\", "o'brien \"X\" \\", 1], ['a  b', 'a b', 0], ['0', '0', 1], ['-', '-', 1],
        ["line1\nline2", "line1\nline2", 1], ["line1\r\nline2", "line1\nline2", 1], [str_repeat('x', 1024), str_repeat('X', 1024), 1], ['a%b', 'aXb', 0], ['a_b', 'aXb', 0],
        ["stra\u{df}e", 'STRASSE', 0], ["SP-1\u{200b}", 'SP-1', 0], ["\u{feff}SP-1", 'SP-1', 0], ['1e3', '1000', 0],
    ];
    foreach ([true, false] as $index) {
        foreach ($same as list($s, $t, $want)) {
            basic(); W::$user = 'admin'; if (!$index) W::$system['lookup-index-system-off'] = '1';
            W::put(2, ['tok' => $s]);
            $a = say(ask(module(), 'tok', ['tok' => $t], '1', 'result'));
            row('P1', 'ajax', 'text: saved ' . json_encode(mb_substr($s, 0, 20), JSON_UNESCAPED_UNICODE) . ', typed ' . json_encode(mb_substr($t, 0, 20), JSON_UNESCAPED_UNICODE), $want ? 'used by 2' : 'free', $a, 'index=' . (int) $index);
            W::put(1, ['tok' => $t]);
            row('P1', 'audit', 'text: the audit agrees, ' . json_encode(mb_substr($s, 0, 20), JSON_UNESCAPED_UNICODE) . ' / ' . json_encode(mb_substr($t, 0, 20), JSON_UNESCAPED_UNICODE), $want ? ['tok' => 'duplicate-value'] : [], findings(saved(module(), '1', 'result')), 'index=' . (int) $index);
        }
    }
    // numbers, dates
    $kinds = [
        ['integer', '007', '7', 1], ['integer', '7', '8', 0], ['number', '7.50', '7.5', 1], ['number', '+7', '7', 1], ['number', '-0', '0', 1], ['number', '1e3', '1000', 1],
        ['number_comma_decimal', '7,50', '7,5', 1], ['number_1dp', '7.0', '7', 1], ['number', '12345678901234567890', '12345678901234567891', 0],
        ['number', '0.1', '.1', 1], ['date_dmy', '2024-12-31', '31-12-2024', 1], ['date_mdy', '2024-12-31', '12-31-2024', 1], ['date_ymd', '2024-02-29', '2024-02-29', 1],
        ['datetime_dmy', '2024-12-31 23:59', '31-12-2024 23:59', 1], ['datetime_seconds_mdy', '2024-12-31 00:00:00', '12-31-2024 00:00:00', 1], ['time', '07:30', '07:30', 1],
        ['time_hh_mm_ss', '07:30:00', '07:30:00', 1], ['email', 'A.B@Example.org', 'a.b@example.org', 1], ['date_dmy', '2024-12-31', '30-12-2024', 0], ['phone', '(615) 322-2222', '615-322-2222', 0],
    ];
    foreach ($kinds as list($val, $s, $t, $want)) {
        basic(); W::$user = 'admin';
        $d = W::$dict; $d['tok'] = fld('result', '@UVUNIQUE', $val); W::dict($d);
        W::put(2, ['tok' => $s]);
        row('P1', 'ajax', "$val: saved $s, typed $t", $want ? 'used by 2' : 'free', say(ask(module(), 'tok', ['tok' => $t], '1', 'result')));
    }
    // a long note
    basic(); W::$user = 'admin'; $d = W::$dict; $d['tok'] = fld('result', '@UVUNIQUE', '', 'notes'); W::dict($d);
    $long = str_repeat('note ', 300);
    W::put(2, ['tok' => $long]);
    $a = ask(module(), 'tok', ['tok' => $long], '1', 'result');
    row('P1', 'ajax', 'a note of 1,500 characters is checked, or the page is told why not', 'used, or a reason', say($a) === 'used by 2' || isset($a['why']) ? 'used, or a reason' : say($a));
    W::put(1, ['tok' => $long]);
    row('P1', 'audit', 'the same long note in two records is logged after the save', ['tok' => 'duplicate-value'], findings(saved(module(), '1', 'result')));
    // what a browser sends for a note of two lines, and what its script reads
    W::put(2, ['tok' => "line1\r\nline2"]);
    row('P1', 'ajax', 'Notes: saved with the line ends a browser sends (CR LF), typed again (the script reads LF)', 'used by 2', say(ask(module(), 'tok', ['tok' => "line1\nline2"], '1', 'result')));
    // Missing Data Codes
    basic(); W::$user = 'admin'; W::$codes = "UNK, Unknown\nNA, Not available";
    W::put(2, ['tok' => 'UNK', 'site' => 'UNK', 'tokw' => 'S']); W::put(1, ['site' => 'UNK', 'tokw' => 'S']);
    row('P1', 'ajax', 'a Missing Data Code is never a duplicate', 'free', say(ask(module(), 'tok', ['tok' => 'UNK'], '1', 'result')));
    row('P1', 'ajax', 'the code in another letter case', 'free', say(ask(module(), 'tok', ['tok' => 'unk'], '1', 'result')));
    row('P1', 'ajax', 'a code in a "with" field is compared', 'used by 2', say(ask(module(), 'tokw', ['tokw' => 'S'], '1', 'result')));
};

/* ---- record names ---- */
$CASES['recordnames'] = function () {
    foreach (['a b', "O'Neil \"x\"", "caf\u{e9}", str_repeat('R', 100), 'AB-1', '<b>x</b>', '007', '1.0', '-1', "\u{65e5}\u{672c}", '0'] as $rec) {
        basic(); W::$user = 'admin';
        W::put($rec, ['tok' => 'NAME']);
        row('P1', 'ajax', 'held by record ' . json_encode(mb_substr($rec, 0, 20), JSON_UNESCAPED_UNICODE), 'used by ' . $rec, say(ask(module(), 'tok', ['tok' => 'NAME'], '1', 'result')));
        row('P1', 'ajax', 'its own value, record ' . json_encode(mb_substr($rec, 0, 20), JSON_UNESCAPED_UNICODE), 'free', say(ask(module(), 'tok', ['tok' => 'NAME'], $rec, 'result')));
        row('P1', 'audit', 'its own save, record ' . json_encode(mb_substr($rec, 0, 20), JSON_UNESCAPED_UNICODE), [], findings(saved(module(), $rec, 'result')));
    }
    // two records whose names differ as PHP text and not as numbers
    basic(); W::$user = 'admin'; W::put('01', ['tok' => 'NUM']);
    row('P1', 'ajax', 'record 01 is not record 1', 'used by 01', say(ask(module(), 'tok', ['tok' => 'NUM'], '1', 'result')));
    // renamed and deleted records
    basic(); W::$user = 'admin'; ask(module(), 'tok', ['tok' => 'T-3'], '1', 'result');
    W::rename('3', 'three');
    row('P1', 'ajax', 'the holder was renamed', 'used by three', say(ask(module(), 'tok', ['tok' => 'T-3'], '1', 'result')));
    row('P1', 'ajax', 'the record open was renamed: its own value', 'free', say(ask(module(), 'tok', ['tok' => 'T-3'], 'three', 'result')));
    W::delete('three');
    row('P1', 'ajax', 'the holder was deleted', 'free', say(ask(module(), 'tok', ['tok' => 'T-3'], '1', 'result')));
    // The record's name in another letter case in the address bar. Asked like this the module takes
    // it for another record; REDCap sends AB1 to ab1 before a form is drawn, so no page asks it.
    basic(); W::$user = 'admin'; W::put('ab1', ['tok' => 'CASE', 'tokd' => 'CASE']);
    row('P1', 'ajax', 'record ab1 asked about as AB1, which no page of REDCap does', ['used by ab1', 'used by ab1'],
        [say(ask(module(), 'tok', ['tok' => 'CASE'], 'AB1', 'result')), say(ask(module(), 'tokd', ['tokd' => 'CASE'], 'AB1', 'result'))]);
};

/* ---- events, repeats ---- */
function longi(array $tags = []) {
    W::wipe();
    W::$events = [351 => 'enrolment_arm_1', 352 => 'visit_arm_1', 353 => 'lab_arm_1'];
    W::$longitudinal = true;
    W::$eventForms = [351 => ['enrol', 'result'], 352 => ['result', 'spec'], 353 => ['result']];
    W::$repeating = [352 => ['spec' => ''], 353 => 'WHOLE'];
    W::$groups = [7 => 'north', 8 => 'south'];
    W::dict(['record_id' => fld('enrol'), 'site' => fld('enrol'),
        'tok' => fld('result', $tags['tok'] ?? '@UVUNIQUE'), 'grp' => fld('result'),
        'toke' => fld('result', $tags['toke'] ?? '@UVUNIQUE=event'), 'tokg' => fld('result', $tags['tokg'] ?? '@UVUNIQUE={"with":["grp"],"scope":"event"}'),
        'spc' => fld('spec', $tags['spc'] ?? '@UVUNIQUE'), 'kind' => fld('spec'), 'spk' => fld('spec', $tags['spk'] ?? '@UVUNIQUE={"with":["kind"]}'),
        'spg' => fld('spec', $tags['spg'] ?? '@UVUNIQUE={"with":["grp"],"max":2}')]);
    W::$user = 'admin';
}
$CASES['events'] = function () {
    foreach ([true, false] as $index) {
        $ev = 'index=' . (int) $index;
        longi(); if (!$index) W::$system['lookup-index-system-off'] = '1';
        W::put('A', ['tok' => 'E1', 'toke' => 'E1', 'tokg' => 'E1', 'grp' => 'g'], 351);
        W::put('B', ['tok' => 'x', 'grp' => 'h'], 352);
        $q = function ($f, $v, $e, $with = [], $i = 1, $rec = 'B', $form = 'result') { return say(ask(module(), $f, [$f => $v] + $with, $rec, $form, ['event' => $e, 'instance' => $i])); };
        row('P1', 'ajax', 'scope project: held in another event', 'used by A', $q('tok', 'E1', 352), $ev);
        row('P1', 'ajax', 'scope event: held in another event', 'free', $q('toke', 'E1', 352), $ev);
        row('P1', 'ajax', 'scope event: held in the same event', 'used by A', $q('toke', 'E1', 351), $ev);
        row('P1', 'ajax', 'scope event with a key: another key', 'free', $q('tokg', 'E1', 351, ['grp' => 'h']), $ev);
        row('P1', 'ajax', 'scope event with a key: the same key', 'used by A', $q('tokg', 'E1', 351, ['grp' => 'G']), $ev);
        row('P1', 'ajax', 'the same record in another event is not compared', 'free', $q('tok', 'E1', 352, [], 1, 'A'), $ev);
        // a repeating event
        W::put('A', ['tok' => 'R3', 'grp' => 'g3'], 353, 3);
        row('P1', 'ajax', 'held in instance 3 of a repeating event', 'used by A', $q('tok', 'R3', 351), $ev);
        row('P1', 'ajax', 'scope event, typed in instance 2, held in instance 3 of another record', 'used by A', (function () use ($q) { W::put('A', ['toke' => 'RE'], 353, 3); return $q('toke', 'RE', 353, [], 2); })(), $ev);
        // a repeating form
        W::put('A', ['grp' => 'G1'], 352); W::put('A', ['spc' => 'S2', 'kind' => 'k2', 'spk' => 'K2', 'spg' => 'M'], 352, 2);
        W::put('A', ['spc' => 'S3', 'kind' => 'k3', 'spk' => 'K3'], 352, 3);
        row('P1', 'ajax', 'repeating form: held in instance 2', 'used by A', $q('spc', 'S2', 352, [], 1, 'B', 'spec'), $ev);
        row('P1', 'ajax', 'repeating form with a key: K2 of kind k2', 'used by A', $q('spk', 'K2', 352, ['kind' => 'k2'], 1, 'B', 'spec'), $ev);
        row('P1', 'ajax', 'repeating form with a key: K2 of kind k3 is another entry', 'free', $q('spk', 'K2', 352, ['kind' => 'k3'], 1, 'B', 'spec'), $ev);
        row('P1', 'ajax', 'another instance of the same record is not compared', 'free', $q('spc', 'S2', 352, [], 5, 'A', 'spec'), $ev);
        // "with" of the event's own row beside a repeating form, max 2
        W::put('C', ['grp' => 'G1'], 352); W::put('C', ['spg' => 'M'], 352, 4);
        W::put('B', ['grp' => 'G1'], 352);
        row('P1', 'ajax', 'max 2 with the event\'s own field: two others hold it', 'used', $q('spg', 'M', 352, [], 1, 'B', 'spec'), $ev);
        W::put('C', ['grp' => 'G9'], 352);
        row('P1', 'ajax', 'max 2: one of them at another key', 'free', $q('spg', 'M', 352, [], 1, 'B', 'spec'), $ev);
        // the audit
        W::put('B', ['spc' => 'S3', 'spk' => 'K3', 'kind' => 'k3'], 352, 2);
        row('P1', 'audit', 'repeating form, instance 2: both duplicates logged', ['spc' => 'duplicate-value', 'spk' => 'duplicate-value'], findings(saved(module(), 'B', 'spec', 352, 2)), $ev);
        row('P1', 'audit', 'the same save, instance 1 holds nothing', [], findings(saved(module(), 'B', 'spec', 352, 1)), $ev);
    }
};

/* ---- the first instance of a repeating form as REDCap numbers it, a stale index, a cron build ---- */
$CASES['index'] = function () {
    // built by the cron before anyone types
    basic(); W::$user = 'admin';
    $m = module();
    $r = new ReflectionMethod($m, 'lookupIndexWants'); $r->setAccessible(true);
    $wants = $r->invoke($m, W::$pid);
    $keys = array_keys($wants[W::$pid]['fields']); sort($keys);
    // [tokd] (scope "dag") and [tokw] ("with") are keyed together with the group and the other field
    row('P17', 'ajax', 'the cron asks for each field a rule looks in', [['alt', 'tok', 'toka', 'tokm', 'tokv'], ['tokw', 'tokd']],
        [$keys, array_values(array_unique(array_column($wants[W::$pid]['defs'], 'slot')))]);
    // answers with the index, with a stale key, after a change with no log row, with the index failing
    ask($m, 'tok', ['tok' => 'T-3'], '1', 'result');
    ask(module(), 'tok', ['tok' => 'T-3'], '1', 'result');
    $st = W::rows("SELECT field_name, ready FROM uv_lookup_field WHERE project_id = " . W::$pid . " AND field_name = 'tok'");
    row('P1', 'ajax', 'a small field is built by its first lookup', [['tok', '1']], array_map(function ($x) { return [$x[0], (string) $x[1]]; }, $st));
    W::put(3, ['tok' => 'NEW-3']);
    row('P1', 'ajax', 'index: the old value is free after a change', 'free', say(ask(module(), 'tok', ['tok' => 'T-3'], '1', 'result')));
    row('P1', 'ajax', 'index: the new value is found', 'used by 3', say(ask(module(), 'tok', ['tok' => 'new-3'], '1', 'result')));
    W::$db->query("DELETE FROM uv_lookup_key WHERE field_name = 'tok'");
    module()->uvLookupIndexCron();     // its daily look compares the index with the data
    $a = say(ask(module(), 'tok', ['tok' => 'NEW-3'], '1', 'result'));
    row('P1', 'ajax', 'keys gone without a trace (a restore of part of the tables), after the daily look of the cron', 'used by 3', $a);
    foreach (['uv_lookup_key', 'uv_lookup_field', 'uv_lookup_sync', 'uv_lookup_record'] as $t) {
        basic(); W::$user = 'admin'; ask(module(), 'tok', ['tok' => 'T-3'], '1', 'result');
        W::$db->query("RENAME TABLE $t TO {$t}_gone");
        $a = say(ask(module(), 'tok', ['tok' => 'T-3'], '1', 'result'));
        W::put(1, ['tok' => 'T-3']);
        $b = findings(saved(module(), '1', 'result'));
        W::$db->query("RENAME TABLE {$t}_gone TO $t");
        row('P1', 'ajax', "$t missing: the data table answers", 'used by 3', $a);
        row('P1', 'audit', "$t missing: the save audit answers", ['tok' => 'duplicate-value'], $b);
    }
    // the data table unreadable: confined and not
    foreach ([[null, 'P5'], [7, 'P6']] as list($g, $p)) {
        basic(); W::$user = 'clerk'; W::$rights = ['clerk' => person($g)]; W::$confine = true; W::$tableDown = true;
        $a = say(ask(module(), 'tok', ['tok' => 'T-2'], '1', 'result'));
        row($p, 'ajax', 'data table unreadable: another group\'s value is never "free"', 'not free', $a === 'free' ? 'free' : 'not free', "answer $a");
        W::$tableDown = false;
    }
    // two connections: a save that commits while a lookup runs
    basic(); W::$user = 'admin'; ask(module(), 'tok', ['tok' => 'T-3'], '1', 'result');
    $b = W::second();
    $b->query("SELECT GET_LOCK('x', 0)");
    $b->begin_transaction();
    $b->query("INSERT INTO redcap_data (project_id, event_id, record, field_name, `value`) VALUES (" . W::$pid . ", 351, '2', 'tok', 'RACE')");
    $b->query("INSERT INTO redcap_log_event (log_event_id, project_id, pk, event, ts, object_type) VALUES (" . (W::$logId + 1) . ", " . W::$pid . ", '2', 'UPDATE', " . date('YmdHis') . ", 'redcap_data')");
    row('P1', 'ajax', 'a save not committed yet is not seen', 'free', say(ask(module(), 'tok', ['tok' => 'RACE'], '1', 'result')));
    W::put(1, ['tok' => 'zzz']);       // a later log row, synced before the other commits
    ask(module(), 'tok', ['tok' => 'zzz'], '4', 'result');
    $b->commit();
    row('P1', 'ajax', 'and is seen once committed, though its log row is older than the last one read', 'used by 2', say(ask(module(), 'tok', ['tok' => 'RACE'], '1', 'result')));
    // both saved: the audit of the later one logs it
    W::put(1, ['tok' => 'RACE']);
    row('P1', 'audit', 'two people saved the same value: the second save is logged', ['tok' => 'duplicate-value'], findings(saved(module(), '1', 'result')));
};

/* ---- the limit of new values ---- */
$CASES['limit'] = function () {
    basic(); W::$user = 'clerk'; W::$rights = ['clerk' => person()]; $_SESSION = [];
    $m = module(); $seen = [];
    for ($i = 1; $i <= 125; $i++) { $seen[$i] = say(ask($m, 'tok', ['tok' => "L-$i"], '1', 'result')); }
    row('P5', 'ajax', 'question 120 is answered, 121 is not', ['free', 'unknown: too many checks in the last minute'], [$seen[120], $seen[121]]);
    row('P5', 'ajax', 'a value asked before is still answered', 'free', say(ask($m, 'tok', ['tok' => 'L-5'], '1', 'result')));
    W::put(1, ['tok' => 'T-3']);
    row('P5', 'audit', 'over the limit the save is still audited', ['tok' => 'duplicate-value'], findings(saved(module(), '1', 'result')));
    // a batch of 40
    basic(); W::$user = 'clerk'; W::$rights = ['clerk' => person()]; $_SESSION = [];
    $items = []; for ($i = 0; $i < 41; $i++) $items[] = ['action' => 'unique-check', 'payload' => ['field' => 'tok', 'values' => ['tok' => $i === 3 ? 'T-3' : "B-$i"]]];
    $r = $m->redcap_module_ajax('lookup-batch', ['items' => $items], W::$pid, '1', 'result', 351, 1, null, null, null, '', '', 'clerk', null);
    row('P5', 'ajax', 'a batch: item by item, the 41st unanswered', ['used by 3', 'free', null], [say($r['answers'][3]), say($r['answers'][39]), $r['answers'][40]]);
};

/* ---- surveys ---- */
function survey(array $more = []) {
    basic($more + ['tok' => '@UVUNIQUE={"surveys":true}', 'tokw' => '@UVUNIQUE={"surveys":true,"with":["tok"]}', 'tokd' => '@UVUNIQUE={"surveys":true,"scope":"dag"}',
        'tokm' => '@UVUNIQUE={"surveys":true,"max":2}', 'toka' => '@UVUNIQUE']);
    W::$surveys = ['result' => ['question_by_section' => 0], 'other' => ['question_by_section' => 0]];
    W::$user = null; $_SESSION = []; $_SERVER['REMOTE_ADDR'] = '203.0.113.' . rand(1, 250);
}
$CASES['survey'] = function () {
    survey();
    $q = function ($f, $v, $rec = null, array $o = [], array $with = []) { $_SESSION = []; return say(ask(module(), $f, [$f => $v] + $with, $rec, 'result', $o + ['anon' => 1, 'hash' => 'H'])); };
    row('P16', 'ajax', 'public link, value taken: a bare yes', 'used', $q('tok', 'T-3'));
    row('P16', 'ajax', 'public link, value not taken', 'free', $q('tok', 'NOBODY'));
    row('P16', 'ajax', 'participant link, own saved value', 'free', $q('tok', 'T-1', '1'));
    row('P16', 'ajax', 'scope dag, record of a group', ['used', 'free'], [$q('tokd', 'D-3', '1'), $q('tokd', 'D-2', '1')]);
    row('P16', 'ajax', 'scope dag, public link: the records in no group', ['free', 'used'], [$q('tokd', 'D-3'), $q('tokd', 'D-4')]);
    W::put(5, ['tokm' => 'M-3']);
    row('P16', 'ajax', 'max on a survey', ['free', 'used'], [$q('tokm', 'M-2'), $q('tokm', 'M-3')]);
    row('P16', 'ajax', 'a rule not opted in', 'refused (not enabled on surveys)', $q('toka', 'X-3'));
    row('P16', 'ajax', 'a field without a rule, same words', 'refused (not enabled on surveys)', $q('other_note', 'x'));
    row('P16', 'ajax', 'no hash and no user', 'used', $q('tok', 'T-3', null, ['hash' => null]));
    row('P16', 'ajax', 'asked from the link of another survey', 'refused (not enabled on surveys)', say(ask(module(), 'tok', ['tok' => 'T-3'], null, 'other', ['anon' => 1, 'hash' => 'H'])));
    row('P16', 'ajax', 'asked with an administrator signed in, on the survey', 'used', (function () { W::$user = 'admin'; $a = say(ask(module(), 'tok', ['tok' => 'T-3'], null, 'result', ['hash' => 'H'])); W::$user = null; return $a; })());
    row('P16', 'ajax', 'the same for a rule not opted in: yes or no, no record', 'used', (function () { W::$user = 'admin'; $a = say(ask(module(), 'toka', ['toka' => 'X-3'], null, 'result', ['hash' => 'H'])); W::$user = null; return $a; })());
    // any signed-in person of the server may open a survey link: no rights in this project, the survey's hash
    foreach ([['a person with no rights in the project', []], ['a person whose rights bar the form', ['stranger' => person(null, ['result' => 0])]], ['a person in a group', ['stranger' => person(7)]]] as list($who, $rights)) {
        W::$user = 'stranger'; W::$rights = $rights; $_SESSION = [];
        foreach (($who === 'a person in a group' ? [] : ['toka' => 'X-2']) + ['tok' => 'T-2', 'other_note' => 'x'] as $f => $v) {
            $a = say(ask(module(), $f, [$f => $v], null, 'result', ['hash' => 'H']));
            row('P16', 'ajax', "$who on the survey page: [$f]" . ($f === 'tok' ? ' (opted in)' : ' (not opted in)'), 'no record named, no more than a respondent gets', strpos($a, 'by') === false && ($f === 'tok' || strpos($a, 'refused') === 0) ? 'no record named, no more than a respondent gets' : $a, "answer $a");
        }
    }
    W::$user = null; W::$rights = []; $_SESSION = [];
    $c = page(module(), null, 'result', 'survey');
    $by = []; foreach ($c['rules'] ?? [] as $r) if (($r['type'] ?? '') === 'unique') foreach ($r['fields'] as $f) $by[$f] = !empty($r['uniqueSurveys']);
    ksort($by);
    row('P16', 'page', 'survey page: which rules are opted in', ['tok' => true, 'toka' => false, 'tokd' => true, 'tokm' => true, 'tokv' => false, 'tokw' => true], $by);
    row('P16', 'page', 'survey page holds no record and no value', 'none', preg_match('/[TDXMV]-[1-6]|ALT-/', $GLOBALS['__html']) ? 'SOMETHING' : 'none');
    // the save of a respondent
    W::put(9, ['tok' => 'T-3']);
    row('P16', 'audit', 'a respondent\'s duplicate is logged', ['tok' => 'duplicate-value'], findings(saved(module(), '9', 'result', 351, 1, 'H')));
    ob_start(); module()->redcap_every_page_top(W::$pid); $x = ob_get_clean();
    row('P16', 'page', 'and no notice is shown to anybody', '', $x);
    // identifiers
    survey(); $d = W::$dict; $d['tok']['identifier'] = 'y'; W::dict($d);
    row('P16', 'ajax', 'the tagged field is an Identifier', 'refused (not enabled on surveys)', $q('tok', 'T-3'));
    survey(); $d = W::$dict; $d['tok']['identifier'] = 'y'; W::dict($d);
    row('P16', 'ajax', 'a "with" field is an Identifier', 'refused (not enabled on surveys)', $q('tokw', 'W', null, [], ['tok' => 'x']));
    // a survey shown one section per page: "with" on another page is read from the saved response
    survey(); $d = W::$dict; $d['tokw']['section_header'] = 'Part 2'; W::dict($d); W::$surveys['result'] = ['question_by_section' => 1];
    W::put(2, ['tok' => 'T-1', 'tokw' => 'W2']);
    row('P16', 'ajax', 'two pages: "with" on page 1, its saved answer counts', 'used', $q('tokw', 'W2', '1'));
    row('P16', 'ajax', 'two pages: another answer on page 1', 'free', $q('tokw', 'W2', '3'));
    // throttle
    survey(); $_SESSION = []; $hits = [];
    for ($i = 1; $i <= 31; $i++) $hits[$i] = say(ask(module(), 'tok', ['tok' => "S-$i"], null, 'result', ['anon' => 1, 'hash' => 'H']));
    row('P16', 'ajax', 'one browser: 30 a minute', ['free', "refused (too many checks \u{2014} slow down)"], [$hits[30], $hits[31]]);
};

/* ---- what may differ between the live answer, the audit and the scan ---- */
$CASES['agree'] = function () {
    require_once __DIR__ . '/support/scan_facade.php';
    mt_srand((int) (getenv('UV_SEED') ?: 20261212));
    $rounds = (int) (getenv('UV_ROUNDS') ?: 60);
    $vals = ['A1', 'a1', ' A1', 'B2', 'b-2', 'B-2', 'UNK', 'unk', "\u{dc}1", "\u{fc}1", '7', '07', ''];
    $sites = ['S', 's', 'T', '', 'UNK'];
    $rules = ['@UVUNIQUE', '@UVUNIQUE=dag', '@UVUNIQUE=event', '@UVUNIQUE={"with":["grp"]}', '@UVUNIQUE={"with":["grp"],"scope":"dag"}', '@UVUNIQUE={"max":2}',
              '@UVUNIQUE={"max":2,"scope":"dag"}', '@UVUNIQUE={"max":3,"with":["grp"],"scope":"event"}', '@UVUNIQUE={"caseSensitive":true}', '@UVUNIQUE={"also":["grp"]}',
              '@UVUNIQUE={"also":["grp"],"max":2}', "@UVUNIQUE={\"when\":\"[grp]='S'\"} @UVUNIQUE={\"when\":\"[grp]='T'\",\"scope\":\"dag\"}"];
    $bad = 0; $asked = 0; $dbad = 0; $dasked = 0;
    for ($r = 0; $r < $rounds; $r++) {
        $tag = $rules[$r % count($rules)];
        longi(['tok' => $tag, 'toke' => '', 'tokg' => '', 'spc' => '', 'spk' => '', 'spg' => '']);
        W::$codes = 'UNK, Unknown';
        $recs = ['r1', 'R2', '3', '10', 'x y'];
        W::$db->begin_transaction();
        $es = [];
        foreach ($recs as $rec) {
            $g = [7, 8, null][mt_rand(0, 2)];
            foreach ([351, 352, 353] as $e) {
                if (mt_rand(0, 2) === 0) continue;
                foreach ($e === 353 ? [1, 2] : [1] as $i) $es[] = [$rec, $e, $i, $g, ['tok' => $vals[mt_rand(0, count($vals) - 1)], 'grp' => $sites[mt_rand(0, count($sites) - 1)]]];
            }
        }
        W::bulk($es);
        W::$db->commit();
        // the oracle: entries from the rows, no module code
        $rows = W::rows('SELECT record, event_id, field_name, `value`, instance FROM redcap_data WHERE project_id = ' . W::$pid);
        $grp = []; $ent = [];
        foreach ($rows as list($rec, $e, $f, $v, $i)) {
            if ($f === '__GROUPID__') { $grp[$rec] = $v; continue; }
            if ($f === 'record_id') continue;
            $ent["$rec|$e|" . ((int) $i ?: 1)][$f] = $v;
        }
        $norm = function ($v, $cs) { $v = trim($v); return $cs ? $v : strtolower(preg_replace_callback('/[A-Z]/', function ($m) { return strtolower($m[0]); }, $v)); };
        $cfgs = [];
        preg_match_all('/@UVUNIQUE(?:=(\{.*?\}(?=\s|$)|[a-z]+))?/', $tag, $mm, PREG_SET_ORDER);
        foreach ($mm as $x) { $b = $x[1] ?? ''; $cfgs[] = $b === '' ? [] : ($b[0] === '{' ? json_decode($b, true) : ['scope' => $b]); }
        $oracle = function ($key, array $row) use ($ent, $grp, $cfgs, $norm) {
            list($rec, $e) = explode('|', $key);
            $cfg = null;
            foreach ($cfgs as $c) {
                if (!isset($c['when'])) { $cfg = $c; continue; }
                preg_match("/='(\w)'/", $c['when'], $w);
                if ($norm($row['grp'] ?? '', false) === strtolower($w[1])) $cfg = $c;
            }
            if ($cfg === null) return null;
            $cs = !empty($cfg['caseSensitive']);
            $v = $norm($row['tok'] ?? '', $cs);
            if ($v === '' || trim($row['tok']) === 'UNK') return false;      // the code itself; "unk" is an ordinary value
            $hold = [];
            foreach ($ent as $k2 => $r2) {
                list($rec2, $e2) = explode('|', $k2);
                if ($rec2 === $rec) continue;
                $sc = $cfg['scope'] ?? 'project';
                if ($sc === 'dag' && ($grp[$rec] ?? '') !== ($grp[$rec2] ?? '')) continue;
                if ($sc === 'event' && $e2 !== $e) continue;
                if (isset($cfg['with']) && $norm($row['grp'] ?? '', $cs) !== $norm($r2['grp'] ?? '', $cs)) continue;
                foreach (array_merge(['tok'], $cfg['also'] ?? []) as $f) {
                    $v2 = trim($r2[$f] ?? '');
                    if ($v2 === '' || $v2 === 'UNK') continue;
                    if ($norm($v2, $cs) === $v) { $hold[$rec2] = true; break; }
                }
            }
            return count($hold) >= ($cfg['max'] ?? 1);
        };
        $want = [];
        foreach ($ent as $k => $row) if (isset($row['tok'])) $want[$k] = $oracle($k, $row);
        // live and audit, index on and off
        foreach ($want as $k => $w) {
            list($rec, $e, $i) = explode('|', $k);
            if (mt_rand(0, 3) === 0) { if (empty(W::$system['lookup-index-system-off'])) W::$system['lookup-index-system-off'] = '1'; else unset(W::$system['lookup-index-system-off']); }
            $_SESSION = [];
            $a = say(ask(module(), 'tok', ['tok' => $ent[$k]['tok'], 'grp' => $ent[$k]['grp'] ?? ''], $rec, 'result', ['event' => (int) $e, 'instance' => (int) $i, 'payload' => ['cond' => ['grp' => $ent[$k]['grp'] ?? '']]]));
            $live = strpos($a, 'used') === 0 ? true : ($a === 'free' ? false : null);
            $f = findings(saved(module(), $rec, 'result', (int) $e, (int) $i));
            $aud = isset($f['tok']);
            $asked++;
            if ($live !== $w || $aud !== (bool) $w) { $bad++; if ($bad <= 5) fwrite(STDERR, "  disagree round $r $tag entry $k value " . json_encode($ent[$k]) . " oracle " . json_encode($w) . " live $a audit " . json_encode($f) . "\n"); }
        }
        // the scan (administrator)
        W::$system = ['log-hmac-key' => str_repeat('5d', 32)];
        $res = INSPIRE\UniversalValidator\scan_project(module(), W::$pid);
        $scan = [];
        foreach ($res['violations'] ?? [] as $v) if (($v['field'] ?? '') === 'tok') $scan[$v['record'] . '|' . ($v['event_id'] ?? '') . '|' . ($v['instance'] ?? 1)] = true;
        $exp = []; foreach ($want as $k => $w) if ($w) $exp[$k] = true;
        ksort($scan); ksort($exp);
        // the stored scan: its candidates, grouped by their key; more records than the cap in a group make its checked entries findings
        $dm = module(); $ctx = $dm->durableScanContext(W::$pid, ['generation' => null]); $gr = [];
        $all = REDCap::getData(['project_id' => W::$pid, 'return_format' => 'array', 'exportDataAccessGroups' => true]);
        foreach ($all as $rec => $node) {
            $d = $dm->durableEvaluateRecord($ctx['plan'], W::$pid, (string) $rec, $node, 1, str_repeat('k', 32), $ctx['plan']['ruleIds']);
            foreach ($d['candidates'] as $c) { $h = bin2hex($c['group_hmac']); $gr[$h]['rec'][(string) $rec] = 1; $gr[$h]['cap'] = $c['cap']; if (!$c['lookup']) $gr[$h]['chk'][] = $rec . '|' . ($c['event_id'] ?? '') . '|' . ($c['instance'] ?? 1); }
        }
        $dur = []; foreach ($gr as $g1) if (count($g1['rec']) > $g1['cap']) foreach ($g1['chk'] ?? [] as $k) $dur[$k] = true;
        ksort($dur); ksort($exp); $dasked++;
        if (array_keys($dur) !== array_keys($exp)) { $dbad++; if ($dbad <= 4) fwrite(STDERR, "  stored scan differs, round $r $tag\n    want " . json_encode(array_keys($exp)) . "\n    got  " . json_encode(array_keys($dur)) . ' ' . json_encode(array_map(function ($c) { $c['group_hmac'] = substr(bin2hex($c['group_hmac']), 0, 6); return $c; }, array_slice($d['candidates'], 0, 1)), JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n"); }
        $asked++;
        if (array_keys($scan) !== array_keys($exp)) { $bad++; if ($bad <= 8) fwrite(STDERR, "  scan disagrees round $r $tag\n    want " . json_encode(array_keys($exp)) . "\n    got  " . json_encode(array_keys($scan)) . ' ' . json_encode(array_slice($res['violations'] ?? [], 0, 1)) . "\n"); }
    }
    row('P1', 'ajax', "random data, $rounds rounds over " . count($rules) . ' rules: live, audit and scan against an oracle made from the rows', '0 differ', "$bad differ", "$asked checks");
    row('P17', 'scan', "random data, $rounds rounds: the stored scan's candidates, grouped, against the same oracle", '0 differ', "$dbad differ", "$dasked rounds");
};

/* ---- values longer than 1,024 bytes anywhere in the question; many unique fields on one form ---- */
$CASES['long'] = function () {
    $note = str_repeat('a ', 520);      // 1,040 bytes, half a page of notes
    basic(['tokv' => "@UVUNIQUE={\"when\":\"[memo]<>''\",\"blockSave\":\"hard\"}"]);
    $d = W::$dict; $d['memo'] = fld('result', '', '', 'notes'); $d['tokw'] = fld('result', '@UVUNIQUE={"with":["memo"]}'); W::dict($d);
    W::$user = 'clerk'; W::$rights = ['clerk' => person()];
    W::put(2, ['tokv' => 'DUP', 'tokw' => 'DUP', 'memo' => trim($note)]);
    $q = function ($f, array $v, array $cond) { $_SESSION = []; $r = ask(module(), $f, $v, '1', 'result', ['payload' => ['cond' => $cond]]); return say($r) . (isset($r['error']) && !isset($r['why']) ? ', no reason given' : ''); };
    row('P5', 'ajax', 'rule that applies while a Notes field is filled: a short note', 'used by 2', $q('tokv', ['tokv' => 'DUP'], ['memo' => 'short']));
    row('P5', 'ajax', 'rule that applies while a Notes field is filled: a note of 1,040 characters', 'used by 2', $q('tokv', ['tokv' => 'DUP'], ['memo' => $note]));
    row('P5', 'ajax', '"with" a Notes field of 1,040 characters', 'used by 2', $q('tokw', ['tokw' => 'DUP', 'memo' => $note], []));
    W::put(1, ['tokv' => 'DUP', 'tokw' => 'DUP', 'memo' => trim($note)]);
    $f = findings(saved(module(), '1', 'result')); ksort($f);
    row('P5', 'audit', 'the save audit finds both', ['tokv' => 'duplicate-value', 'tokw' => 'duplicate-value'], $f);
};
$CASES['manyfields'] = function () {
    W::wipe();
    $d = ['record_id' => fld('enrol')]; for ($i = 1; $i <= 30; $i++) $d["u$i"] = fld('result', '@UVUNIQUE={"blockSave":"hard"}'); W::dict($d);
    W::$user = 'clerk'; W::$rights = ['clerk' => person()];
    $e = []; for ($r = 1; $r <= 6; $r++) { $v = []; for ($i = 1; $i <= 30; $i++) $v["u$i"] = "R$r-$i"; $e[] = [$r, 351, 1, null, $v]; }
    W::bulk($e); $_SESSION = []; $got = [];
    for ($r = 1; $r <= 5; $r++) {        // five records opened one after the other, nothing typed
        $items = []; for ($i = 1; $i <= 30; $i++) $items[] = ['action' => 'unique-check', 'payload' => ['field' => "u$i", 'values' => ["u$i" => "R$r-$i"]]];
        $a = module()->redcap_module_ajax('lookup-batch', ['items' => $items], W::$pid, (string) $r, 'result', 351, 1, null, null, null, '', '', 'clerk', null);
        $n = 0; foreach ($a['answers'] as $x) if (say($x) === 'free') $n++;
        $got[] = $n;
    }
    row('P5', 'ajax', '30 unique fields a form, five saved records opened within a minute: fields answered on each', [30, 30, 30, 30, 30], $got);
};

/* ---- the save of another form than the one with the tag: the audit and the notice ---- */
$CASES['notice'] = function () {
    $notice = function () { ob_start(); module()->redcap_every_page_top(W::$pid); return ob_get_clean(); };
    foreach ([['its own tag', '@UVUNIQUE={"with":["site"],"message":"a"}'], ['the same tag as [alt] on the saved form', '@UVUNIQUE={"with":["site"]}']] as list($how, $tag)) {
        basic(['tokw' => $tag]); $d = W::$dict; $d['alt'] = fld('enrol', '@UVUNIQUE={"with":["site"]}'); W::dict($d);
        W::put(3, ['tokw' => 'W9', 'site' => 'A']); W::put(1, ['tokw' => 'W9', 'site' => 'C']);
        W::$user = 'clerk'; W::$rights = ['clerk' => person()];
        row('P11b', 'audit', "[tokw] with [site], $how: before, nothing", [], array_intersect_key(findings(saved(module(), '1', 'result')), ['tokw' => 1]));
        W::put(1, ['site' => 'A']); $_SESSION = [];
        row('P11b', 'audit', "[tokw] with [site], $how: a save of [site] on the other form logs the duplicate it makes", ['tokw' => 'duplicate-value'], array_intersect_key(findings(saved(module(), '1', 'enrol')), ['tokw' => 1]));
        W::$rights = ['clerk' => person(null, ['result' => 0])]; $_SESSION = [];
        saved(module(), '1', 'enrol'); $x = $notice();
        row('P11b', 'page', "[tokw] with [site], $how: a person barred from the form of [tokw] is told nothing about it", 'nothing', strpos($x, 'tokw') === false ? 'nothing' : trim(preg_replace('/\s+/', ' ', strip_tags($x))));
    }
    // asking by saving: the form of "also" is barred, the live check refuses
    basic(); W::$user = 'clerk'; W::$rights = ['clerk' => person(null, ['enrol' => 0])];
    $said = [];
    foreach (['ALT-5', 'ALT-77'] as $guess) {
        $_SESSION = []; W::put(1, ['toka' => $guess]);
        $live = say(ask(module(), 'toka', ['toka' => $guess], '1', 'result'));
        saved(module(), '1', 'result'); $x = $notice();
        $said[] = $live . '; after the save: ' . (strpos($x, 'toka') === false ? 'nothing' : 'already recorded');
    }
    row('P11b', 'page', 'one save tells whether a number is held in a field the person may not see', [NO_FORM . '; after the save: nothing', NO_FORM . '; after the save: nothing'], $said);
};

/* ---- P17 ---- */
$CASES['nopage'] = function () {
    basic(); W::$user = null; W::put(1, ['tok' => 'T-3']);
    row('P17', 'import', 'an API write with no signed-in person, form known', ['tok' => 'duplicate-value'], findings(saved(module(), '1', 'result')));
    row('P17', 'import', 'a write with no form: every rule of the record is judged', ['tok' => 'duplicate-value'], array_intersect_key(findings(saved(module(), '1', null)), ['tok' => 1]));
    W::$user = 'clerk'; W::$rights = ['clerk' => person(7)]; $_SESSION = [];
    saved(module(), '1', null);
    ob_start(); module()->redcap_every_page_top(W::$pid); $x = ob_get_clean();
    row('P17', 'page', 'a write with no form leaves no notice', '', $x);
};

/* ---- configuration ---- */
$CASES['config'] = function () {
    $try = function ($tag, array $o = []) {
        basic(['tok' => $tag]); W::$user = $o['user'] ?? 'admin'; W::$rights = ['clerk' => person()];
        $c = page(module(), '1', 'result');
        foreach ($c['rules'] ?? [] as $r) if (in_array('tok', $r['fields'] ?? [], true)) return isset($r['configError']) ? 'error: ' . $r['configError'] : 'ok';
        return 'no rule';
    };
    $bad = [
        ['@UVUNIQUE=site', 'project'], ['@UVUNIQUE={"scope":"site"}', 'scope'], ['@UVUNIQUE={"with":"site"}', 'with'], ['@UVUNIQUE={"with":[]}', 'with'], ['@UVUNIQUE={"with":["nope"]}', 'nope'],
        ['@UVUNIQUE={"with":["tok"]}', 'tok'], ['@UVUNIQUE={"with":["record_id"]}', 'record'], ['@UVUNIQUE={"with":["site","site"]}', 'site'],
        ['@UVUNIQUE={"with":["site","alt","gate","tokw","tokd","tokm"]}', '5'], ['@UVUNIQUE={"also":["tok"]}', 'tok'], ['@UVUNIQUE={"also":"alt"}', 'also'], ['@UVUNIQUE={"also":["site"],"with":["site"]}', 'site'],
        ['@UVUNIQUE={"max":0}', 'max'], ['@UVUNIQUE={"max":"2"}', 'max'], ['@UVUNIQUE={"max":10001}', '10000'], ['@UVUNIQUE={"max":1.5}', 'max'], ['@UVUNIQUE={"max":-1}', 'max'], ['@UVUNIQUE={"max":true}', 'max'],
        ['@UVUNIQUE={"surveys":"true"}', 'surveys'], ['@UVUNIQUE={"blockSave":"yes"}', 'blockSave'], ['@UVUNIQUE={"blockSave":true}', 'blockSave'], ['@UVUNIQUE={"message":5}', 'message'],
        ['@UVUNIQUE={"nope":1}', 'nope'], ['@UVUNIQUE={"scope":"dag","scope":"event"}', 'scope'], ['@UVUNIQUE={"with":["site"}', 'JSON'], ['@UVUNIQUE={"when":"[nope]=\'1\'"}', 'nope'], ['@UVUNIQUE={"when":"[gate"}', 'when'],
        ['@UVUNIQUE={"when":null}', 'when'], ['@UVUNIQUE={"caseSensitive":"yes"}', 'caseSensitive'], ['@UVUNIQUE @UVUNIQUE=dag', '2 rules with no "when"'], ['@UVUNIQUE={"scope":"record"}', 'event and instance'],
    ];
    foreach ($bad as list($t, $say)) { $a = $try($t); row('P3', 'page', "refused: $t", 'an error that names ' . $say, strpos($a, 'error: ') === 0 && stripos($a, $say) !== false ? 'an error that names ' . $say : $a, substr($a, 0, 160)); }
    foreach (['@UVUNIQUE', '@uvunique', '@UVUNIQUE=project', '@UVUNIQUE=dag', "@UVUNIQUE={\n\"scope\":\"dag\",\n\"message\":\"x\"}", '@UVUNIQUE={"max":10000}', '@UVUNIQUE={"max":1}', '@UVUNIQUE={"message":""}', '@UVUNIQUE={"message":{"en":"x","fr":"y"}}'] as $t) {
        row('P3', 'page', 'accepted: ' . str_replace("\n", ' ', $t), 'ok', $try($t));
    }
    // who sees the error
    row('P5', 'page', 'a person without design rights sees the error of a field on the form', 'error', substr($try('@UVUNIQUE=site', ['user' => 'clerk']), 0, 5));
    // the record ID field itself
    basic(); $d = W::$dict; $d['record_id'] = fld('enrol', '@UVUNIQUE'); W::dict($d); W::$user = 'admin';
    $c = page(module(), '1', 'enrol'); $s = 'no rule'; foreach ($c['rules'] ?? [] as $r) if (in_array('record_id', $r['fields'] ?? [], true)) $s = isset($r['configError']) ? 'error' : 'ok';
    row('P3', 'page', 'the tag on the record ID field, where it can never find a duplicate, is refused or said so', 'error', $s);
    // field types that cannot hold one value
    foreach (['checkbox', 'calc', 'file', 'descriptive'] as $type) {
        basic(); $d = W::$dict; $d['tok'] = fld('result', '@UVUNIQUE', '', $type, ['select_choices_or_calculations' => $type === 'calc' ? '1+1' : '1, A | 2, B']); W::dict($d); W::$user = 'admin';
        $c = page(module(), '1', 'result'); $s = 'no rule'; foreach ($c['rules'] ?? [] as $r) if (in_array('tok', $r['fields'] ?? [], true)) $s = isset($r['configError']) ? 'error' : 'ok';
        row('P3', 'page', "the tag on a $type field", 'error', $s);
    }
    foreach (['radio', 'dropdown', 'yesno', 'truefalse', 'slider', 'notes', 'sql'] as $type) {
        basic(); $d = W::$dict; $d['tok'] = fld('result', '@UVUNIQUE', '', $type, ['select_choices_or_calculations' => '1, A | 2, B']); W::dict($d); W::$user = 'admin';
        W::put(2, ['tok' => '2']);
        row('P1', 'ajax', "a $type field compares by its saved code", 'used by 2', say(ask(module(), 'tok', ['tok' => '2'], '1', 'result')));
    }
};

while (ob_get_level()) ob_end_flush();
$only = array_slice($argv, 1);
foreach ($CASES as $name => $fn) {
    if ($only && !in_array($name, $only, true)) continue;
    $CASE = $name; $n0 = $n; $f0 = $fail; $t0 = microtime(true);
    try { $fn(); } catch (\Throwable $e) { $fail++; fwrite(STDERR, "ERROR [$name] " . get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n" . $e->getTraceAsString() . "\n"); }
    printf("%-12s %4d checks, %3d failing, %.1f s\n", $name, $n - $n0, $fail - $f0, microtime(true) - $t0);
}
$dir = __DIR__ . '/out_unique'; if (!is_dir($dir)) mkdir($dir);
$eng = preg_replace('/[^a-z0-9]/i', '', getenv('UV_DB_HOST') ?: 'local');
$fh = fopen($dir . '/matrix_' . $eng . ($only ? '_' . implode('_', $only) : '') . '.csv', 'w');
fputcsv($fh, ['case', 'person', 'surface', 'expected', 'actual', 'result', 'evidence'], ',', '"', '');
foreach ($ROWS as $r) fputcsv($fh, $r, ',', '"', '');
fclose($fh);
echo "rights_unique_db: $n checks, $fail failure(s)\n";
exit($fail ? 1 : 0);
