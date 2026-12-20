<?php
/**
 * scan_capabilities_php.php — what an installation can support, and what a scan
 * run on it is therefore allowed to CLAIM.
 *
 * Three things the scan rebuild needs are not guaranteed to exist on a given
 * REDCap: a bounded way to walk the record list, a way to prove a record did not
 * move while it was being read, and permission to create the module's tables.
 * ScanCapabilities probes each and derives a policy from the answers.
 *
 * What this file locks:
 *
 *   C-01  every probe answers available-or-unavailable-WITH-A-REASON. There is
 *         no third answer where the module assumes, and no probe throws: a
 *         capability check that dies takes the scan with it.
 *   C-02  is_callable, never method_exists. The framework serves methods through
 *         __call(), for which method_exists() answers false — that is exactly
 *         how v1.4.0 shipped a production-inert @UVUNIQUE while every mocked
 *         test passed. Each probe is therefore driven with a proxy object.
 *   C-03  a missing capability only ever LOWERS what a run may claim. This is
 *         the property that stops "we could not check" being laundered into
 *         "there was nothing to find" (M-02), and it is asserted exhaustively
 *         over every combination of capabilities rather than by example.
 *   C-04  unbounded record enumeration STOPS a scan. The plan's words: never
 *         improvise an unbounded fallback.
 *   C-05  a table name is whitelisted by shape before it can reach SQL, because
 *         a table name can never be a bound parameter.
 *   C-06  the probes are read-only. No INSERT, UPDATE, DELETE or DDL, and no
 *         trial CREATE TABLE — a probe with side effects is not a probe.
 *
 * Run:  php tests/scan_capabilities_php.php
 */

namespace ExternalModules {
    if (PHP_SAPI !== 'cli') {
        // A test or a tool, never a page: answer a web request with 404 and stop.
        http_response_code(404);
        exit;
    }

    class AbstractExternalModule {
        public $queries = [];
        /** Rows to hand back, keyed by a substring of the SQL. */
        public $canned = [];
        /** SQL substring => throw instead of answering. */
        public $throwOn = null;
        public function query($sql, $params = []) {
            $this->queries[] = [$sql, $params];
            if ($this->throwOn !== null && strpos($sql, $this->throwOn) !== false) {
                throw new \RuntimeException('simulated database failure');
            }
            foreach ($this->canned as $needle => $rows) {
                if (strpos($sql, $needle) !== false) return new FakeResult($rows);
            }
            return new FakeResult([]);
        }
    }
    /**
     * A framework whose query() hands back a plain ARRAY of rows rather than a
     * cursor. Not hypothetical: the probes carry an is_array() branch precisely
     * because something answers this way, and that branch is the one that
     * looped.
     */
    class ArrayQueryModule extends AbstractExternalModule {
        private $rows;
        public function __construct($rows) { $this->rows = $rows; }
        public function query($sql, $params = []) {
            $this->queries[] = [$sql, $params];
            return $this->rows;
        }
    }
    class FakeResult {
        private $rows; private $i = 0;
        public function __construct($rows) { $this->rows = $rows; }
        public function fetch_row() { return isset($this->rows[$this->i]) ? $this->rows[$this->i++] : null; }
    }
    /**
     * C-02. The v1.4.0 shape: query() exists only through __call(), so
     * method_exists() answers false while is_callable() answers true. A probe
     * gated on the former would declare a perfectly capable install incapable.
     */
    class ProxyQueryModule {
        public $inner;
        public function __construct($inner) { $this->inner = $inner; }
        public function __call($name, $args) {
            if ($name === 'query') return $this->inner->query($args[0], isset($args[1]) ? $args[1] : []);
            throw new \BadMethodCallException($name);
        }
    }
    /** A framework build with no query() at all. */
    class NoQueryModule {
    }
}

namespace {
    class REDCap {
        public static $pk = 'record_id';
        public static $pkThrows = false;
        public static $hide = [];      // method names to pretend are not exposed
        public static function getRecordIdField() {
            if (self::$pkThrows) throw new \RuntimeException('simulated');
            return self::$pk;
        }
        public static function getRepeatingFormsEvents($pid = null) { return []; }
        public static function isRepeatingForm($e = null, $f = null) { return false; }
        public static function getEventNames($u = false, $x = false, $e = null) { return 'event_1_arm_1'; }
        public static function getGroupNames($u = false, $g = null) { return $g === null ? [] : ''; }
        public static function getData($p) { return []; }
        public static function getDataDictionary($pid, $f = 'array') { return []; }
        // FRM-16: REDCap's own names for a project's tables. null is what the
        // other checks in this file run with: no answer, so the module's own
        // read of redcap_projects decides, as on a REDCap without the methods.
        public static $dataTable = null;
        public static $logTable = null;
        public static $tableThrows = false;
        public static $tableAsked = [];
        public static function getDataTable($pid = null) {
            self::$tableAsked[] = ['data', $pid];
            if (self::$tableThrows) throw new \RuntimeException('simulated');
            return self::$dataTable;
        }
        public static function getLogEventTable($pid = null) {
            self::$tableAsked[] = ['log', $pid];
            if (self::$tableThrows) throw new \RuntimeException('simulated');
            return self::$logTable;
        }
    }

