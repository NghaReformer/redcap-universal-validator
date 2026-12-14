<?php
/**
 * perf_server.php - what @UVASSERT costs on the server as the form and
 * the project grow: the page build, the audit after a save, the scan. Writes the
 * page configurations for perf_browser.py, which measures the browser.
 *
 *   php perf_server.php OUT_DIR [rounds] [scan sizes, comma separated]
 *
 * "queries" is the number of REDCap::getData calls. Run it alone: timings under
 * load are noise. The stub REDCap keeps its data in memory, so a time is the
 * module's own and leaves the database out.
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require dirname(__DIR__, 4) . '/tests/rights_assert_support.php';
$dir = $argv[1]; $rounds = (int) ($argv[2] ?? 7); $scans = array_filter(explode(',', $argv[3] ?? '1000,10000'));
@mkdir($dir, 0777, true);
REDCap::$admins = ['admin']; REDCap::$designers = ['designer'];
$csv = fopen("$dir/perf_php.csv", 'w');
$J = function ($assert, array $more = []) { return '@UVASSERT=' . json_encode(['assert' => $assert, 'message' => 'Check this value against the other one.'] + $more); };
$row = function ($what, $size, array $ms, $q = '', $bytes = '') use ($csv) {
    sort($ms); $n = count($ms);
    $med = $n % 2 ? $ms[intdiv($n, 2)] : ($ms[$n / 2 - 1] + $ms[$n / 2]) / 2; $p95 = $ms[(int) round(0.95 * ($n - 1))];
    fputcsv($csv, [$what, $size, round($med, 2), round($p95, 2), $q, $bytes], ',', '"', '');
    printf("%-58s %-30s median %9.2f ms  p95 %9.2f ms  reads %s  bytes %s\n", $what, $size, $med, $p95, $q, $bytes);
};
/** Fields f0..f(n-1) on the form, the tags of $ann (index => annotation) on them. */
$form = function ($n, array $ann, $type = 'integer') {
    $s = [];
    for ($i = 0; $i < $n; $i++) $s["f$i"] = ['visit', $ann[$i] ?? '', $type];
    return $s;
};
$saved = function ($n) { $v = ['record_id' => '1']; for ($i = 0; $i < $n; $i++) $v["f$i"] = (string) (1000 + $i); return ['1' => [351 => $v]]; };
$shapes = [];
foreach ([[50, 5], [500, 50], [500, 200], [2000, 200], [2000, 2000]] as list($n, $k)) {
    $a = []; $step = max(1, intdiv($n, $k));
    for ($i = 0, $c = 0; $i < $n && $c < $k; $i += $step, $c++) if ($i) $a[$i] = $J('[f' . $i . ']>=[f' . ($i - 1) . ']');
    $shapes["pairs, $k asserts on $n fields"] = [$form($n, $a), $saved($n), 'visit', 'f' . ($step > 1 ? $step : 1)];
}
$a = []; for ($i = 1; $i <= 200; $i++) $a[$i * 9] = $J('[f' . ($i * 9) . ']>=[f0]');
$shapes['200 asserts read one field, 2000 fields'] = [$form(2000, $a), $saved(2000), 'visit', 'f0'];
$a = []; for ($i = 1; $i <= 50; $i++) $a[$i] = $J("[f$i]>=[f" . ($i - 1) . ']', ['when' => '[f' . ($i - 1) . "]<>''"]);
$shapes['chain of 50 dependent fields, 500 fields'] = [$form(500, $a), $saved(500), 'visit', 'f0'];
$long = ['[f0]>=1']; for ($i = 1; $i < 18; $i++) $long[] = "([f$i]>=1 or 'a'='b')"; $long = implode(' and ', $long);
$a = []; for ($i = 30; $i < 230; $i++) $a[$i] = $J("[f$i]>=1 and " . $long);
$shapes['200 asserts of ' . (strlen($long) + 14) . ' characters and 19 fields, 2000 fields'] = [$form(2000, $a), $saved(2000), 'visit', 'f0'];
$s = $form(300, []); for ($i = 0; $i < 200; $i++) $s["h$i"] = ['visit', $J("[h$i]>=[o$i]"), 'integer'] + []; for ($i = 0; $i < 200; $i++) $s["o$i"] = ['other', '', 'integer'];
$d = $saved(300); for ($i = 0; $i < 200; $i++) { $d['1'][351]["o$i"] = '5'; $d['1'][351]["h$i"] = '6'; }
$shapes['200 asserts read another form, 500 fields'] = [$s, $d, 'visit', 'h0'];
$a = []; for ($b = 0; $b < 10; $b++) $a[] = $J('[f1]>=' . $b, ['when' => "[f2]='$b'"]);
$shapes['10 branches on one field, 50 fields'] = [$form(50, [1 => implode(' ', $a)]), $saved(50), 'visit', 'f2'];
$s = $form(50, [5 => $J('[f5]>=[f4]')]); for ($i = 0; $i < 10000; $i++) $s["z$i"] = ['other', '', 'integer'];
$shapes['1 assert on 50 fields, dictionary of 10,000'] = [$s, $saved(50), 'visit', 'f4'];
$shapes['notes field against a notes field, 50 fields'] = [['n1' => ['visit', '', '', 'notes'], 'n2' => ['visit', $J('[n2]<>[n1]'), '', 'notes']] + $form(48, []), $saved(48), 'visit', 'n1'];

