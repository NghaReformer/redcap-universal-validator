<?php
/**
 * rights_counter_db.php - many people saving a @UVCOUNTER form at the same
 * moment, through the module's whole save hook, on a real server.
 *
 * One process: each person is a Fiber with a connection of their own, and every
 * statement is sent without waiting (MYSQLI_ASYNC). The scheduler picks at
 * random which answer is taken next, so the statements of N saves interleave on
 * the server as they would from N web requests, row locks included, and a run
 * can be repeated from its seed. Only REDCap::saveData runs without a switch,
 * since the module marks its own write with a static.
 *
 * Run inside Docker:
 *   dbtest.sh <engine> counter <worktree> tests/rights_counter_db.php [people,people,...] [rounds] [parts]
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/support/rights_counter_harness.php';

use INSPIRE\UniversalValidator\Scan\Schema;

$n = 0; $fail = 0;
function check($label, $ok) { global $n, $fail; $n++; if (!$ok) { $fail++; echo "FAIL: $label\n"; } }
function say($s) { echo $s, "\n"; }

$HOST = getenv('UV_DB_HOST') ?: '127.0.0.1';
$PORT = (int) (getenv('UV_DB_PORT') ?: 3306);
$USER = getenv('UV_DB_USER') ?: 'root';
$PASS = getenv('UV_DB_PASS') === false ? '' : getenv('UV_DB_PASS');
$SCHEMA = (getenv('UV_DB_SCHEMA_PREFIX') ?: 'uv_counter') . '_fib_' . getmypid() . '_' . mt_rand(100, 999);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$connect = function ($db = null) use ($HOST, $PORT, $USER, $PASS) {
    $c = new mysqli($HOST, $USER, $PASS, $db, $PORT);
    $c->set_charset('utf8mb4');
    return $c;
};
$A = $connect();
$version = $A->server_info;
$A->query("CREATE DATABASE `$SCHEMA` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(function () use ($connect, $SCHEMA) { try { $k = $connect(); $k->query('SET SESSION lock_wait_timeout = 10'); $k->query("DROP DATABASE IF EXISTS `$SCHEMA`"); } catch (\Throwable $e) { echo 'left behind: ', $SCHEMA, "\n"; } });
$A->select_db($SCHEMA);
$A->query('CREATE TABLE redcap_data (project_id INT NOT NULL DEFAULT 0, event_id INT NULL, record VARCHAR(100) NULL, field_name VARCHAR(100) NULL,
    value TEXT NULL, instance SMALLINT NULL, KEY event_id_instance (event_id, instance), KEY proj_record_field (project_id, record, field_name),
    KEY project_field (project_id, field_name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
final class RcRaw { public $c; public function query($sql, $p = []) { RC::$conn = $this->c; return RC::run($sql, array_values($p)); } }
$raw = new RcRaw(); $raw->c = $A;
Schema::ensureCounterTables($raw);

/** A connection whose statements are sent without waiting while a Fiber runs. */
final class AsyncConn
{
    public static $sync = false;
    public static $statements = 0;
    /** @var array[] [errno, message, statement] of each statement a server refused while requests ran together */
    public static $errors = [];
    /** @var \mysqli */
    public $c;
    public $dead = false;
    public function __construct($c) { $this->c = $c; }
    public function inline($sql, array $p)
    {
        $parts = explode('?', $sql);
        $out = array_shift($parts);
        foreach ($parts as $i => $rest) {
            $v = $p[$i];
            $out .= ($v === null ? 'NULL' : (is_int($v) ? (string) $v : (preg_match('//u', (string) $v) ? '' : '_binary') . "'" . $this->c->real_escape_string((string) $v) . "'")) . $rest;
        }
        return $out;
    }
    public function rows($sql, array $p)
    {
        self::$statements++;
        $sql = $p ? $this->inline($sql, $p) : $sql;
        if (self::$sync || \Fiber::getCurrent() === null) {
            $r = $this->c->query($sql);
        } else {
            $this->c->query($sql, MYSQLI_ASYNC);
            \Fiber::suspend($this);
            try { $r = $this->c->reap_async_query(); }
            catch (\mysqli_sql_exception $e) { self::$errors[] = [$e->getCode(), $e->getMessage(), substr(preg_replace('/\s+/', ' ', $sql), 0, 140)]; throw $e; }
            if ($r === false) { self::$errors[] = [$this->c->errno, $this->c->error, substr(preg_replace('/\s+/', ' ', $sql), 0, 140)]; throw new \mysqli_sql_exception($this->c->error, $this->c->errno); }
        }
        if (!($r instanceof \mysqli_result)) return [];
        $out = [];
        while ($row = $r->fetch_row()) $out[] = $row;
        $r->free();
        return $out;
    }
}

