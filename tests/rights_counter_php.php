<?php
/**
 * rights_counter_php.php - @UVCOUNTER for every kind of person (P1 to P20 of
 * the tag tests of 2026-12-12), on the small REDCap of
 * tests/support/rights_counter_harness.php.
 *
 * Part 1 saves, opens, audits and scans as each person. Part 2 walks the
 * settings. Part 3 holds one check for each defect found; those fail on
 * version 2.6.2, and name the finding (COUNTER-n of the report).
 *
 * Run:  php tests/rights_counter_php.php [matrix.csv]
 * With a file name, every check is also written as a row of the matrix.
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require __DIR__ . '/support/rights_counter_harness.php';

ini_set('session.use_cookies', '0');
ini_set('session.save_path', sys_get_temp_dir());
ini_set('session.cache_limiter', '');
@session_start();

$ROWS = [];
$N = 0; $BAD = []; $KNOWN = [];
/** One check, and its row of the matrix. $finding: the defect this check shows. */
function t($case, $person, $surface, $expected, $actual, $pass, $finding = '')
{
    global $ROWS, $N, $BAD, $KNOWN;
    $N++;
    $txt = function ($x) { return is_string($x) ? $x : json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); };
    foreach (explode(' ', $person) as $p) {
        $ROWS[] = [$case, $p, $surface, $txt($expected), $txt($actual), $pass ? 'pass' : 'fail', 'tests/rights_counter_php.php' . ($finding !== '' ? ' (' . $finding . ')' : '')];
    }
    if ($pass) return;
    if ($finding !== '') { $KNOWN[$finding][] = "$case [$person/$surface]: wanted " . $txt($expected) . ', got ' . $txt($actual); return; }
    $BAD[] = "$case [$person/$surface]: wanted " . $txt($expected) . ', got ' . $txt($actual);
    echo 'FAIL: ' . end($BAD) . "\n";
}
function same($case, $person, $surface, $expected, $actual, $finding = '') { t($case, $person, $surface, $expected, $actual, $expected === $actual, $finding); }

/** The note the next page shows, as text, and nothing left for the page after it. */
function notice($m)
{
    ob_start(); $m->redcap_every_page_top(RC::PID); $h = ob_get_clean();
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace(['<li>', '</li>'], [' ', ' '], $h)), ENT_QUOTES, 'UTF-8')));
}
function outcomes($m) { $o = []; foreach (rcLogged($m, 'uvalidate-counter') as $e) $o[] = $e['field'] . '=' . $e['outcome'] . (isset($e['value']) ? ':' . $e['value'] : ''); return implode(' ', $o); }
/** The page of one form, and the configuration it carries. */
function page($rec, $form, $survey = false, $event = 351, $instance = 1)
{
    $m = rcModule();
    ob_start();
    if ($survey) $m->redcap_survey_page_top(RC::PID, $rec, $form, $event, null, 'hash', null, $instance);
    else $m->redcap_data_entry_form_top(RC::PID, $rec, $form, $event, null, $instance);
    $html = ob_get_clean();
    $cfg = preg_match('~id="inspire-validator-config"[^>]*>(.*?)</script>~s', $html, $x) ? json_decode($x[1], true) : null;
    return ['html' => $html, 'cfg' => $cfg];
}
function counterRule($page) { foreach (isset($page['cfg']['rules']) ? $page['cfg']['rules'] : (is_array($page['cfg']) ? $page['cfg'] : []) as $r) if (is_array($r) && isset($r['type']) && $r['type'] === 'counter') return $r; return null; }

const ALLF = ['screen_form', 'visit_form', 'extra_form'];
/** A person with one code on every form, or a code per form. */
function person($codes = '130', $group = null, array $more = [], array $flags = [])
{
    $forms = is_array($codes) ? $codes : array_fill_keys(ALLF, $codes);
    return $flags + ['rights' => ['forms' => $forms, 'group_id' => $group, 'expiration' => ''] + $more];
}
function project()
{
    RC::reset();
    unset($_SESSION['uvalidate_after_save_' . RC::PID]);
    RC::$events = [351 => ['name' => 'event_1_arm_1', 'arm' => 1, 'forms' => ALLF]];
    RC::$groups = [7 => 'north', 8 => 'south', 9 => 'east'];
    RC::$dict = [
        'record_id' => rcF('screen_form'), 'eligible' => rcF('screen_form', '', '', 'yesno'), 'nid' => rcF('screen_form'),
        // on the saved form; on another form, read through "when"; per group; per person
        'c_all' => rcF('screen_form', '@UVCOUNTER'),
        'c_visit' => rcF('visit_form', '@UVCOUNTER={"when":"[eligible]=\'1\'"}'),
        'c_dag' => rcF('visit_form', '@UVCOUNTER={"when":"[eligible]=\'1\'","scope":"dag","format":"{dag}-{seq:4}"}'),
        'c_key' => rcF('visit_form', '@UVCOUNTER={"when":"[eligible]=\'1\'","key":["nid"]}'),
        'v' => rcF('visit_form'), 'x' => rcF('extra_form'),
    ];
}

// ---------------------------------------------------------------------------
// Part 1. Every kind of person
// ---------------------------------------------------------------------------

$NEW = ['none' => '128', 'read' => '129', 'edit' => '130', 'survey' => '138', 'delete' => '146', 'both' => '154'];
$OLD = ['none' => '0', 'read' => '2', 'edit' => '1', 'survey' => '3', 'delete' => '1', 'both' => '3'];
$PEOPLE = [];
foreach (['new' => $NEW, 'old' => $OLD] as $gen => $c) {
    $e = $c['edit']; $n = $c['none']; $r = $c['read'];
    $PEOPLE += [
        "P1 administrator, no group ($gen)" => ['super' => true, 'design' => true] + person($e),
        "P3 design rights, no group ($gen)" => ['design' => true] + person($e),
        "P4 design rights, in a group ($gen)" => ['design' => true] + person($e, 7),
        "P5 no design rights, no group ($gen)" => person($e),
        "P6 no design rights, in a group ($gen)" => person($e, 7),
        "P7 a role, no group ($gen)" => person($e, null, ['role_id' => 3, 'role_name' => 'Clerks', 'unique_role_name' => 'U-1']),
        "P8 a role, in a group ($gen)" => person($e, 7, ['role_id' => 3, 'role_name' => 'Clerks', 'unique_role_name' => 'U-1']),
        "P11 no access to the counter form ($gen)" => person(['screen_form' => $e, 'visit_form' => $n, 'extra_form' => $n], 7),
        "P11 read only on the counter form ($gen)" => person(['screen_form' => $e, 'visit_form' => $r, 'extra_form' => $r], 7),
        "P11 edit survey responses on the counter form ($gen)" => person(['screen_form' => $c['survey'], 'visit_form' => $c['survey'], 'extra_form' => $e]),
        "P11 delete on the counter form ($gen)" => person(['screen_form' => $c['delete'], 'visit_form' => $c['delete'], 'extra_form' => $e]),
        "P11 all rights on the counter form ($gen)" => person($c['both'], 8),
        "P12 integers ($gen)" => person((int) $e, 7),
        "P13 no export rights ($gen)" => person($e, 7, ['data_export_tool' => '0', 'data_export_instruments' => '[screen_form,0][visit_form,0]']),
        "P13 de-identified export ($gen)" => person($e, 7, ['data_export_tool' => '2']),
        "P13 identifiers removed ($gen)" => person($e, 7, ['data_export_tool' => '3']),
        "P13 full export ($gen)" => person($e, 7, ['data_export_tool' => '1']),
        "P14 no create, rename or delete ($gen)" => person($e, 7, ['record_create' => '0', 'record_rename' => '0', 'record_delete' => '0']),
        "P14 may lock ($gen)" => person($e, 7, ['lock_record' => '2']),
        "P15 expired ($gen)" => ['rights' => ['expiration' => '2020-01-01'] + person($e, 7)['rights']],
    ];
}
$PEOPLE += [
    'P12 codes of both generations' => person(['screen_form' => '130', 'visit_form' => '1', 'extra_form' => '0'], 7),
    'P12 an unknown code' => person(['screen_form' => '130', 'visit_form' => '999', 'extra_form' => '1'], 7),
    'P12 the counter form missing' => person(['screen_form' => '130'], 7),
    'P12 an empty list of forms' => person([], 7),
    'P15 removed while the page was open' => ['rights' => null],
    'P20 capitals' => person('130', 7), 'P20 dots' => person('130', 7), 'P20 e-mail' => person('130', 7),
    'P20 accents' => person('130', 7), 'P20 digits' => person('130', 7),
];
$NAMES = ['P20 capitals' => 'JDoe', 'P20 dots' => 'j.doe.1', 'P20 e-mail' => 'j.doe+x@example.org', 'P20 accents' => 'josé', 'P20 digits' => '1000234'];

