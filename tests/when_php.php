<?php
/**
 * when_php.php — PHP side of the "when" condition parity contract.
 *
 * Drives php/Logic.php (the normative dialect spec) over every case in
 * tests/when_fixture.json: parse ok/error, evaluate() verdicts, and
 * referencedFields() output. tests/when_js.cjs drives the JS twin in
 * js/engine.js over the SAME fixture, so the two runtimes cannot drift.
 * The dictionary-dependent helpers (checkRefs, parseChoiceCodes) have no JS
 * twin (the client never sees the data dictionary) and are unit-tested
 * directly below the fixture loop.
 *
 * Run:  php tests/when_php.php
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../php/Logic.php';

use INSPIRE\UniversalValidator\Logic;

$n = 0;
$fail = 0;

function check($label, $cond)
{
    global $n, $fail;
    $n++;
    if (!$cond) {
        $fail++;
        fwrite(STDERR, "FAIL: $label\n");
    }
}

$fx = json_decode(file_get_contents(__DIR__ . '/when_fixture.json'), true);
check('fixture loads', is_array($fx) && isset($fx['eval'], $fx['errors'], $fx['refs'], $fx['caps']));

// ---- caps: the constants ARE the fixture's numbers ----
check('caps maxLen', Logic::MAX_EXPR_LEN === $fx['caps']['maxLen']);
check('caps maxRefs', Logic::MAX_REFS === $fx['caps']['maxRefs']);
check('caps maxDepth', Logic::MAX_DEPTH === $fx['caps']['maxDepth']);

// ---- eval: parse must succeed, evaluate must match ----
foreach ($fx['eval'] as $c) {
    // JSON has no comments, and a fixture whose rows nobody can annotate is a
    // fixture nobody maintains. A row carrying only "_comment" is prose.
    if (!isset($c['expr'])) { continue; }
    $r = Logic::parse($c['expr']);
    check('eval parses: ' . $c['name'], !empty($r['ok']));
    if (!empty($r['ok'])) {
        $values = isset($c['values']) && is_array($c['values']) ? $c['values'] : [];
        // 'numbers': the fields of the row that hold numbers (AST-1).
        $nums = isset($c['numbers']) && is_array($c['numbers']) ? $c['numbers'] : [];
        // 'codes': the project's Missing Data Codes (AST-10).
        $codes = isset($c['codes']) && is_array($c['codes']) ? array_fill_keys(array_map('strval', $c['codes']), true) : [];
        // EVERY case runs in BOTH roles. The blank-operand polarity (CRIT-01) is
        // the one thing about this dialect that differs between an @UVASSERT
        // test and a "when" gate, and pinning only the default is exactly how
        // the defect shipped: the fixture happened to cover the directions that
        // passed. 'expectGate' defaults to 'expect', so a case that does not
        // care says nothing and a case that does cannot forget to.
        // 'expect' and 'expectGate' are the EXACT verdicts (a rule with
        // "caseSensitive": true); the Ci twins are the module default, which
        // folds A-Z first.
        check('eval verdict (assert): ' . $c['name'],
            Logic::evaluate($r['ast'], $values, Logic::BLANK_PASSES, true, $nums, $codes) === $c['expect']);
        $wantGate = array_key_exists('expectGate', $c) ? $c['expectGate'] : $c['expect'];
        check('eval verdict (gate): ' . $c['name'],
            Logic::evaluate($r['ast'], $values, Logic::BLANK_INERT, true, $nums, $codes) === $wantGate);
        // 'expectCi' defaults to 'expect', so every row whose verdict depends on
        // letter case has to say so — a row that silently agrees does not care.
        // 'expectGateCi' defaults to 'expectGate' where the row names one (the
        // blank-operand rows, where polarity decides), else to 'expectCi'.
        $wantCi = array_key_exists('expectCi', $c) ? $c['expectCi'] : $c['expect'];
        check('eval verdict (assert, case-insensitive): ' . $c['name'],
            Logic::evaluate($r['ast'], $values, Logic::BLANK_PASSES, false, $nums, $codes) === $wantCi);
        $wantGateCi = array_key_exists('expectGateCi', $c) ? $c['expectGateCi']
            : (array_key_exists('expectGate', $c) ? $c['expectGate'] : $wantCi);
        check('eval verdict (gate, case-insensitive): ' . $c['name'],
            Logic::evaluate($r['ast'], $values, Logic::BLANK_INERT, false, $nums, $codes) === $wantGateCi);
        // 'expectExact': the test under "exact" (AST-2), defaulting to 'expect'.
        $wantExact = array_key_exists('expectExact', $c) ? $c['expectExact'] : $c['expect'];
        check('eval verdict (assert, exact): ' . $c['name'],
            Logic::evaluate($r['ast'], $values, Logic::BLANK_PASSES, Logic::EXACT, $nums, $codes) === $wantExact);
    }
}

// ---- errors: parse must fail with the expected substring ----
foreach ($fx['errors'] as $c) {
    $r = Logic::parse($c['expr']);
    $ok = empty($r['ok']) && isset($r['error'])
        && stripos($r['error'], $c['errorContains']) !== false;
    if (!$ok && isset($r['error'])) {
        fwrite(STDERR, "  got error: {$r['error']}\n");
    }
    check('error: ' . $c['name'], $ok);
}

// ---- astEval: prebuilt ASTs, incl. the server-folded ['const',bool] node ----
foreach ($fx['astEval'] as $c) {
    $values = isset($c['values']) && is_array($c['values']) ? $c['values'] : [];
    check('astEval verdict (assert): ' . $c['name'],
        Logic::evaluate($c['ast'], $values, Logic::BLANK_PASSES, true) === $c['expect']);
    $wantGate = array_key_exists('expectGate', $c) ? $c['expectGate'] : $c['expect'];
    check('astEval verdict (gate): ' . $c['name'],
        Logic::evaluate($c['ast'], $values, Logic::BLANK_INERT, true) === $wantGate);
}
foreach ($fx['astRefs'] as $c) {
    check('astRefs list: ' . $c['name'],
        json_encode(Logic::referencedFields($c['ast'])) === json_encode($c['expect']));
}

// ---- refs: referencedFields output locked (order + dedupe + lowercase) ----
foreach ($fx['refs'] as $c) {
    $r = Logic::parse($c['expr']);
    check('refs parses: ' . $c['name'], !empty($r['ok']));
    if (!empty($r['ok'])) {
        check('refs list: ' . $c['name'],
            json_encode(Logic::referencedFields($r['ast'])) === json_encode($c['expect']));
    }
}

// ---- non-string / hostile inputs never throw ----
foreach ([null, 7, 1.5, true, ['x'], "[a]='1'"] as $weird) {
    $r = Logic::parse($weird);
    check('parse total on ' . gettype($weird), is_array($r) && array_key_exists('ok', $r));
}

// ---- fold (PHP-only: the server decides what the browser may see, SEC-005) ----
/** For a person who may read every field of $values, unless $may names the ones they may. */
function foldOf($expr, $values, $live, $may = null)
{
    $r = Logic::parse($expr);
    if (empty($r['ok'])) return '(parse failed)';
    $f = false; $b = []; $s = [];
    return json_encode(Logic::fold($r['ast'], $values, array_flip($live), $may === null ? ['a' => true, 'b' => true, 'cb' => true] : array_flip($may), $f, [], $b, $s)) . ($f ? ' frozen' : '');
}
// a comparison the browser CAN read is left live
check('fold: on-page ref stays a live ref',
    foldOf("[a]='1'", ['a' => '1'], ['a']) === '[["cmp","=",["ref","a",null],["lit","1"]]]'
    || foldOf("[a]='1'", ['a' => '1'], ['a']) === '["cmp","=",["ref","a",null],["lit","1"]]');
