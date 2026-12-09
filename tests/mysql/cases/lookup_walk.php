<?php
/**
 * tests/mysql/cases/lookup_walk.php — the value index against a scan of the data table, step by step.
 *
 * tests/mysql/cases/lookup_index.php changes data one way at a time and asks
 * after each change. This case changes it at random, the ways REDCap changes
 * it, and after every step asks the index what a read of the data table
 * answers, for the plain entries of one field and of two, a page at a time,
 * and for two composite entries (scope dag and scope event) over repeating
 * instruments and a repeating event. The index promises a superset of the
 * records that hold a value; with one request at a time it holds exactly
 * those records, so the check is equality. A step is one of:
 *
 *   a save of one value (hostile values among them: letter case, space and
 *   no-break space around a value, NUL, 2- and 4-byte text, numbers written
 *   three ways, a Missing Data Code, a value of 3,000 characters), a cleared
 *   value, a new record, a deleted record, a renamed record (logged under its
 *   old id or its new one), a move to another Data Access Group or out of
 *   every group, a deleted instance, a log row that becomes visible below
 *   newer ones, a change to the data dictionary, a cron pass, a field older
 *   than a week, time passing, a lookup that leaves the build to the cron, a
 *   lookup under another secret, a change in the project next door, a save
 *   made by another connection while a build reads the data table, a lookup
 *   made by another connection while the cron builds, and a build that died.
 *
 * After each step every answer is either the records the data table holds the
 * value in, in byte order where the index pages, or no answer for a reason
 * the class documents (a build waiting for the cron or this request's one
 * build used). An error, a refused lock or a wrong record list fails. At the
 * end of each walk the cron runs and every entry must answer.
 *
 * Run alone:  UV_CASES=lookup_walk php -d extension=mysqli tests/mysql/run.php
 * UV_WALK_SEEDS and UV_WALK_STEPS set the walks (default 6 x 120);
 * UV_WALK_TRACE=1 prints the steps before the first broken promise.
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

use INSPIRE\UniversalValidator\Scan\LookupIndex;
use INSPIRE\UniversalValidator\Scan\Schema;
use INSPIRE\UniversalValidator\Logic;

{
    uv_redcap_schema($A);
    uv_redcap_log_schema($A);
    $A->query('ALTER TABLE redcap_log_event ADD COLUMN ts BIGINT NULL, ADD COLUMN object_type VARCHAR(128) NULL,
        ADD COLUMN data_values TEXT NULL, ADD KEY ts (ts)');
    $A->query('DROP TABLE IF EXISTS redcap_metadata');
    $A->query('CREATE TABLE redcap_metadata (project_id INT NOT NULL, field_name VARCHAR(100) NOT NULL, field_order FLOAT NULL,
        PRIMARY KEY (project_id, field_name), KEY project_id_fieldorder (project_id, field_order)) ENGINE=InnoDB');
    // The walk writes 2- and 4-byte text. REDCap declares its tables utf8mb4;
    // a database made by the server (CI's MYSQL_DATABASE on MySQL 5.7) is
    // latin1, which refuses that text, so every REDCap table here is made
    // utf8mb4_unicode_ci, as the run's own database would make it.
    $latin = $A->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME LIKE 'redcap\\_%' AND TABLE_COLLATION NOT LIKE 'utf8mb4%'");
    foreach ($latin ? $latin->fetch_all() : array() as $t) {
        $A->query('ALTER TABLE `' . $t[0] . '` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }

    $SECRET = str_repeat('5d', 32);
    $SECRET2 = str_repeat('e1', 32);
    $seeds = max(1, (int) (getenv('UV_WALK_SEEDS') ?: 6));
    $steps = max(1, (int) (getenv('UV_WALK_STEPS') ?: 120));

    /** A module over one connection that records its statements and can act after each. */
    $mkMod = function ($conn) {
        return new class($conn) {
            public $log = array();
            public $inner;
            /** @var callable|null called after each statement, with it */
            public $after = null;
            public function __construct($c) { $this->inner = new UvFlakyModule($c); }
            public function query($sql, $params = array()) {
                $this->log[] = array($sql, $params);
                $t = microtime(true);
                $r = $this->inner->query($sql, $params);
                $k = substr(preg_replace('/\s+/', ' ', $sql), 0, 90);
                $GLOBALS['__walk_time'][$k] = (isset($GLOBALS['__walk_time'][$k]) ? $GLOBALS['__walk_time'][$k] : 0) + microtime(true) - $t;
                if ($this->after !== null) call_user_func($this->after, $sql, $params);
                return $r;
            }
        };
    };
    $mod = $mkMod($A);
    $modB = $mkMod($B);

    // The project's layout. Event 1 holds tok, site and num; event 2 has the
    // form "visit" (tok), which repeats there; event 3 holds num; event 4
    // repeats as a whole and holds tok and site. The data table stores an
    // instance 1 with no instance, as REDCap does.
    $SLOTS = array('1|1|tok', '1|1|site', '1|1|num', '3|1|num', '2|1|tok', '2|2|tok', '2|3|tok', '4|1|tok', '4|2|tok', '4|1|site', '4|2|site');
    $REP = array('tok' => array(2 => 'visit', 4 => ''), 'site' => array(4 => ''));
    $DEF_DAG = array('slot' => 'tok', 'with' => array('site'), 'scope' => 'dag', 'rep' => $REP);
    $DEF_EVT = array('slot' => 'tok', 'with' => array('site'), 'scope' => 'event', 'rep' => $REP);
    // Values a person types, pastes or imports. Each text value has a twin in
    // another letter case or with space around it, so the index's folding
    // and trimming are exercised; the numbers are one number written ways.
    $TEXT = array('A1', 'a1', ' A1 ', "A1\t", "\xC2\xA0A1", "A1\xC2\xA0", "A1\0", 'B-2', 'b-2 ', "\r\nb-2",
        "\xC3\x9Cni", "\xC3\xBCni", "\xF0\x9F\x98\x80x", "\xF0\x9F\x98\x80X", "\xE6\x97\xA5\xE6\x9C\xAC", 'NA', 'na', 'x y', 'x  y',
        str_repeat('Z', 3000), str_repeat('z', 2999) . 'Z', "A1\xE2\x80\x8B", "\xEF\xBB\xBFA1", 'ss', "\xC3\x9F");
    $NUMS = array('7', '7.0', '007', '7.00', '+7', '-0', '0', '0.0', '1e1', '10', '1,5', '1.5', 'seven', ' 7 ', "7\xC2\xA0");
    $SITES = array('S', 's', ' S', 'T', '', "\xC3\x9C");
    $IDS = array('1', '2', '10', '02', 'r1', 'R1', 'r2', 'rec-3', 'Rec-3', "r\xC3\xA9c", "\xE6\x97\xA5-1", "\xF0\x9F\x98\x80", 'x_9', 'zz', 'ZZ', 'a b');

    // ------------------------------------------------------------------
    // Three defects the walk found, pinned one by one (LKE-1 to LKE-3)
    // ------------------------------------------------------------------
    {
        $P = 1900;
        $esc = function ($s) use ($A) { return $A->real_escape_string((string) $s); };
        $at = (int) $A->query('SELECT COALESCE(MAX(log_event_id), 0) FROM redcap_log_event')->fetch_row()[0] + 1000;
        $logP = function ($conn, $rec, $id = null, $type = 'redcap_data') use (&$at, $P, $esc) {
            if ($id === null) { $at += 10; $id = $at; }
            $conn->query(sprintf("INSERT INTO redcap_log_event (log_event_id, project_id, pk, event, ts, object_type) VALUES (%d, %d, '%s', 'UPDATE', %s, '%s')",
                $id, $P, $esc($rec), date('YmdHis'), $type));
            return $id;
        };
        $setP = function ($conn, $rec, $field, $value) use ($P, $esc) {
            $conn->query(sprintf("DELETE FROM redcap_data WHERE project_id = %d AND BINARY record = '%s' AND field_name = '%s'", $P, $esc($rec), $field));
            if ($value !== null) $conn->query(sprintf("INSERT INTO redcap_data (project_id, event_id, record, field_name, `value`) VALUES (%d, 1, '%s', '%s', '%s')",
                $P, $esc($rec), $field, $esc($value)));
        };
        uv_redcap_project($A, $P);
        foreach (array('record_id', 'tok', 'site') as $o => $f) $A->query("INSERT INTO redcap_metadata (project_id, field_name, field_order) VALUES ($P, '$f', " . ($o + 1) . ')');
        // A log table whose every row is recent: here the whole shared log
        // is younger than an hour, as on a new installation, or a log table
        // REDCap has just begun to fill.
        $A->query('CREATE TABLE redcap_log_event4 LIKE redcap_log_event');
        $A->query("UPDATE redcap_projects SET log_event_table = 'redcap_log_event4' WHERE project_id = $P");
        $l4 = function ($rec, $id = null) use (&$at, $A, $P, $esc) {
            if ($id === null) { $at += 10; $id = $at; }
            $A->query(sprintf("INSERT INTO redcap_log_event4 (log_event_id, project_id, pk, event, ts, object_type) VALUES (%d, %d, '%s', 'UPDATE', %s, 'redcap_data')",
                $id, $P, $esc($rec), date('YmdHis')));
            return $id;
        };
        foreach (array('P1' => 'T-1', 'P2' => 'T-2', 'P3' => 'T-1') as $r => $v) { $setP($A, $r, 'tok', $v); $setP($A, $r, 'site', 'S'); $l4($r); }
        $ask = function (array $fm, $v) use ($mod, $P, $SECRET) {
            $ix = new LookupIndex($mod, array('keySecret' => $SECRET));
            $got = $ix->candidates($P, $fm, $v);
            if (is_array($got)) sort($got, SORT_STRING);
            return array($got, $ix->lastProblem());
        };
        $ask(array('tok' => null), 'T-1');
        $ask(array('site' => null), 'S');
        $mod->log = array();
        $got = $ask(array('tok' => null, 'site' => null), 'T-1');
        $resets = array_filter($mod->log, function ($q) { return strpos($q[0], 'SET ready = 0, building_at = 0, gen = gen + 1') !== false; });
        $writes = array_filter($mod->log, function ($q) { return strpos($q[0], 'INSERT INTO ' . Schema::table('lookup_key')) === 0; });
        check('LKE-1: on a log whose every row is newer than an hour, a lookup of two built fields answers from their keys (got ' . json_encode($got) . ')',
            $got[0] === array('P1', 'P3'));
        check('LKE-1: ...and resets no field and writes no key (' . count($resets) . ' resets, ' . count($writes) . ' key writes)', !$resets && !$writes);

        // LKE-2: a log row that becomes visible late, for a record indexed
        // since at a higher position. P2's [site] is saved and logged at a
        // higher position; a lookup indexes P2 there, its [tok] as it stood,
        // because the import that changed [tok] had not committed. Then the
        // import commits: [tok] changes, under a lower log position.
        $late = $at + 5;
        $setP($A, 'P2', 'site', 'S2');
        $l4('P2', $at + 10); $at += 10;
        check('LKE-2: before the late row, T-2 is P2\'s', $ask(array('tok' => null), 'T-2')[0] === array('P2'));
        $setP($A, 'P2', 'tok', 'LATE-2');
        $l4('P2', $late);
        check('LKE-2: a late row of a record indexed since at a higher position is seen (got ' . json_encode($ask(array('tok' => null), 'LATE-2')) . ')',
            $ask(array('tok' => null), 'LATE-2')[0] === array('P2') && $ask(array('tok' => null), 'T-2')[0] === array());

        // LKE-3: the cron builds [tok] with the lock let go; meanwhile another
        // connection saves P3's [tok] and looks it up, which indexes P3 from
        // the new value. The build then writes the key of the value it read.
        $A->query('UPDATE ' . Schema::table('lookup_field') . ' SET wanted_at = ' . time() . ', built_at = 1' . " WHERE project_id = $P AND field_name = 'tok'");
        $fired = false;
        $mod->after = function ($sql) use (&$fired, $B, $modB, $P, $SECRET, $setP, &$at, $esc) {
            if ($fired || strpos($sql, 'SELECT record, event_id, `value` FROM redcap_data WHERE project_id = ? AND field_name = ?') !== 0) return;
            $fired = true;
            $setP($B, 'P3', 'tok', 'NEW-3');
            $at += 10;
            $B->query(sprintf("INSERT INTO redcap_log_event4 (log_event_id, project_id, pk, event, ts, object_type) VALUES (%d, %d, 'P3', 'UPDATE', %s, 'redcap_data')",
                $at, $P, date('YmdHis')));
            (new LookupIndex($modB, array('keySecret' => $SECRET)))->candidates($P, array('tok' => null), 'NEW-3');
        };
        $r = (new LookupIndex($mod, array('keySecret' => $SECRET)))->maintain(time() + 60);
        $mod->after = null;
        check('LKE-3: the cron built [tok] while another connection saved and looked up (got ' . json_encode(array($fired, $r['built'])) . ')', $fired && $r['built'] === 1);
        check('LKE-3: ...and the key of the value the build had read is gone (got ' . json_encode($ask(array('tok' => null), 'T-1')) . ')',
            $ask(array('tok' => null), 'T-1')[0] === array('P1') && $ask(array('tok' => null), 'NEW-3')[0] === array('P3'));

        // LKE-3 for a composite entry ([tok] with [site], scope dag): the
        // cron rebuilds it with the lock let go; meanwhile another connection
        // saves P1's [tok] and looks the pair up, which indexes P1 from the
        // new value. The build then writes the key of the pair it read.
        $cdef = array('slot' => 'tok', 'with' => array('site'), 'scope' => 'dag', 'rep' => array());
        $askC = function ($m, $v) use ($mod, $P, $SECRET, $cdef) {
            $ix = new LookupIndex($m === null ? $mod : $m, array('keySecret' => $SECRET));
            $got = $ix->compositeCandidates($P, $cdef, array('value' => $v, 'with' => array('site' => 'S'), 'dag' => ''));
            if (is_array($got)) sort($got, SORT_STRING);
            return array($got, $ix->lastProblem());
        };
        check('LKE-3 composite: before the build, T-1 at site S is P1\'s (got ' . json_encode($askC(null, 'T-1')) . ')', $askC(null, 'T-1')[0] === array('P1'));
        $A->query('UPDATE ' . Schema::table('lookup_field') . ' SET wanted_at = ' . time() . ', built_at = 1'
            . " WHERE project_id = $P AND field_name LIKE '#%'");
        $started = false;
        $firedC = false;
        $mod->after = function ($sql) use (&$started, &$firedC, $B, $modB, $P, $setP, &$at, $askC) {
            if (strpos($sql, 'ON DUPLICATE KEY UPDATE spec = VALUES(spec), ready = VALUES(ready), gen = VALUES(gen),') !== false) $started = true;
            if (!$started || $firedC || strpos($sql, 'SELECT record, field_name, `value`, event_id, instance FROM redcap_data WHERE project_id = ? AND record IN (') !== 0) return;
            $firedC = true;
            $setP($B, 'P1', 'tok', 'NEW-1');
            $at += 10;
            $B->query(sprintf("INSERT INTO redcap_log_event4 (log_event_id, project_id, pk, event, ts, object_type) VALUES (%d, %d, 'P1', 'UPDATE', %s, 'redcap_data')",
                $at, $P, date('YmdHis')));
            $askC($modB, 'NEW-1');
        };
        $r = (new LookupIndex($mod, array('keySecret' => $SECRET)))->maintain(time() + 60);
        $mod->after = null;
        check('LKE-3 composite: the cron built the entry while another connection saved and looked up (got ' . json_encode(array($firedC, $r['built'])) . ')',
            $firedC && $r['built'] === 1);
        check('LKE-3 composite: ...and the key of the pair the build had read is gone (got ' . json_encode(array($askC(null, 'T-1'), $askC(null, 'NEW-1'))) . ')',
            $askC(null, 'T-1')[0] === array() && $askC(null, 'NEW-1')[0] === array('P1'));
        $A->query("UPDATE redcap_projects SET log_event_table = 'redcap_log_event' WHERE project_id = $P");
        $A->query('DROP TABLE redcap_log_event4');
    }

    // ------------------------------------------------------------------
    // The walk
    // ------------------------------------------------------------------
    $walk = function ($seed) use ($A, $B, $mod, $modB, $mkMod, $SECRET, $SECRET2, $steps, $SLOTS, $REP, $DEF_DAG, $DEF_EVT, $TEXT, $NUMS, $SITES, $IDS) {
        mt_srand($seed);
        $pid = 2000 + 10 * ($seed % 50);
        $nb = $pid + 1;
        foreach (array($pid, $nb) as $p) {
            $A->query("DELETE FROM redcap_projects WHERE project_id = $p");
            uv_redcap_project($A, $p);
            $A->query("DELETE FROM redcap_metadata WHERE project_id = $p");
            foreach (array('record_id', 'tok', 'site', 'num', 'other') as $o => $f) {
                $A->query("INSERT INTO redcap_metadata (project_id, field_name, field_order) VALUES ($p, '$f', " . ($o + 1) . ')');
            }
            $A->query("DELETE FROM redcap_data WHERE project_id = $p");
            $A->query("DELETE FROM redcap_log_event WHERE project_id = $p");
            (new LookupIndex($mod, array('keySecret' => $SECRET)))->forgetProject($p);
        }
        $problems = array();
        $trace = array();
        $answered = 0;
        $silent = array();
        $logId = (int) $A->query('SELECT COALESCE(MAX(log_event_id), 0) FROM redcap_log_event')->fetch_row()[0];
        $logId = (int) (ceil(($logId + 1) / 10) * 10);
        $usedIds = array();

        // The model: pid => record => "event|instance|field" => value; and each record's group.
        $cells = array($pid => array(), $nb => array());
        $dags = array($pid => array(), $nb => array());

        $esc = function ($s) use ($A) { return $A->real_escape_string((string) $s); };
        $put = function ($conn, $p, $rec, $slot, $value) use ($esc) {
            list($e, $i, $f) = explode('|', $slot, 3);
            $inst = (int) $i <= 1 ? 'instance IS NULL' : 'instance = ' . (int) $i;
            $conn->query(sprintf("DELETE FROM redcap_data WHERE project_id = %d AND event_id = %d AND BINARY record = '%s' AND field_name = '%s' AND %s",
                $p, (int) $e, $esc($rec), $esc($f), $inst));
            if ($value !== null) {
                $conn->query(sprintf("INSERT INTO redcap_data (project_id, event_id, record, field_name, `value`, instance) VALUES (%d, %d, '%s', '%s', '%s', %s)",
                    $p, (int) $e, $esc($rec), $esc($f), $esc($value), (int) $i <= 1 ? 'NULL' : (int) $i));
            }
        };
        $logRow = function ($conn, $p, $pk, $type = 'redcap_data', $dv = null, $id = null) use (&$logId, &$usedIds, $esc) {
            if ($id === null) { $logId += 10; $id = $logId; }
            $usedIds[$id] = true;
            $conn->query(sprintf("INSERT INTO redcap_log_event (log_event_id, project_id, pk, event, ts, object_type, data_values) VALUES (%d, %d, %s, 'UPDATE', %s, '%s', %s)",
                $id, $p, $pk === null ? 'NULL' : "'" . $esc($pk) . "'", date('YmdHis'), $esc($type), $dv === null ? 'NULL' : "'" . $esc($dv) . "'"));
            return $id;
        };
        $setCell = function ($conn, $p, $rec, $slot, $value) use (&$cells, $put) {
            $put($conn, $p, $rec, $slot, $value);
            if ($value === null) unset($cells[$p][$rec][$slot]);
            else $cells[$p][$rec][$slot] = $value;
        };
        $setDag = function ($conn, $p, $rec, $dag) use (&$dags, $put) {
            $put($conn, $p, $rec, '1|1|__GROUPID__', $dag === '' ? null : $dag);
            $dags[$p][$rec] = $dag;
        };
        $pick = function (array $a) { return $a[mt_rand(0, count($a) - 1)]; };
        $valueFor = function ($slot) use ($pick, $TEXT, $NUMS, $SITES) {
            $f = explode('|', $slot)[2];
            if ($f === 'num') return $pick($NUMS);
            if ($f === 'site') return $pick($SITES);
            return $pick($TEXT);
        };
        $alive = function ($p) use (&$cells) { return array_map('strval', array_keys($cells[$p])); };
        $newRecord = function ($conn, $p, $id) use (&$cells, &$dags, $setCell, $setDag, $put, $valueFor, $pick, $SLOTS, $logRow) {
            $cells[$p][$id] = array();
            $put($conn, $p, $id, '1|1|record_id', $id);
            foreach ($SLOTS as $slot) {
                if (mt_rand(0, 2) === 0) continue;
                $v = $valueFor($slot);
                if ($v !== '') $setCell($conn, $p, $id, $slot, $v);
            }
            $setDag($conn, $p, $id, $pick(array('', '21', '22')));
            $logRow($conn, $p, $id);
        };

        // ---- the truths, read from the model, never from the index ----
        $bytes = function (array $recs) { $recs = array_values(array_unique(array_map('strval', $recs))); sort($recs, SORT_STRING); return $recs; };
        $truthPlain = function ($p, array $fieldMarks, $value) use (&$cells, $bytes) {
            $out = array();
            foreach ($cells[$p] as $rec => $cs) {
                foreach ($cs as $slot => $v) {
                    $f = explode('|', $slot, 3)[2];
                    if (!array_key_exists($f, $fieldMarks)) continue;
                    if (Logic::lookupKey($v, true, $fieldMarks[$f]) === Logic::lookupKey($value, true, $fieldMarks[$f])) { $out[] = (string) $rec; break; }
                }
            }
            return $bytes($out);
        };
        // The entries a composite reads, written out here from the layout and
        // not from LookupIndex::compositeMaterials: event 1's row; each visit
        // instance of event 2, whose row holds no site; each instance of
        // event 4, with its own site.
        $entries = function ($cs) {
            $out = array();
            $get = function ($k) use ($cs) { return isset($cs[$k]) ? $cs[$k] : ''; };
            $out[] = array('event' => '1', 'tok' => $get('1|1|tok'), 'site' => $get('1|1|site'));
            foreach (array(1, 2, 3) as $k) if (isset($cs["2|$k|tok"])) $out[] = array('event' => '2', 'tok' => $cs["2|$k|tok"], 'site' => '');
            foreach (array(1, 2) as $k) if (isset($cs["4|$k|tok"]) || isset($cs["4|$k|site"])) {
                $out[] = array('event' => '4', 'tok' => $get("4|$k|tok"), 'site' => $get("4|$k|site"));
            }
            return $out;
        };
        $truthComp = function ($p, $scope, $value, $site, $where) use (&$cells, &$dags, $entries, $bytes) {
            $kv = Logic::lookupKey($value, true, null);
            $ks = Logic::lookupKey($site, true, null);
            $out = array();
            foreach ($cells[$p] as $rec => $cs) {
                $dag = isset($dags[$p][$rec]) ? (string) $dags[$p][$rec] : '';
                if ($scope === 'dag' && $dag !== (string) $where) continue;
                foreach ($entries($cs) as $en) {
                    if (Logic::lookupTrim($en['tok']) === '') continue;
                    if ($scope === 'event' && $en['event'] !== (string) $where) continue;
                    if (Logic::lookupKey($en['tok'], true, null) === $kv && Logic::lookupKey($en['site'], true, null) === $ks) { $out[] = (string) $rec; break; }
                }
            }
            return $bytes($out);
        };

        // ---- one request asks, and the answer is held to the truth ----
        $okWhy = array('building', 'cron', 'no-cron', 'cooldown', 'behind');
        $strict = false;
        $fieldRows = function () use ($A, $pid) {
            $out = array();
            $q = $A->query('SELECT field_name, ready, gen, building_at, wanted_at, built_at, spec FROM ' . Schema::table('lookup_field') . " WHERE project_id = $pid");
            while ($r = $q->fetch_row()) $out[] = array(substr($r[0], 0, 12), (int) $r[1], (int) $r[2], $r[3] > 0 ? time() - (int) $r[3] : 0, (int) $r[4], $r[5] > 0 ? time() - (int) $r[5] : 0, substr($r[6], -8));
            return json_encode($out);
        };
        $judge = function ($what, $got, $want, $ix, $sorted = true) use (&$problems, &$answered, &$silent, &$strict, $okWhy, $bytes, $fieldRows) {
            if ($got === null) {
                $why = $ix->lastProblem();
                $silent[$why] = isset($silent[$why]) ? $silent[$why] + 1 : 1;
                if ($strict || !in_array($why, $okWhy, true)) $problems[] = "$what gave no answer, for '" . json_encode($why) . "' (fields: name, ready, gen, building for s, wanted, built s ago, spec: " . $fieldRows() . ')';
                return;
            }
            $answered++;
            if ($sorted) $got = $bytes($got);
            if ($got !== $want) {
                $problems[] = "$what answered " . json_encode(array_map('bin2hex', $got)) . ', the data table holds ' . json_encode(array_map('bin2hex', $want))
                    . ' (missing ' . json_encode(array_map('bin2hex', array_values(array_diff($want, $got)))) . ', extra '
                    . json_encode(array_map('bin2hex', array_values(array_diff($got, $want)))) . ')';
            }
        };
        $pages = function ($ix, callable $page, $size) {
            $after = '';
            $seen = array();
            for ($n = 0; $n < 400; $n++) {
                $pg = $page($ix, $after, $size);
                if ($pg === null) return null;
                foreach ($pg as $r) $seen[] = (string) $r;
                if ($size === 0 || count($pg) < $size) return $seen;
                $after = (string) end($pg);
            }
            return array('(more than 400 pages)');
        };
        $held = function ($p, $field) use (&$cells) {
            $vals = array();
            foreach ($cells[$p] as $cs) foreach ($cs as $slot => $v) if (explode('|', $slot, 3)[2] === $field && Logic::lookupTrim($v) !== '') $vals[] = $v;
            return $vals;
        };
        $probe = function ($label, $secret = null) use ($pid, $mod, $SECRET, $judge, $pages, $held, $pick, $TEXT, $NUMS, $truthPlain, $truthComp, $DEF_DAG, $DEF_EVT, &$cells, &$dags, $entries) {
            $secret = $secret === null ? $SECRET : $secret;
            $mk = function () use ($mod, $secret) { return new LookupIndex($mod, array('keySecret' => $secret)); };
            $toks = $held($pid, 'tok');
            $vals = array($pick($TEXT));
            if ($toks) { $vals[] = $pick($toks); $vals[] = $pick($toks); }
            foreach ($vals as $v) {
                if (Logic::lookupTrim($v) === '') continue;
                $ix = $mk();
                $judge("$label: [tok] " . json_encode(bin2hex($v)), $ix->candidates($pid, array('tok' => null), $v), $truthPlain($pid, array('tok' => null), $v), $ix);
            }
            $v = $toks ? $pick($toks) : $pick($TEXT);
            $ix = $mk();
            $judge("$label: [tok] or [site] " . json_encode(bin2hex($v)), $ix->candidates($pid, array('tok' => null, 'site' => null), $v),
                $truthPlain($pid, array('tok' => null, 'site' => null), $v), $ix);
            $nums = $held($pid, 'num');
            $v = $nums && mt_rand(0, 1) ? $pick($nums) : $pick($NUMS);
            if (Logic::lookupTrim($v) !== '') {
                $ix = $mk();
                $judge("$label: [num] as numbers " . json_encode($v), $ix->candidates($pid, array('num' => 'point'), $v), $truthPlain($pid, array('num' => 'point'), $v), $ix);
            }
            // A page at a time, in byte order.
            $v = $toks ? $pick($toks) : $pick($TEXT);
            $size = $pick(array(0, 1, 2, 3, 7));
            $ix = $mk();
            $got = $pages($ix, function ($ix, $after, $size) use ($pid, $v) { return $ix->fieldCandidates($pid, 'tok', null, $v, $after, $size); }, $size);
            $judge("$label: [tok] in pages of $size " . json_encode(bin2hex($v)), $got, $truthPlain($pid, array('tok' => null), $v), $ix, false);
            // The composite entries, from an entry a record holds (or none).
            $all = array();
            foreach ($cells[$pid] as $rec => $cs) {
                foreach ($entries($cs) as $en) {
                    if (Logic::lookupTrim($en['tok']) !== '') $all[] = $en + array('dag' => isset($dags[$pid][$rec]) ? (string) $dags[$pid][$rec] : '');
                }
            }
            $en = $all && mt_rand(0, 4) > 0 ? $pick($all) : array('event' => '1', 'tok' => $pick($TEXT), 'site' => 'S', 'dag' => '21');
            if (mt_rand(0, 3) === 0) $en['site'] = strtolower($en['site']) . ' ';
            if (Logic::lookupTrim($en['tok']) !== '') {
                $ix = $mk();
                $got = $pages($ix, function ($ix, $after, $size) use ($pid, $en, $DEF_DAG) {
                    return $ix->compositeCandidates($pid, $DEF_DAG, array('value' => $en['tok'], 'with' => array('site' => $en['site']), 'dag' => $en['dag']), $after, $size);
                }, $size);
                $judge("$label: composite by group " . json_encode(array(bin2hex($en['tok']), $en['site'], $en['dag'])), $got,
                    $truthComp($pid, 'dag', $en['tok'], $en['site'], $en['dag']), $ix, false);
                $ix = $mk();
                $got = $ix->compositeCandidates($pid, $DEF_EVT, array('value' => $en['tok'], 'with' => array('site' => $en['site']), 'event' => $en['event']));
                $judge("$label: composite by event " . json_encode(array(bin2hex($en['tok']), $en['site'], $en['event'])), $got,
                    $truthComp($pid, 'event', $en['tok'], $en['site'], $en['event']), $ix, false);
            }
        };

        // A project to start from: eight records, with the project next door.
        foreach (array($pid, $nb) as $p) {
            for ($i = 0; $i < 8; $i++) {
                $id = $IDS[mt_rand(0, count($IDS) - 1)];
                if (!isset($cells[$p][$id])) $newRecord($A, $p, $id);
            }
        }
        $probe('start');

        for ($step = 1; $step <= $steps && !$problems; $step++) {
            $mod->log = array();
            $op = mt_rand(0, 99);
            $recs = $alive($pid);
            $rec = $recs ? $recs[mt_rand(0, count($recs) - 1)] : null;
            $what = '';
            if ($op < 26 && $rec !== null) {
                $slot = $pick($SLOTS);
                $v = mt_rand(0, 6) === 0 ? null : $valueFor($slot);
                if ($v === '') $v = null;
                $setCell($A, $pid, $rec, $slot, $v);
                $logRow($A, $pid, $rec);
                $what = 'save ' . bin2hex($rec) . " $slot = " . json_encode($v === null ? null : bin2hex($v));
            } elseif ($op < 33) {
                $free = array_values(array_diff($IDS, $recs));
                if (!$free) continue;
                $id = $pick($free);
                $newRecord($A, $pid, $id);
                $what = 'new record ' . bin2hex($id);
            } elseif ($op < 39 && $rec !== null) {
                $A->query(sprintf("DELETE FROM redcap_data WHERE project_id = %d AND BINARY record = '%s'", $pid, $esc($rec)));
                unset($cells[$pid][$rec], $dags[$pid][$rec]);
                $logRow($A, $pid, $rec);
                $what = 'delete ' . bin2hex($rec);
            } elseif ($op < 44 && $rec !== null) {
                $free = array_values(array_diff($IDS, $recs));
                if (!$free) continue;
                $new = $pick($free);
                $A->query(sprintf("UPDATE redcap_data SET record = '%s' WHERE project_id = %d AND BINARY record = '%s'", $esc($new), $pid, $esc($rec)));
                $A->query(sprintf("UPDATE redcap_data SET `value` = '%s' WHERE project_id = %d AND BINARY record = '%s' AND field_name = 'record_id'", $esc($new), $pid, $esc($new)));
                $cells[$pid][$new] = $cells[$pid][$rec];
                $dags[$pid][$new] = isset($dags[$pid][$rec]) ? $dags[$pid][$rec] : '';
                unset($cells[$pid][$rec], $dags[$pid][$rec]);
                // REDCap logs a rename once, with one id in pk and the other in the values.
                $byOld = mt_rand(0, 1) === 0;
                $logRow($A, $pid, $byOld ? $rec : $new, 'redcap_data', "record_id = '" . ($byOld ? $new : $rec) . "'");
                $what = 'rename ' . bin2hex($rec) . ' to ' . bin2hex($new) . ($byOld ? ' (logged under the old id)' : ' (logged under the new id)');
            } elseif ($op < 50 && $rec !== null) {
                $g = $pick(array('', '21', '22'));
                $setDag($A, $pid, $rec, $g);
                $logRow($A, $pid, $rec);
                $what = 'group of ' . bin2hex($rec) . ' = ' . json_encode($g);
            } elseif ($op < 54 && $rec !== null) {
                $e = $pick(array('2', '4'));
                $k = $e === '2' ? mt_rand(1, 3) : mt_rand(1, 2);
                foreach (array('tok', 'site') as $f) {
                    if (isset($cells[$pid][$rec]["$e|$k|$f"])) $setCell($A, $pid, $rec, "$e|$k|$f", null);
                }
                $logRow($A, $pid, $rec);
                $what = 'delete instance ' . $k . ' of event ' . $e . ' of ' . bin2hex($rec);
            } elseif ($op < 58 && $rec !== null) {
                // A log row that becomes visible late, below rows with higher
                // ids, but inside the window (above its oldest sample).
                $sr = $A->query('SELECT samples, synced_id FROM ' . Schema::table('lookup_sync') . " WHERE project_id = $pid")->fetch_row();
                $from = 0;
                if ($sr) {
                    $j = json_decode((string) $sr[0], true);
                    $s = isset($j['s']) && is_array($j['s']) ? $j['s'] : array();
                    $start = 0;
                    foreach ($s as $i => $smp) if ((int) $smp[0] <= time() - LookupIndex::OVERLAP) $start = $i;
                    $from = isset($s[$start][1]) ? (int) $s[$start][1] : 0;
                }
                $gap = null;
                for ($try = 0; $try < 30; $try++) {
                    $cand = $logId - 10 * mt_rand(0, 6) - mt_rand(1, 9);
                    if ($cand > $from && !isset($usedIds[$cand])) { $gap = $cand; break; }
                }
                if ($gap === null) continue;
                $slot = $pick($SLOTS);
                $v = $valueFor($slot);
                $setCell($A, $pid, $rec, $slot, $v === '' ? null : $v);
                $logRow($A, $pid, $rec, 'redcap_data', null, $gap);
                $what = 'late log row ' . $gap . ' (window from ' . $from . ', top ' . $logId . '): save ' . bin2hex($rec) . " $slot = " . json_encode(bin2hex($v));
            } elseif ($op < 61) {
                $f = $pick(array('tok', 'site', 'num', 'other', 'gone_field'));
                $logRow($A, $pid, $f, 'redcap_metadata');
                $what = 'data dictionary change naming ' . $f;
            } elseif ($op < 66) {
                $r = (new LookupIndex($mod, array('keySecret' => $SECRET)))->maintain(time() + 60);
                if (!empty($r['why']['error']) || !empty($r['why']['lock'])) $problems[] = 'the cron pass met ' . json_encode($r['why']);
                $what = 'cron ' . json_encode($r);
            } elseif ($op < 69) {
                $A->query('UPDATE ' . Schema::table('lookup_field') . ' SET built_at = GREATEST(0, CAST(built_at AS SIGNED) - ' . (LookupIndex::REBUILD_AFTER + 1)
                    . ") WHERE project_id = $pid AND built_at > 0");
                $what = 'every field a week old';
            } elseif ($op < 73) {
                // Time passes: every clock the index keeps moves back.
                $by = mt_rand(200, 1500);
                $sr = $A->query('SELECT samples FROM ' . Schema::table('lookup_sync') . " WHERE project_id = $pid")->fetch_row();
                if ($sr) {
                    $j = json_decode((string) $sr[0], true);
                    if (isset($j['s']) && is_array($j['s'])) {
                        foreach ($j['s'] as $i => $smp) $j['s'][$i][0] = (int) $smp[0] - $by;
                        $A->query('UPDATE ' . Schema::table('lookup_sync') . " SET samples = '" . $esc(json_encode($j)) . "', build_after = GREATEST(0, CAST(build_after AS SIGNED) - $by) WHERE project_id = $pid");
                    }
                }
                foreach (array('built_at', 'building_at', 'wanted_at', 'asked_at') as $c) {
                    $A->query('UPDATE ' . Schema::table('lookup_field') . " SET $c = GREATEST(1, CAST($c AS SIGNED) - $by) WHERE project_id = $pid AND $c > 0");
                }
                $what = 'time passes: ' . $by . ' s';
            } elseif ($op < 76) {
                // A lookup that may build nothing itself: the field waits for the cron.
                $ix = new LookupIndex($mod, array('keySecret' => $SECRET, 'liveBuildRows' => 2));
                $v = $pick($TEXT);
                $got = $ix->candidates($pid, array('tok' => null), $v);
                $judge('a lookup that leaves the build to the cron', $got, $truthPlain($pid, array('tok' => null), $v), $ix);
                $what = 'a lookup that leaves builds to the cron (' . json_encode($ix->lastProblem()) . ')';
            } elseif ($op < 79) {
                // Another secret: its keys are its own; answers stay exact.
                $probe("step $step under another secret", $SECRET2);
                $what = 'lookups under another secret';
            } elseif ($op < 84) {
                $nrecs = $alive($nb);
                if ($nrecs && mt_rand(0, 1)) {
                    $r2 = $pick($nrecs);
                    $setCell($A, $nb, $r2, '1|1|tok', $pick($TEXT));
                    $logRow($A, $nb, $r2);
                } else {
                    $free = array_values(array_diff($IDS, $nrecs));
                    if (!$free) continue;
                    $newRecord($A, $nb, $pick($free));
                }
                $what = 'a change in the project next door';
            } elseif ($op < 88 && $rec !== null) {
                // Another connection saves while this request's build reads the
                // data table (the field is a week old, so the lookup builds it again).
                $A->query('UPDATE ' . Schema::table('lookup_field') . ' SET built_at = GREATEST(0, CAST(built_at AS SIGNED) - ' . (LookupIndex::REBUILD_AFTER + 1)
                    . ") WHERE project_id = $pid AND field_name = 'tok' AND built_at > 0");
                $slot = $pick(array('1|1|tok', '2|1|tok', '4|2|tok'));
                $v = $pick($TEXT);
                $fired = false;
                $mod->after = function ($sql) use (&$fired, $B, $pid, $rec, $slot, $v, $setCell, $logRow) {
                    if ($fired || strpos($sql, 'SELECT record, event_id, `value` FROM redcap_data WHERE project_id = ? AND field_name = ?') !== 0) return;
                    $fired = true;
                    $setCell($B, $pid, $rec, $slot, $v);
                    $logRow($B, $pid, $rec);
                };
                $ix = new LookupIndex($mod, array('keySecret' => $SECRET));
                $ix->candidates($pid, array('tok' => null), 'A1');
                $mod->after = null;
                if (!$fired) { $setCell($A, $pid, $rec, $slot, $v); $logRow($A, $pid, $rec); }
                $what = 'a save by another connection while ' . ($fired ? 'a build read' : 'no build ran') . ': ' . bin2hex($rec) . " $slot";
            } elseif ($op < 92 && $rec !== null) {
                // The cron builds with the project's lock let go; another
                // connection saves and looks up meanwhile.
                $A->query('UPDATE ' . Schema::table('lookup_field') . ' SET wanted_at = ' . time() . ", ready = ready WHERE project_id = $pid AND field_name = 'tok'");
                $A->query('UPDATE ' . Schema::table('lookup_field') . ' SET built_at = GREATEST(0, CAST(built_at AS SIGNED) - ' . (LookupIndex::REBUILD_AFTER + 1)
                    . ") WHERE project_id = $pid AND field_name = 'tok' AND built_at > 0");
                $slot = $pick(array('1|1|tok', '2|2|tok', '4|1|tok'));
                $v = $pick($TEXT);
                $fired = false;
                $mod->after = function ($sql) use (&$fired, $B, $modB, $pid, $rec, $slot, $v, $setCell, $logRow, $SECRET, $judge, $truthPlain, $step) {
                    if ($fired || strpos($sql, 'SELECT record, event_id, `value` FROM redcap_data WHERE project_id = ? AND field_name = ?') !== 0) return;
                    $fired = true;
                    $setCell($B, $pid, $rec, $slot, $v);
                    $logRow($B, $pid, $rec);
                    $ixB = new LookupIndex($modB, array('keySecret' => $SECRET));
                    $judge("step $step: a lookup by another connection while the cron builds", $ixB->candidates($pid, array('tok' => null), $v),
                        $truthPlain($pid, array('tok' => null), $v), $ixB);
                };
                $r = (new LookupIndex($mod, array('keySecret' => $SECRET)))->maintain(time() + 60);
                $mod->after = null;
                if (!$fired) { $setCell($A, $pid, $rec, $slot, $v); $logRow($A, $pid, $rec); }
                $what = 'a save and a lookup by another connection while the cron ' . ($fired ? 'built' : 'had nothing to build') . ' ' . json_encode($r);
            } elseif ($op < 95) {
                // A request that died in a build: the field is marked as being built, by nobody.
                $f = $pick(array('tok', 'site', 'num'));
                $A->query('UPDATE ' . Schema::table('lookup_field') . ' SET building_at = ' . time() . " WHERE project_id = $pid AND field_name = '$f'");
                $what = 'a build of ' . $f . ' died';
            } else {
                $what = 'nothing';
            }
            $what = preg_replace_callback('/[0-9a-f]{40,}/', function ($m) { return substr($m[0], 0, 16) . '...(' . strlen($m[0]) / 2 . ' bytes)'; }, $what);
            $trace[] = "$step $what";
            if (getenv('UV_WALK_ECHO')) fwrite(STDERR, "  $step " . substr($what, 0, 160) . " (" . round(microtime(true) - $GLOBALS['__walk_t0'], 1) . " s)\n");
            $probe("step $step ($what)");
        }

        // The cron finishes what waits for it; then every entry answers.
        if (!$problems) {
            $A->query('UPDATE ' . Schema::table('lookup_field') . ' SET building_at = GREATEST(1, CAST(building_at AS SIGNED) - ' . (LookupIndex::BUILD_STALE + 1)
                . ") WHERE project_id = $pid AND building_at > 0");
            $A->query('UPDATE ' . Schema::table('lookup_sync') . ' SET build_after = 0 WHERE project_id = ' . $pid);
            for ($k = 0; $k < 3; $k++) (new LookupIndex($mod, array('keySecret' => $SECRET)))->maintain(time() + 60);
            $before = $answered;
            $silentBefore = $silent;
            for ($k = 0; $k < 4; $k++) $probe("end $k");
            $late = array();
            foreach ($silent as $w => $c) if ($c > (isset($silentBefore[$w]) ? $silentBefore[$w] : 0)) $late[$w] = $c - (isset($silentBefore[$w]) ? $silentBefore[$w] : 0);
            // Each probe builds at most one entry, so the first may wait; the last must not.
            if ($answered === $before) $problems[] = 'after the cron, no entry answered (' . json_encode($late) . ')';
            // After the cron and four lookups every entry is built: no answer is a broken promise.
            $strict = true;
            $probe('end, built');
            $strict = false;
        }
        if ($problems && getenv('UV_WALK_TRACE')) $problems[] = "\n    " . implode("\n    ", array_slice($trace, -30));
        return array($problems, $answered, $silent);
    };

    $t0 = microtime(true);
    $GLOBALS['__walk_t0'] = $t0;
    $answeredAll = 0;
    $silentAll = array();
    $one = (int) getenv('UV_WALK_SEED');
    for ($s = 1; $s <= ($one ? 1 : $seeds); $s++) {
        $seed = $one ? $one : 7000 + 131 * $s;
        list($pr, $ans, $sil) = $walk($seed);
        $answeredAll += $ans;
        foreach ($sil as $w => $c) $silentAll[$w] = (isset($silentAll[$w]) ? $silentAll[$w] : 0) + $c;
        check('lookup walk: seed ' . $seed . ', ' . $steps . ' steps: every answer is what the data table holds'
            . ($pr ? ' (' . implode(' | ', array_slice($pr, 0, 3)) . ')' : ''), !$pr);
    }
    check('lookup walk: the index answered most lookups (' . $answeredAll . ' answers; no answer: ' . json_encode($silentAll) . ')',
        $answeredAll > 10 * $seeds * 4);
    if (getenv('UV_WALK_ECHO')) { arsort($GLOBALS['__walk_time']); foreach (array_slice($GLOBALS['__walk_time'], 0, 12, true) as $k => $t) fwrite(STDERR, '  ' . round($t, 2) . " s  $k
"); }
    echo '  lookup walk: ' . $seeds . ' x ' . $steps . ' steps in ' . round(microtime(true) - $t0, 1) . " s\n";

    $A->query('DROP TABLE IF EXISTS redcap_metadata');
}
