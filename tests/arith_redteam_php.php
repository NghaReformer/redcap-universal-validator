<?php
/**
 * arith_redteam_php.php: the findings of the red teams of 2026-11-25 on
 * arithmetic in conditions (reports/arith-redteam-2026-11-25/), each held as the
 * behaviour the fix gives. RT-P* are the parser findings, RT-S* the privacy and
 * security ones, RT-E* the evaluator ones.
 *
 * Run:  php tests/arith_redteam_php.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../php/ExactDecimal.php';
require_once __DIR__ . '/../php/Logic.php';
require_once __DIR__ . '/../php/ModeRegistry.php';
require_once __DIR__ . '/../php/AnnotationRules.php';

use INSPIRE\UniversalValidator\AnnotationRules;
use INSPIRE\UniversalValidator\Logic;

$n = 0; $fails = 0;
function check($label, $ok) { global $n, $fails; $n++; if (!$ok) { $fails++; echo "FAIL: $label\n"; } }
/** The first fragment of an annotation, read with arithmetic on or off. */
function frag($ann, $arith) { $r = AnnotationRules::parseAllTags($ann, ['arith' => $arith]); return $r[0]; }
function shown($f) { return isset($f['error']) ? 'error: ' . $f['error'] : 'assert ' . json_encode($f['assert'] ?? ($f['when'] ?? null)); }

// ---- RT-P1: turning the setting on breaks bare conditions that had nothing to do with arithmetic.
// The next line of the annotation starts with "*", "+", "/" or "- <digit|[|(>": with arithmetic off the
// condition reads and the next line is ignored; with it on parsePrefix calls that "goes on as a condition"
// and the rule is refused. A project that enables arithmetic loses rules it already had.
foreach ([
    "* both dates are required", "+ checked at every visit", "/ see the SOP",
    "- (see the SOP)", "*Note: entered by the nurse",
] as $next) {
    $ann = "@UVASSERT=[end] >= [start]\n" . $next;
    $off = frag($ann, false);
    $on = frag($ann, true);
    check('RT-P1 next line ' . json_encode($next) . ': arithmetic off reads the condition (' . shown($off) . ')', ($off['assert'] ?? null) === '[end] >= [start]');
    check('RT-P1 next line ' . json_encode($next) . ': arithmetic on reads the same condition (' . shown($on) . ')', ($on['assert'] ?? null) === '[end] >= [start]');
}
// A next line that does read as more of the condition with arithmetic is refused, never guessed at, and the
// refusal names that line.
foreach (["- 2 nurses sign the form", "- [start] is the consent date", "* 2"] as $next) {
    $on = frag("@UVASSERT=[end] >= [start]\n" . $next, true);
    check('RT-P1 next line ' . json_encode($next) . ' that reads as arithmetic is refused, naming the line (' . shown($on) . ')',
        isset($on['error']) && strpos($on['error'], 'start of the next line') !== false);
}
// the same text as @UVREQUIRED (a "when")
$on = frag("@UVREQUIRED=[consent] = '1'\n* required once consent is given", true);
check('RT-P1 @UVREQUIRED next line "* ...": arithmetic on reads the condition (' . shown($on) . ')', !isset($on['error']));

// ---- RT-P2: with arithmetic off, the refusal of a bare condition that uses arithmetic does not name the setting
// in the most common spellings. AnnotationRules::readValue falls back to the first word when parsePrefix finds no
// prefix that ends at a space, so condError never sees the whole condition.
foreach ([
    '@UVASSERT=[p1] + [p2] = 100', '@UVASSERT=[a] <= [b]*2', '@UVASSERT=abs([a]-[b]) <= 1', '@UVASSERT=-[a] <= [b]',
    '@UVASSERT=([a]+[b])*2 <= [c]', '@UVASSERT=[t] = [a]+[b]', '@UVREQUIRED=[a] - [b] > 2',
] as $ann) {
    $off = frag($ann, false);
    $on = frag($ann, true);
    check('RT-P2 ' . $ann . ': parses with arithmetic on (' . shown($on) . ')', !isset($on['error']));
    check('RT-P2 ' . $ann . ': with arithmetic off the refusal names the setting (' . shown($off) . ')',
        isset($off['error']) && strpos($off['error'], AnnotationRules::ARITH_OFF) !== false);
}

