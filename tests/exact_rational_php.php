<?php
/**
 * exact_rational_php.php — the exact rationals behind arithmetic in a
 * condition (php/ExactDecimal.php: rational, arith, arithCost, ratCompare,
 * ratCompareCost, compare).
 *
 * The same table as tests/exact_decimal_js.cjs, which holds the JS twins to
 * BigInt fractions, so both runtimes give the same canonical strings. Here
 * random chains of operations are checked against an independent
 * digit-at-a-time reference over integer fractions.
 *
 * Run:  php tests/exact_rational_php.php
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../php/ExactDecimal.php';

use INSPIRE\UniversalValidator\ExactDecimal;

$n = 0;
$fail = 0;
function check($label, $cond)
{
    global $n, $fail;
    $n++;
    if (!$cond) { $fail++; fwrite(STDERR, "FAIL: $label\n"); }
}

// ---- an independent reference: digit-at-a-time integers, fractions of them ----
function ref_mul($a, $b)
{
    $neg = ($a[0] === '-') !== ($b[0] === '-'); $a = ltrim($a, '-'); $b = ltrim($b, '-');
    $out = array_fill(0, strlen($a) + strlen($b), 0);
    for ($i = strlen($a) - 1; $i >= 0; $i--) for ($j = strlen($b) - 1; $j >= 0; $j--) {
        $v = $out[$i + $j + 1] + (int) $a[$i] * (int) $b[$j]; $out[$i + $j + 1] = $v % 10; $out[$i + $j] += intdiv($v, 10);
    }
    $r = ltrim(implode('', $out), '0'); if ($r === '') return '0';
    return ($neg ? '-' : '') . $r;
}
function ref_abs_add($a, $b)
{
    $out = ''; $c = 0; $i = strlen($a) - 1; $j = strlen($b) - 1;
    while ($i >= 0 || $j >= 0 || $c) { $v = ($i >= 0 ? (int) $a[$i--] : 0) + ($j >= 0 ? (int) $b[$j--] : 0) + $c; $out .= $v % 10; $c = intdiv($v, 10); }
    $r = ltrim(strrev($out), '0'); return $r === '' ? '0' : $r;
}
function ref_abs_sub($a, $b)   // |a| >= |b|
{
    $out = ''; $c = 0; $i = strlen($a) - 1; $j = strlen($b) - 1;
    while ($i >= 0) { $v = (int) $a[$i--] - ($j >= 0 ? (int) $b[$j--] : 0) - $c; $c = $v < 0 ? 1 : 0; if ($v < 0) $v += 10; $out .= $v; }
    $r = ltrim(strrev($out), '0'); return $r === '' ? '0' : $r;
}
function ref_cmp_abs($a, $b) { return strlen($a) === strlen($b) ? strcmp($a, $b) <=> 0 : (strlen($a) < strlen($b) ? -1 : 1); }
function ref_add($a, $b)
{
    $sa = $a[0] === '-'; $sb = $b[0] === '-'; $a = ltrim($a, '-'); $b = ltrim($b, '-');
    if ($sa === $sb) { $r = ref_abs_add($a, $b); return ($sa && $r !== '0' ? '-' : '') . $r; }
    $c = ref_cmp_abs($a, $b);
    if ($c === 0) return '0';
    if ($c > 0) { $r = ref_abs_sub($a, $b); return ($sa ? '-' : '') . $r; }
    $r = ref_abs_sub($b, $a); return ($sb ? '-' : '') . $r;
}
function ref_neg($a) { return $a === '0' ? '0' : ($a[0] === '-' ? substr($a, 1) : '-' . $a); }
function ref_sign($a) { return $a === '0' ? 0 : ($a[0] === '-' ? -1 : 1); }
/** A decimal as an integer fraction [n, d], d a power of ten. */
function ref_frac($v)
{
    $v = trim($v); $neg = $v[0] === '-'; $v = ltrim($v, '+-'); $p = explode('.', $v, 2); $f = $p[1] ?? '';
    $digits = ltrim($p[0] . $f, '0'); if ($digits === '') $digits = '0';
    return [$neg && $digits !== '0' ? '-' . $digits : $digits, '1' . str_repeat('0', strlen($f))];
}
function ref_arith($op, array $x, ?array $y)
{
    list($a, $b) = $x;
    if ($op === 'neg') return [ref_neg($a), $b];
    if ($op === 'abs') return [ltrim($a, '-'), $b];
    list($c, $d) = $y;
    if ($op === '+') return [ref_add(ref_mul($a, $d), ref_mul($c, $b)), ref_mul($b, $d)];
    if ($op === '-') return [ref_add(ref_mul($a, $d), ref_neg(ref_mul($c, $b))), ref_mul($b, $d)];
    if ($op === '*') return [ref_mul($a, $c), ref_mul($b, $d)];
    if ($c === '0') return null;
    return ref_sign($c) < 0 ? [ref_neg(ref_mul($a, $d)), ref_mul($b, ref_neg($c))] : [ref_mul($a, $d), ref_mul($b, $c)];
}
/** The integer fraction of a rational ExactDecimal returned. */
function ref_of(array $r)
{
    $nn = ref_frac($r['numerator']); $dd = ref_frac($r['denominator']);
    return [ref_mul($nn[0], $dd[1]), ref_mul($nn[1], $dd[0])];
}
function ref_same(array $x, array $y) { return ref_mul($x[0], $y[1]) === ref_mul($y[0], $x[1]); }
function canonical($v) { $s = ExactDecimal::sum([$v]); return is_string($v) && $s['state'] === 'ok' && $s['value'] === $v; }