    require_once __DIR__ . '/../php/ScanCapabilities.php';

    $n = 0; $fail = 0;
    function check($label, $cond) {
        global $n, $fail; $n++;
        if (!$cond) { $fail++; fwrite(STDERR, "FAIL: $label\n"); }
    }

    $C  = '\INSPIRE\UniversalValidator\ScanCapabilities';
    $OK = $C::OK;
    $NO = $C::NO;
    const PID = 700;

    /** A module whose probes all succeed. */
    function fullyCapable() {
        $m = new \ExternalModules\AbstractExternalModule();
        $m->canned = [
            'SHOW TABLES'  => [['redcap_record_list']],
            'log_event_table' => [['redcap_log_event7']],
            // A fence is PROVED, not inferred from a table name: the probe asks
            // the log for a monotonic maximum. Before that, a name matching
            // the pattern was the whole check, so this fixture reported a fence
            // on a module whose every query returned nothing.
            'MAX(log_event_id)' => [['918273']],
            'SHOW GRANTS'  => [['GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP ON `rc`.* TO `u`@`h`']],
        ];
        return $m;
    }

    /* =====================================================================
     * C-01  every probe answers, in a fixed shape, and never throws
     * ===================================================================== */
    {
        $m = fullyCapable();
        $caps = $C::all($m, PID);
        check('C-01: every capability is reported', count($caps) === 6);
        foreach ($caps as $name => $c) {
            check("C-01: $name has a state", isset($c['state']) && ($c['state'] === $OK || $c['state'] === $NO));
            check("C-01: $name explains itself",
                $c['state'] === $OK ? ($c['via'] !== null) : ($c['why'] !== null && $c['why'] !== ''));
        }

        // A database that throws on every statement must not take the scan with
        // it: each probe reports unavailable and says why.
        $t = fullyCapable();
        $t->throwOn = 'SELECT';          // the fence probe
        $caps = $C::all($t, PID);
        check('C-01: a throwing fence query degrades rather than escaping',
            $caps['sourceFence']['state'] === $NO && strpos($caps['sourceFence']['why'], 'log-event') !== false);

        $t2 = fullyCapable();
        $t2->throwOn = 'SHOW GRANTS';
        $caps2 = $C::all($t2, PID);
        check('C-01: a throwing grant query degrades rather than escaping',
            $caps2['schemaPrivilege']['state'] === $NO);

        \REDCap::$pkThrows = true;
        $noList = fullyCapable();
        $noList->canned['SHOW TABLES'] = [];       // no redcap_record_list
        $caps3 = $C::all($noList, PID);
        \REDCap::$pkThrows = false;
        check('C-01: a throwing record-id lookup degrades rather than escaping',
            $caps3['recordEnumeration']['state'] === $NO);
    }

    /* =====================================================================
     * C-02  is_callable, never method_exists
     * ===================================================================== */
    {
        $inner = fullyCapable();
        $proxy = new \ExternalModules\ProxyQueryModule($inner);
        check('C-02: method_exists() genuinely cannot see the proxied query()',
            method_exists($proxy, 'query') === false);
        check('C-02: a __call-proxied query() is still detected as usable',
            $C::recordEnumeration($proxy, PID)['state'] === $OK);
        check('C-02: and the fence probe works through the proxy too',
            $C::sourceFence($proxy, PID)['state'] === $OK);
        check('C-02: and the grant probe works through the proxy too',
            $C::schemaPrivilege($proxy)['state'] === $OK);

        // CONTRAST: a build with genuinely no query() is reported unavailable,
        // not quietly treated as capable.
        $none = new \ExternalModules\NoQueryModule();
        $r = $C::recordEnumeration($none, PID);
        check('C-02 contrast: a build with no query() is reported unavailable',
            $r['state'] === $NO && strpos($r['why'], 'query()') !== false);
        check('C-02 contrast: and so is its fence',
            $C::sourceFence($none, PID)['state'] === $NO);
    }

