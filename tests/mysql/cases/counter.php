<?php
/**
 * tests/mysql/cases/counter.php — the @UVCOUNTER ledger on a real server.
 *
 * What the in-memory ledger of tests/counter_php.php cannot show is what this
 * case is for: that LAST_INSERT_ID(expr) hands each request its own number,
 * that the plain INSERT of a claim is refused by the key and read as a lost
 * race, and that many requests saving at once get distinct numbers with no
 * gap. The last part runs real processes, each on its own connection, held
 * at a start line until all are up.
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../../php/Autoload.php';
\INSPIRE\UniversalValidator\Autoload::register();

use INSPIRE\UniversalValidator\Scan\CounterAssigner;
use INSPIRE\UniversalValidator\Scan\CounterStore;
use INSPIRE\UniversalValidator\Scan\Schema;

$SECRET = str_repeat('k', 40);
$spec = ['counter' => 'screen_seq', 'from' => 1, 'distinct' => null, 'caseSensitive' => false];
$at = function ($record, array $extra = []) {
    return $extra + ['pid' => 990, 'record' => (string) $record, 'event' => 0, 'instance' => 0,
        'stratum' => [], 'key' => null, 'marks' => [], 'username' => 'alice', 'source' => CounterStore::SOURCE_SAVE];
};
$count = function ($conn, $sql) { $r = $conn->query($sql)->fetch_row(); return (int) $r[0]; };

// -- one connection: the statements as the server reads them -------------------
{
    $a = new CounterAssigner(new CounterStore($dbA), $SECRET);
    $r1 = $a->number($spec, $at('1'));
    $r2 = $a->number($spec, $at('2'));
    check('counter: LAST_INSERT_ID(expr) gives the first number, then the next',
        $r1['outcome'] === 'numbered' && $r1['seq'] === 1 && $r2['seq'] === 2);
    check('counter: a second save of a numbered record keeps its number',
        $a->number($spec, $at('1'))['outcome'] === 'held' && $count($A, 'SELECT next_seq FROM ' . Schema::table('counter')) === 3);
    $f = $a->number(['from' => 500] + $spec, $at('3', ['stratum' => ['dag' => 'site_b']]));
    check('counter: a new stratum starts at "from"', $f['seq'] === 500);

    // The claim is a plain INSERT: the key refuses a second, and the store reads that as a lost race.
    $store = new CounterStore($dbB);
    check('counter: a claim on an entry already there is refused and answered false, not thrown',
        $store->claimEntry(990, 'screen_seq', '1', 0, 0, str_repeat("\0", 16), 'bob', 'save', 'tokentok', time()) === false);

    // uq_counter_seq: one number, one holder, whatever a request does.
    $threw = false;
    try {
        $A->query('UPDATE ' . Schema::table('counter_entry') . " SET seq = 1 WHERE record = '2'");
    } catch (\Throwable $e) { $threw = true; }
    check('counter: the server refuses a second holder of a number', $threw);

    // The claim fence: a stale token writes nothing.
    $store->claimEntry(990, 'screen_seq', '9', 0, 0, str_repeat("\0", 16), 'bob', 'save', 'tokenAAA', time());
    check('counter: an assign under another token changes no row',
        $store->assign(990, 'screen_seq', '9', 0, 0, 'tokenBBB', 77, null, '77', time()) === false
        && $store->entry(990, 'screen_seq', '9', 0, 0)['seq'] === null);
    check('counter: and the claim is given back only under its own token',
        $store->releaseClaim(990, 'screen_seq', '9', 0, 0, 'tokenBBB') === false
        && $store->releaseClaim(990, 'screen_seq', '9', 0, 0, 'tokenAAA') === true
        && $store->entry(990, 'screen_seq', '9', 0, 0) === null);

    // A record id is VARBINARY: case and trailing spaces are kept apart, as REDCap keeps them.
    $c1 = $a->number($spec, $at('abc'));
    $c2 = $a->number($spec, $at('ABC'));
    check('counter: record ids that differ only in case are two entries', $c1['seq'] !== $c2['seq'] && $c2['outcome'] === 'numbered');

    // Another secret: paused, nothing written.
    $other = new CounterAssigner(new CounterStore($dbB), str_repeat('z', 40));
    $before = $count($A, 'SELECT COUNT(*) FROM ' . Schema::table('counter_entry'));
    check('counter: a counter made under one key is paused under another',
        $other->number($spec, $at('99'))['outcome'] === 'paused'
        && $count($A, 'SELECT COUNT(*) FROM ' . Schema::table('counter_entry')) === $before);

    // The plan the hot statements take: the primary keys, not a scan.
    $plan = uv_explain_key($A, 'SELECT seq FROM ' . Schema::table('counter_entry')
        . ' WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ?', [990, 'screen_seq', '1', 0, 0]);
    check('counter: an entry is read by its primary key (got ' . json_encode($plan) . ')', $plan === 'PRIMARY');
}

// -- many requests at once ----------------------------------------------------------
$spawn = function ($mode, $workers, $per) use ($A) {
    $schema = $A->query('SELECT DATABASE()')->fetch_row()[0];
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'uv_counter_' . getmypid() . '_' . $mode . '_' . mt_rand();
    @mkdir($dir);
    $start = $dir . DIRECTORY_SEPARATOR . 'go';
    $ready = $dir . DIRECTORY_SEPARATOR . 'ready';
    $cmd = [PHP_BINARY];
    if (extension_loaded('mysqli')) {
        $cmd[] = '-d';
        $cmd[] = 'extension_dir=' . ini_get('extension_dir');
        $cmd[] = '-d';
        $cmd[] = 'extension=mysqli';
    }
    $procs = [];
    for ($w = 1; $w <= $workers; $w++) {
        $args = array_merge($cmd, [__DIR__ . '/../support/counter_worker.php', $schema, (string) $w, (string) $per, $mode, $start, $ready]);
        $line = implode(' ', array_map('escapeshellarg', $args));
        $p = proc_open($line, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) return null;
        $procs[$w] = [$p, $pipes];
    }
    $deadline = microtime(true) + 60;
    while (microtime(true) < $deadline) {
        $up = 0;
        for ($w = 1; $w <= $workers; $w++) if (is_file($ready . '.' . $w)) $up++;
        if ($up === $workers) break;
        usleep(20000);
    }
    file_put_contents($start, '1');
    $results = [];
    foreach ($procs as $w => list($p, $pipes)) {
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($p);
        $got = null;
        foreach (preg_split('/\R/', (string) $out) as $l) {
            if (strpos($l, 'RESULT ') === 0) $got = json_decode(substr($l, 7), true);
        }
        if (!is_array($got)) {
            fwrite(STDERR, "  counter worker $w gave no result: " . substr(trim($out . ' ' . $err), 0, 400) . "\n");
            return null;
        }
        $results = array_merge($results, $got);
    }
    foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) @unlink($f);
    @rmdir($dir);
    return $results;
};

$reset = function () use ($A) {
    foreach (['counter_unit', 'counter_entry', 'counter', 'counter_def'] as $t) $A->query('DELETE FROM ' . Schema::table($t));
};

// 1. Ten requests, twenty-five records each, one count.
{
    $reset();
    $res = $spawn('plain', 10, 25);
    check('counter: every worker reported', is_array($res) && count($res) === 250);
    if (is_array($res)) {
        $seqs = [];
        $bad = [];
        foreach ($res as $r) {
            if ($r['outcome'] === 'numbered') $seqs[] = $r['seq'];
            else $bad[] = $r['record'] . ':' . $r['outcome'] . ($r['why'] ? ' ' . $r['why'] : '');
        }
        sort($seqs);
        check('counter: 250 saves at once, every one numbered (not: ' . implode(', ', array_slice($bad, 0, 5)) . ')', !$bad);
        check('counter: and no number given twice', count(array_unique($seqs)) === count($seqs));
        check('counter: and none skipped: exactly 1 to 250', $seqs === range(1, 250));
        check('counter: the ledger agrees with what the requests were told',
            $count($A, 'SELECT COUNT(DISTINCT seq) FROM ' . Schema::table('counter_entry') . " WHERE status = 'assigned'") === 250
            && $count($A, 'SELECT MAX(seq) FROM ' . Schema::table('counter_entry')) === 250
            && $count($A, 'SELECT COUNT(*) FROM ' . Schema::table('counter_entry') . " WHERE status <> 'assigned'") === 0);
    }
}

// 2. Ten requests screening the same twenty people: each person numbered once.
{
    $reset();
    $res = $spawn('key', 10, 20);
    check('counter: every worker reported (same people)', is_array($res) && count($res) === 200);
    if (is_array($res)) {
        $first = [];
        $repeats = [];
        $bad = [];
        foreach ($res as $r) {
            $person = preg_replace('/^w\d+-/', '', $r['record']);
            if ($r['outcome'] === 'numbered') $first[$person][] = $r['seq'];
            elseif ($r['outcome'] === 'repeat' || $r['outcome'] === 'held') $repeats[$person][] = $r['repeatOf'];
            else $bad[] = $r['record'] . ':' . $r['outcome'] . ($r['why'] ? ' ' . $r['why'] : '');
        }
        $once = count($first) === 20;
        foreach ($first as $p => $s) if (count($s) !== 1) $once = false;
        check('counter: each of 20 people got one number, whoever saved first (not: ' . implode(', ', array_slice($bad, 0, 5)) . ')', !$bad && $once);
        $nums = [];
        foreach ($first as $s) $nums[] = $s[0];
        sort($nums);
        check('counter: the people hold 1 to 20, no gap', $nums === range(1, 20));
        $agree = true;
        foreach ($repeats as $p => $of) foreach ($of as $o) if (!isset($first[$p]) || $o !== $first[$p][0]) $agree = false;
        check('counter: every other screening of a person is a repeat of that person\'s number', $agree && array_sum(array_map('count', $repeats)) === 180);
        check('counter: and the counter took no number for a repeat', $count($A, 'SELECT next_seq FROM ' . Schema::table('counter')) === 21);
    }
}

// 3. Two strata at once.
{
    $reset();
    $res = $spawn('strata', 8, 20);
    if (is_array($res)) {
        $by = ['site_a' => [], 'site_b' => []];
        foreach ($res as $r) {
            $i = (int) substr($r['record'], strrpos($r['record'], '-') + 1);
            if ($r['outcome'] === 'numbered') $by[($i % 2) ? 'site_a' : 'site_b'][] = $r['seq'];
        }
        sort($by['site_a']);
        sort($by['site_b']);
        check('counter: two strata counted at once, each 1 to 80 with no gap',
            $by['site_a'] === range(1, 80) && $by['site_b'] === range(1, 80));
    } else {
        check('counter: every worker reported (strata)', false);
    }
}