$R = function ($v) { return ExactDecimal::rational($v); };

check('rational: a decimal is itself over 1, canonical', $R(' +007.50 ') === ['state' => 'ok', 'numerator' => '7.5', 'denominator' => '1']);
// A short decimal already written canonically is taken as it is; every other form is written out.
foreach (['0.5' => '0.5', '-0.5' => '-0.5', '123.4' => '123.4', '0.50' => '0.5', '00.5' => '0.5', '-00.5' => '-0.5', '.5' => '0.5',
    '5.' => '5', '-0.0' => '0', '+1.5' => '1.5', '10.10' => '10.1', '99999999999999999.9' => '99999999999999999.9',
    '0099999999999999999.9' => '99999999999999999.9', '1.' . str_repeat('0', 19) . '1' => '1.' . str_repeat('0', 19) . '1'] as $in => $want) {
    $got = $R($in);
    check("rational: $in is written $want (got " . json_encode($got) . ')', $got === ['state' => 'ok', 'numerator' => $want, 'denominator' => '1']);
}
check('rational: a canonical decimal past 4,096 characters is the limit', $R('0.' . str_repeat('1', 4095))['state'] === 'limit');
check('rational: text is invalid, past 4,096 characters is the limit',
    $R('1e3')['state'] === 'invalid' && $R('x')['state'] === 'invalid' && $R(str_repeat('1', 4097))['state'] === 'limit');

// The table of tests/exact_decimal_js.cjs: the same canonical strings in both runtimes.
$T = function ($op, $a, $b = null) use ($R) {
    $r = ExactDecimal::arith($op, $R($a), $b === null ? null : $R($b));
    return $r['state'] === 'ok' ? $r['numerator'] . '/' . $r['denominator'] : $r['state'];
};
foreach ([
    ['+', '0.1', '0.2', '0.3/1'], ['-', '5', '7.25', '-2.25/1'], ['*', '-0.25', '0.4', '-0.1/1'], ['/', '1', '3', '1/3'],
    ['/', '-1', '-2', '1/2'], ['/', '1', '-4', '-1/4'], ['/', '2.5', '0.5', '2.5/0.5'], ['/', '0', '-3', '0/3'], ['/', '7', '0', 'none'], ['/', '7', '-0.000', 'none'],
    ['neg', '0', null, '0/1'], ['neg', '-3.5', null, '3.5/1'], ['abs', '-3.5', null, '3.5/1'], ['abs', '4', null, '4/1'],
] as $row) {
    list($op, $a, $b, $want) = $row;
    $got = $T($op, $a, $b);
    check("rational table: $a $op $b = $want (got $got)", $got === $want);
}
$third = ExactDecimal::arith('/', $R('1'), $R('3'));
check('rational: 1/3 * 3 is exactly 1', ExactDecimal::ratCompare(ExactDecimal::arith('*', $third, $R('3')), $R('1')) === 0);
check('rational: 1/3 + 1/3 + 1/3 is exactly 1',
    ExactDecimal::ratCompare(ExactDecimal::arith('+', ExactDecimal::arith('+', $third, $third), $third), $R('1')) === 0);
