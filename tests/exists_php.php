<?php
/**
 * exists_php.php — @UVEXISTS on the server (2.3.0).
 *
 * Pins:
 *   - the grammar and the dictionary hooks (what a lookup may name),
 *   - the page config: where the rule looks never reaches the browser,
 *   - the exists-check endpoint: found / not-found / unknown, exact and
 *     trimmed comparison of stored values, dates typed as shown, a narrowed
 *     miss confirmed by a full read, every failure answering unknown, the
 *     survey opt-in with its Identifier refusal (fail closed), the signed-in
 *     throttle and form-rights gate, the DAG-masked record echo,
 *   - the post-save audit: not-found logged as type exists, an unreadable
 *     lookup reported as a rule problem and never as a pass,
 *   - the scan: one read of the searched field per rule and request, and a
 *     group-confined scan reporting a cross-group rule as not evaluated.
 *   - the 2.3.0 review fixes: the page's branch values pick the branch, a
 *     DAG-confined read never answers "not found", exact storage kinds, the
 *     durable scan's coverage, the index's size, the caller's record must be
 *     in their group, the survey whole-field read budget, survey-safe errors,
 *     scan mode carried per call, fields the page leaves out read as saved,
 *     and the reverse dependencies of "match" fields.
 *
 * Run:  php tests/exists_php.php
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
        public $subSettings = [];
        public $projectSettings = [];
        public $systemSettings = [];
        public $projectIdReturn = null;
        public function getSubSettings($k, $pid = null) {
            $e = ($pid !== null && $pid !== '') ? $pid : $this->projectIdReturn;
            return $e ? $this->subSettings : [];
        }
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
        /** The rate-bucket table only, as in hook_php.php. */
        public $rateBuckets = [];
        public $lastInsertId = 0;
        public $queryThrows = false;
        public function query($sql, $params = []) {
            if ($this->queryThrows) throw new \RuntimeException('no table');
            if (strpos($sql, 'SELECT LAST_INSERT_ID()') !== false) return [[$this->lastInsertId]];
            if (strpos($sql, 'SELECT ROW_COUNT()') !== false) return [[1]];
            if (strpos($sql, 'uv_rate_bucket') !== false && strpos($sql, 'INSERT') === 0) {
                $k = (int) $params[0] . '|' . (int) $params[1];
                $this->rateBuckets[$k] = isset($this->rateBuckets[$k]) ? $this->rateBuckets[$k] + 1 : 1;
                $this->lastInsertId = $this->rateBuckets[$k];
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
            return \raw_rights(isset($all[$this->n]) ? $all[$this->n] + ['group_id' => \REDCap::$group] : null);
        }
    }
}

namespace {
    require_once __DIR__ . '/support/raw_rights.php';
    /**
     * getData honours project_id, records, events and a simple filterLogic
     * ("[f] = 'v' and ..."). $narrowLies makes a FILTERED read wrongly come back
     * empty (a build whose filter misses a stored value); $failFull makes the
     * unfiltered read throw; $failAll makes every read throw.
     */
    class REDCap {
        public static $data = [];
        public static $dictionary = [];
        public static $rights = [];
        public static $group = null;         // the group of the person asking, in their own rights as in REDCap
        public static $events = [351 => 'enrolment_arm_1', 352 => 'visit_arm_1'];
        public static $groups = [7 => 'north', 8 => 'south'];
        public static $calls = [];
        public static $narrowLies = false;
        public static $failFull = false;
        public static $failAll = false;
        /** A build that hands back every event although one was asked for. */
        public static $ignoreEvents = false;
        /** Reads confined to one Data Access Group, as for a user in that group. */
        public static $confineTo = null;
        public static function reset() {
            self::$calls = [];
            self::$narrowLies = self::$failFull = self::$failAll = self::$ignoreEvents = false;
            self::$confineTo = null;
        }
        private static function dagOf(array $node) {
            foreach ($node as $k => $v) {
                if ($k !== 'repeat_instances' && is_array($v) && isset($v['redcap_data_access_group'])) return $v['redcap_data_access_group'];
            }
            return '';
        }
        public static function getData($p) {
            self::$calls[] = $p;
            if ((int) ($p['project_id'] ?? 0) !== 149) throw new \RuntimeException('wrong project');
            if (self::$failAll) throw new \RuntimeException('simulated failure value=SECRET');
            $filtered = isset($p['filterLogic']) && $p['filterLogic'] !== '';
            if ($filtered && self::$narrowLies) return [];
            if (!$filtered && self::$failFull && empty($p['records'])) throw new \RuntimeException('simulated full-read failure');
            $out = [];
            foreach (self::$data as $rec => $node) {
                if (self::$confineTo !== null && self::dagOf($node) !== self::$confineTo) continue;
                if (!empty($p['records']) && !in_array((string) $rec, array_map('strval', $p['records']), true)) continue;
                if (!empty($p['events']) && !self::$ignoreEvents) {
                    $keep = array_map('strval', $p['events']);
                    $n2 = [];
                    foreach ($node as $k => $v) {
                        if ($k === 'repeat_instances') {
                            foreach ($v as $ev => $byForm) if (in_array((string) $ev, $keep, true)) $n2['repeat_instances'][$ev] = $byForm;
                        } elseif (in_array((string) $k, $keep, true)) {
                            $n2[$k] = $v;
                        }
                    }
                    if (!$n2) continue;
                    $node = $n2;
                }
                if ($filtered && !self::matchesFilter($node, $p['filterLogic'])) continue;
                $out[$rec] = $node;
            }
            return $out;
        }
        private static function matchesFilter(array $node, $logic) {
            // The three clause forms the module writes, as REDCap reads them.
            preg_match_all("/(lower\\()?\\[([a-z0-9_]+)\\]\\)? = (?:'([^']*)'|(-?[0-9.]+))/", $logic, $mm, PREG_SET_ORDER);
            $match = (function ($row, $c) {
                    if (!isset($row[$c[2]]) || is_array($row[$c[2]])) return false;
                    $s = (string) $row[$c[2]];
                    if (isset($c[4]) && $c[4] !== '') return is_numeric(trim($s)) && (float) trim($s) == (float) $c[4];
                    return $c[1] !== '' ? strtolower($s) === $c[3] : $s === $c[3];
                });
            $rows = [];
            foreach ($node as $k => $v) {
                if ($k === 'repeat_instances') {
                    foreach ($v as $ev => $byForm) foreach ($byForm as $byInst) foreach ($byInst as $row) {
                        $rows[] = array_merge(isset($node[$ev]) ? $node[$ev] : [], $row);
                    }
                } else {
                    $rows[] = $v;
                }
            }
            foreach ($rows as $row) {
                $ok = true;
                foreach ($mm as $c) if (!$match($row, $c)) { $ok = false; break; }
                if ($ok) return true;
            }
            return false;
        }
        public static $dictionaryReads = 0;
        public static function getDataDictionary($pid, $f = 'array') {
            if (!$pid) throw new \RuntimeException('needs pid');
            self::$dictionaryReads++;
            return self::$dictionary;
        }
        public static function getEventNames($unique = false, $assoc = false, $id = null) { return self::$events; }
        public static function getUserRights($u = null) { return self::$rights; }
        public static function getGroupNames($unique = false, $g = null) { return $g === null ? self::$groups : (isset(self::$groups[$g]) ? self::$groups[$g] : ''); }
        public static function getRecordIdField() { return 'record_id'; }
    }

    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';
    require_once __DIR__ . '/support/ArrayScanStore.php';

    use INSPIRE\UniversalValidator\AnnotationRules;
    use INSPIRE\UniversalValidator\ModeRegistry;

    $n = 0; $fail = 0;
    function check($label, $cond) {
        global $n, $fail; $n++;
        if (!$cond) { $fail++; fwrite(STDERR, "FAIL: $label\n"); }
    }

    function f($form, $ann = '', $validation = '', $type = 'text', $ident = '') {
        return ['field_type' => $type, 'form_name' => $form, 'field_annotation' => $ann,
                'text_validation_type_or_show_slider_number' => $validation, 'identifier' => $ident,
                'select_choices_or_calculations' => in_array($type, ['radio', 'dropdown', 'checkbox'], true) ? '1, A | 2, B' : ''];
    }
    $DICT = [
        'record_id'   => f('enrol'),
        'home_site'   => f('enrol'),
        'nat_id'      => f('enrol', '', '', 'text', 'y'),
        'specimen_id' => f('lab_reg'),
        'site_code'   => f('lab_reg'),
        'spec_date'   => f('lab_reg', '', 'date_ymd'),
        'spec_tick'   => f('lab_reg', '', '', 'checkbox'),
        'res_site'    => f('result'),
        'res_spec'    => f('result', '@UVEXISTS=[specimen_id]'),
        'res_rec'     => f('result', '@UVEXISTS=record'),
        'res_m'       => f('result', '@UVEXISTS={"in":"[specimen_id]","match":{"site_code":"[res_site]"},"blockSave":"hard"}'),
        'res_off'     => f('result', '@UVEXISTS={"in":"[specimen_id]","match":{"site_code":"[home_site]"}}'),
        'res_s'       => f('result', '@UVEXISTS={"in":"[specimen_id]","surveys":true}'),
        'res_ev'      => f('result', '@UVEXISTS={"in":"[specimen_id]","event":"enrolment_arm_1"}'),
        'res_dag'     => f('result', '@UVEXISTS={"in":"[specimen_id]","scope":"dag"}'),
        'res_sev'     => f('result', '@UVEXISTS={"in":"[specimen_id]","scope":"event"}'),
        'res_date'    => f('result', '@UVEXISTS=[spec_date]', 'date_dmy'),
        'res_drop'    => f('result', '@UVEXISTS=[site_code]', '', 'dropdown'),
        'bad_ident'   => f('result', '@UVEXISTS={"in":"[nat_id]","surveys":true}'),
        'bad_recid'   => f('result', '@UVEXISTS={"in":"record","surveys":true}'),
        'bad_self'    => f('result', '@UVEXISTS=[bad_self]'),
        'bad_nofield' => f('result', '@UVEXISTS=[nope]'),
        'bad_multi'   => f('result', '@UVEXISTS=[spec_tick]'),
        'bad_family'  => f('result', '@UVEXISTS=[spec_date]'),
        'bad_event'   => f('result', '@UVEXISTS={"in":"[specimen_id]","event":"nowhere_arm_1"}'),
        'bad_local'   => f('result', '@UVEXISTS={"in":"[specimen_id]","match":{"site_code":"[bad_local]"}}'),
        'bad_notes'   => f('result', '@UVEXISTS=[specimen_id]', '', 'notes'),
        'res_uniq'    => f('result', '@UVUNIQUE'),
        'res_br'      => f('result', '@UVEXISTS={"in":"[specimen_id]","when":"[res_site]=\'A\'"} '
                                   . '@UVEXISTS={"in":"[site_code]","when":"[res_site]=\'B\'","blockSave":"hard"}'),
        'bad_twice'   => f('result', '@UVEXISTS=[specimen_id] @UVEXISTS=[site_code]'),
        'res_both'    => f('result', '@UVEXISTS=[specimen_id] @UVUNIQUE'),
        'res_rec_dag' => f('result', '@UVEXISTS={"in":"record","scope":"dag"}'),
        'lab_uniq'    => f('lab_reg', '@UVUNIQUE'),
        'spec_dt'     => f('lab_reg', '', 'datetime_seconds_ymd'),
        'spec_tm'     => f('lab_reg', '', 'time_hh_mm_ss'),
        'bad_dt'      => f('result', '@UVEXISTS=[spec_dt]', 'datetime_ymd'),
        'bad_tm'      => f('result', '@UVEXISTS=[spec_tm]', 'time'),
        'res_dt'      => f('result', '@UVEXISTS=[spec_dt]', 'datetime_seconds_mdy'),
        'res_br2'     => f('result', '@UVEXISTS={"in":"[specimen_id]","when":"[home_site]=\'A\'"} '
                                   . '@UVEXISTS={"in":"[site_code]","when":"[home_site]=\'B\'"}'),
        'res_sbr'     => f('result', '@UVEXISTS={"in":"[specimen_id]","when":"[home_site]=\'A\'","surveys":true} '
                                   . '@UVEXISTS={"in":"[site_code]","when":"[home_site]=\'B\'","surveys":true}'),
        'res_sbr2'    => f('result', '@UVEXISTS={"in":"[specimen_id]","when":"[res_site]=\'A\'","surveys":true} '
                                   . '@UVEXISTS={"in":"[site_code]","when":"[res_site]=\'B\'","surveys":true}'),
        'res_mix'     => f('result', '@UVEXISTS={"in":"[specimen_id]","when":"[res_site]=[home_site]"} @UVEXISTS={"in":"[site_code]"}'),
        'res_ubr'     => f('result', '@UVUNIQUE={"when":"[res_site]=\'A\'","blockSave":"hard"} '
                                   . '@UVUNIQUE={"when":"[res_site]=\'B\'"}'),
        'res_uw'      => f('result', '@UVUNIQUE={"with":["res_site"]}'),
        'spec_num'    => f('lab_reg', '', 'integer'),
        'spec_cnum'   => f('lab_reg', '', 'number_comma_decimal'),
        'res_cs'      => f('result', '@UVEXISTS={"in":"[specimen_id]","caseSensitive":true}'),
        'res_rec_cs'  => f('result', '@UVEXISTS={"in":"record","caseSensitive":true}'),
        'res_num'     => f('result', '@UVEXISTS=[spec_num]', 'integer'),
        'res_cnum'    => f('result', '@UVEXISTS=[spec_cnum]', 'number_1dp_comma_decimal'),
        'res_tnum'    => f('result', '@UVEXISTS=[spec_num]'),
        'bad_mark'    => f('result', '@UVEXISTS=[spec_cnum]', 'number'),
        'res_ucs'     => f('result', '@UVUNIQUE={"caseSensitive":true}'),
        'res_unum'    => f('result', '@UVUNIQUE', 'integer'),
        'spec_calc'   => f('lab_reg', '', '', 'calc'),
        'res_calc'    => f('result', '@UVEXISTS=[spec_calc]'),
        'res_uslide'  => f('result', '@UVUNIQUE', '', 'slider'),
    ];
    $DATA = [
        '1' => [351 => ['record_id' => '1', 'home_site' => 'A', 'specimen_id' => ' SP-1 ', 'site_code' => 'A',
                        'spec_date' => '2026-03-01', 'redcap_data_access_group' => 'north']],
        '2' => [351 => ['record_id' => '2', 'home_site' => 'B', 'specimen_id' => 'SP-2', 'site_code' => 'B',
                        'redcap_data_access_group' => 'south'],
                352 => ['specimen_id' => 'SP-3', 'site_code' => 'B', 'redcap_data_access_group' => 'south']],
        '3' => [351 => ['record_id' => '3', 'home_site' => 'C', 'redcap_data_access_group' => ''],
                'repeat_instances' => [351 => ['lab_reg' => [1 => ['specimen_id' => 'SP-9', 'site_code' => 'C']]]]],
    ];
    $FULL = ['nurse' => ['forms' => ['enrol' => '1', 'lab_reg' => '1', 'result' => '1']]];
    $NOLAB = ['nurse' => ['forms' => ['enrol' => '1', 'lab_reg' => '0', 'result' => '1']]];

