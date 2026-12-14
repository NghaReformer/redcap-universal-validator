<?php
/**
 * lookup_live.php - the live lookups' own statements against MySQL.
 *
 * THE SURVEY THROTTLE. uv_rate_bucket holds the counters that ration the
 * lookups of callers REDCap did not sign in (LiveLookups::
 * surveyRateLimited, surveyAddressLimited, surveyFullReadAllowed). The
 * module's own code runs here (tests/mysql/support/module_stub.php), first
 * from two connections taking turns, then from four processes at once
 * (tests/mysql/support/throttle_child.php): no increment may be lost, the
 * cap is exact, the request that passes it logs once, an address is
 * refused before the project's counter is touched, the request that opens
 * a bucket deletes the old ones, and a counter that cannot be kept refuses.
 * Each part runs inside one minute, the counters' window; it waits for the
 * start of one when too little of the current minute is left.
 *
 * THE KEY READ OF SEVERAL FIELDS. A @UVUNIQUE rule with "also" asks the
 * value index for the records holding the value in any of its fields: one
 * statement, an OR of (field, key) pairs. EXPLAIN shows MySQL reads it as
 * ranges of the primary key, among 40,000 keys.
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../support/module_stub.php';

use INSPIRE\UniversalValidator\UniversalValidator;
use INSPIRE\UniversalValidator\Scan\LookupIndex;
use INSPIRE\UniversalValidator\Scan\Schema;

{
    $T = Schema::table('rate_bucket');
    $mk = function ($conn) {
        $m = new UniversalValidator();
        $m->db = new UvFlakyModule($conn);
        return $m;
    };
    $a = $mk($A);
    $b = $mk($B);
    check('live: uv_rate_bucket is there', Schema::ensureRateBucket($a) === true);
    $logged = function (array $mods, $what) {
        $n = 0;
        foreach ($mods as $m) foreach ($m->logCalls as $c) if ($c[0] === $what) $n++;
        return $n;
    };
    // Starts a part early enough in a minute that it ends in it too.
    $fresh = function () { $s = time() % 60; if ($s > 20) sleep(61 - $s); return (int) floor(time() / 60); };
    $schemaName = (string) $A->query('SELECT DATABASE()')->fetch_row()[0];
    unset($_SERVER['REMOTE_ADDR']);

    // ---- two connections taking turns ------------------------------------------------
    $P = 4100;
    $minute = $fresh();
    $refused = 0;
    $first = null;
    for ($i = 1; $i <= 700; $i++) {
        if (uv_module_call($i % 2 ? $a : $b, 'surveyRateLimited', array($P))) {
            $refused++;
            if ($first === null) $first = $i;
        }
    }
    $same = (int) floor(time() / 60) === $minute;
    check('live: of 700 sessionless checks from two connections in one minute, the first 600 pass and the rest are refused (refused '
        . $refused . ', from check ' . json_encode($first) . ($same ? '' : ', the minute turned') . ')', !$same || ($refused === 100 && $first === 601));
    check('live: ...the cap is logged once (' . $logged(array($a, $b), 'uv-throttle-limit-reached') . ')',
        !$same || $logged(array($a, $b), 'uv-throttle-limit-reached') === 1);
    $hits = (int) $A->query("SELECT COALESCE(SUM(hits), 0) FROM $T WHERE project_id = $P AND bucket < 2147483648")->fetch_row()[0];
    check('live: ...and the counter holds every one of them (' . $hits . ')', $hits === 700);

    // ---- four processes at once ------------------------------------------------------
    $spawn = function (array $jobs) use ($schemaName) {
        $start = microtime(true) + 1.5;
        putenv('UV_CHILD_START=' . sprintf('%.3f', $start));
        $procs = array();
        foreach ($jobs as $j) {
            $cmd = array(PHP_BINARY, __DIR__ . '/../support/throttle_child.php', $schemaName, (string) $j[0], (string) $j[1], $j[2]);
            if (isset($j[3])) $cmd[] = $j[3];
            $p = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
            $procs[] = array($p, $pipes);
        }
        $out = array();
        foreach ($procs as $pp) {
            $o = stream_get_contents($pp[1][1]);
            $e = stream_get_contents($pp[1][2]);
            proc_close($pp[0]);
            $r = json_decode(trim($o), true);
            $out[] = is_array($r) ? $r : array('error' => trim($o . ' ' . $e));
        }
        return $out;
    };
    $sum = function (array $rs, $k) { $n = 0; foreach ($rs as $r) $n += isset($r[$k]) ? (int) $r[$k] : 0; return $n; };
    $P = 4200;
    $minute = $fresh();
    $rs = $spawn(array(array($P, 250, 'project'), array($P, 250, 'project'), array($P, 250, 'project'), array($P, 250, 'project')));
    $same = (int) floor(time() / 60) === $minute;
    $hits = (int) $A->query("SELECT COALESCE(SUM(hits), 0) FROM $T WHERE project_id = $P AND bucket < 2147483648")->fetch_row()[0];
    check('live: four processes making 1,000 sessionless checks at once lose no increment (' . $hits . ', ' . json_encode($rs) . ')', $hits === 1000);
    check('live: ...600 pass and 400 are refused, the cap exact under contention (' . json_encode($rs) . ($same ? '' : ', the minute turned') . ')',
        !$same || ($sum($rs, 'passed') === 600 && $sum($rs, 'refused') === 400));
    check('live: ...and one process logs the cap (' . $sum($rs, 'logged') . ')', !$same || $sum($rs, 'logged') === 1);

    $P = 4300;
    $minute = $fresh();
    $rs = $spawn(array(array($P, 40, 'full'), array($P, 40, 'full'), array($P, 40, 'full')));
    $same = (int) floor(time() / 60) === $minute;
    check('live: three processes asking 120 full reads at once are allowed exactly 60 (' . json_encode($rs) . ($same ? '' : ', the minute turned') . ')',
        !$same || ($sum($rs, 'passed') === 60 && $sum($rs, 'refused') === 60));

    // ---- one address -----------------------------------------------------------------
    $P = 4400;
    $minute = $fresh();
    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    $refused = 0;
    for ($i = 1; $i <= 310; $i++) if (uv_module_call($a, 'surveyRateLimited', array($P))) $refused++;
    $hits = (int) $A->query("SELECT COALESCE(SUM(hits), 0) FROM $T WHERE project_id = $P AND bucket < 2147483648")->fetch_row()[0];
    $same = (int) floor(time() / 60) === $minute;
    check('live: one address is refused after 300 sessionless checks a minute (refused ' . $refused . ')', !$same || $refused === 10);
    check('live: ...before the project\'s counter is touched (' . $hits . ')', !$same || $hits === 300);
    $_SERVER['REMOTE_ADDR'] = '203.0.113.8';
    check('live: ...while another address is answered', uv_module_call($a, 'surveyRateLimited', array($P)) === false);
    $slots = (int) $A->query("SELECT COUNT(*) FROM $T WHERE project_id = $P AND bucket >= 2147483648")->fetch_row()[0];
    check('live: ...each address in a slot of its own, no address stored (' . $slots . ' slots)', $slots === 2);
    unset($_SERVER['REMOTE_ADDR']);

    // ---- the request that opens a bucket deletes the old ones -------------------------
    $P = 4500;
    $minute = $fresh();
    $now = (int) floor(time() / 60);
    $old = ($now - 5) * UniversalValidator::RATE_TIERS;
    $recent = ($now - 1) * UniversalValidator::RATE_TIERS;
    $oldSlot = UniversalValidator::ADDRESS_BUCKETS + ((($now - 5) % 1024) << 21) + 77;
    $lastSlot = UniversalValidator::ADDRESS_BUCKETS + ((($now - 1) % 1024) << 21) + 77;
    $A->query("INSERT INTO $T (project_id, bucket, hits) VALUES ($P, $old, 9), ($P, " . ($old + 1) . ", 9), ($P, $recent, 9), ($P, $oldSlot, 9), ($P, $lastSlot, 9)");
    $A->query("INSERT INTO $T (project_id, bucket, hits) VALUES (" . ($P + 1) . ", $old, 9)");
    uv_module_call($a, 'surveyRateLimited', array($P));
    $left = array_map(function ($r) { return (int) $r[0]; }, $A->query("SELECT bucket FROM $T WHERE project_id = $P AND bucket < 2147483648 ORDER BY bucket")->fetch_all());
    check('live: the first check of a minute deletes the project\'s buckets older than two minutes and keeps the last one (' . json_encode($left) . ')',
        (int) floor(time() / 60) !== $minute || (!in_array($old, $left, true) && !in_array($old + 1, $left, true) && in_array($recent, $left, true)));
    $_SERVER['REMOTE_ADDR'] = '198.51.100.3';
    uv_module_call($a, 'surveyRateLimited', array($P));
    unset($_SERVER['REMOTE_ADDR']);
    $slotsLeft = array_map(function ($r) { return (int) $r[0]; }, $A->query("SELECT bucket FROM $T WHERE project_id = $P AND bucket >= 2147483648")->fetch_all());
    check('live: the first check from an address in a minute deletes the address slots of older minutes and keeps the last one (' . json_encode($slotsLeft) . ')',
        !in_array($oldSlot, $slotsLeft, true) && in_array($lastSlot, $slotsLeft, true));
    check('live: ...and another project\'s buckets stay', (int) $A->query("SELECT COUNT(*) FROM $T WHERE project_id = " . ($P + 1))->fetch_row()[0] === 1);

    // ---- a counter that cannot be kept refuses ------------------------------------------
    $A->query("DROP TABLE $T");
    $c = $mk($A);
    $r1 = uv_module_call($c, 'surveyRateLimited', array(4600));
    $r2 = uv_module_call($c, 'surveyFullReadAllowed', array(4600));
    check('live: without uv_rate_bucket a sessionless check is refused and a full read is not allowed (' . json_encode(array($r1, $r2)) . ')',
        $r1 === true && $r2 === false);
    check('live: ...and the refusal is logged (' . json_encode($c->logCalls) . ')', $logged(array($c), 'uv-throttle-storage-unavailable') === 1);
    check('live: uv_rate_bucket comes back', Schema::ensureRateBucket($c) === true);

    // ---- the key read of several fields -------------------------------------------------
    uv_redcap_schema($A);
    uv_redcap_log_schema($A);
    $A->query('ALTER TABLE redcap_log_event ADD COLUMN ts BIGINT NULL, ADD COLUMN object_type VARCHAR(128) NULL,
        ADD COLUMN data_values TEXT NULL, ADD KEY ts (ts)');
    $A->query('DROP TABLE IF EXISTS redcap_metadata');
    $A->query('CREATE TABLE redcap_metadata (project_id INT NOT NULL, field_name VARCHAR(100) NOT NULL, field_order FLOAT NULL,
        PRIMARY KEY (project_id, field_name), KEY project_id_fieldorder (project_id, field_order)) ENGINE=InnoDB');
    $PK = 4700;
    uv_redcap_project($A, $PK);
    $vals = array();
    for ($i = 1; $i <= 20000; $i++) {
        $vals[] = "($PK, 1, 'R$i', 'tok', 'T" . ($i % 5000) . "')";
        $vals[] = "($PK, 1, 'R$i', 'alt', 'A" . ($i % 5000) . "')";
        if (count($vals) >= 4000) {
            $A->query('INSERT INTO redcap_data (project_id, event_id, record, field_name, `value`) VALUES ' . implode(', ', $vals));
            $vals = array();
        }
    }
    $logMod = new class($A) {
        public $log = array();
        private $inner;
        public function __construct($c) { $this->inner = new UvFlakyModule($c); }
        public function query($sql, $params = array()) { $this->log[] = array($sql, $params); return $this->inner->query($sql, $params); }
    };
    // One index object a request: a request builds one field at most.
    $mkIx = function () use ($logMod) { return new LookupIndex($logMod, array('keySecret' => str_repeat('3a', 32), 'liveBuildRows' => 50000)); };
    $got = null;
    $why = array();
    for ($i = 0; $i < 6 && $got === null; $i++) {
        $ix = $mkIx();
        $got = $ix->candidates($PK, array('tok' => null, 'alt' => null), 'T17');
        $why[] = $ix->lastProblem();
    }
    if (is_array($got)) sort($got);
    check('live: a lookup of two fields is answered from the index once both are built (' . json_encode(array($got, $why)) . ')',
        $got === array('R10017', 'R15017', 'R17', 'R5017'));
    $A->query('ANALYZE TABLE ' . Schema::table('lookup_key'));
    $logMod->log = array();
    $mkIx()->candidates($PK, array('tok' => null, 'alt' => null), 'A17');
    $read = array_values(array_filter($logMod->log, function ($q) { return strpos($q[0], 'SELECT DISTINCT HEX(record)') !== false; }));
    $plan = $read ? $A->query('EXPLAIN ' . uv_inline_params($A, $read[0][0], $read[0][1]))->fetch_assoc() : null;
    check('live: the key read of two fields is ranges of the primary key, not a read of the project\'s 40,000 keys (plan '
        . json_encode($plan ? array($plan['key'], $plan['type'], $plan['rows']) : null) . ')',
        $plan !== null && $plan['key'] === 'PRIMARY' && $plan['type'] === 'range' && (int) $plan['rows'] <= 50);
    $A->query('DROP TABLE IF EXISTS redcap_metadata');
}
