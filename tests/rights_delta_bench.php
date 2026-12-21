<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/** rights_delta_bench.php [csv]: server time of @UVDELTA. Columns: what,size,ms_median,ms_p95,queries,bytes. */
require __DIR__ . '/rights_delta_base.php';
person('clerk', false, false, ['forms' => ['en' => '130', 'vf' => '130'], 'group_id' => null]);
$out = [];
/** UV_CPU=1: processor time of this process, which other work on the computer does not change. */
function clockMs() { if (!getenv("UV_CPU")) return hrtime(true) / 1e6; $r = getrusage(); return ($r["ru_utime.tv_sec"] + $r["ru_stime.tv_sec"]) * 1000 + ($r["ru_utime.tv_usec"] + $r["ru_stime.tv_usec"]) / 1000; }
function timed($what, $size, $n, $work) {
    global $out; $t = []; $q = 0; $b = 0;
    for ($i = 0; $i < $n; $i++) { $s = clockMs(); list($q, $b) = $work(); $t[] = clockMs() - $s; }
    sort($t); $row = [$what, $size, round($t[intdiv($n, 2)], 1), round($t[min($n - 1, (int) ceil($n * .95) - 1)], 1), $q, $b];
    $out[] = $row; echo implode(',', $row), "\n";
}
function project($N, $M, $fill, $vs) {
    shape([3 => ['event_1_arm_1', 1, ['en', 'vf'], ['vf']]]);
    $d = ['record_id' => fld('en'), 'e0' => fld('en', '', 'number')];
    for ($i = 1; $i <= $N; $i++) $d["w$i"] = fld('vf', '@UVDELTA={"vs":"' . $vs . '","max":' . (5 + $i / 1000) . '}', 'number');
    $node = [3 => ['record_id' => '9', 'e0' => '50']];
    for ($k = 1; $k <= $M; $k++) { $r = ['vf_complete' => '2']; for ($i = 1; $i <= $N; $i++) $r["w$i"] = ($fill === 'sparse' && $k > 1 && $k < $M) ? '' : (string) (50 + $k % 3); $node['repeat_instances'][3]['vf'][$k] = $r; }
    return [$d, ['9' => $node]];
}
$page = function ($d, $x, $M) { return function () use ($d, $x, $M) { $p = pageOf(module($d, $x), 'form', '9', 'vf', 3, $M + 1); return [\REDCap::$reads, strlen($p['html'])]; }; };
$save = function ($d, $x, $k) { return function () use ($d, $x, $k) { $m = module($d, $x); $m->redcap_save_record(PID, '9', 'vf', 3, null, null, null, $k); return [\REDCap::$reads, count($m->logCalls)]; }; };
foreach ([1, 10, 50, 200, 500, 2000] as $N) { list($d, $x) = project($N, 1, 'full', '[e0]'); timed('page: rules on one form, vs on another form', "$N rules", $N > 500 ? 3 : 7, $page($d, $x, 1)); }
foreach ([10, 50, 200, 500] as $N) { list($d, $x) = project($N, 10, 'full', 'previous-instance'); timed('page: rules on one form, previous-instance, 10 earlier instances', "$N rules", 7, $page($d, $x, 10)); }
foreach ([1, 10, 100, 1000] as $M) { list($d, $x) = project(20, $M, 'full', 'previous-instance'); timed('page: 20 rules, earlier instances all filled', "$M instances", 7, $page($d, $x, $M)); }
foreach ([10, 100, 1000] as $M) { list($d, $x) = project(20, $M, 'sparse', 'previous-instance'); timed('page: 20 rules, earlier instances blank but the first', "$M instances", 7, $page($d, $x, $M)); }
list($d, $x) = project(200, 100, 'full', 'previous-instance'); timed('page: 200 rules, 100 earlier instances (the brief)', '200 x 100', 7, $page($d, $x, 100));
foreach ([10, 100, 300, 1000] as $M) { list($d, $x) = project(20, $M, 'full', 'previous-instance'); timed('save of the last instance: 20 rules, all filled', "$M instances", 5, $save($d, $x, $M)); }
foreach ([10, 100, 300, 1000] as $M) { list($d, $x) = project(20, $M, 'sparse', 'previous-instance'); timed('save of the last instance: 20 rules, blank but the first and last', "$M instances", $M > 300 ? 3 : 5, $save($d, $x, $M)); }
foreach ([10, 100, 300, 1000] as $M) { list($d, $x) = project(20, $M, 'sparse', 'previous-instance'); timed('save of the first instance: 20 rules, blank but the first and last', "$M instances", $M > 300 ? 3 : 5, $save($d, $x, 1)); }
foreach ([50, 200] as $N) { list($d, $x) = project($N, 100, 'full', 'previous-instance'); timed('save of the last of 100 instances, all filled', "$N rules", 5, $save($d, $x, 100)); }
foreach ([10, 100, 300] as $M) { list($d, $x) = project(20, $M, 'full', 'previous-instance'); timed('scan of one record: 20 rules, all filled', "$M instances", 3, function () use ($d, $x) { $m = module($d, $x); $s = $m->scanProject(PID); return [\REDCap::$reads, count($s['violations'])]; }); }
// other records of the project are never read for a page or a save
foreach ([1000, 10000] as $R) { list($d, $x) = project(20, 5, 'full', 'previous-instance'); for ($i = 100; $i < 100 + $R; $i++) $x[(string) $i] = [3 => ['record_id' => (string) $i]];
    timed('page: 20 rules, other records in the project', "$R records", 5, $page($d, $x, 5));
    $other = array_filter(\REDCap::$calls, function ($c) { return empty($c['records']); }); echo '  reads without a record list: ', count($other), "\n"; }
if (isset($argv[1])) { $h = fopen($argv[1], 'w'); foreach ($out as $r) fputcsv($h, $r, ',', '"', ''); fclose($h); }