// 1a. the same three records saved by each person, for each way getData answers a person in a group
$groupOf = ['1' => 7, '2' => 8, '3' => null, '4' => 7];
$want = ['c_all' => ['1', '2', '3', '4'], 'c_visit' => ['1', '2', '3', '4'],
    'c_dag' => ['north-0001', 'south-0001', '-0001', 'north-0002'], 'c_key' => ['1', '2', '3', '1']];
foreach ($PEOPLE as $name => $p) {
    $tag = strtok($name, ' ');
    $grouped = !empty($p['rights']['group_id']) && empty($p['super']);
    foreach ($grouped ? ['all+col', 'all', 'own+col', 'own'] : ['all+col'] as $mode) {
        project();
        $u = isset($NAMES[$name]) ? $NAMES[$name] : 'clerk';
        RC::$people = [$u => $p]; RC::$user = $u; RC::$groupMode = $mode;
        // a person in a group sees only its own records where REDCap answers so
        $mine = $grouped && strpos($mode, 'own') === 0 ? (int) $p['rights']['group_id'] : null;
        $exp = []; $got = []; $dagCount = [];
        $seen = [];
        $texts = []; $errs = [];
        foreach ($groupOf as $rec => $g) {
            if ($mine !== null && $g !== $mine) continue;
            $nid = ['1' => 'A1', '2' => 'B2', '3' => 'C3', '4' => 'a1'][$rec];
            $m = rcSave($rec, 'screen_form', ['eligible' => '1', 'nid' => $nid], ['dag' => $g]);
            $texts[] = notice($m);
            foreach (rcLogged($m, 'uvalidate-audit-error') as $x) $errs[] = $x;
            $k = count($seen) + 1;
            $gk = $g === null ? '' : RC::$groups[$g]; $dagCount[$gk] = (isset($dagCount[$gk]) ? $dagCount[$gk] : 0) + 1;
            $key = strtolower($nid);
            $isNew = !isset($seen[$key]); if ($isNew) $seen[$key] = count($seen) + 1;
            $nth = count($got) + 1;
            $exp[$rec] = [(string) $nth, (string) $nth, $gk . '-' . str_pad((string) $dagCount[$gk], 4, '0', STR_PAD_LEFT), (string) $seen[$key]];
            $got[$rec] = [RC::val($rec, 'c_all'), RC::val($rec, 'c_visit'), RC::val($rec, 'c_dag'), RC::val($rec, 'c_key')];
        }
        same("numbers of four counters, REDCap answers \"$mode\": $name", $tag, 'save', $exp, $got);
        same("no error in the module log: $name", $tag, 'audit', [], $errs);
        // the scan, started by that person
        $scan = rcScan();
        same("the scan of those records finds nothing: $name ($mode)", $tag, 'scan', [], $scan['found']);
    }
}

// 1b. what the person is told after the save: only what their rights let them see
foreach (['new' => $NEW, 'old' => $OLD] as $gen => $c) foreach (['none', 'read', 'edit', 'survey', 'delete'] as $level) {
    project();
    RC::$people = ['clerk' => person(['screen_form' => $c['edit'], 'visit_form' => $c[$level], 'extra_form' => $c['edit']], 7)]; RC::$user = 'clerk';
    $m = rcSave('1', 'screen_form', ['eligible' => '1', 'nid' => 'A1'], ['dag' => 7]);
    $n = notice($m);
    $told = strpos($n, 'north-0001') !== false;
    if ($level === 'none') t("the note after the save tells a number of a form with no access ($gen codes)", 'P11', 'page', 'no text from visit_form', $n, !$told);
    else t("the note after the save tells the number, form right \"$level\" ($gen codes)", 'P11', 'page', 'north-0001 told', $n, $told);
    $flag = null; foreach (rcLogged($m, 'uvalidate-counter') as $e) if ($e['field'] === 'c_dag') $flag = isset($e['saver_may_edit']) ? $e['saver_may_edit'] : '1';
    same("the module log says whether the saver may edit the counter form, right \"$level\" ($gen codes)", 'P11', 'audit', in_array($level, ['none', 'read'], true) ? '0' : '1', $flag);
}

// 1c. P2: an administrator viewing the project as a clerk is the clerk to the framework's user object
project();
RC::$people = ['clerk' => person('130', 7), 'admin' => ['super' => true, 'design' => true]]; RC::$user = 'clerk';
rcSave('1', 'screen_form', ['eligible' => '1', 'nid' => 'A'], ['dag' => 7]);
RC::$user = 'admin';
rcSave('2', 'screen_form', ['eligible' => '1', 'nid' => 'B'], ['dag' => 7]);
same('an administrator viewing as a clerk, then as themselves: one count', 'P2', 'save', ['north-0001', 'north-0002'], [RC::val('1', 'c_dag'), RC::val('2', 'c_dag')]);
same('the scan after both', 'P2', 'scan', [], rcScan()['found']);

// 1d. P9: a person who switches group while the page is open; the record's group counts, not the person's
project();
RC::$people = ['clerk' => person('130', 7)]; RC::$user = 'clerk';
$open = rcOpen('1', 'screen_form');
RC::$people['clerk']['rights']['group_id'] = 8;                 // switched in another tab
rcSave('1', 'screen_form', ['eligible' => '1', 'nid' => 'A'], ['dag' => 8, 'page' => $open]);
same('switched to south before the save: the number is of the group the record is in', 'P9', 'save', 'south-0001', RC::val('1', 'c_dag'));
RC::$people['clerk']['rights']['group_id'] = 9;                 // switched again, the record stays in south
rcSave('1', 'screen_form', ['eligible' => '1', 'nid' => 'A2']);
same('switched to east, the record stays in south: the number stays', 'P9', 'save', 'south-0001', RC::val('1', 'c_dag'));
foreach (['own', 'own+col'] as $mode) {
    RC::$groupMode = $mode;
    notice(rcModule());                                                                  // nothing left of earlier saves
    $m = rcSave('5', 'screen_form', ['eligible' => '1', 'nid' => 'Z'], ['dag' => 8]);   // a record REDCap no longer shows the person
    $said = array_map(function ($x) { return isset($x['reason']) ? $x['reason'] : '?'; }, rcLogged($m, 'uvalidate-audit-error'));
    same("the person is in east, REDCap shows them no record of south ($mode): no number, and the log says it", 'P9', 'audit', ['', ['record-unseen']], [RC::val('5', 'c_dag'), $said]);
    same("the person is told that no number was given ($mode)", 'P9', 'page', true, notice($m) !== '');
    unset(RC::$data['5'], RC::$dag['5']);
}