// a comparison the browser CANNOT read is settled here, value never shipped,
// for a person who may read that form. Anybody else gets no answer, and the
// same thing whatever the field holds (ASSERT-2).
foreach (["[b]='1'", "not [b]='1'", "[b]>1", "[b]=''", "[b]<>[c]", "[a]='1' and [b]='1'", "[cb(2)]='1'"] as $c) {
    $seen = [];
    foreach (['1', '2', '', 'SEEKRET'] as $v) $seen[] = foldOf($c, ['a' => '1', 'b' => $v, 'c' => '1', 'cb' => ['2' => $v === '1' ? '1' : '0']], ['a'], ['a', 'c']);
    check("fold: $c for a person who may not open the form of the field: one answer whatever it holds (got " . json_encode(array_unique($seen)) . ')',
        count(array_unique($seen)) === 1 && substr($seen[0], -7) === ' frozen');
}
check('fold: a caller that names no reader gets no answer either', json_encode(Logic::fold(Logic::parse("[b]='1'")['ast'], ['b' => '2'], ['a' => true])) === '["const",true]');
check('fold: off-page ref folds to true', foldOf("[b]='1'", ['b' => '1'], ['a']) === '["const",true]');
check('fold: off-page ref folds to false', foldOf("[b]='1'", ['b' => '2'], ['a']) === '["const",false]');
check('fold: off-page value is absent from the folded AST',
    strpos(foldOf("[b]='x'", ['b' => 'SEEKRET'], ['a']), 'SEEKRET') === false);