    /* =====================================================================
     * C-03  a missing capability only ever LOWERS the claim
     *
     * Asserted over every combination rather than by example: 64 subsets, each
     * compared against the fully-capable policy. This is the invariant that
     * stops "not checked" becoming "nothing found".
     * ===================================================================== */
    {
        $names = ['recordEnumeration', 'sourceFence', 'schemaPrivilege',
                  'repeatMetadata', 'eventNames', 'dagNames'];
        $rank = ['partial' => 0, 'manifest-complete' => 1, 'complete-through-fence' => 2];

        $mk = function (array $present) use ($names) {
            $caps = [];
            foreach ($names as $nm) {
                $caps[$nm] = in_array($nm, $present, true)
                    ? ['state' => \INSPIRE\UniversalValidator\ScanCapabilities::OK, 'via' => 'x', 'why' => null]
                    : ['state' => \INSPIRE\UniversalValidator\ScanCapabilities::NO, 'via' => null, 'why' => 'absent'];
            }
            return $caps;
        };

        $best = $C::policy($mk($names));
        check('C-03: a fully capable install may scan', $best['mayScan'] === true);
        check('C-03: and may claim completion through a fence',
            $best['maxCompletion'] === 'complete-through-fence');
        check('C-03: and may run incrementally', $best['incremental'] === true);
        check('C-03: and reports no limitations', $best['limits'] === []);

        $violations = 0; $subsets = 0;
        for ($mask = 0; $mask < (1 << count($names)); $mask++) {
            $present = [];
            foreach ($names as $bit => $nm) if ($mask & (1 << $bit)) $present[] = $nm;
            $p = $C::policy($mk($present));
            $subsets++;
            // Never higher than the best possible.
            if ($rank[$p['maxCompletion']] > $rank[$best['maxCompletion']]) $violations++;
            if ($p['incremental'] && !$best['incremental']) $violations++;
            // Dropping any one capability from this subset must not RAISE it.
            foreach ($present as $drop) {
                $less = array_values(array_diff($present, [$drop]));
                $q = $C::policy($mk($less));
                if ($rank[$q['maxCompletion']] > $rank[$p['maxCompletion']]) $violations++;
                if ($q['incremental'] && !$p['incremental']) $violations++;
                if ($q['mayScan'] && !$p['mayScan']) $violations++;
            }
        }
        check('C-03: all 64 capability subsets were exercised', $subsets === 64);
        check('C-03: removing a capability NEVER raises what a run may claim', $violations === 0);

        // The specific consequences, named so a reword has to be deliberate.
        $noFence = $mk(array_diff($names, ['sourceFence']));
        check('C-03: without a fence, completion is capped at manifest-complete',
            $C::policy($noFence)['maxCompletion'] === 'manifest-complete');
        check('C-03: and incremental mode is refused',
            $C::policy($noFence)['incremental'] === false);
        check('C-03: and the limitation is stated, not merely applied',
            (bool) array_filter($C::policy($noFence)['limits'], function ($s) {
                return strpos($s, 'proved unchanged') !== false;
            }));
        $noSchema = $mk(array_diff($names, ['schemaPrivilege']));
        check('C-03: no CREATE grant does not stop a scan, it is reported',
            $C::policy($noSchema)['mayScan'] === true
            && (bool) array_filter($C::policy($noSchema)['limits'], function ($s) {
                return strpos($s, 'administrator') !== false;
            }));
    }

    /* =====================================================================
     * C-04  unbounded enumeration stops the scan
     * ===================================================================== */
    {
        $names = ['sourceFence', 'schemaPrivilege', 'repeatMetadata', 'eventNames', 'dagNames'];
        $caps = ['recordEnumeration' => ['state' => $NO, 'via' => null, 'why' => 'no bounded source']];
        foreach ($names as $nm) $caps[$nm] = ['state' => $OK, 'via' => 'x', 'why' => null];
        $p = $C::policy($caps);
        check('C-04: without bounded enumeration a scan may NOT run', $p['mayScan'] === false);
        check('C-04: and nothing else it can do raises the claim',
            $p['maxCompletion'] === 'partial' && $p['incremental'] === false);
        check('C-04: and the reason names the record list',
            (bool) array_filter($p['limits'], function ($s) {
                return strpos($s, 'record list') !== false;
            }));

        // The keyset fallback IS bounded, so it must be accepted rather than
        // treated as absence — refusing every install without redcap_record_list
        // would be the opposite failure.
        $m = fullyCapable();
        $m->canned['SHOW TABLES'] = [];
        $r = $C::recordEnumeration($m, PID);
        check('C-04: a keyset walk counts as bounded enumeration',
            $r['state'] === $OK && strpos($r['via'], 'keyset') !== false);
        check('C-04: but only when the record-id field is known',
            (function () use ($C, $m) {
                \REDCap::$pk = '';
                $x = $C::recordEnumeration($m, PID);
                \REDCap::$pk = 'record_id';
                return $x['state'] === \INSPIRE\UniversalValidator\ScanCapabilities::NO;
            })());
    }

    /* =====================================================================
     * C-05  a table name is whitelisted by shape before it reaches SQL
     * ===================================================================== */
    {
        $m = fullyCapable();
        // A shard name is legitimate...
        $m->canned['log_event_table'] = [['redcap_log_event12']];
        // 'via' now carries the PROOF as well as the name — the fence is
        // established by querying the log, not by the name matching a pattern —
        // so this asserts the name reached SQL rather than that it is the whole
        // answer. A rejected name refuses outright, so state still discriminates.
        $shard = $C::sourceFence($m, PID);
        check('C-05: a sharded log table is accepted',
            $shard['state'] === $OK && strpos((string) $shard['via'], 'redcap_log_event12') === 0);
        // ...anything else is not, however it got there.
        // An INTERNAL newline is the one that matters: a purely trailing one is
        // removed by trim() and the remaining name is legitimate, but a newline
        // in the middle survives trimming and would sail past a '$' anchor,
        // which is exactly why the pattern ends in \z.
        // The TRAILING-newline case is the one that discriminates a correct
        // pattern from a subtly wrong one: PHP's '$' matches immediately before
        // a trailing newline, so a pattern anchored with '$' accepts
        // "redcap_log_event\n" — and this value is interpolated into SQL,
        // because a table name can never be a bound parameter. Only \z refuses
        // it. Mutating the anchor back to '$' must turn this check red.
        foreach (['redcap_log_event; DROP TABLE x', 'users', '', 'redcap_log_event-1',
                  "redcap_log_event\n", "redcap_log_event\nDROP",
                  "redcap_log_event\n; DROP TABLE x", ' redcap_log_event',
                  'redcap_log_event7 ; DROP', 'REDCAP_LOG_EVENT'] as $bad) {
            $m2 = fullyCapable();
            $m2->canned['log_event_table'] = [[$bad]];
            check('C-05: a log table named ' . json_encode($bad) . ' is refused',
                $C::sourceFence($m2, PID)['state'] === $NO);
        }
    }

