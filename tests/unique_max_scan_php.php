<?php
/**
 * unique_max_scan_php.php — the scan's side of @UVUNIQUE "max".
 *
 * A rule with "max":N lets N records share a value, so a duplicate group is a
 * finding only when more than N distinct records hold the value, and then
 * every one of its checked values is reported, with the reason
 * "over-limit". "max" is part of the group's shape (ScanRuns::uniqueShape),
 * so the branches of one rule with different limits never share a group, and
 * a "max":1 rule keys and reports exactly what a rule without "max" does.
 *
 *   - the legacy one-request scan (tests/support/scan_facade.php, scanProject);
 *   - the durable scan's candidates (durableEvaluateRecord): their cap, their
 *     group and their rule revision;
 *   - UniqueFinalizer with a fake ScanDb: discover() settles a group of no
 *     more records than its cap, emit() writes "over-limit" for a capped
 *     group, and the recount after a record leaves a group honours the cap;
 *   - SqlScanStore::insertCandidate() writes the cap last, within the column.
 *
 * The live check and the save audit are covered by tests/unique_max_php.php,
 * record scope by tests/temporal_integration_php.php.
 *
 * Run:  php tests/unique_max_scan_php.php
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
        public $logCalls = [];
        public $projectSettings = [];
        public $systemSettings = [];
        public $projectIdReturn = null;
        public function getSubSettings($k, $pid = null) { return []; }
        public function getProjectSetting($k, $pid = null) {
            $e = ($pid !== null && $pid !== '') ? $pid : $this->projectIdReturn;
            if (!$e) return null;
            return isset($this->projectSettings[$k]) ? $this->projectSettings[$k] : null;
        }
        public function getSystemSetting($k) { return isset($this->systemSettings[$k]) ? $this->systemSettings[$k] : null; }
        public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
        public function getProjectId() { return $this->projectIdReturn; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return count($this->logCalls); }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
        public function query($sql, $params = []) {
            if (strpos($sql, 'SELECT data_table FROM redcap_projects') !== false) return [['redcap_data']];
            return [];
        }
        public function getUser() {
            $u = isset($GLOBALS['__TEST_USER']) ? $GLOBALS['__TEST_USER'] : null;
            return $u === null ? null : new TestUser($u);
        }
    }
    class TestUser {
        private $n;
        public function __construct($n) { $this->n = $n; }
        public function getUsername() { return $this->n; }
        public function hasDesignRights() { return true; }
        public function getRights($pid = null) {
            $all = \REDCap::$rights;
            return \raw_rights(isset($all[$this->n]) ? $all[$this->n] : null);
        }
    }
}

namespace {
    require_once __DIR__ . '/support/raw_rights.php';
    class REDCap {
        public static $data = [];
        public static $dictionary = [];
        public static $rights = [];
        public static $groups = [];          // group_id => unique name
        public static $events = [351 => 'enrolment_arm_1'];
        public static function getData($p) {
            $out = [];
            foreach (self::$data as $rec => $node) {
                if (!empty($p['records']) && !in_array((string) $rec, array_map('strval', $p['records']), true)) continue;
                if (!empty($p['events'])) {
                    $node = array_intersect_key($node, array_flip(array_map('intval', $p['events'])) + ['repeat_instances' => 1]);
                }
                $out[$rec] = $node;
            }
            return $out;
        }
        public static function getDataDictionary($pid, $f = 'array') {
            if (!$pid) throw new \RuntimeException('needs pid');
            return self::$dictionary;
        }
        public static function getEventNames($unique = false, $assoc = false, $id = null) {
            if ($id !== null) return isset(self::$events[$id]) ? self::$events[$id] : false;
            return self::$events;
        }
        public static function getInstrumentEventMappings($pid = null) { return null; }
        public static function isLongitudinal() { return false; }
        public static function getRepeatingFormsEvents($pid = null) { return null; }
        public static function getUserRights($u = null) { return self::$rights; }
        public static function getGroupNames($unique = false, $g = null) {
            if ($g === null) return self::$groups;
            return isset(self::$groups[(int) $g]) ? self::$groups[(int) $g] : '';
        }
        public static function getRecordIdField() { return 'record_id'; }
    }
    class Project {
        public $project = ['missing_data_codes' => ''];
        public function __construct($pid) {}
    }

    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';
    require_once __DIR__ . '/support/ArrayScanStore.php';

    use INSPIRE\UniversalValidator\UniversalValidator;
    use INSPIRE\UniversalValidator\Scan\ReasonCode;
    use INSPIRE\UniversalValidator\Scan\SqlScanStore;
    use INSPIRE\UniversalValidator\Scan\UniqueFinalizer;

    $n = 0; $fail = 0;
    function check($label, $cond) {
        global $n, $fail; $n++;
        if (!$cond) { $fail++; fwrite(STDERR, "FAIL: $label\n"); }
    }
    function uvf($form, $ann = '') {
        return ['field_type' => 'text', 'form_name' => $form, 'field_annotation' => $ann,
                'text_validation_type_or_show_slider_number' => '', 'identifier' => '',
                'select_choices_or_calculations' => ''];
    }
    function mk(array $dict, array $data) {
        $GLOBALS['__TEST_USER'] = 'nurse';
        \REDCap::$dictionary = $dict;
        \REDCap::$data = $data;
        $m = new UniversalValidator();
        $m->projectSettings = ['log-values' => 'raw'];
        $m->projectIdReturn = 149;
        return $m;
    }
    /** One record per value: record id => [351 => [record_id, $field => value] + $more[record id]]. */
    function rows($field, array $byRecord, array $more = []) {
        $out = [];
        foreach ($byRecord as $rec => $v) {
            $out[(string) $rec] = [351 => ['record_id' => (string) $rec, $field => $v] + (isset($more[$rec]) ? $more[$rec] : [])];
        }
        return $out;
    }
    /** The scan's findings as "record:field:reason", sorted. */
    function hits(array $res) {
        $out = [];
        foreach ($res['violations'] as $v) $out[] = $v['record'] . ':' . $v['field'] . ':' . $v['reason'];
        sort($out);
        return $out;
    }
    \REDCap::$rights = ['nurse' => ['forms' => ['reg' => '1']]];

    // ---- 1) the one-request scan --------------------------------------------------------
    $dict = ['record_id' => uvf('reg'), 'spec' => uvf('reg', '@UVUNIQUE={"max":3}')];
    $data = rows('spec', ['1' => 'G', '2' => 'g', '3' => 'G ', '4' => 'H', '5' => 'H', '6' => 'H', '7' => 'H', '8' => 'K']);
    $res = mk($dict, $data)->scanProject(149);
    check('scan: three records sharing a value under a max of 3 report nothing, four report all four as over the limit (got '
        . json_encode(hits($res)) . ')',
        hits($res) === ['4:spec:over-limit', '5:spec:over-limit', '6:spec:over-limit', '7:spec:over-limit']);
    check('scan: and the rule is complete, with no rule problem', $res['unconfigurable'] === [] && $res['status'] === 'complete');

    // A "max":1 rule is the rule without "max".
    $plain = mk(['record_id' => uvf('reg'), 'spec' => uvf('reg', '@UVUNIQUE')], $data)->scanProject(149);
    $one = mk(['record_id' => uvf('reg'), 'spec' => uvf('reg', '@UVUNIQUE={"max":1}')], $data)->scanProject(149);
    check('scan: a "max":1 rule reports what a rule without "max" reports, row for row (got ' . json_encode(hits($one)) . ')',
        json_encode($one['violations']) === json_encode($plain['violations']) && count($one['violations']) === 7
        && strpos(json_encode(hits($one)), 'over-limit') === false);

    // "with": the limit holds per combination.
    $dict = ['record_id' => uvf('reg'), 'site' => uvf('reg'), 'spw' => uvf('reg', '@UVUNIQUE={"with":["site"],"max":2}')];
    $data = rows('spw', ['1' => 'W', '2' => 'W', '3' => 'W', '4' => 'W', '5' => 'W'],
                 ['1' => ['site' => '1'], '2' => ['site' => '1'], '3' => ['site' => '1'], '4' => ['site' => '2'], '5' => ['site' => '2']]);
    check('scan: with "with", three records of site 1 are over a max of 2 and the two of site 2 are not',
        hits(mk($dict, $data)->scanProject(149)) === ['1:spw:over-limit', '2:spw:over-limit', '3:spw:over-limit']);

    // scope "dag": the limit holds per group, and records in no group are one.
    \REDCap::$groups = [11 => 'site_a', 12 => 'site_b'];
    $dict = ['record_id' => uvf('reg'), 'dsp' => uvf('reg', '@UVUNIQUE={"scope":"dag","max":2}')];
    $g = function ($name) { return ['redcap_data_access_group' => $name]; };
    $data = rows('dsp', ['1' => 'D', '2' => 'D', '3' => 'D', '4' => 'D', '5' => 'D', '6' => 'D', '7' => 'D'],
                 ['1' => $g('site_a'), '2' => $g('site_a'), '3' => $g('site_a'), '4' => $g(''), '5' => $g(''),
                  '6' => $g('site_b'), '7' => $g('site_b')]);
    check('scan: under scope dag, three records of site_a are over a max of 2, two in no group and two of site_b are not',
        hits(mk($dict, $data)->scanProject(149)) === ['1:dsp:over-limit', '2:dsp:over-limit', '3:dsp:over-limit']);

    // A scan confined to one group cannot see a duplicate in another group.
    // Scope "event" compares the records of every group in the event, as
    // "project" does in the project, so such a rule is reported as not
    // evaluated, never passed; "dag" stays inside the group. Each branch
    // carries its own scope. Up to 2.4 scope "event" was checked inside the
    // group, and the scan of site_a below reported nothing (review of
    // 2026-10-31).
    $dict = ['record_id' => uvf('reg'),
             'ev' => uvf('reg', '@UVUNIQUE={"scope":"event","max":2}'), 'ev1' => uvf('reg', '@UVUNIQUE={"scope":"event"}'),
             'dv' => uvf('reg', '@UVUNIQUE={"scope":"dag","max":2}'),
             'dvb' => uvf('reg', '@UVUNIQUE={"when":"[record_id]=\'1\'","scope":"dag"} @UVUNIQUE={"when":"[record_id]<>\'1\'","scope":"dag","max":2}'),
             'mix' => uvf('reg', '@UVUNIQUE={"when":"[record_id]=\'1\'","scope":"dag"} @UVUNIQUE={"when":"[record_id]<>\'1\'","scope":"event"}')];
    $data = rows('ev', ['1' => 'E', '2' => 'E', '3' => 'E'],
                 ['1' => $g('site_a') + ['ev1' => 'Q', 'dv' => 'D', 'dvb' => 'B', 'mix' => 'M'],
                  '2' => $g('site_b') + ['ev1' => 'Q', 'dv' => 'D', 'dvb' => 'B', 'mix' => 'M'], '3' => $g('site_b')]);
    $whole = mk($dict, $data)->scanProject(149);
    check('scan: the whole project\'s scan reports the scope event duplicates (got ' . json_encode(hits($whole)) . ')',
        hits($whole) === ['1:ev1:duplicate-value', '1:ev:over-limit', '2:ev1:duplicate-value', '2:ev:over-limit', '2:mix:duplicate-value', '3:ev:over-limit']);
    $part = mk($dict, $data)->scanProject(149, 11);
    $notEvaluated = [];
    foreach ($part['unconfigurable'] as $u) {
        if (strpos((string) ($u['why'] ?? ''), 'confined to one Data Access Group') !== false) {
            foreach ((array) ($u['fields'] ?? []) as $f) $notEvaluated[] = $f . ': ' . (strpos($u['why'], 'every record of an event') !== false ? 'event' : 'project');
        }
    }
    sort($notEvaluated);
    check('scan: a scan of site_a reports the scope event rules, and the one with a scope event branch, as not evaluated (got '
        . json_encode($notEvaluated) . ')', $notEvaluated === ['ev1: event', 'ev: event', 'mix: event']);
    check('scan: ...not the scope dag ones, whose duplicates it can see (got ' . json_encode($part['unconfigurable']) . ')',
        !preg_grep('/^dvb?: /', $notEvaluated));
    $mixWhy = [];
    foreach ($part['unconfigurable'] as $u) {
        if (in_array('mix', (array) ($u['fields'] ?? []), true)) $mixWhy[] = (string) ($u['why'] ?? '');
    }
    check('scan: ...and of the branched rule it names the branch, not the rule, as not evaluated (got ' . json_encode($mixWhy) . ')',
        count($mixWhy) === 1 && strpos($mixWhy[0], 'a branch of this rule') === 0
        && strpos($mixWhy[0], 'the entries that branch applies to were NOT evaluated') !== false);
    // Not evaluated means no finding either, even for the duplicates the
    // group's own records show. A branch under scope dag is still checked:
    // record 1's branch keeps to site_a, where records 2 and 3 hold the value
    // too, and the scope event branch of records 2 and 3 gives no finding.
    $inA = rows('ev', ['1' => 'E', '2' => 'E', '3' => 'E', '4' => 'E'],
                ['1' => $g('site_a') + ['ev1' => 'Q', 'mix' => 'M'], '2' => $g('site_a') + ['ev1' => 'Q', 'mix' => 'M'],
                 '3' => $g('site_a') + ['mix' => 'M'], '4' => $g('site_b')]);
    $partA = mk($dict, $inA)->scanProject(149, 11);
    check('scan: ...and reports no finding for them, though three site_a records share the value, but finds the duplicate of the scope dag branch (got ' . json_encode(hits($partA)) . ')',
        hits($partA) === ['1:mix:duplicate-value']);
    $wholeA = mk($dict, $inA)->scanProject(149);
    check('scan: ...as the whole project\'s scan finds it, beside the ones a group cannot see (got ' . json_encode(hits($wholeA)) . ')',
        in_array('1:mix:duplicate-value', hits($wholeA), true) && in_array('2:mix:duplicate-value', hits($wholeA), true)
        && in_array('3:mix:duplicate-value', hits($wholeA), true));
    // The report's detail: records, or under scope record the entries of
    // one record (AnnotationRules::uniqueDetail, modes.json detailDerive).
    $dRec = \INSPIRE\UniversalValidator\ModeRegistry::derivedDetail('unique', ['uniqueScope' => 'record', 'uniqueMax' => 3]);
    $dProj = \INSPIRE\UniversalValidator\ModeRegistry::derivedDetail('unique', ['uniqueScope' => 'project', 'uniqueMax' => 3]);
    $over = ['type' => 'unique', 'reason' => 'over-limit'];
    check('scan: under scope record the detail speaks of the entries of one record (got '
        . json_encode([$dRec, \INSPIRE\UniversalValidator\MessageCatalog::detail($over, ['detail' => ['uniqueMax' => '3'] + $dRec])]) . ')',
        $dRec === ['uniqueRecordMax' => '3']
        && \INSPIRE\UniversalValidator\MessageCatalog::detail($over, ['detail' => ['uniqueMax' => '3'] + $dRec]) === 'At most 3 entries of one record may hold this value.');
    check('scan: ...and of records under any other scope (got ' . json_encode($dProj) . ')',
        $dProj === [] && \INSPIRE\UniversalValidator\MessageCatalog::detail($over, ['detail' => ['uniqueMax' => '3']]) === 'At most 3 records may hold this value.');
    // The report's label for each reason (modes.json issueLabels).
    check('scan: a value held more often than "max" allows has its own label, a duplicate keeps its own (got '
        . json_encode([\INSPIRE\UniversalValidator\ModeRegistry::issueLabel('unique', 'over-limit'), \INSPIRE\UniversalValidator\ModeRegistry::issueLabel('unique', 'duplicate-value')]) . ')',
        \INSPIRE\UniversalValidator\ModeRegistry::issueLabel('unique', 'over-limit') === 'Value held too often'
        && \INSPIRE\UniversalValidator\ModeRegistry::issueLabel('unique', 'duplicate-value') === 'Duplicate value');
    \REDCap::$groups = [];

    // "also": a record holding the value in the other field counts toward the cap.
    $dict = ['record_id' => uvf('reg'), 'scan_id' => uvf('reg'),
             'typed_id' => uvf('reg', '@UVUNIQUE={"also":["scan_id"],"max":2}')];
    $data = rows('typed_id', ['1' => 'P1', '2' => '', '3' => ''],
                 ['1' => ['scan_id' => ''], '2' => ['scan_id' => 'P1'], '3' => ['scan_id' => 'X']]);
    check('scan: a value in one record\'s field and another\'s "also" field is two records, within a max of 2',
        hits(mk($dict, $data)->scanProject(149)) === []);
    $data['3'][351]['scan_id'] = 'p1';
    check('scan: a third record holding it in the "also" field puts it over, and only the checked value is reported',
        hits(mk($dict, $data)->scanProject(149)) === ['1:typed_id:over-limit']);
    $data['1'][351]['scan_id'] = 'P1';
    $data['3'][351]['scan_id'] = 'X';
    check('scan: a record holding it in both fields counts once',
        hits(mk($dict, $data)->scanProject(149)) === []);

    // Branches with different limits keep separate groups.
    $dict = ['record_id' => uvf('reg'), 'arm' => uvf('reg'),
             'bspec' => uvf('reg', '@UVUNIQUE={"when":"[arm]=\'1\'","max":3} @UVUNIQUE={"when":"[arm]=\'2\'","max":5}')];
    $data = rows('bspec', ['1' => 'S', '2' => 'S', '3' => 'S', '4' => 'S'],
                 ['1' => ['arm' => '1'], '2' => ['arm' => '1'], '3' => ['arm' => '2'], '4' => ['arm' => '2']]);
    $res = mk($dict, $data)->scanProject(149);
    check('scan: four records holding the value are over the max of 3 of the first branch, not the max of 5 of the second (got '
        . json_encode(hits($res)) . ')',
        hits($res) === ['1:bspec:over-limit', '2:bspec:over-limit']);
    check('scan: and each finding names the branch that judged it',
        array_map(function ($v) { return $v['branch'] ?? null; }, $res['violations']) === [0, 0]);

    // ---- 2) the group's shape -----------------------------------------------------------
    $shape = new \ReflectionMethod(UniversalValidator::class, 'uniqueShape');
    $shape->setAccessible(true);
    check('shape: a max of 1 is the JSON of [with, scope, fold] as before',
        $shape->invoke(null, ['site'], 'dag', true, 1) === json_encode([['site'], 'dag', 1])
        && $shape->invoke(null, ['site'], 'dag', true, 1) === '[["site"],"dag",1]');
    check('shape: and so is a call that gives no max', $shape->invoke(null, [], 'project', false) === '[[],"project",0]');
    check('shape: a max above 1 is appended', $shape->invoke(null, [], 'project', true, 40) === '[[],"project",1,40]');
    check('shape: a max of 0 is not', $shape->invoke(null, ['a'], 'event', true, 0) === '[["a"],"event",1]');

    // ---- 3) the durable scan's candidates -----------------------------------------------
    $cands = function ($ann, $rec, array $node, array $more = []) {
        $m = mk(['record_id' => uvf('reg'), 'scan_id' => uvf('reg'), 'spec' => uvf('reg', $ann)] + $more, [$rec => $node]);
        $ctx = $m->durableScanContext(149, ['generation' => null]);
        $dur = $m->durableEvaluateRecord($ctx['plan'], 149, $rec, $node, 1, str_repeat('k', 32), $ctx['plan']['ruleIds']);
        return $dur['candidates'];
    };
    $node = [351 => ['record_id' => '2', 'spec' => 'V-1', 'scan_id' => '']];
    $cPlain = $cands('@UVUNIQUE', '2', $node);
    $cOne = $cands('@UVUNIQUE={"max":1}', '2', $node);
    $cMax = $cands('@UVUNIQUE={"max":3}', '2', $node);
    check('durable: a rule without "max" stores cap 1', count($cPlain) === 1 && $cPlain[0]['cap'] === 1);
    check('durable: a "max":1 rule stores the same candidate: group, rule revision and cap (got ' . json_encode([$cOne, $cPlain]) . ')',
        count($cOne) === 1 && $cOne[0]['group_hmac'] === $cPlain[0]['group_hmac']
        && $cOne[0]['rule_revision'] === $cPlain[0]['rule_revision'] && $cOne[0]['cap'] === 1);
    check('durable: a "max":3 rule stores cap 3 in a group of its own, under another rule revision',
        count($cMax) === 1 && $cMax[0]['cap'] === 3 && $cMax[0]['group_hmac'] !== $cPlain[0]['group_hmac']
        && $cMax[0]['rule_revision'] !== $cPlain[0]['rule_revision']);
    $cAlso = $cands('@UVUNIQUE={"also":["scan_id"],"max":2}', '5', [351 => ['record_id' => '5', 'spec' => '', 'scan_id' => 'P1']]);
    check('durable: a lookup in the "also" field carries the cap of its group (got ' . json_encode($cAlso) . ')',
        count($cAlso) === 1 && $cAlso[0]['lookup'] === 1 && $cAlso[0]['cap'] === 2 && $cAlso[0]['field'] === 'scan_id');
    $cBoth = $cands('@UVUNIQUE={"also":["scan_id"],"max":2}', '6', [351 => ['record_id' => '6', 'spec' => 'P1', 'scan_id' => 'P1']]);
    check('durable: and is in the group of the checked value, where a record holding the value in both fields is filed once (got '
        . json_encode($cBoth) . ')',
        count($cBoth) === 1 && $cBoth[0]['field'] === 'spec' && $cBoth[0]['lookup'] === 0 && $cBoth[0]['cap'] === 2
        && $cBoth[0]['group_hmac'] === $cAlso[0]['group_hmac']);

    // ---- 4) the finalizer ---------------------------------------------------------------
    /**
     * Answers the finalizer's reads from canned rows and records every
     * statement with its parameters: discovery's GROUP BY ($groups), the
     * recount after a drop ($recount), the verify page ($verify) and the emit
     * page ($emit).
     */
    class CapRecordingDb implements \INSPIRE\UniversalValidator\Scan\ScanDb
    {
        public $groups = [];
        public $recount = [];
        public $verify = [];
        public $emit = [];
        public $selects = [];
        public $writes = [];
        public function select($sql, array $params = []) {
            $this->selects[] = [$sql, $params];
            if (strpos($sql, 'SELECT MAX(group_hmac)') !== false) return [[null]];
            if (strpos($sql, 'SELECT group_hmac, COUNT(DISTINCT record_hash)') !== false) return $this->groups;
            if (strpos($sql, 'SELECT COUNT(DISTINCT record_hash)') !== false) return $this->recount;
            $after = isset($params[3]) ? (int) $params[3] : 0;
            $page = strpos($sql, 'version_scanned, host_form') !== false ? $this->verify
                  : (strpos($sql, 'rule_source_id, rule_revision') !== false ? $this->emit : []);
            return array_values(array_filter($page, function ($r) use ($after) { return $r[0] > $after; }));
        }
        public function exec($sql, array $params = []) { $this->writes[] = [$sql, $params]; }
        public function execNoCount($sql, array $params = []) { $this->writes[] = [$sql, $params]; }
        public function affected() { return 1; }
        public function begin() {}
        public function commit() {}
        public function rollback() {}
        /** The statements that contain $needle. */
        public function sqlWith($needle, $writes = true) {
            return array_values(array_filter($writes ? $this->writes : $this->selects, function ($w) use ($needle) {
                return strpos($w[0], $needle) !== false;
            }));
        }
    }
    $key = str_repeat('k', 32);

    // discover: [hmac, records, first candidate, MIN(lookup), MAX(cap)]
    $db = new CapRecordingDb();
    $db->groups = [
        [str_repeat("\1", 32), 3, 11, 0, 3],      // three records, cap 3: within it
        [str_repeat("\2", 32), 4, 21, 0, 3],      // four records, cap 3: over it
        [str_repeat("\3", 32), 2, 31, 0, 1],      // two records, no cap: a duplicate
        [str_repeat("\4", 32), 1, 41, 0, 1],      // one record
        [str_repeat("\5", 32), 5, 51, 1, 2],      // lookups only: never a finding
        [str_repeat("\6", 32), 2, 61, 0, null],   // a cap read back as NULL is 1
        [str_repeat("\7", 32), 2, 71, 0, 0],      // and so is a cap of 0
        [str_repeat("\10", 32), 2, 81, 0],        // a row with no cap column at all
        [str_repeat("\11", 32), 41, 91, 0, 40],   // 41 records, cap 40
    ];
    $fin = new UniqueFinalizer($db, ['pid' => 149, 'hmacKey' => $key]);
    check('discover: every group is written', $fin->discover(1, 100) === 9);
    $groupSql = $db->sqlWith('SELECT group_hmac, COUNT(DISTINCT record_hash)', false);
    check('discover: asks each group for its cap', $groupSql && strpos($groupSql[0][0], 'MAX(cap)') !== false);
    $ins = $db->sqlWith('INSERT INTO uv_unique_group');
    $phases = [];
    $counts = [];
    if ($ins) for ($i = 3; $i < count($ins[0][1]); $i += 5) { $phases[] = $ins[0][1][$i]; $counts[] = $ins[0][1][$i + 1]; }
    check('discover: a group is verified only when it has more records than its cap (got ' . json_encode($phases) . ')',
        $phases === [UniqueFinalizer::G_SINGLETON, UniqueFinalizer::G_NEW, UniqueFinalizer::G_NEW, UniqueFinalizer::G_SINGLETON,
                     UniqueFinalizer::G_SINGLETON, UniqueFinalizer::G_NEW, UniqueFinalizer::G_NEW, UniqueFinalizer::G_NEW,
                     UniqueFinalizer::G_NEW]);
    check('discover: each group keeps its count of records', $counts === [3, 4, 2, 1, 5, 2, 2, 2, 41]);

    // emit: candidate_id, record_hash, record, event, instance, form, field, rule, revision, branch, cap
    $rev = str_repeat('a', 64);
    $db = new CapRecordingDb();
    $h = str_repeat("\5", 32);
    $db->emit = [
        [11, $h, '9', 351, 1, 'reg', 'spec', 'annotation:spec', $rev, null, 40],
        [12, $h, '8', 351, 1, 'reg', 'spec', 'annotation:spec', $rev, 2, 3],
        [13, $h, '7', 351, 1, 'reg', 'spec', 'annotation:spec', $rev, null, 1],
        [14, $h, '6', 351, 1, 'reg', 'spec', 'annotation:spec', $rev, 1, null],
        [15, $h, '5', 351, 1, 'reg', 'spec', 'annotation:spec', $rev, null],
    ];
    $fin = new UniqueFinalizer($db, ['pid' => 149, 'hmacKey' => $key, 'seq' => 1]);
    $g = ['group_id' => 5, 'group_hmac' => str_repeat("\3", 32), 'candidate_epoch' => 2, 'emit_cursor' => 0];
    $r = $fin->emit(1, $g, 100);
    $emitSql = $db->sqlWith('rule_source_id, rule_revision', false);
    check('emit: the page reads each candidate\'s branch and cap', $emitSql && strpos($emitSql[0][0], 'branch, cap') !== false);
    $finding = $db->sqlWith('INSERT INTO uv_finding');
    $rowsOut = [];
    if ($finding) foreach (array_chunk($finding[0][1], 19) as $row) $rowsOut[] = [$row[5], $row[14], $row[15]];
    $bits = function ($reason, $branch) { return ReasonCode::bits(ReasonCode::split($reason), $branch); };
    check('emit: five findings written', $r['emitted'] === 5 && count($rowsOut) === 5);
    check('emit: a candidate of cap 40 is over the limit, with no branch (got ' . json_encode($rowsOut) . ')',
        ($rowsOut[0] ?? null) === ['9', 'over-limit', $bits('over-limit', null)] && $rowsOut[0][2] === 0);
    check('emit: a candidate of cap 3 is over the limit, its branch kept in the bits',
        ($rowsOut[1] ?? null) === ['8', 'over-limit', $bits('over-limit', 2)] && $rowsOut[1][2] === 3);
    check('emit: cap 1, a NULL cap and a row without the column are duplicates as before',
        ($rowsOut[2] ?? null) === ['7', 'duplicate-value', 0] && ($rowsOut[3] ?? null) === ['6', 'duplicate-value', $bits('duplicate-value', 1)]
        && ($rowsOut[4] ?? null) === ['5', 'duplicate-value', 0]);
    check('emit: the reasons are the ones the live check and the audit write',
        UniqueFinalizer::REASON_OVER === 'over-limit' && UniqueFinalizer::REASON === 'duplicate-value');

    // dropCandidates: a record left the run's group; the group is counted again, cap included.
    $drop = function (array $recount) use ($key) {
        $db = new CapRecordingDb();
        $db->verify = [[41, '9', 351, 1, 'spec', 'v1', 'reg', 'H-9'], [42, '8', 351, 1, 'spec', 'v1', 'reg', 'H-8']];
        $db->recount = [$recount];
        $fin = new UniqueFinalizer($db, ['pid' => 149, 'hmacKey' => $key,
            'departed' => function (array $hashes) { return ['H-9' => true]; }]);
        $g = ['group_id' => 6, 'group_hmac' => str_repeat("\4", 32), 'candidate_epoch' => 1, 'verify_cursor' => 0,
              'representative' => null, 'emit_cursor' => 0];
        $r = $fin->verify(1, $g, 100);
        $upd = $db->sqlWith('SET verify_cursor = 0, emit_cursor = 0');
        $rc = $db->sqlWith('SELECT COUNT(DISTINCT record_hash), MIN(lookup)', false);
        return ['dropped' => $r['dropped'] ?? null, 'phase' => $upd ? $upd[0][1][0] : null, 'records' => $upd ? $upd[0][1][1] : null,
                'sql' => $rc ? $rc[0][0] : '', 'deleted' => $db->sqlWith('DELETE FROM uv_unique_candidate')];
    };
    $d = $drop([3, 0, 3]);
    check('drop: the record that left is deleted and the group counted again with its cap (got ' . json_encode($d['phase']) . ')',
        $d['dropped'] === 1 && count($d['deleted']) === 1 && $d['deleted'][0][1] === [149, 41] && strpos($d['sql'], 'MAX(cap)') !== false);
    check('drop: three records left within a cap of 3 settle the group',
        $d['phase'] === UniqueFinalizer::G_SINGLETON && $d['records'] === 3);
    $d = $drop([4, 0, 3]);
    check('drop: four records over a cap of 3 are verified again', $d['phase'] === UniqueFinalizer::G_NEW && $d['records'] === 4);
    $d = $drop([2, 0, 1]);
    check('drop: two records with no cap are a duplicate as before', $d['phase'] === UniqueFinalizer::G_NEW);
    $d = $drop([2, 0, null]);
    check('drop: a NULL cap is 1', $d['phase'] === UniqueFinalizer::G_NEW);
    $d = $drop([3, 1, 2]);
    check('drop: lookups only settle the group whatever the cap', $d['phase'] === UniqueFinalizer::G_SINGLETON);

    // ---- 5) the store -------------------------------------------------------------------
    $db = new CapRecordingDb();
    $store = new SqlScanStore($db);
    $insert = new \ReflectionMethod($store, 'insertCandidate');
    $insert->setAccessible(true);
    $cand = ['project_id' => 149, 'generation_id' => 1, 'rule_source_id' => 'annotation:spec', 'rule_revision' => $rev,
             'group_hmac' => str_repeat("\1", 32), 'scope_key' => 'project', 'record_hash' => str_repeat("\5", 32),
             'record_id_bin' => '1', 'event_id' => 351, 'instance' => 1, 'host_form' => 'reg', 'field' => 'spec'];
    foreach ([[3, 3], ['7', 7], [0, 1], [-4, 1], [70000, 65535], [10000, 10000]] as $case) {
        $insert->invoke($store, $cand + ['cap' => $case[0]]);
    }
    $caps = array_map(function ($w) { return end($w[1]); }, $db->writes);
    check('store: the cap is written last, at least 1 and within SMALLINT UNSIGNED (got ' . json_encode($caps) . ')',
        $caps === [3, 7, 1, 1, 65535, 10000]);
    check('store: a retried candidate takes the cap it is written with',
        strpos($db->writes[0][0], 'cap = VALUES(cap)') !== false && strpos($db->writes[0][0], 'lookup, branch, cap)') !== false);

    echo "unique_max_scan_php: $n checks, $fail failure(s)\n";
    exit($fail ? 1 : 0);
}