check('fold: missing off-page value folds against empty',
    foldOf("[b]=''", [], ['a']) === '["const",true]');
// mixed and/or trees keep the live parts and fold the rest
check('fold: mixed tree keeps the live half',
    foldOf("[a]='1' and [b]='2'", ['a' => '1', 'b' => '2'], ['a'])
    === '["and",[["cmp","=",["ref","a",null],["lit","1"]],["const",true]]]');
check('fold: not() folds through',
    foldOf("not [b]='2'", ['b' => '2'], ['a']) === '["not",["const",true]]');
// a comparison mixing a live and an off-page ref the person may not read gives
// no answer at all; for a person who may, the saved value is written in
check('fold: live-vs-offpage comparison folds whole',
    foldOf("[a]=[b]", ['a' => 'x', 'b' => 'x'], ['a'], []) === '["const",true] frozen'
    && foldOf("[a]=[b]", ['a' => 'x', 'b' => 'y'], ['a'], []) === '["const",true] frozen'
    && foldOf("[a]=[b]", ['a' => 'x', 'b' => 'y'], ['a']) === '["cmp","=",["ref","a",null],["lit","y"]]');
// checkbox refs follow the same rule
check('fold: off-page checkbox ref folds',
    foldOf("[cb(2)]='1'", ['cb' => ['2' => '1']], ['a']) === '["const",true]');
check('fold: on-page checkbox ref stays live',
    strpos(foldOf("[cb(2)]='1'", ['cb' => ['2' => '1']], ['cb']), '"ref","cb","2"') !== false);
// literal-only comparisons need no field at all -> settled here
check('fold: literal-only comparison folds', foldOf("'1'='1'", [], ['a']) === '["const",true]');
// a folded AST evaluates to the same verdict as the unfolded one did
$vals = ['a' => '1', 'b' => '2'];
$un = Logic::parse("[a]='1' and [b]='2'");
$fr = false;
$fo = Logic::fold($un['ast'], $vals, ['a' => true], ['b' => true], $fr);
check('fold: folded AST agrees with the unfolded verdict',
    Logic::evaluate($fo, $vals) === Logic::evaluate($un['ast'], $vals));
check('fold: folded AST only needs the live field to evaluate',
    Logic::evaluate($fo, ['a' => '1']) === true);