// ---- RT-P3 (pre-existing, AST-1 class, more likely now): arithmetic spelled in words after a bare condition
// is read as a note in plain words, so a shorter rule is enforced without a word, arithmetic on or off.
foreach (['x 2', 'times 2', 'plus 7', 'minus 7', 'mod 5', 'divided by 2', 'x2'] as $tail) {
    foreach ([false, true] as $arith) {
        $f = frag('@UVASSERT=[dose] <= [max] ' . $tail, $arith);
        check('RT-P3 "[dose] <= [max] ' . $tail . '" (arith ' . ($arith ? 'on' : 'off') . ') is not enforced as "[dose] <= [max]" (' . shown($f) . ')',
            ($f['assert'] ?? null) !== '[dose] <= [max]');
    }
}

// ---- RT-P4 (Info): refusal texts that name the wrong thing.
$p = Logic::parse('1+1=1+1', ['arith' => true]);
check('RT-P4 "1+1=1+1" is not said to compare a reference with itself (' . ($p['error'] ?? 'ok') . ')',
    empty($p['ok']) && strpos($p['error'], 'reference') === false);
$p = Logic::parse("[a] / '0' > 1", ['arith' => true]);
$q = Logic::parse("[a] * '0' > 1", ['arith' => true]);
check("RT-P4 \"[a] / '0'\" is refused as text in arithmetic, as \"[a] * '0'\" is (" . ($p['error'] ?? 'ok') . ')',
    empty($p['ok']) && strpos($p['error'], 'text') !== false && strpos($q['error'], 'text') !== false);
$p = Logic::parse('[b][any-instance] > [a] + 1', ['arith' => true, 'qualified' => true]);
check('RT-P4 a set compared with arithmetic is not said to be "in arithmetic" (' . ($p['error'] ?? 'ok') . ')',
    empty($p['ok']) && strpos($p['error'], 'puts the set') === false);

// ---- RT-P5 (Info): a divisor written only with literals that is zero is accepted, and never has an answer.
foreach (['abs(0)', '(1-1)', '(0*5)', '(0+0)', '-abs(-0)'] as $d) {
    $p = Logic::parse('[a] / ' . $d . ' > 1', ['arith' => true]);
    check('RT-P5 "[a] / ' . $d . '" is refused as a division by zero (' . (empty($p['ok']) ? $p['error'] : 'accepted') . ')', empty($p['ok']));
}

// ---- RT-P6 (pre-existing in AST-10's codeCompared, widened by arithmetic to all six operators): fold asks
// whether ANY plain [field] of a mixed comparison holds a Missing Data Code, the live one included, using the
// value SAVED for it. A field on this page saved as UNK settles the comparison to a constant, so the page never
// judges the number the user now types into it: a hard-block test passes, and a gate stays off, until reload.
foreach (['[a] + [b] > 10', '[a] * 1 = [b]', '[b] - [a] < 0', '[a] > [b]'] as $t) {
    $p = Logic::parse($t, ['arith' => true]);
    $fr = false; $bl = []; $sn = [];
    $f = Logic::fold($p['ast'], ['a' => 'UNK', 'b' => '3'], ['a' => true], ['b' => true], $fr, [], $bl, $sn, Logic::BLANK_PASSES, false, [], ['UNK' => true]);
    check('RT-P6 "' . $t . '" with live [a] saved as UNK stays live for the page (folded to ' . json_encode($f) . ')', $f[0] === 'cmp');
    $fr = false; $bl = []; $sn = [];
    $g = Logic::fold($p['ast'], ['a' => '4', 'b' => 'UNK'], ['a' => true], ['b' => true], $fr, [], $bl, $sn, Logic::BLANK_PASSES, false, [], ['UNK' => true]);
    check('sound: "' . $t . '" with off-page [b] saved as UNK has no answer (folded to ' . json_encode($g) . ')', $g === ['const', true]);
}

// ---- RT-P7 (Low): a space after a unary minus turns a literal into arithmetic, and arithmetic has no answer on a
// blank where "=" answers by identity, so two spellings of one number give two verdicts.
$lit = Logic::parse('[a] = -5', ['arith' => true]);
$neg = Logic::parse('[a] = - 5', ['arith' => true]);
foreach ([Logic::BLANK_PASSES => 'test', Logic::BLANK_INERT => 'gate'] as $blank => $role) {
    $x = Logic::evaluate($lit['ast'], ['a' => ''], (bool) $blank);
    $y = Logic::evaluate($neg['ast'], ['a' => ''], (bool) $blank);
    check('RT-P7 as a ' . $role . ', "[a] = -5" and "[a] = - 5" agree on a blank [a] (' . json_encode($x) . ' vs ' . json_encode($y) . ')', $x === $y);
}

