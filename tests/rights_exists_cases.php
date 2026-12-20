<?php
// The cases of rights_exists_php.php, part by part.
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

// What several parts use.
$new = function (array $f) { // the levels of REDCap 15.6: 128 none, 129 read only, 130 view and edit, +8 delete, +16 edit responses
    return may($f + ['enrol' => '130', 'private' => '130', 'result' => '130', 'lab' => '130']);
};
$exp = ['data_export_tool' => '1', 'forms_export' => ['enrol' => '1', 'private' => '1', 'result' => '1', 'lab' => '1']];
/** A study that copies one field of each kind. */
function copies(array $src, array $dst, array $more = [], array $proj = []) {
    W::reset();
    W::$admins = ['admin'];
    $ret = [];
    foreach ($src as $k => $_) $ret[$k] = '[c_' . $k . ']';
    $d = ['record_id' => fld('enrol'), 'spec' => fld('enrol')] + $src
       + ['r' => fld('result', '@UVEXISTS=' . json_encode(['in' => '[spec]', 'return' => $ret] + $more, JSON_UNESCAPED_SLASHES))];
    foreach ($dst as $k => $f) { $f['field_annotation'] = trim($f['field_annotation'] . ' @READONLY'); $d['c_' . $k] = $f; }
    W::$p[149] = project($d, $proj);
    W::$user = 'clerk';
    W::$rights[149]['clerk'] = may();
    $_SESSION = [];
}
$T = function ($v = '') { return fld('enrol', '', $v); };
$R = function ($v = '') { return fld('result', '', $v); };
// The record ID, several entries, and what empties the fields.
$two = function ($x1, $x2) use ($T, $R) {
    copies(['x' => $T()], ['x' => $R()]);
    W::put(149, '5', 351, ['record_id' => '5', 'spec' => 'SP-1', 'x' => $x1]);
    W::put(149, '6', 351, ['record_id' => '6', 'spec' => 'sp-1 ', 'x' => $x2]);
    W::put(149, '7', 351, ['record_id' => '7', 'spec' => 'SP-2', 'x' => 'other']);
    W::put(149, '1', 351, ['record_id' => '1', 'r' => 'SP-2', 'c_x' => 'other']);
};

if (part('the notice after a save')) {
foreach ([['P11', 'clerk may not open the form "where" reads', may(['private' => '0'])],
          ['P11', '...in a group', may(['private' => '0'], 7)],
          ['P12', '...with REDCap 15.6 levels', may(['enrol' => '129', 'private' => '128', 'result' => '130', 'lab' => '130'])]] as list($p, $who, $r)) {
    foreach (['S-1' => 'positive', 'S-3' => 'negative', 'S-9' => 'nobody'] as $v => $is) {
        study();
        W::$user = 'clerk';
        W::$rights[149]['clerk'] = $r;
        unset($_SESSION);
        $_SESSION = [];
        t("notice: $who: live answer for a value whose person is $is", $p, 'ajax', BARRED, say(W::ask('r_where', ['r_where' => $v], '1', 'result')));
        W::save('1', 'result', ['r_where' => $v]);
        t("notice: $who: the page after the save says nothing about a person who is $is (docs 2800)", $p, 'page', '', W::notice());
    }
}
}

if (part('the group of the record is not the group of the person')) {
foreach ([['P1', 'admin', null, 'administrator'], ['P3', 'designer', may([], null, ['design' => 1]), 'designer in no group'],
          ['P5', 'clerk', may(), 'clerk in no group'], ['P7', 'clerk', may([], null, ['role_id' => 5, 'role_name' => 'Entry']), 'role in no group']] as list($p, $u, $r, $who)) {
    foreach (['1' => 'north', '4' => 'no group'] as $rec => $in) {
        study();
        W::$user = $u;
        if ($r) W::$rights[149][$u] = $r;
        $_SESSION = [];
        // The entry looked for is in the south; the record being saved is elsewhere.
        W::put(149, $rec, 351, ['r_sex' => '2', 'r_mret' => 'S-2']);
        $a = W::ask('r_mret', ['r_mret' => 'S-2', 'r_sex' => '2'], $rec, 'result');
        t("group: $who, record $rec ($in): the page is answered", $p, 'ajax', 'found record 2 values {"got_m":"1992-02-02"}', say($a));
        W::save($rec, 'lab', ['r_sex' => '2']);
        t("group: $who, record $rec ($in): saving another form writes the returned value (docs 2486)", $p, 'save', '1992-02-02', W::val(149, $rec, 351, 'got_m'));
        $probs = array_map(function ($c) { return ($c['tag'] ?? '') . ' ' . ($c['problem'] ?? $c['message'] ?? json_encode($c)); }, W::logged('validator-rule-problem'));
        t("group: $who, record $rec ($in): ...and logs no rule problem", $p, 'audit', [], $probs);
    }
}
}

if (part('every person, every rule, every surface')) {
/**
 * What the documentation promises, worked out from its words alone
 * (docs/action_tag_validation_examples.md 2758-2800 and 2383-2530) for the
 * records study() makes. $who: group, forms read, forms edited, told (false:
 * the rights cannot be read).
 */
function promised(array $who, $rec, $kind, $v, $confined) {
    $groups = ['1' => 7, '2' => 8, '3' => 7, '4' => null];
    $needs = ['r_plain' => ['result', 'enrol'], 'r_where' => ['result', 'enrol', 'private'], 'r_match' => ['result', 'enrol', 'lab'],
              'r_ret' => ['result', 'enrol'], 'r_mret' => ['result', 'enrol', 'lab']][$kind];
    if (!$who['told']) return 'unknown: your rights to the forms this lookup reads could not be read just now';
    if ($who['group'] !== null && $who['group'] !== $groups[$rec]) return 'unknown: this record is not in your Data Access Group';
    if (array_diff($needs, $who['reads'])) return BARRED;
    $holder = ['S-1' => '1', 'S-2' => '2', 'S-3' => '3', 'S-4' => '4'][$v] ?? null;
    if ($holder === null) return 'not-found';
    $sex = ['1' => '1', '2' => '2', '3' => '1', '4' => '2'][$holder];
    $mine = $who['group'] === null || $who['group'] === $groups[$holder];
    $values = ['r_ret' => 'got_dob', 'r_mret' => 'got_m'][$kind] ?? null;
    $dob = ['1' => '1991-01-01', '2' => '1992-02-02', '3' => '1993-03-03', '4' => '1994-04-04'][$holder];
    if (!$mine) {
        if ($kind === 'r_plain' || ($kind === 'r_ret' && !$confined)) return 'found';
        return 'unknown: a value saved in another Data Access Group may not be visible from yours';
    }
    if ($kind === 'r_where' && $holder !== '1' && $holder !== '2') return 'not-found';
    if (($kind === 'r_match' || $kind === 'r_mret') && $sex !== '1') return 'not-found';
    return 'found record ' . $holder . ($values ? ' values {"' . $values . '":"' . $dob . '"}' : '');
}
/** What the audit logs after that save: the reason, "problem" or nothing. */
function promisedLog($answer, array $who, $kind, $v, $rec) {
    // "The server checks every save" (2838): the log holds the truth, whoever saved.
    if (strpos($answer, 'found') === 0) return $kind === 'r_ret' && strpos($answer, 'values') === false ? 'problem' : '';
    if ($answer === 'not-found') {
        if ($kind === 'r_where') return $v === 'S-9' ? 'not-found' : 'filtered';
        return 'not-found';
    }
    return null;
}
$both = ['enrol', 'private', 'result', 'lab'];
$who = function ($group = null, array $reads = null, array $edits = null, $told = true) use ($both) {
    $reads = $reads ?? $both;
    return ['group' => $group, 'reads' => $reads, 'edits' => $edits ?? $reads, 'told' => $told];
};
$role = ['role_id' => 5, 'role_name' => 'Data entry', 'unique_role_name' => 'U-527D39JXAC'];
$wo = function ($f) use ($both) { return array_values(array_diff($both, [$f])); };
// [person, name, user, rights, who they are for the promise, record open]
$PEOPLE = [
    ['P1', 'administrator in no group', 'admin', null, $who(), '1'],
    ['P1', 'administrator with a group in an own row', 'admin', may(['enrol' => '0'], 8), $who(), '1'],
    ['P2', 'administrator who views the project as a clerk of north', 'clerk', may([], 7), $who(7), '1'],
    ['P3', 'designer in no group', 'designer', may([], null, ['design' => 1]), $who(), '1'],
    ['P4', 'designer in north', 'designer', may([], 7, ['design' => 1]), $who(7), '1'],
    ['P4', 'designer in north without the private form', 'designer', may(['private' => '0'], 7, ['design' => 1]), $who(7, $wo('private')), '1'],
    ['P5', 'clerk in no group', 'clerk', may(), $who(), '1'],
    ['P6', 'clerk in north', 'clerk', may([], 7), $who(7), '1'],
    ['P6', 'clerk in north, group id a string', 'clerk', may([], '7'), $who(7), '1'],
    ['P7', 'role in no group', 'clerk', may([], null, $role), $who(), '1'],
    ['P8', 'role in north', 'clerk', may([], 7, $role), $who(7), '1'],
    ['P8', 'role in north whose role bars the searched form', 'clerk', may(['enrol' => '0'], 7, $role), $who(7, $wo('enrol')), '1'],
    ['P9', 'switched from north to south, page of north open', 'clerk', may([], 8), $who(8), '1'],
    ['P9', 'switched from north to no group', 'clerk', may([], ''), $who(), '1'],
    ['P10', 'clerk in north, record in south', 'clerk', may([], 7), $who(7), '2'],
    ['P10', 'clerk in north, record in no group', 'clerk', may([], 7), $who(7), '4'],
    ['P11', 'no right to the form of the tag', 'clerk', may(['result' => '0']), $who(null, $wo('result')), '1'],
    ['P11', 'read only on the form of the tag', 'clerk', may(['result' => '2']), $who(null, null, $wo('result')), '1'],
    ['P11', 'edit survey responses on the form of the tag', 'clerk', may(['result' => '3']), $who(), '1'],
    ['P11', 'no right to the searched form', 'clerk', may(['enrol' => '0']), $who(null, $wo('enrol')), '1'],
    ['P11', 'read only on the searched form', 'clerk', may(['enrol' => '2']), $who(null, null, $wo('enrol')), '1'],
    ['P11', 'edit survey responses on the searched form', 'clerk', may(['enrol' => '3']), $who(), '1'],
    ['P11', 'no right to the form "where" reads', 'clerk', may(['private' => '0']), $who(null, $wo('private')), '1'],
    ['P11', 'no right to the form of the "match" field', 'clerk', may(['lab' => '0']), $who(null, $wo('lab')), '1'],
    ['P12', 'old levels as integers', 'clerk', may(['enrol' => 2, 'private' => 0, 'result' => 1, 'lab' => 3]), $who(null, $wo('private')), '1'],
    ['P12', 'new levels, all forms', 'clerk', $new([]), $who(), '1'],
    ['P12', 'new levels as integers', 'clerk', $new(['enrol' => 129, 'private' => 128, 'result' => 130, 'lab' => 130]), $who(null, $wo('private'), ['result', 'lab']), '1'],
    ['P12', 'new levels with delete and responses (138, 146, 154)', 'clerk', $new(['enrol' => '138', 'private' => '146', 'result' => '154', 'lab' => '138']), $who(), '1'],
    ['P12', 'new levels: 136 and 144 are no access', 'clerk', $new(['enrol' => '136', 'private' => '144']), $who(null, ['result', 'lab']), '1'],
    ['P12', 'new levels: read only with extras (137, 145, 153)', 'clerk', $new(['enrol' => '137', 'private' => '145', 'lab' => '153']), $who(null, null, ['result']), '1'],
    ['P12', 'old and new levels mixed', 'clerk', may(['enrol' => '129', 'private' => '1', 'result' => '130', 'lab' => '2']), $who(null, null, ['result', 'private']), '1'],
    ['P12', 'the searched form is missing from the rights', 'clerk', ['forms' => ['result' => '1', 'private' => '1', 'lab' => '1'], 'group_id' => null, 'expiration' => ''], $who(null, $wo('enrol')), '1'],
    ['P12', 'the rights hold no forms', 'clerk', ['forms' => [], 'group_id' => null, 'expiration' => ''], $who(null, []), '1'],
    ['P13', 'no export right at all', 'clerk', may([], null, ['data_export_tool' => '0', 'forms_export' => ['enrol' => '0', 'private' => '0', 'result' => '0', 'lab' => '0']]), $who(), '1'],
    ['P13', 'de-identified export only', 'clerk', may([], null, ['data_export_tool' => '2', 'forms_export' => ['enrol' => '2', 'private' => '2', 'result' => '2', 'lab' => '2']]), $who(), '1'],
    ['P13', 'full export', 'clerk', may([], 7, ['data_export_tool' => '1']), $who(7), '1'],
    ['P14', 'may not create, rename or delete records', 'clerk', may([], null, ['record_create' => '0', 'record_rename' => '0', 'record_delete' => '0', 'lock_record' => '0']), $who(), '1'],
    ['P15', 'removed from the project while the page is open', 'clerk', null, $who(null, [], [], false), '1'],
    ['P20', 'user name with a dot, an at sign and capitals', 'Ann.O\'Neil@Example.ORG', may([], 7), $who(7), '1'],
    ['P20', 'user name in other letters', 'ndzé.åse_ünlü', may(['private' => '0']), $who(null, $wo('private')), '1'],
    ['P20', 'user name of 64 characters', str_repeat('a', 64), may([], 7), $who(7), '1'],
    ['P20', 'user name that is a number', '12345', may([], 7), $who(7), '1'],
];
$VALUES = ['S-1', 'S-2', 'S-3', 'S-4', 'S-9'];
$KINDS = ['r_plain', 'r_where', 'r_match', 'r_ret', 'r_mret'];
$TARGET = ['r_ret' => 'got_dob', 'r_mret' => 'got_m'];
foreach ($PEOPLE as list($p, $name, $user, $rights, $is, $rec)) {
    foreach ($KINDS as $kind) {
        $want = $got = ['ajax' => [], 'save' => [], 'audit' => [], 'page' => []];
        foreach ([[false, true], [false, false], [true, true], [true, false]] as list($confine, $column)) foreach (['off', 'fake'] as $index) {
            $confined = $confine && $is['group'] !== null;
            foreach ($VALUES as $v) {
                study();
                W::$confine = $confine; W::$column = $column; W::$index = $index;
                W::$user = $user;
                if ($rights !== null) W::$rights[149][strtolower($user)] = $rights;
                $_SESSION = [];
                W::put(149, $rec, 351, ['r_sex' => '1']);
                if (isset($TARGET[$kind])) W::put(149, $rec, 351, [$TARGET[$kind] => '1900-01-01']);
                if ($v === 'S-' . $rec && $kind !== 'r_plain' && $rec !== '1') { /* the record's own value, judged like any other */ }
                $tag = "$v";
                $exp = promised($is, $rec, $kind, $v, $confined);
                $want['ajax'][$tag . '|' . $confined] = $exp;
                $ans = say(W::ask($kind, [$kind => $v], $rec, 'result'));
                if (isset($got['ajax'][$tag . '|' . $confined]) && $got['ajax'][$tag . '|' . $confined] !== $ans) $ans .= ' (differs between modes)';
                $got['ajax'][$tag . '|' . $confined] = $ans;
                // The save: only by a person who may change the form, on a record they may open.
                if (!in_array('result', $is['edits'], true) || !$is['told'] || strpos($exp, 'this record is not') !== false) continue;
                W::save($rec, 'result', [$kind => $v]);
                $log = array_map(function ($l) { return $l['reason']; }, W::logged('invalid-id-saved'));
                $wl = promisedLog($exp, $is, $kind, $v, $rec);
                if ($wl !== null) {
                    $key = $v . ($confined ? ' confined' : '');
                    $want['audit'][$key] = $wl;
                    $got['audit'][$key] = $log ? implode(',', $log) : (W::logged('uvalidate-unconfigurable') ? 'problem' : '');
                }
                // The notice on the next page: what the live answer said, and nothing more.
                $n = W::notice();
                $want['page'][$v] = $exp === 'not-found' ? ($kind === 'r_where' && $v !== 'S-9' ? 'in no entry accepted' : 'not found') : '';
                $got['page'][$v] = $n === '' ? '' : (strpos($n, 'not in an entry') ? 'in no entry accepted' : (strpos($n, 'was not found') ? 'not found' : $n));
                if (isset($TARGET[$kind])) {
                    $keep = '1900-01-01';
                    $w = strpos($exp, 'values') ? substr($exp, -12, 10) : ($exp === 'not-found' ? '' : $keep);
                    $want['save'][$v . ($confined ? ' confined' : '')] = $w;
                    $got['save'][$v . ($confined ? ' confined' : '')] = W::val(149, $rec, 351, $TARGET[$kind]);
                }
            }
        }
        foreach ($want as $surface => $w) if ($w) t("people: $name, record $rec, $kind", $p, $surface, $w, $got[$surface]);
    }
}
}