// 1e. P10: records of other groups, of none, and moved
project();
RC::$people = ['clerk' => person('130')]; RC::$user = 'clerk';
$open = rcOpen('1', 'screen_form');
rcSave('1', 'screen_form', ['eligible' => '1', 'nid' => 'A'], ['dag' => 7]);
RC::setDag('1', 8);
rcSave('1', 'screen_form', []);
same('moved from north to south after the number: the number stays', 'P10', 'save', 'north-0001', RC::val('1', 'c_dag'));
same('and is no finding', 'P10', 'scan', [], rcScan()['found']);
rcSave('2', 'screen_form', ['eligible' => '0', 'nid' => 'B'], ['dag' => 7]);
$open = rcOpen('2', 'screen_form'); RC::setDag('2', 8);
rcSave('2', 'screen_form', ['eligible' => '1'], ['page' => $open]);
same('moved while the page was open, then counted: numbered in the new group', 'P10', 'save', 'south-0001', RC::val('2', 'c_dag'));
rcSave('3', 'screen_form', ['eligible' => '1', 'nid' => 'C'], ['dag' => null]);
same('in no group: a count of its own, {dag} is empty', 'P10', 'save', '-0001', RC::val('3', 'c_dag'));
RC::setDag('3', 7); rcSave('3', 'screen_form', []);
same('put into a group after the number: the number stays', 'P10', 'save', '-0001', RC::val('3', 'c_dag'));

// 1f. P14: a locked counter form
project();
RC::$people = ['clerk' => person('130', 7)]; RC::$user = 'clerk';
RC::$locked = ['1|351|visit_form|1'];
$m = rcSave('1', 'screen_form', ['eligible' => '1', 'nid' => 'A'], ['dag' => 7]);
$n = notice($m);
same('the counter form is locked: the counter of the open form still gets its number', 'P14', 'save', '1', RC::val('1', 'c_all'));
same('the locked form is not written', 'P14', 'save', ['', '', ''], [RC::val('1', 'c_visit'), RC::val('1', 'c_dag'), RC::val('1', 'c_key')]);
t('the note does not say a number was written that was not', 'P14', 'page', 'no "was given the number north-0001." for visit_form, and "could not be written"', $n,
    strpos($n, 'north-0001.') === false && strpos($n, 'north-0001, but it could not be written') !== false);
same('the module log says that the numbers were not written', 'P14', 'audit', true, (bool) rcLogged($m, 'uvalidate-audit-error'));
RC::$locked = [];
rcSave('1', 'screen_form', []);
same('unlocked: the next save writes the same numbers', 'P14', 'save', ['1', 'north-0001', '1'], [RC::val('1', 'c_visit'), RC::val('1', 'c_dag'), RC::val('1', 'c_key')]);
// the same with the counter that reads nothing of the others: one locked form and one open form
project(); RC::$people = ['clerk' => person('130', 7)]; RC::$user = 'clerk';
RC::$dict = ['record_id' => rcF('screen_form'), 'e' => rcF('screen_form'), 'c_here' => rcF('screen_form', '@UVCOUNTER={"when":"[e]=\'1\'"}'), 'c_lock' => rcF('visit_form', '@UVCOUNTER={"when":"[e]=\'1\'"}')];
RC::$locked = ['1|351|visit_form|1'];
for ($i = 0; $i < 3; $i++) $m = rcSave('1', 'screen_form', ['e' => '1']);
same('one counter on a locked form, one on the open form, saved three times: the open form shows its number', 'P14', 'save', '1', RC::val('1', 'c_here'));
same('and the audit has no "unwritten" for the open form', 'P14', 'audit', false, in_array('c_here:unwritten', rcFindings($m), true));

// 1g. P15: rights that cannot be read
project();
RC::$people = ['clerk' => person('130', 7)]; RC::$user = 'clerk'; RC::$rightsThrow = true;
$m = rcSave('1', 'screen_form', ['eligible' => '1', 'nid' => 'A'], ['dag' => 7]);
same('REDCap cannot read the rights: the numbers are given', 'P15', 'save', ['1', 'north-0001'], [RC::val('1', 'c_all'), RC::val('1', 'c_dag')]);
$n = notice($m);
t('REDCap cannot read the rights: the note tells no number of another form', 'P15', 'page', 'no north-0001', $n, strpos($n, 'north-0001') === false);
RC::$rightsThrow = false;

// 1h. P16: survey respondents
project();
RC::$surveys = ['visit_form' => 5, 'screen_form' => 4];
RC::$user = null;
foreach (['0', '1'] as $st) {
    $m = rcSave('1', 'screen_form', ['eligible' => '1', 'nid' => 'A'], ['dag' => 7, 'survey' => 'HASH', 'status' => $st]);
    same("survey page left with status $st: no number yet", 'P16', 'survey', '', RC::val('1', 'c_all'));
}
$m = rcSave('1', 'screen_form', ['eligible' => '1', 'nid' => 'A'], ['survey' => 'HASH', 'status' => '2']);
same('survey finished: numbered', 'P16', 'survey', ['1', 'north-0001'], [RC::val('1', 'c_all'), RC::val('1', 'c_dag')]);
same('no note is kept for anybody', 'P16', 'survey', '', notice($m));
RC::$user = 'admin'; RC::$people = ['admin' => ['super' => true, 'design' => true]];
$m = rcSave('2', 'screen_form', ['eligible' => '1', 'nid' => 'B'], ['survey' => 'HASH', 'status' => '2']);
same('a survey finished in a browser where an administrator is signed in: numbered, no note', 'P16', 'survey', ['2', ''], [RC::val('2', 'c_all'), notice($m)]);
$pg = page('1', 'screen_form', true);
t('the survey page source holds neither the number nor the settings of the counter', 'P16', 'survey', 'no number, no "when", no "key"', counterRule($pg), $pg['cfg'] !== null && strpos(json_encode(counterRule($pg)), 'counterWhen') === false && strpos($pg['html'], 'north-0001') === false);
RC::$user = null;
$m = rcSave('3', 'screen_form', ['eligible' => '1', 'nid' => 'C', 'c_all' => '777'], ['survey' => 'HASH', 'status' => '2']);
same('a respondent posts a number of their own into the hidden field: kept, and reported', 'P16', 'survey', ['777', true], [RC::val('3', 'c_all'), in_array('c_all:differs', rcFindings($m), true)]);
$m = rcSave('4', 'screen_form', ['eligible' => '1', 'nid' => 'A'], ['survey' => 'HASH', 'status' => '2']);
same('a respondent who was counted before learns nothing from the page', 'P16', 'survey', '', notice($m));
// scope user
RC::$dict['c_user'] = rcF('screen_form', '@UVCOUNTER={"scope":"user"}');
$m = rcSave('5', 'screen_form', [], ['survey' => 'HASH', 'status' => '2']);
same('scope user, a survey: no number', 'P16', 'survey', '', RC::val('5', 'c_user'));
RC::$user = 'clerk'; RC::$people = ['clerk' => person('130')];
rcSave('5', 'screen_form', []);
same('and a later save by a person numbers it', 'P16', 'save', '1', RC::val('5', 'c_user'));

