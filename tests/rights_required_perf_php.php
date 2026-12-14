<?php
/**
 * rights_required_perf_php.php - time of the page build, the save audit and the
 * scan of @UVREQUIRED by number of fields (tag test 2026-12-12).
 * Uses the stubs of tests/rights_required_php.php. getData() is a stub, so a
 * time here is the module's own work; "reads" counts the calls it makes.
 * Run:  php tests/rights_required_perf_php.php [--csv=<file>]
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$src = file_get_contents(__DIR__ . '/rights_required_php.php');
$src = substr($src, 0, strpos($src, '    // ---- the people ---')) . <<<'CASES'
    $out = [];
    $time = function ($what, $size, callable $make, callable $do, $runs = 9) use (&$out) {
        $t = []; $reads = $q = 0;
        for ($i = 0; $i <= $runs; $i++) {
            $m = $make(); $GLOBALS['__m'] = $m; \REDCap::$calls = 0; $m->queries = [];
            $s = hrtime(true); $x = $do($m); $e = (hrtime(true) - $s) / 1e6;
            if ($i) $t[] = $e;                       // the first run warms the code up
            $reads = \REDCap::$calls; $q = count($m->queries);
        }
        sort($t);
        $out[] = [$what, $size, round($t[(int) (count($t) / 2)], 1), round($t[(int) floor((count($t) - 1) * 0.95)], 1), $reads + $q, is_int($x) ? $x : ''];
        echo implode(' | ', end($out)), "\n";
    };
    $NEW = ['forms' => ['enrol' => '130', 'visit' => '130', 'secret' => '130'], 'design' => 0, 'group_id' => null];
    foreach ([50, 500, 2000] as $size) {
        $shapes = ['own message, condition on this form' => fn($i) => ['when' => "[a]='1'", 'message' => "Question $i", 'blockSave' => 'hard'],
                   'one tag for all, condition on this form' => fn($i) => ['when' => "[a]='1'", 'blockSave' => 'hard'],
                   'own message, condition on another form' => fn($i) => ['when' => "[sec]='1'", 'message' => "Question $i"]];
        foreach ($shapes as $shape => $tag) {
            $dict = ['record_id' => f('enrol'), 'sec' => f('secret'), 'a' => f('visit', '', '', 'yesno')];
            $vals = ['record_id' => '1', 'sec' => '1', 'a' => '1', 'visit_complete' => '2', 'enrol_complete' => '2', 'secret_complete' => '2'];
            for ($i = 1; $i <= $size; $i++) { $dict["q$i"] = f('visit', '@UVREQUIRED=' . json_encode($tag($i))); $vals["q$i"] = ''; }
            $mk = fn($who = 'clerk') => mod($who, $NEW, ['1' => [351 => $vals]], $dict);
            $time("server: page build, $shape", $size, $mk, fn($m) => strlen(page($m)['raw']));
            $time("server: save audit with every field blank, $shape", $size, $mk, fn($m) => count(blanks(save($m))));
            if ($shape === 'own message, condition on another form')
                $time('server: saving the other form (every field blank), own message', $size, $mk, fn($m) => count(blanks(save($m, '1', 'secret'))));
        }
        // the same save with nothing blank
        $full = $vals; for ($i = 1; $i <= $size; $i++) $full["q$i"] = 'x';
        $time('server: save audit with every field filled, own message', $size, fn() => mod('clerk', $NEW, ['1' => [351 => $full]], $dict), fn($m) => count(blanks(save($m))));
    }
    // the validation scan judges one record at a time: 200 records, time per record
    foreach ([20, 500, 2000] as $size) {
        $dict = ['record_id' => f('enrol'), 'a' => f('visit', '', '', 'yesno')]; $one = ['a' => '1', 'visit_complete' => '2', 'enrol_complete' => '2'];
        for ($i = 1; $i <= $size; $i++) { $dict["q$i"] = f('visit', '@UVREQUIRED=' . json_encode(['when' => "[a]='1'", 'message' => "Question $i"])); $one["q$i"] = $i % 10 ? 'x' : ''; }
        $m = mod('admin', null, ['1' => [351 => ['record_id' => '1'] + $one]], $dict);
        $ctx = $m->durableScanContext(171, ['generation' => 1, 'runSeq' => 1], null);
        $t = []; $found = 0;
        for ($r = 0; $r <= 200; $r++) {
            $s = hrtime(true);
            $d = $m->durableEvaluateRecord($ctx['plan'], 171, (string) $r, [351 => ['record_id' => (string) $r] + $one], 1, str_repeat('k', 32), $ctx['plan']['ruleIds']);
            if ($r) $t[] = (hrtime(true) - $s) / 1e6;
            $found = count($d['findings'] ?? []);
        }
        sort($t);
        $out[] = ['server: validation scan, one record, one field in ten blank, own message', $size, round($t[100], 2), round($t[190], 2), 0, $found];
        echo implode(' | ', end($out)), "\n";
    }
    foreach ($argv as $a) if (strpos($a, '--csv=') === 0) { $h = fopen(substr($a, 6), 'w'); foreach ($out as $r) fputcsv($h, $r, ',', '"', ''); fclose($h); }
    exit(0);
}
CASES;
$src = str_replace('__DIR__', var_export(__DIR__, true), $src);
$tmp = sys_get_temp_dir() . '/uvrp-' . getmypid() . '.php';
file_put_contents($tmp, $src);
register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
require $tmp;
