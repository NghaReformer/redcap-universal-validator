<?php
/**
 * tests/mysql/cases/perf.php — what one request costs, counted.
 *
 * WHY STATEMENTS AND NOT SECONDS. The review measured the fixed cost of a
 * scan-work request at about 1.8 s against a 3.0 s work budget (P1), and the
 * cause was the shape of the traffic, not any one slow query: the entitlement
 * and the whole plan built twice per request (M12), every capability probe run
 * twice, eleven information_schema reads to establish that the tables exist
 * (M11), the change log opened four times, and the record census read by
 * promotion and again by the status that followed it (P11). A timing threshold
 * on a shared runner is noise; a statement count is a property of the code.
 * Every bound below fails when one of those duplications comes back.
 *
 * THROUGH THE COMPOSITION ROOT. Every statement here is sent by ScanService and
 * the real classes it assembles - the store, the worker, the planner, catch-up,
 * the finalizer, the rollup - over a real server. Only the framework edge is a
 * stand-in: the module's query(), which counts what passes through it, and its
 * durableScanContext(), which hands back a fixed rule list (building a plan
 * needs a data dictionary, and what is counted here is how many times the
 * service ASKS for one).
 *
 * THE BOUNDS ARE THE MEASURED COUNTS, NOT A BUDGET WITH HEADROOM. A change that
 * adds a statement to a poll should have to change this file and say why. The
 * worker's own statements are inside the work totals, so a store change that
 * adds one to a batch shows here as well; that is the point of counting the
 * request rather than the parts.
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

use INSPIRE\UniversalValidator\Scan\Schema;
use INSPIRE\UniversalValidator\Scan\ScanService;
use INSPIRE\UniversalValidator\Scan\ScanStore;

require_once __DIR__ . '/../../support/raw_rights.php';

// ScanService builds a CatchUp for every work request; nothing else in this
// suite does, so the shared bootstrap does not load it.
require_once __DIR__ . '/../../../php/Scan/CatchUp.php';

if (!class_exists('UvPerfModule', false)) {
    /** A designer with full export rights on the one instrument the rule lives on. */
    class UvPerfUser
    {
        public function hasDesignRights() { return true; }
        public function getRights($pid = null)
        {
            return \raw_rights(array('design' => true, 'data_export_tool' => '1', 'group_id' => null,
                         'forms' => array('demographics' => '1')));
        }
        public function getUsername() { return 'alice'; }
    }

    /**
     * The framework edge, and a counter on it.
     *
     * query() forwards to the real connection, as UvDagModule does, and keeps
     * the text of every statement. Everything ScanService sends goes through
     * here - ModuleDb wraps this, and Schema and ScanCapabilities call it
     * directly - so the log is the request's whole database traffic.
     */
    class UvPerfModule
    {
        private $c;
        private $pid;
        /** @var string[] every statement, in order */
        public $log = array();
        /**
         * @var int how many plans production would BUILD for what the service
         * asked. UniversalValidator::scanPlan() keeps a plan in the request's
         * memo under the project, the group, the value ceiling, the form-rights
         * flag and the user, so a second ask with the same memo and key is no
         * second plan. Since W11A-N3 every verb asks for the reader's planning
         * context before it reads the run row, and the run's entitlement after
         * it is that plan again; `asks` counts both.
         */
        public $plans = 0;
        /** @var int how many times the service asked for a context */
        public $asks = 0;

        public function __construct($c, $pid) { $this->c = $c; $this->pid = (int) $pid; }

        public function query($sql, $params = array())
        {
            $this->log[] = $sql;
            if (!$params) return $this->c->query($sql);
            $st = $this->c->prepare($sql);
            bindAll($st, array_values($params));
            $st->execute();
            $r = $st->get_result();
            return $r === false ? true : $r;
        }

        public function getSystemSetting($k)
        {
            if ($k === ScanService::SYS_FLAG) return '1';
            if ($k === 'log-hmac-key') return 'perf-secret-key';
            return null;
        }
        public function getProjectSetting($k, $pid = null)
        {
            return $k === ScanService::PROJ_FLAG ? '1' : null;
        }
        public function getUser() { return new UvPerfUser(); }
        public function log($event, $context = array()) { return 1; }

        /**
         * One rule on one instrument, and a read and an evaluator for it.
         *
         * The evaluator stores one finding per record, so the run carries
         * detail rows and the finishing phases have something to summarise.
         */
        public function durableScanContext($pid, array $opts = array(), $dag = null)
        {
            $this->asks++;
            $memo = (isset($opts['memo']) && $opts['memo'] instanceof \ArrayObject) ? $opts['memo'] : null;
            $key = 'counted|' . json_encode(array((int) $pid, $dag === null ? null : (string) $dag,
                isset($opts['valueCeiling']) ? (string) $opts['valueCeiling'] : null,
                !empty($opts['enforceFormRights']), 'alice'));
            if ($memo === null || !isset($memo[$key])) {
                $this->plans++;
                if ($memo !== null) $memo[$key] = true;
            }
            // WHAT scanPlan() SENDS. Its dictionary and rule reads go through
            // REDCap's own API, not query(); the capability census is the part
            // that reaches the database, so it is asked here exactly as the
            // real plan asks it - from the census the service hands over when
            // it has one, by probing when it does not.
            $caps = (isset($opts['capabilities']) && is_array($opts['capabilities']))
                ? $opts['capabilities'] : \INSPIRE\UniversalValidator\ScanCapabilities::all($this, $pid);
            \INSPIRE\UniversalValidator\ScanCapabilities::policy($caps);
            $gen = array_key_exists('generation', $opts) ? $opts['generation'] : null;
            $seq = isset($opts['runSeq']) ? (int) $opts['runSeq'] : 0;
            $evaluate = $gen === null ? null : function ($id, $node) use ($pid, $gen, $seq) {
                return array('bytes' => 10, 'contexts' => 1, 'why' => null, 'problems' => array(),
                    'candidates' => array(), 'collapsed' => 0, 'findings' => array(array(
                    'project_id' => (int) $pid, 'generation_id' => (int) $gen,
                    'identity' => hash('sha256', 'perf' . $id, true), 'valid_from_seq' => $seq,
                    'record_hash' => hash('sha256', $id, true), 'record_id_bin' => (string) $id,
                    'instance' => 1, 'host_form' => 'demographics', 'field' => 'dob',
                    'rule_source_id' => 'r1', 'rule_revision' => str_repeat('c', 64),
                    'check_type' => 'required', 'reason_code' => 'required-blank')));
            };
            return array('ok' => true, 'why' => null,
                'rules' => array(array('type' => 'required', 'fields' => array('dob'))),
                'ownership' => array('dob' => 'demographics'),
                'structure' => array('longitudinal' => false),
                'plan' => array('hostFields' => array(0 => array('demographics' => array('dob'))),
                                'crossRefused' => array(), 'crossLookups' => array(), 'crossRecordLookups' => false),
                'read' => function ($ids) {
                    $out = array();
                    foreach ($ids as $id) $out[(string) $id] = array('1' => array('dob' => ''));
                    return array('ok' => true, 'data' => $out, 'why' => null);
                },
                'evaluate' => $evaluate, 'verifyFingerprint' => true, 'problems' => array());
        }

        /** How many statements of the log contain $needle. */
        public function count($needle)
        {
            $n = 0;
            foreach ($this->log as $s) if (strpos($s, $needle) !== false) $n++;
            return $n;
        }

        /**
         * The statements the bounds count: all of them, less the one read the
         * CLOCK decides. WorkerSlots::renew() confirms a renewal that changed
         * no row with a SELECT 1, and whether it changed one depends on whether
         * the renewal fell in the same second as the lease it renews - so a
         * request sends between zero and one of those per batch, run to run.
         */
        public function counted()
        {
            return count($this->log) - $this->count('SELECT 1 FROM ' . Schema::table('scan_worker_slot'));
        }

        /** The log, by kind, for the report line. */
        public function breakdown()
        {
            $kinds = array('version' => 'MAX(version)', 'tables' => 'information_schema.tables',
                'columns' => 'information_schema.columns', 'indexes' => 'information_schema.statistics',
                'grants' => 'SHOW GRANTS',
                'runRow' => 'SELECT run_id, project_id, scope_dag', 'census' => 'SELECT state, COUNT(*)',
                'aggregates' => Schema::table('scan_aggregate'), 'logTable' => 'SELECT log_event_table',
                'rowCount' => 'ROW_COUNT()');
            $out = array();
            foreach ($kinds as $k => $needle) $out[] = $k . '=' . $this->count($needle);
            return 'statements=' . count($this->log) . ' counted=' . $this->counted() . ' ' . implode(' ', $out);
        }
    }
}

