<?php
/**
 * rights_assert_fuzz_php.php - php/Logic.php against the browser engine and the
 * oracle of tests/rights_assert_fuzz_js.cjs, on the cases that file wrote.
 *
 *   php tests/rights_assert_fuzz_php.php [OUT.json]     without a file it writes its own cases first
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (empty($argv[1])) {
    $argv[1] = tempnam(sys_get_temp_dir(), 'ra_fuzz'); register_shutdown_function('unlink', $argv[1]);
    exec(escapeshellarg(getenv('NODE_BIN') ?: 'node') . ' ' . escapeshellarg(__DIR__ . '/rights_assert_fuzz_js.cjs') . ' ' . escapeshellarg($argv[1]) . ' 3000 7', $lines, $rc);
    if ($rc !== 0) { echo implode("\n", array_slice($lines, 0, 8)), "\n"; exit(1); }
}
ini_set('memory_limit', '2G');
require_once __DIR__ . '/../php/Logic.php';
require_once __DIR__ . '/../php/ExactDecimal.php';
use INSPIRE\UniversalValidator\Logic;

$d = json_decode(file_get_contents($argv[1]), true);
if (!is_array($d)) { fwrite(STDERR, "cannot read the cases\n"); exit(2); }
$n = 0; $parse = 0; $vsJs = 0; $vsWant = 0; $verdicts = 0; $shown = 0; $pre = 0;
$show = function ($what, array $x) use (&$shown) { if ($shown++ < 25) echo $what . ' ' . json_encode($x, JSON_UNESCAPED_UNICODE) . "\n"; };
foreach ($d['cases'] as $c) {
    $n++;
    $p = Logic::parse($c['e'], $d['arith'] ? ['arith' => true] : []);
    $same = $p['ok'] === $c['ok'] && ($p['ok'] ? json_encode($p['ast']) === json_encode($c['ast']) : $p['error'] === $c['error']);
    if (!$same) { $parse++; $show('PARSE', ['e' => $c['e'], 'php' => $p, 'js' => $c['ok'] ? $c['ast'] : $c['error']]); continue; }
    // The unquoted form must read the same condition whole.
    if ($p['ok']) {
        $x = Logic::parsePrefix($c['e'], $d['arith'] ? ['arith' => true] : []);
        if ($x['length'] !== strlen($c['e']) || $x['continues'] || $x['extra'] !== null) { $pre++; $show('PREFIX', ['e' => $c['e'], 'got' => $x]); }
    }
    if (!$p['ok']) continue;
    $codes = array_fill_keys($c['codes'], true);
    $i = 0;
    foreach ([true, false] as $blank) foreach ([false, true, 'exact'] as $mode) {
        $lim = false;
        try { $v = Logic::evaluate($p['ast'], $c['values'], $blank, $mode, $c['numbers'], $codes, false, null, $lim); }
        catch (\Throwable $e) { $v = 'THROW ' . $e->getMessage(); }
        $verdicts++;
        if ($v !== $c['js'][$i]) { $vsJs++; $show('PHP<>JS', ['e' => $c['e'], 'values' => $c['values'], 'numbers' => $c['numbers'], 'codes' => $c['codes'], 'blank' => $blank, 'mode' => $mode, 'php' => $v, 'js' => $c['js'][$i]]); }
        if ($c['want'][$i] !== 'skip' && $v !== $c['want'][$i]) { $vsWant++; $show('PHP<>ORACLE', ['e' => $c['e'], 'values' => $c['values'], 'blank' => $blank, 'mode' => $mode, 'php' => $v, 'want' => $c['want'][$i]]); }
        $i++;
    }
}
echo "rights_assert_fuzz_php: $n conditions, $verdicts verdicts; parse differs $parse, unquoted form differs $pre, PHP<>JS $vsJs, PHP<>oracle $vsWant\n";
exit($parse + $pre + $vsJs + $vsWant ? 1 : 0);
