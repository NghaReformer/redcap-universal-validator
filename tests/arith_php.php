<?php
/**
 * arith_php.php — arithmetic in conditions (server side).
 *
 * Runs every case of tests/arith_fixture.json through Logic::evaluate in both
 * roles (a test, where no answer passes, and a gate, where it stays off) and
 * under not; tests/arith_js.cjs runs the same cases through the browser twin,
 * so the two runtimes cannot disagree about a sum. The compiled cases go
 * through TemporalLogic::evaluate, as QRID_temporalEvaluate reads them.
 *
 * Then pins what the fixture cannot carry:
 *   - the $limited flag: a number past the digit limit, and a budget charge
 *     that is refused, give no answer and say so; the charge is asked before
 *     the work is done, and is asked for long numbers only,
 *   - the parse option: the memo keeps the two readings apart, and the
 *     condition keys take arithmetic only where modes.json says so,
 *   - requiredValues, canonicalKey, referencedFields, operandRef and the
 *     annotation grammar (parsePrefix, the hint when arithmetic is off),
 *   - fold: every field inside arithmetic counts, an off-page field is baked
 *     one at a time and only for a viewer entitled to it.
 *
 * Run:  php tests/arith_php.php
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../php/ExactDecimal.php';
require_once __DIR__ . '/../php/Logic.php';
require_once __DIR__ . '/../php/ModeRegistry.php';
require_once __DIR__ . '/../php/AnnotationRules.php';
require_once __DIR__ . '/../php/TemporalLogic.php';

use INSPIRE\UniversalValidator\AnnotationRules;
use INSPIRE\UniversalValidator\Logic;
use INSPIRE\UniversalValidator\ModeRegistry;
use INSPIRE\UniversalValidator\TemporalLogic;

$n = 0;
$fails = 0;
function check($label, $ok)
{
    global $n, $fails;
    $n++;
    if (!$ok) { $fails++; echo "FAIL: $label\n"; }
}
/** A fixture value: a string, checkbox codes, or {prefix, repeat, times, suffix}. */
function value($v)
{
    if (!is_array($v) || !isset($v['repeat'])) return $v;
    return (isset($v['prefix']) ? $v['prefix'] : '') . str_repeat($v['repeat'], $v['times']) . (isset($v['suffix']) ? $v['suffix'] : '');
}
function values(array $vs)
{
    $out = [];
    foreach ($vs as $k => $v) $out[$k] = value($v);
    return $out;
}
/** A compiled tree with its long literals written out. */
function tree($a)
{
    if (!is_array($a)) return $a;
    if (isset($a['repeat'])) return value($a);
    $out = [];
    foreach ($a as $k => $v) $out[$k] = tree($v);
    return $out;
}
const ARITH = ['arith' => true];

// ---- 1. the fixture ---------------------------------------------------------