// AST-7: a number against a text settled under a "not" is settled so the
// "not" reads false, as the live comparison does. Each spelling, folded for
// every set of live fields, agrees with the unfolded verdict in both roles.
$nums = ['age' => 'point', 'lim' => 'point'];
foreach (["not([age]>[lim])", "[age]<=[lim]", "not(not([age]<=[lim]))", "not([age]<0 or [age]>[lim])", "not([age]>[lim]) or [x]='1'"] as $expr) {
    $p = Logic::parse($expr);
    foreach ([['age' => '12O', 'lim' => '120', 'x' => '0'], ['age' => '50', 'lim' => '120', 'x' => '0'], ['age' => '', 'lim' => '120', 'x' => '0'],
              ['age' => '500', 'lim' => 'abc', 'x' => '1']] as $vals) {
        foreach ([[], ['age' => true], ['lim' => true], ['age' => true, 'lim' => true, 'x' => true]] as $live) {
            foreach ([Logic::BLANK_PASSES, Logic::BLANK_INERT] as $blank) {
                $fr = false; $bl = []; $sn = [];
                $fo = Logic::fold($p['ast'], $vals, $live, ['age' => true, 'lim' => true, 'x' => true], $fr, [], $bl, $sn, $blank, false, $nums);
                check('AST-7 fold agrees with the unfolded verdict: ' . $expr . ' ' . json_encode($vals) . ' live ' . json_encode(array_keys($live))
                    . ' blank ' . json_encode($blank),
                    Logic::evaluate($fo, $vals, $blank, false, $nums) === Logic::evaluate($p['ast'], $vals, $blank, false, $nums));
            }
        }
    }
}
$p = Logic::parse("not([age]>[lim])");
$fr = false; $bl = []; $sn = [];
check('AST-7 fold: not(text > number), both off the page, settles to a "not" that reads false',
    json_encode(Logic::fold($p['ast'], ['age' => '12O', 'lim' => '120'], [], ['age' => true, 'lim' => true], $fr, [], $bl, $sn, Logic::BLANK_PASSES, false, $nums)) === '["not",["const",true]]');
// AST-8: an exact = bakes an off-page number field as typed, so the page
// compares the characters the audit compares.
$p = Logic::parse("[a]=[n]");
$fr = false; $bl = []; $sn = [];
check('AST-8 fold: exact bakes 1e2 as typed',
    json_encode(Logic::fold($p['ast'], ['a' => '100', 'n' => '1e2'], ['a' => true], ['n' => true], $fr, [], $bl, $sn, Logic::BLANK_PASSES, Logic::EXACT, ['a' => 'point', 'n' => 'point']))
    === '["cmp","=",["ref","a",null],["lit","1e2"]]');
$fr = false; $bl = []; $sn = [];
check('AST-8 fold: without exact it is baked as the number it holds',
    json_encode(Logic::fold($p['ast'], ['a' => '100', 'n' => '1e2'], ['a' => true], ['n' => true], $fr, [], $bl, $sn, Logic::BLANK_PASSES, false, ['a' => 'point', 'n' => 'point']))
    === '["cmp","=",["ref","a",null],["lit","100"]]');
// AST-5: comparable() is what both sides of a comparison are read as.
check('AST-5 comparable: CR LF, CR and LF are one line break', Logic::comparable(" a\r\nb\rc\nd \r\n") === "a\nb\nc\nd");