check('rational: 0.1 + 0.2 is 0.3', ExactDecimal::ratCompare(ExactDecimal::arith('+', $R('0.1'), $R('0.2')), $R('0.3')) === 0);
check('rational: 2/3 is above 0.6666666666666666', ExactDecimal::ratCompare(ExactDecimal::arith('/', $R('2'), $R('3')), $R('0.6666666666666666')) === 1);
check('rational: -1/2 is below -1/3 (the denominator sign is kept positive)',
    ExactDecimal::ratCompare(ExactDecimal::arith('/', $R('1'), $R('-2')), ExactDecimal::arith('/', $R('-1'), $R('3'))) === -1);
check('decimal compare: -0 and 0.00 are equal, 10 is above 9.99, -10 below -9.99',
    ExactDecimal::compare('-0', '0.00') === 0 && ExactDecimal::compare('10', '9.99') === 1 && ExactDecimal::compare('-10', '-9.99') === -1
    && ExactDecimal::compare('0.5', '.5') === 0 && ExactDecimal::compare('1.10', '1.1') === 0);
$L = str_repeat('9', 2048);
check('rational: a product past 4,096 digits is the limit, not a wrong answer', ExactDecimal::arith('*', $R($L), $R($L . '9'))['state'] === 'limit');
check('rational: a sum past 4,096 digits is the limit', ExactDecimal::arith('+', $R(str_repeat('9', 4096)), $R('1'))['state'] === 'limit');
check('rational: a comparison whose cross product passes 4,096 digits has no answer',
    ExactDecimal::ratCompare(ExactDecimal::arith('/', $R($L), $R('3')), ExactDecimal::arith('/', $R('1'), $R($L . '7'))) === null);
check('rational: an unknown operation, or a binary one without its second operand, is invalid',
    ExactDecimal::arith('%', $R('1'), $R('2'))['state'] === 'invalid' && ExactDecimal::arith('+', $R('1'))['state'] === 'invalid');

// ---- the budget: short digits are free, long ones pay before any work ----
check('cost: short operands cost nothing', ExactDecimal::arithCost('+', $R('123.5'), $R('7')) === 0
    && ExactDecimal::arithCost('/', $R('123.5'), $R('7')) === 0 && ExactDecimal::ratCompareCost($third, $R('2')) === 0);
check('cost: neg and abs cost nothing', ExactDecimal::arithCost('neg', $R(str_repeat('9', 4000))) === 0);
$big = $R(str_repeat('7', 4000));
check('cost: a long sum pays one unit per 64 bytes', ExactDecimal::arithCost('+', $big, $R('1')) === 62);
check('cost: a long product pays as multiplyCost', ExactDecimal::arithCost('*', $big, $R(str_repeat('3', 40))) === ExactDecimal::multiplyCost(str_repeat('7', 4000), str_repeat('3', 40)));
check('cost: dividing a long number by 3 only sets its denominator, so it is free', ExactDecimal::arithCost('/', $big, $R('3')) === 0);
check('cost: dividing by a long number and comparing a long number with a fraction pay', ExactDecimal::arithCost('/', $R('3'), $big) === 62
    && ExactDecimal::ratCompareCost($big, $third) > 0 && ExactDecimal::arithCost('-', $big, $third) > 0);