$fx = json_decode(file_get_contents(__DIR__ . '/arith_fixture.json'), true);
check('fixture loads', is_array($fx) && count($fx['cases']) >= 60 && count($fx['compiled']) >= 15);
foreach ($fx['cases'] as $c) {
    $vals = values($c['values']);
    $numbers = isset($c['numbers']) ? $c['numbers'] : [];
    // the server keeps the codes as a set (UniversalValidator::missingDataCodes)
    $codes = isset($c['codes']) ? array_fill_keys($c['codes'], true) : [];
    foreach ([false, true] as $negated) {
        $expr = $negated ? 'not (' . $c['expr'] . ')' : $c['expr'];
        $p = Logic::parse($expr, ARITH);
        if (empty($p['ok'])) { check($c['name'] . ': ' . $expr . ' parses (' . (isset($p['error']) ? $p['error'] : '') . ')', false); continue; }
        foreach (['test' => Logic::BLANK_PASSES, 'gate' => Logic::BLANK_INERT] as $role => $blank) {
            $limited = false;
            $got = Logic::evaluate($p['ast'], $vals, $blank, false, $numbers, $codes, false, null, $limited);
            $want = $c['want'];
            if ($want === 'none' || $want === 'limit') $expect = ($role === 'test');
            else $expect = $negated ? !$want : $want;
            check($c['name'] . ': ' . $expr . ' as a ' . $role . ' is ' . json_encode($expect) . ' (got ' . json_encode($got) . ')', $got === $expect);
            check($c['name'] . ': ' . $expr . ' as a ' . $role . ($want === 'limit' ? ' says' : ' does not say') . ' it was not worked out',
                $limited === ($want === 'limit'));
        }
    }
}
foreach ($fx['compiled'] as $c) {
    $vals = isset($c['values']) ? $c['values'] : [];
    $read = function ($f, $code) use ($vals) { return isset($vals[$f]) ? $vals[$f] : ''; };
    $ast = tree($c['ast']);
    foreach ([false, true] as $negated) {
        $a = $negated ? ['not', $ast] : $ast;
        foreach (['test' => true, 'gate' => false] as $role => $blank) {
            $got = TemporalLogic::evaluate($a, $read, $blank);
            $want = $c['want'];
            if ($want === 'none') $expect = ($role === 'test');
            elseif ($want === 'unknown' || $want === 'limit') $expect = null;
            else $expect = $negated ? !$want : $want;
            check('compiled ' . $c['name'] . ($negated ? ' under not' : '') . ' as a ' . $role . ' is ' . json_encode($expect)
                . ' (got ' . json_encode($got) . ')', $got === $expect);
        }
    }
}

// ---- 2. the limit and the budget ---------------------------------------------

$long = '1' . str_repeat('7', 2000);
$p = Logic::parse('[a] * [b] > 0', ARITH);
$asked = [];
$charge = function ($units) use (&$asked) { $asked[] = $units; return true; };
$limited = false;
check('budget: a long product is worked out when the charge is paid',
    Logic::evaluate($p['ast'], ['a' => $long, 'b' => $long], Logic::BLANK_PASSES, false, [], [], false, $charge, $limited) === true && !$limited);
check('budget: a long product is charged (asked ' . json_encode($asked) . ')', $asked && max($asked) > 0);
$refusedAt = null;
$computed = false;
$limited = false;
$refuse = function ($units) use (&$refusedAt) { $refusedAt = $units; return false; };
$got = Logic::evaluate($p['ast'], ['a' => $long, 'b' => $long], Logic::BLANK_PASSES, false, [], [], false, $refuse, $limited);
check('budget: a refused charge gives no answer to a test, and says so', $got === true && $limited === true);
$limited = false;
$got = Logic::evaluate($p['ast'], ['a' => $long, 'b' => $long], Logic::BLANK_INERT, false, [], [], false, $refuse, $limited);
check('budget: a refused charge gives no answer to a gate, and says so', $got === false && $limited === true);
$limited = false;
$np = Logic::parse('not ([a] * [b] > 0)', ARITH);
$got = Logic::evaluate($np['ast'], ['a' => $long, 'b' => $long], Logic::BLANK_PASSES, false, [], [], false, $refuse, $limited);
check('budget: a refused charge under not gives no answer, and says so', $got === true && $limited === true);
$asked = [];
$limited = false;
Logic::evaluate(Logic::parse('[a] * [b] + 1 > 0', ARITH)['ast'], ['a' => '12', 'b' => '3.5'], Logic::BLANK_PASSES, false, [], [], false, $charge, $limited);
check('budget: short numbers are not charged (asked ' . json_encode($asked) . ')', !array_filter($asked) && !$limited);
// The charge comes before the work: a refused one leaves the numbers unread by ExactDecimal.
$asked = [];
$order = [];
$watch = function ($units) use (&$order) { $order[] = 'charge'; return false; };
$limited = false;
Logic::evaluate(Logic::parse('[a] / [b] = 1', ARITH)['ast'], ['a' => $long, 'b' => $long . '1'], Logic::BLANK_PASSES, false, [], [], false, $watch, $limited);
check('budget: a long division is charged, and refused it says so', $order === ['charge'] && $limited);
// A comparison is charged too: two long fractions are cross-multiplied.
$asked = [];
$limited = false;
Logic::evaluate(Logic::parse('[a] / 3 < [b] / 7', ARITH)['ast'], ['a' => $long, 'b' => $long], Logic::BLANK_PASSES, false, [], [], false, $charge, $limited);
check('budget: comparing two long fractions is charged', count(array_filter($asked)) >= 1);
// Not arithmetic: nothing changes, and nothing is charged.
$asked = [];
$limited = false;
check('budget: a plain comparison is not charged and never limited',
    Logic::evaluate(Logic::parse('[a] > 5', ARITH)['ast'], ['a' => $long], Logic::BLANK_PASSES, false, [], [], false, $charge, $limited) === true
    && !$asked && !$limited);