// 1i. P17: no page
project();
RC::$user = null;
RC::put('1', 351, 'record_id', '1'); RC::put('1', 351, 'eligible', '1'); RC::put('1', 351, 'nid', 'A'); RC::put('1', 351, 'screen_form_complete', '2'); RC::setDag('1', 7);
RC::$history[] = [time(), 'INSERT', '1', 351, 1, 'screen_form'];
RC::$people = ['designer' => ['design' => true] + person('130', 7)]; RC::$user = 'designer';
$s = rcScan();
same('Data Import Tool (no hook): the scan of a designer lists each counter field of the record', 'P17', 'scan',
    ['1/351/1 c_all:not-numbered', '1/351/1 c_dag:not-numbered', '1/351/1 c_key:not-numbered', '1/351/1 c_visit:not-numbered'], $s['found']);
RC::$user = null;
$m = rcModule(); $m->redcap_save_record(RC::PID, '1', null, 351, 7, null, null, 1);     // an API save that runs the hook names no form
same('API with the hook, no form named: every counter of the event numbers', 'P17', 'import', ['1', '1', 'north-0001', '1'], [RC::val('1', 'c_all'), RC::val('1', 'c_visit'), RC::val('1', 'c_dag'), RC::val('1', 'c_key')]);
same('and keeps no note', 'P17', 'import', '', notice($m));
RC::put('2', 351, 'record_id', '2'); RC::put('2', 351, 'eligible', '1'); RC::put('2', 351, 'c_all', '1'); RC::put('2', 351, 'screen_form_complete', '0');
RC::$user = 'designer';
$s = rcScan();
same('an import that writes a number another record holds: the scan says so', 'P17', 'scan', true, in_array('2/351/1 c_all:differs', $s['found'], true));
$m = rcSave('2', 'screen_form', ['nid' => 'B']);
same('and the next save keeps it and reports it', 'P17', 'audit', ['1', true], [RC::val('2', 'c_all'), in_array('c_all:differs', rcFindings($m), true)]);

// 1j. P18: double data entry
project();
RC::$people = ['one' => person('130', null, ['double_data' => '1']), 'two' => person('130', null, ['double_data' => '2']), 'rev' => person('130')];
RC::$user = 'one'; rcSave('1--1', 'screen_form', ['eligible' => '1', 'nid' => 'A']);
RC::$user = 'two'; rcSave('1--2', 'screen_form', ['eligible' => '1', 'nid' => 'A']);
RC::$user = 'rev'; $m = rcSave('1', 'screen_form', ['eligible' => '1', 'nid' => 'A', 'c_all' => '1']);
same('double data entry: one participant takes one number', 'P18', 'save', [RC::val('1--1', 'c_all')], array_values(array_unique([RC::val('1--1', 'c_all'), RC::val('1--2', 'c_all')])), 'COUNTER-DDE');
same('the merged record holds its number with no finding', 'P18', 'audit', [], rcFindings($m), 'COUNTER-DDE');
same('with "key" the two entries and the merged record share one number', 'P18', 'save', ['1', '1', '1'], [RC::val('1--1', 'c_key'), RC::val('1--2', 'c_key'), RC::val('1', 'c_key')]);

// 1k. P19: the module does not ask the project's status
foreach (['development' => '0', 'production' => '1', 'analysis or cleanup' => '2'] as $st => $code) {
    project(); RC::$people = ['clerk' => person('130', 7)]; RC::$user = 'clerk';
    rcSave('1', 'screen_form', ['eligible' => '1', 'nid' => 'A'], ['dag' => 7]);
    same("project in $st: numbered", 'P19', 'save', 'north-0001', RC::val('1', 'c_dag'));
}
// moving to production with "delete all records": the count goes on
RC::$data = []; RC::$dag = []; RC::$history[] = [time() + 1, 'ERASE', null, null, null, null]; RC::$clock = time() + 5;
$m = rcSave('1', 'screen_form', ['eligible' => '1', 'nid' => 'A'], ['dag' => 7]);
same('moved to production, all test records erased: record 1 gets the next number', 'P19', 'save', ['2', 'north-0002'], [RC::val('1', 'c_all'), RC::val('1', 'c_dag')]);

// 1l. P20: one person, two spellings of the username
project();
RC::$dict = ['record_id' => rcF('screen_form'), 'c_user' => rcF('screen_form', '@UVCOUNTER={"scope":"user"}')];
RC::$people = ['jdoe' => person('130'), 'JDoe' => person('130'), 'josé' => person('130'), 'jose' => person('130'), '1000234' => person('130')];
$got = [];
foreach (['jdoe' => '1', 'JDoe' => '2', 'josé' => '3', 'jose' => '4', '1000234' => '5'] as $u => $rec) { RC::$user = (string) $u; rcSave($rec, 'screen_form', []); $got[] = RC::val($rec, 'c_user'); }
same('scope user: josé, jose and an all-digit name each count for themselves', 'P20', 'save', ['1', '1', '1'], array_slice($got, 2));
same('scope user: jdoe and JDoe are one person to REDCap, so one count', 'P20', 'save', ['1', '2'], array_slice($got, 0, 2), 'COUNTER-USERCASE');

// ---------------------------------------------------------------------------
// Part 2. The page, the settings, and the life of a record
// ---------------------------------------------------------------------------

// 2a. the page: what a data entry form carries
project(); RC::$people = ['clerk' => person('130', 7)]; RC::$user = 'clerk';
$pg = page('1', 'visit_form');
t('the page rule carries the field and nothing of the settings or of other records', 'P6', 'page', 'fields only', counterRule($pg),
    counterRule($pg) !== null && !array_intersect(array_keys(counterRule($pg)), ['counterWhen', 'counterKey', 'counterWith', 'counterScope', 'counterFormat']));