/**
 * Run the jobs at once, each on its own connection; $kill(job, statement) says
 * whether that request dies before its answer is read. Returns per job
 * ['out' => what it returned, 'error' => ?, 'ms' => from the common start].
 */
function together(array $jobs, array $conns, $seed, $kill = null)
{
    mt_srand($seed);
    $res = []; $wait = []; $fib = []; $ctx = []; $count = [];
    $t0 = microtime(true);
    $step = function ($k, $value = null) use (&$res, &$wait, &$fib, &$ctx, &$count, $conns, $t0, $kill) {
        RC::$conn = $conns[$k]; RC::$user = $ctx[$k]['user']; RC::$module = $ctx[$k]['module'];
        try {
            $w = $fib[$k]->isStarted() ? $fib[$k]->resume($value) : $fib[$k]->start();
            if ($fib[$k]->isTerminated()) { $res[$k] = ['out' => $fib[$k]->getReturn(), 'error' => null, 'ms' => (microtime(true) - $t0) * 1000]; unset($wait[$k]); }
            else {
                $count[$k]++;
                if ($kill !== null && $kill($k, $count[$k])) { $res[$k] = ['out' => null, 'error' => 'killed', 'ms' => 0]; $conns[$k]->dead = true; $wait[$k] = null; unset($wait[$k]); }
                else $wait[$k] = $w;
            }
        } catch (\Throwable $e) {
            $res[$k] = ['out' => null, 'error' => get_class($e) . ': ' . $e->getMessage(), 'ms' => (microtime(true) - $t0) * 1000]; unset($wait[$k]);
        }
        $ctx[$k]['user'] = RC::$user; $ctx[$k]['module'] = RC::$module;
    };
    foreach ($jobs as $k => $job) { $fib[$k] = new \Fiber($job); $ctx[$k] = ['user' => 'u' . $k, 'module' => null]; $count[$k] = 0; }
    $order = array_keys($jobs);
    shuffle($order);
    foreach ($order as $k) $step($k);
    $limit = microtime(true) + 120;
    while ($wait && microtime(true) < $limit) {
        $read = []; foreach ($wait as $k => $w) $read[$k] = $w->c;
        $err = $read; $rej = $read;
        $byObj = []; foreach ($read as $k => $c) $byObj[spl_object_id($c)] = $k;
        if (!mysqli_poll($read, $err, $rej, 5)) continue;
        $ready = array_merge(array_values($read), array_values($err));
        $ready = array_values(array_unique(array_map(function ($c) use ($byObj) { return $byObj[spl_object_id($c)]; }, $ready)));
        shuffle($ready);
        $take = array_slice($ready, 0, mt_rand(1, max(1, (int) ceil(count($ready) / 2))));
        foreach ($take as $k) if (isset($wait[$k])) $step($k);
    }
    foreach ($wait as $k => $w) $res[$k] = ['out' => null, 'error' => 'timed out', 'ms' => 120000];
    // a request that died: its connection goes, whatever it had sent
    foreach ($conns as $k => $c) if ($c->dead) { try { $c->c->close(); } catch (\Throwable $e) {} }
    return $res;
}

