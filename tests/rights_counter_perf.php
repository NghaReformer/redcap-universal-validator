<?php
/**
 * rights_counter_perf.php - what one save, one page and one scan batch cost
 * with @UVCOUNTER when a project holds 1k, 10k, 100k or 400k numbered records
 * in 100 groups, on a real server, through the module's whole save hook.
 *
 *   dbtest.sh <engine> counter <worktree> tests/rights_counter_perf.php load 1000,10000
 *   dbtest.sh <engine> counter <worktree> tests/rights_counter_perf.php measure 1000,10000 [repeats]
 *   dbtest.sh <engine> counter <worktree> tests/rights_counter_perf.php drop 1000,10000
 *
 * Each size has a schema of its own (uv_counter_scale_<size>), so loading can
 * be done ahead and only "measure" needs a quiet machine.
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/support/rights_counter_harness.php';

use INSPIRE\UniversalValidator\Scan\Schema;
use INSPIRE\UniversalValidator\Scan\CounterStore as CS;

ini_set('memory_limit', '1G');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$cmd = isset($argv[1]) ? $argv[1] : '';
$SIZES = array_map('intval', explode(',', isset($argv[2]) ? $argv[2] : '1000'));
$REP = isset($argv[3]) ? (int) $argv[3] : 15;
$connect = function ($db = null) {
    $c = new mysqli(getenv('UV_DB_HOST'), getenv('UV_DB_USER'), getenv('UV_DB_PASS'), $db, (int) getenv('UV_DB_PORT'));
    $c->set_charset('utf8mb4');
    return $c;
};
$schemaOf = function ($n) { return (getenv('UV_DB_SCHEMA_PREFIX') ?: 'uv_counter') . '_scale_' . $n; };
const SECRET_HEX = 'abababababababababababababababababababababababababababababababab';

RC::reset();
for ($g = 1; $g <= 100; $g++) RC::$groups[$g] = 'site_' . $g;
RC::$events = [351 => ['name' => 'event_1_arm_1', 'arm' => 1, 'forms' => ['screen_form']]];
RC::$dict = [
    'record_id' => rcF('screen_form'), 'nid' => rcF('screen_form'),
    'c_all' => rcF('screen_form', '@UVCOUNTER'),
    'c_dag' => rcF('screen_form', '@UVCOUNTER={"scope":"dag","format":"{dag}-{seq:4}"}'),
    'c_key' => rcF('screen_form', '@UVCOUNTER={"key":["nid"]}'),
];
RC::$user = 'clerk'; RC::$people = ['clerk' => ['rights' => ['forms' => ['screen_form' => '130'], 'group_id' => null, 'expiration' => '']]];
/** A module of a new request that reads the real log table. */
$module = function () {
    $m = rcModule();
    $p = new ReflectionProperty(\INSPIRE\UniversalValidator\UniversalValidator::class, 'counterLogOverride'); $p->setAccessible(true); $p->setValue($m, null);
    return $m;
};

if ($cmd === 'drop') { $c = $connect(); foreach ($SIZES as $n) $c->query('DROP DATABASE IF EXISTS `' . $schemaOf($n) . '`'); echo "dropped\n"; exit; }