/** Save records r1, r2, ... with the given values and return what the counter field holds. */
function runCounter($ann, array $rows, array $dict = [], array $opts = [])
{
    project(); RC::$people = ['clerk' => person('130')]; RC::$user = 'clerk';
    RC::$dict = $dict + ['record_id' => rcF('screen_form'), 'e' => rcF('screen_form'), 'a' => rcF('screen_form', '', 'number'), 'b' => rcF('screen_form'),
        'id' => rcF('screen_form'), 'c' => rcF('screen_form', $ann)];
    if (isset($opts['init'])) $opts['init']();
    $out = []; $i = 0;
    foreach ($rows as $v) {
        $i++;
        $rec = isset($v['rec']) ? $v['rec'] : 'r' . $i;
        $o = []; if (array_key_exists('dag', $v)) $o['dag'] = $v['dag'];
        if (isset($v['user'])) RC::$user = $v['user'];
        if (isset($opts['settings'])) $o['settings'] = $opts['settings'];
        unset($v['rec'], $v['dag'], $v['user']);
        $m = rcSave($rec, 'screen_form', $v, $o);
        $out[] = RC::val($rec, 'c');
    }
    $GLOBALS['last'] = $m;
    return $out;
}
$SET = [
    ['every record', '@UVCOUNTER', [[], [], []], ['1', '2', '3']],
    ['empty settings', '@UVCOUNTER={}', [[], []], ['1', '2']],
    ['when, not met then met', '@UVCOUNTER={"when":"[e]=\'1\'"}', [['e' => '0'], ['e' => '1'], ['e' => ''], ['e' => '1']], ['', '1', '', '2']],
    ['from 501', '@UVCOUNTER={"from":501}', [[], []], ['501', '502']],
    ['from 0', '@UVCOUNTER={"from":0}', [[], []], ['0', '1']],
    ['from 1,000,000,000', '@UVCOUNTER={"from":1000000000,"format":"N{seq:12}"}', [[], []], ['N001000000000', 'N001000000001']],
    ['padding grows past its width', '@UVCOUNTER={"from":99,"format":"S-{seq:2}"}', [[], []], ['S-99', 'S-100']],
    ['format with unicode text', '@UVCOUNTER={"format":"Étude {seq:3}"}', [[], []], ['Étude 001', 'Étude 002']],
    ['with a blank value waits', '@UVCOUNTER={"with":["b"]}', [['b' => ''], ['b' => 'f'], ['b' => 'F '], ['b' => 'm']], ['', '1', '2', '1']],
    ['with, case sensitive', '@UVCOUNTER={"with":["b"],"caseSensitive":true}', [['b' => 'f'], ['b' => 'F']], ['1', '1']],
    ['key repeats the number', '@UVCOUNTER={"key":["id"]}', [['id' => 'X'], ['id' => ' x '], ['id' => 'y'], ['id' => '']], ['1', '1', '2', '']],
    ['key, repeat none', '@UVCOUNTER={"key":["id"],"repeat":"none"}', [['id' => 'X'], ['id' => 'x'], ['id' => 'y']], ['1', '', '2']],
    ['key with accents and full-width digits are other people', '@UVCOUNTER={"key":["id"]}', [['id' => 'José'], ['id' => "Jose\u{301}"], ['id' => '１２'], ['id' => '12']], ['1', '2', '3', '4']],
    ['key of 2 fields', '@UVCOUNTER={"key":["id","b"]}', [['id' => '1', 'b' => '23'], ['id' => '12', 'b' => '3'], ['id' => '1', 'b' => '23']], ['1', '2', '1']],
    ['key of 1,000 characters', '@UVCOUNTER={"key":["id"]}', [['id' => str_repeat('x', 1000)], ['id' => str_repeat('x', 999) . 'y'], ['id' => str_repeat('x', 1000)]], ['1', '2', '1']],
    ['record names with spaces, quotes, accents and 100 characters', '@UVCOUNTER', [['rec' => "O'Neil \"x\""], ['rec' => 'Zoë 1'], ['rec' => str_repeat('r', 100)], ['rec' => str_repeat('r', 99) . 's'], ['rec' => '0'], ['rec' => '00']], ['1', '2', '3', '4', '5', '6']],
    ['record names that differ in case only', '@UVCOUNTER', [['rec' => 'ab'], ['rec' => 'cd']], ['1', '2']],
    ['scope dag, stratum, key', '@UVCOUNTER={"scope":"dag","key":["id"],"distinct":"stratum"}', [['id' => 'X', 'dag' => 7], ['id' => 'X', 'dag' => 8], ['id' => 'X', 'dag' => 7], ['id' => 'Y', 'dag' => 8]], ['1', '1', '1', '2']],
];
foreach ($SET as $s) same('setting: ' . $s[0], 'P5', 'save', $s[3], runCounter($s[1], $s[2]));
// arithmetic and Missing Data Codes
same('setting: arithmetic in "when"', 'P5', 'save', ['1', '', ''], runCounter('@UVCOUNTER={"when":"[a] + 1 > 5"}', [['a' => '5'], ['a' => '1'], ['a' => '']], [], ['settings' => ['enable-condition-arithmetic' => true]]));
$codes = function () { RC::$codes = "-99, Unknown\nUNK, Not known"; };
same('a Missing Data Code in "key": not counted, and the audit says why', 'P5', 'save', ['', '1'], runCounter('@UVCOUNTER={"key":["id"]}', [['id' => 'UNK'], ['id' => 'Z']], [], ['init' => $codes]));

// 2b. the field beside other tags
foreach (['@READONLY', '@HIDDEN', '@HIDDEN-FORM', '@HIDDEN-SURVEY', '@NOMISSING', '@CHARLIMIT=10', '@UVREQUIRED', '@UVUNIQUE', '@UVWRITEONCE', '@UVASSERT="[c]<>\'x\'"'] as $tag) {
    same("beside $tag", 'P5', 'save', ['1', '2'], runCounter($tag . ' @UVCOUNTER', [[], []]));
}
foreach (['@DEFAULT="1"', '@CALCTEXT(1)', '@SETVALUE="1"', '@NOW', '@USERNAME'] as $tag) {
    runCounter($tag . ' @UVCOUNTER', [[]]);
    t("refused beside $tag", 'P3', 'page', 'a rule problem is named', rcError('c'), rcError('c') !== '');
}
runCounter('@UVCOUNTER @UVCOUNTER={"from":5}', [[]]);
t('two @UVCOUNTER on one field are refused', 'P3', 'page', 'a rule problem is named', rcError('c'), rcError('c') !== '');
$bad = ['broken JSON' => '@UVCOUNTER={"when":"[e]=\'1\'"', 'unknown key' => '@UVCOUNTER={"cap":100}', 'from as text' => '@UVCOUNTER={"from":"5"}', 'from with a comma' => '@UVCOUNTER={"from":1.5}', 'negative from' => '@UVCOUNTER={"from":-1}',
    'when of a field that is not there' => '@UVCOUNTER={"when":"[nothere]=\'1\'"}', 'key of a field that is not there' => '@UVCOUNTER={"key":["nothere"]}', 'reads itself' => '@UVCOUNTER={"when":"[c]<>\'\'"}',
    'format of 101 characters' => '@UVCOUNTER={"format":"' . str_repeat('x', 96) . '{seq}"}', 'list for when' => '@UVCOUNTER={"when":["[e]=1"]}', 'null' => '@UVCOUNTER=null'];
foreach ($bad as $k => $ann) {
    $v = runCounter($ann, [['e' => '1']]);
    t("setting refused: $k", 'P3', 'page', 'no number, and a message', [$v[0], rcError('c')], $v[0] === '' && rcError('c') !== '');
}

// 2c. several counters, and one that reads another
project(); RC::$people = ['clerk' => person('130', 7)]; RC::$user = 'clerk';
RC::$dict = ['record_id' => rcF('screen_form'), 'e' => rcF('screen_form'), 'second' => rcF('screen_form', '@UVCOUNTER={"when":"[first]>=2"}'), 'first' => rcF('screen_form', '@UVCOUNTER={"when":"[e]=\'1\'"}')];
foreach (['1', '2', '3'] as $r) rcSave($r, 'screen_form', ['e' => '1']);
same('a counter that reads the number of another, in the same save', 'P6', 'save', [['1', ''], ['2', '1'], ['3', '2']], array_map(function ($r) { return [RC::val($r, 'first'), RC::val($r, 'second')]; }, ['1', '2', '3']));

