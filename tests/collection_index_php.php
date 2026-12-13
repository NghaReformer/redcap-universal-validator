<?php
/**
 * CollectionIndex against the member-by-member loop it replaces (wargame P3).
 * TemporalLogic::compare() answers "any" and "all" from the index when a set
 * carries one; the same set given as plain values takes the loop. On random
 * collections, values, operators, sides, case modes, blank polarities and
 * skipped members, both must give the same answer.
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../php/TemporalLogic.php';
use INSPIRE\UniversalValidator\CollectionIndex;
use INSPIRE\UniversalValidator\Logic;
use INSPIRE\UniversalValidator\TemporalLogic;

$n = 0;
function check($cond, $label) {
    global $n; $n++;
    if (!$cond) throw new RuntimeException('FAIL: ' . $label);
}

// The work does not grow with the square of the members.
$big = [];
for ($i = 0; $i < 20000; $i++) $big[] = (string)($i % 997);
$index = new CollectionIndex($big);
$t = microtime(true);
for ($i = 0; $i < 20000; $i++) TemporalLogic::compare('<=', (string)($i % 997), ['set'=>'all', 'index'=>$index, 'skip'=>$i], true, false);
check(microtime(true) - $t < 5.0, '20,000 questions against 20,000 members take seconds, not minutes');

$seed = 20261023;
function rnd($max) { global $seed; $seed = ($seed * 1103515245 + 12345) & 0x7fffffff; return $seed % $max; }

$pool = ['', ' ', "\t", '0', '-0', '0.0', '5', '05', '5.0', ' 5 ', '+5', '-3', '-3.50', '.5', '0.5', '7.50', '12',
    '1000000000000000000000', '999999999999999999999', 'abc', 'ABC', 'Abc', 'abd', 'b', 'B', 'a b', '1e1', '1.2.3',
    '10', '9', 'x', 'X', '-', '+', '.', 'z9', '9z', "a\r\nb", "a\nb", "a\rb", "a\n\nb", "5\r\n",
    // dates and times of every form, which meet at the part both hold
    '14:21', ' 14:21 ', '14:21:00', '14:21:30', '14:20:59', '2026-12-09 14:21', '2026-12-09 14:21:00',
    '2026-12-09 14:21:59', '2026-12-09 14:22', '2026-12-09', '2026-12-09 14:21:', '9:30', '2026-12-08', '2026-12-10 00:00',
    '2026-11-30 23:59:59', '2025-12-09', '2026', '2026-12', '15:00', '14'];
$units = [null, null, null, 'year', 'month', 'day', 'hour', 'minute', 'second'];
$ops = CollectionIndex::OPS;
$modes = [false, true, Logic::EXACT];
$cases = 0;
for ($round = 0; $round < 1600; $round++) {
    $size = 1 + rnd(9);
    $values = [];
    for ($i = 0; $i < $size; $i++) $values[] = $pool[rnd(count($pool))];
    $index = new CollectionIndex($values);
    $x = $pool[rnd(count($pool))];
    $skip = rnd(3) === 0 ? rnd($size) : null;
    $unit = $units[rnd(count($units))];
    $plain = $values;
    if ($skip !== null) array_splice($plain, $skip, 1);
    // $mixed: what a number against a text yields in an ordered comparison,
    // false at the top of a condition and true under one "not" (AST-7).
    foreach (['any', 'all'] as $q) foreach ($ops as $op) foreach ($modes as $case) foreach ([true, false] as $blank) foreach ([true, false] as $left) foreach ([false, true] as $mixed) {
        $indexed = ['set'=>$q, 'index'=>$index, 'skip'=>$skip];
        $listed = ['set'=>$q, 'values'=>$plain];
        $a = $left ? TemporalLogic::compare($op, $indexed, $x, $blank, $case, null, $mixed, $unit) : TemporalLogic::compare($op, $x, $indexed, $blank, $case, null, $mixed, $unit);
        $b = $left ? TemporalLogic::compare($op, $listed, $x, $blank, $case, null, $mixed, $unit) : TemporalLogic::compare($op, $x, $listed, $blank, $case, null, $mixed, $unit);
        $cases++;
        if ($a !== $b) check(false, json_encode(compact('values', 'skip', 'x', 'q', 'op', 'case', 'blank', 'left', 'mixed', 'unit', 'a', 'b')));
    }
}
check($cases === 1600 * 288, "the index and the loop agree on $cases comparisons");
// AST-5: a member saved with CR LF is the member typed with LF, from the index as from the loop.
$index = new CollectionIndex(["line 1\r\nline 2", 'x']);
check(TemporalLogic::compare('=', ['set'=>'any', 'index'=>$index, 'skip'=>null], "line 1\nline 2", true, Logic::EXACT) === true, 'CR LF member equals the LF value (exact)');
check(TemporalLogic::compare('=', ['set'=>'any', 'index'=>$index, 'skip'=>null], "line 1\nline 2", true, false) === true, 'CR LF member equals the LF value');
// A time to the minute meets one to the second at the minute, from the index as from the loop.
$index = new CollectionIndex(['2026-12-09 14:21:00', '2026-12-09 14:21:30', '2026-12-09 14:22']);
$asked = ['set'=>'any', 'index'=>$index, 'skip'=>null];
check(TemporalLogic::compare('=', $asked, '2026-12-09 14:21', true, false) === true, 'a member to the second equals its minute');
check(TemporalLogic::compare('=', $asked, '2026-12-09 14:21', true, Logic::EXACT) === true, 'the same under "exact"');
check(TemporalLogic::compare('<=', ['set'=>'all', 'index'=>$index, 'skip'=>null], '2026-12-09 14:21', true, false) === false,
    'not every member is at or before 14:21: one is at 14:22');
check($index->count('=', '2026-12-09 14:21', true, false) === 2 && $index->count('>', '2026-12-09 14:21', true, false) === 1
    && $index->count('=', '2026-12-09 14:22:40', true, Logic::EXACT) === 1 && $index->count('<>', '2026-12-09 14:21:30', true, false) === 2,
    'the members in 14:21, after it, in the minute of 14:22:40, and other than 14:21:30');
check(TemporalLogic::compare('>=', ['set'=>'all', 'index'=>$index, 'skip'=>null], '2026-12-09 14:21', true, false) === true,
    'every member is at or after 14:21');
check(TemporalLogic::compare('<', ['set'=>'any', 'index'=>new CollectionIndex(['14:21']), 'skip'=>null], '14:21:01', true, false) === false
    && TemporalLogic::compare('<', ['set'=>'any', 'index'=>new CollectionIndex(['14:21']), 'skip'=>null], '14:22:00', true, false) === true,
    'a member at 14:21 is not before 14:21:01 and is before 14:22:00');
// A date and a datetime meet at the day, and a unit the comparison names counts by that unit.
$index = new CollectionIndex(['2026-12-09', '2026-12-09 14:21', '2026-12-09 23:59:59', '2026-12-10', 'x', '5']);
check($index->count('=', '2026-12-09', true, false) === 3 && $index->count('=', '2026-12-09', true, Logic::EXACT) === 3
    && $index->count('<>', '2026-12-09', true, Logic::EXACT) === 3 && $index->count('=', '2026-12-09 08:00', true, false) === 1,
    'three members are on the day, and only the date alone equals another time of it');
check($index->count('=', '2026-12-09 08:00', true, false, false, 'day') === 3 && $index->count('=', '2026-12-31', true, false, false, 'month') === 4
    && $index->count('>', '2026-12-09 08:00', true, false, false, 'day') === 2, 'by day, by month, and after the day (the text x sorts after a date)');
// AST-7: text against a number has no order, and a "not" around it does not turn that into a pass.
check(TemporalLogic::evaluate(['not', ['cmp', '>', ['lit', '12O'], ['lit', '120']]], function () { return ''; }) === false, 'not("12O" > 120) is false, as "12O" <= 120 is');
check(TemporalLogic::evaluate(['cmp', '<=', ['lit', '12O'], ['lit', '120']], function () { return ''; }) === false, '"12O" <= 120 is false');
$index = new CollectionIndex(['5', '12O']);
check(TemporalLogic::evaluate(['not', ['cmp', '>', ['set', 'any', [['lit', '5'], ['lit', '12O']]], ['lit', '120']]], function () { return ''; }) === false,
    'not(any member > 120) with a text member is false');

// A value the index does not cover (an average) is compared member by member.
$index = new CollectionIndex(['1', '2', '3']);
$avg = ['numerator'=>'5', 'denominator'=>'2'];
check(TemporalLogic::compare('<', ['set'=>'any', 'index'=>$index, 'skip'=>null], $avg, true, false) === true, 'any member below an average of 2.5');
check(TemporalLogic::compare('<', ['set'=>'all', 'index'=>$index, 'skip'=>null], $avg, true, false) === false, 'not every member is below it');
check(TemporalLogic::compare('<', ['set'=>'all', 'index'=>$index, 'skip'=>2], $avg, true, false) === true, 'every member but the skipped 3 is below it');
// Skipping the only member leaves nothing to judge.
check(TemporalLogic::compare('=', ['set'=>'any', 'index'=>new CollectionIndex(['4']), 'skip'=>0], '4', true, false) === null, 'an empty collection is unknown');

echo "collection_index_php: $n checks, 0 failures\n";