$clerk = ra_person(['visit' => '130', 'other' => '130', 'enrol' => '130'], 7);
$pages = [];
foreach ($shapes as $name => list($spec, $data, $f, $probe)) {
    $dict = ra_dict($spec);
    $ms = []; $sv = [];
    for ($r = 0; $r < $rounds; $r++) {
        $m = ra_mod($dict, $data, 'clerk', $clerk);
        $t = hrtime(true); $p = ra_page($m, $f); $ms[] = (hrtime(true) - $t) / 1e6; $q = REDCap::$reads;
    }
    for ($r = 0; $r < $rounds; $r++) {
        $m = ra_mod($dict, $data, 'clerk', $clerk);
        $t = hrtime(true); ra_save($m, $f); $sv[] = (hrtime(true) - $t) / 1e6; $qs = REDCap::$reads;
    }
    $row('page build on the server', $name, $ms, $q, strlen($p['raw']));
    $row('audit after a save', $name, $sv, $qs);
    $els = []; foreach ($spec as $k => $x) if ($x[0] === $f) $els[] = [$k, (string) ($data['1'][351][$k] ?? ''), ($x[3] ?? 'text') === 'notes' ? 'textarea' : 'input'];
    $errors = 0; foreach ($p['cfg']['rules'] ?? [] as $x) if (!empty($x["configError"])) { $errors++; $why = $x["configError"]; }
    if ($errors) { fwrite(STDERR, "$name: $errors configuration errors, such as $why\n"); exit(1); }
    $pages[] = ['name' => $name, 'config' => $p['raw'], 'elements' => $els, 'probe' => $probe, 'rules' => count($p['cfg']['rules'])];
}
file_put_contents("$dir/pages.json", json_encode($pages));
// what the parser does with a hostile text: the time to refuse or accept it
$texts = ['10,000 characters, in quotes' => str_pad('[f1]>=[f0]', 10000, ' and [f1]>=[f0]'), '10,000 opening brackets' => str_repeat('(', 10000), '10,000 "not"' => str_repeat('not ', 2500) . '[f1]=1',
    '100,000 spaces' => '[f1]>=[f0]' . str_repeat(' ', 100000), '50,000 quotes' => str_repeat("'", 50000), '400 characters of digits' => '[f1]>=' . str_repeat('9', 400), '50,000 digits' => '[f1]>=' . str_repeat('9', 50000)];
foreach ($texts as $name => $t0) foreach (['quoted' => $J($t0), 'bare' => '@UVASSERT=' . $t0] as $how => $ann) {
    $dict = ra_dict($form(50, [1 => $ann])); $ms = [];
    for ($r = 0; $r < $rounds; $r++) { $m = ra_mod($dict, $saved(50), 'clerk', $clerk); $t = hrtime(true); $p = ra_page($m, 'visit'); $ms[] = (hrtime(true) - $t) / 1e6; }
    $row('page build, condition text', "$name, $how", $ms, '', strlen($p['raw']));
}
// the scan: 20 asserts per record, five of them read another form
foreach ($scans as $n) {
    $a = []; for ($i = 1; $i <= 15; $i++) $a[$i] = $J("[f$i]>=[f" . ($i - 1) . ']'); for ($i = 16; $i <= 20; $i++) $a[$i] = $J("[f$i]>=[o$i]");
    $s = $form(50, $a); for ($i = 16; $i <= 20; $i++) $s["o$i"] = ['other', '', 'integer'];
    $one = $saved(50)['1'][351]; for ($i = 16; $i <= 20; $i++) $one["o$i"] = '5';
    $data = []; for ($i = 1; $i <= $n; $i++) { $one['record_id'] = (string) $i; $x = $one; if ($i % 100 === 0) $x['f3'] = '1'; $data[(string) $i] = [351 => $x]; }
    $dict = ra_dict($s); $ms = [];
    for ($r = 0; $r < min(3, $rounds); $r++) {
        $m = ra_mod($dict, $data, 'designer', ra_person(['visit' => '130', 'other' => '130', 'enrol' => '130'], null, ['design' => '1']));
        $t = hrtime(true); $res = $m->scanProject(RA_PID); $ms[] = (hrtime(true) - $t) / 1e6; $q = REDCap::$reads;
    }
    $row('scan, 20 asserts per record', "$n records, " . count($res['violations']) . ' findings', $ms, $q, memory_get_peak_usage(true));
    // one record's page and save in a project of this size
    $pg = []; $sv = [];
    for ($r = 0; $r < $rounds; $r++) {
        $m = ra_mod($dict, $data, 'clerk', $clerk); $t = hrtime(true); ra_page($m, 'visit', '7'); $pg[] = (hrtime(true) - $t) / 1e6; $q1 = REDCap::$reads;
        foreach (REDCap::$readParams as $rp) if (empty($rp['records'])) { fwrite(STDERR, "a read of every record on the page\n"); exit(1); }
        $m = ra_mod($dict, $data, 'clerk', $clerk); $t = hrtime(true); ra_save($m, 'visit', '7'); $sv[] = (hrtime(true) - $t) / 1e6; $q2 = REDCap::$reads;
        foreach (REDCap::$readParams as $rp) if (empty($rp['records'])) { fwrite(STDERR, "a read of every record in the save\n"); exit(1); }
    }
    $row('page build, one record of the project', "$n records", $pg, $q1);
    $row('audit after a save, one record of the project', "$n records", $sv, $q2);
}
fclose($csv);