if ($cmd === 'load') foreach ($SIZES as $n) {
    $t = microtime(true);
    $A = $connect(); $db = $schemaOf($n);
    $A->query("DROP DATABASE IF EXISTS `$db`"); $A->query("CREATE DATABASE `$db` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"); $A->select_db($db);
    $A->query('CREATE TABLE redcap_data (project_id INT NOT NULL DEFAULT 0, event_id INT NULL, record VARCHAR(100) NULL, field_name VARCHAR(100) NULL, value TEXT NULL, instance SMALLINT NULL,
        KEY event_id_instance (event_id, instance), KEY proj_record_field (project_id, record, field_name), KEY project_field (project_id, field_name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    // the columns and the keys of REDCap's own log table that matter here
    $A->query('CREATE TABLE redcap_log_event (log_event_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, log_view_id BIGINT NULL, project_id INT NOT NULL DEFAULT 0, ts BIGINT NULL, `user` VARCHAR(255) NULL, ip VARCHAR(100) NULL,
        page VARCHAR(255) NULL, event VARCHAR(20) NULL, object_type VARCHAR(128) NULL, sql_log MEDIUMTEXT NULL, pk VARCHAR(200) NULL, event_id INT NULL, data_values MEDIUMTEXT NULL, description VARCHAR(100) NULL,
        legacy TINYINT NOT NULL DEFAULT 0, change_reason MEDIUMTEXT NULL,
        KEY description_project (description, project_id), KEY event_project (event, project_id), KEY object_type (object_type), KEY pk_project (pk, project_id), KEY project_ts_description (project_id, ts, description), KEY ts (ts), KEY user_project (`user`, project_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $A->query('CREATE TABLE redcap_projects (project_id INT PRIMARY KEY, log_event_table VARCHAR(50), data_table VARCHAR(50), double_data_entry INT NOT NULL DEFAULT 0)');
    $A->query("INSERT INTO redcap_projects VALUES (149, 'redcap_log_event', 'redcap_data', 0)");
    RC::$conn = $A;
    Schema::ensureCounterTables(new class { public function query($sql, $p = []) { return RC::run($sql, array_values($p)); } });
    // the first record is numbered by the module itself, so the counters exist as it makes them
    foreach (['record_id' => 'R1', 'nid' => 'N1', 'screen_form_complete' => '2'] as $f => $v) RC::put('R1', 351, $f, $v);
    RC::setDag('R1', 1);
    $module()->redcap_save_record(RC::PID, 'R1', 'screen_form', 351, 1, null, null, 1);
    if (RC::val('R1', 'c_dag') !== 'site_1-0001') { echo 'the first record was not numbered: ', json_encode(RC::$logs), "\n"; exit(1); }
    // the rest in bulk, in the shape the module leaves them
    $e = Schema::table('counter_entry'); $u = Schema::table('counter_unit'); $now = time() - 86400;
    $all = CS::stratumKey(SECRET_HEX, 149, 'c_all', []); $key = CS::stratumKey(SECRET_HEX, 149, 'c_key', []);
    $real = $A->query("SELECT HEX(stratum_key) k FROM $e WHERE counter_id = 'c_all'")->fetch_row()[0];
    if ($real !== strtoupper(bin2hex($all))) { echo "stratum key differs from the module's: $real\n"; exit(1); }
    $tok = $A->query('SELECT token FROM ' . Schema::table('counter_group'))->fetch_row()[0];
    $dags = []; for ($g = 1; $g <= 100; $g++) $dags[$g] = CS::stratumKey(SECRET_HEX, 149, 'c_dag', ['dag' => 'site_' . $g]);
    $A->query('SET SESSION unique_checks = 0, foreign_key_checks = 0');
    $seqIn = array_fill(1, 100, 0); $seqIn[1] = 1;
    $hex = function ($b) { return "X'" . bin2hex($b) . "'"; };
    $no = $hex(CS::NO_PART); $hAll = $hex($all); $hKey = $hex($key); $hDag = array_map($hex, $dags);
    $ts = date('YmdHis', $now);
    for ($i = 2; $i <= $n; $i += 1000) {
        $d = $en = $un = $lg = [];
        for ($k = $i; $k < $i + 1000 && $k <= $n; $k++) {
            $g = ($k - 1) % 100 + 1; $s = ++$seqIn[$g]; $lab = 'site_' . $g . '-' . sprintf('%04d', $s); $r = 'R' . $k;
            $unit = $hex(CS::unitKey(SECRET_HEX, 149, 'c_key', ['N' . $k]));
            foreach (['record_id' => $r, 'nid' => 'N' . $k, 'c_all' => $k, 'c_dag' => $lab, 'c_key' => $k, 'screen_form_complete' => '2', '__GROUPID__' => $g] as $f => $v) $d[] = "(149,351,'$r','$f','$v',NULL)";
            $common = "'assigned','save','clerk',X'0000000000000000',$now,$now";
            $en[] = "(149,'c_all','$r',0,0,$hAll,$k,$common,NULL,'$k',0)";
            $en[] = "(149,'c_dag','$r',0,0,{$hDag[$g]},$s,$common,NULL,'$lab',0)";
            $en[] = "(149,'c_key','$r',0,0,$hKey,$k,$common,$unit,'$k',0)";
            $un[] = "(149,'c_key',$no,$unit,'$r',0,0,$k,0)";
            $lg[] = "(149,$ts,'clerk','DataEntry/index.php','INSERT','redcap_data','$r',351,'record_id = \\'$r\\',\\nnid = \\'N$k\\'','Create record')";
            $lg[] = "(149,$ts,'clerk','DataEntry/index.php','UPDATE','redcap_data','$r',351,'c_all = \\'$k\\'','Update record')";
        }
        $A->query('START TRANSACTION');
        $A->query('INSERT INTO redcap_data (project_id, event_id, record, field_name, value, instance) VALUES ' . implode(',', $d));
        $A->query("INSERT INTO $e (project_id, counter_id, record, event_id, instance, stratum_key, seq, status, source, username, claim_token, claimed_at, assigned_at, unit_key, label, retired) VALUES " . implode(',', $en));
        $A->query("INSERT INTO $u (project_id, counter_id, part, unit_key, record, event_id, instance, seq, retired) VALUES " . implode(',', $un));
        $A->query('INSERT INTO redcap_log_event (project_id, ts, `user`, page, event, object_type, pk, event_id, data_values, description) VALUES ' . implode(',', $lg));
        $A->query('COMMIT');
    }
    $c = Schema::table('counter');
    $A->query("DELETE FROM $c");
    $put = ["(149,'c_all',$hAll," . ($n + 1) . ",$now)", "(149,'c_key',$hKey," . ($n + 1) . ",$now)"];
    foreach ($dags as $g => $x) $put[] = "(149,'c_dag',{$hDag[$g]}," . ($seqIn[$g] + 1) . ",$now)";
    $A->query("INSERT INTO $c (project_id, counter_id, stratum_key, next_seq, created_at) VALUES " . implode(',', $put));
    foreach (['redcap_data', 'redcap_log_event', $e, $u, $c] as $x) $A->query("ANALYZE TABLE $x")->fetch_all();
    echo "$n records loaded in ", round(microtime(true) - $t), " s\n";
}

if ($cmd === 'measure') {
    $csv = [];
    $first = true;
    foreach ($SIZES as $n) {
        $A = $connect($schemaOf($n)); RC::$conn = $A;
        if ($first) { echo 'server ', $A->server_info, ', one commit of one row: '; $A->query('CREATE TABLE IF NOT EXISTS t_c (a INT)'); $x = []; for ($i = 0; $i < 20; $i++) { $t = microtime(true); $A->query('INSERT INTO t_c VALUES (1)'); $x[] = (microtime(true) - $t) * 1000; } sort($x); echo round($x[10], 1), " ms\n"; }
        $run = function ($what, $rounds, callable $before, callable $do, $note = true) use (&$csv, $n, &$first) {
            $ms = []; $q = $g = 0; $touched = [];
            // index and row reads of this connection: the same on a busy machine as on a quiet one
            $read = function () { $n = 0; foreach (RC::run("SHOW SESSION STATUS LIKE 'Handler_read%'") as $x) $n += (int) $x[1]; return $n; };
            for ($i = 0; $i < $rounds + 1; $i++) {
                $ctx = $before($i); RC::$sql = []; RC::$reads = 0; $h0 = $read();
                $t = microtime(true); $do($ctx, $i); $d = (microtime(true) - $t) * 1000;
                if ($i === 0) continue;                 // the first one loads classes and the buffer pool
                $ms[] = $d; $q = count(RC::$sql); $g = RC::$reads; $touched[] = $read() - $h0;
            }
            sort($ms); sort($touched);
            $row = [$what, $n . ' records', round($ms[(int) (count($ms) / 2)], 1), round($ms[min(count($ms) - 1, (int) floor(count($ms) * 0.95))], 1), $q . ' + ' . $g . ' getData; rows read ' . $touched[(int) (count($touched) / 2)], 0];
            if ($note) { $csv[] = $row; echo implode(' | ', $row), "\n"; }
        };
        $fresh = 0;
        $write = function ($rec, array $vals, $gid) { foreach ($vals as $f => $v) RC::put($rec, 351, $f, $v); RC::setDag($rec, $gid); };
        $uniq = substr(md5(microtime()), 0, 6);
        $hook = function ($rec, $gid) use ($module) { $module()->redcap_save_record(RC::PID, $rec, 'screen_form', 351, $gid, null, null, 1); };
        $run('page of one form', $REP, function () { return null; }, function () use ($module) { ob_start(); $module()->redcap_data_entry_form_top(RC::PID, 'R7', 'screen_form', 351, null, 1); ob_end_clean(); });
        $run('save: a new record takes 3 numbers', $REP, function ($i) use ($write, $uniq, $n) { $r = "N$uniq$i"; $write($r, ['record_id' => $r, 'nid' => "Z$uniq$i", 'screen_form_complete' => '2'], $i % 100 + 1); return $r; }, function ($r, $i) use ($hook) { $hook($r, $i % 100 + 1); });
        $run('save: a person counted before (repeat)', $REP, function ($i) use ($write, $uniq) { $r = "K$uniq$i"; $write($r, ['record_id' => $r, 'nid' => 'N5', 'screen_form_complete' => '2'], 3); return $r; }, function ($r) use ($hook) { $hook($r, 3); });
        $run('save: a numbered record, nothing to do', $REP, function ($i) { return 'R' . ($i * 7 + 3); }, function ($r) use ($hook) { $hook($r, 1); });
        $run('save: 3 blank fields written back (reads the log)', $REP, function ($i) { $r = 'R' . ($i * 11 + 9); foreach (['c_all', 'c_dag', 'c_key'] as $f) RC::put($r, 351, $f, ''); return $r; }, function ($r) use ($hook) { $hook($r, 1); });
        // a counter made on a field that already holds every number: the first save reads them all
        $def = Schema::table('counter_def'); $ent = Schema::table('counter_entry'); $cnt = Schema::table('counter');
        $dict = RC::$dict;
        RC::$dict = ['record_id' => $dict['record_id'], 'nid' => $dict['nid'], 'old' => rcF('screen_form', '@UVCOUNTER')];
        $A->query("INSERT INTO redcap_data (project_id, event_id, record, field_name, value, instance) SELECT project_id, event_id, record, 'old', value, instance FROM redcap_data WHERE project_id = 149 AND field_name = 'c_all'");
        $run('first save ever of a counter whose field holds a number in every record', min(5, $REP), function ($i) use ($A, $def, $ent, $cnt, $write, $uniq) {
            foreach ([$def, $ent, $cnt] as $t) $A->query("DELETE FROM $t WHERE counter_id = 'old'");
            $r = "O$uniq$i"; $write($r, ['record_id' => $r, 'nid' => 'x', 'screen_form_complete' => '2'], 1); return $r; }, function ($r) use ($hook) { $hook($r, 1); });
        foreach ([$def, $ent, $cnt] as $t) $A->query("DELETE FROM $t WHERE counter_id = 'old'");
        $A->query("DELETE FROM redcap_data WHERE field_name = 'old'");
        RC::$dict = $dict;
        // what a scan adds for one batch of 200 records
        $run('scan: the ledger of 200 records, 3 counters', $REP, function ($i) use ($module, $n) { $ids = []; for ($k = 0; $k < 200; $k++) $ids[] = 'R' . (($i * 200 + $k) % $n + 1); $m = $module(); $rules = rcCall($m, 'getRules', [RC::PID]); return [$m, $rules, $ids]; }, function ($c) { rcCall($c[0], 'expectCounterEntries', [RC::PID, $c[1], $c[2]]); });
        // tidy, so that a second run starts from the same rows
        foreach (["N$uniq%", "K$uniq%", "O$uniq%"] as $like) { $A->query("DELETE FROM redcap_data WHERE project_id = 149 AND record LIKE '$like'"); $A->query("DELETE FROM $ent WHERE project_id = 149 AND record LIKE '$like'"); }
        $first = false;
    }
    echo "\nCSV\n"; foreach ($csv as $r) echo '"', implode('","', $r), "\"\n";
    // the plans of the statements that grow with the project
    foreach (['SELECT DISTINCT value FROM redcap_data WHERE project_id = 149 AND field_name = \'c_all\'',
        'SELECT record FROM ' . Schema::table('counter_entry') . " WHERE project_id = 149 AND counter_id = 'c_all' AND stratum_key = X'00' AND label = '5'"] as $sql) {
        foreach ($A->query('EXPLAIN ' . $sql)->fetch_all(MYSQLI_ASSOC) as $x) echo 'plan: ', $x['key'], ' rows ', $x['rows'], ' ', $x['Extra'], '  ', substr($sql, 0, 90), "\n";
    }
}