    /* =====================================================================
     * C-06  the probes are read-only
     * ===================================================================== */
    {
        $m = fullyCapable();
        $C::all($m, PID);
        $bad = 0;
        foreach ($m->queries as $q) {
            if (preg_match('~\b(INSERT|UPDATE|DELETE|CREATE|DROP|ALTER|TRUNCATE|REPLACE)\b~i', $q[0])) $bad++;
        }
        check('C-06: probing issues no write or DDL statement', $bad === 0);
        check('C-06: and it did issue the reads it claims to',
            count($m->queries) >= 3);
        // Strip comments first: this file EXPLAINS why it avoids method_exists
        // and a trial CREATE TABLE, so scanning the raw text would match its own
        // reasoning and pass or fail for the wrong reason.
        $src  = file_get_contents(__DIR__ . '/../php/ScanCapabilities.php');
        $code = preg_replace(['~/\*.*?\*/~s', '~//.*~'], '', $src);
        check('C-06: the CODE contains no trial CREATE TABLE',
            stripos($code, 'CREATE TABLE') === false);
        check('C-06: and probes with is_callable, never method_exists',
            strpos($code, 'method_exists') === false && strpos($code, 'is_callable') !== false);
        check('C-06: the comment-stripper actually stripped something',
            strlen($code) < strlen($src) - 500);
    }


    /* =====================================================================
     * C-08  the fence is PROVED, never inferred from a table name
     *
     * policy() turns an available fence into maxCompletion
     * 'complete-through-fence' and incremental = true. Returning available
     * because a name matched a pattern licensed both from a string.
     * ===================================================================== */
    {
        $ok = fullyCapable();
        check('C-08: a log with entries and a numeric maximum IS a fence',
            $C::sourceFence($ok, PID)['state'] === $OK);
        // W8-N11: one statement on the log, and it counts nothing. A COUNT(*)
        // read every one of the project's log entries on every plan build.
        $onLog = array_values(array_filter($ok->queries, function ($q) {
            return strpos($q[0], 'redcap_log_event7') !== false; }));
        check('C-08 W8-N11: the fence is proved in one statement on the log, which reads only its maximum',
            count($onLog) === 1 && strpos($onLog[0][0], 'SELECT MAX(log_event_id) FROM') === 0
            && stripos($onLog[0][0], 'COUNT(') === false);

        // Empty log: not an error, and not a fence either.
        $empty = fullyCapable();
        $empty->canned['MAX(log_event_id)'] = [[null, '0']];
        $r = $C::sourceFence($empty, PID);
        check('C-08: a log with no entries for this project is NOT a fence',
            $r['state'] === $NO);
        check('C-08: and it says which part failed',
            strpos($r['why'], 'no entries') !== false);

        // A non-numeric maximum cannot order anything.
        $bad = fullyCapable();
        $bad->canned['MAX(log_event_id)'] = [['not-a-number', '10']];
        $r2 = $C::sourceFence($bad, PID);
        check('C-08: a non-monotonic ordering column is NOT a fence', $r2['state'] === $NO);
        check('C-08: and it names the ordering as the reason',
            strpos($r2['why'], 'monotonic') !== false);

        // A query that returns nothing at all - the shape the old fixture had.
        $silent = fullyCapable();
        $silent->canned = ['SHOW TABLES' => [['redcap_record_list']],
                           'log_event_table' => [['redcap_log_event7']]];
        check('C-08: a module whose log query answers nothing has NO fence',
            $C::sourceFence($silent, PID)['state'] === $NO);

        // A throwing probe is not a fence either.
        $boom = fullyCapable();
        $boom->throwOn = 'MAX(log_event_id)';
        $r3 = $C::sourceFence($boom, PID);
        $boom->throwOn = null;
        check('C-08: a probe that throws is not a fence', $r3['state'] === $NO);

        // And the consequence that matters: no fence, no completion claim.
        $caps = $C::all($silent, PID);
        $pol  = $C::policy($caps);
        check('C-08: without a proved fence, completion is capped at manifest-complete',
            $pol['maxCompletion'] === 'manifest-complete');
        check('C-08: and incremental mode is refused', $pol['incremental'] === false);
        $polOk = $C::policy($C::all($ok, PID));
        check('C-08 contrast: with a proved fence, completion may reach the fence',
            $polOk['maxCompletion'] === 'complete-through-fence');
    }