$PID = 960;
$RECORDS = 6;

{
    uv_redcap_schema($A);
    uv_redcap_log_schema($A);
    uv_redcap_project($A, $PID);
    for ($i = 1; $i <= $RECORDS; $i++) {
        $A->query("INSERT INTO redcap_record_list (project_id, record, dag_id) VALUES ("
            . $PID . ", 'P" . $i . "', NULL)");
        $A->query("INSERT INTO redcap_data (project_id, event_id, record, field_name, `value`)
            VALUES (" . $PID . ", 1, 'P" . $i . "', 'record_id', 'P" . $i . "')");
        $A->query('INSERT INTO redcap_log_event (log_event_id, project_id, pk, event) VALUES ('
            . (5000 + $i) . ', ' . $PID . ", 'P" . $i . "', 'UPDATE')");
    }
    $A->query('DELETE FROM ' . Schema::table('scan_worker_slot'));
    (new \INSPIRE\UniversalValidator\Scan\WorkerSlots($dbA))->provision(2);

    $m = new UvPerfModule($A, $PID);
    $store = new \INSPIRE\UniversalValidator\Scan\SqlScanStore($dbA);

    /**
     * One request: a fresh service, as the endpoint builds one, and the log it
     * leaves.
     *
     * WITH NO MEMORY LIMIT, for the length of the request only. The worker's
     * budget samples the allocator arena, which moves in 2 MB steps with
     * whatever this process did before, and at the CLI's 128M it sometimes
     * stops a batch early: measured, the same request sent 53, 77 or 79
     * statements across three runs.
     *
     * AND ON THE CRON CLOCK. The work requests below pass mode 'cron', which
     * changes one thing in ScanService: the budget's deadline, 20 s instead of
     * the browser's 3 s (WorkBudget::target()). Every statement is the same
     * code. On a host busy with other suites the 3 s deadline passed before
     * the first claim - measured, the same request sent 24, 53, 67 or 78
     * statements and the finishing request did not finish - so the browser
     * clock made the count the machine's. A request the deadline still stops
     * fails the 'stopped by the clock' check, by name, rather than a bound.
     */
    $request = function ($verb) use ($m) {
        $m->log = array();
        $m->plans = 0;
        $m->asks = 0;
        $limit = ini_get('memory_limit');
        ini_set('memory_limit', '-1');
        try {
            $svc = new ScanService($m);
            $answer = $verb($svc);
        } finally {
            ini_set('memory_limit', $limit);
        }
        return $answer;
    };
    $report = function ($what) use ($m) {
        echo '  perf: ' . str_pad($what, 22) . ' ' . $m->breakdown() . " plans=" . $m->plans
            . " asks=" . $m->asks . "\n";
    };

    /* -----------------------------------------------------------------------
     * START. One plan, one health check, one capability census.
     * -------------------------------------------------------------------- */
    $started = $request(function ($svc) use ($PID) { return $svc->start($PID); });
    $report('start');
    if (getenv('UV_PERF_DEBUG')) {
        foreach ($m->log as $i => $s) {
            echo '    ' . $i . ': ' . preg_replace('/\s+/', ' ', substr($s, 0, 150)) . "\n";
        }
    }
    check('perf: the service starts a run over the real store',
        $started['ok'] === true && (int) $started['run_id'] > 0);
    $runId = (int) $started['run_id'];
    check('perf: start builds the plan once', $m->plans === 1);
    check('perf: start asks whether the tables exist in one statement and the version in one',
        $m->count('MAX(version)') === 1
        && $m->count('SELECT table_name FROM information_schema.tables') === 1);
    check('perf: start probes the record index for the capability gate once',
        $m->count('FROM redcap_record_list WHERE project_id = ? LIMIT 1') === 1);
    check('perf: start asks the grants once', $m->count('SHOW GRANTS') === 1);
    check('perf: start reads the indexes of the record index once (PRF-8)', $m->count('information_schema.statistics') === 1);
    $startCount = $m->counted();

    /* -----------------------------------------------------------------------
     * A STATUS POLL, which a watching tab sends on its ladder.
     * -------------------------------------------------------------------- */
    $st = $request(function ($svc) use ($PID, $runId) { return $svc->status($PID, $runId); });
    $report('status (scanning)');
    check('perf: status answers', $st['ok'] === true && $st['total'] === $RECORDS);
    check('perf: a status poll builds the plan once', $m->plans === 1);
    check('perf: and reads the census once', $m->count('SELECT state, COUNT(*)') === 1);
    check('perf: and the run row once', $m->count('SELECT run_id, project_id, scope_dag') === 1);
    $pollCount = $m->counted();

    /* -----------------------------------------------------------------------
     * A WORK REQUEST THAT CANNOT FINISH THE RUN: another tab holds two claims.
     * This is the steady state of a scan, and the request the client sends
     * back to back.
     * -------------------------------------------------------------------- */
    $run = $store->run($PID, $runId);
    $epoch = (int) $run['lease_epoch'];
    $held = $store->claim($runId, 'other-tab', $epoch, 2);
    check('perf: another tab holds two records', is_array($held) && count($held) === 2);
    // HELD AS catch-up HOLDS THEM. A scanning claim leaves its rows pending, and
    // catch-up takes a pending row back at once - so a tab that merely claimed
    // in scanning holds nothing a second request can see. claimPending() marks
    // its rows CLAIMED and they stay out of reach until they go stale; that is
    // the state written here, with the token the claim was given.
    $ords = array();
    foreach ($held as $c) $ords[] = (int) $c['ordinal'];
    $dbA->exec('UPDATE ' . Schema::table('scan_record') . ' SET state = ?, updated_at = ?
        WHERE run_id = ? AND ordinal IN (' . implode(',', $ords) . ')',
        array(ScanStore::REC_CLAIMED, gmdate('Y-m-d H:i:s'), $runId));
    $w = $request(function ($svc) use ($PID, $runId) { return $svc->work($PID, $runId, 'cron'); });
    $report('work (records left)');
    if (getenv('UV_PERF_DEBUG')) {
        // UV_PERF_DEBUG=1 prints the request statement by statement, which is
        // where to start when a bound below goes red.
        foreach ($m->log as $i => $s) {
            echo '    ' . $i . ': ' . preg_replace('/\s+/', ' ', substr($s, 0, 150)) . "\n";
        }
    }
    check('perf: the work request was not stopped by the clock (a loaded host; rerun)',
        !isset($w['stop']) || $w['stop'] !== 'time');
    check('perf: the work request answers with a status',
        $w['ok'] === true && isset($w['status']['ok']) && $w['status']['ok'] === true);
    check('perf: and examined the records nobody else held', (int) $w['worked'] === $RECORDS - 2);
    check('perf: a work request builds the plan once, for the work and the status it returns',
        $m->plans === 1);
    check('perf: it asks whether the tables exist in one statement and the version in one',
        $m->count('MAX(version)') === 1
        && $m->count('SELECT table_name FROM information_schema.tables') === 1);
    check('perf: it probes the record index for the capability gate once, not once per caller',
        $m->count('FROM redcap_record_list WHERE project_id = ? LIMIT 1') === 1);
    check('perf: it asks the grants once', $m->count('SHOW GRANTS') === 1);
    check('perf: it reads the indexes of the record index once (PRF-8)', $m->count('information_schema.statistics') === 1);
    check('perf: it opens the change log once, for the fence and the capability probe together (W10AF-N4)',
        $m->count('SELECT log_event_table') === 1);
    check('perf: it reads the census once - the status reuses what promotion read',
        $m->count('SELECT state, COUNT(*)') === 1);
    check('perf: a run that is not ready reads none of its aggregates',
        $m->count('FROM ' . Schema::table('scan_aggregate')) === 0);
    check('perf: and the status it returns describes the run as promotion saw it',
        (int) $w['status']['done'] === $RECORDS - 2 && $w['status']['terminal'] === null);
    $workCount = $m->counted();

    /* -----------------------------------------------------------------------
     * THE WORK REQUEST THAT FINISHES IT. The other tab's records are done;
     * this request runs the finishing phases and promotes - a write - so the
     * status after it reads the census again.
     * -------------------------------------------------------------------- */
    $gen = (int) $run['generation_id'];
    $batch = array('bytes' => 0, 'records' => array(), 'findings' => array());
    foreach ($held as $c) {
        $batch['records'][] = array('ordinal' => $c['ordinal'], 'state' => ScanStore::REC_DONE,
            'version' => '5000', 'claim' => $c['claim'], 'record_hash' => $c['hash']);
    }
    check('perf: the other tab commits what it held',
        $store->commitBatch($runId, 'other-tab', $epoch, $batch) === true);
    $f = $request(function ($svc) use ($PID, $runId) { return $svc->work($PID, $runId, 'cron'); });
    $report('work (finishes)');
    if (getenv('UV_PERF_DEBUG')) {
        foreach ($m->log as $i => $s) {
            echo '    ' . $i . ': ' . preg_replace('/\s+/', ' ', substr($s, 0, 150)) . "\n";
        }
    }
    check('perf: the finishing request was not stopped by the clock (a loaded host; rerun)',
        !isset($f['stop']) || $f['stop'] !== 'time');
    check('perf: the request that finishes the run says so',
        isset($f['status']['terminal']) && $f['status']['terminal'] !== null);
    check('perf: it still builds the plan once', $m->plans === 1);
    check('perf: and reads the census twice: once to decide, once AFTER the write that ended the run',
        $m->count('SELECT state, COUNT(*)') === 2);
    $finishCount = $m->counted();

    /* -----------------------------------------------------------------------
     * P10, against a real run row: what the run stored is reported.
     * -------------------------------------------------------------------- */
    check('perf: P10 status reports the detail rows the run stored',
        isset($f['status']['detailRows']) && $f['status']['detailRows'] === $RECORDS - 2
        && isset($f['status']['detailBytes']) && $f['status']['detailBytes'] === 10 * ($RECORDS - 2));

    $after = $request(function ($svc) use ($PID, $runId) { return $svc->status($PID, $runId); });
    $report('status (finished)');
    check('perf: a finished run is polled with one census read and one plan',
        $after['ok'] === true && $m->count('SELECT state, COUNT(*)') === 1 && $m->plans === 1);
    check('perf: and none of its summary, the run row keeping its counts',
        $m->count('FROM ' . Schema::table('scan_aggregate')) === 0);
    $donePollCount = $m->counted();

    /* -----------------------------------------------------------------------
     * THE SAME RUN, AS ONE FROM BEFORE THE KEPT COUNTS. A run the previous
     * build started while the version 8 migration ran has open_findings,
     * open_unstored and their justified parts NULL, and its counts come from
     * the summary (ScanPromotion::kept()). status() reads the summary once for
     * both of them.
     * -------------------------------------------------------------------- */
    $dbA->exec('UPDATE ' . Schema::table('scan_run') . ' SET open_unstored = NULL, open_findings = NULL,
        open_justified = NULL, open_unstored_justified = NULL WHERE run_id = ?', array($runId));
    $old = $request(function ($svc) use ($PID, $runId) { return $svc->status($PID, $runId); });
    $report('status (finished, old)');
    check('perf: a finished run from before the kept counts reads its summary once, and shows the same findings (got '
        . json_encode(array(isset($after['findings']) ? $after['findings'] : null,
            isset($old['findings']) ? $old['findings'] : null)) . ')',
        $old['ok'] === true && $m->count('FROM ' . Schema::table('scan_aggregate')) === 1
        && $old['findings'] === $after['findings'] && $old['justified'] === $after['justified']);
    $oldPollCount = $m->counted();

    // THE BOUNDS, measured on this tree on MySQL 5.7 and MariaDB 10.5, which
    // send the same statements; see the header for why they are exact, and
    // counted() for the one read they leave out. Before wave 8 the same five
    // requests sent 49, 8, 107, 106 and 9 statements in all (the two work
    // numbers include any renewal confirm reads) - with aggregateTotal() put
    // back, because without it each work request died at promotion (W8-N1).
    // Wave 9 put nine statements on the start, all of them B10's: the planning
    // lease (claimPlan(): begin, the run row and the plan row locked, the plan
    // row written, the lease written, commit), the page's cursor and its
    // heartbeat written in the page's own transaction, and the plan_done gate
    // the freeze reads. A start sent 35 before them. PRF-8 put one statement
    // on each request that walks records: the read of the record index's
    // indexes (RecordManifestSource::walkIndexOf), so the walk can name the one
    // that leads with (project_id, record) instead of sorting the project.
    // Engine-7 (@UVJUSTIFY) put one statement on the request that finishes:
    // the rollup writes its standing axis beside the other four. It also sent
    // a second read of the summary with every status of a finished run, until
    // status() read it once for both counts.
    // Wave 10 put one more on the start, B6a's: the indexed read of this
    // project's active run that asks whether it was abandoned
    // (ScanStore::expireAbandoned()).
    // And one more (W10A-N1): the read of the project's highest policy revision, which a
    // new run starts at (SqlScanStore::startRun()).
    // Review rv10b1-4 put one statement on each batch a work request commits
    // under a detail budget: the run row read by its key, so the budget is
    // judged on what every worker has stored. The request with records left
    // commits one batch here.
    // Wave 11 (M5) put two statements on the start and one on the request
    // that finishes. The start stores the run's label snapshot: one EXISTS on
    // uq_dim_v2's leading key, so a second snapshot of a generation is
    // refused in words, and one INSERT for the rows (this fixture's module
    // has no labels to give, so its snapshot is the state row; a project's
    // is one INSERT per 100 rows, in a transaction when it needs more than
    // one). The finishing request reads that state row by its key for
    // labelDegraded (W7-N11), on the pass whose summary is done only. With
    // W10A-N1's revision read that makes the start 48, measured on the
    // merged tree.
    // W10AF-N4 took two statements off the start and off each work request:
    // the capability census's change-log probe read the table name and the
    // top of the log, and the fence read both again. The census now takes
    // its answer from the fence's opening, so the start sends 46, the work
    // request with records left 75 and the one that finishes 76, measured on
    // MariaDB 10.11 and 10.5. A status poll opens the log once either way.
    // The kept counts (schema version 8) took the summary read off the status
    // of a finished run that keeps them: 8 where it was 9. A run from before
    // them still reads it, once. Measured after the merge of scan/finish on
    // MySQL 8.0 and 5.7 and MariaDB 10.5 and 10.11: 47, 8, 76, 77, 8 and 9.
    $bounds = array(
        'start'                              => array($startCount, 47),
        'a status poll'                      => array($pollCount, 8),
        'a work request with records left'   => array($workCount, 76),
        'the work request that finishes'     => array($finishCount, 77),
        'a status poll of a finished run'    => array($donePollCount, 8),
        'the same poll of a run from before the kept counts' => array($oldPollCount, 9),
    );
    foreach ($bounds as $what => $b) {
        if ($b[0] > $b[1]) fwrite(STDERR, '  perf: ' . $what . ' sent ' . $b[0] . ', bound ' . $b[1] . "\n");
        check('perf: ' . $what . ' sends no more statements than it was measured at', $b[0] <= $b[1]);
    }
}

/* ---------------------------------------------------------------------------
 * A @UVUNIQUE "max" COUNT ON A VALUE MOST OF THE PROJECT HOLDS.
 *
 * countHolders() asks the value index for max + HOLDER_PAGE_SLACK (16) + 1
 * records a page (LookupIndex::fieldCandidates), so "max":40 sends LIMIT 57.
 * The index's promise is that a page reads that many keys however many
 * records hold the value: one range of uv_lookup_key's primary key, in its
 * own order. A plan that took ix_record (project_id, record, field_name),
 * which also yields record order, or that sorted, would read every holder.
 *
 * 20,000 records, the scale planning.php's paging case uses and the most a
 * lookup builds itself (LookupIndex::LIVE_BUILD_ROWS); this file's own
 * fixture above is six records. Three in four hold YES, and a second field
 * of the project is indexed beside it. Asserted as a plan and as the rows the
 * server read (its Handler_read counters, around the statement alone), never
 * as a time.
 * ------------------------------------------------------------------------ */
{
    $VPID = 1400;
    $VN = 20000;
    $LIMIT = 40 + 16 + 1;
    $VKEY = str_repeat('c3', 32);
    $A->query('ALTER TABLE redcap_log_event ADD COLUMN ts BIGINT NULL, ADD COLUMN object_type VARCHAR(128) NULL, ADD KEY ts (ts)');
    uv_redcap_project($A, $VPID);
    $vRec = function ($i) { return sprintf('V%06d', $i); };
    $vals = array();
    for ($i = 1; $i <= $VN; $i++) {
        $vals[] = '(' . $VPID . ", 1, '" . $vRec($i) . "', 'shared', '" . ($i % 4 === 0 ? 'NO' : 'YES') . "', NULL)";
        $vals[] = '(' . $VPID . ", 1, '" . $vRec($i) . "', 'tok', 'T-" . $i . "', NULL)";
        if (count($vals) >= 2000) {
            $A->query('INSERT INTO redcap_data (project_id, event_id, record, field_name, `value`, instance) VALUES ' . implode(',', $vals));
            $vals = array();
        }
    }
    if ($vals) $A->query('INSERT INTO redcap_data (project_id, event_id, record, field_name, `value`, instance) VALUES ' . implode(',', $vals));
    $A->query('INSERT INTO redcap_log_event (log_event_id, project_id, pk, event, ts, object_type) VALUES (900000, '
        . $VPID . ", 'V000001', 'INSERT', " . date('YmdHis', time() - 2 * 86400) . ", 'redcap_data')");
    $A->query('ANALYZE TABLE redcap_data');
    $yes = array();
    for ($i = 1; $i <= $VN; $i++) if ($i % 4 !== 0) $yes[] = $vRec($i);

    $vMod = new class($A) {
        public $log = array();
        private $inner;
        public function __construct($c) { $this->inner = new UvFlakyModule($c); }
        public function query($sql, $params = array()) {
            $this->log[] = array($sql, $params);
            return $this->inner->query($sql, $params);
        }
    };
    $vIx = function () use ($vMod, $VKEY) { return new \INSPIRE\UniversalValidator\Scan\LookupIndex($vMod, array('keySecret' => $VKEY)); };
    $first = $vIx()->fieldCandidates($VPID, 'shared', null, 'YES', '', $LIMIT);
    $vIx()->fieldCandidates($VPID, 'tok', null, 'T-1', '', 1);
    $vKeys = (int) $A->query('SELECT COUNT(*) FROM ' . Schema::table('lookup_key') . ' WHERE project_id = ' . $VPID)->fetch_row()[0];
    check('max page: a lookup builds both fields of ' . $VN . ' records itself, and the first page answers (got '
        . $vKeys . ' keys, ' . count((array) $first) . ' records)',
        $vKeys === 2 * $VN && $first === array_slice($yes, 0, $LIMIT));
    $A->query('ANALYZE TABLE ' . Schema::table('lookup_key'));

    $vExplain = function ($sql, array $params) use ($A) {
        $r = $A->query('EXPLAIN ' . uv_inline_params($A, $sql, $params));
        $rows = array();
        while ($row = $r->fetch_assoc()) $rows[] = $row;
        $r->free();
        return $rows;
    };
    $vReads = function () use ($A) {
        $out = array();
        $r = $A->query("SHOW SESSION STATUS LIKE 'Handler_read%'");
        while ($row = $r->fetch_row()) $out[(string) $row[0]] = (int) $row[1];
        $r->free();
        return $out;
    };
    $vDelta = function (array $a, array $b) {
        $out = array();
        foreach ($b as $k => $v) $out[$k] = $v - (isset($a[$k]) ? $a[$k] : 0);
        return $out;
    };
    // What one status read adds to the counters by itself, taken off below.
    $idle = array_sum($vDelta($vReads(), $vReads()));

    // A first page, and a page from the middle of the holders.
    foreach (array('the first page' => '', 'a page after 7,500 holders' => $yes[7499]) as $what => $after) {
        $vMod->log = array();
        $got = $vIx()->fieldCandidates($VPID, 'shared', null, 'YES', $after, $LIMIT);
        $from = $after === '' ? 0 : 7500;
        $page = array_values(array_filter($vMod->log, function ($q) { return strpos($q[0], 'SELECT HEX(record) FROM') === 0; }));
        check('max page: ' . $what . ' is the next ' . $LIMIT . ' holders, from one statement with LIMIT ' . $LIMIT,
            $got === array_slice($yes, $from, $LIMIT) && count($page) === 1
            && strpos($page[0][0], 'ORDER BY record LIMIT ' . $LIMIT) !== false);
        if (count($page) !== 1) continue;
        list($sql, $params) = $page[0];
        if ($after === '') $vFirstSql = $sql;
        $plan = $vExplain($sql, $params);
        $desc = json_encode(array_map(function ($p) {
            return array('key' => $p['key'], 'type' => $p['type'], 'rows' => $p['rows'], 'Extra' => $p['Extra']);
        }, $plan));
        check('max page: ' . $what . ' reads uv_lookup_key by its primary key (plan ' . $desc . ')',
            count($plan) === 1 && (string) $plan[0]['key'] === 'PRIMARY');
        check('max page: ' . $what . ' sorts nothing (plan ' . $desc . ')',
            count($plan) === 1 && stripos((string) $plan[0]['Extra'], 'filesort') === false);
        $before = $vReads();
        $rows = $ca->query($sql, $params);
        $d = $vDelta($before, $vReads());
        $read = array_sum($d) - $idle;
        echo '  perf: max page, ' . str_pad($what, 27) . ' plan=' . $desc . ' read=' . $read
            . ' ' . json_encode(array_filter($d)) . ' status_alone=' . $idle . "\n";
        check('max page: ' . $what . ' reads no more than its ' . $LIMIT . ' keys of the ' . count($yes)
            . ' that hold the value (read ' . $read . ': ' . json_encode(array_filter($d)) . ', status alone ' . $idle . ')',
            count($rows) === $LIMIT && $read <= $LIMIT);
    }

    /* -----------------------------------------------------------------------
     * THE SAME FIRST PAGE ON 1,200,000 KEYS.
     *
     * At 20,000 records every server picks the primary key by itself. On
     * 400,000 records with three indexed fields, MySQL 8.0 took ix_record for
     * the first page of a value held by every record after the first
     * quarter: 300,169 index rows read for 57 (review of 2026-10-31). The
     * statement the page sent above is run here on keys written straight into
     * uv_lookup_key for another project, the layout that review measured:
     * "shared" (three in four records hold one key, 30 a rare one), "tok" (a
     * key per record) and "late" (the last three quarters hold one key).
     * ------------------------------------------------------------------- */
    if (isset($vFirstSql)) {
        $BPID = 1401;
        $BN = 400000;
        $T = Schema::table('lookup_key');
        $A->query('CREATE TABLE uv_perf_nums (n INT PRIMARY KEY)');
        $nums = array();
        for ($i = 0; $i < 1000; $i++) $nums[] = '(' . $i . ')';
        $A->query('INSERT INTO uv_perf_nums VALUES ' . implode(',', $nums));
        $YES = str_repeat('a1', 16); $NO = str_repeat('b2', 16); $RARE = str_repeat('c3', 16);
        $LATE = str_repeat('d4', 16); $EARLY = str_repeat('e5', 16);
        $id = 'a.n * 1000 + b.n';
        $from = ' FROM uv_perf_nums a CROSS JOIN uv_perf_nums b WHERE a.n < ' . ($BN / 1000);
        $rec = "CONCAT('R', LPAD($id, 7, '0'))";
        $A->query("INSERT INTO $T (project_id, field_name, key_hash, record, gen) SELECT $BPID, 'shared',
            IF(MOD($id, 4) = 0, UNHEX('$NO'), UNHEX('$YES')), $rec, 1" . $from);
        $A->query("INSERT INTO $T (project_id, field_name, key_hash, record, gen) SELECT $BPID, 'tok', UNHEX(MD5($id)), $rec, 1" . $from);
        $A->query("INSERT INTO $T (project_id, field_name, key_hash, record, gen) SELECT $BPID, 'late',
            IF($id >= " . ($BN / 4) . ", UNHEX('$LATE'), UNHEX('$EARLY')), $rec, 1" . $from);
        $A->query("UPDATE $T SET key_hash = UNHEX('$RARE') WHERE project_id = $BPID AND field_name = 'shared'
            AND record IN (SELECT r FROM (SELECT CONCAT('R', LPAD(n * 13331, 7, '0')) r FROM uv_perf_nums WHERE n < 30) x)");
        $A->query('DROP TABLE uv_perf_nums');
        $A->query("ANALYZE TABLE $T");
        $bKeys = (int) $A->query("SELECT COUNT(*) FROM $T WHERE project_id = $BPID")->fetch_row()[0];
        $bParams = array($BPID, 'late', $LATE);
        $bPlan = $vExplain($vFirstSql, $bParams);
        $bDesc = json_encode(array_map(function ($p) {
            return array('key' => $p['key'], 'type' => $p['type'], 'rows' => $p['rows'], 'Extra' => $p['Extra']);
        }, $bPlan));
        // The plan without the hint, for the record: 8.0 takes ix_record here.
        $loose = $vExplain(str_replace(' FORCE INDEX (PRIMARY)', '', $vFirstSql), $bParams);
        $before = $vReads();
        $rows = $ca->query($vFirstSql, $bParams);
        $d = $vDelta($before, $vReads());
        $read = array_sum($d) - $idle;
        echo '  perf: max page on ' . $bKeys . ' keys, plan=' . $bDesc . ' read=' . $read
            . ' (without the hint: key=' . (isset($loose[0]['key']) ? $loose[0]['key'] : '?') . ")\n";
        check('max page on ' . $bKeys . ' keys: the first page of a value held from the second quarter on reads the primary key (plan '
            . $bDesc . ')', $bKeys === 3 * $BN && count($bPlan) === 1 && (string) $bPlan[0]['key'] === 'PRIMARY');
        check('max page on ' . $bKeys . ' keys: ...and reads no more than its ' . $LIMIT . ' keys (read ' . $read . ': '
            . json_encode(array_filter($d)) . ')', count($rows) === $LIMIT && $read <= $LIMIT);
        $A->query("DELETE FROM $T WHERE project_id = $BPID");
    }
}
