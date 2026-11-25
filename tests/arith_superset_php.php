<?php
/**
 * arith_superset_php.php — arithmetic is a superset of the condition dialect.
 *
 * The parse option 'arith' (a project's enable-condition-arithmetic setting)
 * adds + - * /, a unary minus, brackets inside an operand and abs(). It must
 * not change what any condition without them means. Every case of
 * tests/when_fixture.json and tests/when_fuzz.json is parsed again with the
 * option on, here and in tests/arith_superset_js.cjs:
 *
 *  - a condition that parses without the option parses to the same tree with
 *    it, gives the same verdicts in both roles and both letter-case modes, and
 *    names the same fields;
 *  - a condition refused without the option is refused with it too, unless it
 *    holds an arithmetic token outside quotes (+ - * / or "abs("), and an
 *    error case of the fixture without one keeps its message.
 *
 * Neither fixture changes. The parse memo is keyed on the option (a text
 * parsed both ways gets both answers, in either order).
 *
 * Run:  php tests/arith_superset_php.php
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
$shown = 0;

function check($label, $cond)
{
    global $n, $fail, $shown;
    $n++;
    if (!$cond) {
        $fail++;
        if ($shown++ < 20) fwrite(STDERR, "FAIL: $label\n");
    }
}

/** Whether $expr holds an arithmetic token outside quoted text and [brackets]: + - * / or "abs(". */
function hasArithToken($expr)
{
    $s = preg_replace('/\'[^\']*\'|"[^"]*"|\[[^\]]*\]|\{[^}]*\}/', ' ', (string) $expr);
    return preg_match('/[+\-*\/]|\babs\s*\(/i', $s) === 1;
}

const ARITH = ['arith' => true];

$fx = json_decode(file_get_contents(__DIR__ . '/when_fixture.json'), true);
$fz = json_decode(file_get_contents(__DIR__ . '/when_fuzz.json'), true);
check('fixtures load', is_array($fx) && isset($fx['eval'], $fx['errors'], $fx['refs']) && is_array($fz) && !empty($fz['cases']));

/** Every verdict the dialect gives for $ast on the row's values: both roles, three letter-case modes. */
function verdicts(array $ast, array $c)
{
    $values = isset($c['values']) && is_array($c['values']) ? $c['values'] : [];
    $nums = isset($c['numbers']) && is_array($c['numbers']) ? $c['numbers'] : [];
    $codes = isset($c['codes']) && is_array($c['codes']) ? array_fill_keys(array_map('strval', $c['codes']), true) : [];
    $out = [];
    foreach ([Logic::BLANK_PASSES, Logic::BLANK_INERT] as $blank) {
        foreach ([true, false, Logic::EXACT] as $case) {
            $out[] = Logic::evaluate($ast, $values, $blank, $case, $nums, $codes);
        }
    }
    return $out;
}

/** The same parse, verdicts and fields with the option as without it. */
function samePlain($label, array $c)
{
    $off = Logic::parse($c['expr']);
    $on = Logic::parse($c['expr'], ARITH);
    check($label . ' parses with arithmetic', !empty($on['ok']));
    if (empty($on['ok']) || empty($off['ok'])) return;
    check($label . ' same tree', json_encode($on['ast']) === json_encode($off['ast']));
    check($label . ' same verdicts', verdicts($on['ast'], $c) === verdicts($off['ast'], $c));
    check($label . ' same fields', Logic::referencedFields($on['ast']) === Logic::referencedFields($off['ast']));
}

// ---- when_fixture.json ----
$rows = 0;
foreach ($fx['eval'] as $c) {
    if (!isset($c['expr'])) continue;
    $rows++;
    samePlain('eval ' . $c['name'], $c);
}
foreach ($fx['refs'] as $c) {
    $rows++;
    samePlain('refs ' . $c['name'], $c);
}
$excepted = 0;
foreach ($fx['errors'] as $c) {
    $rows++;
    $on = Logic::parse($c['expr'], ARITH);
    if (hasArithToken($c['expr'])) { $excepted++; continue; }
    check('error ' . $c['name'] . ' still refused with arithmetic', empty($on['ok']));
    check('error ' . $c['name'] . ' keeps its message ("' . $c['errorContains'] . '")',
        empty($on['ok']) && stripos($on['error'], $c['errorContains']) !== false);
}
// the fixture's one arithmetic error row is the example the option exists for
check('fixture row "arithmetic" is the one excepted error row', $excepted === 1);
$r = Logic::parse('[a]+1>\'2\'', ARITH);
check('fixture row "arithmetic" parses with the option', !empty($r['ok']) && $r['ast'][2][0] === 'arith');