// The limit inside a larger condition: "or" with a true member is still true, but the flag is set.
$limited = false;
$got = Logic::evaluate(Logic::parse('[a] * [b] > 0 or [c] = 1', ARITH)['ast'],
    ['a' => '1' . str_repeat('0', 2100), 'b' => '1' . str_repeat('0', 2100), 'c' => '2'], Logic::BLANK_INERT, false, [], [], false, null, $limited);
check('limit: a gate whose only true member was not worked out stays off, and says so', $got === false && $limited);

// ---- 3. the parse option -------------------------------------------------------

check('parse: without the option, + is refused', empty(Logic::parse('[a] + [b] > 1')['ok']));
check('parse: with it, + is read', !empty(Logic::parse('[a] + [b] > 1', ARITH)['ok']));
check('parse: the memo keeps the readings apart', empty(Logic::parse('[a] + [b] > 1')['ok']));
check('parse: with qualified too', !empty(Logic::parse('[a] + [b] > 1', ['qualified' => true, 'arith' => true])['ok'])
    && empty(Logic::parse('[a] + [b] > 1', ['qualified' => true])['ok']));
foreach (['when' => true, 'assert' => true, 'counterWhen' => true] as $key => $takes) {
    check('condOptions: "' . $key . '" takes arithmetic', ModeRegistry::condOptions($key, ARITH) === ARITH);
    check('condOptions: "' . $key . '" takes none unless asked', ModeRegistry::condOptions($key, []) === []);
}
check('condOptions: a key that is no condition key takes none', ModeRegistry::condOptions('existsWhere', ARITH) === []);
check('condOptions: qualified passes through', ModeRegistry::condOptions('when', ['qualified' => true, 'arith' => true]) === ['qualified' => true, 'arith' => true]
    && ModeRegistry::condOptions('existsWhere', ['qualified' => true, 'arith' => true]) === ['qualified' => true]);
check('operandRef: an operand is one field, never arithmetic',
    ModeRegistry::operandRef('[a]+1', ARITH) === null && ModeRegistry::operandRef('-[a]', ARITH) === null
    && ModeRegistry::operandRef('abs([a])', ARITH) === null && ModeRegistry::operandRef('[a]', ARITH) === ['ref', 'a', null]);

// ---- 4. the walks ----------------------------------------------------------------

$ast = Logic::parse('[t] = [a] + [b] * -[c] and abs([d]) > [e(2)]', ARITH)['ast'];
$refs = array_map(function ($r) { return $r[0] . '(' . (string) $r[1] . ')'; }, Logic::referencedFields($ast));
sort($refs);
check('referencedFields: every field inside arithmetic (' . implode(' ', $refs) . ')', $refs === ['a()', 'b()', 'c()', 'd()', 'e(2)', 't()']);
$rf = ModeRegistry::refFields(['type' => 'constraint', 'fields' => ['t'], 'assert' => '[t] = [a] + [b] * 2', 'when' => 'abs([c]) > 1',
    'branches' => [['when' => '[d] - 1 > 0']]]);
$rf = array_map('strval', $rf);
sort($rf);
check('refFields: every field of every condition, inside arithmetic too (' . implode(' ', $rf) . ')', array_values(array_intersect(['a', 'b', 'c', 'd', 't'], $rf)) === ['a', 'b', 'c', 'd', 't']);
$rf = array_map('strval', ModeRegistry::refFields(['type' => 'counter', 'fields' => ['n'], 'counterWhen' => '[e] * 2 > 1']));
check('refFields: a @UVCOUNTER "when" with arithmetic (' . implode(' ', $rf) . ')', in_array('e', $rf, true));
check('requiredValues: arithmetic needs no value of its own',
    Logic::requiredValues(Logic::parse('[a] = 1 + 1', ARITH)['ast']) === []
    && Logic::requiredValues(Logic::parse('[a] + 0 = 1', ARITH)['ast']) === []
    && Logic::requiredValues(Logic::parse('[a] = [b] * 2 and [c] = 1', ARITH)['ast']) === ['c()' => ['1']]);
