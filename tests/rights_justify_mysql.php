<?php
/**
 * rights_justify_mysql.php: what @UVJUSTIFY's stale check costs, and answers,
 * on a real server: the log of one record read through ValueHistory.
 *
 *   bash dbtest.sh my80 justify <worktree> tests/rights_justify_mysql.php [out.csv]
 *
 * Needs UV_DB_* and UV_DB_SCHEMA_PREFIX, as tests/mysql/run.php does. The log
 * table has the indexes REDCap's install.sql gives redcap_log_event.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/mysql/support/bootstrap.php';
require_once __DIR__ . '/mysql/support/fixture.php';
require_once __DIR__ . '/../php/ValueHistory.php';

use INSPIRE\UniversalValidator\ValueHistory;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$A = uv_connect(getenv('UV_DB_HOST'), getenv('UV_DB_USER'), getenv('UV_DB_PASS'), getenv('UV_DB_NAME'), (int) getenv('UV_DB_PORT'));
$schema = uv_resolve_schema($A, getenv('UV_DB_NAME'));
$A->select_db($schema['name']);
echo 'server: ' . $A->server_info . ', schema: ' . $schema['name'] . "\n";
$csv = isset($argv[1]) ? fopen($argv[1], 'w') : null;
$perf = function ($what, $size, array $ms, $queries, $bytes) use ($csv) {
    sort($ms);
    $med = $ms[(int) floor(count($ms) / 2)];
    $p95 = $ms[min(count($ms) - 1, (int) floor(count($ms) * 0.95))];
    printf("%-62s %8s  median %8.1f ms  p95 %8.1f ms  %4s queries  %9s bytes\n", $what, $size, $med, $p95, $queries, $bytes);
    if ($csv) fputcsv($csv, [$what, $size, round($med, 1), round($p95, 1), $queries, $bytes], ',', '"', '');
};

/** Counts the statements and the bytes they hand back. */
final class CountingDb implements INSPIRE\UniversalValidator\Scan\ScanDb
{
    public $n = 0, $bytes = 0;
    private $in;
    public function __construct($in) { $this->in = $in; }
    public function select($sql, array $p = []) {
        $this->n++;
        $r = $this->in->select($sql, $p);
        foreach (is_array($r) ? $r : [] as $row) foreach ($row as $c) $this->bytes += strlen((string) $c);
        return $r;
    }
    public function exec($sql, array $p = []) { return $this->in->exec($sql, $p); }
    public function execNoCount($sql, array $p = []) { return $this->in->execNoCount($sql, $p); }
    public function affected() { return $this->in->affected(); }
    public function begin() { $this->in->begin(); }
    public function commit() { $this->in->commit(); }
    public function rollback() { $this->in->rollback(); }
}

$PID = 730;
$A->query('DROP TABLE IF EXISTS redcap_log_event4, redcap_projects');
$A->query('CREATE TABLE redcap_projects (project_id INT PRIMARY KEY, log_event_table VARCHAR(30), data_table VARCHAR(30))');
$A->query("INSERT INTO redcap_projects VALUES ($PID, 'redcap_log_event4', 'redcap_data')");
$A->query("CREATE TABLE redcap_log_event4 (log_event_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL DEFAULT 0, ts BIGINT NULL, `user` VARCHAR(255) NULL, ip VARCHAR(100) NULL, page VARCHAR(255) NULL,
    event ENUM('UPDATE','INSERT','DELETE','SELECT','ERROR','LOGIN','LOGOUT','OTHER','DATA_EXPORT','DOC_UPLOAD','DOC_DELETE','MANAGE','LOCK_RECORD','ESIGNATURE') NULL,
    object_type VARCHAR(128) NULL, sql_log MEDIUMTEXT NULL, pk VARCHAR(200) NULL, event_id INT NULL, data_values MEDIUMTEXT NULL, description MEDIUMTEXT NULL,
    legacy INT NOT NULL DEFAULT 0, change_reason MEDIUMTEXT NULL,
    KEY description_project (description(190), project_id), KEY event_project (event, project_id), KEY object_type (object_type), KEY pk (pk(191)), KEY ts (ts),
    KEY `user` (`user`(191)), KEY user_project (project_id, `user`(191))) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$fill = str_repeat('lorem ipsum dolor ', 22);
$batch = [];
$flush = function () use (&$batch, $A) {
    if (!$batch) return;
    $A->query('INSERT INTO redcap_log_event4 (project_id, ts, `user`, event, object_type, pk, event_id, data_values, description, sql_log) VALUES ' . implode(',', $batch));
    $batch = [];
};
$ts = 20260101000000;
$row = function ($pid, $pk, $dv, $event = 'UPDATE', $descr = 'Update record') use (&$batch, &$ts, $flush, $A, $fill) {
    $ts++;
    $batch[] = "($pid, $ts, 'nurse', '$event', 'redcap_data', '$pk', 41, '" . $A->real_escape_string($dv) . "', '$descr', 'UPDATE redcap_data SET " . substr($fill, 0, 200) . "')";
    if (count($batch) >= 500) $flush();
};
$A->query('SET autocommit = 0');
/** A record whose reason was saved with its first value and whose value was changed alone in its last save: stale. */
$record = function ($pk, $n, $pid = null) use ($row, $PID, $fill) {
    $pid = $pid ?: $PID;
    $row($pid, $pk, "wt = '30',\nwt_why = 'child, not adult',\nvisit_complete = '0',\nrecord_id = '$pk'", 'INSERT', 'Create record');
    for ($i = 2; $i < $n; $i++) $row($pid, $pk, "note = '$i $fill',\nscore = '$i',\nvisit_complete = '0'");
    $row($pid, $pk, "wt = '20'");
};
$SIZES = [10, 100, 1000, 4900, 10000];
foreach ($SIZES as $s) $record('N' . $s, $s);
// 1,000 other projects whose record is also named "1", 100 saves each, in the same log table
$record('1', 20);
for ($p = 1; $p <= 1000; $p++) $record('1', 100, 100000 + $p);
// a scan's worth of records, 10 saves each
for ($r = 1; $r <= 1000; $r++) $record('S' . $r, 10);
$flush();
$A->query('COMMIT'); $A->query('SET autocommit = 1');
$A->query('ANALYZE TABLE redcap_log_event4')->free();
echo 'log rows: ' . $A->query('SELECT COUNT(*) FROM redcap_log_event4')->fetch_row()[0] . "\n";

