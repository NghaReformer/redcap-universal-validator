<?php
/**
 * rights_exists_fixes_db.php - what the fixes of the 2026-12-12 test of @UVEXISTS ask of a database server.
 *
 *   - which locks REDCap's own tables hold for a record, and what a save then writes (EXISTS-5);
 *   - a lookup over more records than it reads (EXISTS-11), with the value index and without;
 *   - the scan of a project whose copied fields an import left behind (EXISTS-8), and what it costs.
 *
 *   bash reports/tag-tests-2026-12-12/dbtest.sh my80 exists <worktree> tests/rights_exists_fixes_db.php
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
ob_start();
require __DIR__ . '/rights_exists_world.php';
@session_start();
ob_end_flush();
ob_implicit_flush(true);
ini_set('memory_limit', '1G');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$c = new mysqli(getenv('UV_DB_HOST'), getenv('UV_DB_USER'), getenv('UV_DB_PASS'), getenv('UV_DB_NAME'), (int) getenv('UV_DB_PORT'));
$c->set_charset('utf8mb4');
try { $c->query('SET SESSION sql_log_bin = 0'); } catch (\Throwable $e) { }
$schema = getenv('UV_DB_SCHEMA_PREFIX') . '_fixes' . getmypid() . '_' . bin2hex(random_bytes(2));
$c->query("CREATE DATABASE `$schema` DEFAULT CHARACTER SET utf8mb4 DEFAULT COLLATE utf8mb4_unicode_ci");
$c->select_db($schema);
register_shutdown_function(function () use ($c, $schema) { $c->query("DROP DATABASE IF EXISTS `$schema`"); echo "dropped $schema\n"; });
echo 'server ' . $c->server_info . "\n";
$engine = preg_replace('/^uvtag-/', '', getenv('UV_DB_HOST'));
$pass = $fail = 0;
function t($case, $person, $surface, $want, $got) {
    global $pass, $fail, $engine;
    $e = is_string($want) ? $want : json_encode($want, JSON_UNESCAPED_UNICODE);
    $a = is_string($got) ? $got : json_encode($got, JSON_UNESCAPED_UNICODE);
    $ok = $e === $a;
    $ok ? $pass++ : $fail++;
    if (!$ok) echo "FAIL [$person $surface] $case\n     expected $e\n     got      $a\n";
    echo 'ROW,', json_encode([$case . " ($engine)", $person, $surface, $e, $a, $ok ? 'pass' : 'fail', 'tests/rights_exists_fixes_db.php'], JSON_UNESCAPED_UNICODE), "\n";
}
function say($a) { return ($a['state'] ?? ('error: ' . ($a['error'] ?? '?'))) . (isset($a['why']) ? ': ' . $a['why'] : ''); }
$all = ['enrol' => '1', 'private' => '1', 'result' => '1', 'result2' => '1', 'lab' => '1'];
$clerk = ['forms' => $all, 'group_id' => null, 'expiration' => '', 'data_export_tool' => '1', 'forms_export' => $all, 'design' => '1'];
$cron = function () { for ($i = 0; $i < 6; $i++) $s = W::module()->uvLookupIndexCron(); return $s; };

// ---- 1) locks ----------------------------------------------------------------
W::reset();
W::useDb($c);
$lockTables = function ($charset, $collate) use ($c) {
    foreach (['redcap_locking_data', 'redcap_locking_records', 'redcap_events_metadata'] as $x) $c->query("DROP TABLE IF EXISTS $x");
    $o = "ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collate";
    $c->query("CREATE TABLE redcap_locking_data (ld_id INT AUTO_INCREMENT PRIMARY KEY, project_id INT NULL, record VARCHAR(100) NULL, event_id INT NULL, form_name VARCHAR(100) NULL,
        instance SMALLINT NOT NULL DEFAULT 1, username VARCHAR(100) NULL, `timestamp` DATETIME NULL, UNIQUE KEY proj_rec_event_form_instance (project_id, record, event_id, form_name, instance)) $o");
    $c->query("CREATE TABLE redcap_locking_records (lr_id INT AUTO_INCREMENT PRIMARY KEY, project_id INT NULL, record VARCHAR(100) NULL, arm_id INT NULL, username VARCHAR(100) NULL,
        `timestamp` DATETIME NULL, UNIQUE KEY arm_id_record (arm_id, record), KEY project_record (project_id, record)) $o");
    $c->query("CREATE TABLE redcap_events_metadata (event_id INT PRIMARY KEY, arm_id INT NOT NULL, KEY arm_id (arm_id)) $o");
    $c->query('INSERT INTO redcap_events_metadata VALUES (351, 1), (352, 2)');
};
$lockStudy = function ($rec) use ($clerk) {
    W::$index = 'off';
    W::$p = [149 => project(['record_id' => fld('enrol'), 'spec' => fld('enrol'), 'dob' => fld('enrol', '', 'date_ymd'), 'sex' => fld('enrol', '', '', 'radio', '1, M | 2, F'),
        'r_sex' => fld('lab', '', '', 'radio', '1, M | 2, F'),
        'a' => fld('result', '@UVEXISTS={"in":"[spec]","match":{"sex":"[r_sex]"},"return":{"dob":"[got_a]"}}'), 'got_a' => fld('result', '@READONLY', 'date_ymd'),
        'b' => fld('result2', '@UVEXISTS={"in":"[spec]","match":{"sex":"[r_sex]"},"return":{"dob":"[got_b]"}}'), 'got_b' => fld('result2', '@READONLY', 'date_ymd')])];
    W::$rights[149] = ['clerk' => $clerk];
    W::$user = 'clerk';
    W::$db->query('DELETE FROM redcap_data');
    W::$db->query('DELETE FROM redcap_projects');
    W::$db->query('DELETE FROM redcap_metadata');
    W::addProject(149);
    W::put(149, 'src', 351, ['record_id' => 'src', 'spec' => 'S-2', 'dob' => '1992-02-02', 'sex' => '2']);
    W::put(149, $rec, 351, ['record_id' => $rec, 'a' => 'S-2', 'got_a' => 'old', 'b' => 'S-2', 'got_b' => 'old', 'r_sex' => '2']);
    W::forget();
};
$at = '2026-01-01 00:00:00';
$new = '1992-02-02';
W::$realLocks = true;
foreach ([['utf8mb4', 'utf8mb4_unicode_ci'], ['latin1', 'latin1_swedish_ci'], ['utf8', 'utf8_unicode_ci']] as list($cs, $co)) {
    foreach (['1', '010', "O'N 1", 'É-1', 'a"b\\c'] as $rec) {
        $q = $c->real_escape_string($rec);
        foreach ([
            ['nothing is locked', [], [], [$new, $new]],
            ['one form is locked', ["(149, '$q', 351, 'result', 1)"], [], ['old', $new]],
            ['both forms are locked', ["(149, '$q', 351, 'result', 1)", "(149, '$q', 351, 'result2', 1)"], [], ['old', 'old']],
            ['another instance, event, project and record are locked', ["(149, '$q', 351, 'result', 2)", "(149, '$q', 352, 'result', 1)", "(150, '$q', 351, 'result', 1)", "(149, 'src', 351, 'result', 1)"], [], [$new, $new]],
            ['the record is locked in this arm', [], ["(149, '$q', 1)"], ['old', 'old']],
            ['the record is locked in another arm', [], ["(149, '$q', 2)"], [$new, $new]],
        ] as list($n, $forms, $recs, $want)) {
            $lockTables($cs, $co);
            $lockStudy($rec);
            foreach ($forms as $f) $c->query("INSERT INTO redcap_locking_data (project_id, record, event_id, form_name, instance) VALUES $f");
            foreach ($recs as $r) $c->query("INSERT INTO redcap_locking_records (project_id, record, arm_id) VALUES $r");
            // What REDCap itself would refuse, told to the stand-in for saveData.
            W::$locked = $want[0] === 'old' && $forms ? array_merge(["149|$rec|351|result|1"], $want[1] === 'old' ? ["149|$rec|351|result2|1"] : []) : [];
            W::save($rec, 'lab', ['r_sex' => '2']);
            t("lock tables in $co, record $rec: $n", 'P14', 'save', $want + [2 => $want === ['old', 'old'] ? 0 : 1], [W::val(149, $rec, 351, 'got_a'), W::val(149, $rec, 351, 'got_b'), count(W::$saves)]);
        }
    }
}
W::$locked = [];
// Without the tables of arms: a lock of the record counts for every event.
$lockTables('utf8mb4', 'utf8mb4_unicode_ci');
$lockStudy('1');
$c->query('DROP TABLE redcap_events_metadata');
$c->query("INSERT INTO redcap_locking_records (project_id, record, arm_id) VALUES (149, '1', 2)");
W::save('1', 'lab', ['r_sex' => '2']);
t('lock: the arms cannot be read, so a locked record is locked in every event', 'P14', 'save', ['old', 'old', 0], [W::val(149, '1', 351, 'got_a'), W::val(149, '1', 351, 'got_b'), count(W::$saves)]);
// 200,000 locks in the project: the answer comes from a key.
$lockTables('utf8mb4', 'utf8mb4_unicode_ci');
$lockStudy('1');
$c->query('CREATE TABLE seq (n INT PRIMARY KEY) ENGINE=InnoDB');
$c->query('INSERT INTO seq VALUES (1)');
for ($n = 1; $n < 200000; $n *= 2) $c->query("INSERT INTO seq SELECT n + $n FROM seq");
$c->query("INSERT INTO redcap_locking_data (project_id, record, event_id, form_name, instance) SELECT 149, CONCAT('L', n), 351, 'result', 1 FROM seq WHERE n <= 200000");
$c->query("INSERT INTO redcap_locking_records (project_id, record, arm_id) SELECT 149, CONCAT('L', n), 1 FROM seq WHERE n <= 200000");
$c->query('ANALYZE TABLE redcap_locking_data, redcap_locking_records')->fetch_all();
$read = new ReflectionMethod(\INSPIRE\UniversalValidator\UniversalValidator::class, 'entryLocks');
$read->setAccessible(true);
$ms = [];
for ($i = 1; $i <= 20; $i++) { $m = W::module(); $s = microtime(true); $l = $read->invoke($m, 149, 'L' . $i); $ms[] = (microtime(true) - $s) * 1000; }
sort($ms);
t('lock: 200,000 locks in the project, the two of one record are found', 'P14', 'save', [['351|result|1'], ['351']], [array_keys($l['forms']), array_map('strval', array_keys($l['events']))]);
printf("PERF,locks of one record among 400000,200000,%.2f,%.2f,2,0,\n", $ms[10], $ms[18]);
foreach (["SELECT event_id, form_name, instance FROM redcap_locking_data WHERE project_id = 149 AND record = 'L7'",
          "SELECT e.event_id FROM redcap_locking_records l JOIN redcap_events_metadata e ON e.arm_id = l.arm_id WHERE l.project_id = 149 AND l.record = 'L7'"] as $sql) {
    $rows = 1;
    foreach ($c->query("EXPLAIN $sql")->fetch_all(MYSQLI_ASSOC) as $x) $rows *= max(1, (int) $x['rows']);
    t('lock: the server reads a few rows, not the table', 'P14', 'save', true, $rows <= 4);
}
W::$realLocks = false;

// ---- 2) more records hold the value than one lookup reads ---------------------
$holders = function ($n, $passing) use ($c, $clerk) {
    W::reset();
    W::useDb($c);
    W::$logRows = false;
    W::$p = [149 => project(['record_id' => fld('enrol'), 'clinic' => fld('enrol'), 'hiv' => fld('private', '', '', 'radio', '1, P | 2, N'),
        'w' => fld('result', '@UVEXISTS={"in":"[clinic]","where":"[hiv]=\'9\'"}')])];
    W::$rights[149] = ['clerk' => $clerk];
    W::$user = 'clerk';
    W::addProject(149);
    $c->query("INSERT INTO redcap_data SELECT 149, 351, CAST(n AS CHAR), 'record_id', CAST(n AS CHAR), NULL FROM seq WHERE n <= $n");
    $c->query("INSERT INTO redcap_data SELECT 149, 351, CAST(n AS CHAR), 'clinic', 'C1', NULL FROM seq WHERE n <= $n");
    $c->query("INSERT INTO redcap_data SELECT 149, 351, CAST(n AS CHAR), 'hiv', IF(n = $passing, '9', '1'), NULL FROM seq WHERE n <= $n");
    $c->query("INSERT INTO redcap_log_event (project_id, ts, user, event, object_type, pk, event_id, data_values, description) SELECT 149, 20260101000000, 'x', 'INSERT', 'redcap_data', CAST(n AS CHAR), 351, 'x', 'Create record' FROM seq WHERE n <= $n");
    W::put(149, 'mine', 351, ['record_id' => 'mine']);
};
$many = 'unknown: too many records hold this value to read them all for one answer';
foreach (['with the index', 'index turned off'] as $how) {
    foreach ([[1900, 0, 'not-found'], [1900, 1500, 'found'], [5000, 0, $many], [5000, 150, 'found'], [20000, 0, $many]] as list($n, $passing, $want)) {
        $holders($n, $passing);
        W::$index = 'real';
        if ($how === 'with the index') $cron(); else W::$system['lookup-index-system-off'] = '1';
        W::forget();
        $_SESSION = [];
        $s = microtime(true);
        $got = say(W::ask('w', ['w' => 'C1'], 'mine', 'result'));
        $took = (microtime(true) - $s) * 1000;
        $reads = 0;
        foreach (W::$reads as $q) $reads += count($q['records'] ?? []);
        t("many holders, $how: $n records hold the value, " . ($passing ? "number $passing passes \"where\"" : 'none passes "where"'), 'P5', 'ajax', $want, $got);
        t("many holders, $how: $n records hold the value: at most 2,000 are read", 'P5', 'ajax', true, $reads <= 2000);
        // the index, the confirmation of 2,001 to 2,500 records and no more: 51 statements for 20,000 until 2026-12-14
        t("many holders, $how: $n records hold the value: few statements", 'P5', 'ajax', true, W::$queries <= 18);
        printf("PERF,a value %d records hold (%s),%d,%.0f,%.0f,%d,0,records read %d\n", $n, $how, $n, $took, $took, W::$queries, $reads);
    }
}

// ---- 3) the scan compares what an import left behind ---------------------------
foreach ([1000, 5000] as $N) {
    foreach (['with the index', 'index turned off'] as $how) {
        W::reset();
        W::useDb($c);
        W::$logRows = false;
        W::$p = [149 => project(['record_id' => fld('enrol'), 'spec' => fld('enrol'), 'dob' => fld('enrol', '', 'date_ymd'),
            'r' => fld('result', '@UVEXISTS={"in":"[spec]","return":{"dob":"[got]"}}'), 'got' => fld('result', '@READONLY', 'date_ymd')])];
        W::$rights[149] = ['designer' => $clerk];
        W::$user = 'designer';
        W::addProject(149);
        // Each record copies from the next one; every tenth holds the date of another.
        foreach (['record_id' => 'CAST(n AS CHAR)', 'spec' => "CONCAT('SP-', n)", 'dob' => "DATE_ADD('1980-01-01', INTERVAL n DAY)", 'r' => "CONCAT('SP-', 1 + n % $N)",
                  'got' => "DATE_ADD('1980-01-01', INTERVAL IF(n % 10 = 0, 9999, 1 + n % $N) DAY)"] as $f => $e) {
            $c->query("INSERT INTO redcap_data SELECT 149, 351, CAST(n AS CHAR), '$f', $e, NULL FROM seq WHERE n <= $N");
        }
        $c->query("INSERT INTO redcap_log_event (project_id, ts, user, event, object_type, pk, event_id, data_values, description) SELECT 149, 20260101000000, 'x', 'INSERT', 'redcap_data', CAST(n AS CHAR), 351, 'x', 'Create record' FROM seq WHERE n <= $N");
        W::$index = 'real';
        if ($how === 'with the index') $cron(); else W::$system['lookup-index-system-off'] = '1';
        foreach ([false, true] as $alone) {
            if ($alone && $N > 1000) continue;
            W::forget();
            $s = microtime(true);
            $r = W::scan($alone ? ['noPrepare' => true] : []);
            $took = (microtime(true) - $s) * 1000;
            $found = isset($r['found']) ? $r['found'] : [json_encode($r)];
            $want = [];
            for ($i = 10; $i <= $N; $i += 10) $want[] = $i . ' got returned-stale';
            sort($found); sort($want);
            t("scan, $how, " . ($alone ? 'one read a record' : 'one read a batch') . ": $N records, a tenth hold another date than their specimen", 'P17', 'scan', [count($want), true], [count($found), $found === $want]);
            // 5 statements a value until 2026-12-14: 25,013 for 5,000 records with the index, 59 without it.
            if (!$alone) t("scan, $how: $N records: the index is asked once for a batch, not once for a value", 'P17', 'scan', true, W::$queries < $N / 10);
            printf("PERF,scan of copied fields (%s; %s),%d,%.0f,%.0f,%d,0,exports %d; peak %d MB\n", $how, $alone ? 'one read a record' : 'one read a batch', $N, $took, $took, W::$queries, count(W::$reads), memory_get_peak_usage(true) / 1048576);
        }
    }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
