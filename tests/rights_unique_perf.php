<?php
/**
 * rights_unique_perf.php - time and queries of @UVUNIQUE on the server, 2026-12-12.
 *
 *   UV_KEEP_SCHEMA=uv_unique_perf_<n>  php tests/rights_unique_perf.php load <records>
 *   UV_KEEP_SCHEMA=uv_unique_perf_<n>  php tests/rights_unique_perf.php time <records> [runs]
 *   UV_KEEP_SCHEMA=uv_unique_perf_<n>  php tests/rights_unique_perf.php drop <records>
 *
 * "load" makes the project and lets the cron build the index (its time is
 * printed). "time" is the part to run while holding the bench slot.
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/rights_unique_world.php';
while (ob_get_level()) ob_end_clean();
list(, $phase, $N) = $argv; $N = (int) $N; $RUNS = (int) ($argv[3] ?? 15);
$eng = preg_replace('/[^a-z0-9]/i', '', getenv('UV_DB_HOST') ?: 'local');
W::connect();

/** The dictionary: one form "result" with the rules, "many" with 30 unique fields, "wide" padding to 500 fields. */
function perfDict() {
    $d = ['record_id' => fld('enrol'), 'site' => fld('enrol'), 'adm' => fld('result', '', 'date_ymd'),
        'spec'  => fld('result', '@UVUNIQUE={"blockSave":"hard"}'),
        'num'   => fld('result', '@UVUNIQUE', 'integer'),
        'bed'   => fld('result', '@UVUNIQUE={"with":["site","adm"]}'),
        'seat'  => fld('result', '@UVUNIQUE={"scope":"dag"}'),
        'kit'   => fld('result', '@UVUNIQUE={"max":500}'),
        'arm'   => fld('result', '@UVUNIQUE={"with":["site"],"max":40}')];
    for ($i = 1; $i <= 30; $i++) $d["u$i"] = fld('many', '@UVUNIQUE');
    for ($i = 1; $i <= 460; $i++) $d["w$i"] = fld('wide');
    return $d;
}
W::$user = 'admin'; W::$groups = []; for ($i = 1; $i <= 20; $i++) W::$groups[$i] = "g$i";
W::$system = ['log-hmac-key' => str_repeat('5d', 32)];
$q = function ($s) { return W::$db->query($s); };

if ($phase === 'drop') { $q('DROP DATABASE IF EXISTS `' . W::$schema . '`'); echo "dropped\n"; exit; }

