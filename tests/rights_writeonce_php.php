<?php
/**
 * rights_writeonce_php.php - @UVWRITEONCE for every kind of person (P1 to P20).
 * Run:  UV_REPORT=<folder> php tests/rights_writeonce_php.php
 * Expected answers come from docs/action_tag_validation_examples.md, "@UVWRITEONCE".
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/rights_writeonce_sim.php';

const ROLE_DM = 1; const ROLE_MO = 2; const ROLE_DE = 3;

function dict() {
    return [
        'record_id' => fld('enrol'),
        'consent'   => fld('enrol', '@UVWRITEONCE', 'date_ymd', 'text', ['field_label' => 'Consent date']),
        'arm'       => fld('enrol', '@UVWRITEONCE={"roles":["Data manager"],"message":"Ask the data manager."}', '', 'radio', ['field_label' => 'Arm', 'select_choices_or_calculations' => '1, A | 2, B']),
        'later'     => fld('enrol', '@UVWRITEONCE'),
        'free'      => fld('enrol'),
        'wt'        => fld('visit', '@UVWRITEONCE={"roles":["U-DM1"]}', 'number'),
    ];
}
function world(array $settings = []) {
    Sim::reset(dict(), $settings);
    Sim::$roles = [[ROLE_DM, 'Data manager', 'U-DM1'], [ROLE_MO, 'Monitor', 'U-MO2'], [ROLE_DE, 'Data entry', 'U-DE3']];
    Sim::$groups = [7 => 'north', 8 => 'south'];
    Sim::$rightsRows = ['first' => [null, null]];
    REDCap::$rights['first'] = ['forms' => ['enrol' => '1', 'visit' => '1'], 'group_id' => null];
}
/** A person: rights row for the role, and REDCap's rights array. */
function person($u, $role = null, array $rights = [], $exp = null, $admin = false, $suspended = null) {
    if ($role !== false) { Sim::$rightsRows[$u] = [$role, $exp]; REDCap::$rights[strtolower($u)] = $rights + ['forms' => ['enrol' => '1', 'visit' => '1'], 'group_id' => null, 'expiration' => (string) $exp, 'design' => 0]; }
    if ($admin) Sim::$admins[] = $u;
    Sim::$info[$u] = $suspended;
}
/** The whole battery for one person. $holder: holds "Data manager". */
function battery($p, $label, $u, $holder, array $o = []) {
    $o += ['rec' => '1'];
    $rec = $o['rec'];
    Sim::save('first', $rec, 'enrol', ['consent' => '2026-01-01', 'arm' => '1']);
    Sim::tick();
    $pg = Sim::page($u, $rec, 'enrol');
    if (!empty($o['refused'])) {
        // REDCap refuses this person the record; since 2.7.4 the page carries nothing of the module
        Matrix::row("$label: REDCap refuses the record, the page carries no rule", $p, 'page', [[], []], [$pg['locked'], $pg['cfg']['rules'] ?? []]);
        return;
    }
    Matrix::row("$label: form opened", $p, 'page', $holder ? ['consent'] : ['arm', 'consent'], $pg['locked']);
    Matrix::row("$label: no setting error shown", $p, 'page', [], $pg['errors']);
    Matrix::row("$label: page holds no role name", $p, 'page', 'absent', stripos($pg['html'], 'data manager"]') === false && stripos($pg['html'], 'u-dm1') === false ? 'absent' : 'present');
    $from = Sim::mark();
    Sim::save($u, $rec, 'enrol', ['consent' => '2026-02-02', 'arm' => '2', 'free' => 'x']);
    $got = Sim::findings($from);
    Matrix::row("$label: values sent by hand over the lock", $p, 'audit', $holder ? ['consent' => 'changed'] : ['consent' => 'changed', 'arm' => 'changed'], $got);
    $who = array_unique(array_map(function ($e) { return $e['locked_by'] . '>' . $e['changed_by']; }, Sim::entries('invalid-id-saved', $from)));
    Matrix::row("$label: the entry names who locked and who changed", $p, 'audit', ['first>' . strtolower($u)], array_values($who));
    $n = Sim::notice($u);
    Matrix::row("$label: told on the next page", $p, 'save', $holder ? 'consent' : 'consent,arm',
        implode(',', array_filter(['consent', 'arm'], function ($f) use ($n) { return strpos($n, "<code>$f</code>") !== false; })));
    $s = Sim::scan($u);
    Matrix::row("$label: scan finds the same", $p, 'scan', $holder ? ["$rec/consent/1=changed"] : ["$rec/arm/1=changed", "$rec/consent/1=changed"], $s['findings']);
}
$new = ['forms' => ['enrol' => '130', 'visit' => '130']];