check('canonicalKey: spacing does not matter', Logic::canonicalKey('[a]+[b]*2>1') === Logic::canonicalKey('[a] + [b] * 2 > 1'));
check('canonicalKey: the operation matters', Logic::canonicalKey('[a] + [b] > 1') !== Logic::canonicalKey('[a] - [b] > 1')
    && Logic::canonicalKey('[a] * [b] > 1') !== Logic::canonicalKey('[a] / [b] > 1'));
check('canonicalKey: the order of operands matters', Logic::canonicalKey('[a] - [b] > 1') !== Logic::canonicalKey('[b] - [a] > 1')
    && Logic::canonicalKey('[a] / [b] > 1') !== Logic::canonicalKey('[b] / [a] > 1'));
check('canonicalKey: brackets that change the reading matter', Logic::canonicalKey('([a] + [b]) * 2 > 1') !== Logic::canonicalKey('[a] + [b] * 2 > 1'));
check('canonicalKey: a minus and abs matter', Logic::canonicalKey('-[a] > 1') !== Logic::canonicalKey('[a] > 1')
    && Logic::canonicalKey('abs([a]) > 1') !== Logic::canonicalKey('[a] > 1'));
check('canonicalKey: a literal matters', Logic::canonicalKey('[a] * 2 > 1') !== Logic::canonicalKey('[a] * 3 > 1'));

// ---- 5. fold -----------------------------------------------------------------------

$pa = Logic::parse('[t] = [x] + [y]', ARITH)['ast'];
$frozen = false; $blocked = []; $snapshot = [];
$f = Logic::fold($pa, ['x' => '3', 'y' => '4', 't' => ''], ['t' => true], ['x' => true, 'y' => true], $frozen, [], $blocked, $snapshot);
check('fold: each off-page field is baked as its own number, never pre-summed (' . json_encode($f) . ')',
    $f === ['cmp', '=', ['ref', 't', null], ['arith', '+', [['lit', '3'], ['lit', '4']]]]);
check('fold: every baked field is named for the snapshot', isset($snapshot['x'], $snapshot['y']) && !$frozen);
$frozen = false; $blocked = []; $snapshot = [];
$f = Logic::fold($pa, ['x' => '3', 'y' => '4', 't' => '7'], ['t' => true], ['x' => true], $frozen, [], $blocked, $snapshot);
check('fold: a field the viewer may not see keeps the whole comparison off the page (' . json_encode($f) . ')',
    $f[0] === 'const' && $frozen && strpos(json_encode($f), '"3"') === false && strpos(json_encode($f), '"4"') === false);
$frozen = false; $blocked = []; $snapshot = [];
$f = Logic::fold($pa, ['x' => '3', 'y' => '4', 't' => '7'], ['t' => true], [], $frozen, [], $blocked, $snapshot);
check('fold: no off-page field is baked for a viewer entitled to none', $f[0] === 'const' && $frozen && !$snapshot);
$frozen = false; $blocked = []; $snapshot = [];
$f = Logic::fold($pa, ['x' => '12,5', 'y' => '', 't' => ''], ['t' => true], ['x' => true, 'y' => true], $frozen, [], $blocked, $snapshot,
    Logic::BLANK_PASSES, false, ['x' => 'comma']);
check('fold: a comma decimal is baked as the number it is, a blank as blank (' . json_encode($f) . ')',
    $f === ['cmp', '=', ['ref', 't', null], ['arith', '+', [['lit', '12.5'], ['lit', '']]]]);
$frozen = false; $blocked = []; $snapshot = [];
$f = Logic::fold(Logic::parse('[t] = [x] + [y]', ARITH)['ast'], ['x' => '3', 'y' => '4', 't' => '7'], [], ['x' => true, 'y' => true, 't' => true],
    $frozen, [], $blocked, $snapshot);