    /* =====================================================================
     * C-09  a probe DRAINS its result, whatever shape the framework hands back
     *
     * The framework's query() is documented to return a mysqli_result, and the
     * probes also carry an is_array() branch for the shapes that do not. Those
     * two shapes cannot be drained by the same one-row helper: advancing a
     * cursor mutates the object, while shifting an array mutates whichever copy
     * the callee holds - and a BY-VALUE parameter means the caller's array
     * never shrinks.
     *
     * schemaPrivilege() looped on exactly that: `while ($row = fetchRow($q))`
     * over an array re-shifted a fresh copy every pass, answered element 0
     * forever, and grew its accumulator until the request died of memory
     * exhaustion with no output at all - an empty 200 over a fatal, which is
     * the failure mode 1.9.10 exists to prevent, reached by another road.
     *
     * The observable property is not "it does not hang" - a test cannot wait
     * forever to find out. It is that a row AFTER the first is read: under the
     * defect row 2 is unreachable, so a grant that lives only there is missed.
     * ===================================================================== */
    {
        // CREATE is on the SECOND row. Under the defect the loop never advances
        // past the first, so this answers "no CREATE grant" - or never answers.
        $arr = new \ExternalModules\ArrayQueryModule([
            ['GRANT USAGE ON *.* TO `redcap`@`localhost`'],
            ['GRANT SELECT, INSERT, UPDATE, DELETE, CREATE ON `redcap`.* TO `redcap`@`localhost`'],
        ]);
        $r = $C::schemaPrivilege($arr);
        check('C-09: an array-shaped result is drained past its first row',
            $r['state'] === $OK);
        check('C-09: and the grant it found is attributed to SHOW GRANTS',
            $r['via'] === 'SHOW GRANTS');

        // The same probe over the cursor shape must agree - one behaviour, two
        // transports.
        $cur = fullyCapable();
        $cur->canned = ['SHOW GRANTS' => [
            ['GRANT USAGE ON *.* TO `redcap`@`localhost`'],
            ['GRANT SELECT, INSERT, UPDATE, DELETE, CREATE ON `redcap`.* TO `redcap`@`localhost`'],
        ]];
        check('C-09: and the cursor shape answers identically',
            $C::schemaPrivilege($cur)['state'] === $OK);

        // A genuinely insufficient grant is still refused through the array
        // shape, so the fix cannot have been "return OK sooner".
        $weak = new \ExternalModules\ArrayQueryModule([
            ['GRANT SELECT, INSERT, CREATE TEMPORARY TABLES, CREATE VIEW ON `redcap`.* TO `u`@`%`'],
        ]);
        check('C-09: CREATE TEMPORARY TABLES / CREATE VIEW still do not count as CREATE',
            $C::schemaPrivilege($weak)['state'] === $NO);

        // And the drain is BOUNDED. A driver that never signals exhaustion must
        // cost a capped amount of memory rather than the request.
        $flood = [];
        for ($i = 0; $i < 5000; $i++) $flood[] = ['GRANT USAGE ON *.* TO `u`@`%`'];
        $before = memory_get_usage();
        check('C-09: a flood of rows still answers rather than exhausting the request',
            $C::schemaPrivilege(new \ExternalModules\ArrayQueryModule($flood))['state'] === $NO);
        check('C-09: and reading it stays bounded',
            (memory_get_usage() - $before) < 4 * 1024 * 1024);
    }

    /* =====================================================================
     * C-10  THE GATE PROBES THE TABLE THE WALK READS
     *
     * ScanCapabilities decides whether a bounded record walk is possible;
     * RecordManifestSource performs it. They are separate classes with separate
     * table-name rules, and for the whole of the durable scan's life those
     * rules disagreed: the gate said `FROM redcap_data` as a literal while the
     * walk read redcap_projects.data_table and accepted redcap_data[0-9]*.
     *
     * The failure this produced is the quiet one, not the loud one. REDCap
     * keeps redcap_data present as the default even where per-project tables
     * are in use, and the keyset probe deliberately tolerates an empty result
     * ("the QUERY working is the point"), so on a project whose data lives in
     * redcap_data7 the gate proved a walk of a table that project never
     * touches, and answered available. A gate that passes because SOME table
     * could be read is the same shape as the gate that passed because two
     * prerequisites existed — the shape ScanCapabilities' own docblock was
     * written against.
     *
     * The property asserted is AGREEMENT, not either side's implementation:
     * both are driven over one database double, and the table each NAMES IN
     * ITS OWN SQL is compared. That survives any future change to how either
     * resolves the name, which is what the two drifting copies did not.
     *
     * THE SCAN CLASSES ARE REQUIRED HERE, AT THE END, DELIBERATELY. Everything
     * above runs with ScanCapabilities.php loaded alone, which is the other
     * half of the contract: the file is required by UniversalValidator.php
     * BEFORE php/Scan/*, so its resolution of the data table is guarded by
     * class_exists() and falls back to the documented default when the Scan
     * classes are not loaded. C-01 through C-09 exercise that fallback; this
     * block exercises the delegation.
     * ===================================================================== */
    require_once __DIR__ . '/../php/Scan/ScanDb.php';
    require_once __DIR__ . '/../php/Scan/RecordManifestSource.php';