// ---- P1 administrator ---------------------------------------------------------------------------------------
world(); person('site_admin', false, [], null, true);
battery('P1', 'administrator, not a user of the project', 'site_admin', false);
world(); person('site_admin', ROLE_DM, [], null, true);
battery('P1', 'administrator in the role', 'site_admin', true);
// ---- P2 view as user: the framework answers the viewed person; REDCap's log may name the administrator ------
world(); person('dm', ROLE_DM); person('site_admin', false, [], null, true);
Sim::save('first', '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick();
Matrix::row('administrator viewing as a data manager: form opened', 'P2', 'page', ['consent'], Sim::page('dm', '1', 'enrol')['locked']);
$from = Sim::mark();
Sim::save('dm', '1', 'enrol', ['arm' => '2'], ['logUser' => 'site_admin']);
Matrix::row('administrator viewing as a data manager changes the arm the page left open, REDCap logs the administrator: no finding', 'P2', 'audit', [], Sim::findings($from),
    'REDCap 17.0.6 logs the administrator in view-as (live, pid 177, 2026-12-20); WRITEONCE-12');
$from = Sim::mark(); Sim::save('first', '1', 'enrol', ['free' => 'later']); Sim::tick();
Matrix::row('... and a later save by someone else does not report it either (the held role is kept)', 'P2', 'audit', [], Sim::findings($from));
$s = Sim::scan('site_admin');
Matrix::row('... nor does the scan', 'P2', 'scan', [], $s['findings']);
world(); person('nurse'); person('site_admin', ROLE_DM, [], null, true);
Sim::save('first', '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick();
Matrix::row('administrator (in the role) viewing as a nurse: form opened', 'P2', 'page', ['arm', 'consent'], Sim::page('nurse', '1', 'enrol')['locked']);
// ---- P3 P4 design rights -------------------------------------------------------------------------------------
world(); person('designer', null, ['design' => 1] + $new);
battery('P3', 'designer, no group', 'designer', false);
world(); person('designer', null, ['design' => 1, 'group_id' => 7] + $new); Sim::$dagOf['1'] = 'north';
battery('P4', 'designer in a group', 'designer', false);
world(); person('designer', ROLE_DM, ['design' => 1, 'group_id' => 7] + $new); Sim::$dagOf['1'] = 'north';
battery('P4', 'designer in a group and in the role', 'designer', true);
// ---- P5 P6 no design rights ------------------------------------------------------------------------------------
world(); person('nurse', null, $new);
battery('P5', 'no design rights, no group', 'nurse', false);
world(); person('nurse', null, ['group_id' => 7] + $new); Sim::$dagOf['1'] = 'north';
battery('P6', 'no design rights, in a group', 'nurse', false);
// ---- P7 P8 roles ------------------------------------------------------------------------------------------------
world(); person('dm', ROLE_DM, $new);
battery('P7', 'role named in the tag', 'dm', true);
world(); person('mona', ROLE_MO, $new);
battery('P7', 'another role', 'mona', false);
world(); person('dm', ROLE_DM, ['group_id' => 7] + $new); Sim::$dagOf['1'] = 'north';
battery('P8', 'role named in the tag, in a group', 'dm', true);
world(); person('dm', ROLE_DM, ['forms' => ['enrol' => '129', 'visit' => '128'], 'group_id' => 7]); Sim::$dagOf['1'] = 'north';
battery('P8', 'role, whose direct rights of old are lower', 'dm', true);
world(); person('old', null, ['forms' => ['enrol' => '154', 'visit' => '154'], 'design' => 1]);
battery('P8', 'high direct rights, no role', 'old', false);
// ---- P9 P10 groups: the tag reads its own record only ------------------------------------------------------------
foreach (['record in the group' => [7, 'north'], 'switched to another group' => [8, 'north'], 'record in no group' => [7, null], 'record in another group' => [7, 'south']] as $l => $g) {
    world(); person('nurse', null, ['group_id' => $g[0]] + $new); Sim::$dagOf['1'] = $g[1];
    battery(strpos($l, 'switched') === 0 ? 'P9' : 'P10', $l, 'nurse', false, ['refused' => $l !== 'record in the group']);
}
world(); person('dm', ROLE_DM, ['group_id' => 7] + $new); Sim::$dagOf['1'] = 'north';
Sim::save('first', '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick();
Sim::logRow('1', 351, "__GROUPID__ = '8'", 'dm', 'UPDATE', 'Assign record to Data Access Group'); Sim::$dagOf['1'] = 'south'; Sim::tick();
$from = Sim::mark(); Sim::save('dm', '1', 'enrol', ['arm' => '2']);
Matrix::row('record moved to another group while the page is open: the role\'s change stands', 'P10', 'audit', [[], []], [Sim::findings($from), Sim::entries('uvalidate-unconfigurable', $from)]);

// ---- P11 P12 form rights: the lock does not depend on them ----------------------------------------------------------
$levels = ['0', '1', '2', '3', 0, 1, 2, 3, '128', '129', '130', '136', '138', '144', '146', '152', '154', 130, 154, '131', 'x', ''];
foreach ($levels as $lv) {
    foreach ([false, true] as $holder) {
        world(); person('p', $holder ? ROLE_DM : null, ['forms' => ['enrol' => $lv, 'visit' => '130']]);
        Sim::save('first', '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick();
        $pg = Sim::page('p', '1', 'enrol');
        $from = Sim::mark(); Sim::save('p', '1', 'enrol', ['consent' => '2026-02-02', 'arm' => '2']);
        Matrix::row('form rights ' . json_encode($lv) . ($holder ? ', in the role' : ', no role') . ': page and audit', in_array((string) $lv, ['0', '1', '2', '3'], true) ? 'P11' : 'P12', 'page',
            $holder ? [['consent'], ['consent' => 'changed']] : [['arm', 'consent'], ['consent' => 'changed', 'arm' => 'changed']], [$pg['locked'], Sim::findings($from)]);
    }
}
foreach (['missing form key' => ['forms' => ['visit' => '130']], 'empty array' => ['forms' => []], 'no forms key' => ['x' => 1, 'group_id' => null]] as $l => $r) {
    world(); Sim::$rightsRows['p'] = [ROLE_DM, null]; REDCap::$rights['p'] = $r;
    Sim::save('first', '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick();
    Matrix::row("form rights: $l, in the role: page", 'P12', 'page', ['consent'], Sim::page('p', '1', 'enrol')['locked']);
}
// ---- P13 export rights: no message shows a value -------------------------------------------------------------------------
foreach (['raw', 'hashed', 'none', 'off'] as $mode) {
    world(['log-values' => $mode]); person('p', null, ['data_export_tool' => '0', 'data_export_instruments' => '[enrol,0]'] + $new);
    Sim::save('first', '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick();
    $pg = Sim::page('p', '1', 'enrol'); $from = Sim::mark();
    Sim::save('p', '1', 'enrol', ['consent' => '2026-02-02']);
    $n = Sim::notice('p');
    Matrix::row("no export rights, log-values $mode: value in page or notice", 'P13', 'page', 'none', strpos($pg['html'] . $n, '2026-01-01') === false && strpos($pg['html'] . $n, '2026-02-02') === false ? 'none' : 'shown');
    $log = json_encode(array_slice(Sim::$moduleLog, $from));
    Matrix::row("log-values $mode: what the audit keeps of the value and the names", 'P13', 'audit',
        ['raw' => ['value', 'name'], 'hashed' => ['name'], 'none' => [], 'off' => []][$mode],
        array_values(array_filter(['value', 'name'], function ($k) use ($log) { return $k === 'value' ? strpos($log, '2026-02-02') !== false : strpos($log, '"first"') !== false; })));
    Matrix::row("log-values $mode: a finding is written", 'P13', 'audit', $mode === 'off' ? [] : ['consent' => 'changed'], Sim::findings($from));
    Matrix::row("log-values $mode: the person who saved is told", 'P13', 'save', 'told', strpos($n, '<code>consent</code>') !== false ? 'told' : 'not told');
}
// ---- P15 -----------------------------------------------------------------------------------------------------------------
foreach (['expired yesterday' => ['2026-09-30', false], 'expires today' => [date('Y-m-d'), false], 'expires in 2099' => ['2099-01-01', true]] as $l => $e) {
    world(); person('p', ROLE_DM, $new, $e[0]);
    Sim::save('first', '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick();
    Matrix::row("in the role, $l: page", 'P15', 'page', $e[1] ? ['consent'] : ['arm', 'consent'], Sim::page('p', '1', 'enrol')['locked']);
}
world(); person('p', ROLE_DM, $new, null, false, '2026-09-01 00:00:00');
Sim::save('first', '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick();
Matrix::row('in the role, account suspended: page', 'P15', 'page', ['arm', 'consent'], Sim::page('p', '1', 'enrol')['locked']);
// removed while the page is open
world(); person('p', ROLE_DM, $new);
Sim::save('first', '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick();
$open = Sim::page('p', '1', 'enrol')['locked'];
unset(Sim::$rightsRows['p'], REDCap::$rights['p']);
$from = Sim::mark(); Sim::save('p', '1', 'enrol', ['arm' => '2']);
Matrix::row('removed from the project while the page is open, save accepted: finding', 'P15', 'audit', [['consent'], ['arm' => 'changed']], [$open, Sim::findings($from)]);
// role taken away / given while the page is open
world(); person('p', ROLE_DM, $new);
Sim::save('first', '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick();
Sim::$rightsRows['p'] = [ROLE_DE, null]; $from = Sim::mark(); Sim::save('p', '1', 'enrol', ['arm' => '2']);
Matrix::row('role changed to another while the page is open: the save is judged by the role held at the save', 'P8', 'audit', ['arm' => 'changed'], Sim::findings($from));
Sim::$rightsRows['p'] = [ROLE_DM, null]; $from = Sim::mark(); Sim::tick(); Sim::save('p', '1', 'enrol', ['free' => 'y']);
Matrix::row('... and given back: the old change stays a finding', 'P8', 'scan', ['1/arm/1=changed'], Sim::scan('p')['findings']);
// rights unreadable
world(); person('p', ROLE_DM, $new);
Sim::save('first', '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick();
Sim::$rightsThrow = true;
Matrix::row('REDCap cannot read the rights, in a project with groups: the page carries no rule (2.7.4)', 'P15', 'page', [], Sim::page('p', '1', 'enrol')['locked']);
Sim::$groups = [];
Matrix::row('REDCap cannot read the rights, in a project with no groups: the role still opens its field', 'P15', 'page', ['consent'], Sim::page('p', '1', 'enrol')['locked']);
Sim::$groups = [7 => 'north', 8 => 'south'];
Sim::$rightsThrow = false; Sim::$rolesThrow = true;
$pg = Sim::page('p', '1', 'enrol');
Matrix::row('roles cannot be read: locked for everyone, the note says so', 'P15', 'page', [['arm', 'consent'], ['arm']], [$pg['locked'], $pg['rolesUnread']]);
$from = Sim::mark(); Sim::save('p', '1', 'enrol', ['arm' => '2']);
Matrix::row('roles cannot be read: a change is a rule problem, not a pass', 'P15', 'audit', 1, count(Sim::entries('uvalidate-unconfigurable', $from)));
Sim::$rolesThrow = false;
// ---- P14 locked form, rename, delete: see rights_writeonce_bypass_php.php; the lock ignores record rights ----------------------------
foreach (['record_create' => 0, 'record_rename' => 0, 'record_delete' => 0, 'lock_record' => 1] as $k => $v) {
    world(); person('p', null, [$k => $v] + $new);
    Sim::save('first', '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick();
    Matrix::row("$k = $v: page", 'P14', 'page', ['arm', 'consent'], Sim::page('p', '1', 'enrol')['locked']);
}
// ---- P16 survey -----------------------------------------------------------------------------------------------------------
world(); person('dm', ROLE_DM, $new);
Sim::save(null, '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1'], ['via' => 'survey']); Sim::tick();
Matrix::row('respondent goes back after the first save', 'P16', 'survey', ['arm', 'consent'], Sim::page(null, '1', 'enrol', ['survey' => true])['locked']);
Matrix::row('respondent in a browser where a data manager is signed in', 'P16', 'survey', ['arm', 'consent'], Sim::page('dm', '1', 'enrol', ['survey' => true])['locked']);
$from = Sim::mark(); Sim::save(null, '1', 'enrol', ['arm' => '2'], ['via' => 'survey', 'sessionUser' => 'dm']);
Matrix::row('... and the value sent by hand is a finding, whoever is signed in', 'P16', 'audit', ['arm' => 'changed'], Sim::findings($from));
Matrix::row('... the data manager\'s next page says nothing of it', 'P16', 'survey', '', Sim::notice('dm'));
Matrix::row('new response on a public link: nothing locked', 'P16', 'survey', [], Sim::page(null, '', 'enrol', ['survey' => true])['locked']);
Matrix::row('two respondents share the name "[survey respondent]": the first answer of one stays locked for the other', 'P16', 'survey', ['arm', 'consent'], Sim::page(null, '1', 'enrol', ['survey' => true])['locked']);
// ---- P17 paths with no page --------------------------------------------------------------------------------------------------
foreach (['import-nohook' => 'Data Import Tool', 'api' => 'API'] as $via => $name) {
    foreach ([['nurse', null, true], ['dm', ROLE_DM, false]] as $c) {
        world(); person($c[0], $c[1], $new);
        Sim::save('first', '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick();
        $from = Sim::mark();
        Sim::save($c[0], '1', 'enrol', ['arm' => '2'], ['via' => $via, 'hook' => false]); Sim::tick();
        Matrix::row("$name by " . ($c[1] ? 'the role' : 'a person without the role') . ': scan by a designer', 'P17', 'import', $c[2] ? ['1/arm/1=changed'] : [], Sim::scan('first')['findings']);
        Sim::save('first', '1', 'enrol', ['free' => 'z']);
        Matrix::row("$name by " . ($c[1] ? 'the role' : 'a person without the role') . ': audit of the next save', 'P17', 'audit', $c[2] ? ['arm' => 'changed'] : [], Sim::findings($from));
    }
}
world(); person('designer', null, ['design' => 1, 'group_id' => 7] + $new); Sim::$dagOf = ['1' => 'north', '2' => 'south'];
foreach (['1', '2'] as $r) { Sim::save('first', $r, 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick(); Sim::save('first', $r, 'enrol', ['arm' => '2'], ['via' => 'import-nohook', 'hook' => false]); Sim::tick(); }
Matrix::row('scan by a designer in a group who is no administrator: own records only', 'P17', 'scan', ['1/arm/1=changed'], Sim::scan('designer', 7)['findings']);
// ---- P18 double data entry: each person's copy is a record of its own name -----------------------------------------------------
world(); Sim::$dde = 1; person('dde1', null, $new); person('dde2', null, $new);
foreach (['1--1' => 'dde1', '1--2' => 'dde2'] as $r => $u) {
    Sim::save($u, $r, 'enrol', ['consent' => '2026-01-0' . substr($u, 3), 'arm' => '1']); Sim::tick();
    Matrix::row("$u on the own copy after the first save", 'P18', 'page', ['arm', 'consent'], Sim::page($u, $r, 'enrol')['locked']);
    Matrix::row("$u: no finding", 'P18', 'audit', [], Sim::findings());
}
Sim::save('first', '1', 'enrol', ['consent' => '2026-01-02', 'arm' => '1']);
Matrix::row('merged record: its first save is the merge, no finding', 'P18', 'audit', [[], []], [Sim::findings(), Sim::entries('uvalidate-unconfigurable')]);
Matrix::row('merged record: locked', 'P18', 'page', ['arm', 'consent'], Sim::page('first', '1', 'enrol')['locked']);
// ---- P19 project status ------------------------------------------------------------------------------------------------------------
foreach ([0 => 'development', 1 => 'production', 2 => 'analysis or cleanup'] as $st => $l) {
    world(); Sim::$status = $st; person('nurse', null, $new);
    Sim::save('first', '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick();
    $pg = Sim::page('nurse', '1', 'enrol')['locked']; $from = Sim::mark(); Sim::save('nurse', '1', 'enrol', ['arm' => '2']);
    Matrix::row("project in $l", 'P19', 'page', [['arm', 'consent'], ['arm' => 'changed']], [$pg, Sim::findings($from)]);
}
// ---- P20 usernames ---------------------------------------------------------------------------------------------------------------------
foreach ([['Jane.DOE', 'jane.doe'], ['jane.doe', 'JANE.DOE'], ['j.doe@site.org', 'J.Doe@Site.org'], ['1234567', '1234567'], ['007', '007'], ["o'neil", "o'neil"], ['élodie', 'élodie'], ['élodie', 'Élodie']] as $u) {
    world(); Sim::$rightsRows[$u[0]] = [ROLE_DM, null]; Sim::$info[$u[0]] = null; REDCap::$rights[strtolower($u[0])] = ['forms' => ['enrol' => '1', 'visit' => '1'], 'group_id' => null];
    Sim::save('first', '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick();
    $pg = Sim::page($u[1], '1', 'enrol')['locked']; $from = Sim::mark(); Sim::save($u[1], '1', 'enrol', ['arm' => '2']);
    Matrix::row('in the role as "' . $u[0] . '", signed in as "' . $u[1] . '"', 'P20', 'page', [['consent'], []], [$pg, Sim::findings($from)]);
}
Matrix::done('rights_writeonce_php');