check('fold: a comparison of off-page fields only is settled on the server', $f === ['const', true]);
$frozen = false; $blocked = []; $snapshot = [];
$f = Logic::fold(Logic::parse('[t] = [x] + [y]', ARITH)['ast'], ['x' => 'UNK', 'y' => '4', 't' => '7'], ['t' => true], ['x' => true, 'y' => true],
    $frozen, [], $blocked, $snapshot, Logic::BLANK_PASSES, false, [], ['UNK' => true]);
check('fold: a Missing Data Code off the page is not baked (' . json_encode($f) . ')', strpos(json_encode($f), 'UNK') === false);
$frozen = false; $blocked = []; $snapshot = [];
$big = '1' . str_repeat('0', 2100);
$f = Logic::fold(Logic::parse('[x] * [y] > 0', ARITH)['ast'], ['x' => $big, 'y' => $big], [], ['x' => true, 'y' => true], $frozen, [], $blocked, $snapshot);
check('fold: a comparison settled here past the digit limit fails the test, as the page reads it', $f === ['const', false]);
$frozen = false; $blocked = []; $snapshot = [];
$f = Logic::fold(Logic::parse('[x] * [y] > 0', ARITH)['ast'], ['x' => $big, 'y' => $big], [], ['x' => true, 'y' => true], $frozen, [], $blocked, $snapshot,
    Logic::BLANK_INERT);
check('fold: a gate settled here past the digit limit stays off', $f === ['const', false]);
$frozen = false; $blocked = []; $snapshot = [];
$f = Logic::fold(Logic::parse('[t] = [x] + 1', ARITH)['ast'], ['x' => '3'], ['t' => true], ['x' => true], $frozen, [], $blocked, $snapshot);
check('fold: a live field inside arithmetic stays live', $f === ['cmp', '=', ['ref', 't', null], ['arith', '+', [['lit', '3'], ['lit', '1']]]]);
$frozen = false; $blocked = []; $snapshot = [];
$f = Logic::fold(Logic::parse('[t] + [x] > 1', ARITH)['ast'], ['x' => '3'], ['t' => true], ['x' => true], $frozen, [], $blocked, $snapshot);
check('fold: a live and an off-page field in one operand mix', $f === ['cmp', '>', ['arith', '+', [['ref', 't', null], ['lit', '3']]], ['lit', '1']]);
$frozen = false; $blocked = []; $snapshot = [];
$f = Logic::fold(Logic::parse('[t] + [x] > 1', ARITH)['ast'], ['x' => '3'], ['t' => true], ['x' => true], $frozen, ['x' => 'event'], $blocked, $snapshot);
check('fold: an unresolved field inside arithmetic blocks the comparison', isset($blocked['x']) && strpos(json_encode($f), '"3"') === false);

// ---- 6. the annotation grammar ------------------------------------------------------

$tag = function ($ann, array $opts = []) { $f = AnnotationRules::parseAllTags($ann, $opts); return $f[0]; };
check('grammar: a bare @UVASSERT with arithmetic reads whole when the project allows it',
    $tag('@UVASSERT=[a] <= [b] * 2', ARITH) === ['type' => 'constraint', 'assert' => '[a] <= [b] * 2']);
$e = $tag('@UVASSERT=[a] <= [b] * 2');
check('grammar: and is refused when it does not, naming "* 2" and how to allow it',
    isset($e['error']) && strpos($e['error'], 'followed by "* 2"') !== false && strpos($e['error'], AnnotationRules::ARITH_OFF) !== false
    && !isset($e['assert']));
$e = $tag('@UVASSERT="[a] <= [b] * 2"');
check('grammar: a quoted condition with arithmetic, refused when the project does not allow it, says how to allow it',
    isset($e['error']) && strpos($e['error'], 'the "assert" condition uses arithmetic') !== false && strpos($e['error'], AnnotationRules::ARITH_OFF) !== false);