// 2d. repeating forms and events
project(); RC::$people = ['clerk' => person('130')]; RC::$user = 'clerk';
RC::$events = [351 => ['name' => 'event_1_arm_1', 'arm' => 1, 'forms' => ALLF], 352 => ['name' => 'event_2_arm_1', 'arm' => 1, 'forms' => ['visit_form']], 353 => ['name' => 'event_1_arm_2', 'arm' => 2, 'forms' => ALLF]];
RC::$repeat = [352 => 'WHOLE', 351 => ['visit_form' => '']];
RC::$dict = ['record_id' => rcF('screen_form'), 'e' => rcF('screen_form'), 'k' => rcF('visit_form', '@UVCOUNTER={"each":"instance","format":"K{seq:3}"}'), 'arm' => rcF('screen_form', '@UVCOUNTER={"scope":"arm"}'), 'ev' => rcF('screen_form', '@UVCOUNTER={"each":"event","scope":"event"}')];
rcSave('1', 'screen_form', []); rcSave('1', 'visit_form', [], ['instance' => 1]); rcSave('1', 'visit_form', [], ['instance' => 2]); rcSave('1', 'visit_form', [], ['event' => 352, 'instance' => 1]); rcSave('1', 'visit_form', [], ['event' => 352, 'instance' => 3]);
rcSave('1', 'screen_form', [], ['event' => 353]); rcSave('2', 'screen_form', [], ['event' => 353]);
same('each instance of a repeating form and of a repeating event has its own number', 'P5', 'save', ['K001', 'K002', 'K003', 'K004'], [RC::val('1', 'k', 351, 1), RC::val('1', 'k', 351, 2), RC::val('1', 'k', 352, 1), RC::val('1', 'k', 352, 3)]);
same('a count per arm, and one per event', 'P5', 'save', ['1', '1', '2', '1', '1', '2'], [RC::val('1', 'arm', 351), RC::val('1', 'arm', 353), RC::val('2', 'arm', 353), RC::val('1', 'ev', 351), RC::val('1', 'ev', 353), RC::val('2', 'ev', 353)]);
same('and the scan finds nothing', 'P5', 'scan', [], rcScan()['found']);

// 2e. cleared, typed over, stale page, deleted, renamed
$T = time();
$life = function () { project(); RC::$people = ['clerk' => person('130')]; RC::$user = 'clerk'; RC::$dict = ['record_id' => rcF('screen_form'), 'e' => rcF('screen_form'), 'c' => rcF('screen_form', '@UVCOUNTER')]; };
$life(); RC::$clock = $T;
$stale = rcOpen('1', 'screen_form');
rcSave('1', 'screen_form', []); rcSave('1', 'screen_form', ['e' => '5'], ['page' => $stale]);
same('a page opened before the number: the number is written back', 'P5', 'save', '1', RC::val('1', 'c'));
$m = rcSave('1', 'screen_form', ['c' => '9']);
same('typed over: kept and reported', 'P5', 'audit', ['9', ['c:differs']], [RC::val('1', 'c'), rcFindings($m)]);
rcSave('1', 'screen_form', ['c' => '']);
same('cleared: the old number comes back', 'P5', 'save', '1', RC::val('1', 'c'));
RC::$clock = $T + 100; rcDelete('1'); RC::$clock = $T + 200; rcSave('1', 'screen_form', []);
same('deleted and made again: the next number', 'P5', 'save', '2', RC::val('1', 'c'));
$life(); RC::$clock = $T; rcSave('0', 'screen_form', []); rcSave('1', 'screen_form', []);
RC::$clock = $T + 300; rcRename('1', '7'); RC::$clock = $T + 400; $m = rcSave('7', 'screen_form', []);
same('renamed: the number moves, with no finding', 'P5', 'save', ['2', []], [RC::val('7', 'c'), rcFindings($m)]);
RC::$clock = $T + 500; rcSave('8', 'screen_form', []);
same('and the next record gets the next number', 'P5', 'save', '3', RC::val('8', 'c'));

// 2f. a group renamed, and a group deleted
project(); RC::$people = ['clerk' => person('130')]; RC::$user = 'clerk';
RC::$dict = ['record_id' => rcF('screen_form'), 'c' => rcF('screen_form', '@UVCOUNTER={"scope":"dag","format":"{dag}-{seq:4}"}')];
rcSave('1', 'screen_form', [], ['dag' => 7]); RC::$groups[7] = 'nord'; rcSave('2', 'screen_form', [], ['dag' => 7]);
same('a renamed group keeps its count', 'P10', 'save', ['north-0001', 'nord-0002'], [RC::val('1', 'c'), RC::val('2', 'c')]);
RC::$groups[11] = 'north'; rcSave('3', 'screen_form', [], ['dag' => 11]);
t('a new group that takes the old name writes no printed number again', 'P10', 'save', 'not north-0001', RC::val('3', 'c'), RC::val('3', 'c') !== 'north-0001', 'COUNTER-GROUPNAME');
$s = rcScan();
t('or the scan names the two records that show the same number', 'P10', 'scan', 'a finding for record 1 or 3', $s['found'], (bool) $s['found'], 'COUNTER-GROUPNAME');

// ---------------------------------------------------------------------------
// Part 3. Other defects
// ---------------------------------------------------------------------------

// "{dag}{seq}" with no separator
project(); RC::$people = ['clerk' => person('130')]; RC::$user = 'clerk';
RC::$groups = [1 => 'site1', 11 => 'site11'];
RC::$dict = ['record_id' => rcF('screen_form'), 'c' => rcF('screen_form', '@UVCOUNTER={"scope":"dag","from":1,"format":"{dag}{seq}"}')];
for ($i = 1; $i <= 11; $i++) rcSave("a$i", 'screen_form', [], ['dag' => 1]);
rcSave('b1', 'screen_form', [], ['dag' => 11]);
t('"{dag}{seq}": the 11th record of site1 and the 1st of site11 differ', 'P10', 'save', 'two texts', [RC::val('a11', 'c'), RC::val('b1', 'c')], RC::val('a11', 'c') !== RC::val('b1', 'c'), 'COUNTER-DAGSEQ');
$s = rcScan();
t('or the rule is refused, or the scan names them', 'P3', 'scan', 'a rule problem or a finding', [$s['found'], rcError('c')], $s['found'] || rcError('c') !== '', 'COUNTER-DAGSEQ');

// a numeric Missing Data Code in the field when the counter is made
project(); RC::$people = ['clerk' => person('130')]; RC::$user = 'clerk'; RC::$codes = "999, Unknown";
RC::$dict = ['record_id' => rcF('screen_form'), 'c' => rcF('screen_form', '@UVCOUNTER')];
foreach (['1' => '999', '2' => '4'] as $r => $v) { RC::put($r, 351, 'record_id', $r); RC::put($r, 351, 'c', $v); RC::put($r, 351, 'screen_form_complete', '2'); }
rcSave('3', 'screen_form', []);
same('the field holds 4 and the Missing Data Code 999 when the counter is made: the next number is 5', 'P5', 'save', '5', RC::val('3', 'c'));
$m = rcSave('1', 'screen_form', []);
same('the record marked with the code 999 is reported, as the guide says', 'P5', 'audit', ['c:differs'], rcFindings($m));

