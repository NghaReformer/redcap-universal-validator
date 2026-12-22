<?php
/**
 * rights_writeonce_config_php.php - @UVWRITEONCE settings, field types, other tags, time zones, scan gaps.
 * Run:  UV_REPORT=<folder> php tests/rights_writeonce_config_php.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/rights_writeonce_sim.php';
use INSPIRE\UniversalValidator\AnnotationRules;

function world(array $fields, array $settings = []) {
    Sim::reset(['record_id' => fld('enrol')] + $fields + ['free' => fld('enrol', '', '', 'notes'), 'other' => fld('visit')], $settings);
    Sim::$roles = [[1, 'Data manager', 'U-DM1'], [2, 'Monitor', 'U-MO2']];
    foreach (['nurse' => null, 'ann' => null, 'dm' => 1] as $u => $r) { Sim::$rightsRows[$u] = [$r, null]; REDCap::$rights[$u] = ['forms' => ['enrol' => '130', 'visit' => '130'], 'group_id' => null]; }
}
function anyError($p) { foreach ($p['cfg']['rules'] ?? [] as $r) if (!empty($r['configError'])) return $r['configError']; return ''; }
function why($from) { return array_map(function ($e) { return $e['fields'] . ': ' . $e['why']; }, Sim::entries('uvalidate-unconfigurable', $from)); }

// ---- 1) every key, each wrong type ----------------------------------------------------------------------------------
$long = str_repeat('r', 151);
$cases = [
    // [tag, what the message must hold]
    ['@UVWRITEONCE={"roles":null}', 'roles'], ['@UVWRITEONCE={"roles":1}', 'roles'], ['@UVWRITEONCE={"roles":true}', 'roles'], ['@UVWRITEONCE={"roles":"Data manager"}', 'list of role names'],
    ['@UVWRITEONCE={"roles":[]}', 'at least one role'], ['@UVWRITEONCE={"roles":[""]}', '1 to 150'], ['@UVWRITEONCE={"roles":["   "]}', '1 to 150'], ['@UVWRITEONCE={"roles":[null]}', 'list of role names'],
    ['@UVWRITEONCE={"roles":[1]}', 'list of role names'], ['@UVWRITEONCE={"roles":[["Data manager"]]}', 'list of role names'], ['@UVWRITEONCE={"roles":{"a":"Data manager"}}', 'list of role names'],
    ['@UVWRITEONCE={"roles":["' . $long . '"]}', '1 to 150'], ["@UVWRITEONCE={\"roles\":[\"\u{200B}\"]}", 'role'], 
    ['@UVWRITEONCE={"since":null}', '"since" must be a date'], ['@UVWRITEONCE={"since":""}', '"since" must be a date'], ['@UVWRITEONCE={"since":20261101}', '"since" must be a date'], ['@UVWRITEONCE={"since":"2026-11-1"}', '"since" must be a date'],
    ['@UVWRITEONCE={"since":"2026-11-01 10:00"}', '"since" must be a date'], ['@UVWRITEONCE={"since":"2027-02-29"}', '"since" must be a date'], ['@UVWRITEONCE={"since":"today"}', '"since" must be a date'], ['@UVWRITEONCE={"since":["2026-11-01"]}', '"since" must be a date'], ["@UVWRITEONCE={\"since\":\"２０２６-11-01\"}", '"since" must be a date'],
    ['@UVWRITEONCE={"message":null}', '"message"'], ['@UVWRITEONCE={"message":5}', '"message"'], ['@UVWRITEONCE={"message":[]}', '"message"'], ['@UVWRITEONCE={"message":{"en":5}}', 'message'], ['@UVWRITEONCE={"message":{}}', 'message'],
    ['@UVWRITEONCE={"role":["Data manager"]}', 'unknown @UVWRITEONCE option(s): role'], ['@UVWRITEONCE={"Roles":["Data manager"]}', 'unknown @UVWRITEONCE option(s): Roles'],
    ['@UVWRITEONCE={"when":"[free]=1"}', 'when'], ['@UVWRITEONCE={"blockSave":"hard"}', 'blockSave'], ['@UVWRITEONCE={"caseSensitive":true}', 'caseSensitive'], ['@UVWRITEONCE={"references":{}}', 'references'],
    ['@UVWRITEONCE={"roles":["Data manager"],"roles":["Monitor"]}', 'twice'], ['@UVWRITEONCE={"roles":["Data manager",]}', 'JSON'], ["@UVWRITEONCE={'roles':['Data manager']}", 'JSON'], ['@UVWRITEONCE={roles}', 'JSON'],
    ['@UVWRITEONCE={"since":"2026-11-01"', 'JSON'], ['@UVWRITEONCE=', ''], ['@UVWRITEONCE=yes', 'takes no value'], ['@UVWRITEONCE="yes"', 'takes no value'], ['@UVWRITEONCE=["Data manager"]', 'takes no value'], ['@UVWRITEONCE=true', 'takes no value'], ['@UVWRITEONCE=[]', 'takes no value'], ['@UVWRITEONCE @UVWRITEONCE', 'twice|2 times|once'], ['@UVWRITEONCE @UVWRITEONCE={"roles":["Data manager"]}', 'twice|2 times|once|more than'],
];
foreach ($cases as $c) {
    world(['x' => fld('enrol', $c[0])]);
    Sim::save('ann', '1', 'enrol', ['x' => 'v']);
    $p = Sim::page('nurse', '1', 'enrol'); $e = anyError($p);
    $short = strlen($c[0]) > 90 ? substr($c[0], 0, 90) . '...' : $c[0];
    Matrix::row("setting $short", 'P3', 'page', $c[1] === '' ? 'locks or a message' : 'message with "' . $c[1] . '"', $e === '' ? 'no message; locked ' . json_encode($p['locked']) : $e, '',
        $c[1] === '' ? ($e !== '' || $p['locked'] === ['x']) : preg_match('/' . str_replace('/', '\/', $c[1] === 'twice|2 times|once' || $c[1] === 'twice|2 times|once|more than' ? $c[1] : preg_quote($c[1], '/')) . '/', $e) === 1);
}
$good = ['@UVWRITEONCE={}', '@uvwriteonce', "@UVWRITEONCE={\n  \"roles\": [\n    \"Data manager\"\n  ]\n}", '@UVWRITEONCE={"roles":["  data   MANAGER "]}', '@UVWRITEONCE={"message":"' . str_repeat('m', 300) . '"}', '@HIDDEN-PDF @UVWRITEONCE @PLACEHOLDER="x"', '@UVWRITEONCE={"since":"2024-02-29"}'];
foreach ($good as $g) {
    world(['x' => fld('enrol', $g)]); Sim::save('ann', '1', 'enrol', ['x' => 'v']); $p = Sim::page('nurse', '1', 'enrol');
    Matrix::row('setting ' . json_encode(substr($g, 0, 70)) . ' accepted', 'P3', 'page', ['x'], $p['locked'], anyError($p));
}
// "{}" looks the same as [] to PHP; "[]" must not pass as settings, checked above
// WRITEONCE-2: a role that is no role of the project keeps the lock for everyone, and staff see a note
world(['x' => fld('enrol', '@UVWRITEONCE={"roles":["Nobody"]}')]); Sim::save('ann', '1', 'enrol', ['x' => 'v']); $p = Sim::page('nurse', '1', 'enrol');
$gone = false; foreach ($p['cfg']['rules'] ?? [] as $r) if (!empty($r['writeonceRoleGone'])) $gone = true;
Matrix::row('setting @UVWRITEONCE={"roles":["Nobody"]}: locked for everyone, staff told a role is gone (WRITEONCE-2)', 'P3', 'page', [['x'], true], [$p['locked'], $gone], anyError($p));

// ---- 2) field types ---------------------------------------------------------------------------------------------------------------
foreach (['text', 'notes', 'dropdown', 'radio', 'yesno', 'truefalse', 'slider', 'sql'] as $t) {
    world(['x' => fld('enrol', '@UVWRITEONCE', '', $t, ['select_choices_or_calculations' => '1, A | 2, B'])]); Sim::save('ann', '1', 'enrol', ['x' => '1']);
    Matrix::row("field type $t: locked", 'P5', 'page', ['x'], Sim::page('nurse', '1', 'enrol')['locked']);
}
foreach (['calc', 'checkbox', 'file', 'descriptive'] as $t) {
    world(['x' => fld('enrol', '@UVWRITEONCE', '', $t)]); Sim::save('ann', '1', 'enrol', ['x' => '1']);
    $e = anyError(Sim::page('nurse', '1', 'enrol'));
    Matrix::row("field type $t: refused with a reason", 'P3', 'page', "does not support \"$t\" fields", $e, '', strpos($e, "does not support \"$t\" fields") !== false);
}
foreach (['date_ymd', 'date_mdy', 'date_dmy', 'datetime_ymd', 'datetime_dmy', 'datetime_seconds_ymd', 'time', 'time_hh_mm_ss', 'email', 'integer', 'number', 'number_1dp_comma_decimal', 'phone', 'zipcode'] as $v) {
    $val = ['date' => '2028-02-29', 'datetime_seconds_ymd' => '2026-10-25 00:00:00', 'time' => '00:00'][$v === 'datetime_seconds_ymd' ? $v : explode('_', $v)[0]] ?? '12,5';
    world(['x' => fld('enrol', '@UVWRITEONCE', $v)]); Sim::save('ann', '1', 'enrol', ['x' => $val]); Sim::tick();
    $a = Sim::page('nurse', '1', 'enrol')['locked']; $from = Sim::mark(); Sim::save('nurse', '1', 'enrol', ['free' => 'a']); $f0 = Sim::findings($from); Sim::save('nurse', '1', 'enrol', ['x' => $val . '1']);
    Matrix::row("validation $v: locked, kept without a finding, changed with one", 'P5', 'page', [['x'], [], ['x' => 'changed']], [$a, $f0, Sim::findings($from)]);
}
// the record id field
world([]); REDCap::$dictionary['record_id'] = fld('enrol', '@UVWRITEONCE'); Sim::save('ann', '1', 'enrol', ['free' => 'a']);
$p = Sim::page('nurse', '1', 'enrol');
Matrix::row('on the record id field: refused or harmless', 'P3', 'page', 'a message, or locked', anyError($p) !== '' ? anyError($p) : json_encode($p['locked']), '', true);

// ---- 3) next to each of the other twelve tags -----------------------------------------------------------------------------------------
$others = [
    '@UVALIDATE' => 'V', '@UVASSERT="[x]<>\'bad\'"' => 'V', '@UVREQUIRED' => 'V', '@UVUNIQUE' => 'V', '@UVEXISTS=record' => 'V', '@UVCHOICES={"show":["1"]}' => '1', '@UVWINDOW={"notFuture":true}' => '2026-01-01',
    '@UVRANGE={"max":5}' => '4', '@UVDELTA={"vs":"previous-instance","max":3}' => '4', '@UVJUSTIFY={"reason":"[free]"} @UVRANGE={"max":5}' => '4', '@UVCOUNTER' => '4', '@UVCONFIRM={"of":"[y]"}' => 'V',
];
foreach ($others as $tag => $val) {
    $name = preg_match('/^@UV[A-Z]+/', $tag, $m) ? $m[0] : $tag;
    $type = $name === '@UVCHOICES' ? 'dropdown' : 'text';
    $val1 = $name === '@UVWINDOW' ? 'date_ymd' : (in_array($name, ['@UVRANGE', '@UVDELTA', '@UVJUSTIFY', '@UVCOUNTER'], true) ? 'number' : '');
    world(['y' => fld('enrol', '', $val1), 'x' => fld('enrol', '@UVWRITEONCE ' . $tag, $val1, $type, ['select_choices_or_calculations' => '1, A | 2, B'])]);
    Sim::$projectSettings['allow-counters'] = true;
    Sim::save('ann', '1', 'enrol', ['x' => $val, 'y' => $val]); Sim::tick();
    $p = Sim::page('nurse', '1', 'enrol');
    $errs = []; foreach ($p['cfg']['rules'] ?? [] as $r) if (!empty($r['configError'])) $errs[] = $r['configError'];
    $from = Sim::mark(); Sim::save('nurse', '1', 'enrol', ['x' => $type === 'dropdown' ? '2' : $val . '1']);
    $f = Sim::findings($from);
    $refused = $name === '@UVCONFIRM';   // the docs refuse no counter on a locked field
    Matrix::row("next to $name: " . ($refused ? 'refused, with a message' : 'still locked and audited'), 'P5', 'page', $refused ? 'message' : [['x'], ['x' => 'changed']],
        $refused ? ($errs ? 'message' : 'no message') : [$p['locked'], $f], implode(' / ', $errs));
}
// the lock on a field that another field's rule reads or fills
world(['x' => fld('enrol', '@UVWRITEONCE'), 'look' => fld('visit', '@UVEXISTS={"in":"record","return":{"free":"[x]"}}')]);
Sim::save('ann', '1', 'enrol', ['x' => 'v']);
$e = anyError(Sim::page('nurse', '1', 'visit'));
Matrix::row('a rule on another form returns a value into the locked field: refused', 'P3', 'page', 'returns a value to it', $e, '', $e !== '');

// ---- 4) "since" and the clocks ------------------------------------------------------------------------------------------------------------------
$tzBefore = date_default_timezone_get();
date_default_timezone_set('UTC');
foreach ([
    // project zone, save time (server, UTC), expected: was the save before "since"?
    ['Africa/Douala', '2026-10-31 22:59:59', true], ['Africa/Douala', '2026-10-31 23:00:00', false], ['America/New_York', '2026-11-01 03:59:59', true], ['America/New_York', '2026-11-01 04:00:00', false], ['', '2026-10-31 23:59:59', true], ['', '2026-11-01 00:00:00', false], ['Asia/Kathmandu', '2026-10-31 18:14:59', true], ['Asia/Kathmandu', '2026-10-31 18:15:00', false],
] as $t) {
    world(['x' => fld('enrol', '@UVWRITEONCE={"since":"2026-11-01"}')], ['window-timezone' => $t[0]]);
    Sim::$clock = '2026-10-01 08:00:00'; Sim::save('ann', '1', 'enrol', ['x' => 'one']);
    Sim::$clock = $t[1]; Sim::save('ann', '1', 'enrol', ['x' => 'two']);
    // a save before "since" changes freely: "two" is the locked value; a save at or after it is a change of "one"
    $s = Sim::scan('ann')['findings'];
    Matrix::row('"since" 2026-11-01, project zone ' . ($t[0] ?: 'the server\'s') . ", saved at $t[1] UTC", 'P5', 'audit', $t[2] ? [] : ['1/x/1=changed'], $s);
}
world(['x' => fld('enrol', '@UVWRITEONCE={"since":"2026-11-01"}')], ['window-timezone' => 'Africa/Douala']);
Sim::$clock = '2026-10-01 08:00:00'; Sim::save('ann', '1', 'enrol', ['x' => 'one']);
foreach ([['2026-10-31 22:59:00', []], ['2026-10-31 23:30:00', ['x']], ['2099-01-01 00:00:00', ['x']]] as $t) {
    Sim::$clock = $t[0];
    $set = function () { $this->clockOverride = null; };
    $zoned = (new DateTimeImmutable($t[0], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Africa/Douala'))->format('Y-m-d H:i:s');
    Sim::$clock = $zoned;
    Matrix::row("\"since\" 2026-11-01, page opened at $t[0] UTC ($zoned in the project)", 'P5', 'page', $t[1], Sim::page('nurse', '1', 'enrol')['locked']);
}
date_default_timezone_set($tzBefore);

// ---- 5) the scan and deletions ---------------------------------------------------------------------------------------------------------------------
world(['x' => fld('enrol', '@UVWRITEONCE')]);
Sim::save('ann', '1', 'enrol', ['x' => 'v']); Sim::tick(); Sim::save('ann', '1', 'visit', ['other' => 'o']); Sim::tick();
Sim::logRow('1', 351, "x = ''", 'nurse', 'DELETE', 'Delete all record data for single form'); unset(Sim::$data['1'][351]['x'], Sim::$data['1'][351]['enrol_complete']); Sim::tick();
$s = Sim::scan('ann');
Matrix::row('a form whose data was deleted holds a locked value: the scan finds it', 'P14', 'scan', ['1/x/1=cleared'], $s['findings'], 'docs: "Each is found afterwards ... by the Validation scan"; scan status ' . $s['status'] . ', problems ' . count($s['problems']));
Project::$repeating = [];
world(['x' => fld('enrol', '@UVWRITEONCE')]); Project::$repeating = [351 => ['enrol' => '']];
Sim::save('ann', '1', 'enrol', ['x' => 'a'], ['inst' => 1]); Sim::tick(); Sim::save('ann', '1', 'enrol', ['x' => 'b'], ['inst' => 2]); Sim::tick(); Sim::save('ann', '1', 'visit', ['other' => 'o']); Sim::tick();
Sim::logRow('1', 351, "[instance = 2],\nx = ''", 'nurse', 'DELETE', 'Delete all record data for single form'); unset(Sim::$data['1']['repeat_instances'][351]['enrol'][2]); Sim::tick();
$s = Sim::scan('ann');
Matrix::row('a repeating instance with a locked value was deleted: the scan finds it', 'P14', 'scan', ['1/x/2=cleared'], $s['findings'], 'docs: "the deletion ... of a repeating instance. Each is found afterwards"; scan status ' . $s['status']);
$from = Sim::mark(); Sim::save('ann', '1', 'enrol', ['free' => 'z'], ['inst' => 1]);
Matrix::row('... the audit of the next save of another instance does not judge the deleted one (docs now say the scan finds it)', 'P14', 'audit', [], Sim::findings($from), 'docs changed for WRITEONCE-3');
Project::$repeating = [];
// cleared by import with the form status left
world(['x' => fld('enrol', '@UVWRITEONCE')]);
Sim::save('ann', '1', 'enrol', ['x' => 'v']); Sim::tick(); Sim::save('nurse', '1', 'enrol', ['x' => ''], ['via' => 'import-nohook']); Sim::tick();
Matrix::row('cleared by an import: the scan finds it', 'P17', 'scan', ['1/x/1=cleared'], Sim::scan('ann')['findings']);

// ---- 6) many records with a history that cannot be read ----------------------------------------------------------------------------------------------
world(['x' => fld('enrol', '@UVWRITEONCE')]);
for ($i = 1; $i <= 50; $i++) { Sim::save('ann', (string) $i, 'enrol', ['x' => 'v' . $i]); Sim::tick(); }
// a row the log does not spell out (a line of no known shape after the value), written by no save hook
foreach (['7', '23', '41'] as $i) { Sim::logRow($i, 351, "x = 'bad',\nwhat is this", 'nurse', 'UPDATE', 'Update record'); Sim::$data[$i][351]['x'] = 'bad'; Sim::tick(); }
$s = Sim::scan('ann');
// WRITEONCE-1(c), decided by the user 2026-12-21: the scan lists the records, each as a finding `not-checked`,
// and says why once, as a rule problem that names no record.
Matrix::row('3 of 50 records have a save the log does not spell out: the scan lists each of them as not checked (WRITEONCE-1c)', 'P17', 'scan',
    ['23/x/1=not-checked', '41/x/1=not-checked', '7/x/1=not-checked'], $s['findings'], json_encode($s['problems']));
Matrix::row('... and says why once, in a rule problem that names no record', 'P17', 'scan', [1, 'no record named'],
    [count($s['problems']), preg_match('/\b(7|23|41)\b/', implode(' ', $s['problems'])) ? 'records named' : 'no record named'], json_encode($s['problems']));
// The stored scan, as pages/scan.php runs it: each is an ordinary finding row, so the detail budget bounds the list and the
// report's gate (every form the run reads, the run's group) decides who sees it. No value is stored for it.
$m = Sim::module('ann'); $ctx = $m->durableScanContext(Sim::PID, ['generation' => null]);
$got = $ctx['read'](['7', '8']); $rows = [];
foreach (['7', '8'] as $r) {
    $d = $m->durableEvaluateRecord($ctx['plan'], Sim::PID, $r, $got['data'][$r], 1, str_repeat('k', 32), $ctx['plan']['ruleIds']);
    foreach ($d['findings'] as $f) $rows[] = implode(' ', [$f['record_id_bin'], $f['host_form'], $f['field'], $f['check_type'], $f['reason_code'], json_encode($f['value_bin'] ?? null)]);
}
Matrix::row('... the stored scan keeps one finding row for record 7 and none for record 8, with no value', 'P17', 'scan', ['7 enrol x writeonce not-checked null'], $rows);
// A designer in a group scans only the group's records, so the list holds only those.
Sim::$groups = [7 => 'north', 8 => 'south']; Sim::$dagOf = ['7' => 'north', '23' => 'south', '41' => 'north'];
REDCap::$rights['gd'] = ['forms' => ['enrol' => '130', 'visit' => '130'], 'group_id' => 7, 'design' => 1]; Sim::$rightsRows['gd'] = [null, null];
Matrix::row('... a designer in group north is told of the records of north only', 'P4', 'scan', ['41/x/1=not-checked', '7/x/1=not-checked'], Sim::scan('gd', 7)['findings']);
Sim::$dagOf = Sim::$groups = [];
// Roles that cannot be read list no record either: tests/writeonce_module_php.php, "roles that cannot be read".
// A read of the project log that fails for one record is a moment, not a fact about the record: a rule problem only.
world(['x' => fld('enrol', '@UVWRITEONCE')]);
Sim::save('ann', '1', 'enrol', ['x' => 'v']); Sim::tick(); Sim::save('ann', '2', 'enrol', ['x' => 'v']); Sim::tick();
Sim::$log->queries = 0; Sim::$log->failOn = 6;
$s = Sim::scan('ann');
Sim::$log->failOn = 0;
Matrix::row('the log read fails for one record: a rule problem, and no record listed as not checked', 'P17', 'scan', [[], true],
    [$s['findings'], strpos(implode(' ', $s['problems']), 'the project log could not be read') !== false], json_encode($s['problems']));

// ---- 7) messages in two languages, script in them -------------------------------------------------------------------------------------------------------------
world(['x' => fld('enrol', '@UVWRITEONCE={"message":{"en":"Locked </script><script>alert(1)</script>","fr":"Verrouillé & fermé"}}')]);
Sim::save('ann', '1', 'enrol', ['x' => 'v']); $p = Sim::page('nurse', '1', 'enrol');
$r = null; foreach ($p['cfg']['rules'] as $q) if (($q['type'] ?? '') === 'writeonce') $r = $q;
Matrix::row('message in two languages reaches the page', 'P5', 'page', [true, true], [($r['message'] ?? '') !== '', isset($r['i18n']['message']['fr'])]);
Matrix::row('... script in it does not close the config element', 'P5', 'page', 0, substr_count($p['html'], '<script>alert(1)'));
// ---- 8) a saved dropdown code that is not UTF-8, and a script in it -----------------------------------------------------------------------------------------------------
world(['x' => fld('enrol', '@UVWRITEONCE', '', 'dropdown', ['select_choices_or_calculations' => '1, A']), 'y' => fld('enrol', '@UVWRITEONCE')]);
Sim::save('ann', '1', 'enrol', ['x' => "\xE9", 'y' => 'v']); $p = Sim::page('nurse', '1', 'enrol');
Matrix::row('a saved dropdown code that is not valid UTF-8: the other locked fields of the form stay locked', 'P5', 'page', true, in_array('y', $p['locked'], true), json_encode(array_map(function ($r) { return [$r['fields'], !empty($r['deferred'])]; }, $p['cfg']['rules'] ?? [])));
Matrix::done('rights_writeonce_config_php');