// Dates and times as REDCap stores them are told from everything else, so only two of them are
// compared at a shared part.
foreach (['2026-12-09' => 'date', '2026-12-09 14:21' => 'date', '2026-12-09 14:21:18' => 'date', '14:21' => 'time', '14:21:18' => 'time',
          '9:30' => null, '9:30:00' => null, '2026-12-09T14:21' => null, '2026-12-09T14:21:18' => null, '2026/12/09' => null,
          '2026/12/09 14:21' => null, '2026/12/09 14:21:18' => null, '09-12-2026' => null, 'ab:cd' => null, 'ab:cd:ef' => null,
          'abcd-ef-gh' => null, '2026-12-09 ab:cd' => null, '2026-12-09 14:21:ef' => null, "14:21\n" => null, "14:21:18\n" => null,
          "2026-12-09\n" => null, '14:21:1' => null, '14.21.18' => null, '12345678' => null, '1234567890' => null, '' => null] as $in => $out) {
    check('date or time form of ' . json_encode((string) $in), Logic::whenFamily((string) $in) === $out);
}
foreach ([['2026-12-09', '2026-12-09 14:21', null, 10], ['2026-12-09 14:21:18', '2026-12-09 14:21', null, 16], ['14:21:18', '14:21', null, 5],
          ['2026-12-09 14:21', '2026-12-09 14:21', null, null], ['2026-12-09', '14:21', null, null], ['2026-12-09', 'x', 'day', null],
          ['2026-12-09 14:21', '2026-12-09 14:21', 'day', 10], ['2026-12-09 14:21', '2026-12-09 14:21', 'year', 4], ['2026-12-09', '2026-12-09 14:21', 'hour', 10],
          ['14:21:18', '14:21:18', 'hour', 2], ['14:21:18', '14:21:18', 'day', 8], ['14:21', '2026-12-09 14:21', 'minute', null]] as $c) {
    check('shared part of ' . json_encode($c), Logic::sharedWhenLength($c[0], $c[1], $c[2]) === $c[3] && Logic::sharedWhenLength($c[1], $c[0], $c[2]) === $c[3]);
}
// Arithmetic does not work with dates, so a unit after it is refused.
foreach (['[a]+1>[b] by day', '[a]>[b]-1 by hour'] as $t) {
    check('unit: refused after arithmetic: ' . $t, strpos((string) (Logic::parse($t, ['arith' => true])['error'] ?? ''), 'after arithmetic') !== false);
}
check('unit: read with arithmetic on', Logic::parse('[a]>[b] by day', ['arith' => true]) === Logic::parse('[a]>[b] by day'));
// The unit is part of what a condition says: two that name another unit are two conditions.
$key = function ($t) { return Logic::canonicalKey($t); };
check('unit: the key holds it', $key('[a]>=[b] by day') !== $key('[a]>=[b]') && $key('[a]>=[b] by day') !== $key('[a]>=[b] by month'));
check('unit: the key ignores how it is written', $key('[a]>=[b] by day') === $key("[b] <= [a]  BY  Day"));
check('unit: a comparison without one keys as before', $key("[a]>='1'") === 'ast:["cmp",">=",["lit","1"],["ref","a",null]]' || $key("[a]>='1'") === 'ast:["cmp","<=",["lit","1"],["ref","a",null]]');
check('unit: mapOperands keeps it', Logic::mapOperands(Logic::parse('[a]>=[b] by day')['ast'], function ($o) { return $o; }) === Logic::parse('[a]>=[b] by day')['ast']);
check('unit: "=" with one names no single value', Logic::requiredValues(Logic::parse("[a]='2026-12-09' by month")['ast']) === []
    && Logic::requiredValues(Logic::parse("[a]='2026-12-09'")['ast']) === ['a()' => ['2026-12-09']]);
// Two conditions can hold together when one value equals both at the part they share.
foreach ([['2026-12-09', '2026-12-09 14:21', false], ['2026-12-09 08:00', '2026-12-09 14:21', false], ['2026-12-09', '2026-12-10 14:21', true],
          ['14:21:05', '14:21:40', false], ['14:21', '14:22:00', true], ['14:21', '2026-12-09 14:21', true]] as $c) {
    check('never both equal: ' . json_encode($c), Logic::neverBothEqual($c[0], $c[1], true) === $c[2] && Logic::neverBothEqual($c[1], $c[0], false) === $c[2]);
}
// fold: an off-page date is baked as a literal, and the comparison keeps the unit it names.
$p = Logic::parse('[a]>=[off] by day');
$vals = ['a' => '2026-12-09 08:00', 'off' => '2026-12-09 14:21'];
$fr = false; $bl = []; $sn = [];
check('unit fold: a baked comparison keeps it', Logic::fold($p['ast'], $vals, ['a' => true], ['off' => true], $fr, [], $bl, $sn)
    === ['cmp', '>=', ['ref', 'a', null], ['lit', '2026-12-09 14:21'], 'day'] && !$fr);
