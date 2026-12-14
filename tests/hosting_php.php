<?php
/**
 * hosting_php.php — WHERE a rule is evaluated, and what a scan may certify.
 *
 * The third cross-instrument review found one defect wearing five costumes: the
 * module knew how to RESOLVE a reference for a given context, but nothing said
 * which contexts a rule belongs to. Every caller therefore picked its own, and
 * each picked wrongly in a different way.
 *
 *   H-01  a condition settled entirely on the server shipped as a bare
 *         constant, so a stale page-load verdict kept its configured HARD block
 *   H-02  the scan ran every rule in every context: a populated repeating field
 *         reported blank from the base row, an event-1 field reported blank in
 *         event 2, and one rule reported BOTH unconfigurable and hard-violated
 *   H-03  the save audit's reverse-dependency pass logged one copy of a base
 *         host's violation per unrelated repeat row of an unrelated instrument
 *   H-04  the unique aggregator substituted '' for anything it could not read,
 *         so two records whose composite key lives on independently repeating
 *         forms collided and were reported as duplicates of each other
 *   H-05  a scan certified 'complete' with the dictionary unread, with a record
 *         returned empty, and could not survive a throw from rule discovery
 *
 * H-07 is the same defect a sixth time, one layer down: the repeat-metadata
 * cache stored a PER-FORM answer under a form-independent key, so on a build
 * without getRepeatingFormsEvents the single-form probe made by hostContextsFor()
 * became the answer given to contextResolution() for every other form. An
 * instance-less repeating instrument then read as a resolved blank and the scan
 * reported a HARD violation against a value it had never read.
 *
 * Every check below fails on the pre-fix tree. The counts are exact — "not
 * zero" would pass on the amplification bug that produced four logs where one
 * was due.
 *
 * Run:  php tests/hosting_php.php
 */

namespace ExternalModules {
    if (PHP_SAPI !== 'cli') {
        // A test or a tool, never a page: answer a web request with 404 and stop.
        http_response_code(404);
        exit;
    }

    class AbstractExternalModule {
        /** The legacy one-request scan (tests/support/scan_facade.php, QUA-3). */
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        public $logCalls = []; public $subSettings = []; public $projectSettings = [];
        public $systemSettings = []; public $projectIdReturn = null;
        /** H-05/M-03: rule DISCOVERY is a read like any other and can throw. */
        public $settingsThrow = false;
        public function getSubSettings($k, $pid = null) {
            if ($this->settingsThrow) throw new \RuntimeException('simulated settings backend failure');
            $e = ($pid !== null && $pid !== '') ? $pid : $this->projectIdReturn;
            return $e ? $this->subSettings : [];
        }
        public function getProjectSetting($k, $pid = null) {
            $e = ($pid !== null && $pid !== '') ? $pid : $this->projectIdReturn;
            if (!$e) return null;
            return isset($this->projectSettings[$k]) ? $this->projectSettings[$k] : null;
        }
        /** Settable, so the durable-scan switch can be turned on in a test. */
        public function getSystemSetting($k) {
            return isset($this->systemSettings[$k]) ? $this->systemSettings[$k] : null;
        }
        public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
        /** Every statement the module issues, so a migration is observable. */
        public $sql = [];
        public function query($sql, $params = []) {
            $this->sql[] = $sql;
            if (strpos($sql, 'MAX(version)') !== false) return [[0]];
            // Version 2 asks the server what is already there, so a
            // migration interrupted between two ALTERs can resume. This
            // fixture is about HOSTING, not about the schema, so it answers
            // 'already applied' and lets migrate() get to the part this file
            // is actually testing.
            if (strpos($sql, 'information_schema.columns') !== false
                    || strpos($sql, 'information_schema.statistics') !== false) return [[1]];
            if (strpos($sql, 'project_id = 0') !== false) return [[0]];
            // Version 8's data step and its check (rvfix-N1): no run to mark.
            // A server answers both with one row, and an empty answer is a
            // read that did not work, which migrate() refuses.
            if (strpos($sql, 'SELECT MAX(run_id)') === 0
                    || strpos($sql, 'WHERE catchup_dirty <> ?') !== false) return [[0]];
            return [];
        }
        public function getProjectId() { return $this->projectIdReturn; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return count($this->logCalls); }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'EM.T.UV'; }
        public function getUser() { return new TestUser('nurse'); }
    }
    class TestUser {
        /**
         * A1/A2. Per-instrument rights, so a scenario can model REDCap's own
         * answer to "may this user open fb". null means the rights row cannot be
         * read at all, which must clear NOTHING.
         */
        public static $forms = ['fa' => '1', 'fb' => '1', 'fc' => '1', 'fr' => '1', 'f1' => '1',
                                'fz' => '1'];
        private $n; public function __construct($n) { $this->n = $n; }
        public function getUsername() { return $this->n; }
        public function hasDesignRights() { return true; }
        public function getRights($pid = null) {
            return \raw_rights(self::$forms === null ? [] : ['forms' => self::$forms]);
        }
    }
}

namespace {
    require_once __DIR__ . '/support/raw_rights.php';
    class REDCap {
        public static $data = []; public static $dictionary = [];
        public static $dictThrow = false;
        /** form => repeats?, per event. null = the metadata API is unavailable. */
        public static $repeating = null;
        /** [ ['event_id'=>.., 'form'=>..], ... ] or null = mapping unavailable. */
        public static $eventMappings = null;

        /**
         * H-06. Off by default so every scenario above keeps its exact behaviour.
         * When on, getData models REDCap faithfully: a BLANK field is omitted from
         * the output, and a record left with no rows at all is omitted entirely.
         * That is what made "record absent" indistinguishable from "read failed".
         */
        public static $filterByFields = false;
        /**
         * 'ok' | 'nonarray' | 'otherrecords' — the two shapes that ARE failures.
         *
         * R3-1 adds 'badnode': the call SUCCEEDS and returns an array, but one
         * record's node is not one. That is the shape the DAG filter was written
         * around rather than for — it could not be reached through 'nonarray',
         * which fails the whole read, so the fail-open branch had no test that
         * could see it.
         */
        public static $getDataMode = 'ok';
        /** A build where the record-id field cannot be established. */
        public static $pkAvailable = true;
        /**
         * H-07. A build that exposes isRepeatingForm but NOT the whole-event map.
         * That is the shape which forces repeatingFormsForEvent() onto its second,
         * PER-FORM source — the one whose answer describes only the forms it was
         * given. Off by default so every scenario above keeps its exact behaviour.
         */
        public static $repeatMapAvailable = true;
        /**
         * H-08. Microseconds to stall on every read, so a test can walk the scan
         * into its own execution deadline without needing a large fixture.
         */
        public static $sleepPerRead = 0;
        /** H-09. Every getData call's params, so a test can prove WHAT was asked for. */
        public static $getDataCalls = [];

        /**
         * R2O-2. REDCap reports a form nobody opened (gray status) as '0' unless
         * getData is asked for blanks with returnBlankForGrayFormStatus. A fixture
         * writes a gray status as '' - the answer WITH the key - and this turns
         * it into '0' for a read that did not ask. A status the fixture leaves
         * out stays out, so no older scenario changes.
         */
        private static function grayAsAsked(array $src, $blank) {
            if ($blank) return $src;
            $fix = function ($row) {
                if (!is_array($row)) return $row;
                foreach ($row as $f => $v) {
                    if ($v === '' && substr((string) $f, -9) === '_complete') $row[$f] = '0';
                }
                return $row;
            };
            foreach ($src as $rec => $node) {
                if (!is_array($node)) continue;
                foreach ($node as $k => $sub) {
                    if ($k !== 'repeat_instances') { $src[$rec][$k] = $fix($sub); continue; }
                    foreach ((is_array($sub) ? $sub : []) as $evt => $byKey) {
                        foreach ((is_array($byKey) ? $byKey : []) as $rk => $byInst) {
                            foreach ((is_array($byInst) ? $byInst : []) as $i => $row) {
                                $src[$rec]['repeat_instances'][$evt][$rk][$i] = $fix($row);
                            }
                        }
                    }
                }
            }
            return $src;
        }

        public static function getData($p) {
            self::$getDataCalls[] = ['fields' => isset($p['fields']) ? array_values((array) $p['fields']) : null,
                                     'records' => isset($p['records']) ? count($p['records']) : 0,
                                     'blankGray' => !empty($p['returnBlankForGrayFormStatus'])];
            if (self::$sleepPerRead > 0) usleep(self::$sleepPerRead);
            if (self::$getDataMode === 'nonarray') return false;
            if (self::$getDataMode === 'otherrecords') return ['999' => [1 => ['record_id' => '999']]];
            if (self::$getDataMode === 'badnode' && empty($p['records'])) {
                // The id read only. Chunk reads stay normal, so a record that
                // survives the filter is still scanned exactly as usual.
                $out = [];
                foreach (self::$data as $rec => $node) $out[$rec] = $node;
                $out['9'] = 'not-an-array';
                return $out;
            }
            // A chunk read names the records it wants and gets ONLY those. Until
            // 1.6.3 this mock returned the whole project regardless, so a caller
            // that asked for the wrong slice still saw every record and behaved
            // identically — which made scanProject's chunking (the array_chunk at
            // :2182 and the chunk read at :2188) unfalsifiable. The record list
            // itself is read WITHOUT 'records', so the pre-read is unaffected.
            $src = self::$data;
            if (!empty($p['records'])) {
                $only = [];
                foreach ($p['records'] as $r) {
                    if (array_key_exists($r, self::$data)) $only[$r] = self::$data[$r];
                }
                $src = $only;
            }
            $src = self::grayAsAsked($src, !empty($p['returnBlankForGrayFormStatus']));
            if (!self::$filterByFields || empty($p['fields'])) return $src;
            $want = array_flip($p['fields']);
            $strip = function (array $row) use ($want) {
                $r = [];
                foreach ($row as $f => $v) {
                    if (isset($want[$f]) && $v !== '' && $v !== null) $r[$f] = $v;
                }
                return $r;
            };
            $out = [];
            foreach ($src as $rec => $node) {
                $keep = [];
                foreach ($node as $k => $sub) {
                    if ($k === 'repeat_instances' || !is_array($sub)) continue;
                    $row = $strip($sub);
                    if ($row) $keep[$k] = $row;
                }
                if (isset($node['repeat_instances']) && is_array($node['repeat_instances'])) {
                    $ri = [];
                    foreach ($node['repeat_instances'] as $evt => $byForm) {
                        foreach ((is_array($byForm) ? $byForm : []) as $form => $byInst) {
                            foreach ((is_array($byInst) ? $byInst : []) as $i => $row) {
                                $r = $strip(is_array($row) ? $row : []);
                                if ($r) $ri[$evt][$form][$i] = $r;
                            }
                        }
                    }
                    if ($ri) $keep['repeat_instances'] = $ri;
                }
                if ($keep) $out[$rec] = $keep;
            }
            return $out;
        }
        /** A4. Every dictionary read, so "did it ask again?" is a fact. */
        public static $dictCalls = 0;
        public static function getDataDictionary($pid, $f = 'array') {
            self::$dictCalls++;
            if (self::$dictThrow) throw new \RuntimeException('simulated dictionary failure');
            return self::$dictionary;
        }
        /**
         * The SECOND source userFormRights() tries. It answered with a fixed
         * full-access map, so a scenario that emptied the user object's rights
         * still got cleared here and the fail-closed branch was unreachable.
         */
        public static function getUserRights($pid = null, $u = null) {
            $f = \ExternalModules\TestUser::$forms;
            return $f === null ? [] : ['nurse' => ['forms' => $f]];
        }
        // AN ID->NAME MAP, BECAUSE THE MODULE NOW HAS ONE DAG AXIS. Wave 6
        // moved every scope value onto the numeric group id; scanProject()
        // resolves it back to the exported unique name through
        // ScanPageView::dagNameOf(), which reads exactly this. A stub that
        // returned '' unconditionally made every group unresolvable, which the
        // production code now correctly refuses - so the four DAG-scoped cases
        // below hand in ids and this answers with the names their fixture data
        // carries in redcap_data_access_group.
        public static $groupNames = [7 => 'north', 31 => 'south'];
        public static function getGroupNames($a = false, $b = null) {
            if ($b === null) return self::$groupNames;
            return isset(self::$groupNames[(int) $b]) ? self::$groupNames[(int) $b] : '';
        }
        public static function getRecordIdField() { return self::$pkAvailable ? 'record_id' : ''; }
        public static function getInstrumentEventMappings($pid = null) { return self::$eventMappings; }
        public static function getEventNames($u = false, $x = false, $evt = null) { return 'event_' . $evt . '_arm_1'; }
        public static function getRepeatingFormsEvents($pid = null) {
            return self::$repeatMapAvailable ? self::$repeating : null;
        }
        public static function isRepeatingForm($e = null, $f = null) {
            if (self::$repeating === null) return null;
            return isset(self::$repeating[$e][$f]);
        }
    }
    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';

    $n = 0; $fail = 0;
    function check($label, $cond) {
        global $n, $fail; $n++;
        if (!$cond) { $fail++; fwrite(STDERR, "FAIL: $label\n"); }
    }

    const PID = 700;