$e = $tag('@UVREQUIRED={"when":"[a] + [b] > 2"}');
check('grammar: a "when" with arithmetic says how to allow it', isset($e['error']) && strpos($e['error'], AnnotationRules::ARITH_OFF) !== false);
check('grammar: and is read when the project allows it', $tag('@UVREQUIRED={"when":"[a] + [b] > 2"}', ARITH) === ['type' => 'required', 'when' => '[a] + [b] > 2']);
$e = $tag('@UVREQUIRED={"when":"[a] + > 2"}');
check('grammar: a condition that would not parse with arithmetic keeps its own error', isset($e['error']) && strpos($e['error'], AnnotationRules::ARITH_OFF) === false);
// "where" takes arithmetic where the project allows it (red team 2026-11-25, integration 9)
$e = $tag('@UVEXISTS={"in":"record","where":"[a] + 1 > 2"}', ARITH);
check('grammar: "where" takes arithmetic when the project allows it', !isset($e['error']) && isset($e['existsWhere'])
    && $e['existsWhere'] === '[a] + 1 > 2');
$e = $tag('@UVEXISTS={"in":"record","where":"[a] + 1 > 2"}');
check('grammar: and is refused when it does not, saying how to allow it', isset($e['error'])
    && strpos($e['error'], 'the "where" condition uses arithmetic') !== false && strpos($e['error'], AnnotationRules::ARITH_OFF) !== false
    && strpos($e['error'], 'event or instance') === false);
$e = $tag('@UVASSERT=[a] <= [b] - see the SOP', ARITH);
check('grammar: a note after a minus is still refused with arithmetic on', isset($e['error']) && strpos($e['error'], 'followed by "- see the SOP"') !== false);
$e = $tag('@UVASSERT=[a] <= [b] * 2 2 visits', ARITH);
check('grammar: text after arithmetic is refused', isset($e['error']) && !isset($e['assert']));
check('grammar: a note in words after arithmetic is a note', $tag('@UVASSERT=[a] <= [b] * 2 see the SOP', ARITH) === ['type' => 'constraint', 'assert' => '[a] <= [b] * 2']);
$e = $tag('@UVASSERT={"assert":"[d] + 1 > [e]","when":"datediff([a],[b],\"d\") > 1"}', ARITH);
check('grammar: a date function points to @UVWINDOW', isset($e['error']) && strpos($e['error'], '@UVWINDOW') !== false);

$e = $tag('@UVCOUNTER={"when":"[a] + [b] > 2"}');
check('grammar: a @UVCOUNTER "when" with arithmetic says how to allow it (' . json_encode($e) . ')',
    isset($e['error']) && strpos($e['error'], AnnotationRules::ARITH_OFF) !== false);
$e = $tag('@UVCOUNTER={"when":"[a] + [b] > 2"}', ARITH);
check('grammar: and is read when the project allows it (' . json_encode($e) . ')', !isset($e['error']) && $e['counterWhen'] === '[a] + [b] > 2');
$e = $tag('@UVCOUNTER={"when":"[e1][a] + [b] > 2"}', ['qualified' => true, 'arith' => true]);
check('grammar: a @UVCOUNTER "when" still takes no event reference', isset($e['error']));

// The digits read a [field] the same way the machine-integer walk does. A long item first
// leaves that walk, so the items after it are read by the digits.
$big = '12345678901234567890';
$p = Logic::parse('[big] + [a] > 0', ['arith' => true]);
check('digits: a Missing Data Code after a long item has no number (a gate stays off)',
    Logic::evaluate($p['ast'], ['big' => $big, 'a' => '-99'], Logic::BLANK_INERT, false, [], ['-99' => true]) === false
    && Logic::evaluate($p['ast'], ['big' => $big, 'a' => '-99'], Logic::BLANK_INERT) === true);
$p = Logic::parse('[big] + [a] = 12345678901234567902.5', ['arith' => true]);
check('digits: a comma field after a long item reads 12,5 as 12.5',
    Logic::evaluate($p['ast'], ['big' => $big, 'a' => '12,5'], Logic::BLANK_INERT, false, ['a' => 'comma']) === true);

echo "arith_php: $n checks, $fails failure(s)\n";
exit($fails ? 1 : 0);