// ---- random chains against the reference ----
$xs = 20261125;
$rr = function ($max) use (&$xs) {
    $xs ^= ($xs << 13) & 0xffffffff; $xs ^= $xs >> 17; $xs ^= ($xs << 5) & 0xffffffff; $xs &= 0xffffffff;
    return $xs % $max;
};
$num = function ($maxLen) use ($rr) {
    $v = ''; $len = 1 + $rr($maxLen); for ($k = 0; $k < $len; $k++) $v .= (string) $rr(10);
    if ($rr(2)) { $v .= '.'; for ($k = $rr(12); $k >= 0; $k--) $v .= (string) $rr(10); }
    if ($rr(3) === 0) $v = ($rr(3) ? '-' : '+') . $v;
    return $v;
};
$ops = ['+', '-', '*', '/', 'neg', 'abs'];
$bad = 0; $count = 0; $nones = 0; $limits = 0;
for ($i = 0; $i < 2000; $i++) {
    $x = $R($num($rr(4) ? 12 : 60)); $fx = ref_frac($x['numerator']);
    for ($k = 1 + $rr(8); $k > 0; $k--) {
        $op = $ops[$rr(6)]; $unary = $op === 'neg' || $op === 'abs';
        $yv = $rr(7) === 0 ? ($rr(2) ? '0' : '-0.00') : $num($rr(4) ? 10 : 40); $y = $R($yv);
        $got = ExactDecimal::arith($op, $x, $unary ? null : $y); $want = ref_arith($op, $fx, $unary ? null : ref_frac($y['numerator']));
        $count++;
        if ($want === null) { $nones++; if ($got['state'] !== 'none' && $bad++ < 3) fwrite(STDERR, "none $op $yv\n"); break; }
        if ($got['state'] === 'limit') { $limits++; break; }
        if ($got['state'] !== 'ok' || !ref_same(ref_of($got), $want) || !canonical($got['numerator']) || !canonical($got['denominator'])
            || ref_sign(ref_frac($got['denominator'])[0]) <= 0) {
            if ($bad++ < 3) fwrite(STDERR, "rational $op " . json_encode($x) . " $yv " . json_encode($got) . "\n");
            break;
        }
        $z = $R($num(12)); $fz = ref_frac($z['numerator']);
        $c = ExactDecimal::ratCompare($got, $z);
        $w = ref_sign(ref_add(ref_mul($want[0], $fz[1]), ref_neg(ref_mul($fz[0], $want[1]))));
        if ($c !== null && $c !== $w && $bad++ < 3) fwrite(STDERR, 'ratCompare ' . json_encode($got) . " {$z['numerator']} $c $w\n");
        $x = $got; $fx = $want;
    }
}
check("rational chains equal the digit reference on $count operations ($nones divisions by zero, $limits limits)", $bad === 0 && $count > 8000 && $nones > 100);
$bad = 0;
for ($i = 0; $i < 4000; $i++) {
    $a = ExactDecimal::sum([$num($rr(3) ? 20 : 90)])['value']; $b = $rr(5) === 0 ? $a : ExactDecimal::sum([$num($rr(3) ? 20 : 90)])['value'];
    $fa = ref_frac($a); $fb = ref_frac($b);
    if (ExactDecimal::compare($a, $b) !== ref_sign(ref_add(ref_mul($fa[0], $fb[1]), ref_neg(ref_mul($fb[0], $fa[1]))))) { if ($bad++ < 3) fwrite(STDERR, "compare $a $b\n"); }
}
check('decimal compare equals the reference order on 4,000 pairs', $bad === 0);

// ---- the machine-integer paths (red team 2026-11-25, finding 3): the same text as the digit paths ----
check('machine integers: a product of exactly -2^63 is written in digits, not as a float',
    ExactDecimal::multiply('-2147483648', '4294967296') === '-9223372036854775808'
    && ExactDecimal::multiply('2147483648', '-4294967296') === '-9223372036854775808');
check('machine integers: a product past the integer range falls back to the digits',
    ExactDecimal::multiply('3037000500', '3037000500') === '9223372037000250000'
    && ExactDecimal::multiply('999999999999999999', '999999999999999999') === '999999999999999998000000000000000001');
check('machine integers: a sum past 18 nines falls back to the digits',
    ExactDecimal::sum(['999999999999999999', '1'])['value'] === '1000000000000000000'
    && ExactDecimal::sum(['-999999999999999999', '-0.5'])['value'] === '-999999999999999999.5'
    && ExactDecimal::sum(['0.000000000000000001', '999999999999999999'])['value'] === '999999999999999999.000000000000000001');