RC::reset();
$DICT = ['record_id' => rcF('screen_form'), 'eligible' => rcF('screen_form'), 'nid' => rcF('screen_form'), 'clinic' => rcF('screen_form')];
$ALL = [
    'c_all'  => rcF('screen_form', '@UVCOUNTER'),
    'c_dag'  => rcF('screen_form', '@UVCOUNTER={"scope":"dag","format":"{dag}-{seq:4}"}'),
    'c_key'  => rcF('screen_form', '@UVCOUNTER={"key":["nid"]}'),
    'c_next' => rcF('screen_form', '@UVCOUNTER={"when":"[c_all]<>\'\'"}'),
];
$rep = new ReflectionProperty(\INSPIRE\UniversalValidator\UniversalValidator::class, 'counterLogOverride');
$rep->setAccessible(true);
/** The save of one record: REDCap writes it, then the hook of a new request. */
$save = function ($rec, array $vals, $gid = null) use ($rep) {
    return function () use ($rec, $vals, $gid, $rep) {
        foreach ($vals + ['record_id' => $rec, 'screen_form_complete' => '2'] as $f => $v) RC::put($rec, 351, $f, $v);
        if ($gid !== null) RC::setDag($rec, $gid);
        $m = rcModule();
        $rep->setValue($m, new RcLog());
        $m->redcap_save_record(RC::PID, $rec, 'screen_form', 351, $gid, null, null, 1);
        $why = [];
        foreach ($m->logCalls as $c) if (in_array($c[0], ['uvalidate-audit-error', 'uvalidate-rule-unconfigurable', 'uvalidate-unconfigurable'], true)) $why[] = json_encode($c[1]);
        return $why;
    };
};
// saveData without a switch: the module marks its own write with a static.
final class RcSync { }
$clear = function () use ($A) { foreach (Schema::KEPT_ON_DROP as $t) $A->query('DELETE FROM ' . Schema::table($t)); $A->query('DELETE FROM redcap_data'); };
$one = function ($sql) use ($A) { $r = $A->query($sql)->fetch_row(); return $r[0]; };
$list = function ($field) use ($A) { $o = []; $r = $A->query("SELECT record, value FROM redcap_data WHERE field_name = '$field' ORDER BY CAST(value AS UNSIGNED), value"); while ($x = $r->fetch_row()) $o[$x[0]] = $x[1]; return $o; };

$SIZES = isset($argv[1]) ? array_map('intval', explode(',', $argv[1])) : [2, 10, 50];
$ROUNDS = isset($argv[2]) ? (int) $argv[2] : 3;
$max = max($SIZES);
// which parts to run: first (parts 1 to 3), die (4), lock (5 and 6)
$PARTS = isset($argv[3]) ? explode(',', $argv[3]) : ['first', 'die', 'lock'];
RC::$groups = [7 => 'north', 8 => 'south', 9 => 'east', 10 => 'west', 11 => 'mid'];
RC::$dict = $DICT + $ALL;
say('server ' . $version . ', isolation ' . $one("SELECT @@" . (version_compare($version, '8.0', '>=') && stripos($version, 'maria') === false ? 'transaction_isolation' : 'tx_isolation')) . ', schema ' . $SCHEMA);
$pool = function ($k) use ($connect, $SCHEMA) { $o = []; for ($i = 0; $i < $k; $i++) $o[$i] = new AsyncConn($connect($SCHEMA)); return $o; };
$stats = function (array $res) { $ms = array_map(function ($r) { return $r['ms']; }, array_filter($res, function ($r) { return $r['error'] === null; })); sort($ms); return $ms ? [round($ms[(int) floor(count($ms) / 2)]), round($ms[(int) floor(count($ms) * 0.95)] ?? end($ms))] : [0, 0]; };
$perf = [];

