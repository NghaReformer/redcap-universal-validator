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

    // The database's clock times a claim: a claim the server dates older than the limit is taken over.
    $store->claimEntry(990, 'screen_seq', 'clk', 0, 0, str_repeat("\0", 16), 'bob', 'save', 'tokenCLK', 1);
    $e = $store->entry(990, 'screen_seq', 'clk', 0, 0);
    $srv = $count($A, 'SELECT UNIX_TIMESTAMP()');
    check('counter: a claim is dated by the server, whatever the caller says (got ' . $e['claimed_at'] . ' vs ' . $srv . ')',
        abs($e['claimed_at'] - $srv) <= 5 && abs($e['db_now'] - $srv) <= 5);
    check('counter: a fresh claim is busy', $a->number($spec, $at('clk'))['outcome'] === 'busy');
    $A->query('UPDATE ' . Schema::table('counter_entry') . " SET claimed_at = claimed_at - " . (CounterAssigner::STALE_CLAIM_SECONDS + 5) . " WHERE record = 'clk'");
    $t = $a->number($spec, $at('clk'));
    check('counter: a claim the server dates past the limit is taken over', $t['outcome'] === 'numbered' && $t['seq'] !== null);

    // A person and their entry get the number in one statement, fenced by both claims.
    $su = new CounterStore($dbA);
    $unit = CounterStore::unitKey($SECRET, 990, 'screen_seq', ['P-UNIT']);
    $su->claimEntry(990, 'screen_seq', 'u1', 0, 0, str_repeat("\0", 16), 'bob', 'save', 'tokenU1x', time());
    $su->claimUnit(990, 'screen_seq', CounterStore::NO_PART, $unit, 'u1', 0, 0);
    check('counter: the joined write refuses another token', $su->assignWithUnit(990, 'screen_seq', 'u1', 0, 0, 'tokenZZZ', 900, CounterStore::NO_PART, $unit, '900', time()) === false
        && $su->entry(990, 'screen_seq', 'u1', 0, 0)['seq'] === null && $su->unitOwner(990, 'screen_seq', CounterStore::NO_PART, $unit)['seq'] === null);
    check('counter: and writes both rows under the claim', $su->assignWithUnit(990, 'screen_seq', 'u1', 0, 0, 'tokenU1x', 900, CounterStore::NO_PART, $unit, '900', time()) === true
        && $su->entry(990, 'screen_seq', 'u1', 0, 0)['seq'] === 900 && $su->unitOwner(990, 'screen_seq', CounterStore::NO_PART, $unit)['seq'] === 900);
    $su->claimEntry(990, 'screen_seq', 'u2', 0, 0, str_repeat("\0", 16), 'bob', 'save', 'tokenU2x', time());
    check('counter: a person owned by another entry is no write', $su->assignWithUnit(990, 'screen_seq', 'u2', 0, 0, 'tokenU2x', 901, CounterStore::NO_PART, $unit, '901', time()) === false
        && $su->entry(990, 'screen_seq', 'u2', 0, 0)['seq'] === null);
    $su->releaseClaim(990, 'screen_seq', 'u2', 0, 0, 'tokenU2x');

    // A retired entry keeps its number: a record made again under that id gets a new one, and the old number stays held.
    $r0 = $a->number($spec, $at('ret'));
    $t0 = $su->entry(990, 'screen_seq', 'ret', 0, 0)['claim_token'];
    check('counter: an entry is retired once', $su->retire(990, 'screen_seq', 'ret', 0, 0, time(), $t0) === true
        && $su->retire(990, 'screen_seq', 'ret', 0, 0, time(), $t0) === false);
    $r1 = $a->number($spec, $at('ret'));
    check('counter: the id made again gets another number', $r1['outcome'] === 'numbered' && $r1['seq'] !== $r0['seq']);
    check('counter: the retired number is still held', $count($A, 'SELECT COUNT(*) FROM ' . Schema::table('counter_entry')
        . " WHERE record = 'ret' AND retired > 0 AND seq = " . (int) $r0['seq']) === 1);
    check('counter: a retire under the token of a retired entry leaves the new entry live',
        $su->retire(990, 'screen_seq', 'ret', 0, 0, time(), $t0) === false && $su->entry(990, 'screen_seq', 'ret', 0, 0)['seq'] === $r1['seq']);
    $su->retire(990, 'screen_seq', 'ret', 0, 0, time(), $su->entry(990, 'screen_seq', 'ret', 0, 0)['claim_token']);
    $r2 = $a->number($spec, $at('ret'));
    check('counter: a place retired twice in one second gets the next mark', $r2['outcome'] === 'numbered'
        && $count($A, 'SELECT COUNT(*) FROM ' . Schema::table('counter_entry') . " WHERE record = 'ret'") === 3);

    // A renamed record: the entry moves, a live entry is never overwritten.
    $mv = $a->number($spec, $at('mv-old'));
    check('counter: a move under another token is refused', $su->moveEntry(990, 'screen_seq', 'mv-old', 'mv-new', 0, 0, 'zzzzzzzz') === false
        && $su->entry(990, 'screen_seq', 'mv-old', 0, 0)['seq'] === $mv['seq']);
    check('counter: an entry moves to the new record id', $su->moveEntry(990, 'screen_seq', 'mv-old', 'mv-new', 0, 0, $su->entry(990, 'screen_seq', 'mv-old', 0, 0)['claim_token']) === true
        && $su->entry(990, 'screen_seq', 'mv-new', 0, 0)['seq'] === $mv['seq'] && $su->entry(990, 'screen_seq', 'mv-old', 0, 0) === null);
    $a->number($spec, $at('mv-x'));
    check('counter: a move onto a live entry is refused', $su->moveEntry(990, 'screen_seq', 'mv-new', 'mv-x', 0, 0, $su->entry(990, 'screen_seq', 'mv-new', 0, 0)['claim_token']) === false
        && $su->entry(990, 'screen_seq', 'mv-new', 0, 0)['seq'] === $mv['seq']);
    $found = $su->findByLabel(990, 'screen_seq', CounterStore::stratumKey($SECRET, 990, 'screen_seq', []), (string) $mv['seq']);
    check('counter: the entry holding a text is found by it, with its token', count($found) === 1 && $found[0]['record'] === 'mv-new'
        && $found[0]['claim_token'] === $su->entry(990, 'screen_seq', 'mv-new', 0, 0)['claim_token']);

    // A retired entry comes back under the record it was renamed to (COUNTER-11), only under its own mark and token.
    $rv = $a->number($spec, $at('rv-old'));
    $rvTok = $su->entry(990, 'screen_seq', 'rv-old', 0, 0)['claim_token'];
    $su->retire(990, 'screen_seq', 'rv-old', 0, 0, time(), $rvTok);
    $gone = $su->findRetiredByLabel(990, 'screen_seq', CounterStore::stratumKey($SECRET, 990, 'screen_seq', []), (string) $rv['seq']);
    check('counter: a retired entry is found by its text', count($gone) === 1 && $gone[0]['record'] === 'rv-old' && $gone[0]['claim_token'] === $rvTok);
    check('counter: it does not come back under another token', $su->reviveEntry(990, 'screen_seq', 'rv-old', 'rv-new', 0, 0, $gone[0]['retired'], 'zzzzzzzz') === false);
    check('counter: it comes back under the record it was renamed to, numbered again',
        $su->reviveEntry(990, 'screen_seq', 'rv-old', 'rv-new', 0, 0, $gone[0]['retired'], $rvTok) === true
        && $su->entry(990, 'screen_seq', 'rv-new', 0, 0)['seq'] === $rv['seq']
        && $su->entry(990, 'screen_seq', 'rv-new', 0, 0)['status'] === CounterStore::STATUS_ASSIGNED);

    // Two connections, the race of 2026-12-14 made certain: A reads the old entry of a record made again and
    // stops inside "ended"; on the other connection B retires it and numbers the record. A then retires
    // nothing (busy), and B's number stays live. Without the token in retire's WHERE, A retired it.
    $old = $a->number($spec, $at('race'));
    $inner = null;
    $outer = (new CounterAssigner(new CounterStore($dbA), $SECRET))->settle($spec, $at('race', ['counted' => true, 'value' => '',
        'ended' => function () use (&$inner, $dbB, $SECRET, $spec, $at) {
            $inner = (new CounterAssigner(new CounterStore($dbB), $SECRET))->settle($spec, $at('race', ['counted' => true, 'value' => '',
                'ended' => function () { return 'yes'; }]));
            return 'yes';
        }]));
    check('counter: two connections: the save in between numbers the record made again',
        $inner['outcome'] === 'numbered' && $inner['seq'] !== $old['seq']);
    check('counter: two connections: the paused save retires nothing more (got ' . $outer['outcome'] . ')', $outer['outcome'] === 'busy'
        && $su->entry(990, 'screen_seq', 'race', 0, 0)['seq'] === $inner['seq']
        && $count($A, 'SELECT COUNT(*) FROM ' . Schema::table('counter_entry') . " WHERE record = 'race' AND retired > 0") === 1);
    $plan = uv_explain_key($A, 'SELECT record FROM ' . Schema::table('counter_entry')
        . ' WHERE project_id = ? AND counter_id = ? AND stratum_key = ? AND label = ? AND retired = 0', [990, 'screen_seq', str_repeat("\0", 16), '1']);
    check('counter: a text is found by its index (got ' . $plan . ')', $plan === 'ix_label' || $plan === 'uq_counter_seq' || $plan === 'PRIMARY');

    // The scan reads a batch of entries at once.
    $rows = $su->entries(990, ['screen_seq', 'other_seq'], ['1', '2', 'ret', 'nobody']);
    $recs = array_map(function ($e) { return $e['record']; }, $rows);
    sort($recs);
    check('counter: one read gives the live entries of a batch (got ' . json_encode($recs) . ')', $recs === ['1', '2', 'ret']);

    // Settings changed after numbers: paused, on the server too.
    $cp = new CounterAssigner(new CounterStore($dbB), $SECRET);
    check('counter: a changed setting pauses a counter with numbers', $cp->number(['configPrint' => 'ffffffffffffffff'] + $spec, $at('cfg'))['outcome'] === 'paused-config');

    // Numbers the field held before the counter are adopted; the counter starts past them.
    $ad = new CounterAssigner(new CounterStore($dbA), $SECRET);
    $aspec = ['counter' => 'adopt_seq', 'from' => 1, 'distinct' => null, 'caseSensitive' => false,
        'adoptBelow' => function () { return 40; }, 'parse' => function ($t) { return ctype_digit($t) ? (int) $t : null; }];
    $x = $ad->settle($aspec, $at('ad1', ['counted' => true, 'value' => '12']));
    $y = $ad->settle($aspec, $at('ad2', ['counted' => true, 'value' => '12']));
    $z = $ad->settle($aspec, $at('ad3', ['counted' => true, 'value' => '']));
    check('counter: an old number is adopted once, a copy is foreign, the next is past them',
        $x['outcome'] === 'adopted' && $x['seq'] === 12 && $y['outcome'] === 'foreign' && $z['seq'] === 40);

    // The plan the hot statements take: the primary keys, not a scan.
    // A record id that is no number: inlined as a number, the server would compare it as one and read the whole index.
    $plan = uv_explain_key($A, 'SELECT seq FROM ' . Schema::table('counter_entry')
        . ' WHERE project_id = ? AND counter_id = ? AND record = ? AND event_id = ? AND instance = ?', [990, 'screen_seq', 'abc', 0, 0]);
    check('counter: an entry is read by its primary key (got ' . json_encode($plan) . ')', $plan === 'PRIMARY');

    // -- edge tests (2026-12-08) --------------------------------------------------------
    // A group's token: its name the first time, kept through a rename; "#" and its id when another group holds the name.
    $gs = new CounterStore($dbA);
    check('counter: a group\'s token is its name the first time, and stays so after a rename',
        $gs->groupToken(990, 10, 'north', time()) === 'north' && $gs->groupToken(990, 10, 'north_renamed', time()) === 'north');
    check('counter: a new group under a name another group holds gets "#" and its id',
        (new CounterStore($dbB))->groupToken(990, 11, 'north', time()) === '#11');
    check('counter: another project keeps tokens of its own', $gs->groupToken(991, 11, 'north', time()) === 'north');
    check('counter: a name past ' . CounterStore::GROUP_TOKEN_BYTES . ' bytes stands as "#" and its id',
        $gs->groupToken(990, 12, str_repeat('n', CounterStore::GROUP_TOKEN_BYTES + 1), time()) === '#12');

    // A burst of deletes of one record in one second: each retire gets a mark of its own.
    $burst = true;
    for ($i = 0; $i < 20; $i++) {
        $a->number($spec, $at('burst'));
        if (!$su->retire(990, 'screen_seq', 'burst', 0, 0, 1000, $su->entry(990, 'screen_seq', 'burst', 0, 0)['claim_token'])) $burst = false;
    }
    check('counter: 20 retires of one place in one second each succeed, with 20 marks',
        $burst && $count($A, 'SELECT COUNT(DISTINCT retired) FROM ' . Schema::table('counter_entry') . " WHERE record = 'burst' AND retired > 0") === 20);

    // A corrected "key": the person row follows it, and the old value is kept while another entry names it.
    $ks = ['counter' => 'key_seq', 'from' => 1, 'distinct' => null, 'caseSensitive' => false];
    $keyed = function ($rec, $v, $extra = []) use ($at) { return $at($rec, $extra + ['counted' => true, 'value' => '', 'key' => [$v]]); };
    $ka = new CounterAssigner(new CounterStore($dbA), $SECRET);
    $ka->settle($ks, $keyed('k1', 'AA'));
    $ka->settle($ks, $keyed('k2', 'AA'));
    $r = $ka->settle($ks, $keyed('k1', 'BB', ['value' => '1']));
    $aa = CounterStore::unitKey($SECRET, 990, 'key_seq', ['AA']);
    $bb = CounterStore::unitKey($SECRET, 990, 'key_seq', ['BB']);
    $own = $su->unitOwners(990, 'key_seq', [[CounterStore::NO_PART, $aa], [CounterStore::NO_PART, $bb]]);
    check('counter: a key corrected to someone new: re-keyed, no conflict, both values hold 1 on the server',
        !empty($r['rekeyed']) && $r['keyConflict'] === false
        && $own[CounterStore::NO_PART . '|' . $aa]['seq'] === 1 && $own[CounterStore::NO_PART . '|' . $bb]['seq'] === 1);
    check('counter: the old value is kept for the repeat that names it, and its holder names the new value (owner_unit)',
        $own[CounterStore::NO_PART . '|' . $aa]['record'] === 'k1' && $own[CounterStore::NO_PART . '|' . $aa]['owner_unit'] === $bb);
    $ka->settle($ks, $keyed('k3', 'CC'));
    $ka->settle($ks, $keyed('k3', 'DD', ['value' => '2']));
    check('counter: a value nobody else names is let go', $su->unitOwner(990, 'key_seq', CounterStore::NO_PART, CounterStore::unitKey($SECRET, 990, 'key_seq', ['CC'])) === null);
    // "distinct":"stratum": only an entry of the same stratum keeps the person.
    $kd = ['counter' => 'kd_seq', 'from' => 1, 'distinct' => 'stratum', 'caseSensitive' => false];
    $ka->settle($kd, $keyed('d1', 'EE', ['stratum' => ['dag' => 'north']]));
    $ka->settle($kd, $keyed('d2', 'EE', ['stratum' => ['dag' => 'south']]));
    $ka->settle($kd, $keyed('d1', 'FF', ['stratum' => ['dag' => 'north'], 'value' => '1']));
    $north = CounterStore::stratumKey($SECRET, 990, 'kd_seq', ['dag' => 'north']);
    $south = CounterStore::stratumKey($SECRET, 990, 'kd_seq', ['dag' => 'south']);
    $ee = CounterStore::unitKey($SECRET, 990, 'kd_seq', ['EE']);
    check('counter: with "distinct":"stratum", another stratum\'s entry of the old value does not keep it',
        $su->unitOwner(990, 'kd_seq', $north, $ee) === null && $su->unitOwner(990, 'kd_seq', $south, $ee)['seq'] === 1);
    $keys = uv_explain_keys($A, 'SELECT 1 FROM ' . Schema::table('counter_entry') . ' e
        WHERE e.project_id = ? AND e.counter_id = ? AND e.unit_key = ? AND e.retired = 0
          AND (e.record <> ? OR e.event_id <> ? OR e.instance <> ?)', [990, 'key_seq', $aa, 'k1', 0, 0]);
    check('counter: the entries that name a person are found by ix_unit (got ' . json_encode($keys) . ')', in_array('ix_unit', $keys, true));
    $keys = uv_explain_keys($A, 'SELECT u.seq, e.unit_key FROM ' . Schema::table('counter_unit') . ' u
        LEFT JOIN ' . Schema::table('counter_entry') . ' e
          ON e.project_id = u.project_id AND e.counter_id = u.counter_id AND e.record = u.record
         AND e.event_id = u.event_id AND e.instance = u.instance AND e.retired = 0 AND u.retired = 0
        WHERE u.project_id = ? AND u.counter_id = ? AND ((u.part = ? AND u.unit_key = ?))', [990, 'key_seq', CounterStore::NO_PART, $aa]);
    check('counter: a person and their holder\'s entry are read by the primary keys (got ' . json_encode($keys) . ')',
        $keys === ['PRIMARY', 'PRIMARY']);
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
    foreach (['counter_unit', 'counter_entry', 'counter', 'counter_def', 'counter_group'] as $t) $A->query('DELETE FROM ' . Schema::table($t));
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

// 4. Ten requests adopting the numbers 1 to 20 the field held, each on its own record: one holder each.
{
    $reset();
    $res = $spawn('adopt', 10, 20);
    check('counter: every worker reported (adopt)', is_array($res) && count($res) === 200);
    if (is_array($res)) {
        $by = [];
        $bad = [];
        foreach ($res as $r) {
            if ($r['outcome'] === 'adopted') $by[$r['seq']][] = $r['record'];
            elseif ($r['outcome'] !== 'foreign') $bad[] = $r['record'] . ':' . $r['outcome'] . ($r['why'] ? ' ' . $r['why'] : '');
        }
        ksort($by);
        $one = count($by) === 20;
        foreach ($by as $s => $recs) if (count($recs) !== 1) $one = false;
        check('counter: each held number adopted by exactly one record, the rest foreign (not: ' . implode(', ', array_slice($bad, 0, 5)) . ')',
            !$bad && $one && array_keys($by) === range(1, 20));
        check('counter: and no number was taken', $count($A, 'SELECT COUNT(*) FROM ' . Schema::table('counter')) === 0);
    }
}

// 5. Ten requests finding the same twenty deleted records at once: each retired once, numbered once.
{
    $reset();
    $pre = new CounterAssigner(new CounterStore($dbA), $SECRET);
    for ($i = 1; $i <= 20; $i++) $pre->number($spec, $at('shared-' . $i));
    $res = $spawn('retire', 10, 20);
    check('counter: every worker reported (retire)', is_array($res) && count($res) === 200);
    if (is_array($res)) {
        $bad = [];
        foreach ($res as $r) if (!in_array($r['outcome'], ['numbered', 'held'], true)) $bad[] = $r['record'] . ':' . $r['outcome'] . ($r['why'] ? ' ' . $r['why'] : '');
        check('counter: every request settled the record (not: ' . implode(', ', array_slice($bad, 0, 5)) . ')', !$bad);
        check('counter: each deleted record retired exactly once',
            $count($A, 'SELECT COUNT(*) FROM ' . Schema::table('counter_entry') . ' WHERE retired > 0') === 20
            && $count($A, 'SELECT COUNT(DISTINCT record) FROM ' . Schema::table('counter_entry') . ' WHERE retired > 0') === 20);
        check('counter: and each made again holds one new number, 21 to 40',
            $count($A, 'SELECT COUNT(*) FROM ' . Schema::table('counter_entry') . " WHERE retired = 0 AND status = 'assigned' AND seq BETWEEN 21 AND 40") === 20
            && $count($A, 'SELECT COUNT(*) FROM ' . Schema::table('counter_entry') . ' WHERE retired = 0') === 20);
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