// ---- when_fuzz.json: same acceptance, verdicts and fields ----
$okBoth = 0; $rejBoth = 0; $newOk = 0; $newOkPlain = [];
foreach ($fz['cases'] as $i => $c) {
    $on = Logic::parse($c['expr'], ARITH);
    $off = Logic::parse($c['expr']);
    if (!empty($off['ok'])) {
        $okBoth++;
        check('fuzz ' . $i . ' ' . json_encode($c['expr']) . ' parses with arithmetic', !empty($on['ok']));
        if (empty($on['ok'])) continue;
        check('fuzz ' . $i . ' same tree', json_encode($on['ast']) === json_encode($off['ast']));
        $vals = isset($c['values']) && is_array($c['values']) ? $c['values'] : [];
        check('fuzz ' . $i . ' same verdict (assert)', Logic::evaluate($on['ast'], $vals, Logic::BLANK_PASSES, true) === $c['js']);
        if (array_key_exists('jsInert', $c)) check('fuzz ' . $i . ' same verdict (gate)', Logic::evaluate($on['ast'], $vals, Logic::BLANK_INERT, true) === $c['jsInert']);
        if (array_key_exists('jsCi', $c)) check('fuzz ' . $i . ' same verdict (assert, case-insensitive)', Logic::evaluate($on['ast'], $vals, Logic::BLANK_PASSES, false) === $c['jsCi']);
        if (array_key_exists('jsInertCi', $c)) check('fuzz ' . $i . ' same verdict (gate, case-insensitive)', Logic::evaluate($on['ast'], $vals, Logic::BLANK_INERT, false) === $c['jsInertCi']);
        check('fuzz ' . $i . ' same fields', json_encode(Logic::referencedFields($on['ast'])) === json_encode($c['jsRefs']));
        continue;
    }
    if (!empty($on['ok'])) {
        $newOk++;
        if (!hasArithToken($c['expr'])) $newOkPlain[] = $c['expr'];
        continue;
    }
    $rejBoth++;
}
check('fuzz: every case the corpus accepts is accepted without the option (corpus is current)', $okBoth === count(array_filter($fz['cases'], function ($c) { return !empty($c['ok']); })));
check('fuzz: no rejection without an arithmetic token is accepted with the option: ' . json_encode(array_slice($newOkPlain, 0, 5)), $newOkPlain === []);

// ---- the memo is keyed on the option ----
foreach (['[a]+1>2', '-[a]<0', 'abs([a])>1', '([a])=1'] as $e) {
    $a = Logic::parse($e);
    $b = Logic::parse($e, ARITH);
    $c2 = Logic::parse($e);
    check('memo: ' . $e . ' refused without the option, before and after a parse with it', empty($a['ok']) && empty($c2['ok']) && $a === $c2);
    check('memo: ' . $e . ' parses with the option', !empty($b['ok']));
}
$b = Logic::parse('[q]*2<[r]', ARITH);
$a = Logic::parse('[q]*2<[r]');
check('memo: an option-on parse first does not answer a plain parse', !empty($b['ok']) && empty($a['ok']));
$b = Logic::parse('[q]*3<[r]', ['arith' => true, 'qualified' => true]);
$a = Logic::parse('[q]*3<[r]', ['qualified' => true]);
check('memo: qualified and arithmetic are separate parts of the key', !empty($b['ok']) && empty($a['ok']));

// ---- parsePrefix: an annotation's condition with arithmetic reads whole (AST-1 kept without it) ----
$pp = function ($text, $opts = []) { $r = Logic::parsePrefix($text, $opts); return [$r['length'], $r['continues'], $r['extra']]; };
check('parsePrefix: "[a] <= [b] * 2" without the option is "[a] <= [b]" and the text "* 2", which the caller refuses (AST-1)',
    $pp('[a] <= [b] * 2') === [10, false, '* 2']);
check('parsePrefix: "[a] <= [b] * 2" with the option reads whole', $pp('[a] <= [b] * 2', ARITH) === [14, false, null]);
check('parsePrefix: "[a] >= [b] + 7 @NEXT" with the option stops at the next tag', $pp('[a] >= [b] + 7 @NEXT', ARITH) === [14, false, null]);
check('parsePrefix: "[a] <= [b] - 1 and [c]=\'1\'" with the option reads whole', $pp("[a] <= [b] - 1 and [c]='1'", ARITH) === [26, false, null]);
check('parsePrefix: "[a]=\'1\' - see SOP" is the condition and a refused note, with or without the option',
    $pp("[a]='1' - see SOP") === [7, false, '- see SOP'] && $pp("[a]='1' - see SOP", ARITH) === [7, false, '- see SOP']);
check('parsePrefix: "[a] <= [b] *" with the option goes on (the caller refuses it)', $pp('[a] <= [b] *', ARITH) === [10, true, null]);
check('parsePrefix: a condition then a note is unchanged by the option',
    $pp("[a]='1' not needed at screening", ARITH) === $pp("[a]='1' not needed at screening") && $pp("[a]='1' not needed at screening")[2] === null);
check('parsePrefix: "abs([a]-[b]) <= 2" with the option reads whole', $pp('abs([a]-[b]) <= 2', ARITH) === [17, false, null]);
check('parsePrefix: the next line that starts with "+ [c]" goes on with the option', $pp("[a]=[b]\n+ [c]", ARITH)[1] === true);

printf("arith_superset_php: %d checks, %d failure(s); fixture rows %d, fuzz both-accept %d, both-reject %d, newly accepted %d (all with arithmetic tokens)\n",
    $n, $fail, $rows, $okBoth, $rejBoth, $newOk);
exit($fail === 0 ? 0 : 1);