// the classes are read once before anything is timed
AsyncConn::$sync = true; RC::$conn = new AsyncConn($A); RC::$user = 'warm'; $job = $save('warm', ['nid' => 'W'], 7); $job(); $t = microtime(true); $job = $save('warm2', ['nid' => 'W2'], 7); AsyncConn::$statements = 0; $job();
say('one save alone with 4 counters, first numbering: ' . round((microtime(true) - $t) * 1000) . ' ms, ' . AsyncConn::$statements . ' statements (the test\'s own included)');
AsyncConn::$sync = false;
if (in_array('first', $PARTS, true)) foreach ($SIZES as $P) {
    $un1 = 0; $msAll = [];
    for ($round = 1; $round <= $ROUNDS; $round++) {
        $seed = $P * 1000 + $round;
        // 1. everyone makes a record of their own, in five groups; the very first save ever of the project.
        $clear();
        $conns = $pool($P);
        $jobs = [];
        for ($i = 0; $i < $P; $i++) $jobs[$i] = $save('r' . $i, ['nid' => 'P' . $i, 'eligible' => '1'], 7 + ($i % 5));
        $res = together($jobs, $conns, $seed);
        $errs = array_filter($res, function ($r) { return $r['error'] !== null || $r['out']; });
        check("$P people, first saves ever, seed $seed: no request failed or logged an error (" . json_encode(array_slice(array_values($errs), 0, 2)) . ')', $errs === []);
        foreach (['c_all', 'c_key', 'c_next'] as $f) {
            $got = array_values($list($f));
            check("$P people, seed $seed: $f holds 1 to $P, each once (" . count($got) . ' numbers)', $got == range(1, $P));
        }
        $dag = $list('c_dag');
        $want = [];
        for ($i = 0; $i < $P; $i++) $want[] = RC::$groups[7 + ($i % 5)] . '-' . sprintf('%04d', intdiv($i, 5) + 1);
        $g = array_values($dag); sort($g); sort($want);
        check("$P people, seed $seed: c_dag counts each group from 1 with no repeat or gap", $g === $want);
        $un1 += $P - count($list('c_all'));
        $msAll[] = $stats($res);
        // 2. everyone saves the same new record at once (a double click, two tabs, a retry)
        $jobs = [];
        for ($i = 0; $i < $P; $i++) $jobs[$i] = $save('same', ['nid' => 'S', 'eligible' => '1'], 7);
        $res = together($jobs, $conns, $seed + 1);
        $errs = array_filter($res, function ($r) { return $r['error'] !== null; });
        check("$P saves of one record at once, seed $seed: no request failed (" . json_encode(array_slice(array_values($errs), 0, 2)) . ')', $errs === []);
        check("$P saves of one record at once, seed $seed: one number (" . RC::val('same', 'c_all') . '), the next one free (' . $one('SELECT next_seq FROM ' . Schema::table('counter') . " WHERE counter_id = 'c_all'") . ')',
            RC::val('same', 'c_all') === (string) ($P + 1) && (int) $one('SELECT next_seq FROM ' . Schema::table('counter') . " WHERE counter_id = 'c_all'") === $P + 2);
        // 3. everyone screens the same person at once, each in a record of their own
        $jobs = [];
        for ($i = 0; $i < $P; $i++) $jobs[$i] = $save('k' . $i, ['nid' => 'SAME PERSON', 'eligible' => '1'], 7);
        $res = together($jobs, $conns, $seed + 2);
        $nums = [];
        $none = 0;
        for ($i = 0; $i < $P; $i++) { $v = RC::val('k' . $i, 'c_key'); if ($v === '') $none++; else $nums[$v] = true; }
        check("$P records of one person at once, seed $seed: one number between them (" . json_encode(array_keys($nums)) . ')', count($nums) === 1);
        if ($round === 1 || $none) say("  $P records of one person saved at once, seed $seed: $none of them left with no number after their save");
        $perf['nonumber'][$P][] = $none;
        foreach ($conns as $c) $c->c->close();
    }
    say("$P people at once: median/95 % of one save " . json_encode($msAll) . ' ms; left without a number: ' . $un1);
}

// 4. requests that die part way (their connection lost at a random statement), then everyone saves again
if (in_array('die', $PARTS, true)) for ($round = 1; $round <= $ROUNDS * 3; $round++) {
    $P = min(20, $max); $seed = 9000 + $round;
    $clear();
    $conns = $pool($P);
    $jobs = [];
    for ($i = 0; $i < $P; $i++) $jobs[$i] = $save('r' . $i, ['nid' => 'P' . ($i % 12), 'eligible' => '1'], 7 + ($i % 5));
    $at = [];
    mt_srand($seed);
    for ($i = 0; $i < $P; $i += 2) $at[$i] = mt_rand(5, 70);
    $res = together($jobs, $conns, $seed, function ($k, $c) use ($at) { return isset($at[$k]) && $c === $at[$k]; });
    $dead = count(array_filter($res, function ($r) { return $r['error'] === 'killed'; }));
    foreach ($conns as $c) if (!$c->dead) $c->c->close();
    // the claims they left are old enough to be taken over
    $A->query('UPDATE ' . Schema::table('counter_entry') . " SET claimed_at = claimed_at - 400 WHERE status = 'claiming'");
    AsyncConn::$sync = true;
    RC::$conn = new AsyncConn($A);
    for ($i = 0; $i < $P; $i++) { RC::$conn = new AsyncConn($A); $job = $save('r' . $i, ['nid' => 'P' . ($i % 12), 'eligible' => '1'], 7 + ($i % 5)); $job(); }
    AsyncConn::$sync = false;
    $all = $list('c_all');
    check("$dead of $P requests died, seed $seed: after one more save everyone has a number", count($all) === $P && count($list('c_next')) === $P && count($list('c_dag')) === $P);
    check("$dead of $P requests died, seed $seed: no number twice", count(array_unique($all)) === $P && count(array_unique($list('c_dag'))) === $P);
    $key = $list('c_key'); $by = []; foreach ($key as $r => $v) $by['P' . ((int) substr($r, 1) % 12)][$v] = true;
    check("$dead of $P requests died, seed $seed: each person has one number of their own", count($key) === $P && count($by) === min(12, $P)
        && max(array_map('count', $by)) === 1 && count(array_unique($key)) === count($by));
    $left = (int) $one('SELECT COUNT(*) FROM ' . Schema::table('counter_entry') . " WHERE status = 'claiming'");
    check("$dead of $P requests died, seed $seed: no claim is left behind ($left)", $left === 0);
}