    /**
     * A database that answers by STATEMENT AND PARAMETER.
     *
     * The canned-needle double above matches on SQL text alone, and it cannot
     * express this fixture: both sides ask information_schema for a table's
     * columns with the table name as a BOUND PARAMETER, so "redcap_record_list
     * is absent but redcap_data7 is present" is invisible to a substring match.
     */
    class GateDb {
        /** What redcap_projects.data_table holds; null means the column does not exist. */
        public $dataTable = null;
        /** What redcap_projects.log_event_table holds. */
        public $logTable = 'redcap_log_event';
        /** table name => its columns. A table not listed here does not exist. */
        public $tables = [];
        /** table name => how many record rows it answers a walk with. */
        public $rows = [];
        /** Every statement, so the table each side named is observable. */
        public $sql = [];
        public function query($sql, $params = []) {
            $this->sql[] = $sql;
            if (strpos($sql, 'information_schema.tables') !== false) {
                $t = isset($params[0]) ? $params[0] : '';
                return isset($this->tables[$t]) ? [[1]] : [];
            }
            if (strpos($sql, 'information_schema.columns') !== false) {
                $t = isset($params[0]) ? $params[0] : '';
                if (!isset($this->tables[$t])) return [];
                $out = [];
                foreach ($this->tables[$t] as $c) $out[] = [$c];
                return $out;
            }
            if (strpos($sql, 'log_event_table') !== false) return [[$this->logTable]];
            if (strpos($sql, 'data_table') !== false) {
                // An older build has no such column, and a failed query is an
                // answer where a version number would only be a claim.
                if ($this->dataTable === null) throw new \RuntimeException('Unknown column data_table');
                return [[$this->dataTable]];
            }
            if (preg_match('/FROM\s+([a-z0-9_]+)/i', $sql, $m)) {
                $count = isset($this->rows[$m[1]]) ? $this->rows[$m[1]] : 0;
                $out = [];
                for ($i = 0; $i < $count; $i++) $out[] = ['R' . $i];
                return $out;
            }
            return [];
        }
    }

    /** The table a side named in its record-listing statement, from its own SQL. */
    function tableWalked(array $sql) {
        $seen = null;
        foreach ($sql as $s) {
            if (preg_match('/SELECT\s+record\s+FROM\s+([a-z0-9_]+)\s+WHERE\s+project_id/i', $s, $m)) {
                $seen = $m[1];
            }
        }
        return $seen;
    }