$utc = new DateTimeZone('UTC');
$opts = ['order' => ['record_id' => 0, 'wt' => 1, 'wt_why' => 2, 'note' => 3, 'score' => 4, 'visit_complete' => 5],
         'freeText' => ['record_id' => true, 'wt' => true, 'wt_why' => true, 'note' => true, 'score' => true], 'recordIdField' => 'record_id', 'multiArm' => false];
$reader = function ($db) use ($PID, $utc, $opts) { return ValueHistory::forProject($db, $PID, ['wt', 'wt_why'], $utc, $utc, $opts); };
/** As UniversalValidator::reasonOlderThanValue decides it: by newestSave, whose state past the cap is "window" (JUSTIFY-1). */
$older = function ($h, $pk) {
    $v = $h->newestSave($pk, 41, 1, 'wt');
    if (($v['state'] !== 'read' && $v['state'] !== 'window') || $v['save'] === null) return 'stands (cannot tell: ' . $v['state'] . ')';
    $w = $h->newestSave($pk, 41, 1, 'wt_why');
    if ($w['state'] !== $v['state']) return 'stands (cannot tell: ' . $w['state'] . ')';
    if ($w['save'] === null) return $v['state'] === 'window' ? 'stale' : 'stands';
    return ValueHistory::logIdBefore($w['save']['order'], $v['save']['order']) ? 'stale' : 'stands';
};
/** The same question asked of the newest row of each field only: what a fix could cost. */
$direct = function ($db, $pk) use ($PID) {
    $last = [];
    foreach (['wt', 'wt_why'] as $f) {
        $l = str_replace('_', '!_', $f) . " = '%";
        $r = $db->select("SELECT log_event_id FROM redcap_log_event4 WHERE project_id = ? AND pk = ? AND event_id = ? AND object_type = 'redcap_data' AND event IN ('INSERT','UPDATE')"
            . " AND (data_values LIKE ? ESCAPE '!' OR data_values LIKE ? ESCAPE '!') ORDER BY log_event_id + 0 DESC LIMIT 1", [$PID, $pk, 41, $l, "%\n" . $l]);
        $last[$f] = $r ? (int) $r[0][0] : null;
    }
    return $last['wt'] !== null && $last['wt_why'] !== null && $last['wt_why'] < $last['wt'] ? 'stale' : 'stands';
};
$runs = (int) (getenv('UV_RUNS') ?: 15);
foreach (array_merge($SIZES, ['1']) as $s) {
    $pk = $s === '1' ? '1' : 'N' . $s;
    $what = $s === '1' ? 'stale check, record "1" (20 saves), 1,000 other projects hold a "1" too' : 'stale check on page load, saves of the record';
    $ms = []; $said = null;
    for ($i = 0; $i < $runs; $i++) {
        $db = new CountingDb(new MysqliDb($A));
        $t = microtime(true);
        $said = $older($reader($db), $pk);
        $ms[] = (microtime(true) - $t) * 1000;
    }
    $perf($what, $s === '1' ? '100020' : $s, $ms, $db->n, $db->bytes);
    check("the reason of $pk was given for an earlier value (got $said)", $said === 'stale');
    $ms = [];
    for ($i = 0; $i < $runs; $i++) { $t = microtime(true); $d2 = $direct(new MysqliDb($A), $pk); $ms[] = (microtime(true) - $t) * 1000; }
    $perf('  the same, newest row of each field only (a possible fix)', $s === '1' ? '100020' : $s, $ms, 2, 0);
    check("... and the newest rows alone say so too (got $d2)", $d2 === 'stale');
}
foreach ([10, 100, 1000] as $m) {
    $ms = [];
    for ($i = 0; $i < 3; $i++) {
        $db = new CountingDb(new MysqliDb($A));
        $h = $reader($db);
        $t = microtime(true);
        $stale = 0;
        for ($r = 1; $r <= $m; $r++) if ($older($h, 'S' . $r) === 'stale') $stale++;
        $ms[] = (microtime(true) - $t) * 1000;
    }
    $perf('scan: stale check of records with a finding and a reason', $m, $ms, $db->n, $db->bytes);
    check("scan: all $m are found stale (got $stale)", $stale === $m);
}
$A->query('DROP TABLE redcap_log_event4, redcap_projects');
if ($schema['created']) $A->query('DROP DATABASE IF EXISTS `' . $schema['name'] . '`');
global $n, $fail;
echo "rights_justify_mysql: $n checks, $fail failure(s)\n";
exit($fail ? 1 : 0);
