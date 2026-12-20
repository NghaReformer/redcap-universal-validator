<?php
/**
 * rights_writeonce_db_php.php - the cost of @UVWRITEONCE's log reader and role reader on a real server.
 * Run with dbtest.sh: it makes a schema of its own and drops it.
 * Prints "PERF,what,size,ms_median,ms_p95,queries,bytes,state,plan,rows read by the server" lines. The rows the
 * server reads (its Handler_read counters) do not depend on how busy the computer is; the times do.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('memory_limit', '2G');
require_once __DIR__ . '/mysql/support/bootstrap.php';
require_once __DIR__ . '/mysql/support/fixture.php';
foreach (['ValueHistory', 'ExactDecimal', 'Logic', 'RoleBook', 'Faults'] as $c) require_once __DIR__ . '/../php/' . $c . '.php';
use INSPIRE\UniversalValidator\ValueHistory;
use INSPIRE\UniversalValidator\RoleBook;
use INSPIRE\UniversalValidator\Logic;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$A = uv_connect(getenv('UV_DB_HOST'), getenv('UV_DB_USER'), getenv('UV_DB_PASS'), getenv('UV_DB_NAME'), (int) getenv('UV_DB_PORT'));
$s = uv_resolve_schema($A, getenv('UV_DB_NAME'));
$A->select_db($s['name']);
register_shutdown_function(function () use ($A, $s) { if ($s['created']) $A->query('DROP DATABASE IF EXISTS `' . $s['name'] . '`'); });
echo 'server: ' . $A->server_info . "\n";
uv_redcap_schema($A);
$PID = 900;
uv_redcap_project($A, $PID, 'redcap_log_event4');
// REDCap's columns and its indexes on redcap_log_event (install.sql), pk the one that names the record
$A->query("CREATE TABLE redcap_log_event4 (log_event_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, project_id INT NOT NULL DEFAULT 0, ts BIGINT NULL,
    `user` VARCHAR(255) NULL, ip VARCHAR(100) NULL, page VARCHAR(255) NULL, event VARCHAR(32) NULL, object_type VARCHAR(128) NULL, sql_log MEDIUMTEXT NULL,
    pk VARCHAR(200) NULL, event_id INT NULL, data_values MEDIUMTEXT NULL, description TEXT NULL, legacy INT NOT NULL DEFAULT 0, change_reason TEXT NULL,
    KEY description_project (description(190), project_id), KEY event_project (event, project_id), KEY object_type (object_type),
    KEY page_project (page(191), project_id), KEY pk (pk(191)), KEY ts (ts), KEY `user` (`user`(191)), KEY user_project (project_id, `user`(191)))
    ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$A->query('CREATE TABLE seq (n INT PRIMARY KEY)');
$A->query('INSERT INTO seq VALUES ' . implode(',', array_map(function ($i) { return "($i)"; }, range(0, 999))));
$quick = in_array('quick', $argv, true);   // counts only: one run each, smaller tables
$utc = new \DateTimeZone('UTC');
$FIELDS = array_map(function ($i) { return 'w' . $i; }, range(1, 200));
$order = array_flip(array_merge(['record_id'], $FIELDS, ['free']));
$free = array_fill_keys(array_merge($FIELDS, ['record_id', 'free']), true);
$opts = ['order' => $order, 'freeText' => $free, 'recordIdField' => 'record_id', 'multiArm' => false];

/** $rows log rows of one record of project $pid, $width fields in the first, one changed field in the rest. */
$record = function ($pid, $pk, $rows, $width) use ($A, $FIELDS) {
    $first = "record_id = '$pk'"; for ($i = 0; $i < $width; $i++) $first .= ",\n" . $FIELDS[$i] . " = 'v'";
    $st = $A->prepare('INSERT INTO redcap_log_event4 (project_id, ts, `user`, page, event, object_type, pk, event_id, data_values, description, sql_log) VALUES (?, 20260101080000, ?, ?, ?, ?, ?, 41, ?, ?, ?)');
    $u = 'ann'; $pg = 'DataEntry/index.php'; $ev = 'INSERT'; $ot = 'redcap_data'; $d = 'Create record'; $sq = str_repeat('insert into redcap_data ', 20);
    $st->bind_param('issssssss', $pid, $u, $pg, $ev, $ot, $pk, $first, $d, $sq); $st->execute();
    for ($left = $rows - 1; $left > 0; $left -= 1000) {
        $A->query("INSERT INTO redcap_log_event4 (project_id, ts, `user`, page, event, object_type, pk, event_id, data_values, description, sql_log)
            SELECT $pid, 20260102080000 + n, 'ann', 'DataEntry/index.php', 'UPDATE', 'redcap_data', '" . $A->real_escape_string($pk) . "', 41, CONCAT('free = ''', n, REPEAT('t', 150), ''''), 'Update record', REPEAT('update redcap_data ', 15)
            FROM seq WHERE n < " . min(1000, $left) . ' ORDER BY n');
    }
};
class CountingDb implements INSPIRE\UniversalValidator\Scan\ScanDb {
    public $n = 0; private $d; public $last = [];
    public function __construct($d) { $this->d = $d; }
    public function select($s, array $p = []) { $this->n++; $this->last[] = [$s, $p]; return $this->d->select($s, $p); }
    public function exec($s, array $p = []) { return $this->d->exec($s, $p); }
    public function execNoCount($s, array $p = []) { return $this->d->execNoCount($s, $p); }
    public function affected() { return $this->d->affected(); }
    public function begin() {} public function commit() {} public function rollback() {}
}
/** Time one full judgement of $k write-once fields of one record, a fresh reader each time. */
$time = function ($what, $size, $pk, $k, $runs = 7) use ($A, $PID, $FIELDS, $utc, $opts, $quick) {
    if ($quick) $runs = 1;
    $ms = []; $q = 0; $state = ''; $mem = 0;
    for ($i = 0; $i < $runs; $i++) {
        $db = new CountingDb(new MysqliDb($A));
        $fields = array_slice($FIELDS, 0, $k);
        $m0 = memory_get_usage(); memory_reset_peak_usage();
        $t = hrtime(true);
        $h = ValueHistory::forProject($db, $PID, $fields, $utc, $utc, $opts);
        foreach ($fields as $f) {
            $r = $h->saves($pk, 41, 1, $f);
            $state = $r['state'];
            if ($state === 'read') $v = Logic::writeOnceVerdict($r['saves'], 'v', function () { return false; }, function () { return false; });
        }
        $ms[] = (hrtime(true) - $t) / 1e6;
        $q = $db->n; $mem = memory_get_peak_usage() - $m0;
        if ($i === 2 && end($ms) > 8000) break;
    }
    sort($ms);
    $steps = function () use ($A) { $n = 0; $r = $A->query("SHOW SESSION STATUS LIKE 'Handler_read%'"); while ($x = $r->fetch_row()) $n += (int) $x[1]; return $n; };
    $s0 = $steps(); $own = $steps() - $s0;   // what the counter itself reads
    $s0 = $steps();
    $h = ValueHistory::forProject(new MysqliDb($A), $PID, array_slice($FIELDS, 0, $k), $utc, $utc, $opts);
    foreach (array_slice($FIELDS, 0, $k) as $f) $h->saves($pk, 41, 1, $f);
    $read = $steps() - $s0 - $own;
    $plan = '';
    foreach ($db->last as $l) if (strpos($l[0], 'data_values LIKE') !== false) { $plan = uv_explain_key($A, $l[0], $l[1]) . '/' . json_encode(uv_explain_rows($A, $l[0], $l[1])); break; }
    printf("PERF,%s,%s,%.1f,%.1f,%d,%d,%s,%s,%d\n", $what, $size, $ms[(int) (count($ms) / 2)], $ms[count($ms) - 1], $q, $mem, $state, is_array($plan) ? json_encode($plan) : $plan, $read);
};

// 1) the record's own history
foreach ([10, 100, 1000, 5000, 5001, 10000, 20001] as $n) { $record($PID, "own-$n", $n, 200); }
$A->query('ANALYZE TABLE redcap_log_event4');
foreach ([10, 100, 1000, 5000, 5001, 10000, 20001] as $n) $time('history of one record, 200 locked fields', "$n log rows of the record", "own-$n", 200);
foreach ([1, 20, 200] as $k) $time('locked fields on one form, record of 1000 log rows', "$k fields", 'own-1000', $k);
// 2) the project's size
foreach ($quick ? [10000, 50000] : [10000, 100000, 400000] as $total) {
    $have = (int) $A->query("SELECT COUNT(*) FROM redcap_log_event4 WHERE pk LIKE 'p%'")->fetch_row()[0];
    for (; $have < $total; $have += 10000) {
        $A->query("INSERT INTO redcap_log_event4 (project_id, ts, `user`, page, event, object_type, pk, event_id, data_values, description, sql_log)
            SELECT $PID, 20260102080000, 'ann', 'DataEntry/index.php', 'INSERT', 'redcap_data', CONCAT('p', $have + a.n * 10 + b.n), 41, CONCAT('record_id = ''p', $have + a.n * 10 + b.n, ''',\\nw1 = ''v'''), 'Create record', REPEAT('x', 100)
            FROM seq a JOIN seq b ON b.n < 10");
    }
    $A->query('ANALYZE TABLE redcap_log_event4');
    $time('size of the project, record of 100 log rows, 20 locked fields', "$total records", 'own-100', 20);
}
// 3) the same record name in other projects of the same log table ("1" in every project)
$record($PID, '1', 20, 20);
$projects = 0;
foreach ($quick ? [100, 1000] : [100, 1000, 5000] as $want) {
    for (; $projects < $want; $projects += 100) {
        $A->query("INSERT INTO redcap_log_event4 (project_id, ts, `user`, page, event, object_type, pk, event_id, data_values, description, sql_log)
            SELECT 10000 + $projects + a.n, 20260102080000, 'bob', 'DataEntry/index.php', 'UPDATE', 'redcap_data', '1', 41, CONCAT('free = ''', b.n, REPEAT('t', 150), ''''), 'Update record', REPEAT('update redcap_data ', 15)
            FROM seq a JOIN seq b ON b.n < 100 WHERE a.n < 100");
    }
    $A->query('ANALYZE TABLE redcap_log_event4');
    $time('record "1" of this project (20 log rows), other projects of the log table hold a record "1" with 100 rows each', "$want other projects", '1', 20, 5);
}
// 4) roles
$A->query('CREATE TABLE redcap_user_roles (role_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, project_id INT NULL, role_name TEXT NULL, unique_role_name VARCHAR(50) NULL, KEY project_id (project_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$A->query('CREATE TABLE redcap_user_rights (project_id INT NOT NULL, username VARCHAR(191) NOT NULL, expiration DATE NULL, role_id INT NULL, PRIMARY KEY (project_id, username)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$A->query('CREATE TABLE redcap_user_information (ui_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, username VARCHAR(191) NULL, user_suspended_time DATETIME NULL, UNIQUE KEY (username)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$A->query("INSERT INTO redcap_user_roles (project_id, role_name, unique_role_name) SELECT $PID, CONCAT('Role ', n), CONCAT('U-', n) FROM seq WHERE n < 100");
foreach ([10, 100, 1000] as $n) {
    $A->query('DELETE FROM redcap_user_rights'); $A->query('DELETE FROM redcap_user_information');
    $A->query("INSERT INTO redcap_user_rights SELECT $PID, CONCAT('user', n), NULL, 1 + n % 100 FROM seq WHERE n < $n");
    $A->query("INSERT INTO redcap_user_information (username) SELECT CONCAT('user', n) FROM seq WHERE n < $n");
    $ms = []; for ($i = 0; $i < 11; $i++) { $t = hrtime(true); RoleBook::read(new MysqliDb($A), $PID, '2026-12-12'); $ms[] = (hrtime(true) - $t) / 1e6; } sort($ms);
    printf("PERF,%s,%s,%.1f,%.1f,%d,%d\n", 'roles of the project', "$n users with a role", $ms[5], $ms[10], 2, 0);
}