check('unit fold: one settled on the server uses it', Logic::fold($p['ast'], $vals, [], ['a' => true, 'off' => true], $fr, [], $bl, $sn) === ['const', true]);
check('unit fold: one that may not be shown stays without an answer', Logic::fold($p['ast'], $vals, ['a' => true], [], $fr, [], $bl, $sn) === ['const', Logic::BLANK_PASSES] && $fr);
// A bare annotation value reads the unit with the condition, and a note that starts with "by" stays a note.
foreach (['[a]>=[b] by day' => 15, '[a]>=[b] by day and [c]=1' => 25, '[a]>=[b] by day @NEXT' => 15, '[a]>=[b] by hand' => 8,
          '[a]>=[b] by the nurse' => 8, '[a]>=[b] by day checked twice' => 15] as $text => $len) {
    $r = Logic::parsePrefix($text);
    check('unit annotation: ' . $text, $r['length'] === $len && $r['continues'] === false && $r['extra'] === null);
}

// ---- checkRefs (dictionary-dependent; PHP-only, used by config channels) ----
$types = [
    'age'  => 'text',
    'cb'   => 'checkbox',
    'cb2'  => 'checkbox',   // choices unknown -> membership not checked
    'sex'  => 'radio',
    'doc'  => 'file',
    'info' => 'descriptive',
];
$choices = ['cb' => ['1', '2', '3']];

function refErrors($expr, $types, $choices)
{
    $r = Logic::parse($expr);
    return empty($r['ok']) ? ['(parse failed)'] : Logic::checkRefs($r['ast'], $types, $choices);
}

check('checkRefs: plain text ref ok', refErrors("[age]>'17'", $types, $choices) === []);
$e = refErrors("[missing]='1'", $types, $choices);
check('checkRefs: unknown field', count($e) === 1 && stripos($e[0], 'not a field') !== false);
$e = refErrors("[cb]='1'", $types, $choices);
check('checkRefs: checkbox needs code', count($e) === 1 && stripos($e[0], 'is a checkbox') !== false
    && stripos($e[0], '1, 2, 3') !== false);
$e = refErrors("[cb(9)]='1'", $types, $choices);
check('checkRefs: bad checkbox code', count($e) === 1 && stripos($e[0], 'no choice code "9"') !== false);
check('checkRefs: good checkbox code ok', refErrors("[cb(2)]='1'", $types, $choices) === []);
$e = refErrors("[sex(1)]='1'", $types, $choices);
check('checkRefs: code on non-checkbox', count($e) === 1 && stripos($e[0], 'only checkbox fields') !== false);
$e = refErrors("[doc]='1'", $types, $choices);
check('checkRefs: file ref rejected', count($e) === 1 && stripos($e[0], 'file and descriptive') !== false);
$e = refErrors("[info]='1'", $types, $choices);
check('checkRefs: descriptive ref rejected', count($e) === 1 && stripos($e[0], 'file and descriptive') !== false);
check('checkRefs: unknown choices skip membership', refErrors("[cb2(5)]='1'", $types, $choices) === []);
$e = refErrors("[cb2]='1'", $types, $choices);
check('checkRefs: code still required without choices', count($e) === 1 && stripos($e[0], 'is a checkbox') !== false);
$e = refErrors("[missing]='1' and [cb]='1'", $types, $choices);
check('checkRefs: one error per bad ref', count($e) === 2);
check('checkRefs: the message names "when" by default', strpos($e[0], 'the "when" condition references "[missing]"') === 0);
$e = Logic::checkRefs(Logic::parse("[missing]='1' and [cb]='1'")['ast'], $types, $choices, 'assert');
check('checkRefs: the message names the key it was given', strpos($e[0], 'the "assert" condition references') === 0
    && strpos($e[1], 'in the "assert" condition, "[cb]" is a checkbox') === 0);

// ---- parseChoiceCodes ----
check('choices: basic', Logic::parseChoiceCodes('1, Yes | 2, No') === ['1', '2']);
check('choices: labels with commas + blanks', Logic::parseChoiceCodes(' A-1, Label, with comma |2,X| | 3 ') === ['A-1', '2', '3']);
check('choices: no-comma part taken whole', Logic::parseChoiceCodes('1 | 2') === ['1', '2']);
check('choices: empty string', Logic::parseChoiceCodes('') === []);
check('choices: non-string', Logic::parseChoiceCodes(null) === []);

echo sprintf("when_php: %d checks, %d failure(s)\n", $n, $fail);
exit($fail === 0 ? 0 : 1);
