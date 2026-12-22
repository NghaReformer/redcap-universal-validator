<?php
/**
 * rights_writeonce_bypass_php.php - ways round @UVWRITEONCE, and what is left behind.
 * Run:  UV_REPORT=<folder> php tests/rights_writeonce_bypass_php.php
 * A failing check is a defect; its name is in the findings file.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/rights_writeonce_sim.php';

const PK = 'record_id';
function world(array $more = [], array $settings = []) {
    Sim::reset([
        'record_id' => fld('enrol'),
        'consent'   => fld('enrol', '@UVWRITEONCE', 'date_ymd'),
        'arm'       => fld('enrol', '@UVWRITEONCE={"roles":["Data manager"]}', '', 'radio'),
        'note'      => fld('enrol', '@UVWRITEONCE', '', 'notes'),
        'free'      => fld('enrol', '', '', 'notes'),
    ] + $more + ['v_text' => fld('visit', '@UVWRITEONCE')], $settings);
    Sim::$roles = [[1, 'Data manager', 'U-DM1'], [2, 'Monitor', 'U-MO2']];
    foreach (['nurse' => null, 'ann' => null, 'dm' => 1, 'mona' => 2] as $u => $r) { Sim::$rightsRows[$u] = [$r, null]; REDCap::$rights[$u] = ['forms' => ['enrol' => '130', 'visit' => '130'], 'group_id' => null]; }
}
function start($rec = '1', array $v = ['consent' => '2026-01-01', 'arm' => '1', 'note' => 'n1']) { Sim::save('ann', $rec, 'enrol', $v); Sim::tick(); }
function why($from) { return array_map(function ($e) { return $e['fields'] . ': ' . $e['why']; }, Sim::entries('uvalidate-unconfigurable', $from)); }
function has($list, $needle) { foreach ($list as $x) if (strpos($x, $needle) !== false) return true; return false; }

// ---- 1) two tabs, hand-sent ------------------------------------------------------------------------------------
world(); Sim::save('ann', '1', 'enrol', ['free' => 'x']); Sim::tick();
$tab1 = Sim::page('nurse', '1', 'enrol')['locked'];
start('1', ['consent' => '2026-01-01']);
$from = Sim::mark(); Sim::save('nurse', '1', 'enrol', ['consent' => '2026-02-02']);
Matrix::row('two tabs: the page opened before the first save locks nothing; the save over it is a finding at once', 'P5', 'audit', [[], ['consent' => 'changed']], [$tab1, Sim::findings($from)]);
Matrix::row('... the page now locks the value that went over it', 'P5', 'page', ['consent'], Sim::page('ann', '1', 'enrol')['locked']);
// the notice: who sees it, how often
$n1 = Sim::notice('nurse'); Sim::tick();
Matrix::row('... the person whose save did it is told', 'P5', 'save', true, strpos($n1, '<code>consent</code>') !== false);
Sim::save('ann', '1', 'enrol', ['free' => 'later']); $n2 = Sim::notice('ann'); Sim::tick();
Matrix::row('a colleague who later saves another field of the form is told "the value now saved is not the one it was locked with"', 'P5', 'save', 'not told', strpos($n2, '<code>consent</code>') !== false ? 'told' : 'not told', 'doc: "The person whose save went over a locked value is told"');
$c = 0; for ($i = 0; $i < 5; $i++) { Sim::save('ann', '1', 'enrol', ['free' => 'later' . $i]); if (strpos(Sim::notice('ann'), 'consent') !== false) $c++; Sim::tick(); }
Matrix::row('... and again at each of the next five saves', 'P5', 'save', 0, $c);
Matrix::row('with no roles in the tag the notice says "Ask someone who may change it", though nobody may', 'P5', 'save', 'no', strpos($n1, 'Ask someone who may change it') !== false ? 'yes' : 'no');

// ---- 2) an ordinary Notes text in the same save no longer hides the change (WRITEONCE-1) -----------------------------
world(); start('1'); start('2'); start('3');
$from = Sim::mark();
Sim::save('nurse', '1', 'enrol', ['consent' => '2026-02-02', 'free' => "patient said 'no',\nthen 'yes'"]); Sim::tick();
$f1 = Sim::findings($from); $w1 = why($from);
Matrix::row('a locked date changed in a save whose Notes text has a line ending in \', : finding', 'P5', 'audit', ['consent' => 'changed'], $f1);
Matrix::row('... and no rule problem: the line after it is read as more of the Notes text', 'P5', 'audit', false, has($w1, 'does not say plainly'), json_encode($w1));
$from = Sim::mark();
Sim::save('nurse', '2', 'enrol', ['consent' => '2026-03-03', 'free' => "patient said 'no',\nthen 'yes'"]); Sim::tick();
Matrix::row('the same on a second record: a finding of its own', 'P5', 'audit', ['consent' => 'changed'], Sim::findings($from));
Matrix::row('... the person who saved is told', 'P5', 'save', 'told', strpos(Sim::notice('nurse'), 'consent') !== false ? 'told' : 'not told');
$s = Sim::scan('ann');
Matrix::row('... the scan lists the two changed records', 'P5', 'scan', ['1/consent/1=changed', '2/consent/1=changed'], $s['findings']);
$from = Sim::mark();
for ($i = 1; $i <= 3; $i++) { Sim::save('nurse', '1', 'enrol', ['consent' => '2026-04-0' . $i]); Sim::tick(); }
Matrix::row('three more changes of the same date, in plain saves: findings', 'P5', 'audit', ['consent' => 'changed'], Sim::findings($from));
Matrix::row('... entries written', 'P5', 'audit', 3, count(Sim::$moduleLog) - $from);
// A row the log really does not spell out (a line of no known shape after a field no one types): a rule
// problem, which now names the record and is written for each record, in each log mode
foreach (['raw' => 'record', 'hashed' => 'record', 'none' => 'record_hmac', 'off' => null] as $mode => $key) {
    world([], ['log-values' => $mode]); start('1'); start('2');
    $from = Sim::mark();
    foreach (['1', '2'] as $rec) {
        Sim::logRow($rec, 351, "arm = '2',\nwhat is this", 'nurse', 'UPDATE', 'Update record'); Sim::$data[$rec][351]['arm'] = '2'; Sim::tick();
        Sim::save('nurse', $rec, 'enrol', ['free' => 'x' . $rec]); Sim::tick();
    }
    $e = array_values(array_filter(Sim::entries('uvalidate-unconfigurable', $from), function ($x) { return strpos($x['fields'], 'arm') !== false; }));
    $named = array_map(function ($x) use ($key) { return $key === null ? (in_array($x['record'] ?? '-', ['1', '2'], true) ? 'named' : 'withheld') : (isset($x[$key]) ? (strlen($x[$key]) === 64 ? 'hash' : $x[$key]) : '-'); }, $e);
    // "off" keeps no record in the log: one entry for the form, as before
    Matrix::row("log $mode: a save the log does not spell out is a rule problem, one entry per record, named as a finding is", 'P17', 'audit',
        $key === null ? ['withheld'] : ($key === 'record_hmac' ? ['hash', 'hash'] : ['1', '2']), $named);
}
// WRITEONCE-1(c), decided by the user 2026-12-21: the scan lists the record as a finding `not-checked`,
// and its rule problem, kept per rule and reason, still says why.
world(); start('1'); Sim::logRow('1', 351, "arm = '2',\nwhat is this", 'nurse', 'UPDATE', 'Update record'); Sim::$data['1'][351]['arm'] = '2'; Sim::tick();
$s = Sim::scan('ann');
Matrix::row('the scan reports the rule problem', 'P17', 'scan', true, has($s['problems'], 'does not say plainly'), json_encode($s['problems']));
Matrix::row('... and lists the record whose lock it could not check (WRITEONCE-1c)', 'P17', 'scan', ['1/arm/1=not-checked'], $s['findings']);

// ---- 3) the record opened under another letter case -------------------------------------------------------------------
world(); start('XE-3');
$p = Sim::page('nurse', 'xe-3', 'enrol');
// Live on REDCap 17.0.6 (pid 177, 2026-12-13) REDCap answers id=xe-3 with the page of XE-3, so the module is asked for XE-3.
// Should a page still ask for another case, the field is not locked and the note says so (WRITEONCE-7, WRITEONCE-8).
Matrix::row('record XE-3 asked for as xe-3 (REDCap 17.0.6 does not: it corrects the address): nothing locked', 'P5', 'page', [], $p['locked']);
Matrix::row('... and the note says the saved value could not be read', 'P5', 'page', true, (bool) $p['valuesUnread']);

// ---- 4) saved values that cannot be read ----------------------------------------------------------------------------------
foreach (['throw' => 'getData throws', 'null' => 'getData answers null'] as $k => $l) {
    world(); start('1'); REDCap::$fail = $k;
    $p = Sim::page('nurse', '1', 'enrol'); REDCap::$fail = null;
    Matrix::row("saved values unreadable ($l): staff see the note", 'P5', 'page', ['arm', 'consent', 'note', 'v_text'], (function ($x) { sort($x); return $x; })($p['valuesUnread']), '', count(array_intersect(['arm', 'consent', 'note'], $p['valuesUnread'])) === 3);
}

// ---- 5) a value nobody can see ------------------------------------------------------------------------------------------------
foreach (['no-break space' => "\u{A0}", 'zero-width space' => "\u{200B}", 'ideographic space' => "\u{3000}", 'form feed' => "\f", 'byte-order mark' => "\u{FEFF}"] as $l => $v) {
    world(); Sim::save('ann', '1', 'enrol', ['note' => $v, 'free' => 'x']); Sim::tick();
    Matrix::row("$l alone saved in a Notes field: not locked (docs: a blank locks nothing)", 'P5', 'page', [], Sim::page('nurse', '1', 'enrol')['locked']);
}
foreach ([' ', "\t", "\r\n", '  '] as $v) {
    world(); Sim::save('ann', '1', 'enrol', ['note' => $v, 'free' => 'x']); Sim::tick();
    Matrix::row('ASCII blank ' . json_encode($v) . ' saved: not locked', 'P5', 'page', [], Sim::page('nurse', '1', 'enrol')['locked']);
}
world(); Sim::save('ann', '1', 'enrol', ['note' => '0', 'arm' => '0']); Sim::tick();
Matrix::row('the value 0 locks', 'P5', 'page', ['arm', 'note'], Sim::page('nurse', '1', 'enrol')['locked']);
world(); Sim::save('ann', '1', 'enrol', ['note' => 'UNK', 'arm' => 'UNK']); Sim::tick();
Matrix::row('a missing data code locks nothing', 'P5', 'page', [], Sim::page('nurse', '1', 'enrol')['locked']);

// ---- 6) roles renamed, deleted, doubled -------------------------------------------------------------------------------------------
world(); start('1');
Sim::$roles[0][1] = 'Data managers';
$p = Sim::page('nurse', '1', 'enrol');
Matrix::row('the role is renamed on the User Rights page: the field stays locked', 'P5', 'page', ['arm', 'consent', 'note'], $p['locked']);
$gone = false; foreach ($p['cfg']['rules'] ?? [] as $r) if (in_array('arm', $r['fields'] ?? [], true) && !empty($r['writeonceRoleGone'])) $gone = true;
Matrix::row('... the note tells staff that a role of the lock is gone (WRITEONCE-2)', 'P5', 'page', [true, 'absent'], [$gone, stripos($p['html'], 'data manager') === false ? 'absent' : 'present']);
$ps = Sim::page(null, '1', 'enrol', ['survey' => true]);
Matrix::row('... also on the survey', 'P16', 'survey', ['arm', 'consent', 'note'], $ps['locked']);
$from = Sim::mark(); Sim::save('nurse', '1', 'enrol', ['arm' => '2']); Sim::tick();
Matrix::row('... a change made then is a finding', 'P5', 'audit', ['arm' => 'changed'], Sim::findings($from));
Matrix::row('... the person who saved is told', 'P5', 'save', 'told', strpos(Sim::notice('nurse'), '<code>arm</code>') !== false ? 'told' : 'not told');
$sc = Sim::scan('ann');
Matrix::row('... the scan shows it', 'P17', 'scan', ['1/arm/1=changed'], $sc['findings']);
Matrix::row('... and names the missing role as a rule problem', 'P17', 'scan', true, has($sc['problems'], '"Data manager" is not a role of this project'), json_encode($sc['problems']));
Sim::$roles[0][1] = 'Data manager';   // the tag's name is right again
Matrix::row('... once the name is right again the scan shows the change made meanwhile', 'P17', 'scan', ['1/arm/1=changed'], Sim::scan('ann')['findings']);
$from = Sim::mark(); Sim::save('ann', '1', 'enrol', ['free' => 'after the repair']); Sim::tick();
Matrix::row('... and the next save of the form logs it no second time (it was logged when made)', 'P5', 'audit', [], Sim::findings($from));
world(['site' => fld('enrol', '@UVWRITEONCE={"roles":["Monitor","Data manager"]}')]); start('1', ['site' => 'S1', 'consent' => '2026-01-01']);
array_splice(Sim::$roles, 1, 1);   // the monitor role deleted
Matrix::row('one of two named roles is deleted: the field stays locked for people with neither', 'P5', 'page', ['consent', 'site'], Sim::page('nurse', '1', 'enrol')['locked']);
Matrix::row('... and open for the role that is left', 'P7', 'page', ['consent'], Sim::page('dm', '1', 'enrol')['locked']);
world(); start('1'); Sim::$roles[] = [3, 'Data manager', 'U-XX3']; Sim::$rightsRows['nurse'] = [3, null];
Matrix::row('two roles with the same name: a member of either is let in (the name cannot tell them apart)', 'P7', 'page', ['consent', 'note'], Sim::page('nurse', '1', 'enrol')['locked'], 'docs: use the unique role name');
foreach (['data manager', ' Data  Manager ', "Data\u{A0}manager", "Data manager\u{200B}", 'DATA MANAGER'] as $r) {
    world(); start('1'); Sim::$roles[] = [3, $r, 'U-XX3']; Sim::$rightsRows['nurse'] = [3, null];
    Matrix::row('a second role named ' . json_encode($r, JSON_UNESCAPED_UNICODE) . ' counts as "Data manager" (documented: case and spaces do not matter)', 'P7', 'page', ['consent', 'note'], Sim::page('nurse', '1', 'enrol')['locked']);
}
world(['site' => fld('enrol', '@UVWRITEONCE={"roles":["U-DM1"]}')]); start('1', ['site' => 'S1']);
Sim::$roles[0][1] = 'Anything';
Matrix::row('named by its unique name, a renamed role still opens the field', 'P7', 'page', [], array_values(array_diff(Sim::page('dm', '1', 'enrol')['locked'], ['arm'])));
// a role whose shown name is another role's unique name
world(['site' => fld('enrol', '@UVWRITEONCE={"roles":["U-DM1"]}')]); start('1', ['site' => 'S1']);
Sim::$roles[] = [3, 'U-DM1', 'U-XX3']; Sim::$rightsRows['nurse'] = [3, null];
// WRITEONCE-13, left as it is: a role name is looked up as shown name or unique name; only a person with User Rights can make such a pair
Matrix::row('a role whose shown name is another role\'s unique name opens the field for its own members (Info, not changed)', 'P7', 'page', [], Sim::page('nurse', '1', 'enrol')['locked']);

// ---- 7) deletion, re-creation, rename ------------------------------------------------------------------------------------------------
world(); start('1');
Sim::logRow('1', null, PK . " = '1'", 'nurse', 'DELETE', 'Delete record'); unset(Sim::$data['1']); Sim::tick();
$from = Sim::mark(); start('1', ['consent' => '2026-05-05', 'arm' => '2', 'note' => 'n2']);
Matrix::row('record deleted and made again under the same name: a new history', 'P14', 'audit', [[], []], [Sim::findings($from), why($from)]);
Sim::save('nurse', '1', 'enrol', ['consent' => '2026-06-06']);
Matrix::row('... whose first value locks', 'P14', 'audit', ['consent' => 'changed'], Sim::findings($from));
world(); start('1');
// renamed, the log rows moved to the new name
Sim::$data['9'] = Sim::$data['1']; unset(Sim::$data['1']); Sim::$data['9'][351]['record_id'] = '9';
foreach (Sim::$log->rows as $i => $r) if ($r[2] === '1') Sim::$log->rows[$i][2] = '9';
Sim::logRow('9', 351, PK . " = '9'", 'dm', 'UPDATE', 'Update record'); Sim::tick();
$from = Sim::mark(); Sim::save('nurse', '9', 'enrol', ['consent' => '2026-02-02']);
Matrix::row('record renamed, its log rows moved with it: a change after it is a finding', 'P14', 'audit', [['consent' => 'changed'], []], [Sim::findings($from), why($from)]);
world(); start('1');
Sim::$data['9'] = Sim::$data['1']; unset(Sim::$data['1']);
Sim::logRow('9', 351, PK . " = '9'", 'dm', 'UPDATE', 'Update record'); Sim::tick();
$from = Sim::mark(); Sim::save('nurse', '9', 'enrol', ['consent' => '2026-02-02']);
Matrix::row('record renamed, its log rows left under the old name: a rule problem, documented', 'P14', 'audit', true, has(why($from), 'does not show the record being made'));
// form deleted by a person without the role
world(); start('1'); Sim::save('ann', '1', 'visit', ['v_text' => 'v']); Sim::tick();
Sim::logRow('1', 351, "consent = '',\narm = '',\nnote = '',\nfree = ''", 'nurse', 'DELETE', 'Delete all record data for single form');
foreach (['consent', 'arm', 'note', 'free', 'enrol_complete'] as $f) unset(Sim::$data['1'][351][$f]); Sim::tick();
Matrix::row('form data deleted: the page opens the fields again', 'P14', 'page', [], Sim::page('nurse', '1', 'enrol')['locked']);
Matrix::row('... the scan says cleared', 'P14', 'scan', ['1/arm/1=cleared', '1/consent/1=cleared', '1/note/1=cleared'], Sim::scan('ann')['findings']);
$from = Sim::mark(); Sim::save('nurse', '1', 'enrol', ['consent' => '2026-09-09', 'arm' => '2', 'note' => 'other']); Sim::tick();
Matrix::row('... a new value saved then is "changed" against the old lock', 'P14', 'audit', ['arm' => 'changed', 'consent' => 'changed', 'note' => 'changed'], (function ($x) { ksort($x); return $x; })(Sim::findings($from)));

// ---- 8) set, cleared, set again ----------------------------------------------------------------------------------------------------------
world(); start('1');
Sim::save('dm', '1', 'enrol', ['arm' => '']); Sim::tick();
Matrix::row('the role clears the value: open for everyone', 'P5', 'page', ['consent', 'note'], Sim::page('nurse', '1', 'enrol')['locked']);
$from = Sim::mark(); Sim::save('nurse', '1', 'enrol', ['arm' => '2']); Sim::tick();
Matrix::row('... a nurse sets it again: no finding', 'P5', 'audit', [], Sim::findings($from));
Sim::save('mona', '1', 'enrol', ['arm' => '1']);
Matrix::row('... and the new value is the locked one', 'P7', 'audit', ['arm' => 'changed'], Sim::findings($from));

// ---- 9) repeating instances --------------------------------------------------------------------------------------------------------------------
foreach (['repeating form' => ['enrol' => ''], 'repeating event' => 'WHOLE'] as $l => $rep) {
    world(); Project::$repeating = [351 => $rep];
    Sim::save('ann', '1', 'enrol', ['consent' => '2026-01-01', 'arm' => '1']); Sim::tick();
    Matrix::row("$l: instance 1 locked", 'P5', 'page', ['arm', 'consent'], Sim::page('nurse', '1', 'enrol')['locked']);
    Matrix::row("$l: instance 2, not saved yet, open", 'P5', 'page', [], Sim::page('nurse', '1', 'enrol', ['inst' => 2])['locked']);
    $from = Sim::mark();
    Sim::save('nurse', '1', 'enrol', ['consent' => '2026-02-02', 'arm' => '2'], ['inst' => 2]); Sim::tick();
    Matrix::row("$l: the first save of instance 2 is no finding", 'P5', 'audit', [[], []], [Sim::findings($from), why($from)]);
    Sim::save('nurse', '1', 'enrol', ['consent' => '2026-03-03'], ['inst' => 2]); Sim::tick();
    Matrix::row("$l: the second of instance 2 is one, of instance 2", 'P5', 'audit', '2', (string) (Sim::entries('invalid-id-saved', $from)[0]['instance'] ?? ''));
    $from = Sim::mark(); Sim::save('nurse', '1', 'enrol', ['free' => 'x'], ['inst' => 1]);
    Matrix::row("$l: instance 1 is untouched by it", 'P5', 'audit', [], Sim::findings($from));
}
// ---- 10) values of every shape: a save that writes the same thing is no change; any other is ---------------------------------------------------------
$values = ["It's", 'a "quote"', 'back\\slash', "two\r\nlines", "two\nlines", '<b>bold</b>', '<script>alert(1)</script>', 'é', "e\u{301}", "\u{202E}abc", '😀', '１２', '12,5', '12.50', ' lead', 'trail ', str_repeat('x', 60000),
    "x', y = 'z", "a = 'b'", "[instance = 2]", "__GROUPID__ = '5'", "'", "''", "\\'", '0.0', 'UNKNOWN', "line'\nnext", "ends with quote'", "record_id = '1'", "\\\\", 'NULL', '%_', "tab\there"];
foreach ($values as $v) {
    $short = strlen($v) > 40 ? strlen($v) . ' characters' : json_encode($v, JSON_UNESCAPED_UNICODE);
    world(); start('1', ['note' => $v]);
    $from = Sim::mark(); Sim::save('nurse', '1', 'enrol', ['free' => 'again']); Sim::tick();
    Matrix::row("value $short kept: no finding, no rule problem", 'P5', 'audit', [[], []], [Sim::findings($from), why(0)]);
    $from = Sim::mark(); Sim::save('nurse', '1', 'enrol', ['note' => $v . 'Z']); Sim::tick();
    Matrix::row("value $short changed: a finding", 'P5', 'audit', ['note' => 'changed'], Sim::findings($from));
}
// only the letter case, only an accent, only spaces inside
foreach ([['abc', 'ABC'], ['José', 'Jose'], ['a b', 'a  b'], ['12.5', '12.50'], ["e\u{301}", 'é']] as $c) {
    world(); start('1', ['note' => $c[0]]); $from = Sim::mark(); Sim::save('nurse', '1', 'enrol', ['note' => $c[1]]);
    Matrix::row('"' . $c[0] . '" to "' . $c[1] . '" is a change', 'P5', 'audit', ['note' => 'changed'], Sim::findings($from));
}
// ---- 11) the same value put back ---------------------------------------------------------------------------------------------------------------------------
world(); start('1'); Sim::save('nurse', '1', 'enrol', ['consent' => '2026-02-02']); Sim::tick();
$from = Sim::mark(); Sim::save('nurse', '1', 'enrol', ['consent' => '2026-01-01']);
Matrix::row('the locked value put back by a person without a role: the finding is settled', 'P5', 'audit', [[], []], [Sim::findings($from), Sim::scan('ann')['findings']]);
world(); start('1'); Sim::save('nurse', '1', 'enrol', ['consent' => '2026-02-02'], ['hook' => false]); Sim::tick(); Sim::save('nurse', '1', 'enrol', ['consent' => '2026-01-01'], ['hook' => false]);
Matrix::row('changed and put back by import before anybody looked: nothing is reported (the audit judges the current value only)', 'P17', 'scan', [], Sim::scan('ann')['findings']);

// ---- 12) record names -----------------------------------------------------------------------------------------------------------------------------------------
foreach (["O'Neil 1", 'a "b"', 'É-1', str_repeat('r', 100), '007', 'a b', '<b>1</b>', '1%', '_', '149'] as $rec) {
    world(); start($rec); $from = Sim::mark(); Sim::save('nurse', $rec, 'enrol', ['consent' => '2026-02-02']);
    $n = Sim::notice('nurse');
    Matrix::row('record ' . json_encode(substr($rec, 0, 12), JSON_UNESCAPED_UNICODE) . ': locked, found, named escaped in the notice', 'P5', 'audit', [3, ['consent' => 'changed'], [], true],
        [count(Sim::page('nurse', $rec, 'enrol')['locked']), Sim::findings($from), why($from), strpos($n, 'Record <b>' . htmlspecialchars($rec, ENT_QUOTES, 'UTF-8') . '</b>') !== false]);
}

// ---- 13) the log entry of each change, also when the same wrong value comes back -------------------------------------------------------------------------------
foreach (['raw', 'hashed', 'none'] as $mode) {
    world([], ['log-values' => $mode]); start('1');
    Sim::save('nurse', '1', 'enrol', ['arm' => '2']); Sim::tick(); Sim::save('dm', '1', 'enrol', ['arm' => '1']); Sim::tick();
    $from = Sim::mark(); Sim::save('mona', '1', 'enrol', ['arm' => '2']); $e = Sim::entries('invalid-id-saved', $from); Sim::tick();
    Matrix::row("log $mode: changed, put back by the role, changed to the same wrong value by another person: a second entry that names them", 'P5', 'audit', [1, true],
        [count($e), isset($e[0]['changed_by']) && ($mode === 'none' ? strlen($e[0]['changed_by']) === 64 : $e[0]['changed_by'] === 'mona')]);
    $from = Sim::mark(); for ($i = 0; $i < 3; $i++) { Sim::save('ann', '1', 'enrol', ['free' => 'x' . $i]); Sim::tick(); }
    Matrix::row("log $mode: three later saves by others write no further entry", 'P5', 'audit', 0, count(Sim::entries('invalid-id-saved', $from)));
}

// ---- 14) a value REDCap's randomisation puts in ---------------------------------------------------------------------------------------------------------------------
foreach (['UPDATE' => 'logged as a data save', 'MANAGE' => 'logged as a "Randomize record" row only'] as $verb => $l) {
    world(); Sim::save('ann', '1', 'enrol', ['consent' => '2026-01-01']); Sim::tick();
    Sim::logRow('1', 351, "arm = '2'", 'nurse', $verb, 'Randomize record'); Sim::$data['1'][351]['arm'] = '2'; Sim::tick();
    Matrix::row("allocation $l: the page locks it", 'P5', 'page', ['arm', 'consent'], Sim::page('nurse', '1', 'enrol')['locked']);
    $from = Sim::mark(); Sim::save('nurse', '1', 'enrol', ['arm' => '1']);
    if ($verb === 'UPDATE') Matrix::row("allocation $l: a change over it is a finding", 'P5', 'audit', ['arm' => 'changed'], Sim::findings($from));
    // WRITEONCE-11, not fixed (how REDCap 17 logs an allocation is not known): the guide now says the change goes unseen
    else Matrix::row("allocation $l: a change over it goes unseen, as the guide now says (open, unproven live)", 'P5', 'audit', false, Sim::findings($from) !== [] || why($from) !== [],
        'docs changed for WRITEONCE-11');
}
// ---- 15) a record made by a public survey, with the row as REDCap 17.0.6 writes it (live, project 177, records 2, 3 and 4) ------------------------------------------------
foreach (['a date, a radio and a Notes field' => ['consent' => '2026-01-01', 'arm' => '1', 'free' => 'plain words'], 'a date and a radio' => ['consent' => '2026-01-01', 'arm' => '1'], 'a radio only' => ['arm' => '1']] as $l => $page) {
    world(); Sim::save('anon', '1', 'enrol', $page, ['via' => 'survey']); Sim::tick();
    Matrix::row("survey record, $l: the page locks it", 'P16', 'page', true, in_array('arm', Sim::page('nurse', '1', 'enrol')['locked'], true));
    $from = Sim::mark(); Sim::save('nurse', '1', 'enrol', ['arm' => '2'], ['via' => 'form']); Sim::tick();
    Matrix::row("survey record, $l: a later change of a locked value is a finding", 'P5', 'audit', ['arm' => 'changed'], Sim::findings($from));
    Matrix::row("survey record, $l: the person who saved is told", 'P5', 'page', true, strpos(Sim::notice('nurse'), 'uv-after-save-notice') !== false);
    Matrix::row("survey record, $l: the scan finds it", 'P17', 'scan', 1, count(Sim::scan('ann')['findings']));
}
Matrix::done('rights_writeonce_bypass_php');