// ---- sound (no finding): the memo, the trailing note, the setting named where the reading has a prefix
$t = '[a] + 1 > 2';
check('sound: memo keeps the readings apart (off, on, off)', empty(Logic::parse($t)['ok']) && !empty(Logic::parse($t, ['arith' => true])['ok'])
    && empty(Logic::parse($t)['ok']) && !empty(Logic::parse($t, ['arith' => true, 'qualified' => true])['ok']) && empty(Logic::parse($t, ['qualified' => true])['ok']));
$f = frag('@UVASSERT=[a] <= [b] * 2 trailing note', true);
check('sound: "[a] <= [b] * 2 trailing note" reads whole with arithmetic on (' . shown($f) . ')', ($f['assert'] ?? null) === '[a] <= [b] * 2');
$f = frag('@UVASSERT=[a] <= [b] * 2 trailing note', false);
check('sound: ... and is refused, naming the setting, with it off (' . shown($f) . ')', isset($f['error']) && strpos($f['error'], AnnotationRules::ARITH_OFF) !== false);
$f = frag('@UVASSERT=[a] <= [b] * 2 3 more', true);
check('sound: a note that starts with a digit is refused (' . shown($f) . ')', isset($f['error']));
$f = frag('@UVASSERT=[a] <= [b] -see note', true);
check('sound: a note that starts with a sign is refused (' . shown($f) . ')', isset($f['error']));

// ---- RT-P10: [a]+[b] and [b]+[a] are one condition; [a]-[b] and [b]-[a] are two.
$key = function ($t) { return Logic::canonicalKey($t); };
check('RT-P10 "+" sorts its operands in the canonical key', $key('[a]+[b] > 10') === $key('[b]+[a] > 10'));
check('RT-P10 "*" sorts its operands in the canonical key', $key('[a]*[b] > 10') === $key('[b]*[a] > 10'));
check('RT-P10 "-" keeps its operands in order', $key('[a]-[b] > 10') !== $key('[b]-[a] > 10'));
check('RT-P10 "/" keeps its operands in order', $key('[a]/[b] > 10') !== $key('[b]/[a] > 10'));

// ---- RT-S1: a comparison that mixes a live field with an off-page field this viewer may not read is frozen to
// the constant for no answer. Worked out from the live field's saved value, it told the viewer one bit per save,
// and a binary search over saved values found the protected sum.
foreach (['[u] >= [x] + [y]', '[u] >= [x]'] as $t) {
    $p = Logic::parse($t, ['arith' => true]);
    foreach ([Logic::BLANK_PASSES, Logic::BLANK_INERT] as $blank) {
        $seen = [];
        foreach (['73760', '73761', '0', '99999999'] as $u) {
            $fr = false; $bl = []; $sn = [];
            $seen[] = json_encode(Logic::fold($p['ast'], ['u' => $u, 'x' => '70000', 'y' => '3761'], ['u' => true], [], $fr, [], $bl, $sn, $blank));
            if (!$fr) $seen[] = 'not frozen';
        }
        check('RT-S1 "' . $t . '" frozen for a viewer who may not read [x]: the same constant whatever [u] holds (' . implode(' ', array_unique($seen)) . ')',
            array_unique($seen) === [json_encode(['const', (bool) $blank])]);
    }
}