if (part('the validation scan')) {
$exp = ['data_export_tool' => '1', 'forms_export' => ['enrol' => '1', 'private' => '1', 'result' => '1', 'lab' => '1']];
/** A study with four saved values that break their rule and two that do not. */
$scanned = function () {
    study();
    W::put(149, '1', 351, ['r_plain' => 'S-9', 'r_where' => 'S-3', 'result_complete' => '2']);
    W::put(149, '3', 351, ['r_plain' => 'S-2', 'r_where' => 'S-2', 'r_match' => 'S-2', 'r_sex' => '1', 'result_complete' => '2']);
    W::put(149, '2', 351, ['r_plain' => 'S-8', 'r_where' => 'S-1', 'result_complete' => '2']);
};
$scan = function ($user, $rights) use ($scanned) {
    $scanned();
    W::$user = $user;
    if ($rights) W::$rights[149][$user] = $rights;
    $r = W::scan();
    if (isset($r['refused'])) return 'refused: ' . $r['refused'];
    sort($r['found']);
    return ['found' => $r['found'], 'not judged' => array_values(array_unique(array_map(function ($u) { return preg_replace('/:.*/s', '', $u); }, $r['not judged'])))];
};
$all = ['found' => ['1 r_plain not-found', '1 r_where filtered', '2 r_plain not-found', '3 r_match not-found'], 'not judged' => []];
t('scan: administrator with no rights row', 'P1', 'scan', $all, $scan('admin', may([], null, $exp + ['design' => 1])));
t('scan: designer in no group (P17: a scan by someone who is no administrator)', 'P17', 'scan', $all, $scan('designer', may([], null, $exp + ['design' => 1])));
t('scan: designer in no group, REDCap 15.6 levels', 'P12', 'scan', $all, $scan('designer', $new([]) ? ['design' => 1] + $exp + $new([]) : []));
t('scan: clerk without design rights', 'P5', 'scan', 'refused: You need project design rights to run the validation scan.', $scan('clerk', may([], null, $exp)));
// docs 2865: a scan of one group skips rules whose scope is not "dag" and reports them as not evaluated.
t('scan: designer in north: rules that look outside the group are named as not evaluated (docs 2865)', 'P4', 'scan',
    ['found' => [], 'not judged' => ['r_match', 'r_mret', 'r_plain', 'r_ret', 'r_where']],
    (function ($r) { if (is_array($r)) sort($r['not judged']); return $r; })($scan('designer', may([], 7, $exp + ['design' => 1]))));
// Who may start the stored scan: every form a rule reads is asked for (README 2513).
foreach ([['P3', 'all forms', [], true], ['P11', 'not the form "where" reads', ['private' => '0'], false], ['P11', 'not the searched form', ['enrol' => '0'], false],
          ['P11', 'not the "match" form', ['lab' => '0'], false], ['P12', 'not the form "where" reads, 15.6 levels', ['enrol' => '130', 'private' => '128', 'result' => '129', 'lab' => '130'], false]] as list($p, $n, $f, $ok)) {
    $scanned();
    W::$user = 'designer';
    $r = may($f, null, $exp + ['design' => 1]);
    W::$rights[149]['designer'] = $r;
    $ctx = W::module()->durableScanContext(149, ['valueCeiling' => 'raw', 'generation' => null]);
    $forms = array_values(array_unique(array_filter(array_map('strval', $ctx['ownership'] ?? []))));
    $may = \INSPIRE\UniversalValidator\Scan\ScanAuthorization::mayStart(\INSPIRE\UniversalValidator\ScanPageView::normalizeRights($r, null), $forms);
    t("scan: a designer who may open $n: may start", $p, 'scan', $ok, $may['ok']);
}
}

if (part('returned values')) {
$kinds = [
    // name, field there, field here, stored, shown on the page, stored after the save
    ['a date shown D-M-Y', $T('date_ymd'), $R('date_dmy'), '2026-03-01', '01-03-2026', '2026-03-01'],
    ['a date shown M-D-Y', $T('date_dmy'), $R('date_mdy'), '2026-03-01', '03-01-2026', '2026-03-01'],
    ['a leap day', $T('date_mdy'), $R('date_dmy'), '2024-02-29', '29-02-2024', '2024-02-29'],
    ['a datetime', $T('datetime_dmy'), $R('datetime_mdy'), '2026-03-01 08:05', '03-01-2026 08:05', '2026-03-01 08:05'],
    ['a datetime with seconds', $T('datetime_seconds_ymd'), $R('datetime_seconds_dmy'), '2026-03-01 08:05:09', '01-03-2026 08:05:09', '2026-03-01 08:05:09'],
    ['a time', $T('time'), $R('time'), '08:05', '08:05', '08:05'],
    ['a radio into a dropdown', fld('enrol', '', '', 'radio', '1, A | 2, B'), fld('result', '', '', 'dropdown', '1, A | 2, B | 3, C'), '2', '2', '2'],
    ['a yes/no into a text field', fld('enrol', '', '', 'yesno'), $R(), '0', '0', '0'],
    ['an integer', $T('integer'), $R('integer'), '007', '007', '007'],
    ['a number with two places', $T('number_2dp'), $R('number_2dp'), '7.80', '7.80', '7.80'],
    ['text with accents, quotes and a tag', $T(), $R(), 'Ndé "O\'Neil" <b>x</b> & 日本', 'Ndé "O\'Neil" <b>x</b> & 日本', 'Ndé "O\'Neil" <b>x</b> & 日本'],
    ['a Notes field with line breaks', fld('enrol', '', '', 'notes'), fld('result', '', '', 'notes'), "a\nb", "a\nb", "a\nb"],
    ['a blank', $T(), $R(), '', '', ''],
];
foreach ($kinds as list($n, $s, $d, $stored, $shown, $after)) {
    copies(['x' => $s], ['x' => $d]);
    W::put(149, '5', 351, ['record_id' => '5', 'spec' => 'SP-1', 'x' => $stored]);
    W::put(149, '1', 351, ['record_id' => '1', 'c_x' => '']);
    $a = W::ask('r', ['r' => 'SP-1'], '1', 'result');
    t("return: $n, on the page (docs 2383-2460)", 'P5', 'ajax', $shown, $a['values']['c_x'] ?? say($a));
    W::save('1', 'result', ['r' => 'SP-1']);
    t("return: $n, written by the save", 'P5', 'save', $after, W::val(149, '1', 351, 'c_x'));
}
$two('A', 'A');
t('return: two entries that agree are copied', 'P5', 'ajax', ['c_x' => 'A'], W::ask('r', ['r' => 'SP-1'], '1', 'result')['values'] ?? null);
$two('A', 'B');
$a = W::ask('r', ['r' => 'SP-1'], '1', 'result');
t('return: two entries that disagree: nothing copied, two counted', 'P5', 'ajax', ['found', 'conflict', 2, false], [$a['state'], $a['fill'] ?? null, $a['count'] ?? null, isset($a['values'])]);
W::save('1', 'result', ['r' => 'SP-1']);
t('return: ...and the save empties the values of the entry looked up before (docs 2401)', 'P5', 'save', '', W::val(149, '1', 351, 'c_x'));
t('return: ...and logs a rule problem', 'P5', 'audit', 1, count(W::logged('uvalidate-unconfigurable')));
foreach ([['not found', 'SP-9', 'not-found'], ['blank', '', null], ['only spaces', '   ', null]] as list($n, $v, $st)) {
    $two('A', 'A');
    W::save('1', 'result', ['r' => $v]);
    t("return: $n empties the field (docs 2388)", 'P5', 'save', '', W::val(149, '1', 351, 'c_x'));
}
copies(['x' => $T()], ['x' => $R()], [], ['missing' => "UNK, Unknown\nNA, Not applicable"]);
W::put(149, '5', 351, ['record_id' => '5', 'spec' => 'UNK', 'x' => 'secret']);
W::put(149, '1', 351, ['record_id' => '1', 'c_x' => 'old']);
t('return: a Missing Data Code is not looked up', 'P5', 'ajax', 'error: nothing to look up', say(W::ask('r', ['r' => 'UNK'], '1', 'result')));
W::save('1', 'result', ['r' => 'UNK']);
t('return: ...and empties the field', 'P5', 'save', '', W::val(149, '1', 351, 'c_x'));
}