// numbers typed by hand under the adoption line
project(); RC::$people = ['clerk' => person('130')]; RC::$user = 'clerk';
RC::$dict = ['record_id' => rcF('screen_form'), 'c' => rcF('screen_form', '@UVCOUNTER')];
foreach (['1' => '1', '2' => '2', '3' => '3', '4' => '500'] as $r => $v) { RC::put($r, 351, 'record_id', $r); RC::put($r, 351, 'c', $v); RC::put($r, 351, 'screen_form_complete', '2'); }
rcSave('10', 'screen_form', []);                            // the counter is made now (the server's clock)
RC::$clock = time() + 60;                                   // the records below are made a minute later
same('old numbers 1, 2, 3 and 500 in the field: a new record gets 501', 'P5', 'save', '501', RC::val('10', 'c'));
$s = rcScan();
same('the scan does not call the old numbers wrong', 'P17', 'scan', [], $s['found']);
$m = rcSave('12', 'screen_form', ['c' => '77']);
same('77 typed into a new record, a number no record held: reported', 'P5', 'audit', ['c:differs'], rcFindings($m));
$m = rcSave('11', 'screen_form', ['c' => '3']);
same('3 typed into a new record while record 3 holds it: the new record is reported', 'P5', 'audit', ['c:differs'], rcFindings($m));
$m = rcSave('3', 'screen_form', []);
same('and record 3 keeps its own number without a finding', 'P5', 'audit', [], rcFindings($m));
RC::$clock = null;

// text in an entry that is not counted
project(); RC::$people = ['clerk' => person('130')]; RC::$user = 'clerk';
RC::$dict = ['record_id' => rcF('screen_form'), 'e' => rcF('screen_form'), 'c' => rcF('screen_form', '@UVCOUNTER={"when":"[e]=\'1\'"}')];
rcSave('1', 'screen_form', ['e' => '1']); $m = rcSave('2', 'screen_form', ['e' => '0', 'c' => '1']);
same('a person who is not counted holds the number 1 of record 1: reported', 'P5', 'audit', ['c:differs'], rcFindings($m));
same('and the scan reports it', 'P17', 'scan', ['2/351/1 c:differs'], rcScan()['found']);

// "each" record, the counter's form on two events
project(); RC::$people = ['clerk' => person('130')]; RC::$user = 'clerk';
RC::$events = [351 => ['name' => 'event_1_arm_1', 'arm' => 1, 'forms' => ['screen_form']], 352 => ['name' => 'event_2_arm_1', 'arm' => 1, 'forms' => ['screen_form']]];
RC::$dict = ['record_id' => rcF('screen_form'), 'e' => rcF('screen_form'), 'c' => rcF('screen_form', '@UVCOUNTER={"when":"[e]=\'1\'"}')];
rcSave('1', 'screen_form', ['e' => '1']);
$m = rcSave('1', 'screen_form', [], ['event' => 352]);
same('counted at event 1, the same form saved at event 2 with the question blank: no finding', 'P5', 'audit', [], rcFindings($m));
same('and none in the scan', 'P17', 'scan', [], rcScan()['found']);

// moved to another group, then renamed
project(); RC::$people = ['clerk' => person('130')]; RC::$user = 'clerk'; RC::$clock = $T;
RC::$dict = ['record_id' => rcF('screen_form'), 'c' => rcF('screen_form', '@UVCOUNTER={"scope":"dag"}')];
rcSave('1', 'screen_form', [], ['dag' => 7]); RC::setDag('1', 8); RC::$clock = $T + 100; rcSave('1', 'screen_form', []); RC::$clock = $T + 200; rcRename('1', '5'); RC::$clock = $T + 300; $m = rcSave('5', 'screen_form', []);
same('moved to another group and renamed later: the number moves with the record', 'P10', 'audit', [], rcFindings($m), 'COUNTER-MOVERENAME');

// renamed, and the old id used for a new record before the renamed one is saved
$life(); RC::$clock = $T;
rcSave('1001', 'screen_form', []); RC::$clock = $T + 100; rcRename('1001', '1010'); RC::$clock = $T + 200; RC::$history[] = [$T + 200, 'MADE', '1001', null, null, null]; rcSave('1001', 'screen_form', []);
RC::$clock = $T + 300; $m = rcSave('1010', 'screen_form', []);
same('renamed 1001 to 1010, a new 1001 saved first: record 1010 keeps its number with no finding', 'P14', 'audit', [], rcFindings($m));

// a deadlock while the number is written (MariaDB 10.11, COUNTER-17): the save tries once more
$life(); RC::$clock = null;
rcModule();
RC::$ledger->failNext['UPDATE uv_counter_entry SET seq = ?'] = new \RuntimeException('Deadlock found when trying to get lock; try restarting transaction', 1213);
$m = rcSave('1', 'screen_form', []);
same('a deadlock as the number is written: the second try writes one', 'P5', 'save', '2', RC::val('1', 'c'));
same('and no error is logged for it', 'P5', 'audit', [], rcLogged($m, 'uvalidate-audit-error'));
$life(); RC::$clock = null;
rcModule();
RC::$ledger->failNext['UPDATE uv_counter_entry SET seq = ?'] = new \RuntimeException('Lock wait timeout exceeded; try restarting transaction', 1205);
$m = rcSave('1', 'screen_form', []);
same('a lock wait timeout is not tried again: it waited its whole limit already', 'P5', 'save', '', RC::val('1', 'c'));
same('and it is logged', 'P5', 'audit', 1, count(rcLogged($m, 'uvalidate-audit-error')));

// three counters on one form: what they read is read once for the form, not once per counter (COUNTER-18)
$life(); RC::$clock = null;
RC::$dict += ['c2' => rcF('screen_form', '@UVCOUNTER={"when":"[e]<>\'9\'"}'), 'c3' => rcF('screen_form', '@UVCOUNTER={"from":100}')];
rcSave('1', 'screen_form', []);
$m = rcModule(); RC::$reads = 0;
rcSave('2', 'screen_form', []);
$withThree = RC::$reads;
RC::$dict = ['record_id' => rcF('screen_form'), 'e' => rcF('screen_form'), 'c' => rcF('screen_form', '@UVCOUNTER')];
rcModule(); RC::$reads = 0;
rcSave('3', 'screen_form', []);
$withOne = RC::$reads;
t('three counters on a form read the record as often as one counter', 'P5', 'save', 'as many reads as one counter (' . $withOne . ')', [$withOne, $withThree],
    $withThree === $withOne);

// a caller that opened a transaction with START TRANSACTION: autocommit stays 1 (COUNTER-14)
$life(); RC::$clock = null;
rcModule();
RC::$ledger->inTransaction = '1';
$m = rcSave('1', 'screen_form', []);
same('a save inside START TRANSACTION takes no number, so no other save waits on its lock', 'P5', 'save', '', RC::val('1', 'c'));
same('and the module log says why', 'P5', 'audit', true, (bool) array_filter($m->logCalls, function ($c) { return strpos(json_encode($c), 'transaction') !== false; }));
RC::$ledger->inTransaction = '0';
$m = rcSave('1', 'screen_form', []);
same('the next save outside it numbers the record', 'P5', 'save', '1', RC::val('1', 'c'));