if ($phase === 'load') {
    $t0 = microtime(true);
    foreach (['d10', 'k', 'f'] as $x) $q("DROP TABLE IF EXISTS $x");
    foreach (W::rows("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'uv%'") as $x) $q('DROP TABLE ' . $x[0]);
    W::schema();
    W::dict(perfDict());
    $q('CREATE TABLE d10 (d INT PRIMARY KEY)'); $q('INSERT INTO d10 VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)');
    $q('CREATE TABLE k (n INT PRIMARY KEY)'); $q('INSERT INTO k SELECT a.d+10*b.d+100*c.d+1000*e.d FROM d10 a, d10 b, d10 c, d10 e');
    $q('CREATE TABLE f (i INT PRIMARY KEY, name VARCHAR(20))');
    $q("INSERT INTO f VALUES (1,'record_id'),(2,'__GROUPID__'),(3,'site'),(4,'adm'),(5,'spec'),(6,'num'),(7,'bed'),(8,'seat'),(9,'kit'),(10,'arm')");
    $pid = W::$pid;
    for ($from = 0; $from < $N; $from += 10000) {
        $to = min($N, $from + 10000);
        // bed: 50 beds at 20 sites, one date a block of 1,000 records, so each bed + site + date is one record
        $q("INSERT INTO redcap_data (project_id, event_id, record, field_name, `value`, instance)
            SELECT $pid, 351, r, name, CASE i WHEN 1 THEN r WHEN 2 THEN 1 + (r % 20) WHEN 3 THEN 1 + (r % 20) WHEN 4 THEN DATE_ADD('2020-01-01', INTERVAL FLOOR(r / 1000) DAY)
                WHEN 5 THEN CONCAT('SP-', r) WHEN 6 THEN r WHEN 7 THEN 1 + (FLOOR(r / 20) % 50) WHEN 8 THEN FLOOR(r / 20) WHEN 9 THEN IF(r % 4 = 0, 'KIT-BIG', CONCAT('K-', r)) ELSE 1 + (FLOOR(r / 20) % 2) END, NULL
            FROM (SELECT n + $from + 1 AS r FROM k WHERE n + $from + 1 <= $to) x CROSS JOIN f ORDER BY r, i");
        $q("INSERT INTO redcap_log_event (log_event_id, project_id, pk, event, ts, object_type, data_values)
            SELECT 3 * r, $pid, r, 'UPDATE', DATE_FORMAT(DATE_SUB(NOW(), INTERVAL 90 DAY), '%Y%m%d%H%i%s'), 'redcap_data', '' FROM (SELECT n + $from + 1 AS r FROM k WHERE n + $from + 1 <= $to) x");
        $q("INSERT INTO redcap_record_list (project_id, arm, record, dag_id) SELECT $pid, 1, r, 1 + (r % 20) FROM (SELECT n + $from + 1 AS r FROM k WHERE n + $from + 1 <= $to) x");
    }
    $v = [];
    for ($r = 1; $r <= min($N, 1000); $r++) for ($i = 1; $i <= 30; $i++) $v[] = "($pid,351,'$r','u$i','U$i-$r',NULL)";
    foreach (array_chunk($v, 5000) as $c) $q('INSERT INTO redcap_data (project_id, event_id, record, field_name, `value`, instance) VALUES ' . implode(',', $c));
    $q('ANALYZE TABLE redcap_data');
    printf("%s %d loaded in %.0f s\n", $eng, $N, microtime(true) - $t0);
}
if ($phase === 'load' || $phase === 'cron') {
    W::$dict = []; foreach (perfDict() as $k => $m) { $m['field_name'] = $k; W::$dict[$k] = $m; }
    // the cron, one pass after another, until nothing waits
    W::$logId = 3 * $N + 10;
    for ($i = 1; $i <= 40; $i++) {
        $m = module(); $t1 = microtime(true);
        $said = $m->uvLookupIndexCron();
        $left = (int) W::rows('SELECT COUNT(*) FROM uv_lookup_field WHERE ready = 0')[0][0];
        $have = (int) W::rows('SELECT COUNT(*) FROM uv_lookup_field WHERE ready = 1')[0][0];
        printf("%s %d cron pass %d: %.1f s, %d ready, %d waiting. %s\n", $eng, $N, $i, microtime(true) - $t1, $have, $left, substr($said, 0, 200));
        if ($left === 0 && $have >= 36) break;
        $q('UPDATE uv_lookup_field SET wanted_at = 1 WHERE ready = 0');
    }
    $sz = W::rows("SELECT table_name, ROUND((data_length + index_length) / 1048576, 1) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('redcap_data','uv_lookup_key','uv_lookup_record')");
    echo $eng, ' ', $N, ' MB ', json_encode($sz), "\n";
    exit;
}

/* ---- time ---- */
W::$dict = []; foreach (perfDict() as $k => $m) { $m['field_name'] = $k; W::$dict[$k] = $m; }
W::$logId = (int) W::rows('SELECT MAX(log_event_id) FROM redcap_log_event')[0][0] + 10;
W::$rights = ['clerk' => ['username' => 'clerk', 'expiration' => '', 'group_id' => '2', 'role_id' => null, 'forms' => ['enrol' => '130', 'result' => '130', 'many' => '130', 'wide' => '130'], 'design' => '0']];
$out = fopen(($d = __DIR__ . '/out_unique') && (is_dir($d) || mkdir($d)) ? "$d/perf_{$eng}_$N.csv" : 'php://stdout', 'w');
$say = function ($a) { return isset($a['error']) ? 'refused ' . $a['error'] : (!empty($a['unknown']) ? 'unknown ' . ($a['why'] ?? '') : (!empty($a['used']) ? 'used' : 'free')); };
$run = function ($what, callable $fn, $runs = null, ?callable $before = null) use ($out, $N, $eng, $RUNS) {
    $ms = []; $qs = []; $gd = []; $rd = 0; $by = 0; $ans = []; $touch = 0; $runs = $runs ?? $RUNS;
    for ($i = 0; $i < $runs; $i++) {
        $_SESSION = [];
        if ($before) $before($i);
        $h0 = array_sum(array_column(W::rows("SHOW SESSION STATUS WHERE Variable_name IN ('Handler_read_key','Handler_read_next','Handler_read_rnd_next','Handler_read_first','Handler_read_prev','Handler_read_rnd')"), 1));
        W::$count = true; W::$queries = []; W::$getData = [];
        $t = microtime(true); $r = $fn($i); $one = (microtime(true) - $t) * 1000;
        W::$count = false;
        $touch = max($touch, -$GLOBALS['base'] + array_sum(array_column(W::rows("SHOW SESSION STATUS WHERE Variable_name IN ('Handler_read_key','Handler_read_next','Handler_read_rnd_next','Handler_read_first','Handler_read_prev','Handler_read_rnd')"), 1)) - $h0);
        if ($i === 0 && $runs > 2 && !$before) { /* the first one warms the engine's cache: kept, p95 shows it */ }
        $ms[] = $one; $qs[] = count(W::$queries); $gd[] = count(W::$getData);
        foreach (W::$getData as $g) $rd = max($rd, $g['records'] ?? -1);
        $by = max($by, strlen(is_string($r) ? $r : json_encode($r)));
        $ans[is_string($r) ? 'page' : (is_array($r) && array_key_exists('answers', $r) ? 'batch' : $GLOBALS['say']($r))] = 1;
        if ($one > 8000 && $i >= 2) break;
    }
    sort($ms); $med = $ms[intdiv(count($ms), 2)]; $p95 = $ms[(int) ceil(0.95 * count($ms)) - 1];
    sort($qs);
    $line = [$what, "$eng $N", round($med, 1), round($p95, 1), $qs[intdiv(count($qs), 2)] . ' + ' . max($gd) . ' getData', $by, $rd === -1 ? 'all' : $rd, $touch, implode('/', array_keys($ans))];
    fputcsv($out, $line, ',', '"', '');
    printf("%-70s %-14s median %8.1f  p95 %8.1f  queries %d getData %d (most records %s) index and row reads %d  %s\n", $what, "$eng $N", $med, $p95, $qs[intdiv(count($qs), 2)], max($gd), $rd === -1 ? 'all' : $rd, $touch, implode('/', array_keys($ans)));
};
$say0 = $say; $GLOBALS['say'] = $say;
// what reading the counters costs by itself
$st = function () { return array_sum(array_column(W::rows("SHOW SESSION STATUS WHERE Variable_name IN ('Handler_read_key','Handler_read_next','Handler_read_rnd_next','Handler_read_first','Handler_read_prev','Handler_read_rnd')"), 1)); };
$st(); $x = $st(); $GLOBALS['base'] = $st() - $x;
$mid = (string) intdiv($N, 2);
$val = function ($f, $r) { $x = W::rows('SELECT `value` FROM redcap_data WHERE project_id = ? AND record = ? AND field_name = ?', [W::$pid, (string) $r, $f]); return $x[0][0] ?? ''; };
$a = function ($f, $v, $rec, $with = []) { return ask(module(), $f, [$f => $v] + $with, $rec, 'result'); };

$run('ajax: value nobody holds', function ($i) use ($a, $mid) { return $a('spec', "NEW-$i", $mid); });
$run('ajax: value another record holds', function ($i) use ($a, $mid) { return $a('spec', 'sp-' . ($i + 3), $mid); });
$run('ajax: the same, person in a group', function ($i) use ($a) { W::$user = 'clerk'; $r = $a('spec', 'sp-' . ($i + 3), '21'); W::$user = 'admin'; return $r; });
$run('ajax: integer, by value', function ($i) use ($a, $mid) { return $a('num', '00' . ($i + 3), $mid); });
$run('ajax: "with" two fields, the tagged value shared by 1 record in 50', function ($i) use ($a, $val, $mid) { return $a('bed', $val('bed', $i + 25), $mid, ['adm' => '2031-01-01']); });
$run('ajax: scope dag, value shared by 20 records', function ($i) use ($a, $mid) { return $a('seat', (string) ($i + 3), $mid); });
$run('ajax: max 500, value held by 1 record in 4', function ($i) use ($a, $mid) { return $a('kit', 'KIT-BIG', $mid); });
$run('ajax: "with" and max 40, value held by 1 record in 2', function ($i) use ($a, $mid) { return $a('arm', (string) (1 + $i % 2), $mid); });
$run('ajax: value nobody holds, just after another save', function ($i) use ($a, $mid) { return $a('spec', "NEWER-$i", $mid); }, null, function ($i) { W::put(30 + $i, ['w1' => "x$i"]); });
$run('ajax: 30 unique fields in one request, as a form opens', function ($i) { $items = []; for ($k = 1; $k <= 30; $k++) $items[] = ['action' => 'unique-check', 'payload' => ['field' => "u$k", 'values' => ["u$k" => "U$k-" . ($i + 5)]]];
    return module()->redcap_module_ajax('lookup-batch', ['items' => $items], W::$pid, (string) ($i + 5), 'many', 351, 1, null, null, null, '', '', 'admin', null); });
$run('page load: the form with 6 rules', function ($i) use ($mid) { $GLOBALS['__html'] = ''; page(module(), $mid, 'result'); return $GLOBALS['__html']; });
$run('page load: the form with 30 rules', function ($i) { page(module(), '5', 'many'); return $GLOBALS['__html']; });
$run('page load: a form with no rule', function ($i) { page(module(), '5', 'wide'); return $GLOBALS['__html']; });
$run('save: the form with 6 rules, nothing changed', function ($i) use ($mid) { saved(module(), $mid, 'result'); return 'x'; }, null, function ($i) use ($mid) { W::logRow($mid); });
$run('save: the form with 30 rules', function ($i) { saved(module(), '5', 'many'); return 'x'; }, null, function ($i) { W::logRow('5'); });
$run('save: a form with no rule', function ($i) { saved(module(), '5', 'wide'); return 'x'; }, null, function ($i) { W::logRow('5'); });
W::$system['lookup-index-system-off'] = '1';
$run('index off, ajax: value nobody holds', function ($i) use ($a, $mid) { return $a('spec', "NEW-$i", $mid); }, 5);
$run('index off, ajax: "with", shared by 1 record in 50', function ($i) use ($a, $val, $mid) { return $a('bed', $val('bed', $i + 25), $mid, ['adm' => '2031-01-01']); }, 3);
$run('index off, ajax: max 500, value held by 1 record in 4', function ($i) use ($a, $mid) { return $a('kit', 'KIT-BIG', $mid); }, 5);
$run('index off, save: the form with 6 rules', function ($i) use ($mid) { saved(module(), $mid, 'result'); return 'x'; }, 3);
fclose($out);
