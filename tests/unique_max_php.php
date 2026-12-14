<?php
/**
 * unique_max_php.php — @UVUNIQUE "max": up to max records may share a value.
 *
 * The parser takes "max" as a whole number from 1 to 10000 and drops
 * "max":1, so such a rule is the rule without it, byte for byte. "{max}" in a
 * message is filled in, in every language. A settings row takes the number
 * from its "unique-max" box: blank and 1 are no limit, anything that is not a
 * whole number is refused.
 *
 * The live check and the save audit count the OTHER records that hold the
 * value, up to max (UniversalValidator::countHolders), and never name one.
 * Live, the answer is used or free, never the max (the page has every
 * branch's max), or "could not check" with the reason for signed-in staff
 * only, and staff only about a field of the form they have open. The branch
 * is chosen as the page chose it: each condition folded as the page folds
 * it (Logic::fold, SEC-005), and only then the values the page sent, so a
 * sent value is never tried against a saved field the caller cannot read.
 * A failed read is a failed read, never "another Data Access Group", and a
 * saved Missing Data Code is not read for. The audit logs "over-limit" with the
 * max. A max above unique-max-live-limit, unique-max-table-limit records
 * confirmed short of max, a record a group user's reads leave out that a
 * "with" rule cannot judge while the records they can read leave room, or a
 * read that failed gives no count, and the audit logs a rule problem
 * instead. Without an index the data table names the records, Missing Data
 * Codes dropped, narrowed to the stratum (among at most 10 times the table
 * limit), and they are confirmed in chunks that double.
 *
 * Every check runs three times, as tests/unique_scope_php.php runs them: with
 * the data table, in a second process without it (no count can be made
 * there, so the answer is "could not check"), and in a third through a fake
 * value index that pages its records in byte order
 * (tests/support/fake_lookup_index.php), where the page sizes and the
 * getData reads are checked as well.
 *
 * Record scope ("scope":"record") is covered by
 * tests/temporal_integration_php.php, the scan by
 * tests/unique_max_scan_php.php and the page by tests/unique_dom_js.cjs.
 *
 * Run:  php tests/unique_max_php.php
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
        public $subSettings = [];
        public $projectIdReturn = null;
        public function getSubSettings($k, $pid = null) { return isset($this->subSettings[$k]) ? $this->subSettings[$k] : []; }
        public function getProjectSetting($k, $pid = null) {
            $e = ($pid !== null && $pid !== '') ? $pid : $this->projectIdReturn;
            if (!$e) return null;
            return isset($this->projectSettings[$k]) ? $this->projectSettings[$k] : null;
        }
        public function getSystemSetting($k) { return isset($this->systemSettings[$k]) ? $this->systemSettings[$k] : null; }
        public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
        public function getProjectId() { return $this->projectIdReturn; }
        /** The projects the module is on in (the lookup index cron's lap); throws when given 'throw'. */
        public $enabledProjects = [];
        public function getProjectsWithModuleEnabled() {
            if ($this->enabledProjects === 'throw') throw new \RuntimeException('projects unreadable');
            return $this->enabledProjects;
        }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return count($this->logCalls); }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
        public static $rateBuckets = [];
        public $lastInsertId = 0;
        public function query($sql, $params = []) {
            // The data table (Scan\FieldValues), unless this run leaves it out.
            if (strpos($sql, 'SELECT data_table FROM redcap_projects') !== false) {
                return empty($GLOBALS['__NO_TABLE']) ? [['redcap_data']] : [];
            }
            // The rows of records REDCap did not hand back (FieldValues::rowsOf),
            // which UniversalValidator::beyondReachNodes builds into records.
            // __FAIL_AMONG fails these reads as it fails the ones below.
            if (strpos($sql, 'SELECT record, event_id, field_name, `value`, instance FROM redcap_data') !== false) {
                if (!empty($GLOBALS['__NO_TABLE'])) return false;
                if (!empty($GLOBALS['__FAIL_AMONG']) && in_array($GLOBALS['__FAIL_AMONG'], $params, true)
                        && (!isset($GLOBALS['__FAIL_LEFT']) || $GLOBALS['__FAIL_LEFT']-- > 0)) return false;
                $GLOBALS['__RAW_READS'][] = $sql;
                return \REDCap::rawRows($sql, $params);
            }
            // The named records' rows (FieldValues::recordsAmong, after the
            // lookup index named them in the --index run).
            if (strpos($sql, 'FROM redcap_data WHERE project_id = ? AND record IN (') !== false) {
                if (!empty($GLOBALS['__NO_TABLE'])) return false;
                // A read of the named records' rows of this field fails.
                // __FAIL_LEFT, when set, is how many such reads fail before
                // they work again.
                if (!empty($GLOBALS['__FAIL_AMONG']) && in_array($GLOBALS['__FAIL_AMONG'], $params, true)
                        && (!isset($GLOBALS['__FAIL_LEFT']) || $GLOBALS['__FAIL_LEFT']-- > 0)) return false;
                $GLOBALS['__AMONG_READS'][] = $sql;
                return \uv_among_rows($sql, $params);
            }
            // How many rows a field has, counted as far as a limit
            // (FieldValues::moreRowsThan): __FIELD_ROWS, or none.
            if (strpos($sql, 'SELECT COUNT(*) FROM (SELECT 1 FROM redcap_data WHERE project_id = ? AND field_name = ?') !== false) {
                $GLOBALS['__COUNT_READS'][] = $sql;
                if (!empty($GLOBALS['__NO_TABLE'])) return false;
                return [[isset($GLOBALS['__FIELD_ROWS']) ? (int) $GLOBALS['__FIELD_ROWS'] : 0]];
            }
            if (strpos($sql, 'FROM redcap_data WHERE project_id = ? AND field_name = ?') !== false) {
                $GLOBALS['__TABLE_READS'][] = $sql;
                return \REDCap::tableRows($sql, $params);
            }
            if (strpos($sql, 'SELECT LAST_INSERT_ID()') !== false) return [[$this->lastInsertId]];
            if (strpos($sql, 'SELECT ROW_COUNT()') !== false) return [[1]];
            if (strpos($sql, 'uv_rate_bucket') !== false && strpos(ltrim($sql), 'INSERT') === 0) {
                $k = (int) $params[0] . '|' . (int) $params[1];
                self::$rateBuckets[$k] = isset(self::$rateBuckets[$k]) ? self::$rateBuckets[$k] + 1 : 1;
                $this->lastInsertId = self::$rateBuckets[$k];
            }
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
    ini_set('session.use_cookies', '0');
    ini_set('session.use_only_cookies', '0');
    ini_set('session.cache_limiter', '');
    ini_set('session.save_path', sys_get_temp_dir());

    class REDCap {
        public static $data = [];
        public static $dictionary = [];
        public static $rights = [];
        public static $groups = [];          // group_id => unique name
        public static $calls = ['full' => 0, 'filtered' => 0, 'record' => 0];
        public static $events = [351 => 'enrolment_arm_1'];
        public static $mappings = null;
        public static $longitudinal = false;
        public static $repeating = null;     // getRepeatingFormsEvents answer, or null (not offered)
        public static $recordReads = [];     // the records list of each getData that named records
        public static $failRecordReads = false;  // true: a getData that names records answers false
        /** The data table's rows of $data: (record, field, value), non-blank values only, as REDCap stores them. */
        public static function tableRows($sql, array $params) {
            $event = strpos($sql, 'AND event_id = ?') !== false ? (int) array_pop($params) : null;
            array_shift($params);
            $fields = array_flip($params);
            $out = [];
            $put = function ($rec, $row) use (&$out, $fields) {
                foreach ((array) $row as $f => $v) {
                    if (isset($fields[$f]) && !is_array($v) && (string) $v !== '') $out[] = [(string) $rec, $f, (string) $v];
                }
            };
            // A record's group is its __GROUPID__ row: the group's id.
            $idOf = array_flip(array_map('strval', self::$groups));
            foreach (self::$data as $rec => $node) {
                $group = '';
                foreach ($node as $ek => $row) {
                    if ($ek !== 'repeat_instances') {
                        if ($event === null || (int) $ek === $event) $put($rec, $row);
                        if (is_array($row) && !empty($row['redcap_data_access_group'])) $group = (string) $row['redcap_data_access_group'];
                        continue;
                    }
                    foreach ((array) $row as $evt => $byInstr) {
                        if ($event !== null && (int) $evt !== $event) continue;
                        foreach ((array) $byInstr as $byInst) foreach ((array) $byInst as $irow) $put($rec, $irow);
                    }
                }
                if (isset($fields['__GROUPID__']) && $group !== '' && isset($idOf[$group])) {
                    $out[] = [(string) $rec, '__GROUPID__', (string) $idOf[$group]];
                }
            }
            return $out;
        }
        /**
         * The data table's rows of the named records and fields, as
         * FieldValues::rowsOf reads them: [record, event_id, field_name,
         * value, instance], instance NULL for the first. Records are matched
         * as the table's collation matches them (letter case ignored). A
         * record's group is its __GROUPID__ row: the group's id.
         */
        public static function rawRows($sql, array $params) {
            preg_match('/record IN \(([?, ]*)\) AND field_name IN \(([?, ]*)\)/', $sql, $m);
            $nr = substr_count($m[1], '?');
            $nf = substr_count($m[2], '?');
            $want = array_flip(array_map('strtolower', array_map('strval', array_slice($params, 1, $nr))));
            $fields = array_flip(array_slice($params, 1 + $nr, $nf));
            $event = strpos($sql, 'AND event_id = ?') !== false ? (int) $params[count($params) - 1] : null;
            $idOf = array_flip(array_map('strval', self::$groups));
            $out = [];
            $put = function ($rec, $evt, $row, $inst) use (&$out, $fields, $event) {
                if ($event !== null && (int) $evt !== $event) return;
                foreach ((array) $row as $f => $v) {
                    if (isset($fields[$f]) && !is_array($v) && (string) $v !== '') $out[] = [(string) $rec, (string) $evt, $f, (string) $v, $inst];
                }
            };
            foreach (self::$data as $rec => $node) {
                if (!isset($want[strtolower((string) $rec)])) continue;
                // A record getData leaves out whoever asks went between the
                // reads: deleted, its rows are gone too.
                if (in_array((string) $rec, self::$hide, true)) continue;
                $group = '';
                foreach ($node as $ek => $row) {
                    if ($ek !== 'repeat_instances') {
                        $put($rec, $ek, $row, null);
                        if (is_array($row) && !empty($row['redcap_data_access_group'])) $group = (string) $row['redcap_data_access_group'];
                        continue;
                    }
                    foreach ((array) $row as $evt => $byInstr) {
                        foreach ((array) $byInstr as $byInst) {
                            foreach ((array) $byInst as $inst => $irow) $put($rec, $evt, $irow, (int) $inst === 1 ? null : (int) $inst);
                        }
                    }
                }
                if (isset($fields['__GROUPID__']) && $event === null && $group !== '' && isset($idOf[$group])) {
                    $out[] = [(string) $rec, '351', '__GROUPID__', (string) $idOf[$group], null];
                }
            }
            return $out;
        }
        /** Confine getData to group $id's records, as REDCap does for a user in that group; null: every record. */
        public static $confineTo = null;
        /** Records getData leaves out whoever asks, as if they went between the table read and getData. */
        public static $hide = [];
        /** Records getData leaves out while their rows stay: another group's that joined the caller's group after getData read, or records REDCap does not hand back for another reason. */
        public static $lateJoin = [];
        public static function getData($p) {
            $filtered = isset($p['filterLogic']) && $p['filterLogic'] !== '';
            if ($filtered) self::$calls['filtered']++;
            elseif (!empty($p['records'])) self::$calls['record']++;
            else self::$calls['full']++;
            if (!empty($p['records'])) self::$recordReads[] = array_map('strval', $p['records']);
            if ($filtered) throw new \RuntimeException('this mock reads no filterLogic');
            if (self::$failRecordReads && !empty($p['records'])) return false;
            $out = [];
            $only = self::$confineTo === null ? null : (isset(self::$groups[self::$confineTo]) ? self::$groups[self::$confineTo] : '?');
            foreach (self::$data as $rec => $node) {
                if (!empty($p['records']) && !in_array((string) $rec, array_map('strval', $p['records']), true)) continue;
                if (in_array((string) $rec, self::$hide, true)) continue;
                if (in_array((string) $rec, self::$lateJoin, true)) continue;
                if ($only !== null) {
                    $g = '';
                    foreach ($node as $ek => $row) {
                        if ($ek !== 'repeat_instances' && is_array($row) && !empty($row['redcap_data_access_group'])) $g = (string) $row['redcap_data_access_group'];
                    }
                    if ($g !== $only) continue;
                }
                if (!empty($p['events'])) {
                    // The events asked for, their repeat instances included.
                    $evs = array_flip(array_map('intval', $p['events']));
                    $node = array_intersect_key($node, $evs + ['repeat_instances' => 1]);
                    if (isset($node['repeat_instances'])) {
                        $node['repeat_instances'] = array_intersect_key((array) $node['repeat_instances'], $evs);
                        if (!$node['repeat_instances']) unset($node['repeat_instances']);
                    }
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
        public static function getInstrumentEventMappings($pid = null) { return self::$mappings; }
        public static function isLongitudinal() { return self::$longitudinal; }
        public static function getRepeatingFormsEvents($pid = null) { return self::$repeating; }
        public static function getUserRights($u = null) { return self::$rights; }
        public static function getGroupNames($unique = false, $g = null) {
            if ($g === null) return self::$groups;
            return isset(self::$groups[(int) $g]) ? self::$groups[(int) $g] : '';
        }
        public static function getRecordIdField() { return 'record_id'; }
    }
    class Project {
        /** The project's Missing Data Codes, as Project Setup stores them. */
        public static $codes = '';
        public $project = ['missing_data_codes' => ''];
        public $forms = [];
        public $surveys = [];
        public function __construct($pid) {
            $this->project['missing_data_codes'] = self::$codes;
            // __BY_SECTION: reg is a survey shown one section per page.
            if (!empty($GLOBALS['__BY_SECTION'])) {
                $this->forms['reg'] = ['survey_id' => 7];
                $this->surveys[7] = ['form_name' => 'reg', 'question_by_section' => 1];
            }
        }
    }

    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';
    require_once __DIR__ . '/support/fake_lookup_index.php';
    require_once __DIR__ . '/support/ArrayScanStore.php';

    use INSPIRE\UniversalValidator\AnnotationRules;
    use INSPIRE\UniversalValidator\UniversalValidator;

    $n = 0; $fail = 0;
    // Every check runs three times: with the data table, in a second process
    // without it, and in a third through the fake value index.
    $TABLE = !in_array('--no-table', isset($argv) ? $argv : [], true);
    $INDEX = in_array('--index', isset($argv) ? $argv : [], true);
    $GLOBALS['__NO_TABLE'] = !$TABLE;
    $FAKE = null;   // the fake value index of the last mk(), in the --index run
    function check($label, $cond) {
        global $n, $fail, $TABLE, $INDEX; $n++;
        if (!$cond) { $fail++; fwrite(STDERR, 'FAIL' . ($TABLE ? ($INDEX ? ' (lookup index)' : '') : ' (no data table)') . ": $label\n"); }
    }
    function uvf($form, $ann = '') {
        return ['field_type' => 'text', 'form_name' => $form, 'field_annotation' => $ann,
                'text_validation_type_or_show_slider_number' => '', 'identifier' => '',
                'select_choices_or_calculations' => ''];
    }
    function logged($m, $type) {
        return array_values(array_map(function ($c) { return $c[1]; },
            array_filter($m->logCalls, function ($c) use ($type) { return $c[0] === $type; })));
    }
    function mk(array $data, $user = 'nurse') {
        $GLOBALS['__TEST_USER'] = $user;
        \REDCap::$data = $data;
        \REDCap::$calls = ['full' => 0, 'filtered' => 0, 'record' => 0];
        \REDCap::$recordReads = [];
        \REDCap::$confineTo = null;
        \REDCap::$hide = [];
        \REDCap::$lateJoin = [];
        $GLOBALS['__FAIL_AMONG'] = null;
        unset($GLOBALS['__FAIL_LEFT']);
        $GLOBALS['__TABLE_READS'] = [];
        $GLOBALS['__AMONG_READS'] = [];
        $GLOBALS['__COUNT_READS'] = [];
        $GLOBALS['__RAW_READS'] = [];
        unset($GLOBALS['__FIELD_ROWS']);
        \ExternalModules\AbstractExternalModule::$rateBuckets = [];
        $m = new UniversalValidator();
        $GLOBALS['FAKE'] = $GLOBALS['INDEX'] ? uv_use_fake_index($m) : null;
        $m->projectSettings = ['log-values' => 'raw'];
        $m->projectIdReturn = 149;
        return $m;
    }
    /** The live check of a signed-in user; $extra joins the payload (newRecord, cond). */
    function ask($m, $field, array $values, $record, $user = 'nurse', $group = null, array $extra = [], $event = 351, $form = 'reg') {
        $GLOBALS['__TEST_USER'] = $user;
        return $m->redcap_module_ajax('unique-check', ['field' => $field, 'values' => $values] + $extra,
            149, $record, $form, $event, 1, null, null, null, '', '', $user, $group);
    }
    /** The live check from a survey page: a survey hash, and a user only when a staff session is open too. */
    function surveyAsk($m, $field, array $values, $record, $user = null) {
        $GLOBALS['__TEST_USER'] = $user;
        return $m->redcap_module_ajax('unique-check', ['field' => $field, 'values' => $values],
            149, $record, 'reg', 351, 1, 'sv-hash', null, null, '', '', $user, null);
    }
    /** A live answer in one word: used, free, unknown, or the error. */
    function verdict($r) {
        if (!is_array($r)) return 'not an answer';
        if (isset($r['error'])) return 'error: ' . $r['error'];
        if (!empty($r['unknown'])) return 'unknown';
        if (array_key_exists('used', $r)) return $r['used'] === true ? 'used' : ($r['used'] === false ? 'free' : 'not a boolean');
        return 'not an answer';
    }
    /** What a count answers here: without the data table no count can be made, and the answer is "could not check". */
    function want($word) { return $GLOBALS['TABLE'] ? $word : 'unknown'; }
    /** The reason staff are given when no count could be made (UniversalValidator::holderProblem). */
    const WHY_LIMIT  = 'this limit is higher than the module counts while you type; the Validation scan checks it';
    /** The same in the save audit's log. */
    const WHY_LIMIT_SAVE = 'this limit is higher than the module counts when a record is saved; the Validation scan checks it';
    const WHY_MANY   = 'the saved values could not be counted here; the Validation scan checks them';
    /** What staff are told when findCollision could not settle a lookup (a rule without "max"). */
    const WHY_UNCOMPARED = 'the saved values could not be compared just now';
    const WHY_UNREAD = 'the saved values could not be counted just now';
    const AUDIT_WHY  = 'the records sharing the value were not counted: ';
    function rulesOf($m) { return (function () { return $this->getRules(149); })->call($m); }
    function ruleFor($m, $field) {
        foreach (rulesOf($m) as $r) {
            if (in_array($field, isset($r['fields']) ? $r['fields'] : [], true)) return $r;
        }
        return null;
    }
    function pageOf($m, $record) {
        ob_start();
        $m->redcap_data_entry_form_top(149, $record, 'reg', 351, null, 1);
        $html = ob_get_clean();
        preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm);
        return json_decode(isset($mm[1]) ? $mm[1] : 'null', true);
    }
    function pageRule($cfg, $field) {
        foreach ((is_array($cfg) && isset($cfg['rules'])) ? $cfg['rules'] : [] as $r) {
            if (($r['type'] ?? '') === 'unique' && in_array($field, isset($r['fields']) ? $r['fields'] : [], true)) return $r;
        }
        return null;
    }
    /** One record per value: record id => [351 => [record_id, $field => value] + $more[record id]]. */
    function rows($field, array $byRecord, array $more = []) {
        $out = [];
        foreach ($byRecord as $rec => $v) {
            $out[(string) $rec] = [351 => ['record_id' => (string) $rec, $field => $v] + (isset($more[$rec]) ? $more[$rec] : [])];
        }
        return $out;
    }

    \REDCap::$rights = ['nurse' => ['forms' => ['reg' => '1']], 'coord' => ['forms' => ['reg' => '1']],
                        'alice' => ['forms' => ['reg' => '1'], 'group_id' => 11]];

    // ---- 1) the parser ----------------------------------------------------------------
    $tag = function ($ann) {
        $f = AnnotationRules::parseAllTags($ann);
        return (is_array($f) && count($f) === 1) ? $f[0] : $f;
    };
    check('parse: "max":1 is dropped, so the rule is the bare rule byte for byte',
        serialize($tag('@UVUNIQUE={"max":1}')) === serialize($tag('@UVUNIQUE')) && $tag('@UVUNIQUE') === ['type' => 'unique']);
    check('parse: and so is it beside other options',
        serialize($tag('@UVUNIQUE={"with":["site"],"scope":"dag","message":"Taken","max":1}'))
        === serialize($tag('@UVUNIQUE={"with":["site"],"scope":"dag","message":"Taken"}')));
    $f = $tag('@UVUNIQUE={"max":1,"message":"Up to {max}"}');
    check('parse: under "max":1 a "{max}" in the message reads 1, as in a rule without "max" (got ' . json_encode($f) . ')',
        $f === $tag('@UVUNIQUE={"message":"Up to {max}"}') && ($f['message'] ?? null) === 'Up to 1');
    $f = $tag('@UVUNIQUE={"max":2}');
    check('parse: "max":2 sets uniqueMax as a whole number', !isset($f['error']) && ($f['uniqueMax'] ?? null) === 2);
    $f = $tag('@UVUNIQUE={"max":10000}');
    check('parse: 10000 is the highest "max"', !isset($f['error']) && ($f['uniqueMax'] ?? null) === AnnotationRules::MAX_UNIQUE_MAX
        && AnnotationRules::MAX_UNIQUE_MAX === 10000);
    foreach (['0', '-3', '10001', '"3"', '2.5', '3.0', '1e2', 'true', 'null', '[3]', '{"n":3}'] as $bad) {
        $f = $tag('@UVUNIQUE={"max":' . $bad . '}');
        check('parse: "max":' . $bad . ' is refused (got ' . json_encode($f) . ')',
            isset($f['error']) && strpos($f['error'], '"max" must be a whole number from 1 to 10000') !== false);
    }
    $f = $tag('@UVUNIQUE={"max":40,"with":["site"],"message":"All {max} places at this site are taken; {max} is the limit."}');
    check('parse: every "{max}" in the message is filled in (got ' . json_encode($f) . ')',
        ($f['message'] ?? null) === 'All 40 places at this site are taken; 40 is the limit.' && ($f['uniqueMax'] ?? null) === 40);
    $f = $tag('@UVUNIQUE={"max":3,"message":{"default":"Only {max} may share it","fr":"Seulement {max}","pt-BR":"Apenas {max} ({max})"}}');
    check('parse: and in every language of a message map (got ' . json_encode($f) . ')',
        ($f['message'] ?? null) === 'Only 3 may share it'
        && ($f['i18n']['message'] ?? null) === ['fr' => 'Seulement 3', 'pt-br' => 'Apenas 3 (3)']);
    check('checkFragment: uniqueMax must be a whole number from 2 to 10000 (1 never reaches it)',
        AnnotationRules::checkFragment(['type' => 'unique', 'uniqueMax' => 2]) === []
        && AnnotationRules::checkFragment(['type' => 'unique', 'uniqueMax' => 10000]) === []
        && AnnotationRules::checkFragment(['type' => 'unique', 'uniqueMax' => 1]) !== []
        && AnnotationRules::checkFragment(['type' => 'unique', 'uniqueMax' => 0]) !== []
        && AnnotationRules::checkFragment(['type' => 'unique', 'uniqueMax' => 10001]) !== []
        && AnnotationRules::checkFragment(['type' => 'unique', 'uniqueMax' => '5']) !== []
        && AnnotationRules::checkFragment(['type' => 'unique', 'uniqueMax' => 2.0]) !== []);
    $r = ['type' => 'unique', 'uniqueMax' => 'abc', 'message' => 'Up to {max}'];
    AnnotationRules::fillUniqueMax($r);
    check('fillUniqueMax: a "max" that is not a whole number fills nothing in', $r['message'] === 'Up to {max}');
    $r = ['type' => 'unique', 'message' => 'Up to {max}', 'i18n' => ['message' => ['fr' => 'Au plus {max}']]];
    AnnotationRules::fillUniqueMax($r);
    check('fillUniqueMax: a unique rule with no "max" reads 1, in every language (got ' . json_encode($r) . ')',
        $r['message'] === 'Up to 1' && $r['i18n']['message']['fr'] === 'Au plus 1');
    $r = ['type' => 'required', 'message' => 'Up to {max}'];
    AnnotationRules::fillUniqueMax($r);
    check('fillUniqueMax: a rule of another kind keeps its text', $r['message'] === 'Up to {max}');

    // Two tags, two branches, two limits.
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'arm' => uvf('reg'),
        'bspec' => uvf('reg', '@UVUNIQUE={"when":"[arm]=\'1\'","max":2} @UVUNIQUE={"when":"[arm]=\'2\'","max":5}')];
    $BR = rows('bspec', ['1' => 'S', '2' => 'S', '3' => 'S', '4' => 'S'],
               ['1' => ['arm' => '1'], '2' => ['arm' => '1'], '3' => ['arm' => '2'], '4' => ['arm' => '2']]);
    $rule = ruleFor(mk($BR), 'bspec');
    check('branches: each branch keeps its own "max" (got ' . json_encode($rule) . ')',
        is_array($rule) && empty($rule['configError']) && isset($rule['branches'])
        && array_map(function ($b) { return $b['uniqueMax'] ?? null; }, $rule['branches']) === [2, 5]);
    $pr = pageRule(pageOf(mk($BR), '1'), 'bspec');
    check('branches: and the page gets both',
        is_array($pr) && isset($pr['branches']) && array_map(function ($b) { return $b['uniqueMax'] ?? null; }, $pr['branches']) === [2, 5]);
    $r = ask(mk($BR), 'bspec', ['bspec' => 'S'], '1', 'nurse', null, ['cond' => ['arm' => '1']]);
    check('branches: in the branch of max 2, three other records holding the value fill it (got ' . json_encode($r) . ')',
        verdict($r) === want('used') && !array_key_exists('max', $r));
    $r = ask(mk($BR), 'bspec', ['bspec' => 'S'], '3', 'nurse', null, ['cond' => ['arm' => '2']]);
    check('branches: in the branch of max 5 the same three leave room (got ' . json_encode($r) . ')',
        verdict($r) === want('free') && !array_key_exists('max', $r));

    // The answer can tell which branch the saved values chose: branches
    // differ in what they search, how they count and whom they answer. So a
    // user who cannot read the form of the field that chooses, and a survey
    // without it on its instrument, get no answer, as their page gets no
    // branch (ASSERT-2). A field the project shares is told to both.
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'arm' => uvf('reg'), 'secret_arm' => uvf('secret'),
        'btop' => uvf('reg', '@UVUNIQUE={"when":"[arm]=\'1\'","max":2,"surveys":true} @UVUNIQUE={"when":"[arm]=\'2\'","max":600,"surveys":true}'),
        'bsec' => uvf('reg', '@UVUNIQUE={"when":"[secret_arm]=\'1\'","max":2} @UVUNIQUE={"when":"[secret_arm]=\'2\'"}'),
        'bsv' => uvf('reg', '@UVUNIQUE={"when":"[secret_arm]=\'1\'","max":2,"surveys":true} @UVUNIQUE={"when":"[secret_arm]=\'2\'","surveys":true}')];
    $BT = rows('btop', ['1' => 'S', '2' => 'S', '3' => 'S'],
               ['1' => ['arm' => '1', 'bsec' => 'S', 'bsv' => 'S', 'secret_arm' => '1'], '2' => ['arm' => '1', 'bsec' => 'S', 'bsv' => 'S', 'secret_arm' => '1'],
                '3' => ['arm' => '2', 'bsec' => 'S', 'bsv' => 'S', 'secret_arm' => '2']]);
    $r = ask(mk($BT), 'btop', ['btop' => 'S'], '1', 'nurse', null, ['cond' => ['arm' => '1']]);
    check('branches: the branch of max 2 is counted beside a branch whose max is left to the scan (got ' . json_encode($r) . ')',
        verdict($r) === want('used'));
    $r1 = surveyAsk(mk($BT), 'btop', ['btop' => 'S'], '1');
    $r3 = surveyAsk(mk($BT), 'btop', ['btop' => 'S'], '3');
    check('branches: a survey whose branch rests on a field of its own form is answered in each branch (got ' . json_encode([$r1, $r3]) . ')',
        verdict($r1) === want('used') && $r3 === ['unknown' => true, 'record' => null]);
    $sharing = function () use ($BT) { $m = mk($BT); $m->projectSettings['shared-reference-fields'] = 'secret_arm'; return $m; };
    $whens = function ($m, $record, $field) {
        $pr = pageRule(pageOf($m, $record), $field);
        return array_map(function ($b) { return $b['whenAst'] ?? null; }, isset($pr['branches']) ? $pr['branches'] : []);
    };
    check('branches: the page of a user who cannot read the form of secret_arm does not say which branch holds (got '
        . json_encode([$whens(mk($BT), '1', 'bsec'), $whens(mk($BT), '3', 'bsec')]) . ')',
        $whens(mk($BT), '1', 'bsec') === [['const', true], ['const', true]] && $whens(mk($BT), '3', 'bsec') === [['const', true], ['const', true]]);
    $r = ask(mk($BT), 'bsec', ['bsec' => 'S'], '1', 'nurse');
    check('branches: ...so the live check gives that user one refusal whatever secret_arm holds (got ' . json_encode($r) . ')',
        isset($r['error']) && $r === ask(mk($BT), 'bsec', ['bsec' => 'S'], '3', 'nurse'));
    $r1 = surveyAsk(mk($BT), 'bsv', ['bsv' => 'S'], '1');
    check('branches: and a survey whose branch rests on a field of another form (got ' . json_encode($r1) . ')',
        isset($r1['error']) && $r1 === surveyAsk(mk($BT), 'bsv', ['bsv' => 'S'], '3'));
    check('branches: a field the project shares chooses the branch on the page of that user',
        $whens($sharing(), '1', 'bsec') === [['const', true], ['const', false]] && $whens($sharing(), '3', 'bsec') === [['const', false], ['const', true]]);
    $r = ask($sharing(), 'bsec', ['bsec' => 'S'], '1', 'nurse');
    check('branches: ...so the live check answers that user from it (got ' . json_encode($r) . ')', verdict($r) === want('used'));
    $r1 = surveyAsk($sharing(), 'bsv', ['bsv' => 'S'], '1');
    $r3 = surveyAsk($sharing(), 'bsv', ['bsv' => 'S'], '3');
    check('branches: and a survey, in each branch (got ' . json_encode([$r1, $r3]) . ')',
        verdict($r1) === want('used') && verdict($r3) === 'used' && $r3['record'] === null);

    // A comparison of a field the page shows with a field of a form the
    // caller cannot read comes to the page as the constant for no answer,
    // never one worked out from the saved values (Logic::fold, RT-S1), and
    // the page defers every branch of the rule (RT-S2). The live check
    // chooses no branch either, so the value sent for the field on the page
    // cannot be tried against the saved one, guess after guess: every guess
    // gets the same refusal. For a caller who may read that form it stays
    // live, as on the page.
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'guess' => uvf('reg'), 'secret_code' => uvf('secret'),
        'bx' => uvf('reg', '@UVUNIQUE={"when":"[guess]=[secret_code]","max":2,"surveys":true} @UVUNIQUE={"surveys":true}')];
    $GX = ['1' => [351 => ['record_id' => '1', 'secret_code' => 'K7']],
           '2' => [351 => ['record_id' => '2', 'bx' => 'S']]];
    $GLOBALS['__TEST_USER'] = 'nurse';
    $pw = pageRule(pageOf(mk($GX), '1'), 'bx');
    check('branches: the page gets no saved answer of [guess]=[secret_code] for a user who cannot read secret (got ' . json_encode($pw['branches'][0]['whenAst'] ?? null) . ')',
        ($pw['branches'][0]['whenAst'] ?? null) === ['const', true] && strpos((string) ($pw['branches'][0]['when'] ?? ''), 'secret_code') === false);
    check('branches: ...and defers both branches, so the page enforces neither (got ' . json_encode(array_column($pw['branches'] ?? [], 'deferred')) . ')',
        !empty($pw['branches'][0]['deferred']) && !empty($pw['branches'][1]['deferred']));
    $got = [];
    foreach (['A1', 'K7', 'ZZ'] as $g) {
        $got['staff ' . $g] = verdict(ask(mk($GX), 'bx', ['bx' => 'S'], '1', 'nurse', null, ['cond' => ['guess' => $g]]));
        $GLOBALS['__TEST_USER'] = null;
        $got['survey ' . $g] = verdict(mk($GX)->redcap_module_ajax('unique-check', ['field' => 'bx', 'values' => ['bx' => 'S'], 'cond' => ['guess' => $g]],
            149, '1', 'reg', 351, 1, 'sv-hash', null, null, '', '', null, null));
    }
    check('branches: ...and the live check refuses every guess alike, for staff and surveys (got ' . json_encode($got) . ')',
        $got['staff A1'] === $got['staff K7'] && $got['staff K7'] === $got['staff ZZ'] && strpos($got['staff A1'], 'error') === 0
        && $got['survey A1'] === $got['survey K7'] && $got['survey K7'] === $got['survey ZZ'] && strpos($got['survey A1'], 'error') === 0);
    \REDCap::$rights['coord']['forms']['secret'] = '1';
    $hit = verdict(ask(mk($GX), 'bx', ['bx' => 'S'], '1', 'coord', null, ['cond' => ['guess' => 'K7']]));
    $miss = verdict(ask(mk($GX), 'bx', ['bx' => 'S'], '1', 'coord', null, ['cond' => ['guess' => 'A1']]));
    $onSurvey = verdict(mk($GX, 'coord')->redcap_module_ajax('unique-check', ['field' => 'bx', 'values' => ['bx' => 'S'], 'cond' => ['guess' => 'K7']],
        149, '1', 'reg', 351, 1, 'sv-hash', null, null, '', '', 'coord', null));
    unset(\REDCap::$rights['coord']['forms']['secret']);
    check('branches: a user who may read secret is answered from the guess on the page, as the page does (got ' . json_encode([$hit, $miss]) . ')',
        $hit === want('free') && $miss === 'used');
    check('branches: ...but not on a survey, whose page defers the rule for everyone (got ' . json_encode($onSurvey) . ')',
        strpos($onSurvey, 'error') === 0);

    // The guess can be a saved one too: on a third form that the caller may
    // open, with the rule on this one. Neither field is on the page then, and
    // the answer followed the saved guess (ASSERT-1).
    \REDCap::$dictionary['sguess'] = uvf('mine');
    \REDCap::$dictionary['by'] = uvf('reg', '@UVUNIQUE={"when":"[sguess]=[secret_code]","max":2} @UVUNIQUE');
    \REDCap::$rights['nurse']['forms']['mine'] = '1';
    $saved = function ($guess, $user) {
        $m = mk(['1' => [351 => ['record_id' => '1', 'secret_code' => 'K7', 'sguess' => $guess]], '2' => [351 => ['record_id' => '2', 'by' => 'S']]], $user);
        $b = pageRule(pageOf($m, '1'), 'by')['branches'] ?? [];
        return [!empty($b[0]['deferred']), verdict(ask($m, 'by', ['by' => 'S'], '1', $user))];
    };
    $got = [$saved('A1', 'nurse'), $saved('K7', 'nurse')];
    \REDCap::$rights['nurse']['forms']['secret'] = '1';
    $may = [$saved('A1', 'nurse'), $saved('K7', 'nurse')];
    unset(\REDCap::$rights['nurse']['forms']['secret'], \REDCap::$rights['nurse']['forms']['mine']);
    check('branches: a guess saved on a form the caller may open gets the same refusal, right or wrong, and the page defers the branches (got ' . json_encode($got) . ')',
        $got[0] === $got[1] && $got[0][0] === true && strpos($got[0][1], 'error') === 0);
    check('branches: ...while a caller who may read both forms is answered from the saved values (got ' . json_encode($may) . ')',
        $may === [[false, 'used'], [false, want('free')]]);

    // A condition on a field the server could not read, here one of a form
    // that repeats on its own (which instance is meant cannot be told), is
    // never worked out from a blank: the page defers every branch, and the
    // live check chooses none, as it would otherwise pick the max-5 branch.
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'vtype' => uvf('visits'),
        'hun' => uvf('reg', '@UVUNIQUE={"when":"[vtype]<>\'1\'","max":5} @UVUNIQUE={"message":"plain"}')];
    \REDCap::$repeating = [351 => ['visits' => '']];
    // and a rule without branches whose own "when" reads such a field
    \REDCap::$dictionary['hwn'] = uvf('reg', '@UVUNIQUE={"when":"[vtype]<>\'1\'","max":5}');
    $UN = ['1' => [351 => ['record_id' => '1', 'hun' => 'S', 'hwn' => 'S']], '2' => [351 => ['record_id' => '2', 'hun' => 'S', 'hwn' => 'S']]];
    $GLOBALS['__TEST_USER'] = 'nurse';
    $pu = pageRule(pageOf(mk($UN), '1'), 'hun');
    $r = ask(mk($UN), 'hun', ['hun' => 'S'], '1', 'nurse');
    $rw = ask(mk($UN), 'hwn', ['hwn' => 'S'], '1', 'nurse');
    // a survey is told the answer of a field the project shares, though not of one that cannot be read
    \REDCap::$dictionary['hus'] = uvf('reg', '@UVUNIQUE={"when":"[vtype]<>\'1\'","max":5,"surveys":true} @UVUNIQUE={"message":"plain","surveys":true}');
    $hus = mk($UN); $hus->projectSettings['shared-reference-fields'] = 'vtype';
    $rs = surveyAsk($hus, 'hus', ['hus' => 'S'], '1');
    \REDCap::$repeating = null;
    $hus = mk($UN); $hus->projectSettings['shared-reference-fields'] = 'vtype';
    $once = surveyAsk($hus, 'hus', ['hus' => 'S'], '1');
    unset(\REDCap::$dictionary['hus']);
    check('branches: a survey gets no answer from a blank either, when a shared field cannot be read, and gets one when it can (got ' . json_encode([$rs, $once]) . ')',
        isset($rs['error']) && !isset($once['error']));
    check('branches: a condition on a field that cannot be read defers both branches on the page (got ' . json_encode(array_column($pu['branches'] ?? [], 'deferred')) . ')',
        !empty($pu['branches'][0]['deferred']) && !empty($pu['branches'][1]['deferred']));
    check('branches: ...and the live check chooses no branch from a blank, and tells staff the condition was not worked out (got ' . json_encode($r) . ')',
        ($r['error'] ?? null) === UniversalValidator::LIVE_BRANCH_LIMIT && !isset($r['used']));
    check('branches: ...as for a rule without branches whose own "when" reads it, which the page defers too (got ' . json_encode($rw) . ')',
        ($rw['error'] ?? null) === UniversalValidator::LIVE_BRANCH_LIMIT);
    unset(\REDCap::$dictionary['hwn']);

    // On a survey shown one section per page, a field of another page of
    // the same form is off-page, as on the page (surveyPageFields), but it
    // is the respondent's to change by going back. A comparison of it with
    // a field of another form they cannot read is settled as no answer on
    // the page, which defers the branches, and the live check chooses none:
    // settled from the saved values, it told them, page after page, whether
    // the answer they saved on page one matched the field (RT-S1). A
    // comparison of it with a literal is settled from its saved value.
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'secret_code' => uvf('secret'),
        'pguess' => uvf('reg'),
        'pbx' => uvf('reg', '@UVUNIQUE={"when":"[pguess]=[secret_code]","max":2,"surveys":true} @UVUNIQUE={"surveys":true}'),
        'pbl' => uvf('reg', '@UVUNIQUE={"when":"[pguess]=\'A1\'","max":2,"surveys":true} @UVUNIQUE={"surveys":true}')];
    \REDCap::$dictionary['pbx']['section_header'] = 'Page two';
    $GLOBALS['__BY_SECTION'] = true;
    $PG = ['1' => [351 => ['record_id' => '1', 'secret_code' => 'K7', 'pguess' => 'A1']],
           '2' => [351 => ['record_id' => '2', 'pbx' => 'S', 'pbl' => 'S']]];
    $GLOBALS['__TEST_USER'] = null;
    $onPageTwo = mk($PG)->redcap_module_ajax('unique-check', ['field' => 'pbx', 'values' => ['pbx' => 'S'], 'cond' => ['pguess' => 'K7']],
        149, '1', 'reg', 351, 1, 'sv-hash', null, null, '', '', null, null);
    $literal = mk($PG)->redcap_module_ajax('unique-check', ['field' => 'pbl', 'values' => ['pbl' => 'S'], 'cond' => ['pguess' => 'ZZ']],
        149, '1', 'reg', 351, 1, 'sv-hash', null, null, '', '', null, null);
    $_GET['__page__'] = '2';
    ob_start();
    mk($PG)->redcap_survey_page_top(149, '1', 'reg', 351, null, 'sv-hash', null, 1);
    preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', (string) ob_get_clean(), $mm);
    unset($_GET['__page__']);
    $pl2 = pageRule(json_decode(isset($mm[1]) ? $mm[1] : 'null', true), 'pbl');
    $pg2 = pageRule(json_decode(isset($mm[1]) ? $mm[1] : 'null', true), 'pbx');
    unset($GLOBALS['__BY_SECTION']);
    check('branches: on page two of a survey, a comparison of a page-one field with a field the respondent cannot read defers the branches (got '
        . json_encode(array_column($pg2['branches'] ?? [], 'deferred')) . ')',
        !empty($pg2['branches'][0]['deferred']) && !empty($pg2['branches'][1]['deferred']));
    check('branches: ...and the live check chooses no branch (got ' . json_encode($onPageTwo) . ')',
        isset($onPageTwo['error']) && !isset($onPageTwo['used']));
    check('branches: ...and the page itself is told which branch a literal chooses (got ' . json_encode(array_column($pl2['branches'] ?? [], 'whenAst')) . ')',
        array_column($pl2['branches'] ?? [], 'whenAst') === [['const', true]] && empty($pl2['branches'][0]['deferred']) && empty($pl2['branches'][1]['deferred']));
    check('branches: ...while one with a literal is settled from the saved page-one answer, not the value sent for it, and the branch of max 2 is chosen (got ' . json_encode($literal) . ')',
        verdict($literal) === want('free'));

    // The page carries the number.
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'p3' => uvf('reg', '@UVUNIQUE={"max":3}'),
                            'p1' => uvf('reg', '@UVUNIQUE={"max":1}')];
    $cfg = pageOf(mk([]), '1');
    check('page: a rule with "max" carries uniqueMax', (pageRule($cfg, 'p3')['uniqueMax'] ?? null) === 3);
    // A survey checks only a rule opted into surveys, so the survey page of
    // one that is not carries no "max" (modes.json surveyOptInKeys).
    \REDCap::$dictionary['p3s'] = uvf('reg', '@UVUNIQUE={"max":3,"surveys":true}');
    \REDCap::$dictionary['p3b'] = uvf('reg', '@UVUNIQUE={"when":"[p1]=\'1\'","max":3} @UVUNIQUE={"max":4,"surveys":true}');
    $GLOBALS['__TEST_USER'] = null;
    ob_start();
    mk([])->redcap_survey_page_top(149, '1', 'reg', 351, null, 'sv-hash', null, 1);
    preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', (string) ob_get_clean(), $mm);
    $scfg = json_decode(isset($mm[1]) ? $mm[1] : 'null', true);
    $b = pageRule($scfg, 'p3b');
    check('page: a survey page drops the "max" of a rule not opted into surveys, and keeps it for one that is (got '
        . json_encode([pageRule($scfg, 'p3'), pageRule($scfg, 'p3s')]) . ')',
        is_array(pageRule($scfg, 'p3')) && !array_key_exists('uniqueMax', pageRule($scfg, 'p3'))
        && (pageRule($scfg, 'p3s')['uniqueMax'] ?? null) === 3);
    check('page: ...and a rule with one opted-in branch keeps each branch\'s (got ' . json_encode($b) . ')',
        array_column($b['branches'] ?? [], 'uniqueMax') === [3, 4]);
    // The message {max} was written into goes as well.
    \REDCap::$dictionary['p3m'] = uvf('reg', '@UVUNIQUE={"max":40,"message":"All {max} places taken"}');
    ob_start();
    mk([])->redcap_survey_page_top(149, '1', 'reg', 351, null, 'sv-hash', null, 1);
    preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', (string) ob_get_clean(), $mm);
    $p3m = pageRule(json_decode(isset($mm[1]) ? $mm[1] : 'null', true), 'p3m');
    check('page: ...nor the message of a rule not opted into surveys, which names the number (got ' . json_encode($p3m) . ')',
        is_array($p3m) && !array_key_exists('message', $p3m) && strpos(json_encode($p3m), '40') === false);
    unset(\REDCap::$dictionary['p3m']);
    unset(\REDCap::$dictionary['p3s'], \REDCap::$dictionary['p3b']);
    check('page: a "max":1 rule carries none', is_array(pageRule($cfg, 'p1')) && !array_key_exists('uniqueMax', pageRule($cfg, 'p1')));

    // ---- 2) settings rows -------------------------------------------------------------
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'sfield' => uvf('reg')];
    $row = function (array $extra) {
        $m = mk(rows('sfield', ['1' => 'R', '2' => 'R', '3' => 'R']));
        $m->subSettings = ['rules' => [$extra + ['rule-type' => 'unique', 'fields' => ['sfield'], 'block-save' => 'off']]];
        return [$m, ruleFor($m, isset($extra['fields']) ? $extra['fields'][0] : 'sfield')];
    };
    list(, $sr) = $row([]);
    check('settings: a row with no "unique-max" has no limit', is_array($sr) && empty($sr['configError']) && !isset($sr['uniqueMax']));
    list(, $sr) = $row(['unique-max' => '']);
    check('settings: a blank box is no limit', is_array($sr) && empty($sr['configError']) && !isset($sr['uniqueMax']));
    list(, $sr1) = $row(['unique-max' => '1']);
    check('settings: "1" is no limit, the same rule as a blank box', is_array($sr1) && $sr1 === $sr);
    list(, $sr) = $row(['unique-max' => ' 7 ']);
    check('settings: a whole number is the limit, as a number', is_array($sr) && empty($sr['configError']) && ($sr['uniqueMax'] ?? null) === 7);
    list(, $sr) = $row(['unique-max' => '4', 'message' => 'At most {max} records may share this ID']);
    check('settings: "{max}" in the row\'s message is filled in (got ' . json_encode($sr['message'] ?? null) . ')',
        ($sr['message'] ?? null) === 'At most 4 records may share this ID');
    foreach ([[], ['unique-max' => '3'], ['fields' => ['sfield', 'record_id']]] as $x) {
        list(, $sr) = $row(['fields' => ['record_id']] + $x);
        if (isset($x['fields'])) list(, $sr) = $row($x);
        check('settings: a row on the record ID field is refused (UNIQUE-12; got ' . json_encode($sr) . ')',
            strpos((string) ($sr['configError'] ?? ''), '"record_id" is the record ID field: no two records share an ID') !== false);
    }
    foreach (['abc', '0', '10001', '2.5', '-2', '1234567', '3 4'] as $bad) {
        list(, $sr) = $row(['unique-max' => $bad]);
        check('settings: "' . $bad . '" is refused (got ' . json_encode($sr) . ')',
            is_array($sr) && !empty($sr['configError']) && strpos($sr['configError'], '"max" must be a whole number') !== false);
    }
    list(, $sr) = $row(['unique-max' => ['3']]);
    check('settings: a box that holds no scalar is left out', is_array($sr) && empty($sr['configError']) && !isset($sr['uniqueMax']));
    list($m, ) = $row(['unique-max' => '3']);
    $r = ask($m, 'sfield', ['sfield' => 'R'], '9');
    check('settings: a row\'s limit counts live like the tag\'s (got ' . json_encode($r) . ')',
        verdict($r) === want('used') && !array_key_exists('max', $r));
    list($m, ) = $row(['unique-max' => '4']);
    check('settings: and leaves room under it', verdict(ask($m, 'sfield', ['sfield' => 'R'], '9')) === want('free'));

    // ---- 3) the live count ------------------------------------------------------------
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'spec' => uvf('reg', '@UVUNIQUE={"max":3}')];
    $LIVE = rows('spec', ['1' => 'B', '2' => ' b ', '3' => 'B', '4' => 'A', '5' => 'A', '6' => 'Z']);
    $r = ask(mk($LIVE), 'spec', ['spec' => 'A'], '9');
    check('live: two other records under a max of 3 leave room (got ' . json_encode($r) . ')', verdict($r) === want('free'));
    check('live: the answer is used and no record, nothing else: not the max, which can name the branch a rule took',
        !$TABLE || (is_array($r) && array_keys($r) === ['used', 'record'] && $r['record'] === null));
    $r = ask(mk($LIVE), 'spec', ['spec' => 'B'], '9');
    check('live: three other records fill a max of 3 (got ' . json_encode($r) . ')', verdict($r) === want('used'));
    check('live: a full value names no record and gives no count',
        !$TABLE || (array_keys($r) === ['used', 'record'] && $r['record'] === null));
    check('live: " b " counts for "B" (trimmed, letter case ignored)', verdict(ask(mk($LIVE), 'spec', ['spec' => 'b '], '9')) === want('used'));
    check('live: a value nobody holds is free', verdict(ask(mk($LIVE), 'spec', ['spec' => 'C'], '9')) === want('free'));
    $r = ask(mk($LIVE), 'spec', ['spec' => 'B'], '3');
    check('live: the record checked is not one of the holders (got ' . json_encode($r) . ')', verdict($r) === want('free'));
    $r = ask(mk($LIVE), 'spec', ['spec' => 'B'], '3', 'nurse', null, ['newRecord' => true]);
    check('live: a page drawn as new is compared with the record saved under its id (got ' . json_encode($r) . ')',
        verdict($r) === want('used'));
    $m = mk($LIVE);
    $r = ask($m, 'spec', ['spec' => 'B'], '9');
    check('live: without the data table the answer is "could not check", and why (got ' . json_encode($r) . ')',
        $TABLE || (($r['why'] ?? null) === WHY_UNREAD && $r['record'] === null && !isset($r['max'])));
    check('live: ...and no export of the project stands in for the table', \REDCap::$calls['full'] === 0);
    check('table: the count reads the field from the data table once, then getData of the candidates only (got '
        . json_encode(\REDCap::$recordReads) . ')',
        !$TABLE || $INDEX || (count($GLOBALS['__TABLE_READS']) === 1 && count(\REDCap::$recordReads) === 1
            && \REDCap::$recordReads[0] === ['1', '2', '3']));
    if ($INDEX) {
        $m = mk($LIVE);
        ask($m, 'spec', ['spec' => 'B'], '9');
        $c = $FAKE->callsOf();
        check('index: a value held by three records is one page of the field\'s own entry (got ' . json_encode($c) . ')',
            count($c) === 1 && $c[0]['kind'] === 'field' && $c[0]['field'] === 'spec' && $c[0]['after'] === '');
        check('index: the page asks for the holders still needed, the slack and the record checked: 3 + 16 + 1',
            ($c[0]['limit'] ?? null) === 3 + UniversalValidator::HOLDER_PAGE_SLACK + 1 && UniversalValidator::HOLDER_PAGE_SLACK === 16);
        check('index: one read of the page\'s rows turns down the record that holds nothing, and one getData confirms the rest (got '
            . json_encode([$c[0]['page'], \REDCap::$recordReads]) . ')',
            count($c[0]['page']) === 4 && \REDCap::$recordReads === [['1', '2', '3']]
            && count($GLOBALS['__AMONG_READS']) === 1 && $GLOBALS['__TABLE_READS'] === []);
        $m = mk($LIVE);
        ask($m, 'spec', ['spec' => 'B'], '9', 'nurse', null, ['newRecord' => true]);
        $c = $FAKE->callsOf();
        check('index: with no record to leave out the page is one smaller: 3 + 16', count($c) === 1 && $c[0]['limit'] === 19);
        $m = mk($LIVE);
        ask($m, 'spec', ['spec' => 'B'], '1');
        $c = $FAKE->callsOf();
        check('index: the record checked, named by the index, is not read back (got ' . json_encode(\REDCap::$recordReads) . ')',
            count($c) === 1 && in_array('1', $c[0]['page'], true) && count(\REDCap::$recordReads) === 1
            && !in_array('1', \REDCap::$recordReads[0], true));
    }

    // ---- 4) "with" ---------------------------------------------------------------------
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'site' => uvf('reg'),
                            'spec2' => uvf('reg', '@UVUNIQUE={"with":["site"],"max":2}')];
    $WITH = rows('spec2', ['1' => 'W', '2' => 'w', '3' => 'W', '4' => 'V'],
                 ['1' => ['site' => '1'], '2' => ['site' => '1'], '3' => ['site' => '2'], '4' => ['site' => '2']]);
    $r = ask(mk($WITH), 'spec2', ['spec2' => 'W', 'site' => '1'], '9');
    check('with: two records with W at site 1 fill a max of 2 (got ' . json_encode($r) . ')', verdict($r) === want('used'));
    check('with: one record with W at site 2 leaves room', verdict(ask(mk($WITH), 'spec2', ['spec2' => 'W', 'site' => '2'], '9')) === want('free'));
    check('with: and none at site 3', verdict(ask(mk($WITH), 'spec2', ['spec2' => 'W', 'site' => '3'], '9')) === want('free'));
    if ($INDEX) {
        $m = mk($WITH);
        ask($m, 'spec2', ['spec2' => 'W', 'site' => '1'], '9');
        $c = $FAKE->callsOf();
        check('index: "with" reads a composite entry, keyed by the value and the site (got ' . json_encode($c) . ')',
            count($c) === 1 && $c[0]['kind'] === 'composite' && $c[0]['def']['slot'] === 'spec2' && $c[0]['def']['with'] === ['site']
            && $c[0]['def']['scope'] === 'project' && $c[0]['parts']['value'] === 'W' && $c[0]['parts']['with'] === ['site' => '1']
            && $c[0]['limit'] === 2 + 16 + 1);
    }

    // ---- 5) "also" ---------------------------------------------------------------------
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'scan_id' => uvf('reg'),
                            'typed_id' => uvf('reg', '@UVUNIQUE={"also":["scan_id"],"max":2}')];
    $ALSO = rows('typed_id', ['1' => 'Q1', '2' => 'X', '3' => 'P1', '4' => 'Y'],
                 ['1' => ['scan_id' => 'Q1'], '2' => ['scan_id' => 'P1'], '3' => ['scan_id' => ''], '4' => ['scan_id' => 'p1']]);
    $r = ask(mk($ALSO), 'typed_id', ['typed_id' => 'Q1'], '9');
    check('also: a record holding the value in both fields counts once (got ' . json_encode($r) . ')', verdict($r) === want('free'));
    $r = ask(mk($ALSO), 'typed_id', ['typed_id' => 'P1'], '9');
    check('also: a value in the "also" field of other records counts (got ' . json_encode($r) . ')', verdict($r) === want('used'));
    check('also: the answer names no field', !isset($r['field']));
    $r = ask(mk($ALSO), 'typed_id', ['typed_id' => 'P1'], '3');
    check('also: from a holder, the two others still fill a max of 2', verdict($r) === want('used'));
    if ($INDEX) {
        $m = mk($ALSO);
        ask($m, 'typed_id', ['typed_id' => 'Q1'], '9');
        $c = $FAKE->callsOf('field');
        check('index: each searched field is read, a short page ending it (got ' . json_encode($c) . ')',
            count($c) === 2 && $c[0]['field'] === 'typed_id' && $c[1]['field'] === 'scan_id');
        check('index: a record already counted is not read again for the next field (got ' . json_encode(\REDCap::$recordReads) . ')',
            count(array_keys(array_merge(...\REDCap::$recordReads), '1', true)) === 1);
    }

    // ---- 6) scope "dag" ----------------------------------------------------------------
    \REDCap::$groups = [11 => 'site_a', 12 => 'site_b'];
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'dspec' => uvf('reg', '@UVUNIQUE={"scope":"dag","max":2}')];
    $DAG = rows('dspec', ['1' => 'D1', '2' => 'D1', '3' => 'D1', '4' => 'D1', '5' => 'D1'],
                ['1' => ['redcap_data_access_group' => 'site_a'], '2' => ['redcap_data_access_group' => 'site_a'],
                 '3' => ['redcap_data_access_group' => ''], '4' => ['redcap_data_access_group' => ''],
                 '5' => ['redcap_data_access_group' => 'site_b']]);
    $r = ask(mk($DAG, 'coord'), 'dspec', ['dspec' => 'D1'], '1', 'coord');
    check('dag: one other record of site_a leaves room, whatever the other groups hold (got ' . json_encode($r) . ')',
        verdict($r) === want('free'));
    $r = ask(mk($DAG, 'alice'), 'dspec', ['dspec' => 'D1'], '9', 'alice', 11);
    check('dag: a new record of a user in site_a meets the two of site_a (got ' . json_encode($r) . ')', verdict($r) === want('used'));
    check('dag: records in no group are a group: one other there leaves room',
        verdict(ask(mk($DAG, 'coord'), 'dspec', ['dspec' => 'D1'], '3', 'coord')) === want('free'));
    check('dag: and a new record of a user in no group meets the two of them',
        verdict(ask(mk($DAG, 'coord'), 'dspec', ['dspec' => 'D1'], '9', 'coord')) === want('used'));
    check('dag: site_b holds the value once, in the record checked',
        verdict(ask(mk($DAG, 'coord'), 'dspec', ['dspec' => 'D1'], '5', 'coord')) === want('free'));
    if ($INDEX) {
        $m = mk($DAG, 'alice');
        ask($m, 'dspec', ['dspec' => 'D1'], '9', 'alice', 11);
        $c = $FAKE->callsOf();
        check('index: scope dag reads the composite entry of the group\'s id (got ' . json_encode($c) . ')',
            count($c) === 1 && $c[0]['kind'] === 'composite' && $c[0]['def']['scope'] === 'dag' && $c[0]['parts']['dag'] === '11');
        $m = mk($DAG, 'coord');
        ask($m, 'dspec', ['dspec' => 'D1'], '9', 'coord');
        $c = $FAKE->callsOf();
        check('index: and for records in no group, the id ""', count($c) === 1 && $c[0]['parts']['dag'] === '');
    }
    \REDCap::$groups = [];

    // ---- 7) scope "event" --------------------------------------------------------------
    \REDCap::$events = [351 => 'enrolment_arm_1', 352 => 'visit_arm_1'];
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'espec' => uvf('reg', '@UVUNIQUE={"scope":"event","max":2}')];
    $EV = [
        '1' => [351 => ['record_id' => '1', 'espec' => 'E1']],
        '2' => [351 => ['record_id' => '2'], 352 => ['espec' => 'E1']],
        '3' => [351 => ['record_id' => '3'], 352 => ['espec' => 'e1']],
    ];
    $r = ask(mk($EV), 'espec', ['espec' => 'E1'], '9', 'nurse', null, [], 351);
    check('event: one record holds E1 in this event (got ' . json_encode($r) . ')', verdict($r) === want('free'));
    $r = ask(mk($EV), 'espec', ['espec' => 'E1'], '9', 'nurse', null, [], 352);
    check('event: two hold it in the other event (got ' . json_encode($r) . ')', verdict($r) === want('used'));
    check('event: from one of the two, the other leaves room',
        verdict(ask(mk($EV), 'espec', ['espec' => 'E1'], '2', 'nurse', null, [], 352)) === want('free'));
    if ($INDEX) {
        $m = mk($EV);
        ask($m, 'espec', ['espec' => 'E1'], '9', 'nurse', null, [], 352);
        $c = $FAKE->callsOf();
        check('index: scope event reads the composite entry of the event (got ' . json_encode($c) . ')',
            count($c) === 1 && $c[0]['kind'] === 'composite' && $c[0]['def']['scope'] === 'event' && $c[0]['parts']['event'] === '352');
    }
    \REDCap::$events = [351 => 'enrolment_arm_1'];

    // ---- 8) Missing Data Codes ---------------------------------------------------------
    Project::$codes = "NA, Not applicable\nUNK, Unknown";
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'mspec' => uvf('reg', '@UVUNIQUE={"max":2}')];
    $MDC = rows('mspec', ['1' => 'NA', '2' => 'NA', '3' => 'nb', '4' => 'NB']);
    $r = ask(mk($MDC), 'mspec', ['mspec' => 'na'], '9');
    check('codes: a Missing Data Code another record holds is no holder of a value with its key (got ' . json_encode($r) . ')',
        verdict($r) === want('free'));
    check('codes: while the same key held as a value is', verdict(ask(mk($MDC), 'mspec', ['mspec' => 'Nb'], '9')) === want('used'));
    $r = ask(mk($MDC), 'mspec', ['mspec' => 'NA'], '9');
    check('codes: a code typed here is not checked at all, with or without the data table (got ' . json_encode($r) . ')',
        $r === ['used' => false, 'record' => null]);
    $m = mk($MDC);
    $m->redcap_save_record(149, '1', 'reg', 351, null, null, null, 1);
    check('codes: the audit of a record saved with a code logs nothing',
        logged($m, 'invalid-id-saved') === [] && logged($m, 'uvalidate-unconfigurable') === []);
    Project::$codes = '';

    // ---- 9) caseSensitive --------------------------------------------------------------
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'cspec' => uvf('reg', '@UVUNIQUE={"caseSensitive":true,"max":2}'),
                            'fspec' => uvf('reg', '@UVUNIQUE={"max":2}')];
    $CS = rows('cspec', ['1' => 'Ab', '2' => 'ab', '3' => 'AB', '4' => 'ab '],
               ['1' => ['fspec' => 'Ab'], '2' => ['fspec' => 'ab'], '3' => ['fspec' => 'AB'], '4' => ['fspec' => 'ab ']]);
    check('case: with caseSensitive only "Ab" itself counts, and one leaves room',
        verdict(ask(mk($CS), 'cspec', ['cspec' => 'Ab'], '9')) === want('free'));
    check('case: two records hold "ab" exactly (one with a space after it)',
        verdict(ask(mk($CS), 'cspec', ['cspec' => 'ab'], '9')) === want('used'));
    check('case: without it all four count', verdict(ask(mk($CS), 'fspec', ['fspec' => 'Ab'], '9')) === want('used'));

    // ---- 10) the live counting limit ---------------------------------------------------
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'lim' => uvf('reg', '@UVUNIQUE={"max":600}'),
                            'lim5' => uvf('reg', '@UVUNIQUE={"max":500}'),
                            'sv' => uvf('reg', '@UVUNIQUE={"max":600,"surveys":true}'),
                            'sv3' => uvf('reg', '@UVUNIQUE={"max":3,"surveys":true}')];
    $LIM = rows('lim', ['1' => 'L'], ['1' => ['lim5' => 'L', 'sv' => 'S', 'sv3' => 'S']])
         + rows('sv3', ['2' => 'S', '3' => 'S']);
    $m = mk($LIM);
    $r = ask($m, 'lim', ['lim' => 'L'], '9');
    check('limit: a max above 500 is not counted live, and staff are told why (got ' . json_encode($r) . ')',
        verdict($r) === 'unknown' && ($r['why'] ?? null) === WHY_LIMIT && $r['record'] === null && !isset($r['max']));
    check('limit: ...without reading anything',
        \REDCap::$recordReads === [] && $GLOBALS['__TABLE_READS'] === [] && (!$INDEX || $FAKE->callsOf() === []));
    check('limit: a max of exactly 500 is counted', verdict(ask(mk($LIM), 'lim5', ['lim5' => 'L'], '9')) === want('free'));
    $m = mk($LIM);
    $m->systemSettings['unique-max-live-limit'] = '1000';
    check('limit: an administrator who raises the limit to 1000 gets the count',
        verdict(ask($m, 'lim', ['lim' => 'L'], '9')) === want('free'));
    foreach (['599', 'abc', '0', '-5', ' '] as $setting) {
        $m = mk($LIM);
        $m->systemSettings['unique-max-live-limit'] = $setting;
        $r = ask($m, 'lim', ['lim' => 'L'], '9');
        check('limit: unique-max-live-limit "' . $setting . '" leaves a max of 600 uncounted (got ' . json_encode($r) . ')',
            verdict($r) === 'unknown' && ($r['why'] ?? null) === WHY_LIMIT);
    }
    // A survey never gets the reason.
    $r = surveyAsk(mk($LIM), 'sv', ['sv' => 'S'], '9');
    check('survey: "could not check" carries no reason (got ' . json_encode($r) . ')', $r === ['unknown' => true, 'record' => null]);
    $r = surveyAsk(mk($LIM), 'sv', ['sv' => 'S'], '9', 'nurse');
    check('survey: nor on a survey page with a staff session open', $r === ['unknown' => true, 'record' => null]);
    $r = surveyAsk(mk($LIM), 'sv3', ['sv3' => 'S'], '9');
    check('survey: a full value is "used", with no record (got ' . json_encode($r) . ')',
        $TABLE ? $r === ['used' => true, 'record' => null] : $r === ['unknown' => true, 'record' => null]);
    // A survey pays for a read of the data table from its budget; the index costs it nothing.
    $m = mk($LIM);
    $minute = (int) floor(time() / 60);
    foreach ([$minute, $minute + 1] as $mm) {
        \ExternalModules\AbstractExternalModule::$rateBuckets['149|' . ($mm * UniversalValidator::RATE_TIERS + 2)] = UniversalValidator::THROTTLE_SURVEY_FULL_READS;
    }
    $r = surveyAsk($m, 'sv3', ['sv3' => 'S'], '9');
    check('survey: with the read budget spent the data table is not read and the answer is "could not check" (got ' . json_encode($r) . ')',
        $INDEX ? $r === ['used' => true, 'record' => null]
               : ($r === ['unknown' => true, 'record' => null] && $GLOBALS['__TABLE_READS'] === [] && \REDCap::$recordReads === []));

    // A getData that fails is no count.
    $m = mk($LIM);
    \REDCap::$failRecordReads = true;
    $r = ask($m, 'sv3', ['sv3' => 'S'], '9');
    \REDCap::$failRecordReads = false;
    check('read: a confirming getData that fails is "could not check" (got ' . json_encode($r) . ')',
        verdict($r) === 'unknown' && ($r['why'] ?? null) === WHY_UNREAD);

    // ---- 11) the data-table limit ------------------------------------------------------
    // Without an index the candidates are confirmed in chunks that double,
    // and the count stops once max hold the value. The limit is how many
    // candidates it confirms before it gives up.
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'many' => uvf('reg', '@UVUNIQUE={"max":5}'),
                            'many2' => uvf('reg', '@UVUNIQUE={"max":2}')];
    $MANY = rows('many', ['1' => 'M', '2' => 'M', '3' => 'M', '4' => 'M'],
                 array_fill_keys(['1', '2', '3', '4'], ['many2' => 'M']));
    $m = mk($MANY);
    $m->systemSettings['unique-max-table-limit'] = '3';
    $r = ask($m, 'many', ['many' => 'M'], '9');
    if ($INDEX) {
        check('table limit: the index counts whatever the data-table limit says (got ' . json_encode($r) . ')', verdict($r) === 'free');
    } else {
        check('table limit: three records confirmed under a limit of 3, short of a max of 5, with a fourth left: not counted, and staff are told why (got ' . json_encode($r) . ')',
            verdict($r) === 'unknown' && ($r['why'] ?? null) === ($TABLE ? WHY_MANY : WHY_UNREAD));
        check('table limit: ...after reading back no more than those 3 records (got ' . json_encode(\REDCap::$recordReads) . ')',
            !$TABLE || (count(\REDCap::$recordReads) === 1 && \REDCap::$recordReads[0] === ['1', '2', '3']));
        $m = mk($MANY);
        $m->systemSettings['unique-max-table-limit'] = '3';
        $r = ask($m, 'many2', ['many2' => 'M'], '9');
        check('table limit: a max the records under the limit already fill is answered: used (got ' . json_encode($r) . ')',
            verdict($r) === want('used'));
    }
    $m = mk($MANY);
    $m->systemSettings['unique-max-table-limit'] = '4';
    check('table limit: four candidates at a limit of 4 are counted', verdict(ask($m, 'many', ['many' => 'M'], '9')) === want('free'));
    $m = mk($MANY);
    $m->systemSettings['unique-max-table-limit'] = '3';
    check('table limit: the record checked is not a candidate, so three are counted',
        verdict(ask($m, 'many', ['many' => 'M'], '1')) === want('free'));
    $m = mk($MANY);
    $m->systemSettings['unique-max-table-limit'] = 'lots';
    check('table limit: a setting that is not a whole number is the default, 5000',
        verdict(ask($m, 'many', ['many' => 'M'], '9')) === want('free'));

    if (!$INDEX) {
        // The stratum is read in the data table first: the limit counts the
        // records of the checked record's site or group, not the project's.
        \REDCap::$groups = [11 => 'site_a', 12 => 'site_b'];
        \REDCap::$dictionary = ['record_id' => uvf('reg'), 'site' => uvf('reg'),
                                'nw' => uvf('reg', '@UVUNIQUE={"with":["site"],"max":2}'),
                                'nd' => uvf('reg', '@UVUNIQUE={"scope":"dag","max":2}')];
        // First, two records with the value and no site.
        $vals = ['w1' => 'N', 'w2' => 'N'];
        $more = [];
        for ($i = 1; $i <= 30; $i++) {
            $vals['b' . $i] = 'N';
            $more['b' . $i] = ['nd' => 'N', 'site' => '2', 'redcap_data_access_group' => 'site_b'];
        }
        foreach (['a1', 'a2'] as $rec) {
            $vals[$rec] = 'N';
            $more[$rec] = ['nd' => 'N', 'site' => '1', 'redcap_data_access_group' => 'site_a'];
        }
        $vals['a3'] = '';
        $more['a3'] = ['nd' => '', 'site' => '1', 'redcap_data_access_group' => 'site_a'];
        foreach (['n1' => 'N', 'n2' => 'N', 'n3' => ''] as $rec => $v) {
            $vals[$rec] = '';
            $more[$rec] = ['nd' => $v, 'site' => '3'];
        }
        $STRAT = rows('nw', $vals, $more);
        $m = mk($STRAT, 'coord');
        $m->systemSettings['unique-max-table-limit'] = '5';
        $r = ask($m, 'nw', ['nw' => 'N', 'site' => '1'], 'a3', 'coord');
        check('stratum: the two records of site 1 fill a max of 2, though 30 of site 2 hold the value past a limit of 5 (got ' . json_encode($r) . ')',
            verdict($r) === want('used'));
        check('stratum: ...and only those two are read back (got ' . json_encode(\REDCap::$recordReads) . ')',
            !$TABLE || (count(\REDCap::$recordReads) === 1 && \REDCap::$recordReads[0] === ['a1', 'a2']));
        $m = mk($STRAT, 'coord');
        $m->systemSettings['unique-max-table-limit'] = '5';
        $r = ask($m, 'nd', ['nd' => 'N'], 'a3', 'coord');
        $named = array_values(array_filter(\REDCap::$recordReads, function ($x) { return $x !== ['a3']; }));
        check('stratum: the same under scope dag: site_a\'s two, not site_b\'s 30 (got ' . json_encode(\REDCap::$recordReads) . ')',
            verdict($r) === want('used') && (!$TABLE || $named === [['a1', 'a2']]));
        $m = mk($STRAT, 'coord');
        $m->systemSettings['unique-max-table-limit'] = '5';
        $r = ask($m, 'nd', ['nd' => 'N'], 'n3', 'coord');
        $named = array_values(array_filter(\REDCap::$recordReads, function ($x) { return $x !== ['n3']; }));
        check('stratum: and for records in no group: the two with no group, not the 32 in one (got ' . json_encode(\REDCap::$recordReads) . ')',
            verdict($r) === want('used') && (!$TABLE || $named === [['n1', 'n2']]));
        $m = mk($STRAT, 'coord');
        $r = ask($m, 'nw', ['nw' => 'N', 'site' => ''], 'a3', 'coord');
        check('stratum: a blank site matches the records with no site: w1 and w2 fill a max of 2 (got ' . json_encode($r) . ')',
            verdict($r) === want('used'));
        // Telling the stratum reads each candidate's rows, so it is told
        // among HOLDER_STRATUM_TIMES times the table limit at most.
        $m = mk($STRAT, 'coord');
        $m->systemSettings['unique-max-table-limit'] = '3';
        $r = ask($m, 'nw', ['nw' => 'N', 'site' => '1'], 'a3', 'coord');
        check('stratum bound: 34 candidates, past 10 times a limit of 3, are not narrowed: could not check, and why (got ' . json_encode($r) . ')',
            UniversalValidator::HOLDER_STRATUM_TIMES === 10 && verdict($r) === 'unknown'
            && ($r['why'] ?? null) === ($TABLE ? WHY_MANY : WHY_UNREAD)
            && $GLOBALS['__AMONG_READS'] === [] && \REDCap::$recordReads === []);
        $m = mk($STRAT, 'coord');
        $m->systemSettings['unique-max-table-limit'] = '4';
        $r = ask($m, 'nw', ['nw' => 'N', 'site' => '1'], 'a3', 'coord');
        check('stratum bound: under 10 times a limit of 4 they are, and site 1\'s two fill a max of 2 (got ' . json_encode($r) . ')',
            verdict($r) === want('used'));
        $m = mk($STRAT, 'coord');
        $m->systemSettings['unique-max-table-limit'] = '3';
        $r = ask($m, 'nd', ['nd' => 'N'], 'a3', 'coord');
        check('stratum bound: the same under scope dag: 34 candidates past 10 times a limit of 3 (got ' . json_encode($r) . ')',
            verdict($r) === 'unknown' && ($r['why'] ?? null) === ($TABLE ? WHY_MANY : WHY_UNREAD) && $GLOBALS['__AMONG_READS'] === []);
        $m = mk($STRAT, 'coord');
        $m->systemSettings['unique-max-table-limit'] = '3';
        $r = ask($m, 'nw', ['nw' => 'N', 'site' => ''], 'a3', 'coord');
        check('stratum bound: a blank site narrows nothing, so nothing bounds it: w1 and w2, read first, fill a max of 2 at a limit of 3 (got ' . json_encode($r) . ')',
            verdict($r) === want('used'));
        // Exactly 10 times the limit is still narrowed.
        $vals = [];
        $more = [];
        for ($i = 1; $i <= 18; $i++) {
            $vals['b' . $i] = 'N';
            $more['b' . $i] = ['site' => '2'];
        }
        foreach (['a1', 'a2'] as $rec) {
            $vals[$rec] = 'N';
            $more[$rec] = ['site' => '1'];
        }
        $m = mk(rows('nw', $vals, $more), 'coord');
        $m->systemSettings['unique-max-table-limit'] = '2';
        $r = ask($m, 'nw', ['nw' => 'N', 'site' => '1'], 'a3', 'coord');
        check('stratum bound: 20 candidates at 10 times a limit of 2 are narrowed, and site 1\'s two fill a max of 2 (got ' . json_encode($r) . ')',
            verdict($r) === want('used'));
        // The data table matches record names by its collation: a record it
        // hands back under another letter case was not asked for.
        $m = mk(rows('nw', ['q1' => 'N', 'Q1' => ''], ['q1' => ['site' => '2'], 'Q1' => ['site' => '1']]), 'coord');
        $r = ask($m, 'nw', ['nw' => 'N', 'site' => '1'], 'z9', 'coord');
        check('stratum: q1 holds the value at site 2, and Q1, which the table matches for it, holds none at site 1: free, nothing read back (got '
            . json_encode([$r, \REDCap::$recordReads]) . ')',
            verdict($r) === want('free') && \REDCap::$recordReads === []);
        \REDCap::$groups = [];

        // A Missing Data Code with the typed value's key is no holder, and
        // the read of the field drops it, so none is read back.
        Project::$codes = "NA, Not applicable";
        \REDCap::$dictionary = ['record_id' => uvf('reg'), 'dbl' => uvf('reg', '@UVUNIQUE={"max":2}'),
                                'dbl1' => uvf('reg', '@UVUNIQUE')];
        $vals = [];
        for ($i = 1; $i <= 200; $i++) $vals[sprintf('r%03d', $i)] = 'NA';
        $CODES = rows('dbl', $vals, array_fill_keys(array_keys($vals), ['dbl1' => 'NA']));
        $m = mk($CODES);
        $m->systemSettings['unique-max-table-limit'] = '5';
        $r = ask($m, 'dbl', ['dbl' => 'na'], '9');
        check('codes: 200 records holding a Missing Data Code with the typed value\'s key leave room, past a table limit of 5 (got ' . json_encode($r) . ')',
            verdict($r) === want('free'));
        check('codes: ...and none of them is read back (got ' . json_encode(array_map('count', \REDCap::$recordReads)) . ')',
            \REDCap::$recordReads === []);
        $m = mk($CODES);
        $r = ask($m, 'dbl1', ['dbl1' => 'na'], '9');
        check('codes: the same for a rule without "max" (got ' . json_encode($r) . ')',
            verdict($r) === 'free' && \REDCap::$recordReads === []);
        $CODES['9'] = [351 => ['record_id' => '9', 'dbl' => 'NA', 'dbl1' => 'NA']];
        $m = mk($CODES);
        $m->systemSettings['unique-max-table-limit'] = '5';
        $m->redcap_save_record(149, '9', 'reg', 351, null, null, null, 1);
        check('codes: the audit of a record saved with the code itself reads nothing and logs nothing (got '
            . json_encode([logged($m, 'invalid-id-saved'), logged($m, 'uvalidate-unconfigurable'), count($GLOBALS['__TABLE_READS'])]) . ')',
            logged($m, 'invalid-id-saved') === [] && logged($m, 'uvalidate-unconfigurable') === []
            && $GLOBALS['__TABLE_READS'] === [] && \REDCap::$calls['full'] === 0
            && array_filter(\REDCap::$recordReads, function ($x) { return $x !== ['9']; }) === []);
        Project::$codes = '';

        // Chunks that double: 200 candidates the count turns down take four
        // reads (18, 36, 72, 74), not one per 18. Each holds the value in one
        // event and the site in another, so no entry holds both.
        \REDCap::$events = [351 => 'enrolment_arm_1', 352 => 'visit_arm_1'];
        \REDCap::$dictionary = ['record_id' => uvf('reg'), 'site' => uvf('reg'),
                                'dbl' => uvf('reg', '@UVUNIQUE={"with":["site"],"max":2}')];
        $SPLIT = [];
        for ($i = 1; $i <= 200; $i++) {
            $rec = sprintf('r%03d', $i);
            $SPLIT[$rec] = [351 => ['record_id' => $rec, 'dbl' => 'D'], 352 => ['site' => '1']];
        }
        $m = mk($SPLIT);
        $r = ask($m, 'dbl', ['dbl' => 'D', 'site' => '1'], '9');
        check('chunks: 200 records holding the value in one event and the site in another leave room (got ' . json_encode($r) . ')',
            verdict($r) === want('free'));
        check('chunks: ...confirmed in reads of 18, 36, 72 and 74 records (got '
            . json_encode(array_map('count', \REDCap::$recordReads)) . ')',
            !$TABLE || array_map('count', \REDCap::$recordReads) === [18, 36, 72, 74]);
        \REDCap::$events = [351 => 'enrolment_arm_1'];
    }

    // ---- 11b) a field too large to read whole -------------------------------------------
    // No request reads more than LIVE_WHOLE_READ_ROWS rows of a field
    // (UNQ-3). Where the index cannot answer for such a field, a "max" count
    // is not made: the live check says the lookup is still being prepared,
    // and the save audit logs the field as not checked, after one bounded
    // count and no read of the field.
    if ($TABLE) {
        \REDCap::$groups = [];
        \REDCap::$dictionary = ['record_id' => uvf('reg'), 'lg' => uvf('reg', '@UVUNIQUE={"max":2}')];
        $LG = rows('lg', ['1' => 'B', '2' => 'B', '3' => '']);
        $m = mk($LG);
        if ($INDEX) $FAKE->mode = 'null';
        $GLOBALS['__FIELD_ROWS'] = UniversalValidator::LIVE_WHOLE_READ_ROWS + 1;
        $r = ask($m, 'lg', ['lg' => 'B'], '3');
        check('large field: no index answer, so "could not check", and why (got ' . json_encode($r) . ')',
            verdict($r) === 'unknown' && ($r['why'] ?? null) === 'the lookup for this field is still being prepared');
        check('large field: ...after one bounded count, with no read of the field and no getData',
            count($GLOBALS['__COUNT_READS']) === 1 && $GLOBALS['__TABLE_READS'] === [] && \REDCap::$recordReads === []
            && \REDCap::$calls['full'] === 0);
        $GLOBALS['__TEST_USER'] = null;
        $m = mk($LG);
        if ($INDEX) $FAKE->mode = 'null';
        $GLOBALS['__FIELD_ROWS'] = UniversalValidator::LIVE_WHOLE_READ_ROWS + 1;
        $r = $m->redcap_module_ajax('unique-check', ['field' => 'lg', 'values' => ['lg' => 'B']],
            149, '3', 'reg', 351, 1, 'sv-hash', null, null, '', '', null, null);
        check('large field: a survey gets "could not check" without the reason (got ' . json_encode($r) . ')',
            $r === ['unknown' => true, 'record' => null] || ($r['error'] ?? null) !== null);
        $m = mk($LG);
        if ($INDEX) $FAKE->mode = 'null';
        $GLOBALS['__FIELD_ROWS'] = UniversalValidator::LIVE_WHOLE_READ_ROWS;
        $r = ask($m, 'lg', ['lg' => 'B'], '3');
        check('large field: a field at the limit is read and counted as before (got ' . json_encode($r) . ')',
            verdict($r) === 'used' && count($GLOBALS['__TABLE_READS']) === 1);
        $LGA = $LG;
        $LGA['3'][351]['lg'] = 'B';
        $m = mk($LGA);
        if ($INDEX) $FAKE->mode = 'null';
        $GLOBALS['__FIELD_ROWS'] = UniversalValidator::LIVE_WHOLE_READ_ROWS + 1;
        $m->redcap_save_record(149, '3', 'reg', 351, null, null, null, 1);
        $unc = logged($m, 'uvalidate-unconfigurable');
        check('large field: the save audit logs the field as not checked, never as over the limit (got ' . json_encode($unc) . ')',
            logged($m, 'invalid-id-saved') === [] && count($unc) === 1
            && strpos($unc[0]['why'], UniversalValidator::AUDIT_READ_SKIPPED_WHY) === 0
            && substr($unc[0]['why'], -strlen(' - field not checked')) === ' - field not checked'
            && $GLOBALS['__TABLE_READS'] === []);
        unset($GLOBALS['__FIELD_ROWS']);
        $GLOBALS['__TEST_USER'] = 'nurse';
    }

    // ---- 12) the index's pages ---------------------------------------------------------
    if ($INDEX) {
        \REDCap::$dictionary = ['record_id' => uvf('reg'), 'big' => uvf('reg', '@UVUNIQUE={"max":3}'),
                                'big30' => uvf('reg', '@UVUNIQUE={"max":30}'),
                                'site' => uvf('reg'), 'bigw' => uvf('reg', '@UVUNIQUE={"with":["site"],"max":3}')];
        $vals = [];
        for ($i = 1; $i <= 40; $i++) $vals[(string) $i] = 'H';
        $more = array_fill_keys(array_keys($vals), ['big30' => 'H', 'bigw' => 'H', 'site' => '1']);
        $BIG = rows('big', $vals, $more);
        $m = mk($BIG);
        $r = ask($m, 'big', ['big' => 'H'], '999');
        $c = $FAKE->callsOf();
        check('pages: a value held by 40 records with a max of 3 is full (got ' . json_encode($r) . ')', verdict($r) === 'used');
        check('pages: ...after one page of 3 + 16 + 1 records (got ' . json_encode(array_map(function ($x) { return $x['limit']; }, $c)) . ')',
            count($c) === 1 && $c[0]['limit'] === 20 && count($c[0]['page']) === 20);
        check('pages: ...confirmed by one getData naming at most those 20 records (got ' . json_encode(\REDCap::$recordReads) . ')',
            count(\REDCap::$recordReads) === 1 && count(\REDCap::$recordReads[0]) <= 20 && \REDCap::$calls['full'] === 0);
        $m = mk($BIG);
        $r = ask($m, 'big30', ['big30' => 'H'], '999');
        $c = $FAKE->callsOf();
        check('pages: a max of 30 asks for 30 + 16 + 1, and the 40 it gets end the field (got ' . json_encode($c[0]['limit'] ?? null) . ')',
            verdict($r) === 'used' && count($c) === 1 && $c[0]['limit'] === 47 && count($c[0]['page']) === 40);
        $m = mk($BIG);
        $FAKE->pad = 30;
        $r = ask($m, 'big', ['big' => 'H'], '999');
        $c = $FAKE->callsOf();
        check('pages: a page of records that hold nothing is followed by the next, after its last record (got '
            . json_encode(array_map(function ($x) { return [$x['after'], $x['limit']]; }, $c)) . ')',
            verdict($r) === 'used' && count($c) === 2 && $c[0]['after'] === '' && $c[1]['after'] === '!pad-0020'
            && $c[1]['limit'] === 20);
        check('pages: ...and costs one read of its rows and no getData (got ' . json_encode([count($GLOBALS['__AMONG_READS']), \REDCap::$recordReads]) . ')',
            count($GLOBALS['__AMONG_READS']) === 2 && count(\REDCap::$recordReads) === 1
            && !preg_grep('/^!pad-/', \REDCap::$recordReads[0]));
        // The index ignores letter case, so it names the records holding the
        // Missing Data Code "NA" for "na"; their rows turn them down, so a
        // survey pays no record read for them.
        Project::$codes = 'NA, Not applicable';
        \REDCap::$dictionary['cdx'] = uvf('reg', '@UVUNIQUE={"max":3,"surveys":true}');
        $cv = [];
        for ($i = 1; $i <= 60; $i++) $cv[sprintf('c%03d', $i)] = 'NA';
        $m = mk(rows('cdx', $cv));
        $r = surveyAsk($m, 'cdx', ['cdx' => 'na'], '999');
        Project::$codes = '';
        check('pages: 60 records holding the Missing Data Code NA leave room for "na", none of them read back on a survey (got '
            . json_encode([$r, count($FAKE->callsOf()), \REDCap::$recordReads]) . ')',
            verdict($r) === 'free' && \REDCap::$recordReads === []);
        // A read of a page's rows that fails is no page of non-holders: the
        // page goes to getData as it is, and the index and getData count
        // without the data table, never "free".
        $m = mk($BIG);
        $GLOBALS['__FAIL_AMONG'] = 'big';
        $r = ask($m, 'big', ['big' => 'H'], '999');
        $GLOBALS['__FAIL_AMONG'] = null;
        check('pages: a page whose rows cannot be read goes to getData as it is, and the count needs no data table (got ' . json_encode([$r, count($GLOBALS['__TABLE_READS'])]) . ')',
            verdict($r) === 'used' && count($GLOBALS['__TABLE_READS']) === 0);
        $m = mk($BIG);
        $FAKE->pad = 30;
        $r = ask($m, 'big30', ['big30' => 'H'], '999');
        $c = $FAKE->callsOf();
        check('pages: the next page asks only for the holders still needed: 17 found of 30 leave 13 + 16 + 1 (got '
            . json_encode(array_map(function ($x) { return $x['limit']; }, $c)) . ')',
            verdict($r) === 'used' && count($c) === 2 && $c[0]['limit'] === 47 && $c[1]['limit'] === 30
            && count($c[1]['page']) === 23);
        $m = mk($BIG);
        $FAKE->mode = 'strangers';
        $r = ask($m, 'big', ['big' => 'H'], '999');
        $c = $FAKE->callsOf();
        check('pages: an index that names only records holding nothing is left after its first page and 10 more, and the data table counts (got ' . json_encode($r) . ')',
            verdict($r) === 'used' && count($c) === 1 + UniversalValidator::HOLDER_PAGES
            && UniversalValidator::HOLDER_PAGES === 10 && count($GLOBALS['__TABLE_READS']) === 1);
        check('pages: ...each page as large as the first', array_unique(array_map(function ($x) { return $x['limit']; }, $c)) === [20]);
        $m = mk($BIG);
        $FAKE->mode = 'strangers';
        $r = ask($m, 'bigw', ['bigw' => 'H', 'site' => '1'], '999');
        check('pages: the same for a composite entry (got ' . json_encode($r) . ')',
            verdict($r) === 'used' && count($FAKE->callsOf('composite')) === 11 && $FAKE->callsOf('field') === []);
        $m = mk($BIG);
        $FAKE->mode = 'null';
        $r = ask($m, 'big', ['big' => 'H'], '999');
        check('pages: an index that cannot answer hands the count to the data table (got ' . json_encode($r) . ')',
            verdict($r) === 'used' && count($FAKE->callsOf()) === 1 && count($GLOBALS['__TABLE_READS']) === 1);
        check('pages: ...which confirms its 40 candidates in pages of 3 + 16, stopping when full',
            count(\REDCap::$recordReads) === 1 && count(\REDCap::$recordReads[0]) === 19);
        $m = mk($BIG);
        $m->systemSettings['lookup-index-system-off'] = '1';
        (function () { $this->lookupIndexer = null; })->call($m);
        $r = ask($m, 'big', ['big' => 'H'], '999');
        check('pages: with the index turned off the data table counts', verdict($r) === 'used' && count($GLOBALS['__TABLE_READS']) === 1);
    }

    // ---- 13) the save audit ------------------------------------------------------------
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'aspec' => uvf('reg', '@UVUNIQUE={"max":3}')];
    $AUD = rows('aspec', ['1' => 'B', '2' => 'B', '3' => 'B', '4' => 'B']);
    $m = mk($AUD);
    $m->redcap_save_record(149, '4', 'reg', 351, null, null, null, 1);
    $bad = logged($m, 'invalid-id-saved');
    $unc = logged($m, 'uvalidate-unconfigurable');
    if ($TABLE) {
        check('audit: three other records holding the value log the save as over the limit, with the max (got ' . json_encode($bad) . ')',
            count($bad) === 1 && $bad[0]['reason'] === 'over-limit' && ($bad[0]['max'] ?? null) === '3'
            && $bad[0]['field'] === 'aspec' && $bad[0]['record'] === '4' && $bad[0]['type'] === 'unique' && $unc === []);
    } else {
        check('audit: without the data table the count is a rule problem, never a finding (got ' . json_encode($unc) . ')',
            $bad === [] && count($unc) === 1 && strpos($unc[0]['why'], AUDIT_WHY . WHY_UNREAD) === 0);
    }
    unset($AUD['4']);
    $m = mk($AUD);
    $m->redcap_save_record(149, '3', 'reg', 351, null, null, null, 1);
    check('audit: two other records under a max of 3 log nothing',
        logged($m, 'invalid-id-saved') === [] && ($TABLE ? logged($m, 'uvalidate-unconfigurable') === [] : true));
    \REDCap::$dictionary['aspec'] = uvf('reg', '@UVUNIQUE={"max":900}');
    $m = mk($AUD);
    $m->redcap_save_record(149, '3', 'reg', 351, null, null, null, 1);
    $unc = logged($m, 'uvalidate-unconfigurable');
    check('audit: a max above the live limit is a rule problem that names the scan (got ' . json_encode($unc) . ')',
        logged($m, 'invalid-id-saved') === [] && count($unc) === 1 && $unc[0]['why'] === AUDIT_WHY . WHY_LIMIT_SAVE);

    // The shared read of the save (PRF-1) is for the rules without "max".
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'p_plain' => uvf('reg', '@UVUNIQUE'),
                            'p_one' => uvf('reg', '@UVUNIQUE={"max":1}'), 'p_max' => uvf('reg', '@UVUNIQUE={"max":3}')];
    $m = mk([]);
    $plan = (function () {
        $this->beginUniqueAudit($this->getRules(149), 149, 351);
        $p = $this->uniqueAuditPlan;
        $this->endUniqueAudit();
        return $p;
    })->call($m);
    check('shared read: planned for the plain rule and the "max":1 rule, not for the "max":3 one (got ' . json_encode($plan) . ')',
        is_array($plan) && isset($plan['fields']['*']) && in_array('p_plain', $plan['fields']['*'], true)
        && in_array('p_one', $plan['fields']['*'], true) && !in_array('p_max', $plan['fields']['*'], true));
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'p_one' => uvf('reg', '@UVUNIQUE={"max":1}')];
    $SH = rows('p_one', ['1' => 'O', '2' => 'O']);
    $m = mk($SH);
    $m->redcap_save_record(149, '2', 'reg', 351, null, null, null, 1);
    check('shared read: a "max":1 rule reads the project once where the data table cannot be read (got ' . json_encode(\REDCap::$calls) . ')',
        \REDCap::$calls['full'] === ($TABLE ? 0 : 1) && count(logged($m, 'invalid-id-saved')) === 1
        && logged($m, 'invalid-id-saved')[0]['reason'] === 'duplicate-value');
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'p_max' => uvf('reg', '@UVUNIQUE={"max":2}')];
    $SH = rows('p_max', ['1' => 'O', '2' => 'O', '3' => 'O']);
    $m = mk($SH);
    $m->redcap_save_record(149, '3', 'reg', 351, null, null, null, 1);
    check('shared read: a "max" rule never reads the whole project (got ' . json_encode(\REDCap::$calls) . ')',
        \REDCap::$calls['full'] === 0 && \REDCap::$calls['filtered'] === 0);

    // ---- 14) records REDCap does not hand a group user ---------------------------------
    // REDCap can confine a group user's getData to the group's records, and
    // the data table is not confined (UNQ-2). A record the table or the index
    // names that getData leaves out is built from its rows in the data table
    // and compared as getData would have handed it
    // (UniversalValidator::beyondReachNodes), "with" values included, and is
    // never named. Without the data table nothing names it: a rule without
    // "max" then reads the project, confined, and calls a miss not settled
    // (findCollision), and a "max" rule makes no count.
    \REDCap::$groups = [11 => 'site_a', 12 => 'site_b'];
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'site' => uvf('reg'),
        'hmax' => uvf('reg', '@UVUNIQUE={"max":2}'), 'hone' => uvf('reg', '@UVUNIQUE'),
        'hwith' => uvf('reg', '@UVUNIQUE={"with":["site"],"max":2}'),
        'hdag' => uvf('reg', '@UVUNIQUE={"scope":"dag","max":2}'), 'hdone' => uvf('reg', '@UVUNIQUE={"scope":"dag"}'),
        'honew' => uvf('reg', '@UVUNIQUE={"with":["site"]}'), 'honew2' => uvf('reg', '@UVUNIQUE={"with":["site"]}')];
    $hb = ['hone' => 'V', 'hwith' => 'V', 'hdag' => 'V', 'hdone' => 'V', 'honew2' => 'V', 'site' => '1', 'redcap_data_access_group' => 'site_b'];
    $HID = rows('hmax', ['b1' => 'V', 'b2' => 'V', 'b3' => '', 'a1' => ''],
                ['b1' => $hb, 'b2' => $hb, 'b3' => ['honew' => 'V', 'site' => '2', 'redcap_data_access_group' => 'site_b'],
                 'a1' => ['site' => '1', 'redcap_data_access_group' => 'site_a']]);
    $askHid = function ($field, array $values, $confined = true) use ($HID) {
        $m = mk($HID, 'alice');
        \REDCap::$confineTo = $confined ? 11 : null;
        $r = ask($m, $field, $values, 'a1', 'alice', 11);
        \REDCap::$confineTo = null;
        return $r;
    };
    $r = $askHid('hmax', ['hmax' => 'V']);
    check('hidden: two site_b records REDCap does not hand alice fill a max of 2 (got ' . json_encode($r) . ')',
        verdict($r) === want('used') && $r['record'] === null);
    $r = $askHid('hmax', ['hmax' => 'V'], false);
    check('hidden: ...as they do when her reads are not confined (got ' . json_encode($r) . ')', verdict($r) === want('used'));
    $r = $askHid('hone', ['hone' => 'V']);
    check('hidden: a rule without "max" finds the value there too, and names no record (got ' . json_encode($r) . ')',
        $TABLE ? (verdict($r) === 'used' && $r['record'] === null && !isset($r['field']))
               : (verdict($r) === 'unknown' && ($r['why'] ?? null) === WHY_UNCOMPARED));
    $r = $askHid('hwith', ['hwith' => 'V', 'site' => '1']);
    check('hidden: with "with", hidden records holding the value and the site in one entry fill a max of 2 (got ' . json_encode($r) . ')',
        verdict($r) === want('used') && $r['record'] === null);
    $r = $askHid('hwith', ['hwith' => 'V', 'site' => '2']);
    check('hidden: ...but one whose rows hold another site is no holder: free (got ' . json_encode($r) . ')', verdict($r) === want('free'));
    $r = $askHid('hdag', ['hdag' => 'V']);
    check('hidden: under scope dag a record of another group is outside the rule (got ' . json_encode($r) . ')', verdict($r) === want('free'));
    $r = $askHid('hdone', ['hdone' => 'V']);
    check('hidden: and so for a rule without "max" (got ' . json_encode($r) . ')', verdict($r) === 'free');
    $r = $askHid('honew', ['honew' => 'V', 'site' => '1']);
    check('hidden: a rule with "with" and no "max": the hidden record\'s rows hold another site, so it is free (got ' . json_encode($r) . ')',
        verdict($r) === ($TABLE ? 'free' : 'unknown'));
    $r = $askHid('honew', ['honew' => 'V', 'site' => '2']);
    check('hidden: ...and at its own site it is used, naming no record (got ' . json_encode($r) . ')',
        $TABLE ? (verdict($r) === 'used' && $r['record'] === null) : verdict($r) === 'unknown');
    if ($INDEX) {
        $m = mk($HID, 'alice');
        $FAKE->pad = 5;
        $r = ask($m, 'hwith', ['hwith' => 'V', 'site' => '2'], 'a1', 'alice', 11);
        check('hidden: a key the index has not dropped (a record getData does not have and the table holds nothing of) is no holder (got ' . json_encode($r) . ')',
            verdict($r) === 'free');
        $m = mk($HID, 'alice');
        $FAKE->pad = 5;
        $r = ask($m, 'hmax', ['hmax' => 'W'], 'a1', 'alice', 11);
        check('hidden: ...nor for a rule without "with" (got ' . json_encode($r) . ')', verdict($r) === 'free');
    }
    $HIDA = $HID;
    $HIDA['a1'][351] = array_merge($HIDA['a1'][351], ['hmax' => 'V', 'hone' => 'V', 'hwith' => 'V', 'hdag' => 'V', 'hdone' => 'V', 'honew2' => 'V']);
    $m = mk($HIDA, 'alice');
    \REDCap::$confineTo = 11;
    $m->redcap_save_record(149, 'a1', 'reg', 351, 11, null, null, 1);
    \REDCap::$confineTo = null;
    $bad = logged($m, 'invalid-id-saved');
    $unc = logged($m, 'uvalidate-unconfigurable');
    $by = function (array $rows) { $o = []; foreach ($rows as $x) $o[$x['field'] ?? implode(',', (array) ($x['fields'] ?? []))] = $x; return $o; };
    $bad = $by($bad);
    if ($TABLE) {
        check('hidden: alice\'s own save is logged over the limit, and as a duplicate without "max", "with" rules too (got ' . json_encode(array_keys($bad)) . ')',
            array_keys($bad) === ['hmax', 'hone', 'hwith', 'honew2'] && $bad['hmax']['reason'] === 'over-limit'
            && $bad['hone']['reason'] === 'duplicate-value' && $bad['hwith']['reason'] === 'over-limit'
            && $bad['honew2']['reason'] === 'duplicate-value');
        check('hidden: ...and no rule problem (got ' . json_encode($unc) . ')', $unc === []);
    }

    // A site_b record at the same visit counts beside alice's own records,
    // and one at another visit does not.
    \REDCap::$dictionary['visit'] = uvf('reg');
    \REDCap::$dictionary['hvis'] = uvf('reg', '@UVUNIQUE={"with":["visit"],"max":2}');
    $vb = ['visit' => '1', 'redcap_data_access_group' => 'site_b'];
    $va = ['visit' => '1', 'redcap_data_access_group' => 'site_a'];
    $HV = rows('hvis', ['b1' => 'V', 'a2' => 'V', 'a3' => 'V', 'a1' => ''], ['b1' => $vb, 'a2' => $va, 'a3' => $va, 'a1' => $va]);
    $askHv = function (array $data) {
        $m = mk($data, 'alice');
        \REDCap::$confineTo = 11;
        $r = ask($m, 'hvis', ['hvis' => 'V', 'visit' => '1'], 'a1', 'alice', 11);
        \REDCap::$confineTo = null;
        return $r;
    };
    $r = $askHv($HV);
    check('hidden: two records of alice\'s group and a site_b record at the visit fill a max of 2 (got ' . json_encode($r) . ')',
        verdict($r) === want('used'));
    $HV1 = $HV;
    unset($HV1['a3']);
    $r = $askHv($HV1);
    check('hidden: ...one of them and that record fill it too (got ' . json_encode($r) . ')', verdict($r) === want('used'));
    $HV2 = $HV1;
    $HV2['b1'][351]['visit'] = '2';
    $r = $askHv($HV2);
    check('hidden: ...but not when the site_b record holds the value at another visit (got ' . json_encode($r) . ')',
        verdict($r) === want('free'));
    $HVA = $HV;
    $HVA['a1'][351]['hvis'] = 'V';
    $m = mk($HVA, 'alice');
    \REDCap::$confineTo = 11;
    $m->redcap_save_record(149, 'a1', 'reg', 351, 11, null, null, 1);
    \REDCap::$confineTo = null;
    $bad = $by(logged($m, 'invalid-id-saved'));
    $unc = $by(logged($m, 'uvalidate-unconfigurable'));
    check('hidden: alice\'s save is logged over the limit, not as a rule problem (got ' . json_encode([$bad, $unc]) . ')',
        !$TABLE || (isset($bad['hvis']) && $bad['hvis']['reason'] === 'over-limit' && !isset($unc['hvis'])));

    // A record getData leaves out because it went between the reads
    // (deleted, its rows gone) is no holder, for staff in no group and for a
    // group user alike.
    $m = mk($HID, 'nurse');
    \REDCap::$hide = ['b1', 'b2'];
    $r = ask($m, 'hmax', ['hmax' => 'V'], 'a1', 'nurse', null);
    check('hidden: for a user in no group, records getData leaves out are no holders (got ' . json_encode($r) . ')', verdict($r) === want('free'));
    $m = mk($HID, 'nurse');
    \REDCap::$hide = ['b1', 'b2'];
    $r = ask($m, 'hone', ['hone' => 'V'], 'a1', 'nurse', null);
    check('hidden: ...nor for a rule without "max" (got ' . json_encode($r) . ')', verdict($r) === 'free');
    $m = mk($HIDA, 'nurse');
    \REDCap::$hide = ['b1', 'b2'];
    $m->redcap_save_record(149, 'a1', 'reg', 351, null, null, null, 1);
    check('hidden: ...nor in the audit of a save by a user in no group (got ' . json_encode(logged($m, 'invalid-id-saved')) . ')',
        logged($m, 'invalid-id-saved') === [] && (!$TABLE || logged($m, 'uvalidate-unconfigurable') === []));
    \REDCap::$dictionary['hown'] = uvf('reg', '@UVUNIQUE={"max":2}');
    $HOWN = rows('hown', ['b1' => 'V', 'a2' => 'V', 'a1' => ''],
                 ['b1' => ['redcap_data_access_group' => 'site_b'], 'a2' => ['redcap_data_access_group' => 'site_a'],
                  'a1' => ['redcap_data_access_group' => 'site_a']]);
    $m = mk($HOWN, 'alice');
    \REDCap::$confineTo = 11;
    \REDCap::$hide = ['a2'];
    $r = ask($m, 'hown', ['hown' => 'V'], 'a1', 'alice', 11);
    \REDCap::$confineTo = null;
    check('hidden: a record of alice\'s own group deleted between the reads is no holder, the site_b one is: one of 2 (got ' . json_encode($r) . ')',
        verdict($r) === want('free'));
    $m = mk($HOWN, 'alice');
    \REDCap::$confineTo = 11;
    $r = ask($m, 'hown', ['hown' => 'V'], 'a1', 'alice', 11);
    \REDCap::$confineTo = null;
    check('hidden: ...and with it handed back, both fill the max (got ' . json_encode($r) . ')', verdict($r) === want('used'));

    // A record deleted between the reads has no rows, so its group is not
    // read either: a failed read of the groups cannot spoil the answer.
    $m = mk($HID, 'alice');
    \REDCap::$confineTo = 11;
    \REDCap::$hide = ['b1', 'b2'];
    $GLOBALS['__FAIL_AMONG'] = '__GROUPID__';
    $r = ask($m, 'hmax', ['hmax' => 'V'], 'a1', 'alice', 11);
    $GLOBALS['__FAIL_AMONG'] = null;
    \REDCap::$confineTo = null;
    check('hidden: records deleted between the reads have no group to read, so a group read that would fail is never made (got ' . json_encode($r) . ')',
        verdict($r) === want('free'));

    // Under scope dag a record getData left out is compared with its group
    // from its __GROUPID__ row: one that joined alice's group after getData
    // read counts there.
    \REDCap::$dictionary['hdlate'] = uvf('reg', '@UVUNIQUE={"scope":"dag","max":2}');
    $HLATE = rows('hdlate', ['a2' => 'V', 'a3' => 'V', 'b1' => 'V', 'a1' => ''],
                  ['a2' => ['redcap_data_access_group' => 'site_a'], 'a3' => ['redcap_data_access_group' => 'site_a'],
                   'b1' => ['redcap_data_access_group' => 'site_b'], 'a1' => ['redcap_data_access_group' => 'site_a']]);
    $m = mk($HLATE, 'alice');
    \REDCap::$confineTo = 11;
    \REDCap::$lateJoin = ['a2'];
    $r = ask($m, 'hdlate', ['hdlate' => 'V'], 'a1', 'alice', 11);
    \REDCap::$confineTo = null;
    check('hidden: under scope dag a record that joined alice\'s group after getData read counts there with a3: 2 of 2 (got ' . json_encode($r) . ')',
        verdict($r) === want('used'));

    // Scope event: a record of another group counts in the event it holds
    // the value in, and only there.
    \REDCap::$events = [351 => 'enrolment_arm_1', 352 => 'visit_arm_1'];
    \REDCap::$dictionary['hev'] = uvf('reg', '@UVUNIQUE={"scope":"event","max":2}');
    \REDCap::$dictionary['hevone'] = uvf('reg', '@UVUNIQUE={"scope":"event"}');
    $g = function ($rec, $grp) { return ['record_id' => $rec, 'redcap_data_access_group' => $grp]; };
    $HEV1 = ['b1' => [351 => $g('b1', 'site_b'), 352 => ['hev' => 'E', 'hevone' => 'E']],
             'b2' => [351 => $g('b2', 'site_b'), 352 => ['hev' => 'E']],
             'a1' => [351 => $g('a1', 'site_a')]];
    $HEV2 = ['b1' => [351 => $g('b1', 'site_b'), 352 => ['hev' => 'E']],
             'b3' => [351 => $g('b3', 'site_b') + ['hev' => 'E', 'hevone' => 'E']],
             'b4' => [351 => $g('b4', 'site_b') + ['hev' => 'E']],
             'a1' => [351 => $g('a1', 'site_a')]];
    $askEv = function (array $data, $field, array $extra = []) {
        $m = mk($data, 'alice');
        if ($GLOBALS['FAKE'] !== null) $GLOBALS['FAKE']->extra = $extra;
        \REDCap::$confineTo = 11;
        $r = ask($m, $field, [$field => 'E'], 'a1', 'alice', 11, [], 352);
        \REDCap::$confineTo = null;
        return $r;
    };
    $r = $askEv($HEV1, 'hev');
    check('hidden event: two site_b records holding the value in the event fill a max of 2 (got ' . json_encode($r) . ')', verdict($r) === want('used'));
    $r = $askEv($HEV1, 'hevone');
    check('hidden event: ...and one is found by a rule without "max" (got ' . json_encode($r) . ')',
        $TABLE ? (verdict($r) === 'used' && $r['record'] === null) : verdict($r) === 'unknown');
    $r = $askEv($HEV2, 'hev', ['b3']);
    check('hidden event: records holding it in another event are no holders: one of 2, though the index still names one (got ' . json_encode($r) . ')',
        verdict($r) === want('free'));
    $r = $askEv($HEV2, 'hevone', ['b3']);
    check('hidden event: ...nor for a rule without "max" (got ' . json_encode($r) . ')', verdict($r) === ($TABLE ? 'free' : 'unknown'));
    \REDCap::$events = [351 => 'enrolment_arm_1'];

    // "also": a hidden record holding the value only in an "also" field.
    \REDCap::$dictionary['halt'] = uvf('reg');
    \REDCap::$dictionary['hal'] = uvf('reg', '@UVUNIQUE={"also":["halt"]}');
    \REDCap::$dictionary['halm'] = uvf('reg', '@UVUNIQUE={"also":["halt"],"max":2}');
    $HAL = rows('halt', ['b1' => 'V', 'b2' => 'V', 'a1' => ''],
                ['b1' => ['redcap_data_access_group' => 'site_b'], 'b2' => ['redcap_data_access_group' => 'site_b'],
                 'a1' => ['redcap_data_access_group' => 'site_a']]);
    foreach (['hal' => 'a rule without "max"', 'halm' => 'a max of 2'] as $f => $what) {
        $m = mk($HAL, 'alice');
        \REDCap::$confineTo = 11;
        $r = ask($m, $f, [$f => 'V'], 'a1', 'alice', 11);
        \REDCap::$confineTo = null;
        check('hidden also: site_b records holding the value in the "also" field count for ' . $what . ' (got ' . json_encode($r) . ')',
            $f === 'hal' ? (!$TABLE || verdict($r) === 'used') : verdict($r) === want('used'));
    }

    // A read of the hidden records' rows that fails is no count, and says
    // so: it is not "another Data Access Group", and never "free".
    $askFail = function ($field, array $values, $failing) use ($HID) {
        $m = mk($HID, 'alice');
        $GLOBALS['__FAIL_AMONG'] = $failing;
        \REDCap::$confineTo = 11;
        $r = ask($m, $field, $values, 'a1', 'alice', 11);
        \REDCap::$confineTo = null;
        $GLOBALS['__FAIL_AMONG'] = null;
        return $r;
    };
    foreach (['hmax' => 'their value', '__GROUPID__' => 'their group'] as $failing => $what) {
        $r = $askFail('hmax', ['hmax' => 'V'], $failing);
        check('hidden read fails: a read of ' . $what . ' that fails is could not check, as a failed read (got ' . json_encode($r) . ')',
            verdict($r) === 'unknown' && ($r['why'] ?? null) === WHY_UNREAD);
    }
    $r = $askFail('hwith', ['hwith' => 'V', 'site' => '1'], 'site');
    check('hidden read fails: and so is a read of their "with" rows that fails (got ' . json_encode($r) . ')',
        verdict($r) === 'unknown' && ($r['why'] ?? null) === WHY_UNREAD);
    $r = $askFail('hone', ['hone' => 'V'], 'hone');
    check('hidden read fails: for a rule without "max" too, in its own words (got ' . json_encode($r) . ')',
        !$TABLE || (verdict($r) === 'unknown' && ($r['why'] ?? null) === 'the saved values could not be compared just now'));
    // ...unless the records the caller can read already fill max.
    $askHvFail = function (array $data) {
        $m = mk($data, 'alice');
        $GLOBALS['__FAIL_AMONG'] = 'hvis';
        \REDCap::$confineTo = 11;
        $r = ask($m, 'hvis', ['hvis' => 'V', 'visit' => '1'], 'a1', 'alice', 11);
        \REDCap::$confineTo = null;
        $GLOBALS['__FAIL_AMONG'] = null;
        return $r;
    };
    $r = $askHvFail($HV);
    check('hidden read fails: two records of alice\'s group fill a max of 2 whatever the failed read of the site_b one (got ' . json_encode($r) . ')',
        verdict($r) === want('used'));
    $r = $askHvFail($HV1);
    check('hidden read fails: ...one of them does not (got ' . json_encode($r) . ')',
        verdict($r) === 'unknown' && ($r['why'] ?? null) === WHY_UNREAD);
    $m = mk($HVA, 'alice');
    $GLOBALS['__FAIL_AMONG'] = 'hvis';
    \REDCap::$confineTo = 11;
    $m->redcap_save_record(149, 'a1', 'reg', 351, 11, null, null, 1);
    \REDCap::$confineTo = null;
    $GLOBALS['__FAIL_AMONG'] = null;
    $bad = $by(logged($m, 'invalid-id-saved'));
    check('hidden read fails: and alice\'s save of a value they fill is logged over the limit (got ' . json_encode($bad) . ')',
        !$TABLE || (isset($bad['hvis']) && $bad['hvis']['reason'] === 'over-limit'));
    $m = mk($HIDA, 'alice');
    $GLOBALS['__FAIL_AMONG'] = '__GROUPID__';
    \REDCap::$confineTo = 11;
    $m->redcap_save_record(149, 'a1', 'reg', 351, 11, null, null, 1);
    \REDCap::$confineTo = null;
    $GLOBALS['__FAIL_AMONG'] = null;
    $unc = $by(logged($m, 'uvalidate-unconfigurable'));
    check('hidden read fails: the audit logs rule problems that do not speak of another group (got ' . json_encode($unc) . ')',
        !$TABLE || (isset($unc['hmax'], $unc['hone']) && $unc['hmax']['why'] === AUDIT_WHY . WHY_UNREAD
            && $unc['hone']['why'] === 'the saved values could not be read to compare with'));

    // A failed read stays a failed read when a later chunk reads: 19 site_b
    // records hold the value at site 1. Without the data table's index the
    // first chunk is 18 of them, and its group read fails; the 19th reads in
    // the next chunk, which leaves the count short of max.
    $two = [];
    $twoMore = [];
    for ($i = 1; $i <= 19; $i++) {
        $two[sprintf('b%02d', $i)] = 'V';
        $twoMore[sprintf('b%02d', $i)] = ['site' => '1', 'redcap_data_access_group' => 'site_b'];
    }
    $two['a0'] = '';
    $twoMore['a0'] = ['site' => '1', 'redcap_data_access_group' => 'site_a'];
    $m = mk(rows('hwith', $two, $twoMore), 'alice');
    $GLOBALS['__FAIL_AMONG'] = '__GROUPID__';
    // The first such read asks which group a0 is in (recordGroupRefusal): it
    // fails too, and the export answers instead.
    $GLOBALS['__FAIL_LEFT'] = 2;
    \REDCap::$confineTo = 11;
    $r = ask($m, 'hwith', ['hwith' => 'V', 'site' => '1'], 'a0', 'alice', 11);
    \REDCap::$confineTo = null;
    $GLOBALS['__FAIL_AMONG'] = null;
    unset($GLOBALS['__FAIL_LEFT']);
    check('hidden read fails: one failed group read is could not check, whatever the later reads find (got ' . json_encode($r) . ')',
        verdict($r) === 'unknown' && ($r['why'] ?? null) === WHY_UNREAD);
    // Records the index pages could not read are read again when the data
    // table finishes the count. Under caseSensitive the index names the 230
    // records holding "v" too; the count turns them down, page after page,
    // until the table takes over and names a2 and b1, and b1's group read,
    // which failed on the first page, now works: two of 3.
    if ($INDEX) {
        \REDCap::$dictionary['hcs'] = uvf('reg', '@UVUNIQUE={"max":3,"caseSensitive":true}');
        $cs = ['a2' => 'V', 'b1' => 'V', 'a1' => ''];
        $more = ['a2' => ['redcap_data_access_group' => 'site_a'], 'b1' => ['redcap_data_access_group' => 'site_b'],
                 'a1' => ['redcap_data_access_group' => 'site_a']];
        for ($i = 1; $i <= 230; $i++) {
            $cs[sprintf('c%03d', $i)] = 'v';
            $more[sprintf('c%03d', $i)] = ['redcap_data_access_group' => 'site_b'];
        }
        $m = mk(rows('hcs', $cs, $more), 'alice');
        $GLOBALS['__FAIL_AMONG'] = '__GROUPID__';
        $GLOBALS['__FAIL_LEFT'] = 2;
        \REDCap::$confineTo = 11;
        $r = ask($m, 'hcs', ['hcs' => 'V'], 'a1', 'alice', 11);
        \REDCap::$confineTo = null;
        $GLOBALS['__FAIL_AMONG'] = null;
        $pages = count($FAKE->callsOf());
        check('hidden read fails: a read the index pages lost is made again by the data table: two of 3 (got ' . json_encode([$r, $pages]) . ')',
            verdict($r) === 'free' && $pages === 11);
    }

    // Records the data table named that went between the reads hold no rows,
    // so their group is never read, and a group read that would fail
    // changes nothing.
    foreach (['hmax' => want('free'), 'hone' => 'free'] as $pf => $pw) {
        $m = mk($HID, 'nurse');
        \REDCap::$hide = ['b1', 'b2'];
        $GLOBALS['__FAIL_AMONG'] = '__GROUPID__';
        $r = ask($m, $pf, [$pf => 'V'], 'a1', 'nurse', null);
        $GLOBALS['__FAIL_AMONG'] = null;
        check('hidden gone: ' . $pf . ' reads no group for records that left no rows, so a failing group read is never made (got ' . json_encode($r) . ')',
            verdict($r) === $pw);
    }
    // The data table hands back the rows of every record whose name matches
    // by its collation: asked for X1, which REDCap leaves out for alice, it
    // also returns the rows of x1, the record she is checking. Only X1's
    // rows are read, so x1 is not its own duplicate.
    $XC = ['X1' => [351 => ['record_id' => 'X1', 'honew' => 'V', 'site' => '2', 'redcap_data_access_group' => 'site_b']],
           'x1' => [351 => ['record_id' => 'x1', 'honew' => 'V', 'site' => '1', 'redcap_data_access_group' => 'site_a']]];
    $m = mk($XC, 'alice');
    \REDCap::$confineTo = 11;
    $r = ask($m, 'honew', ['honew' => 'V', 'site' => '1'], 'x1', 'alice', 11);
    \REDCap::$confineTo = null;
    check('hidden case: the rows of the record checked, which the collation hands back for X1, are not read as a duplicate (got ' . json_encode($r) . ')',
        verdict($r) === ($TABLE ? 'free' : 'unknown'));
    // Under scope dag a new record with no group named is in no group, and
    // the hidden site_b records stay outside the rule.
    foreach (['hdag' => want('free'), 'hdone' => 'free'] as $pf => $pw) {
        $m = mk($HID, 'alice');
        \REDCap::$confineTo = 11;
        $r = ask($m, $pf, [$pf => 'V'], 'n9', 'alice', null);
        \REDCap::$confineTo = null;
        check('hidden no group: under scope dag ' . $pf . ' on a new record in no group leaves the hidden site_b records out (got ' . json_encode($r) . ')',
            verdict($r) === $pw);
    }

    // A hidden record whose row is a Missing Data Code with the typed
    // value's key (the index ignores letter case) holds nothing.
    Project::$codes = 'NA';
    \REDCap::$dictionary['hcode'] = uvf('reg', '@UVUNIQUE={"max":2}');
    $HC = rows('hcode', ['b1' => 'NA', 'b2' => 'NA', 'a1' => ''],
               ['b1' => ['redcap_data_access_group' => 'site_b'], 'b2' => ['redcap_data_access_group' => 'site_b'],
                'a1' => ['redcap_data_access_group' => 'site_a']]);
    $m = mk($HC, 'alice');
    \REDCap::$confineTo = 11;
    $r = ask($m, 'hcode', ['hcode' => 'na'], 'a1', 'alice', 11);
    \REDCap::$confineTo = null;
    check('hidden codes: two site_b records holding the code "NA" leave room for "na" (got ' . json_encode($r) . ')', verdict($r) === want('free'));
    Project::$codes = '';
    \REDCap::$groups = [];

    // ---- 15) caseSensitive through the index ---------------------------------------------
    // The index ignores letter case, so under caseSensitive it names records
    // the count turns down. After 10 such pages the data table counts.
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'csx' => uvf('reg', '@UVUNIQUE={"caseSensitive":true,"max":3}')];
    $vals = [];
    for ($i = 1; $i <= 400; $i++) $vals[(string) $i] = 'ABC';
    foreach (['Z1', 'Z2', 'Z3', 'Z4'] as $z) $vals[$z] = 'abc';
    $CSX = rows('csx', $vals);
    $m = mk($CSX);
    $r = ask($m, 'csx', ['csx' => 'abc'], '999');
    check('case pages: four records hold "abc" exactly behind 400 that hold "ABC": a max of 3 is full (got ' . json_encode($r) . ')',
        verdict($r) === want('used'));
    if ($INDEX) {
        check('case pages: ...after the first page and 10 more, then one read of the data table (got ' . count($FAKE->callsOf()) . ' pages)',
            count($FAKE->callsOf('field')) === 11 && count($GLOBALS['__TABLE_READS']) === 1);
    }
    $m = mk($CSX);
    $m->redcap_save_record(149, 'Z4', 'reg', 351, null, null, null, 1);
    $bad = logged($m, 'invalid-id-saved');
    check('case pages: the audit of Z4 logs it over the limit, not a rule problem (got ' . json_encode($bad) . ')',
        !$TABLE || (count($bad) === 1 && $bad[0]['reason'] === 'over-limit' && logged($m, 'uvalidate-unconfigurable') === []));
    // The holders the index's pages confirmed stay counted when the data
    // table finishes the count: it reads back only the records left.
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'csy' => uvf('reg', '@UVUNIQUE={"caseSensitive":true,"max":3}')];
    $vals = ['A1' => 'abc', 'A2' => 'abc'];
    for ($i = 1; $i <= 300; $i++) $vals[sprintf('m%03d', $i)] = 'ABC';
    $vals['z1'] = 'abc';
    $m = mk(rows('csy', $vals));
    $r = ask($m, 'csy', ['csy' => 'abc'], '999');
    check('case pages: A1 and A2 on the first page, then 10 pages of "ABC", then z1 from the data table fill a max of 3 (got ' . json_encode($r) . ')',
        verdict($r) === want('used'));
    if ($INDEX) {
        $last = end(\REDCap::$recordReads);
        check('case pages: ...and the table\'s read asks only for z1, not A1 and A2 again (got ' . json_encode($last) . ')',
            count($GLOBALS['__TABLE_READS']) === 1 && $last === ['z1']);
    }

    // ---- 16) the audit of branches with different limits -------------------------------
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'arm' => uvf('reg'),
        'bspec' => uvf('reg', '@UVUNIQUE={"when":"[arm]=\'1\'","max":2} @UVUNIQUE={"when":"[arm]=\'2\'","max":5}')];
    $m = mk($BR);
    $m->redcap_save_record(149, '1', 'reg', 351, null, null, null, 1);
    $bad = logged($m, 'invalid-id-saved');
    check('audit branches: in the branch of max 2, three other holders log it over the limit of 2 (got ' . json_encode($bad) . ')',
        !$TABLE || (count($bad) === 1 && $bad[0]['reason'] === 'over-limit' && ($bad[0]['max'] ?? null) === '2'));
    $m = mk($BR);
    $m->redcap_save_record(149, '3', 'reg', 351, null, null, null, 1);
    check('audit branches: in the branch of max 5 the same three log nothing',
        logged($m, 'invalid-id-saved') === [] && (!$TABLE || logged($m, 'uvalidate-unconfigurable') === []));

    // ---- 17) repeating entries -----------------------------------------------------------
    // A composite entry keys each repeat instance with the event's row
    // merged under it (LookupIndex::compositeMaterials); the module tells the
    // index which forms and events repeat (compositeRepOf). The fake index
    // keys them with the real code, so a wrong map loses the holders of
    // later instances in the --index run.
    \REDCap::$rights['nurse']['forms'] += ['visits' => '1', 'visit2' => '1'];
    \REDCap::$events = [351 => 'enrolment_arm_1', 352 => 'visit_arm_1'];
    \REDCap::$repeating = [351 => ['visits' => ''], 352 => 'WHOLE'];
    \REDCap::$dictionary = ['record_id' => uvf('reg'), 'site' => uvf('reg'),
                            'rv' => uvf('visits', '@UVUNIQUE={"with":["site"],"max":2}'),
                            'ev' => uvf('visit2', '@UVUNIQUE={"scope":"event","max":2}')];
    $REP = [
        'r1' => [351 => ['record_id' => 'r1', 'site' => '1'], 'repeat_instances' => [351 => ['visits' => [1 => ['rv' => 'R'], 2 => ['rv' => 'Q']]]]],
        'r2' => [351 => ['record_id' => 'r2', 'site' => '1'], 'repeat_instances' => [351 => ['visits' => [1 => ['rv' => 'Q'], 2 => ['rv' => 'R']]]]],
        'r3' => [351 => ['record_id' => 'r3', 'site' => '1'], 'repeat_instances' => [351 => ['visits' => [3 => ['rv' => 'R']]]]],
        'r4' => [351 => ['record_id' => 'r4', 'site' => '2'], 'repeat_instances' => [351 => ['visits' => [2 => ['rv' => 'R']]]]],
        'e1' => [351 => ['record_id' => 'e1'], 'repeat_instances' => [352 => ['' => [1 => ['ev' => 'E']]]]],
        'e2' => [351 => ['record_id' => 'e2'], 'repeat_instances' => [352 => ['' => [2 => ['ev' => 'E']]]]],
        'e3' => [351 => ['record_id' => 'e3'], 'repeat_instances' => [352 => ['' => [3 => ['ev' => 'e ']]]]],
    ];
    $r = ask(mk($REP), 'rv', ['rv' => 'R', 'site' => '1'], 'r1', 'nurse', null, [], 351, 'visits');
    check('repeats: instances 2 and 3 of a repeating form, with the site on the event\'s row, fill a max of 2 (got ' . json_encode($r) . ')',
        verdict($r) === want('used'));
    $r = ask(mk($REP), 'rv', ['rv' => 'R', 'site' => '2'], 'r9', 'nurse', null, [], 351, 'visits');
    check('repeats: at site 2 one record holds it (got ' . json_encode($r) . ')', verdict($r) === want('free'));
    $r = ask(mk($REP), 'ev', ['ev' => 'E'], 'e1', 'nurse', null, [], 352, 'visit2');
    check('repeats: instances 2 and 3 of a repeating event fill a max of 2 in that event (got ' . json_encode($r) . ')',
        verdict($r) === want('used'));
    if ($INDEX) {
        $m = mk($REP);
        ask($m, 'rv', ['rv' => 'R', 'site' => '1'], 'r1', 'nurse', null, [], 351, 'visits');
        $c = $FAKE->callsOf('composite');
        check('repeats: the index is told that rv repeats on visits in event 351, site only where the whole event 352 does (got ' . json_encode($c[0]['def']['rep'] ?? null) . ')',
            count($c) === 1 && ($c[0]['def']['rep'] ?? null) === ['rv' => ['351' => 'visits', '352' => ''], 'site' => ['352' => '']]);
        $m = mk($REP);
        ask($m, 'ev', ['ev' => 'E'], 'e1', 'nurse', null, [], 352, 'visit2');
        $c = $FAKE->callsOf('composite');
        check('repeats: ...and that ev repeats with the whole of event 352 (got ' . json_encode($c[0]['def']['rep'] ?? null) . ')',
            count($c) === 1 && ($c[0]['def']['rep'] ?? null) === ['ev' => ['352' => '']]);
    }
    // A record getData leaves out is built from its rows entry by entry
    // (beyondReachNodes), and holds the value only where one entry has it
    // with the "with" values. The data table's tests let these records
    // through, since they look at rows, not entries: the value in one entry
    // and the site, or the visit's site, in another. Under scope event only
    // the event's entries count, though another event has the value and the
    // site together.
    \REDCap::$dictionary['pw'] = uvf('reg', '@UVUNIQUE={"with":["site"],"max":2}');
    \REDCap::$dictionary['vs'] = uvf('visits');
    \REDCap::$dictionary['rw'] = uvf('visits', '@UVUNIQUE={"scope":"event","with":["vs"],"max":2}');
    $SPLIT = [];
    foreach (['p1', 'p2'] as $p) {
        $SPLIT[$p] = [351 => ['record_id' => $p, 'pw' => 'P', 'site' => '1'],
                      'repeat_instances' => [352 => ['' => [1 => ['site' => '2']]]]];
    }
    foreach (['w1', 'w2'] as $p) {
        $SPLIT[$p] = [351 => ['record_id' => $p],
                      'repeat_instances' => [351 => ['visits' => [1 => ['rw' => 'R', 'vs' => '1'], 2 => ['rw' => 'Q', 'vs' => '2']]],
                                             352 => ['' => [1 => ['rw' => 'R', 'vs' => '2']]]]];
    }
    $SPLIT['z1'] = [351 => ['record_id' => 'z1']];
    $m = mk($SPLIT);
    \REDCap::$lateJoin = ['p1', 'p2'];
    $r = ask($m, 'pw', ['pw' => 'P', 'site' => '2'], 'z1', 'nurse', null, [], 351, 'reg');
    check('split entries: records getData leaves out, with the value at one visit and site 2 at another, hold nothing at site 2 (got ' . json_encode($r) . ')',
        verdict($r) === ($TABLE ? 'free' : 'unknown'));
    $m = mk($SPLIT);
    \REDCap::$lateJoin = ['p1', 'p2'];
    $r = ask($m, 'pw', ['pw' => 'P', 'site' => '1'], 'z1', 'nurse', null, [], 351, 'reg');
    check('split entries: ...and fill a max of 2 at site 1 (got ' . json_encode($r) . ')', verdict($r) === want('used'));
    $m = mk($SPLIT);
    \REDCap::$lateJoin = ['w1', 'w2'];
    $r = ask($m, 'rw', ['rw' => 'R', 'vs' => '2'], 'z1', 'nurse', null, [], 351, 'visits');
    check('split entries: under scope event, records whose instances in the event part the value from the site hold nothing there, though event 352 has both (got ' . json_encode($r) . ')',
        verdict($r) === ($TABLE ? 'free' : 'unknown'));
    $m = mk($SPLIT);
    \REDCap::$lateJoin = ['w1', 'w2'];
    $r = ask($m, 'rw', ['rw' => 'R', 'vs' => '2'], 'z1', 'nurse', null, [], 352, 'visits');
    check('split entries: ...and in event 352 they fill a max of 2 (got ' . json_encode($r) . ')', verdict($r) === want('used'));
    // A signed-in user is answered only about a field of the form they have
    // open, as a survey is: the branch and the "with" values are read in that
    // page's event and instance, which a form not open there has not shown.
    $r = ask(mk($REP), 'rv', ['rv' => 'R', 'site' => '1'], 'r1');
    check('repeats: a field of another form than the one open is not answered, though the user may open both (got ' . json_encode($r) . ')',
        $r === ['error' => 'not a checkable field']);
    \REDCap::$repeating = null;
    \REDCap::$events = [351 => 'enrolment_arm_1'];

    // ---- 18) the cron asks ahead for what the lookups ask (lookupPrebuild) --------------
    // A field is built before anyone types in it only when the cron asks for
    // the very entry a lookup asks for: the same fields, number marks and
    // composite definitions. Another spec would be built for nothing, and
    // built again at the first lookup (LookupIndex::want).
    if ($INDEX) {
        \REDCap::$groups = [11 => 'site_a'];
        \REDCap::$dictionary = ['record_id' => uvf('reg'), 'site' => uvf('reg'),
            'p1' => uvf('reg', '@UVUNIQUE'),
            'p2' => ['text_validation_type_or_show_slider_number' => 'number'] + uvf('reg', '@UVUNIQUE={"also":["p3"]}'),
            'p3' => ['text_validation_type_or_show_slider_number' => 'number'] + uvf('reg'),
            'p4' => uvf('reg', '@UVUNIQUE={"with":["site"]}'),
            'm1' => uvf('reg', '@UVUNIQUE={"max":3}'),
            'm2' => uvf('reg', '@UVUNIQUE={"with":["site"],"max":2}'),
            'm3' => uvf('reg', '@UVUNIQUE={"scope":"dag","max":2}'),
            'm4' => uvf('reg', '@UVUNIQUE={"also":["p5"],"max":2}'), 'p5' => uvf('reg'),
            'm5' => uvf('reg', '@UVUNIQUE={"max":600}')];
        $PB = rows('p1', ['1' => 'A', '2' => 'B'], ['1' => ['site' => 'S1'], '2' => ['site' => 'S2']]);
        $m = mk($PB);
        foreach (['p1', 'p2', 'p4', 'm1', 'm2', 'm3', 'm4'] as $f) {
            $r = ask($m, $f, [$f => $f === 'p2' ? '7' : 'V', 'site' => 'S1'], '1');
            check('prebuild: the lookup of ' . $f . ' answers (got ' . json_encode($r) . ')', isset($r['used']));
        }
        // A "max" past the live limit answers before any read: nothing to ask ahead.
        ask($m, 'm5', ['m5' => 'V'], '1');
        $norm = function (array $d) {
            $rm = new \ReflectionMethod(\INSPIRE\UniversalValidator\Scan\LookupIndex::class, 'compositeDef');
            $rm->setAccessible(true);
            return json_encode($rm->invoke(null, $d));
        };
        $asked = [];
        foreach ($FAKE->asked as $a) foreach ($a[1] as $f => $mk) $asked[(int) $a[0] . '|' . $f . '|' . json_encode($mk)] = true;
        foreach ($FAKE->callsOf('field') as $c) $asked[$c['pid'] . '|' . $c['field'] . '|' . json_encode($c['mark'])] = true;
        foreach ($FAKE->callsOf('composite') as $c) $asked[$c['pid'] . '|' . $norm($c['def'])] = true;
        $wants = (function () { return $this->lookupIndexWants(149); })->call($m);
        $ahead = [];
        foreach ($wants as $p => $w) {
            foreach (isset($w['fields']) ? $w['fields'] : [] as $f => $mk) $ahead[$p . '|' . $f . '|' . json_encode($mk)] = true;
            foreach (isset($w['defs']) ? $w['defs'] : [] as $d) $ahead[$p . '|' . $norm($d)] = true;
        }
        check('prebuild: every entry the lookups asked for is asked ahead (missing ' . json_encode(array_keys(array_diff_key($asked, $ahead))) . ')',
            $asked && array_diff_key($asked, $ahead) === []);
        check('prebuild: ...and nothing the lookups do not ask for (extra ' . json_encode(array_keys(array_diff_key($ahead, $asked))) . ')',
            array_diff_key($ahead, $asked) === []);
        check('prebuild: ...a number field under its mark, a key with "with" or a group as a composite entry, with "max" and without (UNIQUE-8)',
            isset($ahead['149|p2|"point"']) && isset($ahead['149|p3|"point"']) && isset($ahead['149|p5|null'])
            && count(array_filter(array_keys($ahead), function ($k) { return strpos($k, '149|{') === 0; })) === 3);
        // The lap: every project the module is on in, once per LOOKUP_PREBUILD_EVERY.
        $FAKE->wants = [];
        $m->systemSettings = [];
        $m->enabledProjects = [149, '7', 'x', 149];
        $lap = function () use ($m, $FAKE) {
            return (function () use ($FAKE) { return $this->lookupPrebuild($FAKE, time() + 60); })->call($m);
        };
        $o = $lap();
        check('prebuild lap: each project once (got ' . json_encode($o) . ')',
            $o['projects'] === 2 && $o['entries'] > 0 && in_array(149, array_column($FAKE->wants, 0), true));
        check('prebuild lap: ...the lap is over, and when it ended is kept',
            (string) ($m->systemSettings[UniversalValidator::LOOKUP_PREBUILD_CURSOR] ?? '') === '0'
            && abs((int) ($m->systemSettings[UniversalValidator::LOOKUP_PREBUILD_AT] ?? 0) - time()) < 5);
        $n0 = count($FAKE->wants);
        $o = $lap();
        check('prebuild lap: no project again before LOOKUP_PREBUILD_EVERY (got ' . json_encode($o) . ')',
            $o['projects'] === 0 && count($FAKE->wants) === $n0);
        $m->systemSettings[UniversalValidator::LOOKUP_PREBUILD_AT] = (string) (time() - UniversalValidator::LOOKUP_PREBUILD_EVERY - 1);
        $o = $lap();
        check('prebuild lap: ...and a new lap after it (got ' . json_encode($o) . ')', $o['projects'] === 2);
        $m->systemSettings[UniversalValidator::LOOKUP_PREBUILD_AT] = '100';
        $o = (function () use ($FAKE) { return $this->lookupPrebuild($FAKE, time() - 1); })->call($m);
        check('prebuild lap: a run with no time left reads no project, and the lap is not over (got ' . json_encode($o) . ')',
            $o['projects'] === 0 && (string) $m->systemSettings[UniversalValidator::LOOKUP_PREBUILD_AT] === '100');
        $m->systemSettings[UniversalValidator::LOOKUP_PREBUILD_CURSOR] = '7';
        $o = $lap();
        check('prebuild lap: a lap cut short goes on after its last project, however recent the last lap (got ' . json_encode($o) . ')',
            $o['projects'] === 1);
        $m->enabledProjects = 'throw';
        $m->systemSettings[UniversalValidator::LOOKUP_PREBUILD_AT] = '0';
        $threw = false;
        try { $o = $lap(); } catch (\Throwable $e) { $threw = true; }
        check('prebuild lap: a project list that cannot be read stops nothing', !$threw && $o['projects'] === 0);
        $m->enabledProjects = [7, 149];
        $FAKE->wantThrows = true;
        try { $o = $lap(); } catch (\Throwable $e) { $threw = true; }
        $FAKE->wantThrows = false;
        check('prebuild lap: a project whose entries cannot be written is passed over, and the lap goes on (got ' . json_encode($o) . ')',
            !$threw && $o['projects'] === 2);
    }

    echo "unique_max_php: $n checks, $fail failure(s)" . ($TABLE ? ($INDEX ? ' through the lookup index' : '') : ' without the data table') . "\n";
    if ($TABLE && !$INDEX) {
        foreach (['--no-table', '--index'] as $mode) {
            passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $mode, $rc);
            if ($rc !== 0) $fail++;
        }
    }
    exit($fail ? 1 : 0);
}