// a request that died while it took the number: what the saves of the next 300 seconds say
$life(); RC::$clock = $T;
rcSave('1', 'screen_form', []); notice(rcModule());
$CS = 'INSPIRE\\UniversalValidator\\Scan\\CounterStore';
(new $CS(RC::$ledger))->claimEntry(RC::PID, 'c', '2', 0, 0, $CS::stratumKey(str_repeat('ab', 32), RC::PID, 'c', []), 'clerk', 'save', '12345678', $T);
RC::$clock = $T + 60; $m = rcSave('2', 'screen_form', []);
$n = notice($m);
same('a minute after a request died while numbering: no number yet', 'P5', 'save', '', RC::val('2', 'c'));
t('and somebody is told: the person on the next page, or the module log', 'P5', 'audit', 'a note or a log entry', [$n, $m->logCalls], $n !== '' || $m->logCalls);
RC::$clock = $T + 301; rcSave('2', 'screen_form', []);
same('301 seconds after it: the next save numbers it', 'P5', 'save', '2', RC::val('2', 'c'));

// a counter that gives no number because its settings were changed: what the clerk sees
$life(); RC::$clock = null; rcSave('1', 'screen_form', []); notice(rcModule());
RC::$dict['c'] = rcF('screen_form', '@UVCOUNTER={"with":["e"]}');
$m = rcSave('2', 'screen_form', ['e' => 'x']);
same('settings changed after the first number: the counter is paused', 'P5', 'save', '', RC::val('2', 'c'));
same('and the module log says why', 'P5', 'audit', true, (bool) rcLogged($m, 'rule-unconfigurable') || count($m->logCalls) > 0);
$n = notice($m);
t('and the person is told that no number was given', 'P5', 'page', 'a note', $n, $n !== '');

// the same tag on two forms is one rule: the audit of a save then skips the other form (shared with every tag)
foreach (['the same tag on both forms' => ['@UVCOUNTER={"when":"[e]=\'1\'"}', ''], 'two tags written differently' => ['@UVCOUNTER={"when":"[e]=\'1\'","from":1}', '']] as $k => $x) {
    project(); RC::$people = ['clerk' => person('130')]; RC::$user = 'clerk';
    RC::$dict = ['record_id' => rcF('screen_form'), 'e' => rcF('screen_form'), 'c_here' => rcF('screen_form', '@UVCOUNTER={"when":"[e]=\'1\'"}'), 'c_there' => rcF('visit_form', $x[0])];
    rcSave('1', 'screen_form', ['e' => '1']);               // both counters exist
    RC::put('2', 351, 'c_there', '77');
    $m = rcSave('2', 'screen_form', ['e' => '1']);
    same("$k: a typed number on the other form is reported by the save that counts the person", 'P5', 'audit', ['c_there:differs'], rcFindings($m), $x[1]);
}

// the clock goes back: a record deleted and made again inside the hour that comes twice
$ny = new DateTimeZone('America/New_York');
$db = new class implements \INSPIRE\UniversalValidator\Scan\ScanDb {
    public $rows = [];
    public function select($sql, array $p = [])
    {
        if (strpos($sql, 'FROM redcap_projects') !== false) return [['redcap_log_event']];
        if (strpos($sql, 'event_id IS NULL') !== false) return [];
        return array_values(array_filter($this->rows, function ($r) use ($p) { return strcmp($r[1], $p[3]) >= 0; }));
    }
    public function exec($sql, array $p = []) {} public function execNoCount($sql, array $p = []) {} public function affected() { return 0; }
    public function begin() {} public function commit() {} public function rollback() {}
};
$given = (new DateTimeImmutable('2026-11-01 05:30:00', new DateTimeZone('UTC')))->getTimestamp();      // 01:30, the first time
$db->rows = [['2', '20261101011000', null, "record_id = 'R1'", 'R1', 'ann', 'DELETE', 'Delete record', null]];   // 01:10, the second time, 40 minutes later
$h = \INSPIRE\UniversalValidator\ValueHistory::forProject($db, 149, [], $ny, $ny, ['recordIdField' => 'record_id']);
// The log text cannot place a row of the repeated hour before or after the number: "unknown"
// (the save then writes nothing and logs why), never "no", which hid the delete.
same('numbered at 01:30, deleted 40 minutes later at 01:10 after the clock went back: the delete is not missed', 'P17', 'save', 'unknown', $h->endedSince('R1', $given));
$db->rows = [['2', '20261101012900', null, "record_id = 'R1'", 'R1', 'ann', 'DELETE', 'Delete record', null]];
$early = (new DateTimeImmutable('2026-11-01 04:20:00', new DateTimeZone('UTC')))->getTimestamp();   // 00:20, before the repeated hour
same('a delete in the repeated hour after a number of 00:20 is seen', 'P17', 'save', 'yes', $h->endedSince('R1', $early));
$late = (new DateTimeImmutable('2026-11-01 07:00:00', new DateTimeZone('UTC')))->getTimestamp();    // 02:00 EST, after it
same('a delete of the repeated hour before a number of 02:00 is no end', 'P17', 'save', 'no', $h->endedSince('R1', $late));

// what the module log and the note show of a number and of odd names
foreach (['raw' => true, 'hashed' => false, 'none' => false] as $mode => $clear) {
    project(); RC::$people = ['clerk' => person('130')]; RC::$user = 'clerk';
    RC::$dict = ['record_id' => rcF('screen_form'), 'c' => rcF('screen_form', '@UVCOUNTER={"format":"NORTH-{seq:4}"}')];
    $m = rcSave('REC77', 'screen_form', [], ['settings' => ['log-values' => $mode]]);
    $log = json_encode($m->logCalls);
    same("log mode $mode: the number stands in clear only under raw, the record not under none", 'P17', 'audit', [$clear, $mode !== 'none'], [strpos($log, 'NORTH-0001') !== false, strpos($log, 'REC77') !== false]);
}
project(); RC::$people = ['clerk' => person('130')]; RC::$user = 'clerk';
RC::$dict = ['record_id' => rcF('screen_form'), 'c' => ['field_label' => '<script>alert(1)</script>Num <img src=x onerror=alert(1)>'] + rcF('screen_form', '@UVCOUNTER={"format":"<img src=x onerror=alert(1)>{seq}"}')];
$m = rcSave('<svg onload=1>', 'screen_form', []);
ob_start(); $m->redcap_every_page_top(RC::PID); $h = ob_get_clean();
t('script in the record name, the label and the format does not run in the note', 'P5', 'page', 'escaped', preg_match_all('/<(svg|img|script)/i', $h), $h !== '' && !preg_match('/<(svg|img|script)/i', $h));

// ---------------------------------------------------------------------------
$csv = isset($argv[1]) ? $argv[1] : null;
if ($csv !== null) {
    $f = fopen($csv, 'w');
    fputcsv($f, ['case', 'person', 'surface', 'expected', 'actual', 'result', 'evidence'], ',', '"', '');
    foreach ($ROWS as $r) fputcsv($f, $r, ',', '"', '');
    fclose($f);
}
echo "\nDefects shown (" . count($KNOWN) . "):\n";
foreach ($KNOWN as $k => $list) foreach ($list as $x) echo "  $k  " . substr($x, 0, 330) . "\n";
echo "\n$N checks: " . ($N - count($BAD) - array_sum(array_map('count', $KNOWN))) . ' passed, ' . array_sum(array_map('count', $KNOWN)) . ' show a known defect, ' . count($BAD) . " unexpected\n";
exit($BAD ? 1 : 0);