if (part('the source changes between the check and the save')) {
$two('A', 'A');
$a = W::ask('r', ['r' => 'SP-2'], '1', 'result');
W::put(149, '7', 351, ['x' => 'newer']);
W::save('1', 'result', ['r' => 'SP-2', 'c_x' => 'other']);
t('changed: the save writes what the entry holds now (docs 2486)', 'P5', 'save', ['other', 'newer'], [$a['values']['c_x'] ?? null, W::val(149, '1', 351, 'c_x')]);
$two('A', 'A');
W::drop(149, '7');
W::save('1', 'result', ['r' => 'SP-2', 'c_x' => 'other']);
t('deleted: the save logs not-found and empties the field', 'P5', 'audit', ['not-found', ''], [W::logged('invalid-id-saved')[0]['reason'] ?? null, W::val(149, '1', 351, 'c_x')]);
t('deleted: the person is told on the next page', 'P5', 'page', true, strpos(W::notice(), 'was not found where this field looks it up') !== false);
$two('A', 'A');
W::$rights[149]['clerk'] = may([], 7);
foreach (['1' => 7, '5' => 8, '6' => 8, '7' => 7] as $r => $g) W::group(149, (string) $r, $g);
$a = W::ask('r', ['r' => 'SP-2'], '1', 'result');
W::group(149, '7', 8);
W::save('1', 'result', ['r' => 'SP-2', 'c_x' => 'other']);
t('moved: the entry goes to another group while the page is open: the next answer holds no value', 'P10', 'ajax', [true, 'found'], [isset($a['values']), say(W::ask('r', ['r' => 'SP-2'], '1', 'result'))]);
}

if (part('who may have a value written')) {
foreach ([['P11', 'read only on this form', ['result' => '2'], 'old'], ['P11', 'no right to the searched form', ['enrol' => '0'], 'old'],
          ['P11', 'read only on the searched form', ['enrol' => '2'], '1992-02-02'], ['P12', 'read only on this form, 129', ['result' => '129'], 'old'],
          ['P12', 'view and edit with delete, 138', ['result' => '138'], '1992-02-02'], ['P11', 'no right to this form', ['result' => '0'], 'old']] as list($p, $n, $f, $want)) {
    study();
    W::group(149, '1', null); W::group(149, '2', null);
    W::$user = 'clerk';
    W::$rights[149]['clerk'] = may($f);
    $_SESSION = [];
    W::put(149, '1', 351, ['r_mret' => 'S-2', 'got_m' => 'old']);
    W::save('1', 'lab', ['r_sex' => '2']);
    t("write: a save of the \"match\" form by a person with $n (docs 2419)", $p, 'save', $want, W::val(149, '1', 351, 'got_m'));
}
}

