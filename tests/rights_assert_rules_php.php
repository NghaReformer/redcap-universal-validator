<?php
/**
 * rights_assert_rules_php.php - @UVASSERT next to other tags and other rules:
 * several tags on one field, the same tag on two forms, every field type,
 * circular rules, calculated fields, repeating forms, events, log modes, odd
 * record names, hostile text.
 *
 *   php tests/rights_assert_rules_php.php
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require __DIR__ . '/rights_assert_support.php';
REDCap::$admins = ['admin'];
$J = function (array $r) { return '@UVASSERT=' . json_encode($r); };
$full = ra_person(['enrol' => '130', 'visit' => '130', 'lab' => '130']);
$barred = ra_person(['enrol' => '128', 'visit' => '130', 'lab' => '130']);
$one = function (array $spec, array $vals, $user = 'admin', $rights = null, array $set = [], $form = 'visit') {
    $m = ra_mod(ra_dict($spec), ['1' => [351 => ['record_id' => '1'] + $vals]], $user, $rights, $set);
    return [ra_page($m, $form), $m];
};
$inv = function ($st) { $o = array_keys(array_filter($st['fields'], function ($d) { return $d['invalid'] === 'true'; })); sort($o); return $o; };

// ---- 1) two tags on one field ----------------------------------------------------------------------
$two = function ($a, $b, $vals, $more = []) use ($one, $J) {
    list($p, $m) = $one(['a' => ['visit', '', 'integer'], 's' => ['visit'], 'h' => ['visit', $J($a) . ' ' . $J($b), 'integer']], $vals);
    $st = ra_dom($p['cfg'], [['a', $vals['a'] ?? ''], ['s', $vals['s'] ?? ''], ['h', $vals['h'] ?? '']], $more, true);
    list($i, $u) = ra_save($m, 'visit');
    return [$st, ra_fields($i), $u, $p];
};
list($st, $i, $u, $p) = $two(['assert' => '[h]>1', 'blockSave' => 'hard'], ['assert' => '[h]<10', 'blockSave' => 'hard'], ['h' => '50']);
ra_check('two tags, neither with "when": refused, and the person is told', 'P5', 'page', true, (bool) preg_match('/when/', (string) ra_text($st[0]['fields']['h']['msg'])), ra_text($st[0]['fields']['h']['msg']));
ra_check('two tags, neither with "when": the audit logs the configuration error', 'P5', 'audit', true, (bool) $u);
$A1 = ['assert' => '[h]>10', 'when' => "[s]='1'", 'message' => 'one', 'blockSave' => 'hard']; $A2 = ['assert' => '[h]>20', 'when' => "[s]='2'", 'message' => 'two'];
foreach ([['1', '5', 'one', true], ['2', '15', 'two', false], ['3', '1', '', false]] as list($s, $h, $msg, $held)) {
    list($st, $i) = $two($A1, $A2, ['s' => $s, 'h' => $h]);
    ra_check("branch s=$s h=$h: message and hold", 'P5', 'page', [$msg !== '', $held], [$msg !== '' && strpos((string) $st[0]['fields']['h']['msg'], $msg) !== false, $st[0]['saveHeld']]);
    ra_check("branch s=$s h=$h: audit agrees", 'P5', 'audit', $msg !== '' ? ['h'] : [], $i);
}
list($st, $i, $u) = $two($A1, ['assert' => '[h]>20', 'when' => '[a]>0'], ['s' => '1', 'a' => '1', 'h' => '5']);
ra_check('two branches true at once: told on the page, nothing held, logged', 'P5', 'page', [true, false, true, []], [strpos((string) $st[0]['fields']['h']['msg'], 'conflict') !== false, $st[0]['saveHeld'], (bool) $u, $i]);

// ---- 2) the same tag on fields of two forms (the window session's note) -------------------------------
$dep = function ($tagA, $tagB, $saved, array $vals) use ($J) {
    $d = ra_dict(['base' => ['enrol', '', 'integer'], 'e_f' => ['enrol', $tagA, 'integer'], 'v_f' => ['visit', $tagB, 'integer']]);
    $m = ra_mod($d, ['1' => [351 => ['record_id' => '1', 'enrol_complete' => '2', 'visit_complete' => '2'] + $vals]], 'admin');
    return ra_fields(ra_save($m, $saved)[0]);
};
$same = $J(['assert' => '[base]<=10', 'message' => 'Base too high']);
$vals = ['base' => '99', 'e_f' => '', 'v_f' => '5'];
ra_check('different tags: saving the form of [base] re-checks the field on the other form', 'P1', 'audit', ['v_f'], $dep($J(['assert' => '[base]<=11', 'message' => 'x']), $same, 'enrol', $vals));
ra_check('the same tag on both forms: saving the form of [base] re-checks the field on the other form', 'P1', 'audit', ['v_f'], $dep($same, $same, 'enrol', $vals), 'UniversalValidator.php $ownFieldOnForm');
// the natural case: one tag pasted on both dates of a pair on two forms
$pair = $J(['assert' => '[v_f]>=[e_f]', 'message' => 'Visit before enrolment']);
ra_check('one tag on both fields of a pair: saving the first form flags both fields', 'P1', 'audit', ['e_f', 'v_f'], $dep($pair, $pair, 'enrol', ['base' => '1', 'e_f' => '9', 'v_f' => '5']));
ra_check('different tags on the pair: saving the first form flags both fields', 'P1', 'audit', ['e_f', 'v_f'], $dep($pair, $J(['assert' => '[v_f]>=[e_f]', 'message' => 'other']), 'enrol', ['base' => '1', 'e_f' => '9', 'v_f' => '5']));

// ---- 3) every field type as the field with the tag --------------------------------------------------------
foreach (['text' => ['', ''], 'notes' => ['', ''], 'dropdown' => ['', '1, A | 2, B'], 'radio' => ['', '1, A | 2, B'], 'yesno' => ['', ''], 'truefalse' => ['', ''], 'calc' => ['', '1+1'], 'sql' => ['', 'select 1'], 'slider' => ['', '']] as $type => list($v, $ch)) {
    list($p, $m) = $one(['a' => ['visit', '', 'integer'], 'h' => ['visit', $J(['assert' => '[a]>5', 'message' => 'M', 'blockSave' => 'hard']), $v, $type, $ch]], ['a' => '1', 'h' => '1']);
    $tag = ['notes' => 'textarea', 'dropdown' => 'select', 'sql' => 'select'][$type] ?? 'input';
    $st = ra_dom($p['cfg'], [['a', '1'], ['h', '1', 'text', $tag, false, $type === 'calc']]);
    ra_check("field type $type: marked, and held unless it is a calc", 'P5', 'page', [['h'], $type !== 'calc'], [$inv($st[0]), $st[0]['saveHeld']]);
    ra_check("field type $type: the audit logs it", 'P5', 'audit', ['h'], ra_fields(ra_save($m, 'visit')[0]));
}
foreach (['checkbox' => '1, A', 'file' => '', 'descriptive' => ''] as $type => $ch) {
    list($p) = $one(['a' => ['visit', '', 'integer'], 'h' => ['visit', $J(['assert' => '[a]>5']), '', $type, $ch]], ['a' => '1']);
    ra_check("field type $type: refused with a reason", 'P3', 'page', true, (bool) array_filter($p['cfg']['rules'] ?? [], function ($r) { return !empty($r['configError']); }));
}

// ---- 4) circular and contradictory rules, a rule on itself, a calc that changes before the save -----------
list($p, $m) = $one(['a' => ['visit', $J(['assert' => '[a]>[b]', 'blockSave' => 'hard']), 'integer'], 'b' => ['visit', $J(['assert' => '[b]>[a]', 'blockSave' => 'hard']), 'integer']], ['a' => '1', 'b' => '2']);
$st = ra_dom($p['cfg'], [['a', '1'], ['b', '2']], [['set' => ['a' => '3']], ['set' => ['b' => '']], ['set' => ['a' => '']]]);
ra_check('circular rules settle, and the way out is a blank', 'P5', 'page', [['a'], ['b'], ['a', 'b'] === [] ? 1 : [], []], [$inv($st[0]), $inv($st[1]), $inv($st[2]), $inv($st[3])]);
ra_check('circular rules hold the save while both are filled in', 'P5', 'save', [true, true, false, false], array_column($st, 'saveHeld'));
$spec = ['a' => ['visit', '', 'integer'], 'tot' => ['visit', '', '', 'calc', '[a]*2'], 'h' => ['visit', $J(['assert' => '[h]=[tot]', 'blockSave' => 'hard', 'message' => 'M']), 'integer']];
list($p) = $one($spec, []);
$st = ra_dom($p['cfg'], [['a', '1'], ['tot', '2', 'text', 'input', false, true], ['h', '2']], [['silent' => ['tot' => '8']], ['silent' => ['h' => '8']]]);
ra_check('a calc written without an event is read again at the save', 'P5', 'save', [false, true, false], array_column($st, 'saveHeld'));

// ---- 5) texts: hostile, in two languages, with a field name in them ------------------------------------------
$x = '<img src=x onerror=alert(1)><script>alert(1)</script>"\'&';
list($p) = $one(['a' => ['visit', '', 'integer'], 'h' => ['visit', $J(['assert' => '[h]>[a]', 'message' => $x . ' [a]'])]], ['a' => '5', 'h' => '1']);
$msg = ra_dom($p['cfg'], [['a', '5'], ['h', '1']])[0]['fields']['h']['msg'];
ra_check('script in a message is shown as text', 'P5', 'page', false, (bool) preg_match('/<img|<script/i', $msg));
ra_check('the page source holds no raw < of a message', 'P5', 'page', false, strpos($p['raw'], '<') !== false);
ra_check('a [field] in a message is shown as written, not as its value', 'P5', 'page', true, strpos($msg, '[a]') !== false, 'messages take no piping: not said in the docs');
list($p) = $one(['secret' => ['enrol'], 'h' => ['visit', $J(['assert' => '[h]=[secret]', 'message' => 'M'])]], ['secret' => '</script><img src=x onerror=alert(1)>' . "\u{2028}" . '<!--', 'h' => '1'], 'clerk', $full);
ra_check('a saved value with script in it cannot leave the configuration', 'P5', 'page', 0, preg_match('/<(?!\/?script)/', $p['raw']));

// ---- 6) repeating forms -----------------------------------------------------------------------------------------
REDCap::$repeats = [351 => ['visit' => '']];
$d = ra_dict(['lim' => ['enrol', '', 'integer'], 'other_n' => ['lab', '', 'integer'], 'n' => ['visit', $J(['assert' => '[n]<=[lim]', 'message' => 'M', 'blockSave' => 'hard']), 'integer'],
    'low' => ['visit', '', 'integer'], 'm' => ['visit', $J(['assert' => '[m]>=[low]', 'message' => 'M', 'blockSave' => 'hard']), 'integer']]);
$rec = ['1' => [351 => ['record_id' => '1', 'lim' => '10', 'enrol_complete' => '2'], 'repeat_instances' => [351 => ['visit' => [
    1 => ['n' => '5', 'low' => '1', 'm' => '2', 'visit_complete' => '2'], 2 => ['n' => '50', 'low' => '3', 'm' => '1', 'visit_complete' => '2'], 3 => ['n' => '60', 'low' => '1', 'm' => '1', 'visit_complete' => '2']]]]]];
$m = ra_mod($d, $rec, 'admin');
$p = ra_page($m, 'visit', '1', 'form', 351, 2);
ra_check('repeating form: the value of the plain form is read', 'P1', 'page', ['lit', '10'], ra_rule($p, 'n')['assertAst'][3] ?? null);
$st = ra_dom($p['cfg'], [['n', '50'], ['low', '3'], ['m', '1']]);
ra_check('repeating form: the rule inside the instance holds', 'P1', 'page', [['m', 'n'], true], [$inv($st[0]), $st[0]['saveHeld']]);
list($i) = ra_save($m, 'visit', '1', 351, 2);
ra_check('repeating form: the audit checks the saved instance only', 'P1', 'audit', [['m', '2'], ['n', '2']], (function ($i) { $o = array_map(function ($e) { return [$e['field'], (string) $e['instance']]; }, $i); sort($o); return $o; })($i));
list($i) = ra_save($m, 'enrol', '1', 351, 1);
ra_check('repeating form: saving the plain form re-checks every instance', 'P1', 'audit', [['n', '2'], ['n', '3']], (function ($i) { $o = array_map(function ($e) { return [$e['field'], (string) $e['instance']]; }, $i); sort($o); return $o; })($i));
REDCap::$repeats = [351 => ['visit' => '', 'lab' => '']];
$d2 = ra_dict(['other_n' => ['lab', '', 'integer'], 'n' => ['visit', $J(['assert' => '[n]<=[other_n]', 'message' => 'M', 'blockSave' => 'hard']), 'integer']]);
$m = ra_mod($d2, ['1' => [351 => ['record_id' => '1'], 'repeat_instances' => [351 => ['visit' => [1 => ['n' => '5', 'visit_complete' => '2']], 'lab' => [1 => ['other_n' => '1', 'lab_complete' => '2']]]]]], 'admin');
$p = ra_page($m, 'visit');
$t = ra_dom($p['cfg'], [['n', '5']])[0];
ra_check('two independent repeating forms: refused, the person is told which field, nothing held', 'P1', 'page', [true, false], [strpos((string) $t['fields']['n']['msg'], 'other_n') !== false, $t['saveHeld']], (string) ra_text($t['fields']['n']['msg']));
ra_check('two independent repeating forms: a rule problem in the log, no finding', 'P1', 'audit', [0, 1], array_map('count', array_slice(ra_save($m, 'visit'), 0, 2)));
REDCap::$repeats = [];

// ---- 7) log modes and odd record names ---------------------------------------------------------------------------
foreach (['raw' => true, 'hash' => false, '' => false, 'none' => false] as $mode => $hasValue) {
    $m = ra_mod(ra_dict(['lim' => ['enrol', '', 'integer'], 'h' => ['visit', $J(['assert' => '[h]<=[lim]', 'message' => 'M'])]]), ['77-1' => [351 => ['record_id' => '77-1', 'lim' => '431', 'h' => 'VALUE-X']]], 'admin', null, ['log-values' => $mode]);
    list($i, , $all) = ra_save($m, 'visit', '77-1');
    ra_check('log-values ' . json_encode($mode) . ': one finding; the value is ' . ($hasValue ? '' : 'not ') . 'in the log; the other value never', 'P1', 'audit', [1, $hasValue, false], [count($i), strpos(json_encode($all), 'VALUE-X') !== false, strpos(json_encode($all), '431') !== false]);
}
foreach (["O'Brien \"x\" <b>", 'é ü 漢字', str_repeat('R', 100), '007', '1 2', '0', '-1', '1e3'] as $name) {
    $m = ra_mod(ra_dict(['lim' => ['enrol', '', 'integer'], 'h' => ['visit', $J(['assert' => '[h]<=[lim]', 'message' => 'M']), 'integer']]), [$name => [351 => ['record_id' => $name, 'lim' => '4', 'h' => '9']]], 'clerk', $full);
    $p = ra_page($m, 'visit', $name);
    ra_check('record name ' . json_encode($name, JSON_UNESCAPED_UNICODE) . ': page reads the other form and the audit finds the value', 'P5', 'page', [['lit', '4'], ['h']], [ra_rule($p, 'h')['assertAst'][3] ?? null, ra_fields(ra_save($m, 'visit', $name)[0])]);
}
// a deleted record, a read that fails
$m = ra_mod(ra_dict(['lim' => ['enrol', '', 'integer'], 'h' => ['visit', $J(['assert' => '[h]<=[lim]', 'message' => 'M', 'blockSave' => 'hard']), 'integer']]), ['1' => [351 => ['record_id' => '1', 'lim' => '4', 'h' => '9']]], 'admin');
$p = ra_page($m, 'visit', 'gone');
ra_check('a record that is not there: no verdict from values never read', 'P1', 'page', false, ra_dom($p['cfg'], [['h', '9']])[0]['saveHeld']);
REDCap::$mode = 'throw'; $p = ra_page($m, 'visit', '1'); $t = ra_dom($p['cfg'], [['h', '9']])[0];
ra_check('a read that fails: told, nothing held', 'P1', 'page', [true, false], [strpos((string) $t['fields']['h']['msg'], 'not being checked') !== false, $t['saveHeld']]);
list($i, $u, $all) = ra_save($m, 'visit');
ra_check('a read that fails: the save audit says so', 'P1', 'audit', [0, true], [count($i), (bool) array_filter($all, function ($c) { return $c[0] === 'uvalidate-audit-error'; })]);
REDCap::$mode = 'ok';

// ---- 8) beside the other tags on one field -----------------------------------------------------------------------------
$beside = ['@UVALIDATE=verhoeff', '@UVREQUIRED', '@UVUNIQUE', '@UVEXISTS="[lim]"', '@UVRANGE={"soft":[0,5]}', '@UVDELTA={"vs":"[lim]","max":1}', '@UVWRITEONCE', '@UVJUSTIFY={"reason":"[why]"}', '@READONLY', '@HIDDEN', '@DEFAULT="1"', '@SETVALUE="1"', '@NONEOFTHEABOVE=1'];
foreach ($beside as $tag) {
    list($p, $m) = $one(['lim' => ['enrol', '', 'integer'], 'a' => ['visit', '', 'integer'], 'why' => ['visit'], 'h' => ['visit', $tag . ' ' . $J(['assert' => '[h]<=[a]', 'message' => 'ASSERT-M', 'blockSave' => 'hard']), 'integer']], ['a' => '1', 'h' => '9', 'lim' => '9']);
    $r = ra_rule($p, 'h');
    ra_check("beside $tag: the rule is on the page without an error", 'P1', 'page', [true, null], [$r !== null, $r['configError'] ?? null]);
    list($i) = ra_save($m, 'visit');
    ra_check("beside $tag: the audit logs it", 'P1', 'audit', true, (bool) array_filter($i, function ($e) { return $e['type'] === 'constraint'; }));
}
ra_done('rights_assert_rules_php');