check('machine integers: a comparison whose scales do not fit falls back to the digits',
    ExactDecimal::compare('999999999999999999', '0.000000000000000001') === 1
    && ExactDecimal::compare('-0.000000000000000001', '-999999999999999999') === 1
    && ExactDecimal::compare('123456789012345678', '123456789012345678.0') === 0);
check('machine integers: the shapes the digit paths accept, canonical out',
    ExactDecimal::sum(['+.5', '5.', '-007'])['value'] === '-1.5' && ExactDecimal::multiply('-.5', '-4.') === '2'
    && ExactDecimal::multiply('-0.0', '5') === '0' && ExactDecimal::sum(['-0.25', '0.25'])['value'] === '0'
    && ExactDecimal::multiply('0.001', '0.001') === '0.000001' && ExactDecimal::sum(['1.50', '2.50'])['value'] === '4');
check('machine integers: a sum of exactly -2^63 is written in digits, not as a float',
    ExactDecimal::sum(['-922337203685477580', '-0.8'])['value'] === '-922337203685477580.8');
check('machine integers: 19 and 20 digits are read as digits, never as a saturated integer',
    ExactDecimal::compare('99999999999999999999', '99999999999999999998') === 1
    && ExactDecimal::compare('-99999999999999999998', '-99999999999999999999') === 1
    && ExactDecimal::compare('9999999999999999999.9', '9999999999999999999.8') === 1);
check('machine integers: text after the decimals is not a number', ExactDecimal::multiply('1.5e3', '2') === null
    && ExactDecimal::multiply('2', '1.5.5') === null && ExactDecimal::sum(['1.5-'])['state'] === 'invalid');
// the four parts of a "+" over other denominators, 16 characters each: 64 bytes pay one unit
$p16 = ['state' => 'ok', 'numerator' => '1234567890123456', 'denominator' => '1234567890123457'];
$q16 = ['state' => 'ok', 'numerator' => '6543210987654321', 'denominator' => '7654321098765432'];
check('cost: four 16-character parts of a "+" over other denominators pay one unit', ExactDecimal::arithCost('+', $p16, $q16) === 1);
// a zero cross product scaled by 10 ** 19 is the float 0.0: the sum must not become a float
$z = ['state' => 'ok', 'numerator' => '0', 'denominator' => '0.01'];
$w = ['state' => 'ok', 'numerator' => '0.12345678901234567', 'denominator' => '1'];
check('machine integers: a zero scaled past 10^18 leaves the sum exact',
    ExactDecimal::arith('+', $z, $w) === ['state' => 'ok', 'numerator' => '0.0012345678901234567', 'denominator' => '0.01']
    && ExactDecimal::arith('-', $z, $w)['numerator'] === '-0.0012345678901234567');
check('machine integers: what is not a number is still refused', ExactDecimal::multiply('1e5', '2') === null
    && ExactDecimal::multiply('.', '2') === null && ExactDecimal::sum(['-'])['state'] === 'invalid' && ExactDecimal::sum([' 5'])['value'] === '5');
$bad = 0;
for ($i = 0; $i < 6000; $i++) {
    $a = $num(9); $b = $num(9);
    $ca = ExactDecimal::sum([$a])['value'];
    $fa = ref_frac($a); $fb = ref_frac($b);
    $p = ExactDecimal::multiply($a, $b); $fp = ref_frac($p);
    $s = ExactDecimal::sum([$a, $b])['value']; $fs = ref_frac($s);
    $ok = canonical($p) && canonical($s) && canonical($ca)
        && ref_same($fp, [ref_mul($fa[0], $fb[0]), ref_mul($fa[1], $fb[1])])
        && ref_same($fs, [ref_add(ref_mul($fa[0], $fb[1]), ref_mul($fb[0], $fa[1])), ref_mul($fa[1], $fb[1])])
        && ExactDecimal::compare($a, $b) === ref_sign(ref_add(ref_mul($fa[0], $fb[1]), ref_neg(ref_mul($fb[0], $fa[1]))));
    if (!$ok && $bad++ < 3) fwrite(STDERR, "machine integers: $a $b gave $p $s\n");
}
check('machine integers: short products, sums and comparisons equal the reference on 6,000 pairs', $bad === 0);

echo "exact_rational_php: $n checks, $fail failure(s)\n";
exit($fail === 0 ? 0 : 1);