    /** field => [form, annotation] */
    function dict(array $spec) {
        $d = [];
        foreach ($spec as $f => $s) {
            $d[$f] = ['field_type' => 'text', 'form_name' => $s[0],
                      'field_annotation' => isset($s[1]) ? $s[1] : ''];
        }
        return $d;
    }
    function mkMod($dict, $data, $repeating = null, $mappings = null, $subs = []) {
        $m = new \INSPIRE\UniversalValidator\UniversalValidator();
        $m->subSettings = $subs; $m->projectSettings = ['log-values' => ''];
        $m->projectIdReturn = PID;
        \REDCap::$dictionary = $dict; \REDCap::$data = $data;
        \REDCap::$repeating = $repeating; \REDCap::$eventMappings = $mappings;
        \REDCap::$dictThrow = false;
        \REDCap::$filterByFields = false; \REDCap::$getDataMode = 'ok'; \REDCap::$pkAvailable = true;
        REDCap::$sleepPerRead = 0; REDCap::$getDataCalls = [];
        \REDCap::$repeatMapAvailable = true;
        \REDCap::$dictCalls = 0;
        \ExternalModules\TestUser::$forms = ['fa' => '1', 'fb' => '1', 'fc' => '1', 'fr' => '1',
                                             'f1' => '1', 'fz' => '1'];
        return $m;
    }
    function viols($m) { return array_values(array_filter($m->logCalls, function ($c) { return $c[0] === 'invalid-id-saved'; })); }
    function unconf($m) { return array_values(array_filter($m->logCalls, function ($c) { return $c[0] === 'rule-unconfigurable'; })); }
    /** A private static of the module, or null on a tree without it (so the check fails, not the run). */
    function r2o2Private($name) {
        try {
            $r = new \ReflectionMethod('\INSPIRE\UniversalValidator\UniversalValidator', $name);
        } catch (\ReflectionException $e) {
            return null;
        }
        $r->setAccessible(true);
        return $r;
    }
    function vcount($res, $type = null) {
        $k = 0;
        foreach ($res['violations'] as $v) if ($type === null || $v['type'] === $type) $k++;
        return $k;
    }
    function render($m, $form, $rec = '1', $evt = 1, $inst = 1) {
        ob_start();
        $m->redcap_data_entry_form_top(PID, $rec, $form, $evt, null, $inst);
        $html = ob_get_clean();
        preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm);
        return json_decode(isset($mm[1]) ? $mm[1] : 'null', true);
    }
    function ruleOf($cfg, $f) {
        foreach ((isset($cfg['rules']) ? $cfg['rules'] : []) as $r) {
            if (in_array($f, isset($r['fields']) ? $r['fields'] : [], true)) return $r;
        }
        return null;
    }

    /* =====================================================================
     * H-01  a condition settled on the server is a SNAPSHOT, not a fact
     * ===================================================================== */
    {
        // Every operand of the assert is on another instrument, so the whole
        // comparison is decided at render time. It used to ship as a bare
        // ["const",false] with the rule's configured HARD block intact: a stale
        // false blocked a valid save and a stale true accepted an invalid one.
        $D = dict([
            'record_id' => ['fa'],
            'a_val'     => ['fa', '@UVASSERT={"assert":"[b_open]=\'1\'","message":"gate","blockSave":"hard"}'],
            'b_open'    => ['fb'],
        ]);
        $data = [1 => [1 => ['record_id' => '1', 'a_val' => 'X', 'b_open' => '9']]];
        $r = ruleOf(render(mkMod($D, $data), 'fa'), 'a_val');
        check('H-01: a fully off-page assert still folds to a constant',
            $r !== null && isset($r['assertAst']) && $r['assertAst'][0] === 'const');
        check('H-01: and it now NAMES the off-page field it was read from',
            $r !== null && isset($r['snapshotFields']) && in_array('b_open', $r['snapshotFields'], true));

        // The same for the applicability GATE. A stale "when" switches a rule on
        // or off, which is exactly as wrong as a stale verdict.
        $D2 = dict([
            'record_id' => ['fa'],
            'a_val'     => ['fa', '@UVASSERT={"assert":"[a_val]=\'OK\'","when":"[b_open]=\'1\'","message":"gated","blockSave":"hard"}'],
            'b_open'    => ['fb'],
        ]);
        $r2 = ruleOf(render(mkMod($D2, [1 => [1 => ['record_id' => '1', 'a_val' => 'X', 'b_open' => '1']]]), 'fa'), 'a_val');
        check('H-01: a cross-instrument "when" gate is reported as a snapshot too',
            $r2 !== null && isset($r2['snapshotFields']) && in_array('b_open', $r2['snapshotFields'], true));
        check('H-01: the gate\'s own assert stays LIVE (only the gate was off-page)',
            $r2 !== null && isset($r2['assertAst']) && $r2['assertAst'][0] === 'cmp');

        // CONTROL: a same-instrument rule is not a snapshot and must keep its
        // block. Marking everything advisory would be a silent regression.
        $D3 = dict([
            'record_id' => ['fa'],
            'a_val'     => ['fa', '@UVASSERT={"assert":"[a_val]=[a_two]","message":"same form","blockSave":"hard"}'],
            'a_two'     => ['fa'],
        ]);
        $r3 = ruleOf(render(mkMod($D3, [1 => [1 => ['record_id' => '1', 'a_val' => 'X', 'a_two' => 'X']]]), 'fa'), 'a_val');
        check('H-01 control: a same-instrument assert carries NO snapshotFields',
            $r3 !== null && !isset($r3['snapshotFields']));
        check('H-01 control: and keeps its hard block',
            $r3 !== null && isset($r3['blockSave']) && $r3['blockSave'] === 'hard');
    }

    /* =====================================================================
     * H-02  the scan evaluated every rule in every context
     * ===================================================================== */
    {
        // A populated field on a REPEATING form, reported blank because the scan
        // also evaluated the rule in the record's base row.
        $D = dict(['record_id' => ['fa'], 'r_val' => ['fr', '@UVREQUIRED']]);
        $data = [1 => [
            1 => ['record_id' => '1'],
            'repeat_instances' => [1 => ['fr' => [1 => ['r_val' => 'FILLED']]]],
        ]];
        $res = mkMod($D, $data, [1 => ['fr' => null]])->scanProject(PID);
        check('H-02: a populated repeating field is not reported blank from the base row',
            vcount($res) === 0);
        check('H-02: and the scan still completes', $res['status'] === 'complete');

        // The same rule with the instance genuinely blank must STILL fire —
        // otherwise the fix above is just a disabled check. Instance 1 was SAVED
        // with the field blank, so it carries a status: REDCap has no row for an
        // instance nobody saved, and the scan checks only started forms (R2O-2).
        $blank = [1 => [
            1 => ['record_id' => '1'],
            'repeat_instances' => [1 => ['fr' => [1 => ['r_val' => '', 'fr_complete' => '0'],
                                                 2 => ['r_val' => 'X']]]],
        ]];
        $res = mkMod($D, $blank, [1 => ['fr' => null]])->scanProject(PID);
        check('H-02 contrast: a genuinely blank instance IS reported', vcount($res) === 1);
        check('H-02 contrast: at the instance that is actually blank',
            count($res['violations']) === 1 && (string) $res['violations'][0]['instance'] === '1');
    }
    {
        // A field collected only in event 1, reported blank in event 2.
        $D = dict(['record_id' => ['f1'], 'e1_val' => ['f1', '@UVREQUIRED']]);
        $data = [1 => [1 => ['record_id' => '1', 'e1_val' => 'X'], 2 => ['record_id' => '1']]];
        $map = [['event_id' => 1, 'form' => 'f1'], ['event_id' => 2, 'form' => 'fb']];
        $res = mkMod($D, $data, [], $map)->scanProject(PID);
        check('H-02: a rule is not evaluated in an event its form is not mapped to',
            vcount($res) === 0);
    }
    {
        // A NON-repeating host asserting against a field on a repeating form.
        // Old behaviour: unconfigurable in the base row AND a hard violation in
        // the repeat row, for one record, from one rule.
        $D = dict([
            'record_id' => ['fa'],
            'a_val'     => ['fa', '@UVASSERT={"assert":"[a_val]=[b_rep]","message":"x","blockSave":"hard"}'],
            'b_rep'     => ['fb'],
        ]);
        $data = [1 => [
            1 => ['record_id' => '1', 'a_val' => 'X'],
            'repeat_instances' => [1 => ['fb' => [1 => ['b_rep' => 'Y']]]],
        ]];
        $res = mkMod($D, $data, [1 => ['fb' => null]])->scanProject(PID);
        check('H-02: no violation is invented in the REFERENCED form\'s repeat row',
            vcount($res) === 0);
        check('H-02: the undefined pairing is reported once, as a rule problem',
            count($res['unconfigurable']) === 1);

        // Blank on the other repeating instrument is the same undefined pairing,
        // not a resolved blank that happens to fail the assert.
        $blank = [1 => [
            1 => ['record_id' => '1', 'a_val' => 'X'],
            'repeat_instances' => [1 => ['fb' => [1 => ['b_rep' => '']]]],
        ]];
        $res = mkMod($D, $blank, [1 => ['fb' => null]])->scanProject(PID);
        check('H-02: an omitted blank cross-repeat reference invents no violation either',
            vcount($res) === 0);
    }

    /* =====================================================================
     * H-03  reverse-dependency amplification and misattribution
     * ===================================================================== */
    {
        // The rule lives on fa. fa does NOT repeat. fc repeats three times and
        // has nothing to do with the rule. Saving fb (the referenced form) used
        // to log the one violation FOUR times: once as fb, then once per fc row.
        $D = dict([
            'record_id' => ['fb'],
            'a_val'     => ['fa', '@UVASSERT={"assert":"[a_val]=[b_open]","message":"must match","blockSave":"hard"}'],
            'b_open'    => ['fb'],
            'unrelated' => ['fc'],
        ]);
        $data = [1 => [
            1 => ['record_id' => '1', 'a_val' => 'OLD', 'b_open' => 'NEW'],
            'repeat_instances' => [1 => ['fc' => [
                1 => ['unrelated' => 'p'], 2 => ['unrelated' => 'q'], 3 => ['unrelated' => 'r'],
            ]]],
        ]];
        $m = mkMod($D, $data, [1 => ['fc' => null]]);
        $m->redcap_save_record(PID, '1', 'fb', 1, null, null, null, 1);
        $v = viols($m);
        check('H-03: a base host logs its violation EXACTLY once', count($v) === 1);
        check('H-03: at the host instrument, not the saved one',
            count($v) === 1 && $v[0][1]['instrument'] === 'fa');
        check('H-03: and at instance 1, not an unrelated form\'s repeat row',
            count($v) === 1 && (string) $v[0][1]['instance'] === '1');
        check('H-03: no rule problem is invented for the unrelated repeat rows',
            count(unconf($m)) === 0);
    }
    {
        // A genuinely REPEATING host: every instance is audited, once each, and
        // the trigger form's base row produces no spurious rule problem.
        $D = dict([
            'record_id' => ['fb'],
            'a_val'     => ['fa', '@UVASSERT={"assert":"[a_val]=[b_open]","message":"must match","blockSave":"hard"}'],
            'b_open'    => ['fb'],
        ]);
        $data = [1 => [
            1 => ['record_id' => '1', 'b_open' => 'NEW'],
            'repeat_instances' => [1 => ['fa' => [
                1 => ['a_val' => 'OLD'], 2 => ['a_val' => 'NEW'], 3 => ['a_val' => 'OTHER'],
            ]]],
        ]];
        $m = mkMod($D, $data, [1 => ['fa' => null]]);
        $m->redcap_save_record(PID, '1', 'fb', 1, null, null, null, 1);
        $v = viols($m);
        $inst = array_map(function ($c) { return (string) $c[1]['instance']; }, $v);
        sort($inst);
        check('H-03: a repeating host has BOTH broken instances found', count($v) === 2);
        check('H-03: instances 1 and 3, and the matching instance 2 is left alone',
            $inst === ['1', '3']);
        check('H-03: no false rule problem for the trigger form\'s base row',
            count(unconf($m)) === 0);
    }

    /* =====================================================================
     * H-04  the unique aggregator ignored resolution and host scope
     * ===================================================================== */
    {
        // uid lives on the base form; the composite partner lives on an
        // independently repeating form, so the tuple (uid, b_rep) is undefined.
        // Substituting '' made both records key on (SAME, '') — a false duplicate.
        $D = dict([
            'record_id' => ['fa'],
            'uid'       => ['fa', '@UVUNIQUE={"with":["b_rep"]}'],
            'b_rep'     => ['fb'],
        ]);
        $data = [
            1 => [1 => ['record_id' => '1', 'uid' => 'SAME'],
                  'repeat_instances' => [1 => ['fb' => [1 => ['b_rep' => 'A']]]]],
            2 => [1 => ['record_id' => '2', 'uid' => 'SAME'],
                  'repeat_instances' => [1 => ['fb' => [1 => ['b_rep' => 'B']]]]],
        ];
        $res = mkMod($D, $data, [1 => ['fb' => null]])->scanProject(PID);
        check('H-04: an undefined composite pairing is NOT a duplicate',
            vcount($res, 'unique') === 0);
        check('H-04: it is reported as a rule problem instead',
            count($res['unconfigurable']) === 1);
    }
    {
        // A REAL duplicate on a base field, with unrelated repeat rows present.
        // Each record used to be collected once per context: 2 records x 4
        // contexts = 8 findings for one duplicate pair.
        $D = dict([
            'record_id' => ['fa'],
            'uid'       => ['fa', '@UVUNIQUE'],
            'unrelated' => ['fc'],
        ]);
        $rep = ['repeat_instances' => [1 => ['fc' => [1 => ['unrelated' => 'p'], 2 => ['unrelated' => 'q'], 3 => ['unrelated' => 'r']]]]];
        $data = [
            1 => [1 => ['record_id' => '1', 'uid' => 'DUP']] + $rep,
            2 => [1 => ['record_id' => '2', 'uid' => 'DUP']] + $rep,
        ];
        $res = mkMod($D, $data, [1 => ['fc' => null]])->scanProject(PID);
        check('H-04: a real duplicate is reported once per record, not once per row',
            vcount($res, 'unique') === 2);
    }

    /* =====================================================================
     * H-05  what a scan may certify
     * ===================================================================== */
    {
        // A settings rule survives a dictionary failure; annotation rules cannot,
        // because annotations LIVE in the dictionary. Scanning the survivor and
        // calling the project clean hides every rule that vanished.
        $row = ['rule-type' => 'required', 'fields' => ['a_val'], 'fields-csv' => '', 'when' => '',
                'assert' => '', 'message' => 'needed', 'algorithm' => 'iso7064_mod37_36',
                'source' => '', 'suggest-fix' => '', 'pattern' => '', 'strip' => '',
                'keep-chars' => '', 'id-lengths' => '', 'id-min-len' => '', 'id-max-len' => '',
                'expected-count' => '', 'block-save' => 'hard'];
        $m = mkMod(dict(['record_id' => ['fa'], 'a_val' => ['fa']]),
                   [1 => [1 => ['record_id' => '1', 'a_val' => 'X']]], [], null, [$row]);
        \REDCap::$dictThrow = true;
        $res = $m->scanProject(PID);
        check('H-05: an unreadable dictionary can never be reported as complete',
            $res['status'] !== 'complete');
        check('H-05: and the reason is stated', !empty($res['incomplete']));
    }
    {
        // EE-2. A record whose every READ field is blank. getData omits a blank
        // field, so without the record-id field in the request the record comes
        // back with no node at all: the legacy scan reported it "requested but
        // not returned", and the durable worker, since H18 asks whether it
        // still exists, filed it UNREADABLE on every run. It is exactly the
        // record @UVREQUIRED exists to flag. The form WAS saved, blank, so it
        // has a status: since R2O-2 the scan checks a form only where it was
        // started, and this is the case that must still fire.
        $D = dict(['record_id' => ['fa'], 'a_val' => ['fa', '@UVREQUIRED']]);
        $data = [1 => [1 => ['record_id' => '1', 'a_val' => '', 'fa_complete' => '0']]];
        $m = mkMod($D, $data);
        \REDCap::$filterByFields = true;              // model REDCap: blanks are omitted
        $res = $m->scanProject(PID);
        check('EE-2: the legacy scan examines a record whose every read field is blank',
            $res['status'] === 'complete' && empty($res['incomplete']));
        check('EE-2: and reports the blank required field', vcount($res) === 1);

        $m = mkMod($D, $data);
        \REDCap::$filterByFields = true;
        $ctx = $m->durableScanContext(PID, ['generation' => 1, 'runSeq' => 1], null);
        $got = (!empty($ctx['ok']) && is_callable($ctx['read'])) ? $ctx['read'](['1']) : null;
        check('EE-2: the durable read returns a node for that record',
            is_array($got) && !empty($got['ok']) && isset($got['data'][1]));
        $ev = isset($got['data'][1]) ? $ctx['evaluate']('1', $got['data'][1]) : null;
        check('EE-2: and evaluating it files the blank required field',
            is_array($ev) && $ev['why'] === null && count($ev['findings']) === 1);
    }
    {
        // REDCap returned the record, with nothing in it. Zero contexts is not
        // zero violations.
        $D = dict(['record_id' => ['fa'], 'a_val' => ['fa', '@UVREQUIRED']]);
        $res = mkMod($D, [1 => []])->scanProject(PID);
        check('H-05: a record returned with no data rows makes the scan incomplete',
            $res['status'] === 'incomplete');
        check('H-05: and it is named', count($res['incomplete']) === 1);
    }
    {
        // Rule discovery throwing used to escape scanProject entirely: the
        // operator got a PHP error page and no record of a partial scan (M-03).
        $D = dict(['record_id' => ['fa'], 'a_val' => ['fa', '@UVREQUIRED']]);
        $m = mkMod($D, [1 => [1 => ['record_id' => '1', 'a_val' => 'X']]]);
        $m->settingsThrow = true;
        $threw = false;
        try { $res = $m->scanProject(PID); } catch (\Throwable $e) { $threw = true; $res = null; }
        check('M-03: a settings-backend failure does not escape the scan', !$threw);
        check('M-03: it is reported as a failed scan', $res && $res['status'] === 'failed');
        check('M-03: with a non-sensitive reason', $res && count($res['incomplete']) === 1);
    }
    {
        // CONTROL: the ordinary path still certifies a clean project, or the
        // three checks above are satisfied by a scan that never says 'complete'.
        $D = dict(['record_id' => ['fa'], 'a_val' => ['fa', '@UVREQUIRED']]);
        $res = mkMod($D, [1 => [1 => ['record_id' => '1', 'a_val' => 'X']]])->scanProject(PID);
        check('H-05 control: a fully readable clean project IS complete',
            $res['status'] === 'complete' && !$res['violations']);
    }

    /* =====================================================================
     * R2O-2  a form designated on an event but never opened there
     *
     * Both scan reads ask for the record-id field (EE-2), and REDCap stores a
     * record-id row on every event the record has any data in, so every such
     * event became a context. An adverse-event form designated on every visit
     * was then checked on every visit: each visit without an adverse event
     * was a @UVREQUIRED finding, and the project could never certify clean.
     *
     * The scan now checks a host form only where it was STARTED: its status
     * field, or a field the scan reads from it, holds a value there. Gray
     * statuses are written '' - what REDCap returns when asked for blanks.
     * ===================================================================== */
    {
        // fa (enrolment) on event 1, fb (visit) on event 2, fc (adverse event)
        // designated on BOTH. An AE was filed on event 1; on event 2 only the
        // visit form was saved.
        $D = dict(['record_id' => ['fa'], 'a_val' => ['fa'], 'v_note' => ['fb'],
                   'ae_req' => ['fc', '@UVREQUIRED']]);
        $maps = [['event_id' => 1, 'form' => 'fa'], ['event_id' => 1, 'form' => 'fc'],
                 ['event_id' => 2, 'form' => 'fb'], ['event_id' => 2, 'form' => 'fc']];
        $visit2 = function (array $ae) {
            return [1 => [1 => ['record_id' => '1', 'a_val' => 'X', 'fa_complete' => '2',
                                'ae_req' => 'Y', 'fc_complete' => '2'],
                          2 => ['record_id' => '1', 'v_note' => 'seen', 'fb_complete' => '2',
                                'ae_req' => ''] + $ae]];
        };
        $notOpened  = $visit2(['fc_complete' => '']);
        $savedBlank = $visit2(['fc_complete' => '0']);
        $legacy = function (array $data) use ($D, $maps) {
            $m = mkMod($D, $data, null, $maps);
            \REDCap::$filterByFields = true;              // model REDCap: blanks are omitted
            return $m->scanProject(PID);
        };
        $durable = function (array $data) use ($D, $maps) {
            $m = mkMod($D, $data, null, $maps);
            \REDCap::$filterByFields = true;
            $ctx = $m->durableScanContext(PID, ['generation' => 1, 'runSeq' => 1], null);
            $got = $ctx['read'](['1']);
            $ev = isset($got['data'][1]) ? $ctx['evaluate']('1', $got['data'][1]) : null;
            return ['m' => $m, 'ctx' => $ctx, 'node' => isset($got['data'][1]) ? $got['data'][1] : null,
                    'ev' => $ev];
        };
        $where = function (array $rows) {
            $out = [];
            foreach ($rows as $v) $out[] = $v['event_id'] . ':' . $v['field'];
            sort($out);
            return $out;
        };

        // (a) never opened on event 2: no finding there, legacy and durable.
        $res = $legacy($notOpened);
        check('R2O-2: an AE form never opened on a visited event is not a finding (legacy)',
            $res['status'] === 'complete' && empty($res['incomplete']) && vcount($res) === 0);
        $chunk = null;
        foreach (\REDCap::$getDataCalls as $c) if ($c['records'] > 0) $chunk = $c;
        check('R2O-2: the chunk read asks for the host status field, as blanks',
            $chunk !== null && in_array('fc_complete', $chunk['fields'], true) && $chunk['blankGray'] === true);
        $d = $durable($notOpened);
        check('R2O-2: nor in the durable scan, which still examined both events',
            is_array($d['ev']) && $d['ev']['why'] === null && !$d['ev']['findings']
            && $d['ev']['contexts'] === 2);
        $last = end(\REDCap::$getDataCalls);
        check('R2O-2: the durable read asks for it the same way',
            in_array('fc_complete', $last['fields'], true) && $last['blankGray'] === true);

        // (b) the same AE form SAVED on event 2 with the field blank: a finding.
        $res = $legacy($savedBlank);
        check('R2O-2: an AE form saved blank on event 2 IS a finding (legacy)',
            $where($res['violations']) === ['2:ae_req']);
        $d = $durable($savedBlank);
        check('R2O-2: and in the durable scan',
            is_array($d['ev']) && $where($d['ev']['findings']) === ['2:ae_req']);

        // A field of the host form the scan reads is evidence too: a form with
        // data and no stored status (an import) counts as started.
        $DW = dict(['record_id' => ['fa'], 'a_val' => ['fa'], 'v_note' => ['fb'],
                    'ae_req' => ['fc', '@UVREQUIRED={"when":"[ae_grade]<>\'\'"}'], 'ae_grade' => ['fc']]);
        $m = mkMod($DW, $visit2(['ae_grade' => '3']), null, $maps);
        \REDCap::$filterByFields = true;
        check('R2O-2: a read field with a value starts the form without a status',
            $where($m->scanProject(PID)['violations']) === ['2:ae_req']);

        // A checkbox arrives as code => '0'/'1' on every row: only a TICKED box
        // is something somebody entered. ae_sx is read through the visit form's
        // condition, so it is a field the scan reads from fc.
        $DC = dict(['record_id' => ['fa'], 'a_val' => ['fa'],
                    'v_note' => ['fb', '@UVREQUIRED={"when":"[ae_sx(1)]=\'1\'"}'],
                    'ae_req' => ['fc', '@UVREQUIRED'], 'ae_sx' => ['fc']]);
        $DC['ae_sx']['field_type'] = 'checkbox';
        $DC['ae_sx']['select_choices_or_calculations'] = '1, Fever | 2, Rash';
        $m = mkMod($DC, $visit2(['ae_sx' => ['1' => '0', '2' => '1']]), null, $maps);
        \REDCap::$filterByFields = true;
        check('R2O-2: a ticked checkbox starts the form',
            $where($m->scanProject(PID)['violations']) === ['2:ae_req']);
        $m = mkMod($DC, $visit2(['ae_sx' => ['1' => '0', '2' => '0'], 'fc_complete' => '']), null, $maps);
        \REDCap::$filterByFields = true;
        $res = $m->scanProject(PID);
        check('R2O-2: an all-unticked checkbox does not',
            $where($res['violations']) === [] && !$res['unconfigurable']);

        // (d) A plan that does not carry the status fields keeps every
        // designated context: the gate needs the signal, never assumes it.
        $d = $durable($notOpened);
        $old = $d['ctx']['plan'];
        unset($old['formStatusFields']);
        $ev = $d['m']->durableEvaluateRecord($old, PID, '1', $d['node'], 1, 'r2o2-test-key',
                                             $old['ruleIds']);
        check('R2O-2: a plan without status fields behaves as before (finding on event 2)',
            $ev['why'] === null && $where($ev['findings']) === ['2:ae_req']);
        $rp = r2o2Private('scanReadParams');
        $params = $rp ? $rp->invoke(null, $old, PID, ['1'], 'record_id') : null;
        check('R2O-2: and its read asks for neither status fields nor blanks',
            is_array($params) && !isset($params['returnBlankForGrayFormStatus'])
            && !array_filter($params['fields'], function ($f) { return substr($f, -9) === '_complete'; }));
    }
    {
        // (c) and H-05. A classic record created through another form: the
        // record-id row exists, the host form was never started anywhere. It
        // was EXAMINED and had nothing to check - not unreadable, not skipped.
        $D = dict(['record_id' => ['fa'], 'a_val' => ['fa', '@UVREQUIRED'], 'b_note' => ['fb']]);
        $data = [1 => [1 => ['record_id' => '1', 'b_note' => 'x', 'fb_complete' => '2', 'fa_complete' => '']]];
        $m = mkMod($D, $data);
        \REDCap::$filterByFields = true;
        $res = $m->scanProject(PID);
        check('R2O-2/H-05: a record whose host form was never started is examined, not incomplete',
            $res['status'] === 'complete' && empty($res['incomplete']) && vcount($res) === 0
            && $res['stats']['contexts'] === 1);
        $m = mkMod($D, $data);
        \REDCap::$filterByFields = true;
        $ctx = $m->durableScanContext(PID, ['generation' => 1, 'runSeq' => 1], null);
        $got = $ctx['read'](['1']);
        $ev = $ctx['evaluate']('1', $got['data'][1]);
        check('R2O-2/H-05: and the durable worker files it examined with nothing found',
            $ev['why'] === null && !$ev['findings'] && $ev['contexts'] === 1);
        // H-05 keeps its meaning for a node that really holds nothing.
        $empty = $ctx['evaluate']('1', []);
        check('R2O-2/H-05: an EMPTY node is still not checked, and says so',
            is_string($empty['why']) && $empty['why'] !== '');
        $junk = $ctx['evaluate']('1', [1 => 'not-a-row']);
        check('R2O-2/H-05: nor is a garbled one',
            is_string($junk['why']) && $junk['why'] !== '');

        // A rule ON the record-id field is not gated: the record id is stored
        // wherever the record exists, so it is always entered, even when the
        // first instrument was never saved.
        $DI = dict(['record_id' => ['fa', '@UVASSERT={"assert":"[record_id] = \'zzz\'"}'],
                    'a_val' => ['fa'], 'b_note' => ['fb']]);
        $m = mkMod($DI, $data);
        \REDCap::$filterByFields = true;
        $res = $m->scanProject(PID);
        check('R2O-2: a rule on the record-id field is checked although its form was never started',
            count($res['violations']) === 1 && $res['violations'][0]['field'] === 'record_id');

        // Nor is the record id EVIDENCE for its form, even where a rule reads it:
        // it is stored on every row the record has, whatever was opened.
        $DR = dict(['record_id' => ['fa'], 'a_val' => ['fa', '@UVREQUIRED={"when":"[record_id]<>\'\'"}'],
                    'b_note' => ['fb']]);
        $m = mkMod($DR, $data);
        \REDCap::$filterByFields = true;
        $res = $m->scanProject(PID);
        check('R2O-2: the record id does not start the first form',
            $res['status'] === 'complete' && vcount($res) === 0 && !$res['unconfigurable']);
    }
    {
        // (e) A repeating FORM, judged per instance on the instance's own row.
        // Instance 1 was saved blank; instance 2's form status is gray. The
        // base row holds another form's data, which says nothing about fr.
        $D = dict(['record_id' => ['fa'], 'a_val' => ['fa'], 'r_val' => ['fr', '@UVREQUIRED']]);
        $data = [1 => [
            1 => ['record_id' => '1', 'a_val' => 'X', 'fa_complete' => '2'],
            'repeat_instances' => [1 => ['fr' => [1 => ['r_val' => '', 'fr_complete' => '0'],
                                                 2 => ['r_val' => '', 'fr_complete' => '']]]],
        ]];
        $res = mkMod($D, $data, [1 => ['fr' => null]])->scanProject(PID);
        $inst = [];
        foreach ($res['violations'] as $v) $inst[] = (string) $v['instance'];
        check('R2O-2: a repeating instance is checked only where it was started',
            $inst === ['1']);

        // A repeating EVENT folds the base row into every instance's values, so
        // the base row's status must not pass for an instance's. Instance 2
        // never opened the AE form; the event's base row holds a saved one.
        $D = dict(['record_id' => ['fa'], 'v_note' => ['fb'], 'ae_req' => ['fc', '@UVREQUIRED']]);
        $maps = [['event_id' => 2, 'form' => 'fb'], ['event_id' => 2, 'form' => 'fc']];
        $data = [1 => [
            2 => ['record_id' => '1', 'fc_complete' => '2'],
            'repeat_instances' => [2 => ['' => [
                1 => ['record_id' => '1', 'ae_req' => 'Y', 'fc_complete' => '2'],
                2 => ['record_id' => '1', 'v_note' => 'seen', 'fb_complete' => '2', 'fc_complete' => ''],
            ]]],
        ]];
        $res = mkMod($D, $data, null, $maps)->scanProject(PID);
        check('R2O-2: a repeating event instance is judged on its own row, not the folded base',
            vcount($res) === 0 && $res['status'] === 'complete');
    }
    {
        // NO RULE CAN READ A STATUS VALUE (review R3G-3), which is why the read
        // may ask REDCap for blanks without moving any verdict: a gray form's
        // status comes back '' instead of the '0' the form path sees. Every way
        // a rule names a field must name a data-dictionary field, and REDCap's
        // dictionary has no <form>_complete row. Each refusal below is what
        // makes that true; a rule kind that gets past one reads a different
        // value in the scan than on save, and the scan has to give the '0'
        // back before any rule sees the record.
        $named = function (array $res) {
            foreach ($res['unconfigurable'] as $u) {
                if (strpos($u['why'], 'configuration error') === 0 && strpos($u['why'], 'fb_complete') !== false) return true;
            }
            return false;
        };
        $data = [1 => [1 => ['record_id' => '1', 'b_note' => 'x', 'fb_complete' => '2', 'c_req' => 'y',
                             'c_date' => '2026-01-02', 'fc_complete' => '2']]];
        $kinds = [
            'a "when" condition'      => '@UVREQUIRED={"when":"[fb_complete]=\'2\'"}',
            'an "assert" expression'  => '@UVASSERT={"assert":"[fb_complete]=\'2\'"}',
            'a branch "when"'         => '@UVREQUIRED={"when":"[b_note]=\'x\'"} @UVREQUIRED={"when":"[fb_complete]=\'2\'"}',
            'a @UVUNIQUE "with" field' => '@UVUNIQUE={"with":["fb_complete"]}',
            'a @UVEXISTS "in" field'  => '@UVEXISTS={"in":"[fb_complete]"}',
            'a @UVEXISTS "match" field' => '@UVEXISTS={"in":"[b_note]","match":{"b_site":"[fb_complete]"}}',
        ];
        foreach ($kinds as $what => $ann) {
            $res = mkMod(dict(['record_id' => ['fa'], 'b_note' => ['fb'], 'b_site' => ['fb'], 'c_req' => ['fc', $ann]]),
                         $data)->scanProject(PID);
            check('R3G-3: ' . $what . ' naming a status field is a configuration error, never evaluated',
                $named($res) && !$res['violations']);
        }
        $DW = dict(['record_id' => ['fa'], 'b_note' => ['fb'],
                    'c_date' => ['fc', '@UVWINDOW={"from":"[fb_complete]","window":[0,30]}']]);
        $DW['c_date']['text_validation_type_or_show_slider_number'] = 'date_ymd';
        $res = mkMod($DW, $data)->scanProject(PID);
        check('R3G-3: a @UVWINDOW "from" naming a status field is a configuration error, never evaluated',
            $named($res) && !$res['violations']);
        $res = mkMod(dict(['record_id' => ['fa'], 'b_note' => ['fb'], 'c_req' => ['fc']]), $data, null, null,
                     [['fields' => ['c_req'], 'rule-type' => 'required', 'when' => "[fb_complete]='2'"]])->scanProject(PID);
        check('R3G-3: a settings-dialog "when" naming a status field is a configuration error, never evaluated',
            $named($res) && !$res['violations']);
        // Event and instance references, on: a qualified reference and a binding.
        $GLOBALS['Proj'] = (object) ['project_id' => PID, 'longitudinal' => false,
            'eventInfo' => [1 => ['unique_event_name' => 'event_1_arm_1', 'arm_num' => 1]],
            'eventsForms' => [1 => ['fa', 'fb', 'fc']]];
        foreach ([
            'a qualified reference'   => '@UVREQUIRED={"when":"[event_1_arm_1][fb_complete]=\'2\'"}',
            'a reference binding'     => '@UVASSERT={"assert":"{s}=\'2\'","references":{"s":{"field":"fb_complete","event":"event_1_arm_1"}}}',
        ] as $what => $ann) {
            $m = mkMod(dict(['record_id' => ['fa'], 'b_note' => ['fb'], 'c_req' => ['fc', $ann]]), $data, []);
            $m->projectSettings['enable-event-instance-refs'] = true;
            $res = $m->scanProject(PID);
            check('R3G-3: ' . $what . ' naming a status field is a configuration error, never evaluated',
                $named($res) && !$res['violations']);
        }
        unset($GLOBALS['Proj']);
    }

    /* =====================================================================
     * R3G-1  a rule whose condition lives on ANOTHER form or event
     *
     * The started-form gate dropped every rule's unopened contexts alike. A
     * required field on the adverse-event form "when the visit form says an
     * AE happened" is exactly the rule whose form was never opened, so the
     * scan certified the record clean while the save audit - re-checking the
     * rule when the visit form is saved - logged the violation. The gate now
     * applies only to a rule whose verdict its host form decides alone; one
     * that reads another form or event keeps every designated context, and
     * its own condition decides there, as on save.
     * ===================================================================== */
    {
        $r3gWhere = function (array $rows) {
            $out = [];
            foreach ($rows as $v) $out[] = $v['event_id'] . ':' . $v['field'];
            sort($out);
            return $out;
        };
        $r3gLogged = function ($m) {
            $out = [];
            foreach (viols($m) as $c) $out[] = $c[1]['instrument'] . '@' . $c[1]['event_id'] . ':' . $c[1]['field'];
            sort($out);
            return $out;
        };
        $r3gDurable = function ($m) {
            $ctx = $m->durableScanContext(PID, ['generation' => 1, 'runSeq' => 1], null);
            $got = $ctx['read'](['1']);
            return isset($got['data'][1]) ? $ctx['evaluate']('1', $got['data'][1]) : null;
        };

        // fb (visit) and fc (adverse event) designated on events 1 and 2. On
        // event 2 the visit form says an AE happened; fc was opened nowhere.
        // ae_grade is required on fc unconditionally: the R2O-2 case, still gated.
        // ae_onset's condition reads fc AND fb: reading the host too does not
        // make it the host's alone.
        $D = dict(['record_id' => ['fa'], 'a_val' => ['fa'], 'had_ae' => ['fb'],
                   'ae_term' => ['fc', '@UVREQUIRED={"when":"[had_ae]=\'1\'"}'],
                   'ae_grade' => ['fc', '@UVREQUIRED'],
                   'ae_onset' => ['fc', '@UVREQUIRED={"when":"[had_ae]=\'1\' and [ae_grade]=\'\'"}']]);
        $maps = [['event_id' => 1, 'form' => 'fa'], ['event_id' => 1, 'form' => 'fb'], ['event_id' => 1, 'form' => 'fc'],
                 ['event_id' => 2, 'form' => 'fb'], ['event_id' => 2, 'form' => 'fc']];
        $data = [1 => [1 => ['record_id' => '1', 'a_val' => 'X', 'fa_complete' => '2', 'had_ae' => '0',
                             'fb_complete' => '2', 'ae_term' => '', 'ae_grade' => '', 'fc_complete' => ''],
                       2 => ['record_id' => '1', 'had_ae' => '1', 'fb_complete' => '2', 'ae_term' => '',
                             'ae_grade' => '', 'fc_complete' => '']]];
        $m = mkMod($D, $data, null, $maps);
        \REDCap::$filterByFields = true;
        $m->redcap_save_record(PID, '1', 'fb', 2, null, null, null, 1);
        check('R3G-1: the save audit logs the cross-form required fields on event 2 (the reference)',
            $r3gLogged($m) === ['fc@2:ae_onset', 'fc@2:ae_term']);
        $m = mkMod($D, $data, null, $maps);
        \REDCap::$filterByFields = true;
        $res = $m->scanProject(PID);
        check('R3G-1: the legacy scan finds the same two, and only them',
            $res['status'] === 'complete' && $r3gWhere($res['violations']) === ['2:ae_onset', '2:ae_term']
            && !$res['unconfigurable']);
        $m = mkMod($D, $data, null, $maps);
        \REDCap::$filterByFields = true;
        $ev = $r3gDurable($m);
        check('R3G-1: and the durable scan',
            is_array($ev) && $ev['why'] === null && $ev['contexts'] === 2
            && $r3gWhere($ev['findings']) === ['2:ae_onset', '2:ae_term']);

        // What counts is what the rule reads IN THIS RECORD. A @UVEXISTS "in"
        // field is read in OTHER records, so it leaves its host gated - and the
        // gated host's status field is the only one the read asks for.
        $DP = dict(['record_id' => ['fa'], 'specimen_id' => ['fb'],
                    'res_id' => ['fc', '@UVEXISTS={"in":"[specimen_id]"}'],
                    'ae_term' => ['fb', '@UVREQUIRED={"when":"[res_id]<>\'\'"}']]);
        $plan = mkMod($DP, $data, null, $maps)->durableScanContext(PID, ['generation' => 1, 'runSeq' => 1], null)['plan'];
        check('R3G-1: a lookup in other records leaves its host gated; a condition on another form does not',
            isset($plan['formStatusFields']) && $plan['formStatusFields'] === ['fc' => 'fc_complete']);

        // Cross-EVENT (docs/action_tag_validation_examples.md, "close-out comment
        // needed once ..."): the baseline form says an AE happened; the close-out
        // form on the follow-up event was never opened.
        $DX = dict(['record_id' => ['fa'], 'had_ae' => ['fa'], 'v_note' => ['fb'],
                    'close_note' => ['fc', '@UVREQUIRED=' . json_encode(['when' => "[baseline_arm_1][had_ae]='1'",
                                                                         'message' => 'Follow up the baseline AE'])]]);
        $mapsX = [['event_id' => 1, 'form' => 'fa'], ['event_id' => 2, 'form' => 'fb'], ['event_id' => 2, 'form' => 'fc']];
        $dataX = function ($hadAe) {
            return [1 => [1 => ['record_id' => '1', 'had_ae' => $hadAe, 'fa_complete' => '2'],
                          2 => ['record_id' => '1', 'v_note' => 'seen', 'fb_complete' => '2', 'close_note' => '',
                                'fc_complete' => '']]];
        };
        $mkX = function ($hadAe) use ($DX, $mapsX, $dataX) {
            $m = mkMod($DX, $dataX($hadAe), [], $mapsX);
            $m->projectSettings['enable-event-instance-refs'] = true;
            \REDCap::$filterByFields = true;
            $GLOBALS['Proj'] = (object) ['project_id' => PID, 'longitudinal' => true,
                'eventInfo' => [1 => ['unique_event_name' => 'baseline_arm_1', 'arm_num' => 1],
                                2 => ['unique_event_name' => 'followup_arm_1', 'arm_num' => 1]],
                'eventsForms' => [1 => ['fa'], 2 => ['fb', 'fc']]];
            return $m;
        };
        $m = $mkX('1');
        $m->redcap_save_record(PID, '1', 'fa', 1, null, null, null, 1);
        check('R3G-1: cross-event: saving the baseline form logs the close-out field (the reference)',
            $r3gLogged($m) === ['fc@2:close_note'] && !unconf($m));
        $res = $mkX('1')->scanProject(PID);
        check('R3G-1: cross-event: the legacy scan finds the same one',
            $res['status'] === 'complete' && $r3gWhere($res['violations']) === ['2:close_note']
            && !$res['unconfigurable']);
        $ev = $r3gDurable($mkX('1'));
        check('R3G-1: cross-event: and the durable scan',
            is_array($ev) && $ev['why'] === null && $r3gWhere($ev['findings']) === ['2:close_note']);
        // The rule's own condition decides in the unopened context: no AE, no finding.
        $res = $mkX('0')->scanProject(PID);
        $ev = $r3gDurable($mkX('0'));
        check('R3G-1: cross-event: with the condition false the unopened form is clean, both scans',
            $res['status'] === 'complete' && !$res['violations'] && !$res['unconfigurable']
            && is_array($ev) && $ev['why'] === null && !$ev['findings']);
        unset($GLOBALS['Proj']);
    }

    /* =====================================================================
     * H-06  an existing record whose requested fields are all still BLANK
     *
     * Found on a live REDCap 17.0.6 project (pid 151), not by a mock. A
     * same-form control pair — both fields on the page being rendered,
     * blockSave "hard" — shipped as ["const",false] with deferred:true and
     * "reading its saved value failed", because REDCap omits blank fields from
     * getData and therefore returned no node for the record at all. Entering a
     * value of 5 against a minimum of 10 produced no verdict and saved cleanly.
     * Saving once so the fields held values made the same page validate and
     * block correctly, which is what identified the trigger.
     * ===================================================================== */
    {
        $D = dict([
            'record_id' => ['fa'],
            'other'     => ['fa'],
            'a_val'     => ['fa', '@UVASSERT={"assert":"[a_val]>=[a_min]","message":"control","blockSave":"hard"}'],
            'a_min'     => ['fa'],
        ]);
        // The record EXISTS and holds data — but not in either field the rule names.
        $data = [1 => [1 => ['record_id' => '1', 'other' => 'X', 'a_val' => '', 'a_min' => '']]];

        $m = mkMod($D, $data);
        \REDCap::$filterByFields = true;              // model REDCap: blanks are omitted
        $r = ruleOf(render($m, 'fa'), 'a_val');
        check('H-06: a blank-so-far same-form rule is NOT deferred',
            $r !== null && empty($r['deferred']));
        check('H-06: and it ships LIVE refs, not a settled constant',
            $r !== null && isset($r['assertAst']) && $r['assertAst'][0] === 'cmp');
        check('H-06: both operands stay live (nothing was baked or frozen)',
            $r !== null && $r['assertAst'][2][0] === 'ref' && $r['assertAst'][3][0] === 'ref');
        check('H-06: no "reading its saved value failed" is claimed',
            $r !== null && empty($r['deferredWhy']));
        check('H-06: the configured hard block survives',
            $r !== null && $r['blockSave'] === 'hard');

        // The same, on a build where the record-id field cannot be established:
        // the read then genuinely returns nothing, and an EMPTY result still has
        // to mean "all blank", not "the read failed".
        $m2 = mkMod($D, $data);
        \REDCap::$filterByFields = true; \REDCap::$pkAvailable = false;
        $r2 = ruleOf(render($m2, 'fa'), 'a_val');
        check('H-06: with no record-id field to lean on, an EMPTY result is still blank, not failed',
            $r2 !== null && empty($r2['deferred']) && $r2['assertAst'][0] === 'cmp');

        // CONTRAST 1: a read that genuinely fails must STILL defer. Without this
        // the fix would just be H-04 reopened — a failed read judged as blank.
        $m3 = mkMod($D, $data);
        \REDCap::$filterByFields = true; \REDCap::$getDataMode = 'nonarray';
        $r3 = ruleOf(render($m3, 'fa'), 'a_val');
        check('H-06 contrast: a non-array result is still unreadable, and defers',
            $r3 !== null && !empty($r3['deferred'])
            && !empty($r3['deferredWhy']) && strpos($r3['deferredWhy'][0], 'reading its saved value failed') !== false);

        // CONTRAST 2: a result carrying OTHER records but not the one asked for is
        // anomalous — REDCap answered a question we did not ask — and must not be
        // read as "our record is blank".
        $m4 = mkMod($D, $data);
        \REDCap::$filterByFields = true; \REDCap::$getDataMode = 'otherrecords';
        $r4 = ruleOf(render($m4, 'fa'), 'a_val');
        check('H-06 contrast: a result for a DIFFERENT record is still unreadable',
            $r4 !== null && !empty($r4['deferred']));

        // The rule must actually WORK once it is live: a real violation is caught.
        $bad = [1 => [1 => ['record_id' => '1', 'a_val' => '5', 'a_min' => '10']]];
        $m5 = mkMod($D, $bad);
        \REDCap::$filterByFields = true;
        $m5->redcap_save_record(PID, '1', 'fa', 1, null, null, null, 1);
        check('H-06: and the audit still catches the violation it describes',
            count(viols($m5)) === 1 && viols($m5)[0][1]['field'] === 'a_val');

        // A blank-so-far CROSS-repeat reference must still be refused, not read as
        // a resolved blank — the record-id field keeps the repeat buckets in the
        // result, which is what resolveOne needs to see the other instrument.
        $DR = dict([
            'record_id' => ['fa'],
            'a_val'     => ['fa', '@UVASSERT={"assert":"[a_val]=[b_rep]","message":"x","blockSave":"hard"}'],
            'b_rep'     => ['fb'],
        ]);
        $rdata = [1 => [
            1 => ['record_id' => '1', 'a_val' => ''],
            'repeat_instances' => [1 => ['fb' => [1 => ['b_rep' => '']]]],
        ]];
        $m6 = mkMod($DR, $rdata, [1 => ['fb' => null]]);
        \REDCap::$filterByFields = true;
        $r6 = ruleOf(render($m6, 'fa'), 'a_val');
        check('H-06: a blank reference on another repeating instrument is still refused',
            $r6 !== null && !empty($r6['deferred'])
            && !empty($r6['deferredWhy'])
            && strpos($r6['deferredWhy'][0], 'different repeating instrument') !== false);
    }

    /* =====================================================================
     * H-07  the repeat-metadata cache answered a question it was never asked
     * ===================================================================== */
    {
        // repeatingFormsForEvent() has two sources. The first reads the whole
        // event's map and is independent of $forms. The second probes ONE FORM AT
        // A TIME, so its answer describes only the forms it was handed — and it
        // was cached under the bare (pid|event) key. In the scan, hostContextsFor()
        // asks about a single host form and runs BEFORE contextResolution() asks
        // about the whole read set, so on any build without getRepeatingFormsEvents
        // the one-form answer was served to the all-forms caller and every form it
        // had not asked about read as NON-repeating.
        //
        // The fixture is the H-02 cross-repeat assert. fb repeats but has NO
        // instances yet — the one case the bucket-presence fallback is blind to,
        // and therefore the case where the poisoned answer does real harm. The
        // verdict must not depend on WHICH metadata source answered.
        $D = dict([
            'record_id' => ['fa'],
            'a_val'     => ['fa', '@UVASSERT={"assert":"[a_val]=[b_rep]","message":"x","blockSave":"hard"}'],
            'b_rep'     => ['fb'],
        ]);
        $data = [1 => [1 => ['record_id' => '1', 'a_val' => 'X']]];

        // Control: the whole-event map IS available. This is the H-02 verdict.
        $res = mkMod($D, $data, [1 => ['fb' => 1]])->scanProject(PID);
        check('H-07 control: with the event map, an instance-less repeating reference is a rule problem',
            vcount($res) === 0 && count($res['unconfigurable']) === 1);

        // The same project on a build that exposes only isRepeatingForm. Before
        // the fix this reported a HARD violation against a value it never read,
        // and dropped the rule problem that should have been raised instead.
        $m = mkMod($D, $data, [1 => ['fb' => 1]]);
        \REDCap::$repeatMapAvailable = false;
        $res = $m->scanProject(PID);
        check('H-07: the per-form probe invents no violation against an unread reference',
            vcount($res) === 0);
        check('H-07: and still reports the undefined pairing as a rule problem',
            count($res['unconfigurable']) === 1);
        check('H-07: and the scan still completes', $res['status'] === 'complete');

        // The same fixture WITH an instance present, both ways round: the bucket
        // fallback covered this case even before the fix, so it is the control
        // that proves the two sources agree rather than that one was disabled.
        $inst = [1 => [
            1 => ['record_id' => '1', 'a_val' => 'X'],
            'repeat_instances' => [1 => ['fb' => [1 => ['b_rep' => 'Y']]]],
        ]];
        $m = mkMod($D, $inst, [1 => ['fb' => 1]]);
        \REDCap::$repeatMapAvailable = false;
        $res = $m->scanProject(PID);
        check('H-07 control: a populated cross-repeat reference is unchanged either way',
            vcount($res) === 0 && count($res['unconfigurable']) === 1);

        // Direct probe of the mechanism, in the scan's real call order: one host
        // form first, then the whole read set. Both forms repeat, so the second
        // answer must name both — serving the first answer hides 'fb'.
        $m2 = mkMod($D, $data, [1 => ['fa' => 1, 'fb' => 1]]);
        \REDCap::$repeatMapAvailable = false;
        $probe = new \ReflectionMethod($m2, 'repeatingFormsForEvent');
        $probe->setAccessible(true);
        $one = $probe->invoke($m2, PID, 1, ['fa']);          // hostContextsFor()
        $all = $probe->invoke($m2, PID, 1, ['fa', 'fb']);    // contextResolution()
        check('H-07: a one-form answer does not become the answer for every form',
            is_array($one) && isset($one['fa']) && !isset($one['fb'])
            && is_array($all) && isset($all['fa']) && isset($all['fb']));

        // CONTRAST: the fix must not turn "cannot tell" into "nothing repeats".
        // With NEITHER source available the answer is still null, so resolveOne
        // keeps falling back to bucket presence rather than reading a resolved
        // blank — the H-02 posture the null return exists to protect.
        $m3 = mkMod($D, $data, null);
        \REDCap::$repeatMapAvailable = false;
        $probe3 = new \ReflectionMethod($m3, 'repeatingFormsForEvent');
        $probe3->setAccessible(true);
        check('H-07 contrast: with no metadata source at all the answer is still null',
            $probe3->invoke($m3, PID, 1, ['fa', 'fb']) === null);

        // CONTRAST: a form that genuinely does not repeat is still reported as
        // not repeating — otherwise the fix is just a disabled check.
        $m4 = mkMod($D, $data, [1 => ['fb' => 1]]);
        \REDCap::$repeatMapAvailable = false;
        $probe4 = new \ReflectionMethod($m4, 'repeatingFormsForEvent');
        $probe4->setAccessible(true);
        $ans = $probe4->invoke($m4, PID, 1, ['fa', 'fb']);
        check('H-07 contrast: a non-repeating form is still absent from the set',
            is_array($ans) && !isset($ans['fa']) && isset($ans['fb']));
    }

    /* =========================================================================
     * H-08  the scan stops on its own terms, and says so
     *
     * Measured on a live 39-record project with 329 rules: ~20s warm. An order
     * of magnitude more records does not fit in a default execution limit, so
     * running out of time is the EXPECTED exit on real data. Both limits kill
     * PHP with an uncatchable fatal: the process stops before scanProject can
     * return, the page renders nothing, and nothing anywhere records that the
     * project was not examined. That is the one failure mode the whole status
     * contract cannot express (M-03), so the scan has to stop before it hits
     * either wall and report what it did not reach.
     * ===================================================================== */
    {
        $D = dict(['record_id' => ['fa'], 'a_val' => ['fa', '@UVREQUIRED']]);
        $mkData = function ($n) {
            $d = [];
            for ($i = 1; $i <= $n; $i++) $d[$i] = [1 => ['record_id' => (string) $i, 'a_val' => '']];
            return $d;
        };

        // -- the halt decision --------------------------------------------------
        // Driven directly. Making PHP enforce a real execution limit inside a
        // test kills the test process, so the decision is a unit and the wiring
        // is proved separately by the memory path below.
        // Guarded so a tree without the method FAILS these checks rather than
        // dying on a ReflectionException — a fatal here would take every later
        // section with it and hide whether they pass.
        // The guard moved to tests/support/scan_facade.php with the scan it
        // guards (QUA-3).
        $UVC = '\INSPIRE\UniversalValidator\UniversalValidator';
        $halt = function ($deadline, $memCap, $now, $usage) {
            if (!function_exists('\INSPIRE\UniversalValidator\scan_halt')) return '__no-such-function__';
            return \INSPIRE\UniversalValidator\scan_halt($deadline, $memCap, $now, $usage);
        };
        check('H-08: inside both bounds the scan continues',
            $halt(100.0, 1000, 50.0, 500) === null);
        check('H-08: past the deadline it stops for time',
            $halt(100.0, 1000, 100.0, 500) === 'time');
        check('H-08: at or over the memory cap it stops for memory',
            $halt(100.0, 1000, 50.0, 1000) === 'memory');
        // No limit known must never halt: a guard that fires on an unreadable
        // limit would stop healthy scans and report them as incomplete.
        check('H-08: with no limits known it never halts',
            $halt(null, null, 1e12, PHP_INT_MAX) === null);
        check('H-08: an unknown time limit does not mask a real memory one',
            $halt(null, 1000, 1e12, 1000) === 'memory');
        check('H-08: an unknown memory limit does not mask a real deadline',
            $halt(100.0, null, 100.0, PHP_INT_MAX) === 'time');

        // -- the memory limit, end to end ---------------------------------------
        // Hold a real allocation, then set a limit whose 70% sits below it. The
        // limit stays comfortably above ACTUAL usage, so nothing fatals; only
        // the guard's threshold is crossed. The limit is measured, not fixed:
        // a fixed 30M failed on PHP 8.3/8.4 in CI once the baseline grew past a
        // 2 MB heap chunk, because PHP refuses a limit below current usage.
        $ballast = str_repeat('x', 20 * 1024 * 1024);
        $oldMem = ini_get('memory_limit');
        $used = memory_get_usage(true);
        $limitMb = (int) ceil($used / 1048576) + 4;  // 70% of this is below usage
        $limitSet = ini_set('memory_limit', $limitMb . 'M') !== false;
        $res3 = mkMod($D, $mkData(4))->scanProject(PID, null, 1);
        ini_set('memory_limit', (string) $oldMem);
        unset($ballast);

        check('H-08: the test memory limit was accepted, with its 70% below usage',
            $limitSet && $limitMb * 1048576 * 0.70 < $used);
        check('H-08: a scan near the memory limit reports incomplete, never complete',
            $res3['status'] === 'incomplete');
        // X1. The headline count used to be the MANIFEST, set before the loop and
        // never revised: a scan halted at the first chunk boundary reported
        // "Scanned 400 record(s)" in bold while the truth sat in a bullet inside
        // a warning box, and the export's metadata line said 400 too.
        check('X1: a halted scan reports what it EXAMINED as the record count',
            $res3['stats']['records'] < 4);
        check('X1: while the manifest size stays available under its own name',
            isset($res3['stats']['manifest']) && $res3['stats']['manifest'] === 4);
        check('X1: so the two can never be read as the same number',
            $res3['stats']['records'] !== $res3['stats']['manifest']);
        check('H-08: and it names the memory limit as the reason',
            (bool) array_filter($res3['incomplete'], function ($s) {
                return strpos($s, 'memory limit') !== false;
            }));
        check('H-08: and it counts the records it did not check',
            (bool) array_filter($res3['incomplete'], function ($s) {
                return strpos($s, 'record(s) were not checked') !== false;
            }));
        // A short run under-reports DUPLICATES specifically: that is a wrong
        // negative rather than a missing row, and it has to be said out loud.
        check('H-08: and it warns that duplicates are under-reported',
            (bool) array_filter($res3['incomplete'], function ($s) {
                return strpos($s, 'duplicate values are under-reported') !== false;
            }));

        // CONTRAST: the same scan with headroom completes.
        $res4 = mkMod($D, $mkData(4))->scanProject(PID, null, 1);
        check('H-08 contrast: with memory headroom the same scan completes',
            $res4['status'] === 'complete');

        // -- the limit parser ---------------------------------------------------
        // Driven directly, NOT through ini_set: PHP refuses to set memory_limit
        // below current usage, so a test that went through the ini would quietly
        // assert against whatever the limit already was and pass on anything.
        $parse = function ($v) use ($UVC) {
            if (!method_exists($UVC, 'parseByteSize')) return -1;
            $r = new \ReflectionMethod($UVC, 'parseByteSize'); $r->setAccessible(true);
            return $r->invoke(null, $v);
        };
        check('H-08: memory_limit -1 means no cap', $parse('-1') === 0);
        check('H-08: shorthand suffixes are binary, not decimal',
            $parse('128M') === 134217728 && $parse('1G') === 1073741824 && $parse('512K') === 524288);
        check('H-08: a bare number is already bytes', $parse('67108864') === 67108864);
        check('H-08: a lower-case suffix parses the same', $parse('128m') === 134217728);
        // An unreadable limit must impose NO cap. A guard that fires on a
        // misparse would stop healthy scans and report them as incomplete —
        // failing safe here means declining to guess.
        check('H-08: an unparseable limit imposes no cap, rather than a wrong one',
            $parse('garbage') === 0);
    }

    /* =========================================================================
     * H-09  the record list is read as a list, never as the whole project
     *
     * When getRecordIdField() was unavailable the pre-read asked for every rule
     * field for every record in ONE unchunked call — the whole project in memory
     * before a single record had been examined, which defeats the chunk loop
     * entirely and dies as an OOM rather than as a reported result.
     * ===================================================================== */
    {
        // THREE rule fields, so "one field was requested" is falsifiable: with a
        // single-field read set the old whole-read-set fallback also asked for
        // exactly one field and this section passed for the wrong reason.
        $D = dict(['record_id' => ['fa'], 'a_val' => ['fa', '@UVREQUIRED'],
                   'b_val' => ['fb', '@UVREQUIRED'], 'c_val' => ['fb', '@UVREQUIRED']]);
        // Both forms saved blank (statuses '0'): the scan checks started forms only (R2O-2).
        $data = [1 => [1 => ['record_id' => '1', 'a_val' => '', 'b_val' => '', 'c_val' => '',
                             'fa_complete' => '0', 'fb_complete' => '0']]];

        // Set the scenario AFTER mkMod, never before: mkMod resets pkAvailable
        // to true, so setting it first is silently undone and the scan runs the
        // ordinary path. Same shape as the render() reset that made an earlier
        // check unfalsifiable — the helper always wins.
        $m = mkMod($D, $data);
        \REDCap::$pkAvailable = false;
        \REDCap::$getDataCalls = [];
        $res = $m->scanProject(PID);
        \REDCap::$pkAvailable = true;

        check('H-09: the scan still runs when getRecordIdField() is unavailable',
            $res['status'] === 'complete');
        $first = isset(\REDCap::$getDataCalls[0]['fields']) ? \REDCap::$getDataCalls[0]['fields'] : null;
        check('H-09: and the record list is read with ONE field, not the whole read set',
            is_array($first) && count($first) === 1);
        check('H-09: which is the dictionary\'s first field — REDCap\'s record id',
            is_array($first) && $first[0] === 'record_id');
        check('H-09: and the scan still finds the violations it should',
            count($res['violations']) === 3);
    }

    /* =========================================================================
     * SINK  the extraction changed nothing
     *
     * 1.7.0 split scanProject() into scanPlan() + scanRecord() + a FindingSink,
     * so violations can be consumed as they are found rather than accumulated.
     * scanProject() keeps its signature and return shape, which means every
     * check above still passes — and that is the trap: passing proves the ARRAY
     * path is unchanged and says nothing about the streaming one, which is the
     * path a large project will actually use.
     *
     * So every scenario runs through BOTH and the results are compared. This is
     * the same differential shape the repo already uses to stop the PHP and JS
     * condition engines drifting apart (tests/when_fuzz_php.php).
     * ===================================================================== */
    {
        $UVC = '\INSPIRE\UniversalValidator\UniversalValidator';
        $hasSink = interface_exists('\INSPIRE\UniversalValidator\FindingSink');
        check('sink: the FindingSink seam exists', $hasSink);
        // Guarded: constructing the sinks on a tree without them is a fatal,
        // which would take every check after this point down with it.
        if (!$hasSink) {
            check('sink: the differential cannot run without the seam', false);
        } else {

        // Four shapes, chosen because they exercise different emit paths: the
        // ordinary per-record one, the whole-project unique tail, a record that
        // cannot be examined, and a project with nothing live to scan.
        $D  = dict(['record_id' => ['fa'], 'a_val' => ['fa', '@UVREQUIRED'],
                    'b_val' => ['fb', '@UVUNIQUE']]);
        $scenarios = [
            // fa saved blank (status '0'), so its required field is checked:
            // the scan looks only at started forms (R2O-2).
            'plain violations' => [$D, [
                1 => [1 => ['record_id' => '1', 'a_val' => '', 'b_val' => 'X', 'fa_complete' => '0']],
                2 => [1 => ['record_id' => '2', 'a_val' => '', 'b_val' => 'Y', 'fa_complete' => '0']],
            ]],
            'unique duplicates across records' => [$D, [
                1 => [1 => ['record_id' => '1', 'a_val' => 'ok', 'b_val' => 'SAME']],
                2 => [1 => ['record_id' => '2', 'a_val' => 'ok', 'b_val' => 'SAME']],
            ]],
            'a record with no rows' => [$D, [
                1 => [1 => ['record_id' => '1', 'a_val' => '', 'b_val' => 'X', 'fa_complete' => '0']],
                2 => [],
            ]],
            'nothing live to scan' => [dict(['record_id' => ['fa'], 'plain' => ['fa']]), [
                1 => [1 => ['record_id' => '1', 'plain' => 'x']],
            ]],
        ];

        foreach ($scenarios as $name => $sc) {
            list($dd, $data) = $sc;

            $viaArray = mkMod($dd, $data)->scanProject(PID);

            $streamed = [];
            $cb = new \INSPIRE\UniversalValidator\CallbackFindingSink(
                function (array $v) use (&$streamed) { $streamed[] = $v; });
            $viaStream = mkMod($dd, $data)->scanProject(PID, null, 200, $cb);

            $counting = new \INSPIRE\UniversalValidator\CountingFindingSink();
            $viaCount = mkMod($dd, $data)->scanProject(PID, null, 200, $counting);

            check("sink [$name]: the streamed findings are identical, in the same order",
                $streamed === $viaArray['violations']);
            check("sink [$name]: status agrees",
                $viaStream['status'] === $viaArray['status']);
            check("sink [$name]: the incomplete notes agree",
                $viaStream['incomplete'] === $viaArray['incomplete']);
            check("sink [$name]: the rule problems agree",
                $viaStream['unconfigurable'] === $viaArray['unconfigurable']);
            check("sink [$name]: records, contexts and rules agree",
                $viaStream['stats']['records'] === $viaArray['stats']['records']
                && $viaStream['stats']['contexts'] === $viaArray['stats']['contexts']
                && $viaStream['stats']['rules'] === $viaArray['stats']['rules']);
            // The point of streaming: the rows are NOT kept...
            check("sink [$name]: a streaming scan keeps no rows in the result",
                $viaStream['violations'] === []);
            // ...but the COUNT survives, so "no violations" is never inferred
            // from an array that was simply never filled (M-02).
            check("sink [$name]: and the count survives anyway",
                $viaStream['stats']['violations'] === count($viaArray['violations']));
            check("sink [$name]: a counting sink agrees with both",
                $viaCount['stats']['violations'] === count($viaArray['violations']));
        }

        // A scenario that actually produced findings, so the comparison above is
        // not four rounds of comparing nothing to nothing.
        $probe = mkMod($D, $scenarios['plain violations'][1])->scanProject(PID);
        check('sink: the differential ran against real findings',
            count($probe['violations']) >= 2);
        $dup = mkMod($D, $scenarios['unique duplicates across records'][1])->scanProject(PID);
        check('sink: including duplicate findings from the whole-project tail',
            (bool) array_filter($dup['violations'], function ($v) { return $v['type'] === 'unique'; }));

        // The default is still the array sink: an existing caller that passes no
        // sink gets exactly what it always got.
        check('sink: the default keeps collecting, so old callers are unchanged',
            is_array($probe['violations']) && $probe['violations'] !== []);
        check('sink: and stats gained a violation count for everyone',
            $probe['stats']['violations'] === count($probe['violations']));
        }
    }

    /* =========================================================================
     * VALUE  the report shows the offending value, under an explicit policy
     *
     * Until 1.8.0 the scan deliberately withheld every value. That was honest
     * and not actionable: a data manager could not tell a typo from a systematic
     * import bug without opening each record. It is now a project setting.
     *
     * The rule that matters is the FAIL-CLOSED one. isIdentifier() answers "is
     * this field known to be an identifier", so an unreadable dictionary means
     * "nothing is" — correct for refusing to enable a survey feature, and exactly
     * backwards here, where it would mean "redact nothing". mustRedact() inverts
     * that: a dictionary we cannot read cannot clear a field, so it withholds
     * everything.
     * ===================================================================== */
    {
        $UVC = '\INSPIRE\UniversalValidator\UniversalValidator';
        $red = function ($ids, $field, $mode) use ($UVC) {
            if (!method_exists($UVC, 'mustRedact')) return '__no-such-method__';
            $r = new \ReflectionMethod($UVC, 'mustRedact'); $r->setAccessible(true);
            return $r->invoke(null, $ids, $field, $mode);
        };
        check('value: locations-only withholds everything', $red(['a' => true], 'b', 'locations') === true);
        check('value: raw withholds nothing, even an identifier',
            $red(['a' => true], 'a', 'raw') === false);
        check('value: identifiers mode withholds a flagged field',
            $red(['a' => true], 'a', 'identifier-redacted') === true);
        check('value: identifiers mode shows an unflagged field',
            $red(['a' => true], 'b', 'identifier-redacted') === false);
        // The one that would leak. A null identifier set is what
        // projectIdentifierFields() returns when the dictionary read FAILED.
        check('value: an unreadable dictionary withholds EVERY value, not none',
            $red(null, 'anything', 'identifier-redacted') === true);
        check('value: and raw mode is still explicit about it', $red(null, 'x', 'raw') === false);

        // End to end, through a real scan.
        $D = dict(['record_id' => ['fa'], 'secret' => ['fa', '@UVREQUIRED'],
                   'want' => ['fa'],
                   'code' => ['fa', '@UVASSERT={"assert":"[code]=[want]"}']]);
        $data = [1 => [1 => ['record_id' => '1', 'secret' => '', 'code' => 'nope', 'want' => 'yes']]];
        $valOf = function ($res, $field) {
            foreach ($res['violations'] as $v) if ($v['field'] === $field) return $v['value'];
            return '__absent__';
        };

        $m = mkMod($D, $data);
        $m->projectSettings = ['scan-value-storage' => 'raw'];
        // The reader's CEILING is passed explicitly - scanPlan falls back to
        // 'locations', so raw is something a caller asks for (round 4, A6).
        $res = $m->scanProject(PID, null, 200, null, ['valueCeiling' => 'raw']);
        check('value: raw mode shows the bad value', $valOf($res, 'code') === 'nope');
        check('value: and a required-blank shows nothing, because there is nothing',
            $valOf($res, 'secret') === null);

        $m = mkMod($D, $data);
        $m->projectSettings = ['scan-value-storage' => 'locations'];
        $res = $m->scanProject(PID);
        check('value: locations-only shows no value at all', $valOf($res, 'code') === null);

        // An External Modules dropdown stores NOTHING until the dialog is saved,
        // so an unset setting is what EVERY un-reconfigured project looks like,
        // and what every project looks like on upgrade. Landing on 'raw' there
        // would switch them all to full disclosure with nobody deciding.
        // Ceiling RAW throughout this pair: the PROJECT setting must be the only
        // thing withholding, or the checks pass for two reasons at once.
        $m = mkMod($D, $data);
        $m->projectSettings = [];
        $res = $m->scanProject(PID, null, 200, null, ['valueCeiling' => 'raw']);
        check('value: an unset setting discloses NOTHING, not everything',
            $valOf($res, 'code') === null);
        $m = mkMod($D, $data);
        $m->projectSettings = ['scan-value-storage' => 'wat'];
        check('value: an unrecognised setting also discloses nothing',
            $valOf($m->scanProject(PID, null, 200, null, ['valueCeiling' => 'raw']), 'code') === null);

        // The reader's own export rights cap whatever the project chose.
        $m = mkMod($D, $data);
        $m->projectSettings = ['scan-value-storage' => 'raw'];
        check('value: a reader without full export rights never sees a raw value',
            $valOf($m->scanProject(PID, null, 200, null, ['valueCeiling' => 'locations']), 'code') === null);
        $m = mkMod($D, $data);
        $m->projectSettings = ['scan-value-storage' => 'raw'];
        check('value: and a de-identified reader is capped at redaction, not raw',
            $valOf($m->scanProject(PID, null, 200, null,
                ['valueCeiling' => 'identifier-redacted']), 'code') === 'nope');
        // A ceiling can only lower, never raise.
        $m = mkMod($D, $data);
        $m->projectSettings = ['scan-value-storage' => 'locations'];
        check('value: a permissive reader cannot raise a restrictive project setting',
            $valOf($m->scanProject(PID, null, 200, null, ['valueCeiling' => 'raw']), 'code') === null);

        // Truncation and non-text bytes are MARKED, never silently dropped or
        // pasted into a CSV where they would corrupt the file.
        $rv = function ($v, $plan) use ($UVC) {
            $r = new \ReflectionMethod($UVC, 'reportValue'); $r->setAccessible(true);
            return $r->invoke(null, $v, $plan);
        };
        $plan = ['valueMode' => 'raw', 'identifiers' => []];
        $long = str_repeat('x', 200);
        $out = $rv(['field' => 'f', 'value' => $long], $plan);
        check('value: an over-long value is truncated and says so',
            strpos($out, '(truncated)') !== false && mb_strlen($out, 'UTF-8') < 200);
        check('value: invalid UTF-8 is reported as bytes, not pasted into the report',
            strpos($rv(['field' => 'f', 'value' => "ab\xFF\xFEcd"], $plan), 'not valid text') !== false);
        check('value: a checkbox array is flattened rather than stringified as "Array"',
            $rv(['field' => 'f', 'value' => ['1', '2']], $plan) === '1, 2');
        check('value: a finding with no value key yields null',
            $rv(['field' => 'f'], $plan) === null);
    }


    /* =========================================================================
     * H-10  zero records IN SCOPE is not a clean project
     *
     * S-03 by a different route. 1.6.2 refused when the DAG NAME could not be
     * resolved; it did not refuse when the name resolved and matched nothing.
     * Three causes are indistinguishable from inside the scan - the group really
     * has no records, exportDataAccessGroups was not honoured, or the DAG name
     * and the exported group label disagree - and all three used to render the
     * green tick over "Scanned 0 record(s)".
     * ===================================================================== */
    {
        $D = dict(['record_id' => ['fa'], 'a_val' => ['fa', '@UVREQUIRED']]);
        $data = [1 => [1 => ['record_id' => '1', 'a_val' => '', 'redcap_data_access_group' => 'north']]];

        $res = mkMod($D, $data)->scanProject(PID, '31');   // 'south'
        check('H-10: a DAG that matches no record is NOT reported complete',
            $res['status'] === 'incomplete');
        check('H-10: and it says the group had nothing in scope',
            (bool) array_filter($res['incomplete'], function ($s) {
                return strpos($s, 'no record was in scope') !== false;
            }));
        check('H-10: and says so is not evidence the data is clean',
            (bool) array_filter($res['incomplete'], function ($s) {
                return strpos($s, 'not evidence') !== false;
            }));

        $res2 = mkMod($D, [])->scanProject(PID);
        check('H-10: an empty project is reported, not certified',
            $res2['status'] === 'incomplete');

        // CONTRAST: a DAG that DOES match still scans and can still be clean.
        $clean = [1 => [1 => ['record_id' => '1', 'a_val' => 'ok', 'redcap_data_access_group' => 'north']]];
        $res3 = mkMod($D, $clean)->scanProject(PID, '7');   // 'north'
        check('H-10 contrast: a matching DAG with clean data still completes',
            $res3['status'] === 'complete' && count($res3['violations']) === 0);
    }


    /* =========================================================================
     * X  the adversarial battle-test findings
     * (reports/scan-wargame-2026-08-17.md)
     * ===================================================================== */
    {
        $UVC = '\INSPIRE\UniversalValidator\UniversalValidator';
        $D = dict(['record_id' => ['fa'], 'a_val' => ['fa', '@UVREQUIRED']]);
        $mk = function ($n) {
            $d = [];
            for ($i = 1; $i <= $n; $i++) $d[$i] = [1 => ['record_id' => (string) $i, 'a_val' => '']];
            return $d;
        };

        // X1's halt case lives in the H-08 memory block above, where a halt
        // provably fires; by this point in the file memory_get_usage is already
        // past 30M, so ini_set silently refuses and nothing would trip.
        $ok = mkMod($D, $mk(6))->scanProject(PID, null, 1);
        check('X1: a complete scan reports every record it examined',
            $ok['stats']['records'] === 6);
        check('X1: and carries the manifest size under its OWN name, never sharing a label',
            isset($ok['stats']['manifest']) && $ok['stats']['manifest'] === 6);

        // X2. 'none' is the mode for sites where the RECORD ID is identifying.
        // Findings were hashed; the incomplete notes that name the same records
        // were not, and they are rendered on the page and written to the CSV.
        $m = mkMod($D, [1 => [1 => ['record_id' => '1', 'a_val' => '']], 2 => []]);
        $m->projectSettings = ['log-values' => 'none'];
        $res2 = $m->scanProject(PID);
        $notes = implode(' | ', $res2['incomplete']);
        check('X2: a note about an unreadable record does not name it in the clear',
            strpos($notes, 'record 2 ') === false);
        check('X2: and the note is still produced, not dropped',
            (bool) array_filter($res2['incomplete'], function ($x) {
                return strpos($x, 'no data rows') !== false || strpos($x, 'not returned') !== false;
            }));

        // X5. hashedIdentifier RETURNS null when no key can be had - it catches
        // its own failure - so the documented '[record id withheld]' fallback
        // could never fire and every Record cell rendered EMPTY.
        $rid = new \ReflectionMethod($UVC, 'reportRecordId');
        $rid->setAccessible(true);
        $m2 = new \INSPIRE\UniversalValidator\UniversalValidator();
        $out = $rid->invoke($m2, ['pid' => PID, 'hashRecordIds' => true], 'PATIENT-8');
        check('X5: an unavailable hash key never yields a blank Record cell',
            is_string($out) && $out !== '');
        check('X5: and never falls back to the raw id',
            strpos((string) $out, 'PATIENT-8') === false);

        // X3. A project-scope unique rule cannot be judged from one DAG.
        $DU = dict(['record_id' => ['fa'], 'sid' => ['fa', '@UVUNIQUE']]);
        $du = [
            1 => [1 => ['record_id' => '1', 'sid' => 'SAME', 'redcap_data_access_group' => 'north']],
            2 => [1 => ['record_id' => '2', 'sid' => 'SAME', 'redcap_data_access_group' => 'south']],
        ];
        $whole = mkMod($DU, $du)->scanProject(PID);
        check('X3: project-wide, the cross-group duplicate IS found',
            count(array_filter($whole['violations'], function ($v) { return $v['type'] === 'unique'; })) === 2);
        $scoped = mkMod($DU, $du)->scanProject(PID, '7');   // 'north'
        check('X3: DAG-scoped, the rule is reported as unevaluable rather than silently passing',
            (bool) array_filter($scoped['unconfigurable'], function ($u) {
                return stripos($u['why'], 'whole project') !== false;
            }));
        check('X3: so the DAG scan can no longer read as clean',
            !empty($scoped['unconfigurable']));

        // X4. The author's label and message belong to EVERY rule kind. They
        // were read in the constraint|required|unique branch only, so the
        // check-character and pooled kinds the module is named after lost both.
        $ap = new \ReflectionMethod($UVC, 'applyAuthoring');
        $ap->setAccessible(true);
        $row = ['rule-note' => 'Specimen IDs', 'message' => 'Must be a valid specimen ID'];
        $r = $ap->invoke(null, ['type' => 'single', 'fields' => ['sid']], $row);
        check('X4: a single (check-character) rule keeps its author label',
            isset($r['note']) && $r['note'] === 'Specimen IDs');
        check('X4: and its author message, so MessageCatalog tier 1 is reachable',
            isset($r['message']) && $r['message'] === 'Must be a valid specimen ID');
        $r2 = $ap->invoke(null, ['type' => 'pooled', 'fields' => ['ids']], $row);
        check('X4: a pooled rule keeps them too',
            isset($r2['note']) && isset($r2['message']));
        $r3 = $ap->invoke(null, ['type' => 'required', 'fields' => ['x']], []);
        check('X4: and an unset label leaves the key unset rather than blank',
            !isset($r3['note']) && !isset($r3['message']));
    }

    /* =====================================================================
     * R3  the round-3 wargame findings
     *
     * Each check asserts the PROPERTY that must now hold, not the absence of
     * the old string. Round 3 recorded five of its own probes returning the
     * wrong verdict because they matched yesterday's wording — including one
     * that certified a fix which had not happened.
     * ===================================================================== */
    {
        // R3-1. The DAG filter's exclusion test was
        //   $dagFilter !== null && is_array($node) && dagOf($node) !== $dagFilter
        // so a node REDCap did not return as an array failed the conjunction and
        // was ADMITTED. A record whose group cannot be established then reached a
        // group-scoped report, and its id was printed under a header saying the
        // file covers one group only.
        $DD = dict(['record_id' => ['fa'], 'code' => ['fa', '@UVASSERT={"assert":"[code]=\'ok\'"}']]);
        $dagData = [
            1 => [1 => ['record_id' => '1', 'code' => 'bad', 'redcap_data_access_group' => 'north']],
            2 => [1 => ['record_id' => '2', 'code' => 'bad', 'redcap_data_access_group' => 'south']],
        ];
        $m = mkMod($DD, $dagData);
        \REDCap::$getDataMode = 'badnode';
        $res = $m->scanProject(PID, '7');   // 'north'
        $recs = [];
        foreach ($res['violations'] as $v) $recs[(string) $v['record']] = true;
        // On the MANIFEST, not on the violation rows. The unreadable record has
        // no data behind it, so it produces no finding either way and a probe
        // that only looked at findings passed on the unfixed tree. The manifest
        // is where the admission actually shows: 2 records before, 1 after.
        check('R3-1: a record whose node cannot be read is NOT admitted to a DAG-scoped scan',
            $res['stats']['manifest'] === 1);
        check('R3-1: and it produces no finding row either',
            !isset($recs['9']));
        check('R3-1: and its id never reaches the report through an unread-record note',
            !array_filter($res['incomplete'], function ($w) { return strpos($w, '9') !== false; }));
        check('R3-1: the in-group record is still scanned', isset($recs['1']));
        check('R3-1: and the out-of-group record is still excluded', !isset($recs['2']));
        check('R3-1: the exclusion is DISCLOSED rather than silent',
            (bool) array_filter($res['incomplete'], function ($w) {
                return stripos($w, 'Data Access Group') !== false && stripos($w, 'left OUT') !== false;
            }));
        check('R3-1: so a scan that dropped records cannot report complete',
            $res['status'] !== 'complete');
        \REDCap::$getDataMode = 'ok';

        // Unfiltered, the same unreadable node changes nothing: there is no group
        // question to answer, so nothing is excluded and nothing is noted.
        $m2 = mkMod($DD, $dagData);
        \REDCap::$getDataMode = 'badnode';
        $res2 = $m2->scanProject(PID);
        check('R3-1: with no DAG filter the unreadable node is neither excluded nor noted',
            $res2['stats']['manifest'] === 3 && !array_filter($res2['incomplete'], function ($w) {
                return stripos($w, 'Data Access Group') !== false;
            }));
        \REDCap::$getDataMode = 'ok';

        // R3-4. 'locations' mode WITHHOLDS a value that exists. A required-blank
        // has nothing to withhold — the blank IS the finding — and the code
        // branched on the 'value' KEY existing, which ruleFindings() sets
        // unconditionally for required. Every required-blank therefore claimed a
        // value had been withheld: an affirmative false statement, made on the
        // one finding type whose entire content is that the field is empty.
        $DR = dict(['record_id' => ['fa'], 'need' => ['fa', '@UVREQUIRED'],
                    'code' => ['fa', '@UVASSERT={"assert":"[code]=\'ok\'"}']]);
        $rdata = [1 => [1 => ['record_id' => '1', 'need' => '', 'code' => 'bad']]];
        $mr = mkMod($DR, $rdata);
        $mr->projectSettings['scan-value-storage'] = 'locations';
        $rres = $mr->scanProject(PID);
        $byField = [];
        foreach ($rres['violations'] as $v) $byField[$v['field']] = $v;
        check('R3-4: a required-blank does not claim a value was withheld',
            isset($byField['need']) && empty($byField['need']['valueWithheld'])
            && ($byField['need']['value'] === null || $byField['need']['value'] === ''));
        check('R3-4: a real value in locations mode IS marked withheld',
            isset($byField['code']) && !empty($byField['code']['valueWithheld']));
        check('R3-4: and the withheld value itself never reaches the finding',
            isset($byField['code']) && $byField['code']['value'] === null);

        // R3-6. A rule on an instrument designated to NO event can never run:
        // hostContextsFor() drops every context for it, so there is no violation
        // AND no rule problem, and the scan certifies the project. Every other
        // unevaluable condition in this module says so out loud.
        $DM = dict(['record_id' => ['fa'], 'orphan' => ['fz', '@UVREQUIRED'],
                    'live' => ['fa', '@UVREQUIRED']]);
        $mdata = [1 => [1 => ['record_id' => '1', 'live' => 'x']]];
        $mres = mkMod($DM, $mdata, null, [['event_id' => 1, 'form' => 'fa']])->scanProject(PID);
        check('R3-6: a rule whose instrument is on no event is reported unevaluable',
            (bool) array_filter($mres['unconfigurable'], function ($u) {
                return stripos($u['why'], 'not designated to any event') !== false
                    && in_array('orphan', (array) $u['fields'], true);
            }));
        check('R3-6: so the project can no longer read as clean', !empty($mres['unconfigurable']));
        check('R3-6: and the mapped instrument is NOT reported',
            !array_filter($mres['unconfigurable'], function ($u) {
                return in_array('live', (array) $u['fields'], true)
                    && stripos($u['why'], 'not designated to any event') !== false;
            }));

        // Fails OPEN. An unavailable or empty mapping is exactly what a classic
        // project returns, and reading that as "no instrument is collected"
        // would declare every rule in the project dead.
        $mo = mkMod($DM, $mdata, null, null)->scanProject(PID);
        check('R3-6: an unavailable mapping makes NO claim',
            !array_filter($mo['unconfigurable'], function ($u) {
                return stripos($u['why'], 'not designated to any event') !== false;
            }));
        $me = mkMod($DM, $mdata, null, [])->scanProject(PID);
        check('R3-6: an EMPTY mapping makes no claim either',
            !array_filter($me['unconfigurable'], function ($u) {
                return stripos($u['why'], 'not designated to any event') !== false;
            }));
    }

    /* =====================================================================
     * R4  the round-4 independent attack
     * ===================================================================== */
    {
        // A1/A2. Design rights are not instrument rights. The scan reads through
        // REDCap::getData() with a project id and NO user, so REDCap's own
        // per-instrument access control never runs: a designer with No Access to
        // an instrument received that instrument's findings, and - once the
        // project opted into raw values - its values.
        //
        // Enforced by dropping the rule BEFORE evaluation. A row filter still
        // leaks through the finding count and the instrument label; a rule that
        // never runs produces nothing to leak.
        $DA = dict(['record_id' => ['fa'],
                    'open'   => ['fa', '@UVREQUIRED'],
                    'secret' => ['fb', '@UVREQUIRED']]);
        // Both instruments saved blank (statuses '0'): a never-started form is
        // not checked at all since R2O-2, which would pass A1 for the wrong reason.
        $adata = [1 => [1 => ['record_id' => '1', 'open' => '', 'secret' => '',
                              'fa_complete' => '0', 'fb_complete' => '0']]];
        $OPT = ['enforceFormRights' => true, 'valueCeiling' => 'raw'];

        $m = mkMod($DA, $adata);
        $m->projectSettings['scan-value-storage'] = 'raw';
        \ExternalModules\TestUser::$forms = ['fa' => '1', 'fb' => '0'];
        $res = $m->scanProject(PID, null, 200, null, $OPT);
        $fields = [];
        foreach ($res['violations'] as $v) $fields[$v['field']] = true;
        check('A1: a rule on an instrument the reader cannot open yields NO finding',
            !isset($fields['secret']));
        check('A1: while the instrument they can open is still checked',
            isset($fields['open']));
        check('A2: and nothing names the barred instrument in a finding row',
            !array_filter($res['violations'], function ($v) {
                return isset($v['instrument']) && $v['instrument'] === 'fb';
            }));
        check('A1: the skip is DISCLOSED as a rule problem naming the instrument',
            (bool) array_filter($res['unconfigurable'], function ($u) {
                return stripos($u['why'], 'do not have access to instrument fb') !== false;
            }));
        check('A1: so the project cannot read as clean', !empty($res['unconfigurable']));

        // Full access: the same project, the same rules, both findings.
        $m2 = mkMod($DA, $adata);
        $m2->projectSettings['scan-value-storage'] = 'raw';
        \ExternalModules\TestUser::$forms = ['fa' => '1', 'fb' => '1'];
        $res2 = $m2->scanProject(PID, null, 200, null, $OPT);
        check('A1: with access to both instruments, both rules run',
            count($res2['violations']) === 2);

        // Rights that cannot be READ clear nothing. This is the same posture as
        // mustRedact(): a right we cannot read cannot grant access.
        $m3 = mkMod($DA, $adata);
        \ExternalModules\TestUser::$forms = null;
        $res3 = $m3->scanProject(PID, null, 200, null, $OPT);
        // ONE rule, not two: identical @UVREQUIRED annotations POOL into a single
        // rule spanning both instruments, which is exactly why the gate bars per
        // host rather than per rule.
        check('A1: unreadable instrument rights bar every rule',
            !$res3['violations'] && count($res3['unconfigurable']) === 1);
        check('A1: and say so, rather than reporting a clean project',
            (bool) array_filter($res3['unconfigurable'], function ($u) {
                return stripos($u['why'], 'could not be established') !== false;
            }));

        // A form with NO entry is not an unrestricted form.
        $m4 = mkMod($DA, $adata);
        \ExternalModules\TestUser::$forms = ['fa' => '1'];       // fb simply absent
        $res4 = $m4->scanProject(PID, null, 200, null, $OPT);
        check('A1: an instrument with no rights entry is barred, not assumed open',
            !array_filter($res4['violations'], function ($v) { return $v['field'] === 'secret'; }));

        // The entitlement set includes REFERENCED fields, not only host fields:
        // a `when` operand read from a barred form decides the verdict just as
        // directly as the field being checked.
        $DW = dict(['record_id' => ['fa'],
                    'gate'  => ['fb'],
                    'thing' => ['fa', '@UVREQUIRED={"when":"[gate]=\'1\'"}']]);
        $wdata = [1 => [1 => ['record_id' => '1', 'gate' => '1', 'thing' => '', 'fa_complete' => '0']]];
        $m5 = mkMod($DW, $wdata);
        \ExternalModules\TestUser::$forms = ['fa' => '1', 'fb' => '0'];
        $res5 = $m5->scanProject(PID, null, 200, null, $OPT);
        check('A2: a rule whose CONDITION reads a barred instrument is barred too',
            !$res5['violations'] && (bool) array_filter($res5['unconfigurable'], function ($u) {
                return stripos($u['why'], 'instrument fb') !== false;
            }));
        $m6 = mkMod($DW, $wdata);
        \ExternalModules\TestUser::$forms = ['fa' => '1', 'fb' => '1'];
        check('A2: and runs when the reader may read both',
            count($m6->scanProject(PID, null, 200, null, $OPT)['violations']) === 1);

        // Opt-in per call: scanProject() is reachable with no user context, and
        // a scan that has no user cannot be scoped to one.
        $m7 = mkMod($DA, $adata);
        \ExternalModules\TestUser::$forms = ['fa' => '1', 'fb' => '0'];
        $res7 = $m7->scanProject(PID);
        check('A1: without the flag nothing is barred, so no other caller changed',
            count($res7['violations']) === 2 && !$res7['unconfigurable']);

        // A4. The dictionary cache was ONE slot, tested before $pid was read, and
        // it stored the failure as eagerly as the answer: one transient failure
        // disabled every annotation rule for the rest of the request, and no
        // later call could recover it because no later call asked again.
        $m8 = mkMod($DA, $adata);
        \REDCap::$dictThrow = true;
        $bad = $m8->scanProject(PID);
        check('A4: a failed dictionary read fails the scan, and says so',
            $bad['status'] === 'failed' && (bool) array_filter($bad['incomplete'], function ($w) {
                return stripos($w, 'dictionary') !== false;
            }));
        \REDCap::$dictThrow = false;
        $good = $m8->scanProject(PID);           // the SAME module instance
        check('A4: the very next scan in the same request recovers',
            $good['status'] === 'complete' && count($good['violations']) === 2);
        check('A4: because the failure was never cached as an answer',
            \REDCap::$dictCalls > 1);

        // Successes are still cached, or the fix would trade one defect for a
        // read per call.
        \REDCap::$dictCalls = 0;
        $m9 = mkMod($DA, $adata);
        $m9->scanProject(PID);
        $afterFirst = \REDCap::$dictCalls;
        $m9->scanProject(PID);
        check('A4: a successful read is still cached for the request',
            $afterFirst > 0 && \REDCap::$dictCalls === $afterFirst);
    }

    // -- the durable scan's tables have to be CREATED by something -----------
    //
    // FOUND BY A LIVE PILOT, NOT BY THIS SUITE. Every scan test built its tables
    // directly, so the whole repository was green over a module that had no path
    // to create them at all: both switches on, and the page correctly reported
    // "10 table(s) are missing" forever. That is the v1.4.0 shape exactly - a
    // production-inert feature behind a green suite - and this is the assertion
    // that would have caught it.
    {
        $creates = function ($m) {
            return count(array_filter($m->sql, function ($q) {
                return stripos($q, 'CREATE TABLE') !== false;
            }));
        };
        $mig = new \INSPIRE\UniversalValidator\UniversalValidator();

        // OFF: no SCAN table is installed. Ten tables in the database of an
        // administrator who never asked for the feature is not a default, and
        // that decision is unchanged.
        //
        // EXACTLY ONE TABLE IS THE EXCEPTION, and it is not the scan's.
        // uv_rate_bucket backs the survey uniqueness throttle, which runs on
        // every installation with this module enabled. Its DDL used to sit
        // inside statementsV2(), so it was created only when the scan flag was
        // on - and the flag is off by default and documented to stay off until
        // a pilot. The throttle on the module's only unauthenticated endpoint
        // was therefore inert on every default installation. This assertion is
        // the one that would have caught it, so it names the table rather than
        // counting: a count would pass again the day the next non-scan table
        // drifts behind the flag.
        $named = function ($m) {
            $out = [];
            foreach ($m->sql as $q) {
                if (stripos($q, 'CREATE TABLE') === false) continue;
                if (preg_match('/CREATE TABLE (?:IF NOT EXISTS )?(\S+)/i', $q, $mm)) $out[] = $mm[1];
            }
            sort($out);
            return array_values(array_unique($out));
        };
        //
        // The lookup index's five tables are the same kind of exception: the
        // live @UVUNIQUE and @UVEXISTS lookups they serve run on every
        // installation (Scan\LookupIndex).
        $mig->sql = [];
        $mig->redcap_module_save_configuration(null);
        // So is the @UVCOUNTER ledger (Schema::ensureCounterTables).
        check('migrate: with the switch off, exactly eleven tables are created',
            $creates($mig) === 11);
        check('migrate: the throttle counter, the counter ledger and the lookup index, not a scan table',
            $named($mig) === ['uv_counter', 'uv_counter_def', 'uv_counter_entry', 'uv_counter_group', 'uv_counter_unit',
                'uv_lookup_def', 'uv_lookup_field', 'uv_lookup_key', 'uv_lookup_record', 'uv_lookup_sync', 'uv_rate_bucket']);
        check('migrate: each is created IF NOT EXISTS, so a re-save is a no-op',
            count(array_filter($mig->sql, function ($q) {
                return stripos($q, 'CREATE TABLE') !== false
                    && stripos($q, 'IF NOT EXISTS') !== false;
            })) === 11);

        // ON: the administrator ticked the box and pressed Save, which IS the
        // choice, so the schema is installed.
        $mig->systemSettings['scan-system-enable-durable'] = '1';
        $mig->sql = [];
        $mig->redcap_module_save_configuration(null);
        $made = array_values(array_filter($mig->sql, function ($q) {
            return stripos($q, 'CREATE TABLE') !== false;
        }));
        // THE SET, NOT THE COUNT. uv_rate_bucket is now issued twice on this
        // path - once unconditionally beside installScanSchema(), once inside
        // statementsV2() - and that duplication is deliberate: the throttle
        // must not depend on the scan's flag, and the scan must not depend on
        // the unconditional installer having succeeded. Both statements are
        // IF NOT EXISTS, so the second is a no-op. Asserting the set says what
        // is actually required (every table this module owns ends up created)
        // and does not have to be edited each time the redundancy changes.
        $want = \INSPIRE\UniversalValidator\Scan\Schema::tables();
        sort($want);                                  // $named sorts; tables() is in creation order
        check('migrate: saving the system settings with the switch on installs the schema',
            $named($mig) === array_values($want));
        check('migrate: and the throttle counter is installed either way, so it is issued twice',
            count(array_filter($mig->sql, function ($q) {
                return stripos($q, 'CREATE TABLE') !== false
                    && stripos($q, 'uv_rate_bucket') !== false;
            })) === 2);
        check('migrate: every statement is IF NOT EXISTS, so a re-save is a no-op',
            count(array_filter($made, function ($q) {
                return stripos($q, 'IF NOT EXISTS') !== false;
            })) === count($made));
        check('migrate: and it records that it ran, either way',
            (bool) array_filter($mig->logCalls, function ($l) {
                return $l[0] === 'scan-schema-migrate';
            }));

        // A PROJECT saving its own settings installs nothing. The schema is an
        // installation-level object, and a project administrator is not the
        // person who decides the database gains ten tables.
        $mig->sql = [];
        $mig->redcap_module_save_configuration(135);
        check('migrate: a project saving its settings installs nothing', $creates($mig) === 0);

        // Enabling the module while the switch is already on never passes
        // through a settings save, so it needs its own trigger.
        $mig->sql = [];
        $mig->redcap_module_system_enable('1.9.1');
        check('migrate: enabling the module with the switch already on also installs',
            $creates($mig) > 0);
        // Installing a new version of the module migrates too, so a schema
        // change does not wait for a settings save.
        $mig->sql = [];
        $mig->redcap_module_system_change_version('2.2.0', '2.1.0');
        check('migrate: a new version of the module migrates the schema', $creates($mig) > 0);

        // A migration that throws must not fail the SAVE. An administrator
        // ticking a box would otherwise be told their settings could not be
        // stored, which is both wrong and unactionable.
        // Anonymous, and declared HERE rather than at file scope: the parent
        // class is only loaded once the fake framework above exists.
        $boom = new class extends \INSPIRE\UniversalValidator\UniversalValidator {
            public function query($sql, $params = []) {
                throw new \RuntimeException('no CREATE grant');
            }
        };
        $boom->systemSettings['scan-system-enable-durable'] = '1';
        $threw = false;
        try {
            $boom->redcap_module_save_configuration(null);
        } catch (\Throwable $e) {
            $threw = true;
        }
        check('migrate: a database that refuses does not break saving the settings',
            $threw === false);

        // AND THE CASE THE ONE ABOVE CANNOT REACH.
        //
        // $boom throws on EVERY query, so Schema::migrate() - which catches
        // internally and reports ok=false - returns before installScanSchema()
        // gets anywhere near the block that provisions the worker slots. The
        // check above is therefore green whether or not the guard around that
        // block works, and for most of this module's life it did not: the catch
        // was written `catch (Throwable)` inside `namespace INSPIRE\
        // UniversalValidator`, which names a class that does not exist and so
        // never matched. A test whose name states a guarantee it cannot
        // exercise is worse than no test, because it stops anyone looking.
        //
        // This one throws ONLY on the worker-slot write, so the migration
        // succeeds, execution reaches the provisioning block, and the guard is
        // the only thing between the failure and the administrator's save.
        $slotBoom = new class extends \INSPIRE\UniversalValidator\UniversalValidator {
            public function query($sql, $params = []) {
                // The slot table's own DDL must still succeed - otherwise
                // migrate() fails, catches internally, and returns before the
                // provisioning block, which is precisely the blind spot this
                // test exists to cover.
                if (strpos($sql, 'scan_worker_slot') !== false
                        && strpos($sql, 'CREATE TABLE') === false) {
                    throw new \RuntimeException('slot table write refused');
                }
                return parent::query($sql, $params);
            }
        };
        $slotBoom->systemSettings['scan-system-enable-durable'] = '1';
        $threw2 = false;
        try {
            $slotBoom->redcap_module_save_configuration(null);
        } catch (\Throwable $e) {
            $threw2 = true;
        }
        check('migrate: a slot provisioning that throws AFTER a good migration '
            . 'does not break saving the settings either', $threw2 === false);
        // Swallowed, but not silent: an operator who later meets "the server is
        // busy" over an empty slot pool must be able to find out why.
        $logged = false;
        foreach ($slotBoom->logCalls as $entry) {
            if ($entry[0] === 'scan-schema-install-failed') $logged = true;
        }
        check('migrate: and the swallowed failure is recorded rather than lost',
            $logged === true);
    }

    /* =====================================================================
     * @UVUNIQUE "also" across instruments, repeats and events
     *
     * The endpoint reads another record context by context: a base row, or a
     * repeat instance merged over it (collisionIn). The scan's lookups read
     * the same contexts, so an "also" value on a base form matches a "with"
     * value on a repeating one in both. Placements that can never match are
     * refused when the rule is read.
     * ===================================================================== */
    {
        $D = dict([
            'record_id' => ['fa'],
            'ida'       => ['fr', '@UVUNIQUE={"with":["wl"],"also":["idb"]}'],
            'wl'        => ['fr'],
            'idb'       => ['fa'],
        ]);
        $map = [['event_id' => 1, 'form' => 'fa'], ['event_id' => 1, 'form' => 'fr']];
        $data = [
            1 => [1 => ['record_id' => '1'], 'repeat_instances' => [1 => ['fr' => [1 => ['ida' => 'X', 'wl' => 'S1']]]]],
            2 => [1 => ['record_id' => '2', 'idb' => 'X'], 'repeat_instances' => [1 => ['fr' => [1 => ['wl' => 'S1']]]]],
        ];
        $m = mkMod($D, $data, [1 => ['fr' => null]], $map);
        $r = $m->redcap_module_ajax('unique-check', ['field' => 'ida', 'values' => ['ida' => 'X', 'wl' => 'S1']],
            PID, '1', 'fr', 1, 1, null, null, null, '', '', 'nurse', null);
        check('also C3: the endpoint finds a base-form value beside a repeating "with" value',
            $r === ['used' => true, 'record' => '2', 'field' => 'idb']);
        $res = mkMod($D, $data, [1 => ['fr' => null]], $map)->scanProject(PID);
        $at = [];
        foreach ($res['violations'] as $v) if ($v['type'] === 'unique') $at[] = $v['record'] . ':' . $v['field'];
        check('also C3: the scan reports it too', $at === ['1:ida']);
        check('also C3: and raises no rule problem', $res['unconfigurable'] === []);
        $data[2][1]['idb'] = '';
        $res = mkMod($D, $data, [1 => ['fr' => null]], $map)->scanProject(PID);
        check('also C3: with nothing saved there, the scan is clean', vcount($res, 'unique') === 0 && $res['unconfigurable'] === []);
        $data[2]['repeat_instances'][1]['fr'][1]['wl'] = 'S2';
        $data[2][1]['idb'] = 'X';
        $m = mkMod($D, $data, [1 => ['fr' => null]], $map);
        $r = $m->redcap_module_ajax('unique-check', ['field' => 'ida', 'values' => ['ida' => 'X', 'wl' => 'S1']],
            PID, '1', 'fr', 1, 1, null, null, null, '', '', 'nurse', null);
        check('also C3: another "with" value beside it -> free', $r['used'] === false);
        check('also C3: and the scan agrees', vcount(mkMod($D, $data, [1 => ['fr' => null]], $map)->scanProject(PID), 'unique') === 0);

        // The durable scan stores where a lookup value lives: a base-form value
        // matched beside repeat instance 2 is re-read from the base row.
        $node = [1 => ['record_id' => '2', 'idb' => 'X'],
                 'repeat_instances' => [1 => ['fr' => [1 => ['wl' => 'S9'], 2 => ['wl' => 'S1']]]]];
        $m = mkMod($D, [2 => $node], [1 => ['fr' => null]], $map);
        $ctx = $m->durableScanContext(PID, ['generation' => null]);
        $dur = $m->durableEvaluateRecord($ctx['plan'], PID, '2', $node, 1, str_repeat('k', 32), $ctx['plan']['ruleIds']);
        $look = array_values(array_filter($dur['candidates'], function ($c) { return $c['field'] === 'idb'; }));
        // Three contexts, three "with" values (blank, S9, S1): one lookup each,
        // every one stored on the base row of idb's own form.
        $where = array_map(function ($c) { return $c['lookup'] . '|' . $c['host_form'] . '|' . $c['instance']; }, $look);
        check('also C3 durable: one lookup per group, stored on the base row of its own form',
            $where === ['1|fa|1', '1|fa|1', '1|fa|1'] && count(array_unique(array_column($look, 'group_hmac'))) === 3);
        $got = \INSPIRE\UniversalValidator\Scan\ScanService::rereadValues(['ok' => true, 'data' => [2 => $node]],
            [['record' => '2', 'event_id' => 1, 'instance' => 1, 'field' => 'idb', 'form' => 'fa']], []);
        check('also C3 durable: and is re-read there', array_values($got['values']) === [['=x']]);

        // Placements that can never match are refused.
        $D2 = dict([
            'record_id' => ['fa'],
            'u2'  => ['fr', '@UVUNIQUE={"with":["wl"],"also":["ob"]}'],
            'wl'  => ['fr'],
            'ob'  => ['fb'],
            'e1'  => ['fa', '@UVUNIQUE={"scope":"event","also":["eb"]}'],
            'eb'  => ['fc'],
            'z1'  => ['fa', '@UVUNIQUE={"also":["zz"]}'],
            'zz'  => ['fz'],
            'ok1' => ['fr', '@UVUNIQUE={"with":["wl"],"also":["okb"]}'],
            'okb' => ['fa'],
        ]);
        $map2 = [['event_id' => 1, 'form' => 'fa'], ['event_id' => 1, 'form' => 'fr'], ['event_id' => 1, 'form' => 'fb'],
                 ['event_id' => 2, 'form' => 'fc']];
        $rep2 = [1 => ['fr' => null, 'fb' => null]];
        $why = function ($form, $field) use ($D2, $map2, $rep2) {
            $r = ruleOf(render(mkMod($D2, [], $rep2, $map2), $form), $field);
            return ($r && isset($r['configError'])) ? $r['configError'] : '';
        };
        check('also placement: an "also" field and a "with" field on two repeating instruments are refused',
            strpos($why('fr', 'u2'), '"also" field "ob" and "with" field "wl" are on different repeating instruments') !== false);
        check('also placement: event scope with an "also" field no event shares is refused',
            strpos($why('fa', 'e1'), '"also" field "eb" is in no event together with "e1"') !== false);
        check('also placement: an "also" field on an instrument no event collects is refused',
            strpos($why('fa', 'z1'), '"also" field "zz" is on instrument "fz", which no event collects') !== false);
        check('also placement: a base-form "also" field beside a repeating "with" field stands', $why('fr', 'ok1') === '');
        check('also placement: nothing is claimed when the events cannot be read',
            ($r = ruleOf(render(mkMod($D2, [], $rep2, null), 'fr'), 'u2')) !== null && empty($r['configError']));

        // The Configure dialog applies the same check.
        $flat = function (array $row) {
            $keys = ['rule-type', 'fields', 'fields-csv', 'when', 'assert', 'message', 'unique-with', 'unique-also',
                     'unique-scope', 'unique-surveys', 'block-save'];
            $out = ['rules' => [true]];
            foreach ($keys as $k) $out[$k] = [isset($row[$k]) ? $row[$k] : ''];
            return $out;
        };
        $m = mkMod(dict(['record_id' => ['fa'], 'u3' => ['fr'], 'wl' => ['fr'], 'ob' => ['fb']]), [], $rep2, $map2);
        $msg = $m->validateSettings($flat(['rule-type' => 'unique', 'fields' => ['u3'], 'unique-with' => 'wl',
                                           'unique-also' => 'ob', 'block-save' => 'off']));
        check('dialog also placement: refused the same way',
            is_string($msg) && strpos($msg, 'are on different repeating instruments') !== false);
    }

    echo "hosting_php: $n checks, $fail failure(s)\n";
    exit($fail ? 1 : 0);
}