/** One source field looked up by one rule: rows is record => [source value, more values]. */
function look($in, array $rule, array $rows, array $more = [], array $proj = [], $field = null) {
    W::reset();
    W::$admins = ['admin'];
    W::$p[149] = project(['record_id' => fld('enrol'), 'src' => $in] + $more
        + ['r' => ['field_annotation' => '@UVEXISTS=' . json_encode($rule + ['in' => '[src]'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)] + ($field ?? fld('result'))], $proj);
    foreach ($rows as $rec => $vals) W::put(149, (string) $rec, 351, ['record_id' => (string) $rec] + (is_array($vals) ? $vals : ['src' => $vals]));
    W::$user = 'clerk';
    W::$rights[149]['clerk'] = may();
    $_SESSION = [];
}

if (part('how values compare')) {
    $cases = [
        // field there, saved, typed, answer, why (docs 2741-2768)
        ['text: letter case is ignored', $T(), 'SP-1', 'sp-1', 'found record 5'],
        ['text: spaces round it are trimmed', $T(), ' SP-1 ', "\tSP-1\n", 'found record 5'],
        ['text: the no-break space is trimmed', $T(), 'SP-1', "\u{00A0}SP-1\u{00A0}", 'found record 5'],
        ['text: a space inside counts', $T(), 'SP 1', 'SP1', 'not-found'],
        ['text: accented letters compare exactly', $T(), 'Ndé', 'NDÉ', 'not-found'],
        ['text: an accent as a separate mark differs', $T(), "Nde\u{0301}", "Ndé", 'not-found'],
        ['text: the same accent is found', $T(), 'Ndé', 'ndé', 'found record 5'],
        ['text: e and é are two letters', $T(), 'Nde', 'Ndé', 'not-found'],
        ['text: Turkish dotless i', $T(), 'ID-1', 'ıD-1', 'not-found'],
        ['text: Kelvin sign is no K', $T(), 'K-1', "\u{212A}-1", 'not-found'],
        ['text: emoji', $T(), '🧪-1', '🧪-1', 'found record 5'],
        ['text: Arabic', $T(), 'مريض', 'مريض', 'found record 5'],
        ['text: numbers stay text', $T(), '007', '7', 'not-found'],
        ['text: 0 is a value', $T(), '0', '0', 'found record 5'],
        ['text: 1e3 is not 1000', $T(), '1000', '1e3', 'not-found'],
        ['text: a percent sign is no wildcard', $T(), 'SP-1', 'SP%', 'not-found'],
        ['text: an underscore is no wildcard', $T(), 'SP-1', 'SP_1', 'not-found'],
        ['text: a backslash', $T(), 'a\\b', 'a\\b', 'found record 5'],
        ['text: a quote and SQL', $T(), "x' OR '1'='1", "x' OR '1'='1", 'found record 5'],
        ['text: SQL finds nothing', $T(), 'SP-1', "x' OR '1'='1", 'not-found'],
        ['text: a filter logic bracket', $T(), '[spec]', '[spec]', 'found record 5'],
        ['text: markup', $T(), '<img src=x onerror=alert(1)>', '<img src=x onerror=alert(1)>', 'found record 5'],
        ['integer: 007 is 7', $T('integer'), '007', '7', 'found record 5'],
        ['integer: +7 is 7', $T('integer'), '7', '+7', 'found record 5'],
        ['number: 7.0 is 7', $T('number'), '7.0', '7', 'found record 5'],
        ['number: -0 is 0', $T('number'), '0', '-0', 'found record 5'],
        ['number: 0.1 is .1', $T('number'), '0.1', '.1', 'found record 5'],
        ['number: 20 digits', $T('integer'), '12345678901234567890', '12345678901234567891', 'not-found'],
        ['calc holds a number', fld('enrol', '', '', 'calc', '1+1'), '2', '2.0', 'found record 5'],
        ['slider', fld('enrol', '', '', 'slider'), '50', '050', 'found record 5'],
    ];
    foreach (['off', 'fake'] as $index) foreach ($cases as list($n, $f, $saved, $typed, $want)) {
        look($f, [], ['5' => $saved, '6' => 'other', '1' => '']);
        W::$index = $index;
        t("value: $n (index $index)", 'P5', 'ajax', $want, say(W::ask('r', ['r' => $typed], '1', 'result')));
        W::save('1', 'result', ['r' => $typed]);
        t("value: $n: the audit agrees (index $index)", 'P5', 'audit', $want === 'not-found' ? ['not-found'] : [], array_column(W::logged('invalid-id-saved'), 'reason'));
    }
    foreach ([['exact', 'SP-1', 'found record 5'], ['another case', 'sp-1', 'not-found']] as list($n, $v, $want)) {
        look($T(), ['caseSensitive' => true], ['5' => 'SP-1']);
        t("value: caseSensitive: $n", 'P5', 'ajax', $want, say(W::ask('r', ['r' => $v], '1', 'result')));
    }
    // A decimal comma, dates, times, choices.
    look($T('number_comma_decimal'), [], ['5' => '7,50'], [], [], fld('result', '', 'number_comma_decimal'));
    t('value: decimal comma, 7,5 is 7,50', 'P5', 'ajax', 'found record 5', say(W::ask('r', ['r' => '7,5'], '1', 'result')));
    look($T('date_ymd'), [], ['5' => '2026-03-01'], [], [], fld('result', '', 'date_dmy'));
    t('value: a date typed D-M-Y finds the same day', 'P5', 'ajax', 'found record 5', say(W::ask('r', ['r' => '01-03-2026'], '1', 'result')));
    t('value: ...and not the day with day and month changed round', 'P5', 'ajax', 'not-found', say(W::ask('r', ['r' => '03-01-2026'], '1', 'result')));
    look($T('datetime_mdy'), [], ['5' => '2026-03-01 08:05'], [], [], fld('result', '', 'datetime_dmy'));
    t('value: a datetime typed D-M-Y', 'P5', 'ajax', 'found record 5', say(W::ask('r', ['r' => '01-03-2026 08:05'], '1', 'result')));
    look(fld('enrol', '', '', 'radio', '1, A | 2, B'), [], ['5' => '2'], [], [], fld('result', '', '', 'dropdown', '1, A | 2, B'));
    t('value: a choice is compared by code', 'P5', 'ajax', ['found record 5', 'not-found'], [say(W::ask('r', ['r' => '2'], '1', 'result')), say(W::ask('r', ['r' => '1'], '1', 'result'))]);
    // Length limits and forged requests.
    look($T(), [], ['5' => str_repeat('x', 1024)]);
    t('value: 1,024 characters', 'P5', 'ajax', 'found record 5', say(W::ask('r', ['r' => str_repeat('x', 1024)], '1', 'result')));
    t('value: 1,025 characters', 'P5', 'ajax', 'not-found', say(W::ask('r', ['r' => str_repeat('x', 1025)], '1', 'result')));
    t('value: longer than a REDCap field holds', 'P5', 'ajax', 'unknown: the text is too long to look up', say(W::ask('r', ['r' => str_repeat('x', 70000)], '1', 'result')));
    foreach ([['an array for a value', ['r' => ['x']], 'error: nothing to look up'], ['a field with no rule', ['src' => 'x'], 'error: nothing to look up'], ['nothing', [], 'error: nothing to look up']] as list($n, $vals, $want)) {
        t("forged: $n", 'P5', 'ajax', $want, say(W::ask('r', $vals, '1', 'result')));
    }
    t('forged: a rule of another field', 'P5', 'ajax', 'error: not a checkable field', say(W::ask('src', ['src' => 'x'], '1', 'result')));
    t('forged: the form named is not the form of the tag', 'P5', 'ajax', 'error: not a checkable field', say(W::ask('r', ['r' => 'x'], '1', 'enrol')));
}

if (part('the record ID as the field searched')) {
    $ids = function ($v = '', $group = null) {
        W::reset();
        W::$p[149] = project(['record_id' => fld('enrol', '', $v), 'x' => fld('enrol'), 'r' => fld('result', '@UVEXISTS=record'),
            'w' => fld('result', '@UVEXISTS={"in":"record","where":"[x]=\'ok\'"}')]);
        foreach ([['XE-7', 'ok', 7], ['007', 'ok', 8], ['9', 'no', 7], ['XE-8', 'ok', 7]] as list($r, $x, $g)) {
            W::put(149, $r, 351, ['record_id' => $r, 'x' => $x]);
            W::group(149, $r, $g);
        }
        W::$user = 'clerk';
        W::$rights[149]['clerk'] = may([], $group);
        $_SESSION = [];
    };
    foreach (['off', 'fake'] as $index) {
        foreach ([['its own name', 'XE-8', 'not-found', 'P5'], ['another record', 'XE-7', 'found', 'P5'], ['another letter case', 'xe-7', 'found', 'P5'], ['a number, text IDs', '7', 'not-found', 'P5'], ['spaces', ' XE-7 ', 'found', 'P5'], ['no such record', 'XE-70', 'not-found', 'P5']] as list($n, $v, $want, $p)) {
            $ids(); W::$index = $index;
            t("record: $n (index $index, docs 2758)", $p, 'ajax', $want, say(W::ask('r', ['r' => $v], 'XE-8', 'result')));
        }
        $ids('integer'); W::$index = $index;
        t("record: 7 finds record 007 where IDs are numbers (index $index)", 'P5', 'ajax', 'found', say(W::ask('r', ['r' => '7'], 'XE-8', 'result')));
        foreach ([false, true] as $confine) {
            $ids('', 7); W::$index = $index; W::$confine = $confine;
            t("record: a person in a group learns that the ID exists in another group (index $index" . ($confine ? ', reads confined' : '') . ', docs 2810)', 'P6', 'ajax', 'found', say(W::ask('r', ['r' => '007'], 'XE-8', 'result')));
            t("record: ...but not whether it meets \"where\" there (index $index" . ($confine ? ', reads confined' : '') . ')', 'P6', 'ajax', 'unknown: a value saved in another Data Access Group may not be visible from yours', say(W::ask('w', ['w' => '007'], 'XE-8', 'result')));
        }
        $ids(); W::$index = $index; W::$rights[149]['clerk'] = may(['enrol' => '0']);
        t("record: a plain ID lookup needs no right to another form (docs 2803, index $index)", 'P11', 'ajax', 'found', say(W::ask('r', ['r' => 'XE-7'], 'XE-8', 'result')));
        t("record: ...one with \"where\" does (index $index)", 'P11', 'ajax', BARRED, say(W::ask('w', ['w' => 'XE-7'], 'XE-8', 'result')));
    }
}

if (part('repeating forms and events')) {
    // Specimens on a repeating form: one instance per specimen. Visits 351 and 352, 352 repeats whole.
    $rep = function (array $rule, array $tags = []) {
        W::reset();
        W::$admins = ['admin'];
        W::$p[149] = project(['record_id' => fld('enrol'), 'site' => fld('enrol'),
            'sp' => fld('spec'), 'status' => fld('spec'), 'vol' => fld('spec', '', 'integer'),
            'r' => fld('result', '@UVEXISTS=' . json_encode($rule, JSON_UNESCAPED_SLASHES)), 'r_site' => fld('result'),
            'c_vol' => fld('result', '@READONLY', 'integer'), 'c_rec' => fld('result', '@READONLY'),
            'self' => fld('spec', '@UVEXISTS={"in":"[sp]"}')],
            ['events' => [351 => 'visit_1_arm_1', 352 => 'visit_2_arm_1'],
             'forms' => [351 => ['enrol', 'spec', 'result'], 352 => ['spec', 'result']],
             'repeats' => [351 => ['spec' => 1], 352 => 'WHOLE']]);
        foreach (['1' => 'A', '5' => 'A', '6' => 'B'] as $r => $s) W::put(149, (string) $r, 351, ['record_id' => (string) $r, 'site' => $s]);
        W::put(149, '5', 351, ['sp' => 'SP-1', 'status' => 'lost', 'vol' => '3'], 1);
        W::put(149, '5', 351, ['sp' => 'SP-1', 'status' => 'ok', 'vol' => '9'], 2);
        W::put(149, '5', 351, ['sp' => 'SP-2', 'status' => 'lost', 'vol' => '4'], 3);
        W::put(149, '6', 352, ['sp' => 'SP-3', 'status' => 'ok', 'vol' => '5'], 2);
        W::put(149, '1', 351, ['sp' => 'SP-9', 'status' => 'ok', 'vol' => '1'], 4);
        W::$user = 'clerk';
        W::$rights[149]['clerk'] = may(['spec' => '1']);
        $_SESSION = [];
    };
    $asks = function (array $vals, $event = 351, $inst = 1, $field = 'r', $form = 'result') {
        $out = [];
        foreach ($vals as $v) $out[$v] = say(W::ask($field, (is_array($v) ? $v : [$field => $v]), '1', $form, $event, $inst));
        return $out;
    };
    foreach (['off', 'fake'] as $index) {
        $rep(['in' => '[sp]']); W::$index = $index;
        t("repeat: every instance and event is searched (index $index)", 'P5', 'ajax',
            ['SP-1' => 'found record 5', 'SP-2' => 'found record 5', 'SP-3' => 'found record 6', 'SP-9' => 'found record 1', 'SP-4' => 'not-found'], $asks(['SP-1', 'SP-2', 'SP-3', 'SP-9', 'SP-4']));
        $rep(['in' => '[sp]', 'where' => "[status]='ok'"]); W::$index = $index;
        t("repeat: \"where\" reads the instance that holds the value (index $index, docs 2665)", 'P5', 'ajax', ['SP-1' => 'found record 5', 'SP-2' => 'not-found', 'SP-3' => 'found record 6'], $asks(['SP-1', 'SP-2', 'SP-3']));
        $rep(['in' => '[sp]', 'where' => "[vol]='3' and [status]='ok'"]); W::$index = $index;
        t("repeat: two instances do not add up to one that passes (index $index)", 'P5', 'ajax', ['SP-1' => 'not-found'], $asks(['SP-1']));
        $rep(['in' => '[sp]', 'event' => 'visit_2_arm_1']); W::$index = $index;
        t("event: only the event named is searched (index $index)", 'P5', 'ajax', ['SP-1' => 'not-found', 'SP-3' => 'found record 6'], $asks(['SP-1', 'SP-3']));
        $rep(['in' => '[sp]', 'scope' => 'event']); W::$index = $index;
        t("event: \"scope\":\"event\" from visit 1 (index $index)", 'P5', 'ajax', ['SP-1' => 'found record 5', 'SP-3' => 'not-found'], $asks(['SP-1', 'SP-3']));
        t("event: \"scope\":\"event\" from visit 2, instance 3 (index $index)", 'P5', 'ajax', ['SP-1' => 'not-found', 'SP-3' => 'found record 6'], $asks(['SP-1', 'SP-3'], 352, 3));
        $rep(['in' => '[sp]', 'where' => "[status]='ok'", 'return' => ['vol' => '[c_vol]', 'record' => '[c_rec]']]); W::$index = $index;
        t("repeat: the values copied are those of the instance that passes \"where\" (index $index)", 'P5', 'ajax', ['SP-1' => 'found record 5 values {"c_vol":"9","c_rec":"5"}'], $asks(['SP-1']));
        W::save('1', 'result', ['r' => 'SP-1'], 352, 3);
        t("repeat: ...and are written into this event and instance (index $index)", 'P5', 'save', ['9', '', ''], [W::val(149, '1', 352, 'c_vol', 3), W::val(149, '1', 352, 'c_vol', 1), W::val(149, '1', 351, 'c_vol')]);
        $rep(['in' => '[sp]']); W::$index = $index;
        W::put(149, '1', 351, ['sp' => 'SP-5'], 2);
        t("repeat: on one form, another instance of this record counts, this one does not (index $index, docs 2835)", 'P5', 'ajax', ['SP-9' => 'found record 1', 'SP-5' => 'not-found'],
            ['SP-9' => say(W::ask('self', ['self' => 'SP-9', 'sp' => 'SP-6'], '1', 'spec', 351, 2)), 'SP-5' => say(W::ask('self', ['self' => 'SP-5', 'sp' => 'SP-6'], '1', 'spec', 351, 2))]);
        t("repeat: ...and what this one holds now counts (index $index)", 'P5', 'ajax', 'found', say(W::ask('self', ['self' => 'SP-6', 'sp' => 'sp-6'], '1', 'spec', 351, 2)));
    }
    $rep(['in' => '[sp]', 'event' => 'visit_1_arm_1', 'match' => ['site' => '[r_site]']]);
    t('match: a field of a form that does not repeat, from a repeat instance', 'P5', 'ajax', ['found record 5', 'not-found', 'unknown: [r_site] is blank, so there is nothing to match against yet'],
        [say(W::ask('r', ['r' => 'SP-1', 'r_site' => 'a'], '1', 'result')), say(W::ask('r', ['r' => 'SP-1', 'r_site' => 'B'], '1', 'result')), say(W::ask('r', ['r' => 'SP-1', 'r_site' => ''], '1', 'result'))]);
}

if (part('conditions and branches')) {
    $branch = function ($rights = null) {
        W::reset();
        W::$p[149] = project(['record_id' => fld('enrol'), 'a' => fld('enrol'), 'b' => fld('private'), 'hiv' => fld('private'),
            'kind' => fld('result'), 'kind2' => fld('result'),
            'r' => fld('result', '@UVEXISTS={"in":"[a]","when":"[kind]=\'a\'","message":"not in A"} @UVEXISTS={"in":"[b]","when":"[kind]=\'b\'","message":"not in B"}'),
            'p' => fld('result', '@UVEXISTS={"in":"[a]","when":"[hiv]=\'1\'"}'),
            'h' => fld('result', '@UVEXISTS={"in":"[a]","when":"[hiv]=\'1\' and [kind]=\'x\'","message":"secret one"} @UVEXISTS={"in":"[a]","when":"[hiv]<>\'1\'","message":"secret two"}')]);
        W::put(149, '5', 351, ['record_id' => '5', 'a' => 'V', 'b' => 'W']);
        W::put(149, '1', 351, ['record_id' => '1', 'hiv' => '1']);
        W::put(149, '2', 351, ['record_id' => '2', 'hiv' => '2']);
        W::$user = 'clerk';
        W::$rights[149]['clerk'] = $rights ?? may();
        $_SESSION = [];
    };
    $c = function ($f, $v, array $cond, $rec = '1') { return say(W::ask($f, [$f => $v], $rec, 'result', 351, 1, null, ['cond' => $cond])); };
    $branch();
    t('when: the branch the page shows is the one asked', 'P5', 'ajax', ['found record 5', 'not-found', 'found record 5', 'error: not a checkable field'],
        [$c('r', 'V', ['kind' => 'a']), $c('r', 'V', ['kind' => 'b']), $c('r', 'W', ['kind' => 'b']), $c('r', 'V', ['kind' => 'z'])]);
    $branch(may(['private' => '0']));
    t('when: a person barred from the form "b" is on gets the branch over "a" answered and the other refused', 'P11', 'ajax', ['found record 5', BARRED],
        [$c('r', 'V', ['kind' => 'a']), $c('r', 'W', ['kind' => 'b'])]);
    // Records 1 and 2 differ only in [hiv], on a form this person may not open. A comparison of it with a
    // literal reaches the page as true or false (README 749), and as nothing else: no value sent by hand counts for it.
    $branch(may(['private' => '0']));
    foreach (['1', '2'] as $rec) {
        t("when: a value sent by hand for a field of another form does not choose the branch, record $rec", 'P11', 'ajax',
            [$c('p', 'V', [], $rec), $c('h', 'V', ['kind' => 'x'], $rec)],
            [$c('p', 'V', ['hiv' => $rec === '1' ? '2' : '1'], $rec), $c('h', 'V', ['kind' => 'x', 'hiv' => $rec === '1' ? '2' : '1'], $rec)]);
    }
    $cfg = W::config(W::page('1', 'result'));
    $asts = array_map(function ($r) { return $r['whenAst'] ?? null; }, array_filter($cfg['rules'], function ($r) { return $r['fields'] === ['p']; }));
    t('when: the page gets the answer of the comparison, never the value (README 749)', 'P11', 'page', [['const', true]], array_values($asts));
}

if (part('what the page holds')) {
    study();
    W::$user = 'clerk';
    W::$rights[149]['clerk'] = may(['private' => '0']);
    $html = W::page('1', 'result');
    t('page: neither the fields searched nor "match", "where" or copied fields are named (docs 2794)', 'P11', 'page', [false, false, false, false],
        array_map(function ($n) use ($html) { return (bool) preg_match('/\b' . $n . '\b/', $html); }, ['spec', 'hiv', 'dob', 'sex']));
    t('page: no saved value of another record is in it', 'P11', 'page', false, (bool) preg_match('/S-[1-4]|199[1-4]-/', $html));
    study();
    W::$p[149]['dict']['r_plain']['field_annotation'] = '@UVEXISTS={"in":"[spec]","message":"<img src=x onerror=alert(1)></script><script>alert(2)</script>"}';
    W::$user = 'clerk'; W::$rights[149]['clerk'] = may();
    $html = W::page('1', 'result');
    t('xss: a message cannot end the script element', 'P5', 'page', false, strpos($html, '</script><script>alert(2)') !== false);
    study();
    W::$p[149]['dict']['r_plain']['field_label'] = '<script>alert(1)</script>Spec <b>id</b>';
    W::$user = 'clerk'; W::$rights[149]['clerk'] = may(); $_SESSION = [];
    W::put(149, '<b>9', 351, ['record_id' => '<b>9']);
    W::save('<b>9', 'result', ['r_plain' => 'zz']);
    ob_start(); W::module()->redcap_every_page_top(149); $raw = ob_get_clean();
    t('xss: the notice escapes the record and the label', 'P5', 'page', [false, false, true], [strpos($raw, '<script>') !== false, strpos($raw, '<b>9') !== false, strpos($raw, '&lt;b&gt;9') !== false]);
}

if (part('surveys')) {
    $sv = function (array $rule, $ident = '', $more = []) {
        W::reset();
        W::$admins = ['admin'];
        W::$p[149] = project(['record_id' => fld('enrol'), 'code' => fld('enrol', '', '', 'text', '', $ident), 'st' => fld('enrol'),
            'r' => fld('result', '@UVEXISTS=' . json_encode($rule, JSON_UNESCAPED_SLASHES)), 'other' => fld('lab')] + $more);
        foreach ([['5', 'K-1', 'ok', 7], ['6', 'K-2', 'no', 8], ['1', '', '', null]] as list($r, $c, $s, $g)) {
            W::put(149, $r, 351, ['record_id' => $r, 'code' => $c, 'st' => $s]);
            W::group(149, $r, $g);
        }
        $_SESSION = [];
    };
    $survey = function ($v, $form = 'result', $rec = '1') { return W::ask('r', ['r' => $v], $rec, $form, 351, 1, 'hash1', [], null); };
    $sv(['in' => '[code]']);
    t('survey: a rule without "surveys" is refused', 'P16', 'survey', 'error: not enabled on surveys', say($survey('K-1')));
    $sv(['in' => '[code]', 'surveys' => true]);
    t('survey: found and not found, no record named (docs 2843)', 'P16', 'survey', [['state' => 'found', 'record' => null], ['state' => 'not-found', 'record' => null]], [$survey('k-1'), $survey('K-9')]);
    t('survey: a field of another instrument gets no answer', 'P16', 'survey', 'error: not enabled on surveys', say($survey('K-1', 'lab')));
    $sv(['in' => '[code]', 'surveys' => true, 'where' => "[st]='ok'"]);
    t('survey: a value that fails "where" reads as any other that is not found', 'P16', 'survey', $survey('K-9'), $survey('K-2'));
    $sv(['in' => '[code]', 'surveys' => true], 'y');
    t('survey: an Identifier is refused', 'P16', 'survey', 'error: not enabled on surveys', say($survey('K-1')));
    W::save('1', 'result', ['r' => 'K-9'], 351, 1, 'hash1');
    W::$user = 'clerk'; W::$rights[149]['clerk'] = may();
    t('survey: a respondent\'s save leaves no notice', 'P16', 'survey', '', W::notice());
    $sv(['in' => '[code]', 'surveys' => true]);
    $html = W::page('1', 'result', 351, 1, 'hash1');
    t('survey: the page names no searched field', 'P16', 'survey', [false, true], [(bool) preg_match('/\bcode\b|K-1/', $html), strpos($html, 'existsSurveys') !== false]);
    W::save('1', 'result', ['r' => 'K-9'], 351, 1, 'hash1');
    t('survey: the audit logs what the respondent saved', 'P16', 'audit', ['not-found'], array_column(W::logged('invalid-id-saved'), 'reason'));
    // An administrator, then a clerk, signed in in the browser that opens the survey.
    foreach ([['administrator', 'admin', null], ['clerk barred from the searched form', 'clerk', may(['enrol' => '0'])]] as list($n, $u, $r)) {
        $sv(['in' => '[code]', 'surveys' => true]);
        W::$user = $u;
        if ($r) W::$rights[149][$u] = $r;
        $a = W::ask('r', ['r' => 'K-1'], '1', 'result', 351, 1, 'hash1');
        t("survey: $n signed in in the same browser gets no record and no reason", 'P16', 'survey', [null, null], [$a['record'] ?? null, $a['why'] ?? null]);
    }
    // The survey limit: 30 a minute in one session, then nothing is said and nothing is held.
    $sv(['in' => '[code]', 'surveys' => true]);
    $n = 0;
    for ($i = 0; $i < 40; $i++) if (!isset($survey('K-' . $i)['error'])) $n++;
    t('survey: 30 questions a minute in one session', 'P16', 'survey', 30, $n);
    // "return" is never for a survey.
    $sv(['in' => '[code]', 'return' => ['st' => '[c]']], '', ['c' => fld('result', '@READONLY')]);
    W::put(149, '1', 351, ['c' => 'old']);
    W::save('1', 'result', ['r' => 'K-1'], 351, 1, 'hash1');
    t('survey: a respondent\'s save neither fills nor empties (docs 2469)', 'P16', 'save', 'old', W::val(149, '1', 351, 'c'));
    t('survey: ...and its page gets no value', 'P16', 'survey', false, isset($survey('K-1')['values']));
}

if (part('saves without a page')) {
    foreach ([['no user (a job, the API)', null, 'old'], ['a person (an import REDCap runs the hook for)', 'clerk', '1992-02-02']] as list($n, $u, $want)) {
        study();
        W::group(149, '1', null);
        W::$user = $u;
        W::$rights[149]['clerk'] = may();
        $_SESSION = [];
        W::put(149, '1', 351, ['r_ret' => 'S-2', 'got_dob' => 'old']);
        W::module()->redcap_save_record(149, '1', 'result', 351, null, null, null, 1);
        t("import: $n: the copied value (docs 2469)", 'P17', 'import', $want, W::val(149, '1', 351, 'got_dob'));
        W::put(149, '1', 351, ['r_plain' => 'S-9']);
        W::forget();
        W::module()->redcap_save_record(149, '1', 'result', 351, null, null, null, 1);
        t("import: $n: a value saved nowhere is logged", 'P17', 'audit', ['not-found'], array_column(W::logged('invalid-id-saved'), 'reason'));
        W::put(149, '1', 351, ['r_ret' => '']);
        W::module()->redcap_save_record(149, '1', 'result', 351, null, null, null, 1);
        t("import: $n: a blank value empties the copied field", 'P17', 'import', '', W::val(149, '1', 351, 'got_dob'));
    }
}

if (part('the limit of 120 questions a minute')) {
    study();
    W::$user = 'clerk';
    W::$rights[149]['clerk'] = may();
    $_SESSION = [];
    for ($i = 0; $i < 120; $i++) W::ask('r_plain', ['r_plain' => 'Q-' . $i], '1', 'result');
    t('limit: question 121 is not answered, and staff see why', 'P5', 'ajax', 'unknown: too many checks in the last minute', say(W::ask('r_plain', ['r_plain' => 'S-2'], '1', 'result')));
    t('limit: a question asked before is answered still', 'P5', 'ajax', 'not-found', say(W::ask('r_plain', ['r_plain' => 'Q-5'], '1', 'result')));
    W::save('1', 'result', ['r_plain' => 'S-9']);
    t('limit: the audit checks the save all the same', 'P5', 'audit', ['not-found'], array_column(W::logged('invalid-id-saved'), 'reason'));
    W::$system['lookup-new-values-per-minute'] = '3';
    $_SESSION = [];
    $n = 0;
    for ($i = 0; $i < 6; $i++) if (W::ask('r_plain', ['r_plain' => 'Z-' . $i], '1', 'result')['state'] !== 'unknown') $n++;
    t('limit: the Control Center setting counts', 'P1', 'ajax', 3, $n);
}

if (part('a lookup in another project')) {
    /** 149 asks, 412 answers: $row changes the agreement, $b the project, $rb the clerk's rights there. */
    $cross = function (array $rule = [], array $row = [], array $b = [], $rb = 'full', $ident = '', $sys = '1') {
        W::reset();
        W::$admins = ['admin'];
        W::$system['exists-system-cross-project'] = $sys;
        W::$p[149] = project(['record_id' => fld('enrol'), 'site' => fld('lab'),
            'r' => fld('result', '@UVEXISTS=' . json_encode($rule + ['in' => '[spec]', 'project' => 412], JSON_UNESCAPED_SLASHES)),
            'c' => fld('result', '@READONLY')]);
        W::$p[412] = $b + project(['lab_id' => fld('reg'), 'spec' => fld('reg', '', '', 'text', '', $ident), 'st' => fld('qc'), 'res' => fld('qc')],
            ['events' => [900 => 'event_1_arm_1'], 'groups' => [70 => 'east', 80 => 'west'],
             'sub' => ['exists-consumers' => [$row + ['exists-consumer-project' => '149', 'exists-consumer-targets' => 'spec, st', 'exists-consumer-returns' => 'res', 'exists-consumer-mode' => 'rights', 'exists-consumer-surveys' => false]]]]);
        foreach ([['L1', 'SP-1', 'ok', 'secret-1', 70], ['L2', 'SP-2', 'no', 'secret-2', 80]] as list($r, $s, $st, $res, $g)) {
            W::put(412, $r, 900, ['lab_id' => $r, 'spec' => $s, 'st' => $st, 'res' => $res]);
            W::group(412, $r, $g);
        }
        W::put(149, '1', 351, ['record_id' => '1']);
        W::$user = 'clerk';
        W::$rights[149]['clerk'] = may();
        if ($rb === 'full') $rb = ['forms' => ['reg' => '1', 'qc' => '1'], 'group_id' => null, 'expiration' => ''];
        if ($rb !== null) W::$rights[412]['clerk'] = $rb;
        $_SESSION = [];
    };
    $three = function () { return array_map(function ($v) { return say(W::ask('r', ['r' => $v], '1', 'result')); }, ['SP-1', 'SP-2', 'SP-9']); };
    $same = function ($x) { return [$x, $x, $x]; };
    $NO = 'unknown: the other project does not answer this lookup';
    $NORIGHTS = 'unknown: you do not have rights in the project this lookup searches';
    $NOFORM = 'unknown: you do not have access to every form this lookup reads in the other project';
    $rb = function (array $f = [], $g = null, $exp = '') { return ['forms' => $f + ['reg' => '1', 'qc' => '1'], 'group_id' => $g, 'expiration' => $exp]; };
    foreach (['off', 'fake'] as $index) {
        $go = function ($case, $p, $want, ...$a) use ($cross, $three, $index) {
            $cross(...$a);
            W::$index = $index;
            t("other project: $case (index $index)", $p, 'ajax', $want, $three());
        };
        $go('rights there in full: found, no record named (docs 2888)', 'P5', ['found', 'found', 'not-found']);
        $go('no rights there', 'P5', $same($NORIGHTS), [], [], [], null);
        $go('rights there that have expired', 'P15', $same($NORIGHTS), [], [], [], $rb([], null, '2020-01-01'));
        $go('rights there that end today', 'P15', $same($NORIGHTS), [], [], [], $rb([], null, date('Y-m-d')));
        $go('no right to the searched form there', 'P11', $same($NOFORM), [], [], [], $rb(['reg' => '0']));
        $go('no right to the searched form there, level 128', 'P12', $same($NOFORM), [], [], [], $rb(['reg' => '128', 'qc' => '130']));
        $go('read only on the searched form there, level 129', 'P12', ['found', 'found', 'not-found'], [], [], [], $rb(['reg' => '129', 'qc' => '130']));
        $go('no right there to the form "where" reads', 'P11', $same($NOFORM), ['where' => "[st]='ok'"], [], [], $rb(['qc' => '0']));
        $go('"where" there', 'P5', ['found', 'not-found', 'not-found'], ['where' => "[st]='ok'"]);
        $go('in a group there: answered from that group only (docs 2358)', 'P6', ['found', 'not-found', 'not-found'], [], [], [], $rb([], 70));
        $go('the module switched off there', 'P19', $same('error: not a checkable field'), [], [], ['module' => false]);
        $go('the project deleted', 'P19', $same('error: not a checkable field'), [], [], ['deleted' => '2026-01-01 00:00:00']);
        $go('a field the agreement does not list', 'P5', $same('error: not a checkable field'), [], ['exists-consumer-targets' => 'st']);
        $go('the agreement names another project', 'P5', $same('error: not a checkable field'), [], ['exists-consumer-project' => '150']);
        $go('the server switch is off', 'P5', $same('error: not a checkable field'), [], [], [], 'full', '', '');
        $go('"Any signed-in user": a person with no rights there', 'P5', ['found', 'found', 'not-found'], [], ['exists-consumer-mode' => 'answer', 'exists-consumer-returns' => ''], [], null);
        $go('"Any signed-in user": the searched field is an Identifier', 'P5', $same('error: not a checkable field'), [], ['exists-consumer-mode' => 'answer', 'exists-consumer-returns' => ''], [], null, 'y');
        $go('"return" with rights', 'P5', ['found values {"c":"secret-1"}', 'found values {"c":"secret-2"}', 'not-found'], ['return' => ['res' => '[c]']]);
        $go('"return" without the form of the copied field there', 'P11', $same($NOFORM), ['return' => ['res' => '[c]']], [], [], $rb(['qc' => '0']));
        $go('"return" in a group there', 'P6', ['found values {"c":"secret-1"}', 'not-found', 'not-found'], ['return' => ['res' => '[c]']], [], [], $rb([], 70));
        $go('"return" of a field the agreement does not let out', 'P5', $same('error: not a checkable field'), ['return' => ['st' => '[c]']]);
    }
    $cross();
    W::$user = 'admin';
    t('other project: an administrator with no rights row there', 'P1', 'ajax', ['found', 'found', 'not-found'], $three());
    // The refusal text of the page is one for every reason.
    $cfgErr = function () {
        $c = W::config(W::page('1', 'result'));
        foreach ($c['rules'] ?? [] as $r) if (in_array('r', $r['fields'] ?? [], true)) return $r['configError'] ?? ($r['configErrorOverride'] ?? 'none');
        return json_encode($c['configErrors'] ?? $c);
    };
    $errs = [];
    foreach ([['module off', [], [], ['module' => false]], ['deleted', [], [], ['deleted' => '2026-01-01']], ['field not listed', [], ['exists-consumer-targets' => 'st']], ['not listed', [], ['exists-consumer-project' => '150']]] as $x) {
        $n = array_shift($x); $cross(...$x); $errs[$n] = $cfgErr();
    }
    $cross(); unset(W::$p[412]); $errs['no such project'] = $cfgErr();
    t('other project: one setup error for every reason (docs 2879)', 'P5', 'page', 1, count(array_unique($errs)), 'tests/rights_exists_php.php: ' . reset($errs));
    // The save.
    $cross(['return' => ['res' => '[c]']]);
    W::save('1', 'result', ['r' => 'SP-1']);
    t('other project: the save writes the copied value', 'P5', 'save', 'secret-1', W::val(149, '1', 351, 'c'));
    foreach ([['P5', 'no rights there', null], ['P11', 'no right to the copied form there', $rb(['qc' => '0'])], ['P15', 'expired rights there', $rb([], null, '2020-01-01')]] as list($p, $n, $r)) {
        $cross(['return' => ['res' => '[c]']], [], [], $r);
        W::put(149, '1', 351, ['c' => 'old']);
        W::save('1', 'result', ['r' => 'SP-1']);
        t("other project: $n: the save copies nothing", $p, 'save', 'old', W::val(149, '1', 351, 'c'));
        t("other project: $n: the notice says nothing", $p, 'page', '', W::notice());
    }
    $cross([], [], [], $rb([], 70));
    W::save('1', 'result', ['r' => 'SP-2']);
    t('other project: a saver in a group there logs no false violation (docs 2934)', 'P6', 'audit', [[], 1], [W::logged('invalid-id-saved'), count(W::logged('uvalidate-unconfigurable'))]);
    $cross();
    W::ask('r', ['r' => 'SP-1'], '1', 'result');
    $l = W::logged('uv-exists-probe');
    t('other project: each lookup leaves one line there, with no value in clear (docs 2892)', 'P5', 'audit', [1, false], [count($l), strpos(json_encode($l), 'SP-1') !== false]);
    $n = 0;
    $cross();
    for ($i = 0; $i < 40; $i++) if (W::ask('r', ['r' => 'Z' . $i], '1', 'result')['state'] === 'not-found') $n++;
    t('other project: 30 lookups a minute in one session (docs 2915)', 'P5', 'ajax', 30, $n);
    $cross();
    for ($i = 0, $n = 0; $i < 40; $i++) if (W::ask('r', ['r' => 'SP-1'], '1', 'result')['state'] === 'found') $n++;
    t('other project: the same question asked 40 times counts every time (docs 2915)', 'P5', 'ajax', 30, $n);
}

if (part('project states and what cannot be read')) {
    foreach ([0 => 'development', 1 => 'production', 2 => 'analysis'] as $st => $n) {
        study(); W::$p[149]['state'] = $st; W::$user = 'clerk'; W::$rights[149]['clerk'] = may();
        t("status: $n: the lookup answers", 'P19', 'ajax', 'found record 2', say(W::ask('r_plain', ['r_plain' => 'S-2'], '1', 'result')));
    }
    study(); W::$user = 'clerk'; W::$rights[149]['clerk'] = may(); W::$rightsThrow = true;
    t('unread: rights that throw bar the lookup', 'P15', 'ajax', 'unknown: your rights to the forms this lookup reads could not be read just now', say(W::ask('r_plain', ['r_plain' => 'S-2'], '1', 'result')));
    study(); W::$user = 'clerk'; W::$rights[149]['clerk'] = may([], null, ['expiration' => '2020-01-01']);
    t('expired: a person whose rights in this project have ended is not answered', 'P15', 'ajax', BARRED, say(W::ask('r_plain', ['r_plain' => 'S-2'], '1', 'result')));
    study(); W::$user = 'clerk'; W::$rights[149]['clerk'] = may(['enrol' => '7']);
    t('unknown level: refused, and told that the module must be updated', 'P12', 'ajax', 'unknown: this module cannot read form rights as this version of REDCap writes them; please tell your REDCap administrator', say(W::ask('r_plain', ['r_plain' => 'S-2'], '1', 'result')));
    // The data table cannot be read: getData answers instead, confined or not.
    foreach ([[null, false, 'P5'], [7, false, 'P6'], [7, true, 'P6']] as list($g, $confine, $p)) {
        study(); W::$noTable = true; W::$confine = $confine; W::$user = 'clerk'; W::$rights[149]['clerk'] = may([], $g);
        $want = $confine ? ['found record 3', 'unknown: a value saved in another Data Access Group may not be visible from yours', 'unknown: a value saved in another Data Access Group may not be visible from yours']
            : [$g ? 'found record 3' : 'found record 3', $g ? 'found' : 'found record 2', 'not-found'];
        t('no data table: ' . ($g ? 'a person in a group' : 'a person in no group') . ($confine ? ', reads confined' : '') . ' (docs 2823)', $p, 'ajax', $want,
            array_map(function ($v) { return say(W::ask('r_plain', ['r_plain' => $v], '1', 'result')); }, ['S-3', 'S-2', 'S-9']));
    }
}

if (part('locks')) {
    // Two forms copy from the same "match" field; one of them is locked.
    foreach ([['no form locked', [], ['1992-02-02', '1992-02-02']], ['one form locked', ['149|1|351|result|1'], ['old', '1992-02-02']]] as list($n, $lf, $want)) {
        study();
        W::$p[149]['dict'] = dict(W::$p[149]['dict'] + ['q_mret' => fld('result2', '@UVEXISTS={"in":"[spec]","match":{"sex":"[r_sex]"},"return":{"dob":"[q_got]"}}'), 'q_got' => fld('result2', '@READONLY', 'date_ymd')]);
        W::group(149, '1', null); W::group(149, '2', null);
        W::$user = 'clerk'; W::$rights[149]['clerk'] = may(['result2' => '1']);
        W::put(149, '1', 351, ['r_mret' => 'S-2', 'got_m' => 'old', 'q_mret' => 'S-2', 'q_got' => 'old', 'r_sex' => '2']);
        W::$locked = $lf;
        W::save('1', 'lab', ['r_sex' => '2']);
        t("lock: two forms are filled by one save, $n: the other one is written", 'P14', 'save', $want, [W::val(149, '1', 351, 'got_m'), W::val(149, '1', 351, 'q_got')]);
    }
    // EXISTS-5: what is written, what is not, and what the log says of it.
    $two = function (array $more = []) {
        study();
        W::$p[149]['dict'] = dict(W::$p[149]['dict'] + ['q_mret' => fld('result2', '@UVEXISTS={"in":"[spec]","match":{"sex":"[r_sex]"},"return":{"dob":"[q_got]"}}'), 'q_got' => fld('result2', '@READONLY', 'date_ymd')]);
        W::group(149, '1', null); W::group(149, '2', null);
        W::$user = 'clerk'; W::$rights[149]['clerk'] = may(['result2' => '1']);
        W::put(149, '1', 351, ['r_mret' => 'S-2', 'got_m' => 'old', 'q_mret' => 'S-2', 'q_got' => 'old', 'r_sex' => '2']);
    };
    $two(); W::$locked = ['149|1|351|result|1'];
    W::save('1', 'lab', ['r_sex' => '2']);
    $n = W::logged('uvalidate-not-evaluated');
    t('lock: the log names the record, the field and the locked form, once', 'P14', 'save', [1, '1', 'r_mret', 'result', true, 0],
        [count($n), $n[0]['record'] ?? null, $n[0]['field'] ?? null, $n[0]['instrument'] ?? null, strpos($n[0]['why'] ?? '', 'the form "result" is locked') === 0, count(W::logged('uvalidate-audit-error'))]);
    t('lock: one call writes what is not locked, and no call is refused', 'P14', 'save', 1, count(W::$saves));
    $two(); W::$refused = ['q_got' => 'This value is refused.'];
    W::save('1', 'lab', ['r_sex' => '2']);
    t('refused: a field REDCap refuses for another reason keeps no other form from being written', 'P5', 'save', ['1992-02-02', 'old', 1],
        [W::val(149, '1', 351, 'got_m'), W::val(149, '1', 351, 'q_got'), count(W::logged('uvalidate-audit-error'))]);
    study();
    W::$p[149]['repeats'] = [351 => ['result' => '']];
    W::group(149, '1', null); W::group(149, '2', null);
    W::$user = 'clerk'; W::$rights[149]['clerk'] = may();
    foreach (range(1, 9) as $i) W::put(149, '1', 351, ['r_mret' => 'S-2', 'got_m' => 'old'], $i);
    W::$locked = ['149|1|351|result|4'];
    W::save('1', 'lab', ['r_sex' => '2']);
    t('lock: one locked instance of nine keeps its value, the other eight are written in one call', 'P14', 'save', [array_merge(array_fill(0, 3, '1992-02-02'), ['old'], array_fill(0, 5, '1992-02-02')), 1],
        [array_map(function ($i) { return W::val(149, '1', 351, 'got_m', $i); }, range(1, 9)), count(W::$saves)]);
    foreach ([['nothing locked', [], [], '1992-02-02', 'page fills'], ['the form is locked', ['149|1|351|result|1'], [], 'old', 'page read only'], ['the record is locked', [], ['149|1'], 'old', 'page read only']] as list($n, $lf, $lr, $want, $pg)) {
        study();
        W::group(149, '1', null); W::group(149, '2', null);
        W::$user = 'clerk'; W::$rights[149]['clerk'] = may();
        W::put(149, '1', 351, ['r_mret' => 'S-2', 'got_m' => 'old', 'r_sex' => '2']);
        W::$locked = $lf; W::$lockedRecords = $lr;
        $cfg = W::config(W::page('1', 'result'));
        t("lock: $n: the page (docs 2423)", 'P14', 'page', $pg, !empty($cfg['formReadOnly']) ? 'page read only' : 'page fills');
        W::save('1', 'lab', ['r_sex' => '2']);
        t("lock: $n: a save of the \"match\" form leaves a locked form as it is", 'P14', 'save', $want, W::val(149, '1', 351, 'got_m'));
        t("lock: $n: the module asks REDCap to write only what is open", 'P14', 'save', $want === 'old' ? 0 : 1, count(W::$saves));
    }
}

if (part('record names and new records')) {
    foreach (['a b', "O'Neil \"x\"", 'Ndé-é', str_repeat('R', 100), '12-0001', '<b>1</b>', '0', 'ABC%', 'a_b', 'x\\y'] as $name) foreach (['off', 'fake'] as $index) {
        study(); W::$index = $index; W::$user = 'clerk'; W::$rights[149]['clerk'] = may();
        W::put(149, $name, 351, ['record_id' => $name, 'spec' => 'N-1', 'dob' => '2000-02-29']);
        W::put(149, '1', 351, ['r_ret' => '']);
        t("name: the record \"$name\" is found by its value and named (index $index)", 'P5', 'ajax', "found record $name values {\"got_dob\":\"2000-02-29\"}", say(W::ask('r_ret', ['r_ret' => 'N-1'], '1', 'result')));
        W::save($name, 'result', ['r_plain' => 'S-9', 'r_ret' => 'S-3']);
        t("name: a save of the record \"$name\" is audited and filled (index $index)", 'P5', 'audit', ['not-found', '1993-03-03'], [W::logged('invalid-id-saved')[0]['reason'] ?? null, W::val(149, $name, 351, 'got_dob')]);
    }
    // A record not saved yet: the ID on the page is REDCap's guess.
    study(); W::$user = 'clerk'; W::$rights[149]['clerk'] = may([], 7);
    t('new: a person in a group on a record not saved yet', 'P6', 'ajax', ['found record 3', 'found', 'not-found'], array_map(function ($v) { return say(W::ask('r_plain', ['r_plain' => $v], '99', 'result', 351, 1, null, ['newRecord' => true], null)); }, ['S-3', 'S-2', 'S-9']));
    study(); W::$user = 'clerk'; W::$rights[149]['clerk'] = may([], 7);
    t('new: the guessed ID was taken by another group meanwhile: its values are not read', 'P6', 'ajax', 'found', say(W::ask('r_plain', ['r_plain' => 'S-2'], '2', 'result', 351, 1, null, ['newRecord' => true], null)));
    study(); W::$user = 'clerk'; W::$rights[149]['clerk'] = may([], 7);
    t('new: a flag set by hand on a record of another group tells nothing of it', 'P10', 'ajax', 'unknown: [r_sex] is blank, so there is nothing to match against yet', say(W::ask('r_match', ['r_match' => 'S-3'], '2', 'result', 351, 1, null, ['newRecord' => true])));
}

if (part('double data entry')) {
    // REDCap keeps the two entries of record 5 as "5--1" and "5--2" until they are merged.
    $dde = function ($n) {
        study();
        W::$p[149]['dict'] = dict(W::$p[149]['dict'] + ['r_rec' => fld('result', '@UVEXISTS=record')]);
        foreach (['5--1', '5--2'] as $r) W::put(149, $r, 351, ['record_id' => $r, 'spec' => 'D-5']);
        W::put(149, '6--1', 351, ['record_id' => '6--1', 'spec' => 'D-6']);
        W::put(149, '7--' . $n, 351, ['record_id' => '7--' . $n]);
        W::$user = 'clerk';
        W::$rights[149]['clerk'] = may([], null, ['double_data' => (string) $n]);
    };
    foreach ([1, 2] as $n) {
        $dde($n);
        t("double entry: person $n looks up a value that both entries of another record hold", 'P18', 'ajax', true, strpos(say(W::ask('r_plain', ['r_plain' => 'D-5'], "7--$n", 'result')), 'found') === 0);
        t("double entry: person $n looks up record 5, entered twice and not merged: not found until it is (docs, Double Data Entry)", 'P18', 'ajax', 'not-found', say(W::ask('r_rec', ['r_rec' => '5'], "7--$n", 'result')));
    }
    $dde(2);
    W::put(149, '5', 351, ['record_id' => '5', 'spec' => 'D-5']);
    t('double entry: once merged, record 5 is found', 'P18', 'ajax', 'found', say(W::ask('r_rec', ['r_rec' => '5'], '7--2', 'result')));
}

if (part('messages in two languages')) {
    foreach (['fr' => 'Pas trouvé', 'en' => 'Not there'] as $lang => $want) {
        study();
        W::$p[149]['dict']['r_plain']['field_annotation'] = '@UVEXISTS={"in":"[spec]","message":{"en":"Not there","fr":"Pas trouvé"}}';
        W::$user = 'clerk'; W::$rights[149]['clerk'] = may();
        $cfg = W::config(W::page('1', 'result'));
        $r = array_values(array_filter($cfg['rules'], function ($r) { return $r['fields'] === ['r_plain']; }))[0] ?? [];
        t("language: the page holds the message in $lang", 'P5', 'page', true, strpos(json_encode($r, JSON_UNESCAPED_UNICODE), $want) !== false);
    }
}

if (part('thirty lookups on one form')) {
    W::reset();
    $d = ['record_id' => fld('enrol'), 'spec' => fld('enrol')];
    for ($i = 0; $i < 30; $i++) $d['m_' . $i] = fld('many', '@UVEXISTS={"in":"[spec]"}');
    W::$p[149] = project($d);
    W::put(149, '5', 351, ['record_id' => '5', 'spec' => 'S-5']);
    W::put(149, '1', 351, ['record_id' => '1']);
    W::$user = 'clerk'; W::$rights[149]['clerk'] = may(['many' => '1']);
    $_SESSION = [];
    $batch = function ($k, $n) {
        $items = [];
        for ($i = 0; $i < $n; $i++) $items[] = ['action' => 'exists-check', 'payload' => ['field' => 'm_' . $i, 'values' => ['m_' . $i => $i === 0 ? 'S-5' : "V$k-$i"]]];
        return W::module()->redcap_module_ajax('lookup-batch', ['items' => $items], 149, '1', 'many', 351, 1, null, null, null, '', '', 'clerk', null);
    };
    $states = function ($a) { return array_count_values(array_map(function ($x) { return say($x); }, $a['answers'] ?? [['error' => $a['error'] ?? '?']])); };
    t('many: 30 lookups in one request', 'P5', 'ajax', ['found record 5' => 1, 'not-found' => 29], $states($batch(1, 30)));
    $batch(2, 30); $batch(3, 30);
    t('many: the fourth form of the minute is answered', 'P5', 'ajax', ['found record 5' => 1, 'not-found' => 29], $states($batch(4, 30)));
    t('many: the fifth reads "too many checks in the last minute" for 26 of them', 'P5', 'ajax', ['found record 5' => 1, 'not-found' => 3, 'unknown: too many checks in the last minute' => 26], $states($batch(5, 30)));
}

if (part('entries that disagree, in several groups')) {
    $mix = function ($group, $confine) use ($T, $R) {
        copies(['x' => $T()], ['x' => $R()]);
        foreach ([['5', 'NORTH-A', 7], ['6', 'NORTH-B', 7], ['7', 'SOUTH-C', 8]] as list($r, $x, $g)) {
            W::put(149, $r, 351, ['record_id' => $r, 'spec' => 'SP-1', 'x' => $x]);
            W::group(149, $r, $g);
        }
        W::put(149, '1', 351, ['record_id' => '1']);
        W::group(149, '1', 7);
        W::$rights[149]['clerk'] = may([], $group);
        W::$confine = $confine;
    };
    foreach ([[7, false, 'P6', 2], [7, true, 'P6', 2], [null, false, 'P5', 3]] as list($g, $confine, $p, $n)) {
        $mix($g, $confine);
        $a = W::ask('r', ['r' => 'SP-1'], '1', 'result');
        $who = ($g ? 'a person in north' : 'a person in no group') . ($confine ? ', reads confined' : '');
        t("disagree: $who: only the entries they may see are counted (docs 2396)", $p, 'ajax', ['conflict', $n], [$a['fill'] ?? null, $a['count'] ?? null]);
        t("disagree: $who: no value of an entry of another group is in the answer", $p, 'ajax', $g === null, strpos(json_encode($a), 'SOUTH') !== false);
    }
}

if (part('settings of the project')) {
    study(); W::$p[149]['set']['after-save-notice-off'] = true; W::$user = 'clerk'; W::$rights[149]['clerk'] = may(); $_SESSION = [];
    W::save('1', 'result', ['r_plain' => 'S-9']);
    t('setting: "Notice after a save - do not show it"', 'P5', 'page', '', W::notice());
    study(); W::$p[149]['set']['exists-return-no-save'] = true; W::$user = 'clerk'; W::$rights[149]['clerk'] = may(); $_SESSION = [];
    W::put(149, '1', 351, ['got_dob' => 'old']);
    W::save('1', 'result', ['r_ret' => 'S-3']);
    t('setting: returned values are not written on a save (docs 2518)', 'P5', 'save', 'old', W::val(149, '1', 351, 'got_dob'));
    foreach (['hashed' => [true, false], 'none' => [false, false], 'raw' => [true, true]] as $mode => $want) {
        study(); W::$p[149]['set']['log-values'] = $mode; W::$user = 'clerk'; W::$rights[149]['clerk'] = may(); $_SESSION = [];
        W::save('1', 'result', ['r_plain' => 'ZQ-9']);
        $l = W::logged('invalid-id-saved')[0] ?? [];
        t("setting: log mode $mode: the record and the value are in the log as the mode says (docs 7878)", 'P5', 'audit', $want, [isset($l['record']) && $l['record'] === '1', strpos(json_encode($l), 'ZQ-9') !== false]);
    }
}

if (part('the same tag on two forms')) {
    // Two fields with one and the same tag text become one rule. Saving the form that holds
    // the "match" field must re-check both, as it does when the texts differ (docs 2855).
    foreach (['the same text' => '"sex":"[r_sex]"', 'another message' => '"sex":"[r_sex]"'] as $how => $m) {
        study(); W::group(149, '1', null);
        W::$p[149]['dict'] = dict(W::$p[149]['dict'] + ['lab_spec' => fld('lab', '@UVEXISTS={"in":"[spec]","match":{"sex":"[r_sex]"}}'), 'res_spec' => fld('result', '@UVEXISTS={"in":"[spec]","match":{' . $m . '}' . ($how === 'another message' ? ',"message":"Look again."' : '') . '}')]);
        W::$user = 'clerk'; W::$rights[149]['clerk'] = may(); $_SESSION = [];
        $sex = W::val(149, '3', 351, 'sex');
        W::put(149, '1', 351, ['res_spec' => 'S-3', 'r_sex' => $sex]);
        W::forget();
        W::save('1', 'lab', ['r_sex' => $sex === '1' ? '2' : '1']);
        t("two forms: a save of the \"match\" form re-checks the field on the other form ($how)", 'P5', 'audit', ['res_spec'], array_values(array_unique(array_map(function ($l) { return $l['field'] ?? null; }, W::logged('invalid-id-saved')))));
    }
    study(); W::group(149, '1', null);
    W::$p[149]['dict'] = dict(W::$p[149]['dict'] + ['lab_spec' => fld('lab', '@UVEXISTS={"in":"[spec]","when":"[r_sex] = \'1\'"}'), 'res_spec' => fld('result', '@UVEXISTS={"in":"[spec]","when":"[r_sex] = \'1\'"}')]);
    W::$user = 'clerk'; W::$rights[149]['clerk'] = may(); $_SESSION = [];
    W::put(149, '1', 351, ['res_spec' => 'NOWHERE', 'r_sex' => '2']);
    W::forget();
    W::save('1', 'lab', ['r_sex' => '1']);
    t('two forms: a save that turns "when" on re-checks the field on the other form (the same text)', 'P5', 'audit', ['res_spec'], array_values(array_unique(array_map(function ($l) { return $l['field'] ?? null; }, W::logged('invalid-id-saved')))));
}

if (part('the answer of "when" on a form the person may not open')) {
    // The user's rule of 2026-12-14 (ASSERT-2): whether a condition on a form the person may
    // not open holds is told nowhere: not in the page source, not by the live check, not by
    // the notice after a save. Everything is asked with [hiv] = 1 and with [hiv] = 2.
    $when = '"when":"[hiv] = \'1\'"';
    $tags = [
        'one rule' => '@UVEXISTS={"in":"[spec]",' . $when . '}',
        'two branches' => '@UVEXISTS={"in":"[spec]",' . $when . '} @UVEXISTS={"in":"[note]","when":"[hiv] = \'2\'"}',
    ];
    foreach ($tags as $how => $tag) foreach ([['P11', 'barred from the form of [hiv]', ['private' => '0'], false], ['P5', 'with every right', [], true]] as list($p, $who, $forms, $told)) {
        $page = $live = $notice = $log = [];
        foreach (['1', '2'] as $hiv) {
            study();
            W::$p[149]['dict'] = dict(W::$p[149]['dict'] + ['note' => fld('enrol')]);
            W::$p[149]['dict']['r_plain']['field_annotation'] = $tag;
            W::$user = 'clerk'; W::$rights[149]['clerk'] = may($forms); $_SESSION = [];
            W::put(149, '1', 351, ['hiv' => $hiv]);
            $cfg = W::config(W::page('1', 'result'));
            $page[] = array_values(array_filter($cfg['rules'], function ($r) { return $r['fields'] === ['r_plain']; }));
            $live[] = say(W::ask('r_plain', ['r_plain' => 'NOWHERE'], '1', 'result')) . ' / ' . say(W::ask('r_plain', ['r_plain' => 'S-2'], '1', 'result'));
            W::save('1', 'result', ['r_plain' => 'NOWHERE']);
            $notice[] = W::notice();
            $log[] = count(W::logged('invalid-id-saved'));
        }
        t("when ($how): $who: the page is the same whether the condition holds or not", $p, 'page', !$told, $page[0] === $page[1]);
        // One rule without branches: the page itself applies "when", so the answer is the same for everybody.
        t("when ($how): $who: the live check answers the same whether the condition holds or not", $p, 'ajax', !$told || $how === 'one rule', $live[0] === $live[1]);
        t("when ($how): $who: the notice after the save is the same whether the condition holds or not", $p, 'page', !$told || $how === 'two branches', $notice[0] === $notice[1]);
        t("when ($how): $who: the save logs what is wrong for the study team", $p, 'audit', $how === 'one rule' ? [1, 0] : [1, 1], $log);
        if ($told) continue;
        t("when ($how): $who: the source holds neither the field nor the code", $p, 'page', false, (bool) preg_match('/hiv/', json_encode($page)));
        t("when ($how): $who: the live check says why it does not answer", $p, 'ajax', WHEN_UNREAD . ' / ' . WHEN_UNREAD, $live[0]);
        t("when ($how): $who: the notice says nothing", $p, 'page', '', $notice[0]);
    }
}

if (part('an import brings a value and no copied values')) {
    // The Data Import Tool runs no save hook (README 2311, 2486): nothing is written. Who tells?
    study(); W::$user = 'designer'; W::$rights[149]['designer'] = may([], null, ['design' => 1, 'data_export_tool' => '1', 'forms_export' => ['enrol' => '1', 'private' => '1', 'result' => '1', 'lab' => '1']]);
    W::put(149, '1', 351, ['r_ret' => 'S-3', 'got_dob' => '1900-01-01', 'result_complete' => '2']);
    $r = W::scan();
    t('import: a copied date that is not the entry\'s is named by the scan, as @UVRANGE names its own (docs 3910)', 'P17', 'scan', true, count($r['found']) > 0);

    // EXISTS-8: what the scan reports is what the next save would change, and nothing else.
    $reader = function () { W::$user = 'designer'; W::$rights[149]['designer'] = may([], null, ['design' => 1, 'data_export_tool' => '1', 'forms_export' => ['enrol' => '1', 'private' => '1', 'result' => '1', 'lab' => '1']]); };
    $see = function ($label, array $row, array $want, $path = 'P17', $group = null, $setup = null) use ($reader) {
        foreach (['off', 'fake'] as $index) foreach ([true, false] as $batch) {
            study(); W::$index = $index; $reader();
            if ($setup) $setup();
            W::put(149, '9', 351, $row + ['record_id' => '9', 'result_complete' => '2']);
            W::group(149, '9', $group);
            $r = W::scan($batch ? [] : ['noPrepare' => true]);
            t("import, scan: $label (index $index, " . ($batch ? 'read for the batch' : 'read for each record') . ')', $path, 'scan', [$want, []],
                [array_values(array_filter($r['found'], function ($f) { return strpos($f, '9 ') === 0; })), $r['not judged']]);
        }
    };
    $two = function () { W::put(149, '5', 351, ['record_id' => '5', 'spec' => 'S-3', 'dob' => '1995-05-05']); W::group(149, '5', null); };
    $see('the date is the entry\'s', ['r_ret' => 'S-3', 'got_dob' => '1993-03-03'], []);
    $see('the date is another entry\'s', ['r_ret' => 'S-3', 'got_dob' => '1994-04-04'], ['9 got_dob returned-stale']);
    $see('the value was imported without its date', ['r_ret' => 'S-3'], ['9 got_dob returned-stale']);
    $see('the value was emptied and the date kept', ['got_dob' => '1993-03-03'], ['9 got_dob returned-stale']);
    $see('the value is saved nowhere and the date kept', ['r_ret' => 'S-9', 'got_dob' => '1993-03-03'], ['9 r_ret not-found', '9 got_dob returned-stale']);
    $see('letter case and spaces do not matter', ['r_ret' => ' s-3 ', 'got_dob' => '1993-03-03'], []);
    $see('two entries disagree, the date is of one', ['r_ret' => 'S-3', 'got_dob' => '1995-05-05'], [], 'P17', null, $two);
    $see('two entries disagree, the date is of none', ['r_ret' => 'S-3', 'got_dob' => '1994-04-04'], ['9 got_dob returned-stale'], 'P17', null, $two);
    $see('two entries disagree, no date', ['r_ret' => 'S-3'], [], 'P17', null, $two);
    $see('"match" picks the entry', ['r_mret' => 'S-3', 'r_sex' => '1', 'got_m' => '1994-04-04'], ['9 got_m returned-stale']);
    $see('"match" finds none', ['r_mret' => 'S-3', 'r_sex' => '2', 'got_m' => '1993-03-03'], ['9 r_mret not-found', '9 got_m returned-stale']);
    $see('the record is in the group of the entry', ['r_ret' => 'S-3'], ['9 got_dob returned-stale'], 'P6', 7);
    $see('the entry is in another group and the fields are blank, as a person of the group saves them', ['r_ret' => 'S-2'], [], 'P6', 7);
    $see('the entry is in another group and somebody in no group saved the copy', ['r_ret' => 'S-2', 'got_dob' => '1992-02-02'], [], 'P6', 7);
    $see('the write on save is turned off', ['r_ret' => 'S-3', 'got_dob' => '1994-04-04'], [], 'P17', null, function () { W::$p[149]['set']['exists-return-no-save'] = true; });
    $rec = function ($more) { return function () use ($more) { W::$p[149]['dict']['r_ret'] = fld('result', '@UVEXISTS={"in":"record",' . $more . '"return":{"dob":"[got_dob]","record":"[got_rec]"}}'); W::$p[149]['dict'] = dict(W::$p[149]['dict'] + ['got_rec' => fld('result', '@READONLY')]); W::$p[149]['dict']['r_ret']['field_name'] = 'r_ret'; }; };
    $see('a record ID: the date and the ID are the record\'s', ['r_ret' => '3', 'got_dob' => '1993-03-03', 'got_rec' => '3'], [], 'P17', null, $rec(''));
    $see('a record ID: the date is another record\'s', ['r_ret' => '3', 'got_dob' => '1994-04-04', 'got_rec' => '3'], ['9 got_dob returned-stale'], 'P17', null, $rec(''));
    $see('a record ID under "where" that the record fails', ['r_ret' => '3', 'got_dob' => '1993-03-03', 'got_rec' => '3'], ['9 r_ret filtered', '9 got_dob returned-stale', '9 got_rec returned-stale'], 'P17', null, $rec('"where":"[hiv]=\'1\'",'));

    // Two rules that read the same fields under another "where": each has its own answer.
    $see('two rules, one value, "where" differs', ['r_ret' => 'S-3', 'got_dob' => '1993-03-03', 'r_mret' => 'S-3', 'got_m' => '1993-03-03'], ['9 r_mret filtered', '9 got_m returned-stale'], 'P17', null, function () {
        foreach (['r_ret' => ['got_dob', '2'], 'r_mret' => ['got_m', '1']] as $f => $x) W::$p[149]['dict'][$f]['field_annotation'] = '@UVEXISTS={"in":"[spec]","where":"[hiv]=\'' . $x[1] . '\'","return":{"dob":"[' . $x[0] . ']"}}';
    });
    $dagRule = function () { W::$p[149]['dict']['r_ret']['field_annotation'] = '@UVEXISTS={"in":"[spec]","scope":"dag","return":{"dob":"[got_dob]"}}'; };
    $see('"scope":"dag": the entry is in the record\'s group', ['r_ret' => 'S-3', 'got_dob' => '1994-04-04'], ['9 got_dob returned-stale'], 'P6', 7, $dagRule);
    $see('"scope":"dag": the entry is in another group', ['r_ret' => 'S-2', 'got_dob' => '1992-02-02'], ['9 r_ret not-found', '9 got_dob returned-stale'], 'P6', 7, $dagRule);
    // Two branches: the one that applies fills its field, the other's is emptied.
    $see('two branches: the field of the one that does not apply', ['r_sex' => '1', 'r_ret' => 'S-3', 'got_dob' => '1993-03-03', 'got_m' => '1993-03-03'], ['9 got_m returned-stale'], 'P17', null, function () {
        W::$p[149]['dict']['r_mret']['field_annotation'] = '';
        W::$p[149]['dict']['r_ret']['field_annotation'] = '@UVEXISTS={"in":"[spec]","when":"[r_sex]=\'1\'","return":{"dob":"[got_dob]"}} @UVEXISTS={"in":"[spec]","when":"[r_sex]=\'2\'","return":{"dob":"[got_m]"}}';
    });

    // The cost: a batch of 150 records, each with a specimen of its own.
    foreach (['fake', 'off'] as $index) {
        study(); W::$index = $index; $reader();
        for ($i = 1001; $i <= 1150; $i++) {
            W::$rows[149][(string) $i] = [[351, 'record_id', (string) $i, null], [351, 'spec', "T-$i", null], [351, 'dob', '2001-01-01', null]];
            W::$rows[149][(string) ($i + 1000)] = [[351, 'record_id', (string) ($i + 1000), null], [351, 'r_ret', "T-$i", null], [351, 'got_dob', $i === 1100 ? '2002-02-02' : '2001-01-01', null], [351, 'result_complete', '2', null]];
        }
        W::forget();
        $r = W::scan(['noPrepare' => true]);
        $alone = count(W::$reads);
        W::forget();
        UvxIndex::$one = UvxIndex::$each = 0;
        $b = W::scan();
        if ($index === 'fake') t('import, scan: the value index is asked once for each of the two batches, not once for each value', 'P17', 'scan', [0, 2], [UvxIndex::$one, UvxIndex::$each]);
        echo "     index $index: ", count(W::$reads), " exports with one read for the batch, $alone with one a record\n";
        t("import, scan: 150 copies cost a few exports, not one each, and the same is found (index $index)", 'P17', 'scan', [['2100 got_dob returned-stale'], true, true],
            [$b['found'], $r['found'] === $b['found'], count(W::$reads) <= 12 && $alone >= 150]);
    }
    // As many entries as a save reads are compared. The index gives one record too many (it may), so its
    // list is confirmed before the value is given up. One entry more: the save cannot answer, so nothing is said.
    foreach ([[2000, ['9 got_dob returned-stale']], [2001, []]] as list($n, $want)) {
        study(); W::$index = 'fake'; $reader();
        for ($i = 1; $i <= $n; $i++) W::$rows[149]['M' . $i] = [[351, 'record_id', 'M' . $i, null], [351, 'spec', 'C-1', null], [351, 'dob', '2001-01-01', null]];
        W::put(149, '9', 351, ['record_id' => '9', 'r_ret' => 'C-1', 'got_dob' => '2002-02-02', 'result_complete' => '2']);
        t("import, scan: $n entries hold the value", 'P17', 'scan', $want, W::scan()['found']);
    }
    // Not read: said once, never taken for a difference.
    study(); $reader(); W::$index = 'off';
    for ($i = 1; $i <= 3; $i++) W::put(149, (string) (20 + $i), 351, ['record_id' => (string) (20 + $i), 'r_ret' => 'S-3', 'got_dob' => '1994-04-04', 'result_complete' => '2']);
    W::$fieldRows = 60000;
    $r = W::scan();
    W::$fieldRows = null;
    t('import, scan: the entries cannot be read: a rule problem, once, and no finding', 'P17', 'scan', [[], 1],
        [array_values(array_filter($r['found'], function ($f) { return strpos($f, 'returned-stale') !== false; })), count(array_filter($r['not judged'], function ($w) { return strpos($w, 'could not be read, so the fields this rule fills were not compared') !== false; }))]);
}

if (part('a value many records hold')) {
    // EXISTS-11: how many records one question, and one save, read through REDCap.
    foreach ([400, 4000] as $n) {
        W::reset();
        W::$p[149] = project(['record_id' => fld('enrol'), 'clinic' => fld('enrol'), 'hiv' => fld('private', '', '', 'radio', '1, P | 2, N'), 'w' => fld('result', '@UVEXISTS={"in":"[clinic]","where":"[hiv]=\'9\'"}')]);
        for ($i = 2; $i <= $n + 1; $i++) W::$rows[149][(string) $i] = [[351, 'record_id', (string) $i, null], [351, 'clinic', 'C1', null], [351, 'hiv', '1', null]];
        W::put(149, '1', 351, ['record_id' => '1']);
        W::$index = 'fake'; W::$user = 'clerk'; W::$rights[149]['clerk'] = may(); $_SESSION = [];
        $count = function () { $r = 0; foreach (W::$reads as $q) $r += count($q['records'] ?? []); return $r; };
        W::forget();
        $a = say(W::ask('w', ['w' => 'C1'], '1', 'result'));
        $ask = $count();
        // ...and confirms no more than it can read: 500 a statement, all 4,000 were 8 statements (and 40,000, 5 seconds)
        t("many holders: one question over $n records confirms them in few statements", 'P5', 'ajax', true, W::$queries <= ($n === 400 ? 6 : 9), 'docs (No request reads without a bound)');
        echo "     statements for the question: ", W::$queries, "\n";
        W::forget();
        W::save('1', 'result', ['w' => 'C1']);
        echo "     $n records hold the value: the answer is \"$a\"; records read through REDCap: $ask for the question, ", $count(), " for the save\n";
        t("many holders: one question over $n records that hold the value reads at most 2,000 of them", 'P5', 'ajax', true, $ask <= 2000, 'docs (No request reads without a bound)');
        // the save reads its own record too, a few times
        t("many holders: one save over $n records that hold the value reads at most 2,000 of them", 'P5', 'save', true, $count() <= 2010, 'docs (No request reads without a bound)');
        t("many holders: $n records hold the value: the answer", 'P5', 'ajax', $n === 400 ? 'not-found' : 'unknown: too many records hold this value to read them all for one answer', $a, 'docs (No request reads without a bound)');
    }
}