if (in_array('lock', $PARTS, true)) {
// 5. another request holds the counter's row (a long transaction elsewhere): what a save does
$clear();
AsyncConn::$sync = true;
RC::$conn = new AsyncConn($A); $job = $save('r1', ['nid' => 'A'], 7); $job();
$B = $connect($SCHEMA); $B->query('START TRANSACTION'); $B->query('UPDATE ' . Schema::table('counter') . ' SET next_seq = next_seq');
$C = $connect($SCHEMA); $C->query('SET SESSION innodb_lock_wait_timeout = 2');
RC::$conn = new AsyncConn($C); RC::$user = 'u'; $t = microtime(true); $job = $save('r2', ['nid' => 'B'], 7); $why = $job();
say('a save while another transaction holds the counter row (lock wait limit 2 s): ' . round((microtime(true) - $t) * 1000) . ' ms, number "' . RC::val('r2', 'c_all') . '", logged ' . count($why));
$B->query('ROLLBACK');
RC::$conn = new AsyncConn($C); $job = $save('r2', ['nid' => 'B'], 7); $job();
check('once the lock is gone, the next save numbers the record with no gap (' . RC::val('r2', 'c_all') . ')', RC::val('r2', 'c_all') === '2');

// 6. a save inside a transaction the caller opened with START TRANSACTION (autocommit stays 1).
// The two records are written first, so only what the module does is inside it.
foreach (['r3' => 'C', 'r4' => 'D'] as $r => $k) { RC::$conn = new AsyncConn($A); foreach (['record_id' => $r, 'nid' => $k, 'screen_form_complete' => '2'] as $f => $v) RC::put($r, 351, $f, $v); RC::setDag($r, 7); }
$hook = function ($conn, $rec) use ($rep) {
    RC::$conn = new AsyncConn($conn); $m = rcModule(); $rep->setValue($m, new RcLog());
    $t = microtime(true);
    $m->redcap_save_record(RC::PID, $rec, 'screen_form', 351, 7, null, null, 1);
    return [round((microtime(true) - $t) * 1000), array_map(function ($c) { return $c[0] . ' ' . (isset($c[1]['outcome']) ? $c[1]['field'] . ' ' . $c[1]['outcome'] : json_encode($c[1])); }, $m->logCalls)];
};
$D = $connect($SCHEMA); $D->query('START TRANSACTION');
$auto = $D->query('SELECT @@autocommit')->fetch_row()[0];
list($msD, $logD) = $hook($D, 'r3');
$held = $D->query('SELECT COUNT(*) FROM ' . Schema::table('counter_entry') . " WHERE record = 'r3' AND seq IS NOT NULL")->fetch_row()[0];
$E = $connect($SCHEMA); $E->query('SET SESSION innodb_lock_wait_timeout = 2');
list($waited, $logE) = $hook($E, 'r4');
$D->query('ROLLBACK');
$r4 = (int) $one('SELECT COUNT(*) FROM ' . Schema::table('counter_entry') . " WHERE record = 'r4' AND seq IS NOT NULL");
say("START TRANSACTION then a save: @@autocommit $auto, numbers taken $held, logged " . json_encode($logD) . "; another person's save meanwhile waited $waited ms and got $r4 numbers, logged " . json_encode(array_map(function ($x) { return substr($x, 0, 140); }, $logE)));
check('a save inside a transaction its caller opened with START TRANSACTION gives no number (the guide)', (int) $held === 0);
check('and keeps nobody else waiting', $waited < 1500 && $r4 > 0);
AsyncConn::$sync = false;
foreach ([$B, $C, $D, $E] as $x) { $x->query('ROLLBACK'); $x->close(); }
}

$why = []; foreach (AsyncConn::$errors as $x) { $k = $x[0] . ' ' . $x[1] . ' | ' . $x[2]; $why[$k] = (isset($why[$k]) ? $why[$k] : 0) + 1; }
arsort($why); foreach (array_slice($why, 0, 12, true) as $k => $c) say("  server refused $c x: $k");
echo "rights_counter_db: $n checks, $fail failure(s) on $version\n";
exit($fail ? 1 : 0);