    {
        $MS = '\INSPIRE\UniversalValidator\Scan\RecordManifestSource';

        // F1  a per-project data table. redcap_data is NOT among this server's
        //     tables at all, which is the mirror case: the gate must neither
        //     refuse because the default table is empty nor pass because it
        //     read something else.
        $shard = new \GateDb();
        $shard->dataTable = 'redcap_data7';
        $shard->tables = ['redcap_data7' => ['project_id', 'record', 'field_name']];
        $shard->rows   = ['redcap_data7' => 1];
        $gate = $C::recordEnumeration($shard, PID);
        $gateSql = $shard->sql;
        $shard->sql = [];
        $walk = $MS::open(new \INSPIRE\UniversalValidator\Scan\ModuleDb($shard), PID,
            ['pk' => 'record_id']);
        $walkSql = $shard->sql;

        check('C-10: a sharded project can be enumerated', $gate['state'] === $OK);
        check('C-10: and the walk agrees it can be opened', $walk['ok'] === true);
        check('C-10: the gate and the walk name the SAME table',
            tableWalked($gateSql) !== null && tableWalked($gateSql) === tableWalked($walkSql));
        check('C-10: which is this project\'s table, not the default',
            tableWalked($gateSql) === 'redcap_data7');
        check('C-10: and the answer names it, so a failure sends the reader to the right table',
            strpos((string) $gate['via'], 'redcap_data7') === 0);
        // The assertion that fails on the hardcoded literal even if the one
        // above were somehow satisfied: no statement may name the default.
        $namedDefault = 0;
        foreach ($gateSql as $s) if (preg_match('/FROM\s+redcap_data\b(?![0-9])/i', $s)) $namedDefault++;
        check('C-10: no probe statement touches the default table on this server',
            $namedDefault === 0);

        // F2  CONTROL: no data_table column at all, which is the older build.
        //     Both sides fall back to redcap_data, and must still agree. The
        //     catalogue lists redcap_projects without the column: that, and
        //     only that, is what the walk takes for an older build (rv5a-1).
        $plain = new \GateDb();
        $plain->tables = ['redcap_data' => ['project_id', 'record', 'field_name'],
                          'redcap_projects' => ['project_id', 'log_event_table']];
        $plain->rows   = ['redcap_data' => 1];
        $g2 = $C::recordEnumeration($plain, PID);
        $g2Sql = $plain->sql;
        $plain->sql = [];
        $w2 = $MS::open(new \INSPIRE\UniversalValidator\Scan\ModuleDb($plain), PID,
            ['pk' => 'record_id']);
        check('C-10 control: a build with no data_table column still enumerates',
            $g2['state'] === $OK && $w2['ok'] === true);
        check('C-10 control: on the documented default, both sides',
            tableWalked($g2Sql) === 'redcap_data' && tableWalked($plain->sql) === 'redcap_data');

        // F3  CONTROL: the preferred source. Neither side should reach a data
        //     table at all, and they must agree about that too.
        $idx = new \GateDb();
        $idx->tables = ['redcap_record_list' => ['project_id', 'record', 'dag_id'],
                        'redcap_data'        => ['project_id', 'record', 'field_name']];
        $idx->rows   = ['redcap_record_list' => 1, 'redcap_data' => 1];
        $g3 = $C::recordEnumeration($idx, PID);
        $g3Sql = $idx->sql;
        $idx->sql = [];
        $w3 = $MS::open(new \INSPIRE\UniversalValidator\Scan\ModuleDb($idx), PID,
            ['pk' => 'record_id']);
        check('C-10 control: the record index is preferred by both sides',
            tableWalked($g3Sql) === 'redcap_record_list'
            && tableWalked($idx->sql) === 'redcap_record_list');
        check('C-10 control: and both accept it', $g3['state'] === $OK && $w3['ok'] === true);

        // F4  ONE BEHAVIOUR, TWO TRANSPORTS. GateDb returns plain arrays, so an
        //     empty result set arrives as [] - which is falsy. `if (!$q)` read
        //     that as a broken query and refused a walk that had just worked,
        //     while the cursor shape (FakeResult, above) was accepted. Same
        //     database, opposite answers, decided by the framework's return
        //     type. An empty project is legitimate here; only false and null
        //     are failures.
        $emptyProject = new \GateDb();
        $emptyProject->tables = ['redcap_data' => ['project_id', 'record', 'field_name']];
        $emptyProject->rows   = ['redcap_data' => 0];
        check('C-10: an array-shaped empty result is a working query, not a broken one',
            $C::recordEnumeration($emptyProject, PID)['state'] === $OK);

        // F5  rv5a-1: ONLY AN OLDER BUILD FALLS BACK. A failed read of a
        //     data_table column that exists is not "no such column", and a
        //     name the allowlist refuses is not redcap_data: both left the
        //     walk reading a table that held none of the project's rows.
        $mdb = function (\GateDb $g) { return new \INSPIRE\UniversalValidator\Scan\ModuleDb($g); };
        $blip = new \GateDb();
        $blip->tables = ['redcap_data' => ['project_id', 'record', 'field_name'],
                         'redcap_data2' => ['project_id', 'record', 'field_name'],
                         'redcap_projects' => ['project_id', 'data_table']];
        $blip->rows = ['redcap_data' => 1];
        check('rv5a-1: a data_table read that failed, on a build that has the column, names no table',
            $MS::dataTable($mdb($blip), PID) === null);
        check('rv5a-1: and the walk refuses rather than reading redcap_data',
            $MS::open($mdb($blip), PID, ['pk' => 'record_id'])['ok'] === false
            && tableWalked($blip->sql) === null);
        $unlisted = new \GateDb();
        $unlisted->tables = ['redcap_data' => ['project_id', 'record', 'field_name']];
        $unlisted->rows = ['redcap_data' => 1];
        check('rv5a-1: nor does one the catalogue cannot place',
            $MS::dataTable($mdb($unlisted), PID) === null);
        $odd = new \GateDb();
        $odd->dataTable = 'redcap_data; DROP TABLE x';
        $odd->tables = ['redcap_data' => ['project_id', 'record', 'field_name'],
                        'redcap_projects' => ['project_id', 'data_table']];
        check('rv5a-1: a name that is not a data table\'s is refused, not read as the default',
            $MS::dataTable($mdb($odd), PID) === null);
        $named = new \GateDb();
        $named->dataTable = 'redcap_data2';
        $named->tables = $blip->tables;
        check('rv5a-1 control: a name REDCap gives is used', $MS::dataTable($mdb($named), PID) === 'redcap_data2');

        // FRM-16: the data table and the log table are asked of REDCap's own
        // methods first, and the module's read of redcap_projects is what is
        // left when REDCap has no answer. The same allowlists hold either way.
        require_once __DIR__ . '/../php/Scan/SourceFence.php';
        $SF = '\INSPIRE\UniversalValidator\Scan\SourceFence';
        $read = function (\GateDb $g, $col) {
            foreach ($g->sql as $q) if (strpos($q, 'SELECT ' . $col . ' FROM redcap_projects') !== false) return true;
            return false;
        };
        $fresh = function () use ($blip) {
            $g = new \GateDb();
            $g->dataTable = 'redcap_data2';
            $g->tables = $blip->tables;
            return $g;
        };
        \REDCap::$tableAsked = [];
        \REDCap::$dataTable = 'redcap_data3';
        $g = $fresh();
        check('FRM-16: the data table REDCap::getDataTable() names is used, for this project, with no read of redcap_projects',
            $MS::dataTable($mdb($g), PID) === 'redcap_data3' && !$read($g, 'data_table')
            && \REDCap::$tableAsked === [['data', PID]]);
        foreach (['redcap_data; DROP TABLE x', "redcap_data2\n", '', false, 7, 'redcap_log_event'] as $bad) {
            \REDCap::$dataTable = $bad;
            $g = $fresh();
            check('FRM-16: an answer that is not a data table\'s name is not used, and the module reads the column (' . json_encode($bad) . ')',
                $MS::dataTable($mdb($g), PID) === 'redcap_data2' && $read($g, 'data_table'));
        }
        \REDCap::$dataTable = 'redcap_data3';
        \REDCap::$tableThrows = true;
        $g = $fresh();
        check('FRM-16: a getDataTable() that throws leaves the module\'s own read to decide',
            $MS::dataTable($mdb($g), PID) === 'redcap_data2' && $read($g, 'data_table'));
        \REDCap::$tableThrows = false;
        \REDCap::$dataTable = null;

        $logDb = function ($name) {
            $g = new \GateDb();
            $g->logTable = $name;
            return $g;
        };
        $canLog = property_exists('GateDb', 'logTable');
        if ($canLog) {
            \REDCap::$logTable = 'redcap_log_event9';
            $g = $logDb('redcap_log_event4');
            check('FRM-16: the log table REDCap::getLogEventTable() names is used, with no read of redcap_projects',
                $SF::resolveTable($mdb($g), PID) === 'redcap_log_event9' && !$read($g, 'log_event_table'));
            foreach (['redcap_log_event; DROP', "redcap_log_event2\n", '', null, 'redcap_data'] as $bad) {
                \REDCap::$logTable = $bad;
                $g = $logDb('redcap_log_event4');
                check('FRM-16: an answer that is not a log table\'s name is not used (' . json_encode($bad) . ')',
                    $SF::resolveTable($mdb($g), PID) === 'redcap_log_event4' && $read($g, 'log_event_table'));
            }
            \REDCap::$logTable = 'redcap_log_event9';
            \REDCap::$tableThrows = true;
            $g = $logDb('redcap_log_event4');
            check('FRM-16: a getLogEventTable() that throws leaves the module\'s own read to decide',
                $SF::resolveTable($mdb($g), PID) === 'redcap_log_event4');
            \REDCap::$tableThrows = false;
            \REDCap::$logTable = null;
        }
        check('FRM-16: the log table checks ran', $canLog);
        // The docs list what is read without a public method, and both of the above.
        $install = (string) file_get_contents(__DIR__ . '/../docs/INSTALL.md');
        $at = strpos($install, '### REDCap internals this module reads');
        $section = $at === false ? '' : substr($install, $at, (int) strpos($install, "\n## ", $at) - $at);
        $missing = [];
        foreach (['redcap_metadata', 'redcap_projects', 'redcap_data', 'redcap_record_list', 'redcap_record_counts',
                  'redcap_log_event', 'data_values', 'redcap_user_rights', 'redcap_user_roles', 'redcap_user_information',
                  'redcap_data_access_groups', 'redcap_locking_data', 'redcap_locking_records', '\\Project',
                  "\$GLOBALS['Proj']", "\$GLOBALS['super_user']", 'getDataTable', 'getLogEventTable', 'VALUES()', 'saveData'] as $name) {
            if (strpos($section, $name) === false) $missing[] = $name;
        }
        check('FRM-16: docs/INSTALL.md lists every REDCap internal the module reads (missing: ' . json_encode($missing) . ')',
            $at !== false && $missing === []);
        // ...and names no table the shipped PHP does not read, nor misses one it does.
        $shipped = '';
        foreach (array_merge([__DIR__ . '/../UniversalValidator.php'], glob(__DIR__ . '/../php/*.php'), glob(__DIR__ . '/../php/Scan/*.php'),
                             glob(__DIR__ . '/../pages/*.php')) as $f) {
            $shipped .= file_get_contents($f);
        }
        preg_match_all('/\b(?:FROM|JOIN)\s+(redcap_[a-z_]*[a-z])/', $shipped, $tm);
        $undocumented = [];
        foreach (array_unique($tm[1]) as $t) if (strpos($section, '`' . $t . '`') === false) $undocumented[] = $t;
        check('FRM-16: every REDCap table a shipped statement names is in that list (not: ' . json_encode($undocumented) . ')',
            count(array_unique($tm[1])) >= 8 && $undocumented === []);
    }

    // COMPAT-1: the extensions the module calls without a guard.
    $CX = '\INSPIRE\UniversalValidator\ScanCapabilities';
    check('COMPAT-1: this server loads every extension the module needs', $CX::missingExtensions() === []);
    check('COMPAT-1: a server without mbstring is told so',
        $CX::missingExtensions(function ($x) { return $x !== 'mbstring'; }) === ['mbstring']);
    check('COMPAT-1: ...and one without either is told both, in order',
        $CX::missingExtensions(function ($x) { return false; }) === ['mbstring', 'ctype']);

    echo "scan_capabilities_php: $n checks, $fail failure(s)\n";
    exit($fail ? 1 : 0);
}
