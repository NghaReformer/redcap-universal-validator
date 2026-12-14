<?php
/**
 * rights_exists_scale.php - @UVEXISTS on a database server, up to 400,000 records.
 *
 * The answers of the live check, the save audit and the index on a real
 * server, with the world of rights_exists_world.php, and how long each takes.
 *
 *   bash reports/tag-tests-2026-12-12/dbtest.sh my80 exists <worktree> tests/rights_exists_scale.php 1000,10000,100000,400000
 *
 * Prints a line "PERF,<what>,<records>,<median ms>,<p95 ms>,<statements>,<bytes>"
 * for each measurement and "FAIL" for an answer that is wrong. REDCap's own
 * getData is not here: the stand-in builds its answer from one statement, so
 * a time says what the module and the server need and no more; "exports" is
 * how many getData calls REDCap would have to answer on top.
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
// The worktree is a slow mount inside Docker: the module is read from a copy in the container.
if (is_dir('/app/php') && !getenv('UV_MODULE')) {
    $to = sys_get_temp_dir() . '/uvm';
    foreach (['UniversalValidator.php', 'config.json', 'php', 'js', 'pages', 'lang'] as $x) if (file_exists("/app/$x")) { @mkdir($to); shell_exec('cp -r ' . escapeshellarg("/app/$x") . ' ' . escapeshellarg("$to/")); }
    putenv("UV_MODULE=$to");
}
ob_start();   // a session cannot start once output has gone out
require __DIR__ . '/rights_exists_world.php';
@session_start();
ob_end_flush();
ob_implicit_flush(true);
// PHP's own default is 128 MB; the stand-in for getData needs more than that for 400,000 records.
ini_set('memory_limit', '2G');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$sizes = array_map('intval', explode(',', $argv[1] ?? '1000'));
$c = new mysqli(getenv('UV_DB_HOST'), getenv('UV_DB_USER'), getenv('UV_DB_PASS'), getenv('UV_DB_NAME'), (int) getenv('UV_DB_PORT'));
$c->set_charset('utf8mb4');
// This connection writes no binary log: one wait for the disk a commit less.
try { $c->query('SET SESSION sql_log_bin = 0'); } catch (\Throwable $e) { }
$schema = getenv('UV_DB_SCHEMA_PREFIX') . '_scale' . getmypid() . '_' . bin2hex(random_bytes(2));
$c->query("CREATE DATABASE `$schema` DEFAULT CHARACTER SET utf8mb4 DEFAULT COLLATE utf8mb4_unicode_ci");
$c->select_db($schema);
register_shutdown_function(function () use ($c, $schema) { $c->query("DROP DATABASE IF EXISTS `$schema`"); echo "dropped $schema\n"; });
echo 'server ' . $c->server_info . ', schema ' . $schema . "\n";
$fail = $pass = 0;
function ok($what, $want, $got) { global $fail, $pass; if ($want === $got) { $pass++; return; } $fail++; echo "FAIL $what\n     expected " . json_encode($want) . "\n     got      " . json_encode($got) . "\n"; }
function say($a) { return ($a['state'] ?? ('error: ' . ($a['error'] ?? '?'))) . (isset($a['why']) ? ': ' . $a['why'] : '') . (isset($a['record']) ? ' record ' . $a['record'] : '') . (isset($a['values']) ? ' values ' . json_encode($a['values']) : ''); }
/** Runs $fn(i) for i in 0..n-1 and prints its times, statements and answer size. */
function perf($what, $size, $n, callable $fn) {
    $ms = [];
    $out = null;
    W::forget();
    for ($i = 0; $i < $n; $i++) {
        $t = microtime(true);
        $r = $fn($i);
        $ms[] = (microtime(true) - $t) * 1000;
        if ($out === null) $out = $r;
    }
    sort($ms);
    printf("PERF,%s,%d,%.1f,%.1f,%d,%d,exports %d\n", $what, $size, $ms[intdiv(count($ms), 2)], $ms[min(count($ms) - 1, (int) ceil(count($ms) * 0.95) - 1)],
        intdiv(W::$queries, $n), strlen(json_encode($out)), intdiv(count(W::$reads), $n));
    printf("     of which the server %.1f ms a run\n", W::$sqlMs / $n);
    return $out;
}
W::reset();
$t = microtime(true);
W::useDb($c);
printf("the module's tables made in %.0f s\n", microtime(true) - $t);
$c->query('CREATE TABLE seq (n INT PRIMARY KEY) ENGINE=InnoDB');
$P = 1490;
$made = [];
foreach ($sizes as $N) {
    // A project of its own for each size, in one set of tables.
    W::$pid = ++$P;
    W::forget();

    W::$admins = ['admin'];
    $many = [];
    for ($i = 0; $i < 30; $i++) $many['m_' . $i] = fld('many', '@UVEXISTS={"in":"[spec]"}');
    W::$p[$P] = project(['record_id' => fld('enrol'), 'spec' => fld('enrol'), 'sex' => fld('enrol', '', '', 'radio', '1, M | 2, F'), 'hiv' => fld('private', '', '', 'radio', '1, P | 2, N'),
        'clinic' => fld('enrol'), 'dob' => fld('enrol', '', 'date_ymd'),
        'r_plain' => fld('result', '@UVEXISTS={"in":"[spec]"}'),
        'r_match' => fld('result', '@UVEXISTS={"in":"[spec]","match":{"sex":"[r_sex]"}}'), 'r_sex' => fld('result', '', '', 'radio', '1, M | 2, F'),
        'r_where' => fld('result', '@UVEXISTS={"in":"[spec]","where":"[hiv]=\'1\'"}'),
        'r_ret' => fld('result', '@UVEXISTS={"in":"[spec]","return":{"dob":"[got]"}}'), 'got' => fld('result', '@READONLY', 'date_ymd'),
        // "in" names a field few values of which tell records apart: the index names a tenth of them all.
        'w_clinic' => fld('result', '@UVEXISTS={"in":"[clinic]","where":"[hiv]=\'9\'"}'),
        'm_clinic' => fld('result', '@UVEXISTS={"in":"[clinic]","match":{"spec":"[m_spec]"}}'), 'm_spec' => fld('result'),
        'r_rec' => fld('result', '@UVEXISTS=record')] + $many);
    W::$logRows = false;
    W::$index = 'real';
    W::addProject($P);
    $t = microtime(true);
    $c->query('CREATE TEMPORARY TABLE d (i INT)');
    $c->query('INSERT INTO d VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)');
    $c->query('DELETE FROM seq');
    foreach (['a', 'b', 'c', 'e', 'f'] as $x) $c->query("CREATE TEMPORARY TABLE d_$x AS SELECT i FROM d");
    $c->query("INSERT INTO seq SELECT x.n FROM (SELECT d.i + 10*d_a.i + 100*d_b.i + 1000*d_c.i + 10000*d_e.i + 100000*d_f.i + 1 n FROM d, d_a, d_b, d_c, d_e, d_f) x WHERE x.n <= $N");
    foreach (['a', 'b', 'c', 'e', 'f'] as $x) $c->query("DROP TEMPORARY TABLE d_$x");
    $c->query('DROP TEMPORARY TABLE d');
    foreach (['record_id' => 'n', 'spec' => "CONCAT('SP-', n)", 'sex' => '1 + n % 2', 'hiv' => '1 + (n DIV 2) % 2', 'clinic' => "CONCAT('C', n % 10)", 'dob' => "DATE_ADD('1980-01-01', INTERVAL n % 9000 DAY)", '__GROUPID__' => '7 + n % 2'] as $f => $e) {
        for ($lo = 0; $lo < $N; $lo += 50000) $c->query("INSERT INTO redcap_data SELECT $P, 351, CAST(n AS CHAR), '$f', $e, NULL FROM seq WHERE n > $lo AND n <= " . ($lo + 50000));
    }
    // A log that names every record once, as the saves that made them did.
    for ($lo = 0; $lo < $N; $lo += 50000) $c->query("INSERT INTO redcap_log_event (project_id, ts, user, event, object_type, pk, event_id, data_values, description) SELECT $P, 20260101000000 + n % 5, 'x', 'INSERT', 'redcap_data', CAST(n AS CHAR), 351, CONCAT('record_id = ''', n, ''''), 'Create record' FROM seq WHERE n > $lo AND n <= " . ($lo + 50000));
    $c->query('ANALYZE TABLE redcap_data, redcap_log_event')->fetch_all();
    echo 'tables made, ', round(microtime(true) - $t, 1), " s of loading\n";
    printf("loaded %d records in %.0f s\n", $N, microtime(true) - $t);
    $made[$N] = $P;
}
// With a file name as second argument: everything is loaded, the timings wait for that file.
if (isset($argv[2])) {
    echo "READY\n";
    for ($i = 0; $i < 3600 && !is_file($argv[2]); $i++) { sleep(1); clearstatcache(); if ($i % 20 === 0) $c->query('DO 1'); }
}
$all = W::$p;
foreach ($made as $N => $P) {
    W::$pid = $P;
    W::$p = [$P => $all[$P]];   // the cron of one size builds that size only
    W::forget();
    W::$rows = W::$system = [];
    W::$user = 'clerk';
    W::$rights[$P]['clerk'] = ['forms' => ['enrol' => '1', 'private' => '1', 'result' => '1', 'many' => '1'], 'group_id' => null, 'expiration' => ''];
    $ask = function ($f, $vals) { $_SESSION = []; return W::ask($f, $vals, '1', 'result'); };

    // Before any cron run: what the first person to type meets.
    $t = microtime(true);
    W::forget();
    W::$sql = [];
    $a = $ask('r_plain', ['r_plain' => 'SP-2']);
    $slow = W::$sql; rsort($slow);
    foreach (array_slice($slow, 0, 4) as $x) printf("     %.0f ms %s\n", $x[0], $x[1]);
    printf("PERF,first question ever (no index yet),%d,%.1f,%.1f,%d,%d,%s\n", $N, (microtime(true) - $t) * 1000, (microtime(true) - $t) * 1000, W::$queries, strlen(json_encode($a)), say($a));
    $t = microtime(true);
    $said = [];
    W::$sql = [];
    for ($i = 0; $i < 4; $i++) { W::forget(); $said[] = W::module()->uvLookupIndexCron(); if (strpos(end($said), ' 0 left') && strpos(end($said), ' 0 waiting')) break; }
    $slow = W::$sql; rsort($slow); W::$sql = null;
    foreach (array_slice($slow, 0, 4) as $x) printf("     %.0f ms %s\n", $x[0], $x[1]);
    printf("PERF,cron: build the index of every field a rule names,%d,%.0f,%.0f,%d,0,%s\n", $N, (microtime(true) - $t) * 1000, (microtime(true) - $t) * 1000, W::$queries, implode(' / ', $said));

    ok("$N: found", 'found record ' . ($N - 1), say($ask('r_plain', ['r_plain' => 'sp-' . ($N - 1)])));
    ok("$N: not found", 'not-found', say($ask('r_plain', ['r_plain' => 'SP-0'])));
    ok("$N: match", ['found record 11', 'not-found'], [say($ask('r_match', ['r_match' => 'SP-11', 'r_sex' => '2'])), say($ask('r_match', ['r_match' => 'SP-11', 'r_sex' => '1']))]);
    ok("$N: where", ['found record 4', 'not-found'], [say($ask('r_where', ['r_where' => 'SP-4'])), say($ask('r_where', ['r_where' => 'SP-6']))]);
    ok("$N: return", 'found record 9 values {"got":"1980-01-10"}', say($ask('r_ret', ['r_ret' => 'SP-9'])));
    perf('AJAX: found, index ready', $N, 15, function ($i) use ($ask) { return $ask('r_plain', ['r_plain' => 'SP-' . ($i * 7 + 2)]); });
    perf('AJAX: found nowhere, index ready', $N, 15, function ($i) use ($ask) { return $ask('r_plain', ['r_plain' => 'NO-' . $i]); });
    perf('AJAX: match, index ready', $N, 15, function ($i) use ($ask) { return $ask('r_match', ['r_match' => 'SP-' . ($i * 7 + 2), 'r_sex' => '1']); });
    perf('AJAX: where, index ready', $N, 15, function ($i) use ($ask) { return $ask('r_where', ['r_where' => 'SP-' . ($i * 7 + 2)]); });
    perf('AJAX: return, index ready', $N, 15, function ($i) use ($ask) { return $ask('r_ret', ['r_ret' => 'SP-' . ($i * 7 + 2)]); });
    perf('AJAX: a record ID in another letter case or absent', $N, 15, function ($i) use ($ask) { return $ask('r_rec', ['r_rec' => 'x-' . $i]); });
    perf('AJAX: 30 lookups of one form in one request, all new', $N, 5, function ($k) use ($P) {
        $_SESSION = [];
        $items = [];
        for ($i = 0; $i < 30; $i++) $items[] = ['action' => 'exists-check', 'payload' => ['field' => 'm_' . $i, 'values' => ['m_' . $i => ($i % 2 ? 'SP-' : 'NO-') . ($k * 100 + $i + 1)]]];
        return W::module()->redcap_module_ajax('lookup-batch', ['items' => $items], $P, '1', 'many', 351, 1, null, null, null, '', '', W::$user, 8);
    });
    perf('page load: form with 7 lookups', $N, 5, function ($i) { $_SESSION = []; return W::page('1', 'result'); });
    perf('page load: form with 30 lookups', $N, 5, function ($i) { $_SESSION = []; return W::page('1', 'many'); });
    perf('save: form with 1 lookup filled, found', $N, 7, function ($i) { $_SESSION = []; W::save('1', 'result', ['r_plain' => 'SP-' . ($i + 5)]); return ''; });
    W::put($P, '1', 351, ['r_plain' => '']);
    perf('save: form with 30 lookups filled', $N, 5, function ($k) { $_SESSION = []; $v = []; for ($i = 0; $i < 30; $i++) $v['m_' . $i] = ($i % 2 ? 'SP-' : 'NO-') . ($k * 100 + $i + 1); W::save('1', 'many', $v); return ''; });
    // The validation scan of the whole project, read in chunks of 200 records; 299 records hold a value.
    $c->query("INSERT INTO redcap_data SELECT $P, 351, CAST(n AS CHAR), 'r_plain', IF(n % 2, CONCAT('SP-', n), CONCAT('NO-', n)), NULL FROM seq WHERE n BETWEEN 2 AND 300");
    $scan = perf('scan: the whole project, values in a rule with no "where"', $N, $N > 50000 ? 1 : 3, function ($i) { return W::module()->scanProject(W::$pid, null, 200, null, ['valueCeiling' => 'raw']); });
    ok("$N: scan finds the values saved nowhere and no others", [], array_values(array_filter(array_map(function ($v) { return $v['field'] === 'r_plain' ? $v['record'] : 0; }, $scan['violations']), function ($r) { return $r % 2; })));
    ok("$N: scan finds some", true, count($scan['violations']) > 50);
    $c->query("INSERT INTO redcap_data SELECT $P, 351, CAST(n AS CHAR), 'r_where', CONCAT('SP-', n), NULL FROM seq WHERE n BETWEEN 2 AND 300");
    perf('scan: the whole project, values in a rule with "where" too', $N, $N > 50000 ? 1 : 3, function ($i) { return W::module()->scanProject(W::$pid, null, 200, null, ['valueCeiling' => 'raw']); });
    printf("     peak memory of this run so far: %d MB\n", memory_get_peak_usage(true) / 1048576);
    // The index names a tenth of the records, and none passes "where" or "match".
    perf('AJAX: where, a value a tenth of the records hold, none passes', $N, $N > 50000 ? 1 : 3, function ($i) use ($ask) { return $ask('w_clinic', ['w_clinic' => 'C' . $i]); });
    perf('AJAX: match, a value a tenth of the records hold, none passes', $N, $N > 50000 ? 1 : 3, function ($i) use ($ask) { return $ask('m_clinic', ['m_clinic' => 'C' . $i, 'm_spec' => 'zz']); });
    // The index turned off: the data table answers, or nothing does.
    W::$system['lookup-index-system-off'] = '1';
    $a = perf('AJAX: found, index turned off', $N, 3, function ($i) use ($ask) { return $ask('r_plain', ['r_plain' => 'SP-' . ($i * 7 + 2)]); });
    echo '     answer with the index off: ' . say($a) . "\n";
    W::$system['lookup-index-system-off'] = '';
    // A save by somebody else is seen by the next question.
    W::$logRows = true;
    W::put($P, '3', 351, ['spec' => 'FRESH-1']);
    ok("$N: a value saved a moment ago is found, the one it replaced is not", ['found record 3', 'not-found'], [say($ask('r_plain', ['r_plain' => 'fresh-1'])), say($ask('r_plain', ['r_plain' => 'SP-3']))]);
    W::drop($P, '5');
    ok("$N: a record deleted a moment ago is not found", 'not-found', say($ask('r_plain', ['r_plain' => 'SP-5'])));
    W::$logRows = false;
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