// ---- RT-S3: a product past the digit limit is refused before it is formed, so it costs nothing; a blank item
// settles a comparison before any product beside it is paid for.
$big = '1' . str_repeat('0', 4095);
check('RT-S3 a product that cannot fit costs nothing', \INSPIRE\UniversalValidator\ExactDecimal::multiplyCost($big, $big) === 0);
check('RT-S3 ... and one that fits still pays', \INSPIRE\UniversalValidator\ExactDecimal::multiplyCost(str_repeat('9', 2000), str_repeat('9', 2000)) > 0);
$paid = function ($t, array $values) {
    $units = 0; $limited = false;
    $charge = function ($u) use (&$units) { $units += $u; return true; };
    $v = Logic::evaluate(Logic::parse($t, ['arith' => true])['ast'], $values, Logic::BLANK_PASSES, false, [], [], false, $charge, $limited);
    return [$v, $limited, $units];
};
list($v, $lim, $units) = $paid('[p] < [q]*[q] + [q]*[q] + [q]*[q]', ['p' => '1', 'q' => $big]);
check('RT-S3 three products past the limit: a limit, and nothing paid (' . $units . ' units)', $lim === true && $units === 0);
list($v, $lim, $units) = $paid('[p] < [z] + [q]*[q] + [q]*[q]', ['p' => '1', 'q' => str_repeat('7', 2000), 'z' => '']);
check('RT-S3 a blank item beside long products: no answer, nothing paid (' . $units . ' units)', $v === true && $lim === false && $units === 0);
list($v, $lim, $units) = $paid('[p] < [q]*[q] + [z]', ['p' => '1', 'q' => str_repeat('7', 2000), 'z' => '']);
check('RT-S3 ... written after them too (' . $units . ' units)', $v === true && $lim === false && $units === 0);
list($v, $lim, $units) = $paid('[p] < [a] / [z] + [q]*[q]', ['p' => '1', 'q' => str_repeat('7', 2000), 'a' => '1', 'z' => '0']);
check('RT-S3 a division by zero beside a long product: no answer, the product not paid for (' . $units . ' units)', $v === true && $lim === false && $units === 0);

// ---- RT-E6: a term past the digit limit inside and/or is a rule problem only when no other term decides,
// whichever order the terms are written in.
$x3 = str_repeat('7', 3000);
foreach ([
    ['[x]*[y] > 1 or [f] = 1', ['f' => '1'], true, false], ['[f] = 1 or [x]*[y] > 1', ['f' => '1'], true, false],
    ['[x]*[y] > 1 and [f] = 1', ['f' => '0'], false, false], ['[f] = 1 and [x]*[y] > 1', ['f' => '0'], false, false],
    ['[x]*[y] > 1 or [f] = 1', ['f' => '0'], null, true], ['[f] = 1 and [x]*[y] > 1', ['f' => '1'], null, true],
    ['not ([x]*[y] > 1 or [f] = 1)', ['f' => '1'], false, false],
] as list($t, $vals, $want, $wantLimited)) {
    $lim = false;
    $v = Logic::evaluate(Logic::parse($t, ['arith' => true])['ast'], $vals + ['x' => $x3, 'y' => $x3], Logic::BLANK_PASSES, false, [], [], false, null, $lim);
    check('RT-E6 "' . $t . '" with ' . json_encode($vals) . ': ' . ($wantLimited ? 'a rule problem' : json_encode($want)) . ' (got ' . json_encode($v) . ', limited ' . json_encode($lim) . ')',
        $lim === $wantLimited && ($wantLimited || $v === $want));
}

// ---- integration 4: an event or instance value that is a Missing Data Code has no number, as a
// [field] holding one has none; and the 32-operation cap is 32.
$q = Logic::parse('[event_1_arm_1][a] + 1 > 0', ['qualified' => true, 'arith' => true]);
check('integration 4: an event reference parses in arithmetic', !empty($q['ok']));
$key = Logic::refKey(['qref', 'a', null, 'event_1_arm_1', null]);
foreach ([['-99', true], ['UNK', true], ['3', true], ['-5', false]] as list($held, $want)) {
    // a test (BLANK_PASSES): no answer passes; -5 + 1 > 0 is false
    $v = Logic::evaluate($q['ast'], [$key => $held], Logic::BLANK_PASSES, false, [], ['-99' => true, 'UNK' => true]);
    check('integration 4: an event value of ' . $held . ' in arithmetic gives ' . json_encode($want) . ' (got ' . json_encode($v) . ')', $v === $want);
}
$v = Logic::evaluate($q['ast'], [$key => '-99'], Logic::BLANK_INERT, false, [], ['-99' => true]);
check('integration 4: ... and a gate over a Missing Data Code stays off (got ' . json_encode($v) . ')', $v === false);
$ops = function ($k) { return '[a]' . str_repeat(' + 1', $k) . ' > 0'; };
check('integration 4: 32 operations parse', !empty(Logic::parse($ops(32), ['arith' => true])['ok']));
$p33 = Logic::parse($ops(33), ['arith' => true]);
check('integration 4: a 33rd is refused (' . ($p33['error'] ?? 'ok') . ')', empty($p33['ok']) && strpos($p33['error'], 'more than 32 arithmetic operations') !== false);

echo sprintf("arith_redteam_php: %d checks, %d failure(s)\n", $n, $fails);
exit($fails === 0 ? 0 : 1);