    function mod($user = 'nurse', $rights = null, $dict = null) {
        global $DICT, $DATA, $FULL;
        $GLOBALS['__TEST_USER'] = $user;
        $m = new \INSPIRE\UniversalValidator\UniversalValidator();
        $m->projectSettings = ['log-values' => 'raw'];
        $m->projectIdReturn = 149;
        \REDCap::$dictionary = $dict === null ? $DICT : $dict;
        \REDCap::$data = $DATA;
        \REDCap::$rights = $rights === null ? $FULL : $rights;
        \REDCap::$group = null;
        \REDCap::reset();
        return $m;
    }
    function page($m, $ctx, $rec, $form) {
        ob_start();
        if ($ctx === 'survey') $m->redcap_survey_page_top(149, $rec, $form, 351, null, 'hash', null, 1);
        else $m->redcap_data_entry_form_top(149, $rec, $form, 351, null, 1);
        $html = ob_get_clean();
        preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm);
        return ['html' => $html, 'cfg' => json_decode(isset($mm[1]) ? $mm[1] : 'null', true)];
    }
    function ruleFor($p, $f) {
        foreach ((isset($p['cfg']['rules']) ? $p['cfg']['rules'] : []) as $r) {
            if (in_array($f, isset($r['fields']) ? $r['fields'] : [], true)) return $r;
        }
        return null;
    }
    function findings($m, $type = 'invalid-id-saved') {
        return array_values(array_map(function ($c) { return $c[1]; },
            array_filter($m->logCalls, function ($c) use ($type) { return $c[0] === $type; })));
    }
    /** Staff call: signed in as $GLOBALS['__TEST_USER'], on the result form of $record. */
    function ask($m, $field, array $values, $record = '1', $group = null, $event = 351) {
        \REDCap::$group = $group;
        return $m->redcap_module_ajax('exists-check', ['field' => $field, 'values' => $values],
            149, $record, 'result', $event, 1, null, null, null, '', '', $GLOBALS['__TEST_USER'], $group);
    }
    /** Survey call: no user, a survey hash. */
    function askSurvey($m, $field, array $values, $record = '1') {
        return $m->redcap_module_ajax('exists-check', ['field' => $field, 'values' => $values],
            149, $record, 'result', 351, 1, 'hash', null, null, '', '', null, null);
    }
    function fullReads() {
        return count(array_filter(\REDCap::$calls, function ($c) { return empty($c['records']) && empty($c['filterLogic']); }));
    }

    // ---- 1) grammar ------------------------------------------------------------
    $parse = function ($ann, array $opts = []) { $all = AnnotationRules::parseAllTags($ann, $opts); return $all ? $all[0] : null; };
    $err = function ($ann) use ($parse) { $r = $parse($ann); return isset($r['error']) ? $r['error'] : ''; };
    $r = $parse('@UVEXISTS=record');
    check('record shorthand', ($r['type'] ?? null) === 'exists' && $r['existsIn'] === 'record' && !isset($r['existsTargets']));
    $r = $parse('@UVEXISTS=[Specimen_ID]');
    check('field shorthand, lower-cased', ($r['existsIn'] ?? null) === 'specimen_id' && $r['existsTargets'] === ['specimen_id']);
    $r = $parse('@UVEXISTS={"in":"[specimen_id]","match":{"site_code":"[site]","arm":"[site]"},"scope":"DAG"}');
    check('JSON: match pairs, locals deduplicated, targets listed', ($r['existsMatch'] ?? null) === ['site_code' => 'site', 'arm' => 'site']
        && $r['existsLocal'] === ['site'] && $r['existsTargets'] === ['specimen_id', 'site_code', 'arm'] && $r['existsScope'] === 'dag');
    $r = $parse('@UVEXISTS={"in":"record","surveys":false}');
    check('"surveys":false is the default, not stored', !isset($r['existsSurveys']) && !isset($r['error']));
    check('blank value refused', strpos($err('@UVEXISTS='), 'needs to know where to look') !== false);
    check('two fields refused', strpos($err('@UVEXISTS=[a][b]'), 'is not a place to look') !== false);
    check('unknown key refused', strpos($err('@UVEXISTS={"in":"record","site":5}'), 'unknown @UVEXISTS option(s): site') !== false);
    check('"in" missing refused', strpos($err('@UVEXISTS={"scope":"dag"}'), 'needs "in"') !== false);
    check('bad scope refused', strpos($err('@UVEXISTS={"in":"[a]","scope":"site"}'), '"scope" must be project, dag or event') !== false);
    check('bad event name refused', strpos($err('@UVEXISTS={"in":"[a]","event":"Visit 1"}'), 'unique event name') !== false);
    check('event with scope event refused', strpos($err('@UVEXISTS={"in":"[a]","event":"v_arm_1","scope":"event"}'), 'cannot be combined') !== false);
    check('record with event refused', strpos($err('@UVEXISTS={"in":"record","event":"v_arm_1"}'), 'does not apply to "in":"record"') !== false);
    check('record with match refused', strpos($err('@UVEXISTS={"in":"record","match":{"a":"[b]"}}'), 'a record ID has nothing to match') !== false);
    check('match as a list refused', strpos($err('@UVEXISTS={"in":"[a]","match":["[b]"]}'), '"match" must be an object') !== false);
    check('match value not a field refused', strpos($err('@UVEXISTS={"in":"[a]","match":{"b":"c"}}'), 'must be one field reference') !== false);
    check('match target twice (any case) refused', strpos($err('@UVEXISTS={"in":"[a]","match":{"B":"[c]","b":"[d]"}}'), 'names the target "b" twice') !== false);
    check('match target equal to "in" refused', strpos($err('@UVEXISTS={"in":"[a]","match":{"a":"[c]"}}'), 'is the field named in "in"') !== false);
    check('more than 5 match pairs refused', strpos($err('@UVEXISTS={"in":"[a]","match":{"b":"[x]","c":"[x]","d":"[x]","e":"[x]","f":"[x]","g":"[x]"}}'), 'limited to 5') !== false);
    check('"surveys" as a string refused', strpos($err('@UVEXISTS={"in":"[a]","surveys":"true"}'), 'true or false (unquoted)') !== false);
    check('bad blockSave refused', $err('@UVEXISTS={"in":"[a]","blockSave":"always"}') !== '');
    check('qualified "when" refused even with the feature on',
        strpos($parse('@UVEXISTS={"in":"[a]","when":"[enrolment_arm_1][b]=\'1\'"}', ['qualified' => true])['error'] ?? '',
            'does not support event or instance references') !== false);

    // ---- 2) the dictionary hooks -----------------------------------------------
    $p = page(mod(), 'form', '1', 'result');
    $cerr = function ($f) use ($p) { $r = ruleFor($p, $f); return $r && isset($r['configError']) ? $r['configError'] : ''; };
    check('Identifier target with the survey opt-in: refused', strpos($cerr('bad_ident'), 'field "nat_id" is an Identifier') !== false);
    check('"in" itself refused', strpos($cerr('bad_self'), '"in" names this field itself') !== false);
    check('unknown "in" field refused', strpos($cerr('bad_nofield'), '"in" field "nope" is not a field') !== false);
    check('checkbox "in" field refused', strpos($cerr('bad_multi'), 'is a checkbox field') !== false);
    check('date searched from a plain text field refused', strpos($cerr('bad_family'), '"spec_date" holds dates and "bad_family" holds no date or time') !== false);
    check('datetime to the second searched from one to the minute: refused (never equal as stored)',
        strpos($cerr('bad_dt'), '"spec_dt" holds dates with a time to the second and "bad_dt" holds dates with a time to the minute') !== false);
    check('time to the second searched from one to the minute: refused',
        strpos($cerr('bad_tm'), '"spec_tm" holds times to the second and "bad_tm" holds times to the minute') !== false);
    check('same storage kind in another display order: allowed', $cerr('res_dt') === '');
    check('unknown event refused', strpos($cerr('bad_event'), '"event" "nowhere_arm_1" is not an event') !== false);
    check('match by the field itself refused', strpos($cerr('bad_local'), 'uses this field itself') !== false);
    check('notes field refused by eligibility', strpos($cerr('bad_notes'), 'does not support "notes" fields') !== false);
    check('every refusal names @UVEXISTS', strpos($cerr('bad_self'), '@UVEXISTS on "bad_self"') === 0);
    check('valid rules carry no error', $cerr('res_spec') === '' && $cerr('res_rec') === '' && $cerr('res_m') === ''
        && $cerr('res_date') === '' && $cerr('res_drop') === '' && $cerr('res_ev') === '');
    // 2b) record lookup on surveys when the record ID field is an Identifier
    $D2 = $DICT; $D2['record_id']['identifier'] = 'y';
    $p2 = page(mod('nurse', null, $D2), 'form', '1', 'result');
    $r2 = ruleFor($p2, 'bad_recid');
    check('record lookup + surveys: refused when the record ID is an Identifier',
        $r2 && strpos($r2['configError'] ?? '', 'field "record_id" is an Identifier') !== false);
    check('...and allowed when it is not', ($r = ruleFor($p, 'bad_recid')) && empty($r['configError']) && !empty($r['existsSurveys']));

    // ---- 3) the page: where the rule looks stays on the server -------------------
    $r = ruleFor($p, 'res_m');
    check('page rule keeps what the browser needs', $r && $r['existsLocal'] === ['res_site'] && $r['blockSave'] === 'hard');
    $leak = false;
    foreach ($p['cfg']['rules'] as $rr) {
        foreach (['existsIn', 'existsEvent', 'existsScope', 'existsMatch', 'existsTargets'] as $k) {
            if (array_key_exists($k, $rr)) $leak = true;
            foreach ((isset($rr['branches']) ? $rr['branches'] : []) as $b) if (array_key_exists($k, $b)) $leak = true;
        }
    }
    check('no server key reaches the page config', !$leak);
    check('the searched field name is not on the page', strpos($p['html'], 'specimen_id') === false);
    check('the transport is initialised for the lookup', strpos($p['html'], 'jsmoName') !== false);
    $r = ruleFor($p, 'res_br');
    check('branches: one rule per field, one branch per tag', $r && count($r['branches'] ?? []) === 2 && empty($r['configError']));
    check('branches: no server key in any branch', $r && !array_key_exists('existsIn', $r['branches'][0]) && !array_key_exists('existsIn', $r['branches'][1]));
    check('two ungated rules on one field are refused', strpos($cerr('bad_twice'), 'rules with no "when" condition') !== false);
    $both = array_values(array_filter($p['cfg']['rules'], function ($r) { return in_array('res_both', $r['fields'] ?? [], true); }));
    check('@UVEXISTS and @UVUNIQUE on one field: two live rules', count($both) === 2 && !array_filter($both, function ($r) { return !empty($r['configError']); }));
    check('clientShape strips branches too', ModeRegistry::clientShape(['type' => 'exists', 'existsIn' => 'a',
        'branches' => [['when' => '1', 'existsIn' => 'b', 'existsMatch' => ['x' => 'y'], 'existsLocal' => ['y']]]])
        === ['type' => 'exists', 'branches' => [['when' => '1', 'existsLocal' => ['y']]]]);

    // ---- 4) the endpoint ---------------------------------------------------------
    $m = mod();
    $r = ask($m, 'res_spec', ['res_spec' => 'SP-2']);
    check('found: names the record for staff', $r === ['state' => 'found', 'record' => '2']);
    check('found: one narrowed read was enough', count(\REDCap::$calls) === 1 && isset(\REDCap::$calls[0]['filterLogic'])
        && \REDCap::$calls[0]['fields'] === ['specimen_id']);
    $r = ask(mod(), 'res_spec', ['res_spec' => '  SP-1']);
    check('trimmed on both sides', ($r['state'] ?? null) === 'found');
    $m = mod();
    $r = ask($m, 'res_spec', ['res_spec' => 'sp-2']);
    check('letter case is ignored by default', $r === ['state' => 'found', 'record' => '2']);
    check('...the narrowed read compares letters as the rule does, so it decided alone',
        count(\REDCap::$calls) === 1 && (\REDCap::$calls[0]['filterLogic'] ?? null) === "lower([specimen_id]) = 'sp-2'");
    $m = mod();
    $r = ask($m, 'res_spec', ['res_spec' => 'sp-404']);
    check('...and its miss is confirmed by a full read', ($r['state'] ?? null) === 'not-found' && count(\REDCap::$calls) === 2 && fullReads() === 1);
    // Record IDs that hold numbers compare by value.
    $ND = $DICT; $ND['record_id'] = f('enrol', '', 'integer');
    check('record IDs: "002" finds record 2 when the record ID is an integer',
        (ask(mod('nurse', null, $ND), 'res_rec', ['res_rec' => '002'])['state'] ?? null) === 'found');
    check('record IDs: ...and not when it is text', (ask(mod(), 'res_rec', ['res_rec' => '002'])['state'] ?? null) === 'not-found');
    check('record IDs: an exact rule finds "002" for record 2 too (a number has no letter case)',
        (ask(mod('nurse', null, $ND), 'res_rec_cs', ['res_rec_cs' => '002'])['state'] ?? null) === 'found');
    $SN = $DATA; $SN['1'][351]['res_rec'] = '003';
    $m = mod('nurse', null, $ND); \REDCap::$data = $SN;
    $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    check('record IDs: the scan finds "003" for record 3 when the record ID is an integer',
        !array_filter($res['violations'], function ($v) { return $v['field'] === 'res_rec'; }));
    $m = mod(); \REDCap::$data = $SN;
    $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    check('record IDs: ...and reports it when the record ID is text',
        count(array_filter($res['violations'], function ($v) { return $v['field'] === 'res_rec'; })) === 1);
    $m = mod();
    $r = ask($m, 'res_spec', ['res_spec' => 'SP-404']);
    check('not found', $r === ['state' => 'not-found', 'record' => null]);
    check('not found: the narrowed miss was confirmed by a full read', count(\REDCap::$calls) === 2 && fullReads() === 1);
    $r = ask(mod(), 'res_spec', ['res_spec' => 'SP-9']);
    check('found in a repeating instance', $r === ['state' => 'found', 'record' => '3']);
    $m = mod(); \REDCap::$narrowLies = true;
    $r = ask($m, 'res_spec', ['res_spec' => 'SP-2']);
    check('a narrowed read that wrongly misses is overruled by the full read', ($r['state'] ?? null) === 'found');
    $m = mod(); \REDCap::$failFull = true;
    $r = ask($m, 'res_spec', ['res_spec' => 'SP-404']);
    check('a full read that fails answers unknown, not not-found', ($r['state'] ?? null) === 'unknown'
        && strpos($r['why'], 'could not be read') !== false);
    $m = mod(); \REDCap::$failAll = true;
    $r = ask($m, 'res_spec', ['res_spec' => 'SP-2']);
    check('every read failing answers unknown', ($r['state'] ?? null) === 'unknown');
    check('...and the failure text never leaks', strpos(json_encode($r), 'SECRET') === false);
    $r = ask(mod(), 'res_spec', ["res_spec" => "SP'1"]);
    check('a value unsafe to inline still gets an answer (full read)', ($r['state'] ?? null) === 'not-found');

    $r = ask(mod(), 'res_rec', ['res_rec' => '2']);
    check('record lookup: found, and never echoed', $r === ['state' => 'found', 'record' => null]);
    $r = ask(mod(), 'res_rec', ['res_rec' => '22']);
    check('record lookup: not found', ($r['state'] ?? null) === 'not-found');
    $m = mod('nurse', $NOLAB);
    $r = ask($m, 'res_rec', ['res_rec' => '2']);
    check('record lookup needs no rights to the searched forms', ($r['state'] ?? null) === 'found');

    $r = ask(mod(), 'res_date', ['res_date' => '01-03-2026']);
    check('a date typed as shown (D-M-Y) finds the stored Y-M-D', ($r['state'] ?? null) === 'found');
    $r = ask(mod(), 'res_drop', ['res_drop' => 'B']);
    check('a dropdown code is compared as stored', ($r['state'] ?? null) === 'found');

    $r = ask(mod(), 'res_m', ['res_m' => 'SP-2', 'res_site' => 'B']);
    check('match: found when the pair is saved together', ($r['state'] ?? null) === 'found');
    $r = ask(mod(), 'res_m', ['res_m' => 'SP-2', 'res_site' => 'A']);
    check('match: not found when only the value is saved', ($r['state'] ?? null) === 'not-found');
    $r = ask(mod(), 'res_m', ['res_m' => 'SP-2', 'res_site' => '']);
    check('match: a blank match field answers unknown', ($r['state'] ?? null) === 'unknown' && strpos($r['why'], '[res_site] is blank') !== false);
    $r = ask(mod(), 'res_off', ['res_off' => 'SP-1', 'home_site' => ''], '1');
    check('match: an off-page field is read from the saved record', ($r['state'] ?? null) === 'found');
    $r = ask(mod(), 'res_off', ['res_off' => 'SP-1', 'home_site' => ''], '2');
    check('match: ...whose saved value decides', ($r['state'] ?? null) === 'not-found');
    $r = ask(mod(), 'res_off', ['res_off' => 'SP-1'], '');
    check('match: a new record has no saved value, so unknown', ($r['state'] ?? null) === 'unknown');
    // EXS-9: a value sent for a match field of another form is never taken.
    $r = ask(mod(), 'res_off', ['res_off' => 'SP-1', 'home_site' => 'A'], '2');
    check('EXS-9: a value sent for a match field of another form does not replace the saved one', ($r['state'] ?? null) === 'not-found');
    $r = ask(mod(), 'res_off', ['res_off' => 'SP-1', 'home_site' => 'A'], '');
    check('EXS-9: ...nor stand in for a new record\'s', ($r['state'] ?? null) === 'unknown');
    // EXS-8: a survey is answered only about a field of its own instrument.
    $other = function ($instrument) {
        return mod()->redcap_module_ajax('exists-check', ['field' => 'res_s', 'values' => ['res_s' => 'SP-1']],
            149, '1', $instrument, 351, 1, 'hash', null, null, '', '', null, null);
    };
    check('EXS-8: a survey of another instrument is not answered about res_s', ($other('enrol')['error'] ?? null) === 'not enabled on surveys');
    check('EXS-8: ...its own survey is', ($other('result')['state'] ?? null) === 'found');

    $r = ask(mod(), 'res_ev', ['res_ev' => 'SP-3']);
    check('event: a value saved only in another event is not found', ($r['state'] ?? null) === 'not-found');
    $r = ask(mod(), 'res_ev', ['res_ev' => 'SP-2']);
    check('event: found in the named event', ($r['state'] ?? null) === 'found');
    $m = mod(); ask($m, 'res_ev', ['res_ev' => 'SP-2']);
    check('event: the read asks for that event only', \REDCap::$calls[0]['events'] === [351]);
    $m = mod(); \REDCap::$ignoreEvents = true;
    $r = ask($m, 'res_ev', ['res_ev' => 'SP-3']);
    check('event: entries of other events are skipped even if the read returns them', ($r['state'] ?? null) === 'not-found');
    $r = ask(mod(), 'res_sev', ['res_sev' => 'SP-3'], '1', null, 352);
    check('scope event: found in the event of the entry', ($r['state'] ?? null) === 'found');
    $r = ask(mod(), 'res_sev', ['res_sev' => 'SP-3'], '1', null, 351);
    check('scope event: not found from another event', ($r['state'] ?? null) === 'not-found');

    $r = ask(mod(), 'res_dag', ['res_dag' => 'SP-1'], '1');
    check('scope dag: found inside the record\'s own group', ($r['state'] ?? null) === 'found');
    $r = ask(mod(), 'res_dag', ['res_dag' => 'SP-2'], '1');
    check('scope dag: another group\'s value is not found', ($r['state'] ?? null) === 'not-found');
    $r = ask(mod(), 'res_dag', ['res_dag' => 'SP-2'], '', 8);
    check('scope dag: a new record is looked up in the user\'s group', ($r['state'] ?? null) === 'found');
    $r = ask(mod(), 'res_dag', ['res_dag' => 'SP-9'], '', null);
    check('scope dag: a new record of a user with no group looks among records with none', ($r['state'] ?? null) === 'found');
    $r = ask(mod(), 'res_dag', ['res_dag' => 'SP-2'], '', 99);
    check('scope dag: a group whose name cannot be read answers unknown', ($r['state'] ?? null) === 'unknown');

    $r = ask(mod(), 'res_rec_dag', ['res_rec_dag' => '1'], '', 7);
    check('record lookup, scope dag: a record of the same group is found', ($r['state'] ?? null) === 'found');
    $r = ask(mod(), 'res_rec_dag', ['res_rec_dag' => '1'], '1');
    check('record lookup: the record being edited does not find itself', ($r['state'] ?? null) === 'not-found');
    $r = ask(mod(), 'res_rec_dag', ['res_rec_dag' => '2'], '1');
    check('record lookup, scope dag: a record of another group is not', ($r['state'] ?? null) === 'not-found');
    // The lookup itself refuses a blank "match" value, whoever calls it.
    $m = mod();
    $fe = new \ReflectionMethod($m, 'findExisting'); $fe->setAccessible(true);
    $rule = ['type' => 'exists', 'existsIn' => 'specimen_id', 'existsMatch' => ['site_code' => 'res_site']];
    check('findExisting: a blank match value answers unknown', $fe->invoke($m, 149, $rule, 'SP-2', ['res_site' => ' '], 351, null, true)['state'] === 'unknown');
    check('findExisting: ...and a set one answers', $fe->invoke($m, 149, $rule, 'SP-2', ['res_site' => 'B'], 351, null, true)['state'] === 'found');
    $r = ask(mod(), 'res_spec', ['res_spec' => 'SP-2'], '1', 7);
    check('a user in another group gets found, without the record', $r === ['state' => 'found', 'record' => null]);
    $r = ask(mod(), 'res_spec', ['res_spec' => 'SP-2'], '2', 8);
    check('a user in the record\'s group gets the record', $r === ['state' => 'found', 'record' => '2']);

    $m = mod('nurse', $NOLAB);
    $r = ask($m, 'res_spec', ['res_spec' => 'SP-2']);
    check('no rights to the searched form: unknown, nothing read', ($r['state'] ?? null) === 'unknown'
        && strpos($r['why'], 'every form this lookup reads') !== false && \REDCap::$calls === []);
    check('...and the reason does not name the searched field', strpos($r['why'], 'specimen') === false);
    $m = mod('nurse', ['nurse' => ['forms' => ['enrol' => '0', 'lab_reg' => '1', 'result' => '1']]]);
    $r = ask($m, 'res_off', ['res_off' => 'SP-1']);
    check('no rights to an off-page match field: unknown', ($r['state'] ?? null) === 'unknown'
        && strpos($r['why'], 'every form this lookup reads') !== false && strpos($r['why'], 'home_site') === false);
    $m = mod('nurse', []);
    $r = ask($m, 'res_spec', ['res_spec' => 'SP-2']);
    check('rights that cannot be read: unknown (fail closed)', ($r['state'] ?? null) === 'unknown');
    $D4 = $DICT; unset($D4['specimen_id']['form_name']);
    $r = ask(mod('nurse', null, $D4), 'res_spec', ['res_spec' => 'SP-2']);
    check('a searched field no form can be found for: unknown (fail closed)', ($r['state'] ?? null) === 'unknown');

    // A branched rule answers from the branch the saved record selects.
    $BR = $DATA; $BR['1'][351]['res_site'] = 'A'; $BR['2'][351]['res_site'] = 'B';
    $m = mod(); \REDCap::$data = $BR;
    check('branch A looks in specimen_id', (ask($m, 'res_br', ['res_br' => 'SP-1'], '1')['state'] ?? null) === 'found');
    $m = mod(); \REDCap::$data = $BR;
    check('branch A does not look in site_code', (ask($m, 'res_br', ['res_br' => 'B'], '1')['state'] ?? null) === 'not-found');
    $m = mod(); \REDCap::$data = $BR;
    check('branch B looks in site_code', (ask($m, 'res_br', ['res_br' => 'B'], '2')['state'] ?? null) === 'found');
    $m = mod(); \REDCap::$data = $BR;
    check('no branch selected: nothing to answer', isset(ask($m, 'res_br', ['res_br' => 'B'], '3')['error']));

    // unique-check got the same form-rights gate for signed-in callers.
    $u = function ($m, $field) {
        return $m->redcap_module_ajax('unique-check', ['field' => $field, 'values' => [$field => 'U-1']],
            149, '1', 'lab_reg', 351, 1, null, null, null, '', '', 'nurse', null);
    };
    check('unique-check: answered for a readable form', isset($u(mod(), 'lab_uniq')['used']));
    check('unique-check: refused for a form the caller may not open', ($u(mod('nurse', $NOLAB), 'lab_uniq')['error'] ?? null) === 'not a checkable field');
    check('unique-check: refused when rights cannot be read', ($u(mod('nurse', []), 'lab_uniq')['error'] ?? null) === 'not a checkable field');

    check('no rule on the field: error', isset(ask(mod(), 'res_site', ['res_site' => 'A'])['error']));
    check('a misconfigured rule is never asked', isset(ask(mod(), 'bad_self', ['bad_self' => 'x'])['error']));
    check('a bad field name: error', isset(ask(mod(), 'Res-Spec', ['x' => 'y'])['error']));
    check('too many values: error', isset(ask(mod(), 'res_spec', array_fill_keys(['a','b','c','d','e','f','g','h','res_spec'], 'x'))['error']));
    $long = ask(mod(), 'res_spec', ['res_spec' => str_repeat('x', 65536)]);
    check('a value longer than a REDCap field holds is not looked up, and the line says why (got ' . json_encode($long) . ')',
        $long === ['state' => 'unknown', 'record' => null, 'why' => 'the text is too long to look up']);
    check('...one of 65,535 bytes is', (ask(mod(), 'res_spec', ['res_spec' => str_repeat('x', 65535)])['state'] ?? null) === 'not-found');
    check('a blank value: error, nothing read', isset(ask($m = mod(), 'res_spec', ['res_spec' => '  '])['error']) && \REDCap::$calls === []);

    // Surveys
    $r = askSurvey(mod(null), 'res_spec', ['res_spec' => 'SP-2']);
    check('survey: refused without the opt-in', ($r['error'] ?? null) === 'not enabled on surveys');
    check('UNQ-9: a respondent asking about a field with no rule, or no such field, gets the same words',
        askSurvey(mod(null), 'specimen_id', ['specimen_id' => 'SP-2']) === ['error' => 'not enabled on surveys']
        && askSurvey(mod(null), 'nope', ['nope' => 'SP-2']) === ['error' => 'not enabled on surveys']);
    $r = askSurvey(mod(null), 'res_s', ['res_s' => 'SP-2']);
    check('survey: found / not-found only, no record, no reason', $r === ['state' => 'found', 'record' => null]);
    $m = mod(null); \REDCap::$failAll = true;
    $r = askSurvey($m, 'res_s', ['res_s' => 'SP-2']);
    check('survey: unknown carries no reason', $r === ['state' => 'unknown', 'record' => null, 'why' => null]);
    $D3 = $DICT; $D3['specimen_id']['identifier'] = 'y';
    $r = askSurvey(mod(null, null, $D3), 'res_s', ['res_s' => 'SP-2']);
    check('survey: a rule refused for an Identifier target is never answered', isset($r['error']) && !isset($r['state']));
    // The endpoint re-checks the flags itself: rules loaded, then a target flagged.
    $m = mod(null);
    askSurvey($m, 'res_s', ['res_s' => 'SP-2']);
    $dd = new \ReflectionProperty($m, 'ddCache'); $dd->setAccessible(true);
    $dd->setValue($m, [149 => $D3]);
    $r = askSurvey($m, 'res_s', ['res_s' => 'SP-2']);
    check('survey: the endpoint refuses on its own when a touched field is an Identifier', ($r['error'] ?? null) === 'not enabled on surveys');

    // Signed-in throttle (needs a real session)
    @session_start();
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION = [];
        $m = mod();
        $last = null;
        $LIMIT = \INSPIRE\UniversalValidator\UniversalValidator::THROTTLE_SIGNED_IN;
        // The same question again is not counted: a form asks it as it opens and when the field is left.
        for ($i = 0; $i < 3 * $LIMIT; $i++) $last = ask($m, 'res_spec', ['res_spec' => 'SP-2']);
        check('throttle: one value asked ' . (3 * $LIMIT) . ' times in a minute is answered every time', ($last['state'] ?? null) === 'found');
        $answered = 0;
        for ($i = 1; $i < $LIMIT; $i++) {
            $r = ask($m, 'res_spec', ['res_spec' => 'SP-T' . $i]);
            if (($r['state'] ?? null) !== 'unknown') $answered++;
        }
        check('throttle: ' . $LIMIT . ' different values a minute are answered', $answered === $LIMIT - 1, $answered);
        $r = ask($m, 'res_spec', ['res_spec' => 'SP-OVER']);
        check('throttle: one value more answers unknown, flagged as throttled', ($r['state'] ?? null) === 'unknown'
            && strpos($r['why'], 'too many checks') !== false && ($r['throttled'] ?? null) === true);
        $r = ask($m, 'res_spec', ['res_spec' => 'SP-2']);
        check('throttle: a value asked before is still answered while new ones are refused', ($r['state'] ?? null) === 'found');
        $r = $m->redcap_module_ajax('unique-check', ['field' => 'res_uniq', 'values' => ['res_uniq' => 'U-1']],
            149, '1', 'result', 351, 1, null, null, null, '', '', 'nurse', null);
        check('throttle: one budget covers unique-check too, answered as exists-check is (UNQ-3)',
            ($r['unknown'] ?? null) === true && ($r['throttled'] ?? null) === true && strpos((string) ($r['why'] ?? ''), 'too many checks') !== false);
        $_SESSION = [];
        $r = $m->redcap_module_ajax('unique-check', ['field' => 'res_uniq', 'values' => ['res_uniq' => 'U-1']],
            149, '1', 'result', 351, 1, null, null, null, '', '', 'nurse', null);
        check('throttle: a fresh minute answers unique-check again', isset($r['used']));
        // ---- "lookup-batch": the lookups of one pass in one request (LiveLookups::lookupBatch) ----
        $_SESSION = [];
        $batch = function ($m, $items, $user = 'nurse', $hash = null) {
            return $m->redcap_module_ajax('lookup-batch', ['items' => $items],
                149, '1', 'result', 351, 1, $hash, null, null, '', '', $user, null);
        };
        $X = ['action' => 'exists-check', 'payload' => ['field' => 'res_spec', 'values' => ['res_spec' => 'SP-2']]];
        $Q = ['action' => 'unique-check', 'payload' => ['field' => 'res_uniq', 'values' => ['res_uniq' => 'U-1']]];
        $one = [ask($m, 'res_spec', ['res_spec' => 'SP-2']),
            $m->redcap_module_ajax('unique-check', $Q['payload'], 149, '1', 'result', 351, 1, null, null, null, '', '', 'nurse', null)];
        $r = $batch($m, [$X, $Q]);
        check('batch: each item is answered as a request of its own is, in the order asked',
            isset($r['answers']) && json_encode($r['answers']) === json_encode($one), json_encode($r));
        $r = $batch($m, [$X, ['action' => 'scan-start', 'payload' => []], ['action' => 'lookup-batch', 'payload' => ['items' => [$X]]],
            ['action' => 'exists-check'], 'text', $Q]);
        check('batch: only the two lookups are answered; any other item is null',
            count($r['answers']) === 6 && isset($r['answers'][0]['state']) && $r['answers'][1] === null && $r['answers'][2] === null
            && $r['answers'][3] === null && $r['answers'][4] === null && isset($r['answers'][5]['used']), json_encode($r));
        $r = $batch($m, 'text');
        check('batch: no list of items is a malformed request', ($r['error'] ?? null) === 'malformed request');
        $MAX = \INSPIRE\UniversalValidator\UniversalValidator::LOOKUP_BATCH_MAX;
        $r = $batch($m, array_fill(0, $MAX + 3, $X));
        check('batch: items past ' . $MAX . ' are not answered',
            count($r['answers']) === $MAX + 3 && isset($r['answers'][$MAX - 1]['state']) && $r['answers'][$MAX] === null && $r['answers'][$MAX + 2] === null);
        // The limit counts a batch's items as it counts requests.
        $_SESSION = [];
        $m->systemSettings['lookup-new-values-per-minute'] = '2';
        $new = function ($v) { return ['action' => 'exists-check', 'payload' => ['field' => 'res_spec', 'values' => ['res_spec' => $v]]]; };
        $r = $batch($m, [$new('SP-B1'), $new('SP-B2'), $new('SP-B3'), $new('SP-B1')]);
        check('batch: the limit on new values holds inside a batch',
            !isset($r['answers'][0]['throttled']) && !isset($r['answers'][1]['throttled'])
            && ($r['answers'][2]['throttled'] ?? null) === true && !isset($r['answers'][3]['throttled']), json_encode($r));
        unset($m->systemSettings['lookup-new-values-per-minute']);
        // No sign-in: each item meets the guards a single request meets.
        $r = $batch($m, [$X, $Q], null, 'hash');
        $alone = askSurvey($m, 'res_spec', ['res_spec' => 'SP-2']);
        check('batch on a survey: an item is refused as the single request is',
            isset($r['answers'][0]) && json_encode($r['answers'][0]) === json_encode($alone), json_encode($r));
        $r = $batch($m, [$X, $Q], null, null);
        check('batch with no sign-in and no survey: no item is answered with a value or a record',
            is_array($r['answers']) && strpos(json_encode($r), '"record":"') === false
            && !isset($r['answers'][0]['state']), json_encode($r));
        $cfgJson = json_decode((string) file_get_contents(__DIR__ . '/../config.json'), true);
        check('batch: config.json declares the action where the two lookups are declared',
            in_array('lookup-batch', $cfgJson['auth-ajax-actions'], true) && in_array('lookup-batch', $cfgJson['no-auth-ajax-actions'], true));
        // The system setting moves the limit.
        $_SESSION = [];
        $m->systemSettings['lookup-new-values-per-minute'] = '2';
        ask($m, 'res_spec', ['res_spec' => 'SP-A']);
        ask($m, 'res_spec', ['res_spec' => 'SP-B']);
        $r = ask($m, 'res_spec', ['res_spec' => 'SP-C']);
        check('throttle: "lookup-new-values-per-minute" 2 refuses the third new value', ($r['throttled'] ?? null) === true);
        $r = ask($m, 'res_spec', ['res_spec' => 'SP-A']);
        check('throttle: ... and still answers the first again', ($r['state'] ?? null) !== 'unknown');
        // What is remembered: a hash per question, never the value, and no more than the cap.
        $seen = $_SESSION['uvalidate_lookup_seen_149'] ?? [];
        check('throttle: the session keeps 16 hex characters per question, not the value',
            count($seen) === 2 && strpos(json_encode($_SESSION), 'SP-A') === false
            && preg_match('/^[0-9a-f]{16}$/', (string) array_keys($seen)[0]) === 1, json_encode($seen));
        // A question older than the remembered time counts as new again.
        foreach ($seen as $h => $t) $_SESSION['uvalidate_lookup_seen_149'][$h] = $t - \INSPIRE\UniversalValidator\UniversalValidator::THROTTLE_SEEN_SECONDS - 1;
        $r = ask($m, 'res_spec', ['res_spec' => 'SP-A']);
        check('throttle: a question older than the remembered time is counted as new', ($r['throttled'] ?? null) === true);
        unset($m->systemSettings['lookup-new-values-per-minute']);
        $_SESSION = [];
    } else {
        check('throttle: a session could be started in this runtime', false);
    }

    // ---- 5) the post-save audit ----------------------------------------------------
    $AUD = $DATA;
    $AUD['1'][351] += ['res_spec' => 'SP-404', 'res_rec' => '2', 'res_m' => 'SP-2', 'res_site' => 'A', 'res_date' => '2026-03-01'];
    $m = mod(); \REDCap::$data = $AUD;
    $m->redcap_save_record(149, '1', 'result', 351, null, null, null, 1);
    $by = []; foreach (findings($m) as $e) $by[$e['field']] = $e;
    check('audit: not found is logged as type exists', isset($by['res_spec']) && $by['res_spec']['type'] === 'exists'
        && $by['res_spec']['reason'] === 'not-found' && $by['res_spec']['value'] === 'SP-404');
    check('audit: a pair saved apart is not found', isset($by['res_m']) && $by['res_m']['reason'] === 'not-found');
    check('audit: found values are not logged', !isset($by['res_rec']) && !isset($by['res_date']));
    $AB = $AUD; $AB['1'][351] += ['res_br' => 'SP-2'];
    $AB['1'][351]['res_site'] = 'B';
    $m = mod(); \REDCap::$data = $AB;
    $m->redcap_save_record(149, '1', 'result', 351, null, null, null, 1);
    $by = []; foreach (findings($m) as $e) $by[$e['field']] = $e;
    check('audit: the selected branch decides (SP-2 is not a site code)', isset($by['res_br']) && $by['res_br']['reason'] === 'not-found');
    $m = mod(); \REDCap::$data = $AUD;
    \REDCap::$failFull = true;
    $m->redcap_save_record(149, '1', 'result', 351, null, null, null, 1);
    $u = findings($m, 'uvalidate-unconfigurable');
    check('audit: a lookup that cannot finish is a rule problem', (bool) array_filter($u, function ($e) {
        return strpos($e['fields'], 'res_spec') !== false && strpos($e['why'], 'lookup-unavailable') !== false; }));
    check('audit: ...and never logged as a violation', !array_filter(findings($m), function ($e) { return $e['field'] === 'res_spec'; }));

    // ---- 6) the scan -----------------------------------------------------------------
    $SC = $DATA;
    $SC['1'][351] += ['res_spec' => 'SP-1', 'res_m' => 'SP-2', 'res_site' => 'B'];   // SP-1 is stored padded
    $SC['2'][351] += ['res_spec' => 'SP-404', 'res_m' => 'SP-2', 'res_site' => 'A'];
    $SC['3'][351] += ['res_spec' => 'SP-9', 'res_rec' => '77'];
    $m = mod(); \REDCap::$data = $SC;
    $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    $hits = [];
    foreach ($res['violations'] as $v) if ($v['type'] === 'exists') $hits[] = $v['record'] . '/' . $v['field'];
    sort($hits);
    check('scan: not-found values reported', $hits === ['2/res_m', '2/res_spec', '3/res_rec']);
    $idxReads = array_filter(\REDCap::$calls, function ($c) {
        return empty($c['filterLogic']) && ($c['fields'] ?? null) === ['specimen_id'];
    });
    $readRecs = [];
    foreach ($idxReads as $c) foreach ($c['records'] ?? ['(all)'] as $r) $readRecs[] = (string) $r;
    sort($readRecs);
    check('scan: the searched field is read once for every record, by record', count($idxReads) === 1 && $readRecs === ['1', '2', '3']);
    $m = mod(); \REDCap::$data = $SC;
    $chunk = new \ReflectionProperty($m, 'existsIndexChunk'); $chunk->setAccessible(true);
    $chunk->setValue(null, 1);
    $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    $readRecs = [];
    foreach (\REDCap::$calls as $c) if (empty($c['filterLogic']) && ($c['fields'] ?? null) === ['specimen_id']) $readRecs[] = $c['records'] ?? null;
    check('scan: the index reads its records in chunks', $readRecs === [['1'], ['2'], ['3']]);
    $hits = [];
    foreach ($res['violations'] as $v) if ($v['type'] === 'exists') $hits[] = $v['record'] . '/' . $v['field'];
    sort($hits);
    check('scan: ...with the same findings', $hits === ['2/res_m', '2/res_spec', '3/res_rec']);
    $m = mod(); \REDCap::$data = $SC;
    $cap = new \ReflectionProperty($m, 'existsIndexCap'); $cap->setAccessible(true);
    $cap->setValue($m, 1);
    $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    $readRecs = [];
    foreach (\REDCap::$calls as $c) if (empty($c['filterLogic']) && ($c['fields'] ?? null) === ['specimen_id']) $readRecs[] = $c['records'] ?? null;
    check('scan: an index projected past the memory cap stops after its first chunk', $readRecs === [['1']]);
    check('scan: ...and its rules are reported as not checked, never as passes',
        !array_filter($res['violations'], function ($v) { return in_array($v['field'], ['res_spec', 'res_m'], true); })
        && (bool) array_filter($res['unconfigurable'], function ($u) { return in_array('res_spec', $u['fields'], true); }));
    $chunk->setValue(null, 2000);
    check('scan: no narrowed per-record lookups', !array_filter(\REDCap::$calls, function ($c) { return !empty($c['filterLogic']); }));
    $m = mod(); \REDCap::$data = $SC; \REDCap::$failFull = true;
    $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    check('scan: an index that cannot be read reports rule problems, not passes',
        !array_filter($res['violations'], function ($v) { return $v['type'] === 'exists'; })
        && $res['status'] !== 'complete');
    $m = mod(); \REDCap::$data = $SC;
    $res = $m->scanProject(149, 7, 200, null, ['valueCeiling' => 'raw']);
    $un = array_filter($res['unconfigurable'], function ($u) { return strpos($u['why'], 'across every Data Access Group') !== false; });
    $unFields = []; foreach ($un as $u) foreach ($u['fields'] as $uf) $unFields[$uf] = true;
    check('group scan: a cross-group exists rule is not evaluated', isset($unFields['res_spec']) && isset($unFields['res_m']));
    check('group scan: a "scope":"dag" rule still is', !isset($unFields['res_dag']));
    $plan = new \ReflectionMethod($m, 'scanPlan'); $plan->setAccessible(true);
    $own = $plan->invoke($m, 149, [])['ownership'];
    check('scan entitlement: the searched and match fields are owned by their form',
        ($own['specimen_id'] ?? null) === 'lab_reg' && ($own['site_code'] ?? null) === 'lab_reg' && ($own['home_site'] ?? null) === 'enrol');

    // ---- 7) review fixes (2.3.0) --------------------------------------------------------
    /** Any live call, with an optional "cond" part. */
    $call = function ($m, $action, $field, array $values, array $extra = [], $record = '1', $group = null, $user = 'nurse', $hash = null) {
        \REDCap::$group = $group;
        return $m->redcap_module_ajax($action, ['field' => $field, 'values' => $values] + $extra,
            149, $record, 'result', 351, 1, $hash, null, null, '', '', $user, $group);
    };
    $BR = $DATA; $BR['1'][351]['res_site'] = 'A'; $BR['2'][351]['res_site'] = 'B';

    // S1: the branch the page enforces is the branch the server answers from.
    $m = mod(); \REDCap::$data = $BR;
    $r = $call($m, 'exists-check', 'res_br', ['res_br' => 'B'], ['cond' => ['res_site' => 'B']]);
    check('cond: an unsaved selector change picks the branch (B looks in site_code)', ($r['state'] ?? null) === 'found');
    $m = mod(); \REDCap::$data = $BR;
    $r = $call($m, 'exists-check', 'res_br', ['res_br' => 'SP-2'], ['cond' => ['res_site' => 'A']], '');
    check('cond: a new record is answered from the page\'s branch', ($r['state'] ?? null) === 'found');
    $m = mod(); \REDCap::$data = $BR;
    check('no cond on a new record: no branch, nothing to answer', isset($call($m, 'exists-check', 'res_br', ['res_br' => 'SP-2'], [], '')['error']));
    $m = mod(); \REDCap::$data = $BR;
    $r = $call($m, 'exists-check', 'res_br2', ['res_br2' => 'SP-1'], ['cond' => ['home_site' => 'B']]);
    check('cond: a field of another form keeps its saved value (branch A, specimen_id)', ($r['state'] ?? null) === 'found');
    $m = mod('nurse', ['nurse' => ['forms' => ['enrol' => '0', 'lab_reg' => '1', 'result' => '1']]]); \REDCap::$data = $BR;
    $r = $call($m, 'exists-check', 'res_br2', ['res_br2' => 'SP-1'], ['cond' => ['home_site' => 'B']]);
    $r2 = $BR; $r2['1'][351]['home_site'] = 'B'; \REDCap::$data = $r2;
    $r2 = $call($m, 'exists-check', 'res_br2', ['res_br2' => 'SP-1'], ['cond' => ['home_site' => 'B']]);
    check('cond: a user who cannot read the form of the field that chose the branch gets no answer, as the page does not say which branch holds (ASSERT-2, got ' . json_encode($r) . ')',
        isset($r['error']) && !isset($r['state']) && $r === $r2);
    $m = mod(); \REDCap::$data = $BR;
    $r = $call($m, 'exists-check', 'res_sbr', ['res_sbr' => 'SP-1'], [], '1', null, null, 'hash');
    check('cond: nor does a survey whose branch rests on a field of another form (got ' . json_encode($r) . ')', isset($r['error']) && !isset($r['state']));
    $m = mod(); \REDCap::$data = $BR; $m->projectSettings['shared-reference-fields'] = 'home_site';
    $r = $call($m, 'exists-check', 'res_sbr', ['res_sbr' => 'SP-1'], [], '1', null, null, 'hash');
    check('cond: it does once the project shares that field, naming no record (got ' . json_encode($r) . ')',
        ($r['state'] ?? null) === 'found' && ($r['record'] ?? null) === null);
    $m = mod(); \REDCap::$data = $BR;
    $r = $call($m, 'exists-check', 'res_sbr2', ['res_sbr2' => 'SP-1'], ['cond' => ['res_site' => 'A']], '1', null, null, 'hash');
    check('cond: one whose branch rests on a field of its own form is (got ' . json_encode($r) . ')', ($r['state'] ?? null) === 'found');
    // [res_site]=[home_site] compares a field of the page with one of the
    // enrol form. For a user who cannot read enrol the page gets it as the
    // constant for no answer, never one worked out from the saved home_site
    // (Logic::fold, RT-S1), and defers every branch of the rule (RT-S2). So
    // does the live check, whatever res_site the request sends: no branch is
    // chosen. A user who may read enrol gets it live, home_site's saved value
    // (A) written in, as the page does.
    $noEnrol = ['nurse' => ['forms' => ['enrol' => '0', 'lab_reg' => '1', 'result' => '1']]];
    $mix = [];
    foreach (['A', 'B', 'Z'] as $g) {
        $m = mod('nurse', $noEnrol); \REDCap::$data = $BR;
        $r = $call($m, 'exists-check', 'res_mix', ['res_mix' => 'SP-1'], ['cond' => ['res_site' => $g]]);
        $mix[$g] = isset($r['state']) ? 'state ' . $r['state'] : 'error ' . ($r['error'] ?? '?');
    }
    check('cond: a sent value is not tried against a saved field the user cannot read: every guess is refused, as the page defers the rule (got ' . json_encode($mix) . ')',
        count(array_unique($mix)) === 1 && strpos($mix['A'], 'error ') === 0 && $mix['A'] !== 'error ?');
    $hit = [];
    foreach (['A', 'B'] as $g) {
        $m = mod(); \REDCap::$data = $BR;
        $hit[$g] = $call($m, 'exists-check', 'res_mix', ['res_mix' => 'SP-1'], ['cond' => ['res_site' => $g]])['state'] ?? null;
    }
    check('cond: for a user who may read it the sent value counts, as on the page (got ' . json_encode($hit) . ')',
        $hit === ['A' => 'found', 'B' => 'not-found']);
    $m = mod(); \REDCap::$data = $BR;
    $r = $call($m, 'exists-check', 'res_mix', ['res_mix' => 'SP-1'], ['cond' => ['res_site' => 'A']], '1', null, 'nurse', 'hash');
    check('cond: ...but not on a survey, whose page defers the rule for everyone (got ' . json_encode($r) . ')',
        !isset($r['state']) && isset($r['error']));
    // Only a field of the form the user has open is answered, as for a survey.
    $m = mod(); \REDCap::$data = $BR;
    $r = $m->redcap_module_ajax('exists-check', ['field' => 'res_spec', 'values' => ['res_spec' => 'SP-1']],
        149, '1', 'lab_reg', 351, 1, null, null, null, '', '', 'nurse', null);
    check('cond: a field of another form than the one open is not answered (got ' . json_encode($r) . ')',
        $r === ['error' => 'not a checkable field']);
    foreach ([['cond' => 'x'], ['cond' => array_fill_keys(array_map(function ($i) { return 'f' . $i; }, range(1, 41)), 'x')],
              ['cond' => ['Bad-Key' => 'x']], ['cond' => ['res_site' => ['1' => ['deep']]]], ['cond' => ['res_site' => str_repeat('x', 65536)]]] as $i => $bad) {
        check('cond: malformed part ' . $i . ' refused', ($call(mod(), 'exists-check', 'res_spec', ['res_spec' => 'SP-2'], $bad)['error'] ?? null) === 'malformed request');
    }
    $lc = new \ReflectionMethod(mod(), 'liveCondValues'); $lc->setAccessible(true);
    $mm = mod();
    check('cond: a checkbox arrives as code => 1/0, other fields of the form are dropped',
        $lc->invoke($mm, ['cond' => ['res_site' => ['1' => '1', '2' => 'x'], 'specimen_id' => 'SP-1']], 149, 'result') === ['res_site' => ['1' => '1', '2' => '0']]);
    $m = mod(); \REDCap::$data = $BR;
    check('unique-check: no cond on a new record, no branch', ($call($m, 'unique-check', 'res_ubr', ['res_ubr' => 'U-1'], [], '')['error'] ?? null) === 'not a checkable field');
    $m = mod(); \REDCap::$data = $BR;
    check('unique-check: the page\'s branch values are honoured too', isset($call($m, 'unique-check', 'res_ubr', ['res_ubr' => 'U-1'], ['cond' => ['res_site' => 'A']], '')['used']));

    // S2: a DAG-confined read never turns into "not found".
    $m = mod(); \REDCap::$confineTo = 'north';
    $r = ask($m, 'res_spec', ['res_spec' => 'SP-2'], '1', 7);
    check('dag read: a value saved only in another group is unknown, not not-found', ($r['state'] ?? null) === 'unknown'
        && strpos($r['why'], 'another Data Access Group') !== false);
    $m = mod(); \REDCap::$confineTo = 'north';
    check('dag read: a value in the caller\'s own group is still found', (ask($m, 'res_spec', ['res_spec' => 'SP-1'], '1', 7)['state'] ?? null) === 'found');
    $m = mod(); \REDCap::$confineTo = 'north';
    check('dag read: a record ID of another group is unknown too', (ask($m, 'res_rec', ['res_rec' => '2'], '1', 7)['state'] ?? null) === 'unknown');
    $m = mod(); \REDCap::$confineTo = 'north';
    check('dag read: "scope":"dag" never needed the other groups', (ask($m, 'res_dag', ['res_dag' => 'SP-404'], '1', 7)['state'] ?? null) === 'not-found');
    check('dag read: reads that see the other groups keep "not found"', (ask(mod(), 'res_spec', ['res_spec' => 'SP-404'], '1', 7)['state'] ?? null) === 'not-found');
    check('dag read: a caller in no group keeps "not found"', (ask(mod(), 'res_spec', ['res_spec' => 'SP-404'], '1', null)['state'] ?? null) === 'not-found');
    $AG = $DATA; $AG['1'][351] += ['res_spec' => 'SP-2'];
    // The person who saves is in that group. The audit asks for theirs, not for the record's (EXISTS-2).
    $m = mod(); \REDCap::$data = $AG; \REDCap::$confineTo = 'north'; \REDCap::$group = 7;
    $m->redcap_save_record(149, '1', 'result', 351, 7, null, null, 1);
    check('dag audit: no violation from a confined read', !array_filter(findings($m), function ($e) { return $e['field'] === 'res_spec'; }));
    check('dag audit: ...a rule problem that says why', (bool) array_filter(findings($m, 'uvalidate-unconfigurable'), function ($e) {
        return strpos($e['fields'], 'res_spec') !== false && strpos($e['why'], 'another Data Access Group') !== false; }));

    // S5: the index keeps one hit per (group, event) under a key.
    $IX = $DATA;
    for ($i = 4; $i <= 60; $i++) $IX[(string) $i] = [351 => ['record_id' => (string) $i, 'site_code' => 'B', 'redcap_data_access_group' => 'south']];
    $IX['1'][351]['res_drop'] = 'B';   // one lookup builds the index
    $m = mod(); \REDCap::$data = $IX;
    $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    $ip = new \ReflectionProperty($m, 'existsIndexes'); $ip->setAccessible(true);
    $siteIdx = null;
    foreach ($ip->getValue($m) as $k => $idx) if (is_array($idx) && strpos($k, '"site_code"') !== false) $siteIdx = $idx;
    $bKey = '2:=b';
    check('index: 58 records sharing a value cost one entry per (group, event)', $siteIdx !== null && count($siteIdx[$bKey] ?? []) === 2);
    check('index: the key names the project', (bool) array_filter(array_keys($ip->getValue($m)), function ($k) { return strpos($k, '[149,') === 0; }));

    // S6 + S4: a group-confined scan does not evaluate what it says it cannot.
    $SG = $SC; $SG['1'][351]['res_spec'] = 'SP-404';
    $m = mod(); \REDCap::$data = $SG;
    $res = $m->scanProject(149, 7, 200, null, ['valueCeiling' => 'raw']);
    check('group scan: no findings from a rule reported as not evaluated',
        !array_filter($res['violations'], function ($v) { return in_array($v['field'], ['res_spec', 'res_m', 'res_rec'], true); }));
    $planOf = function ($m, $dag = null) { $p = new \ReflectionMethod($m, 'scanPlan'); $p->setAccessible(true); return $p->invoke($m, 149, [], $dag); };
    check('plan: a project with @UVEXISTS rules has cross-record lookups', $planOf(mod())['crossRecordLookups'] === true);
    check('plan: so does a group scan that still evaluates a "scope":"dag" rule', $planOf(mod(), 7)['crossRecordLookups'] === true);
    $D5 = array_filter($DICT, function ($f) { return strpos($f['field_annotation'], '@UVEXISTS') === false; });
    check('plan: a project without them has none', $planOf(mod('nurse', null, $D5))['crossRecordLookups'] === false);
    $P = \INSPIRE\UniversalValidator\Scan\ScanPromotion::class; $O = \INSPIRE\UniversalValidator\Scan\ScanOutcome::class;
    $run = ['fence_target' => '500', 'manifest_total' => 3, 'detail_rows' => 0, 'detail_bytes' => 0];
    $ok = ['uniqueDone' => true, 'rollupDone' => true];
    $f = $P::facts($run, [\INSPIRE\UniversalValidator\Scan\ScanStore::REC_DONE => 3], $ok + ['crossRecordLookups' => true, 'windowChanges' => 2]);
    $o = $O::derive($f['facts']);
    check('promotion: lookups + changes in the window cap the run at manifest-complete', $o['coverage'] === $O::MANIFEST
        && strpos($o['why'], '@UVEXISTS') !== false);
    $f = $P::facts($run, [\INSPIRE\UniversalValidator\Scan\ScanStore::REC_DONE => 3], $ok + ['crossRecordLookups' => true, 'windowChanges' => 0]);
    check('promotion: lookups with no change in the window keep the fence', $O::derive($f['facts'])['coverage'] === $O::FENCED);
    $f = $P::facts($run, [\INSPIRE\UniversalValidator\Scan\ScanStore::REC_DONE => 3], $ok + ['windowChanges' => 5]);
    check('promotion: changes without lookups keep the fence', $O::derive($f['facts'])['coverage'] === $O::FENCED);
    // Wiring pin: the durable worker hands promotion the lookups fact, and
    // promotion counts the window's changes from the store itself (the path
    // needs a database, so tests/mysql/cases/perf.php runs it, and
    // tests/scan_service_php.php drives promote() over a window aggregate).
    // The window count used to be the service's call to a method it no longer
    // had, which this pin - a string match - could not see (W8-N1).
    $svcSrc = file_get_contents(__DIR__ . '/../php/Scan/ScanService.php');
    $proSrc = file_get_contents(__DIR__ . '/../php/Scan/ScanPromotion.php');
    check('durable scan: promotion is told about cross-record lookups and window changes',
        strpos($svcSrc, "'crossRecordLookups' => !empty(\$ctx['plan']['crossRecordLookups'])") !== false
        && strpos($proSrc, "'windowChanges' => self::kindTotal(\$aggregates, self::WINDOW_KINDS)") !== false);

    // S7: the record a DAG user names must be in their group.
    $m = mod();
    $r = ask($m, 'res_off', ['res_off' => 'SP-1'], '2', 7);
    check('record of another group: unknown', ($r['state'] ?? null) === 'unknown' && strpos($r['why'], 'not in your Data Access Group') !== false);
    check('...and none of its values was read', !array_filter(\REDCap::$calls, function ($c) {
        return ($c['records'] ?? null) === ['2'] && ($c['fields'] ?? null) !== ['record_id']; }));
    check('record of another group: unique-check refuses', ($call(mod(), 'unique-check', 'res_uniq', ['res_uniq' => 'U-1'], [], '2', 7)['error'] ?? null) === 'record not available');
    check('a record of an unreadable group name: refused', ($call(mod(), 'unique-check', 'res_uniq', ['res_uniq' => 'U-1'], [], '1', 99)['error'] ?? null) === 'record not available');
    // Not refused. This suite has no data table, so for a user in a group a
    // miss on REDCap's export is "could not check" (UNQ-2 of 2026-11-13).
    $nr = $call(mod(), 'unique-check', 'res_uniq', ['res_uniq' => 'U-1'], [], 'NEW-1', 7);
    check('a record not saved yet: not refused', !isset($nr['error']) && (isset($nr['used']) || !empty($nr['unknown'])));
    check('a caller in no group: never refused', isset($call(mod(), 'unique-check', 'res_uniq', ['res_uniq' => 'U-1'], [], '2', null)['used']));

    // S8: an unauthenticated miss costs a whole-field read, within a budget.
    $m = mod(null);
    $r = askSurvey($m, 'res_s', ['res_s' => 'SP-404']);
    check('survey budget: a miss within the budget is answered', $r === ['state' => 'not-found', 'record' => null]);
    $tier2 = ((int) floor(time() / 60)) * \INSPIRE\UniversalValidator\UniversalValidator::RATE_TIERS + 2;
    $m->rateBuckets['149|' . $tier2] = \INSPIRE\UniversalValidator\UniversalValidator::THROTTLE_SURVEY_FULL_READS;
    \REDCap::$calls = [];
    $r = askSurvey($m, 'res_s', ['res_s' => 'SP-405']);
    check('survey budget: past it, a miss is unknown and nothing more is read', ($r['state'] ?? null) === 'unknown' && fullReads() === 0);
    // EXI-7: the narrowed read costs REDCap what the full one does, so it is
    // on the budget too. (With the lookup index a hit is answered outside it.)
    \REDCap::$calls = [];
    check('survey budget: past it, a hit where no index or table answers is unknown too, and nothing is read',
        (askSurvey($m, 'res_s', ['res_s' => 'SP-2'])['state'] ?? null) === 'unknown' && !\REDCap::$calls);
    $m = mod(null);
    check('survey budget: within it, a hit is answered', (askSurvey($m, 'res_s', ['res_s' => 'SP-2'])['state'] ?? null) === 'found');
    $bucket = isset($m->rateBuckets['149|' . $tier2]) ? $m->rateBuckets['149|' . $tier2] : 0;
    check('survey budget: ...and its narrowed read was counted (got ' . $bucket . ')', $bucket === 1);
    $m = mod(null); $m->queryThrows = true;
    // No counter at all: the survey throttle refuses first (FRM-5), before the read budget is asked.
    $r = askSurvey($m, 'res_s', ['res_s' => 'SP-404']);
    check('survey budget: a counter that cannot be kept refuses the read (fail closed)',
        !in_array($r['state'] ?? null, ['found', 'not-found'], true) && (($r['state'] ?? null) === 'unknown' || isset($r['error'])) && fullReads() === 0);
    // EXI-16: a caller REDCap did not sign in is counted before any rule or
    // dictionary is read, the refused request included (as unique-check, UNQ-8).
    $anon = '149|' . (((int) floor(time() / 60)) * \INSPIRE\UniversalValidator\UniversalValidator::RATE_TIERS);
    if (session_status() === PHP_SESSION_ACTIVE) $_SESSION = [];
    $m = mod(null);
    $r = askSurvey($m, 'res_off', ['res_off' => 'SP-1']);
    check('survey throttle: a refused sessionless lookup is counted (got ' . json_encode($r) . ', ' . json_encode($m->rateBuckets) . ')',
        ($r['error'] ?? null) === 'not enabled on surveys' && ($m->rateBuckets[$anon] ?? 0) === 1);
    $r = askSurvey($m, 'no_such_field', ['no_such_field' => 'x']);
    check('survey throttle: ...and one for a field with no rule', ($r['error'] ?? null) === 'not enabled on surveys' && ($m->rateBuckets[$anon] ?? 0) === 2);
    $m = mod(null);
    $m->rateBuckets[$anon] = \INSPIRE\UniversalValidator\UniversalValidator::THROTTLE_PROJECT_ANON;
    \REDCap::$dictionaryReads = 0; \REDCap::$calls = [];
    foreach (['res_s' => 'SP-2', 'res_off' => 'SP-1'] as $tf => $tv) {
        $r = askSurvey($m, $tf, [$tf => $tv]);
        check('survey throttle: over the cap, ' . $tf . ' is refused before a rule or the dictionary is read (got ' . json_encode($r) . ')',
            strpos((string) ($r['error'] ?? ''), 'too many checks') === 0 && \REDCap::$dictionaryReads === 0 && !\REDCap::$calls);
    }
    $m = mod(); $m->rateBuckets[$anon] = 10000;
    check('survey throttle: staff are not counted by it', (ask($m, 'res_spec', ['res_spec' => 'SP-404'])['state'] ?? null) === 'not-found'
        && $m->rateBuckets[$anon] === 10000);
    $m = mod(); $m->rateBuckets['149|' . $tier2] = 10000;
    check('survey budget: staff are not on it', (ask($m, 'res_spec', ['res_spec' => 'SP-404'])['state'] ?? null) === 'not-found');

    // S9: a survey page never learns where a misconfigured rule looks.
    $ps = page(mod(null), 'survey', '1', 'result');
    $leaks = array_filter(['nat_id', 'nowhere_arm_1', 'spec_date', 'specimen_id', 'spec_tick', 'spec_dt'], function ($w) use ($ps) { return strpos($ps['html'], $w) !== false; });
    check('survey page: no configuration error names a field or event the lookup reads', !$leaks);
    if ($leaks) { foreach ($leaks as $w) { $at = strpos($ps['html'], $w); fwrite(STDERR, "LEAK $w: " . substr($ps['html'], max(0, $at - 200), 300) . "
"); } }
    $rb = ruleFor($ps, 'bad_ident');
    check('survey page: the rule still says it is misconfigured', $rb && !empty($rb['configError']));
    check('data entry page: staff still get the detail', strpos(ruleFor(page(mod(), 'form', '1', 'result'), 'bad_event')['configError'], 'nowhere_arm_1') !== false);

    // S10: a scan's index never answers a later call in the same instance.
    $m = mod(); \REDCap::$data = $SC;
    $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    $later = $SC; $later['3']['repeat_instances'][351]['lab_reg'][2] = ['specimen_id' => 'SP-77', 'site_code' => 'C'];
    $later['1'][351]['res_spec'] = 'SP-77';
    \REDCap::$data = $later; $m->logCalls = [];
    $m->redcap_save_record(149, '1', 'result', 351, null, null, null, 1);
    check('after a scan, the audit reads what is saved now', !array_filter(findings($m), function ($e) { return $e['field'] === 'res_spec'; }));

    // J6: a field the page leaves out is read as saved.
    $m = mod(); \REDCap::$data = $BR;
    check('match field of this form left out (another survey page): its saved value is used',
        (ask($m, 'res_m', ['res_m' => 'SP-2'], '2')['state'] ?? null) === 'found');
    $m = mod(); \REDCap::$data = $BR;
    check('match field of this form sent blank: nothing to match yet', (ask($m, 'res_m', ['res_m' => 'SP-2', 'res_site' => ''], '2')['state'] ?? null) === 'unknown');
    $UW = $BR; $UW['2'][351]['res_uw'] = 'U-9';
    $m = mod(); \REDCap::$data = $UW;
    check('unique "with" field left out: its saved value decides (used with B)',
        ($call($m, 'unique-check', 'res_uw', ['res_uw' => 'U-9'], [], '3')['used'] ?? null) === false);
    $UW['3'][351]['res_site'] = 'B';
    $m = mod(); \REDCap::$data = $UW;
    check('unique "with" field left out: ...the same saved B collides', ($call($m, 'unique-check', 'res_uw', ['res_uw' => 'U-9'], [], '3')['used'] ?? null) === true);

    // J7: saving the form of a "match" field re-audits the lookup; saving the
    // form it searches does not (a value there moves other records, not this one).
    $RD = $DATA; $RD['1'][351] += ['res_off' => 'SP-1', 'res_spec' => 'SP-404']; $RD['1'][351]['home_site'] = 'B';
    $m = mod(); \REDCap::$data = $RD;
    $m->redcap_save_record(149, '1', 'enrol', 351, null, null, null, 1);
    check('reverse dependency: saving the "match" field\'s form re-audits the lookup',
        (bool) array_filter(findings($m), function ($e) { return $e['field'] === 'res_off' && $e['reason'] === 'not-found'; }));
    $m = mod(); \REDCap::$data = $RD;
    $m->redcap_save_record(149, '1', 'lab_reg', 351, null, null, null, 1);
    check('reverse dependency: saving the searched form does not re-audit this record\'s lookups',
        !array_filter(findings($m), function ($e) { return $e['field'] === 'res_spec'; }));

    // ---- 8) letter case and numbers ------------------------------------------------------
    // "caseSensitive": true keeps the exact comparison.
    check('caseSensitive: "sp-2" is not "SP-2"', (ask(mod(), 'res_cs', ['res_cs' => 'sp-2'])['state'] ?? null) === 'not-found');
    check('caseSensitive: ...and "SP-2" is found', (ask(mod(), 'res_cs', ['res_cs' => 'SP-2'])['state'] ?? null) === 'found');
    // A record ID: REDCap may find a record by its exact name only.
    $LR = $DATA; $LR['XE-7'] = [351 => ['record_id' => 'XE-7', 'redcap_data_access_group' => 'north']];
    $m = mod(); \REDCap::$data = $LR;
    check('record ID in another letter case: found', (ask($m, 'res_rec', ['res_rec' => 'xe-7'])['state'] ?? null) === 'found');
    check('...after the exact read missed, by one read of every record ID', count(\REDCap::$calls) === 2
        && (\REDCap::$calls[0]['records'] ?? null) === ['xe-7'] && empty(\REDCap::$calls[1]['records'])
        && (\REDCap::$calls[1]['fields'] ?? null) === ['record_id']);
    $m = mod(); \REDCap::$data = $LR;
    ask($m, 'res_rec', ['res_rec' => 'XE-7']);
    check('record ID spelled exactly: one read', count(\REDCap::$calls) === 1);
    $m = mod(); \REDCap::$data = $LR;
    check('record ID, exact rule: "xe-7" is not "XE-7"', (ask($m, 'res_rec_cs', ['res_rec_cs' => 'xe-7'])['state'] ?? null) === 'not-found'
        && count(\REDCap::$calls) === 1);
    $m = mod(); \REDCap::$data = $LR;
    ask($m, 'res_rec', ['res_rec' => '404']);
    check('record ID with no letters: no second read', count(\REDCap::$calls) === 1);
    $m = mod(); \REDCap::$data = $LR;
    check('record ID in another letter case is still the record being edited',
        (ask($m, 'res_rec', ['res_rec' => 'xe-7'], 'XE-7')['state'] ?? null) === 'not-found');
    $LR2 = $LR; $LR2['xe-7'] = [351 => ['record_id' => 'xe-7', 'redcap_data_access_group' => 'south']];
    $fe = new \ReflectionMethod(mod(), 'findExisting'); $fe->setAccessible(true);
    $m = mod(); \REDCap::$data = $LR2;
    $hit = $fe->invoke($m, 149, ['type' => 'exists', 'existsIn' => 'record'], 'XE-7', [], 351, null, true);
    check('record IDs that differ only in case: the exact one is the one found', ($hit['record'] ?? null) === 'XE-7');
    $m = mod(null); \REDCap::$data = $LR;
    $m->rateBuckets['149|' . $tier2] = \INSPIRE\UniversalValidator\UniversalValidator::THROTTLE_SURVEY_FULL_READS;
    check('survey: the read of every record ID is within the read budget',
        (askSurvey($m, 'bad_recid', ['bad_recid' => 'xe-7'])['state'] ?? null) === 'unknown' && count(\REDCap::$calls) === 1);
    // The scan's record-ID index folds too.
    $SR = $LR; $SR['1'][351] += ['res_rec' => 'xe-7']; $SR['2'][351] += ['res_rec_cs' => 'xe-7'];
    $m = mod(); \REDCap::$data = $SR;
    $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    $hits = [];
    foreach ($res['violations'] as $v) if ($v['type'] === 'exists') $hits[] = $v['record'] . '/' . $v['field'];
    check('scan: a record ID in another case is found, unless the rule is exact', $hits === ['2/res_rec_cs']);
    // A value with letters in another case, through the scan index and the audit.
    $SF = $DATA; $SF['1'][351] += ['res_spec' => 'sp-2', 'res_cs' => 'sp-2'];
    $m = mod(); \REDCap::$data = $SF;
    $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    $hits = [];
    foreach ($res['violations'] as $v) if ($v['type'] === 'exists') $hits[] = $v['record'] . '/' . $v['field'];
    check('scan: "sp-2" is found in [specimen_id] unless the rule is exact', $hits === ['1/res_cs']);
    check('scan: a folding rule and an exact rule on one field keep separate indexes', count(array_filter(\REDCap::$calls, function ($c) {
        return empty($c['filterLogic']) && ($c['fields'] ?? null) === ['specimen_id']; })) === 2);
    $m = mod(); \REDCap::$data = $SF;
    $m->redcap_save_record(149, '1', 'result', 351, null, null, null, 1);
    $by = []; foreach (findings($m) as $e) $by[$e['field']] = $e;
    check('audit: the same answers as the scan', !isset($by['res_spec']) && isset($by['res_cs']));
    // Numbers by value when the searched field holds numbers.
    $NM = $DATA; $NM['2'][351]['spec_num'] = '007'; $NM['3'][351]['spec_cnum'] = '1,50';
    $m = mod(); \REDCap::$data = $NM;
    check('numbers: "7" finds a saved "007" in an integer field', (ask($m, 'res_num', ['res_num' => '7'])['state'] ?? null) === 'found');
    $m = mod(); \REDCap::$data = $NM;
    check('numbers: "7.0" too', (ask($m, 'res_num', ['res_num' => '7.0'])['state'] ?? null) === 'found');
    $m = mod(); \REDCap::$data = $NM;
    check('numbers: a text field searching an integer field compares by the target', (ask($m, 'res_tnum', ['res_tnum' => '07'])['state'] ?? null) === 'found');
    $m = mod(); \REDCap::$data = $NM;
    check('numbers: a decimal comma: "1,5" finds a saved "1,50"', (ask($m, 'res_cnum', ['res_cnum' => '1,5'])['state'] ?? null) === 'found');
    $m = mod(); \REDCap::$data = $NM;
    check('numbers: "8" is not "007"', (ask($m, 'res_num', ['res_num' => '8'])['state'] ?? null) === 'not-found');
    $NS = $NM; $NS['1'][351] += ['res_num' => '7.00'];
    $m = mod(); \REDCap::$data = $NS;
    $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    check('numbers: the scan index keys numbers by value', !array_filter($res['violations'], function ($v) { return $v['field'] === 'res_num'; }));
    $NC = $DATA; $NC['2'][351]['spec_calc'] = '7';
    $m = mod(); \REDCap::$data = $NC;
    check('numbers: a calc field holds numbers ("7.0" finds a calculated 7)', (ask($m, 'res_calc', ['res_calc' => '7.0'])['state'] ?? null) === 'found');
    $US = $DATA; $US['1'][351]['res_uslide'] = '50';
    $m = mod(); \REDCap::$data = $US;
    check('numbers: a slider holds numbers ("050" is used next to 50)',
        ($call($m, 'unique-check', 'res_uslide', ['res_uslide' => '050'], [], '3')['used'] ?? null) === true);
    // Record IDs: the exact spelling first, and an exact rule still finds the exact ID.
    $rim = new \ReflectionMethod(mod(), 'recordIdMatch'); $rim->setAccessible(true);
    check('record IDs: of two that differ only in case, the exact one is found',
        ($rim->invoke(null, ['xe-7' => null, 'XE-7' => null], 'XE-7', true, 'project', null, null)['record'] ?? null) === 'XE-7');
    check('record IDs: an exact rule finds the exact ID',
        ($rim->invoke(null, ['xe-7' => null, 'XE-7' => null], 'XE-7', false, 'project', null, null)['record'] ?? null) === 'XE-7');
    check('record IDs: an exact rule finds nothing in another case',
        $rim->invoke(null, ['xe-7' => null], 'XE-7', false, 'project', null, null) === null);
    // The scan never lets a record find its own ID.
    $SS = $LR; $SS['XE-7'][351]['res_rec'] = 'xe-7'; $SS['1'][351]['res_rec'] = 'xe-7';
    $m = mod(); \REDCap::$data = $SS;
    $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    $hits = [];
    foreach ($res['violations'] as $v) if ($v['type'] === 'exists') $hits[] = $v['record'] . '/' . $v['field'];
    check('scan: a record ID never finds the record that holds it', $hits === ['XE-7/res_rec']);
    // The index's memory projection: what it has grown by so far, over the records left.
    $ov = new \ReflectionMethod(mod(), 'indexOverrun'); $ov->setAccessible(true);
    check('index memory: 100 bytes after 1 of 3 records projects to 300', $ov->invoke(null, 100, 0, 1, 3, 300) === true
        && $ov->invoke(null, 100, 0, 1, 3, 301) === false);
    check('index memory: growth is measured from the start, not from zero', $ov->invoke(null, 1100, 1000, 1, 3, 1300) === true
        && $ov->invoke(null, 1100, 1000, 1, 3, 1301) === false);
    check('index memory: the last chunk is judged as it stands', $ov->invoke(null, 500, 0, 3, 3, 500) === true
        && $ov->invoke(null, 500, 0, 3, 3, 501) === false);
    check('index memory: no cap, no stop', $ov->invoke(null, PHP_INT_MAX, 0, 1, 1000, 0) === false);
    check('index memory: memory that shrank projects no growth', $ov->invoke(null, 900, 1000, 1, 3, 900) === true
        && $ov->invoke(null, 900, 1000, 1, 3, 901) === false);
    check('decimal marks: a point field searching a comma field is refused',
        strpos($cerr('bad_mark'), '"spec_cnum" holds numbers with a decimal comma and "bad_mark" holds numbers with a decimal point') !== false);
    check('decimal marks: the same mark is allowed', $cerr('res_cnum') === '' && $cerr('res_num') === '' && $cerr('res_tnum') === '');
    // The record shown to staff: of the matches the deciding read returned, one
    // in their own group first (so it can be named), then the exact spelling.
    $PR = $DATA; $PR['1'][351]['specimen_id'] = 'SP-2';   // north and south (record 2) both hold "SP-2"
    $m = mod(); \REDCap::$data = $PR;
    check('shown record: a match in the caller\'s group is preferred, so it can be named',
        ask($m, 'res_spec', ['res_spec' => 'SP-2'], '', 8) === ['state' => 'found', 'record' => '2']);
    $PE = $DATA; $PE['1'][351]['specimen_id'] = 'sp-2';   // record 1 first in the read, record 2 exact
    $m = mod(); \REDCap::$data = $PE;
    $hit = $fe->invoke($m, 149, ['type' => 'exists', 'existsIn' => 'specimen_id'], 'SP-2', [], 351, null, false);
    check('shown record: the exact spelling is preferred over an earlier match in another case', ($hit['record'] ?? null) === '2');
    $hit = $fe->invoke($m, 149, ['type' => 'exists', 'existsIn' => 'specimen_id'], 'Sp-2', [], 351, null, false);
    check('shown record: with no exact match, the first match in another case', ($hit['record'] ?? null) === '1');

    // ---- 9) @UVUNIQUE compares as @UVEXISTS does -------------------------------------------
    $UQ = $DATA;
    $UQ['1'][351] += ['res_uniq' => 'U-1', 'res_ucs' => 'U-1', 'res_unum' => '007'];
    $UQ['2'][351] += ['res_uniq' => 'u-1', 'res_ucs' => 'u-1', 'res_unum' => '7'];
    $m = mod(); \REDCap::$data = $UQ;
    $res = $m->scanProject(149, null, 200, null, ['valueCeiling' => 'raw']);
    $dup = [];
    foreach ($res['violations'] as $v) if ($v['type'] === 'unique') $dup[] = $v['record'] . '/' . $v['field'];
    sort($dup);
    check('unique scan: letter case ignored by default, numbers by value, caseSensitive exact',
        $dup === ['1/res_uniq', '1/res_unum', '2/res_uniq', '2/res_unum']);
    // The durable scan re-reads a group's values and compares them as the scan
    // grouped them, or it blocks every group the comparison joined.
    $sp = new \ReflectionMethod($m, 'scanPlan'); $sp->setAccessible(true);
    $plan = $sp->invoke($m, 149);
    check('scan plan: the fields whose unique rules all keep letter case', ($plan['uniqueExact'] ?? null) === ['res_ucs' => true]);
    $cv = function ($v, $f) use ($plan) { return \INSPIRE\UniversalValidator\Scan\ScanService::comparableValue($v, $f, $plan); };
    $tuple = function ($v, $f) use ($cv) { return \INSPIRE\UniversalValidator\Scan\UniqueFinalizer::canonicalTuple([$cv($v, $f)]); };
    check('durable verify: "U-1" and " u-1" plus a no-break space are one value', $tuple('U-1', 'res_uniq') === $tuple(" u-1\xC2\xA0", 'res_uniq'));
    check('durable verify: "007" and "7" are one number', $tuple('007', 'res_unum') === $tuple('7', 'res_unum'));
    check('durable verify: a caseSensitive field keeps "U-1" and "u-1" apart', $tuple('U-1', 'res_ucs') !== $tuple('u-1', 'res_ucs'));
    check('durable verify: different values stay different', $tuple('U-1', 'res_uniq') !== $tuple('U-2', 'res_uniq'));
    $locs = [['record' => '1', 'event_id' => 351, 'instance' => 1, 'field' => 'res_uniq'],
             ['record' => '2', 'event_id' => 351, 'instance' => 1, 'field' => 'res_uniq'],
             ['record' => '3', 'event_id' => 351, 'instance' => 1, 'field' => 'res_uniq']];
    $got = ['ok' => true, 'data' => ['1' => [351 => ['res_uniq' => 'U-1']], '2' => [351 => ['res_uniq' => ' u-1']]]];
    $rr = \INSPIRE\UniversalValidator\Scan\ScanService::rereadValues($got, $locs, $plan);
    $lk = function ($l) { return \INSPIRE\UniversalValidator\Scan\UniqueFinalizer::locKey($l); };
    check('durable reread: each value found comes back in the form it is compared in',
        $rr['ok'] === true && count($rr['values']) === 2 && $rr['values'][$lk($locs[0])] === ['=u-1']
        && $rr['values'][$lk($locs[1])] === ['=u-1']);
    check('durable reread: a failed read is passed on',
        \INSPIRE\UniversalValidator\Scan\ScanService::rereadValues(['ok' => false, 'why' => 'gone'], $locs, $plan)
            === ['ok' => false, 'values' => [], 'why' => 'gone']);
    // A field with one exact and one folding branch compares folded.
    $MX = $DICT;
    $MX['res_umix'] = f('result', '@UVUNIQUE={"when":"[home_site]=\'A\'","caseSensitive":true} @UVUNIQUE={"when":"[home_site]=\'B\'"}');
    $m = mod('nurse', null, $MX);
    $mixPlan = $sp->invoke($m, 149);
    $mixRule = null;
    foreach ($mixPlan['live'] as $r) if (($r['fields'] ?? null) === ['res_umix']) $mixRule = $r;
    check('scan plan: a field with an exact branch and a folding one compares folded',
        isset($mixRule['branches']) && count($mixRule['branches']) === 2 && ($mixPlan['uniqueExact'] ?? null) === ['res_ucs' => true]);
    $m = mod(); \REDCap::$data = $UQ;
    $m->redcap_save_record(149, '2', 'result', 351, null, null, null, 1);
    $by = []; foreach (findings($m) as $e) if ($e['type'] === 'unique') $by[$e['field']] = true;
    check('unique audit: the same answers as the scan', isset($by['res_uniq']) && isset($by['res_unum']) && !isset($by['res_ucs']));
    $m = mod(); \REDCap::$data = $UQ;
    check('unique endpoint: "u-1" is used next to "U-1"', ($call($m, 'unique-check', 'res_uniq', ['res_uniq' => 'u-1'], [], '3')['used'] ?? null) === true);
    $m = mod(); \REDCap::$data = $UQ;
    $UC = $DATA; $UC['1'][351] += ['res_ucs' => 'U-1'];
    $m = mod(); \REDCap::$data = $UC;
    check('unique endpoint, caseSensitive: "u-1" is free next to "U-1"',
        ($call($m, 'unique-check', 'res_ucs', ['res_ucs' => 'u-1'], [], '3')['used'] ?? null) === false);
    $m = mod(); \REDCap::$data = $UC;
    check('unique endpoint, caseSensitive: "U-1" is used', ($call($m, 'unique-check', 'res_ucs', ['res_ucs' => 'U-1'], [], '3')['used'] ?? null) === true);
    $m = mod(); \REDCap::$data = $UQ;
    check('unique endpoint: "07" is used next to "007" in an integer field', ($call($m, 'unique-check', 'res_unum', ['res_unum' => '07'], [], '3')['used'] ?? null) === true);

    echo "exists_php: $n checks, $fail failure(s)\n";
    exit($fail ? 1 : 0);
}
