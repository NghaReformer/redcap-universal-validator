<?php
/**
 * counter_module_php.php — @UVCOUNTER through the module.
 *
 * counter_php.php pins the tag's grammar and CounterAssigner; this file pins
 * the REDCap glue around them:
 *   - the field hook: a field REDCap writes itself, an ontology search and
 *     validation the number would not pass are refused;
 *   - the dictionary hook: "key" and "with" name fields of the project that
 *     hold one value, and nothing reads the counter's own field;
 *   - the page: the rule reaches the page with its field and none of its
 *     keys;
 *   - the save: the number is written as the module, only into a blank
 *     field, after "when" holds; a second save keeps it; a page that saved
 *     the field blank gets it back (and a record deleted since gets a new
 *     one); a hand-typed value is reported, not replaced; scope dag and
 *     user, "format", "key" repeats; a survey response waits for Complete
 *     and has no user; a transaction, a Missing Data Code key and changed
 *     settings give no number and say why; no hashing key gives no number
 *     and says so; the module's own write is not audited again;
 *   - the audit: uvalidate-counter with no key or with value, under each
 *     log mode, the note on the next page, and the findings differs and
 *     no-longer-counted; a fresh claim and a paused counter are no finding;
 *     the scan's read ahead.
 *
 * The project log (ValueHistory::endedSince) is a stub here; its own
 * answers are pinned by tests/counter_history_php.php.
 *
 * Run:  php tests/counter_module_php.php
 */

namespace ExternalModules {
    if (PHP_SAPI !== 'cli') {
        // A test or a tool, never a page: answer a web request with 404 and stop.
        http_response_code(404);
        exit;
    }

    class AbstractExternalModule {
        public $logCalls = [];
        public $subSettings = [];
        public $projectSettings = [];
        public $systemSettings = [];
        public $projectIdReturn = null;
        /** @var \CounterTest\CounterFakeDb|null the ledger query() answers from */
        public $ledger = null;
        public $queryLog = [];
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
        public function queryLogs($sql, $params = []) { return null; }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
        public function query($sql, $params = []) {
            $this->queryLog[] = $sql;
            if ($this->ledger === null) throw new \RuntimeException('no database');
            return $this->ledger->moduleQuery($sql, $params);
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
        public static $saves = [];
        public static $refuseSave = null;
        /** Runs after a saveData is applied, as REDCap runs the save hook again for a module's own write. */
        public static $onSave = null;
        public static function getInstrumentEventMappings($pid = null) { return null; }
        public static function getData($p) {
            $data = self::$data;
            if (isset($p['records'])) $data = array_intersect_key($data, array_fill_keys(array_map('strval', (array) $p['records']), true));
            return $data;
        }
        public static function saveData($pid, $format = 'array', $data = [], $overwrite = 'normal') {
            self::$saves[] = $data;
            if (self::$refuseSave !== null) return ['errors' => [self::$refuseSave], 'ids' => []];
            foreach ($data as $rec => $nodes) foreach ($nodes as $evt => $row) {
                if ($evt === 'repeat_instances') {
                    foreach ($row as $ev => $byKey) foreach ($byKey as $rk => $byInst) foreach ($byInst as $inst => $vals) {
                        foreach ($vals as $f => $v) self::$data[$rec]['repeat_instances'][$ev][$rk][$inst][$f] = $v;
                    }
                    continue;
                }
                foreach ($row as $f => $v) self::$data[$rec][$evt][$f] = $v;
            }
            if (self::$onSave !== null) call_user_func(self::$onSave, $data);
            return ['errors' => [], 'warnings' => [], 'ids' => array_keys($data), 'item_count' => 1];
        }
        public static function getDataDictionary($pid, $f = 'array') {
            if (!$pid) throw new \RuntimeException('needs pid');
            return self::$dictionary;
        }
        public static function getUserRights($pid = null, $user = null) { return self::$rights; }
        /** The project's groups, id => unique name, when a test sets $GLOBALS['__GROUPS']. */
        public static function getGroupNames($u = false, $g = null) { return isset($GLOBALS['__GROUPS']) ? $GLOBALS['__GROUPS'] : ''; }
        public static function getRecordIdField() { return 'record_id'; }
    }
    class Project {
        public $project;
        public $longitudinal = false;
        public $eventInfo = [351 => ['unique_event_name' => 'event_1_arm_1', 'arm_num' => 1]];
        public $eventsForms = [351 => ['screen_form', 'visit_form']];
        public $forms = [];
        public $surveys = [];
        public function __construct($pid) {
            $this->project = ['missing_data_codes' => "UNK, Unknown"];
            $this->forms = isset($GLOBALS['__FORMS']) ? $GLOBALS['__FORMS'] : [];
        }
        public function getRepeatingFormsEvents() { return isset($GLOBALS['__REPEATING']) ? $GLOBALS['__REPEATING'] : []; }
        public function getUniqueEventNames() { return [351 => 'event_1_arm_1']; }
    }

    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/counter_fake_ledger.php';

    $n = 0; $fail = 0;
    function check($label, $cond) {
        global $n, $fail; $n++;
        if (!$cond) { $fail++; fwrite(STDERR, "FAIL: $label\n"); }
    }

    const PID = 149;
    function f($form, $ann = '', $validation = '', $type = 'text', $choices = '') {
        return ['field_type' => $type, 'form_name' => $form, 'field_annotation' => $ann,
                'text_validation_type_or_show_slider_number' => $validation, 'select_choices_or_calculations' => $choices];
    }
    $RIGHTS = ['nurse' => ['forms' => ['screen_form' => '1', 'visit_form' => '1']], 'bob' => ['forms' => ['screen_form' => '1', 'visit_form' => '1']]];
    $KEY = str_repeat('ab', 32);

    /** The project log as the counters read it (ValueHistory::endedSince): tests set the answer. */
    class CounterLogStub {
        public $answer = 'no';
        public $calls = [];
        public function endedSince($record, $since, $eventId = null, $instance = null, $formFields = null) {
            $this->calls[] = [(string) $record, (int) $since, $eventId, $instance];
            return is_callable($this->answer) ? call_user_func($this->answer, (string) $record, $eventId, $instance) : $this->answer;
        }
    }
    function setPrivate($m, $prop, $value) {
        $p = new \ReflectionProperty(\INSPIRE\UniversalValidator\UniversalValidator::class, $prop);
        $p->setAccessible(true);
        $p->setValue($m, $value);
    }
    function callPrivate($m, $method, array $args) {
        $r = new \ReflectionMethod(\INSPIRE\UniversalValidator\UniversalValidator::class, $method);
        $r->setAccessible(true);
        return $r->invokeArgs($m, $args);
    }

    function mod($dict, $data, $user = 'nurse', $ledger = null, $logMode = 'raw') {
        global $RIGHTS, $KEY;
        $GLOBALS['__TEST_USER'] = $user;
        $m = new \INSPIRE\UniversalValidator\UniversalValidator();
        $m->projectSettings = ['log-values' => $logMode];
        $m->systemSettings = ['log-hmac-key' => $KEY];
        $m->projectIdReturn = PID;
        $m->ledger = $ledger ?: new \CounterTest\CounterFakeDb();
        $GLOBALS['__LOG'] = new CounterLogStub();
        setPrivate($m, 'counterLogOverride', $GLOBALS['__LOG']);
        \REDCap::$dictionary = $dict;
        \REDCap::$data = $data;
        \REDCap::$rights = $RIGHTS;
        \REDCap::$saves = [];
        \REDCap::$refuseSave = null;
        return $m;
    }
    function page($m, $rec, $form) {
        ob_start();
        $m->redcap_data_entry_form_top(PID, $rec, $form, 351, null, 1);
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
    function errOf($p, $f) { $r = ruleFor($p, $f); return $r && isset($r['configError']) ? (string) $r['configError'] : ''; }
    function logged($m, $type) {
        return array_values(array_map(function ($c) { return $c[1]; },
            array_filter($m->logCalls, function ($c) use ($type) { return $c[0] === $type; })));
    }
    function save($m, $rec, $form = 'screen_form', $survey = null) {
        $m->redcap_save_record(PID, $rec, $form, 351, null, $survey, $survey === null ? null : 3, 1);
    }
    function val($rec, $field) { return isset(\REDCap::$data[$rec][351][$field]) ? (string) \REDCap::$data[$rec][351][$field] : ''; }
    function counterFindings($m) {
        return array_values(array_filter(logged($m, 'invalid-id-saved'), function ($e) { return ($e['type'] ?? '') === 'counter'; }));
    }

    // ============================================================================
    // The hooks
    // ============================================================================
    $DICT = [
        'record_id'   => f('screen_form'),
        'eligible'    => f('screen_form', '', '', 'yesno'),
        'nid'         => f('screen_form'),
        'clinic'      => f('screen_form', '', '', 'dropdown', '1, North | 2, South'),
        'screen_seq'  => f('screen_form', '@UVCOUNTER={"when":"[eligible]=\'1\'"}', 'integer'),
        'site_seq'    => f('screen_form', '@UVCOUNTER={"when":"[eligible]=\'1\'","scope":"dag","format":"{dag}-{seq:3}"}'),
        'user_seq'    => f('screen_form', '@UVCOUNTER={"scope":"user"}'),
        'person_seq'  => f('screen_form', '@UVCOUNTER={"when":"[eligible]=\'1\'","key":["nid"]}'),
        'clinic_seq'  => f('screen_form', '@UVCOUNTER={"with":["clinic"],"from":10}'),
        'bad_default' => f('screen_form', '@UVCOUNTER @DEFAULT=\'1\''),
        'bad_calc'    => f('screen_form', '@UVCOUNTER @CALCTEXT("x")'),
        'bad_now'     => f('screen_form', '@UVCOUNTER @NOW-SERVER'),
        'bad_date'    => f('screen_form', '@UVCOUNTER', 'date_ymd'),
        'bad_fmtval'  => f('screen_form', '@UVCOUNTER={"format":"S{seq}"}', 'integer'),
        'bad_onto'    => f('screen_form', '@UVCOUNTER', '', 'text', 'BIOPORTAL:ICD10'),
        'bad_type'    => f('screen_form', '@UVCOUNTER', '', 'notes'),
        'bad_key'     => f('screen_form', '@UVCOUNTER={"key":["ghost"]}'),
        'bad_keyself' => f('screen_form', '@UVCOUNTER={"key":["bad_keyself"]}'),
        'bad_keychk'  => f('screen_form', '@UVCOUNTER={"with":["chk"]}'),
        'bad_whenself'=> f('screen_form', '@UVCOUNTER={"when":"[bad_whenself]<>\'\'"}'),
        'bad_whenref' => f('screen_form', '@UVCOUNTER={"when":"[ghost]=\'1\'"}'),
        'chk'         => f('screen_form', '', '', 'checkbox', '1, A | 2, B'),
        'v_note'      => f('visit_form'),
    ];
    $BLANK = ['record_id' => '', 'eligible' => '', 'nid' => '', 'clinic' => '', 'screen_seq' => '', 'site_seq' => '', 'user_seq' => '',
              'person_seq' => '', 'clinic_seq' => '', 'bad_default' => '', 'bad_calc' => '', 'bad_now' => '', 'bad_date' => '',
              'bad_fmtval' => '', 'bad_onto' => '', 'bad_type' => '', 'bad_key' => '', 'bad_keyself' => '', 'bad_keychk' => '',
              'bad_whenself' => '', 'bad_whenref' => '', 'chk___1' => '0', 'chk___2' => '0', 'v_note' => ''];
    function rec($id, array $vals) { global $BLANK; return [351 => array_merge($BLANK, ['record_id' => (string) $id], $vals)]; }

    $p = page(mod($DICT, ['1' => rec(1, [])]), '1', 'screen_form');
    foreach (['bad_default' => '@DEFAULT', 'bad_calc' => '@CALCTEXT', 'bad_now' => '@NOW-SERVER'] as $f => $tag) {
        check($f . ': a field REDCap writes is refused, naming ' . $tag . ' (got ' . errOf($p, $f) . ')', strpos(errOf($p, $f), 'with ' . $tag) !== false);
    }
    check('date validation: refused (got ' . errOf($p, 'bad_date') . ')', strpos(errOf($p, 'bad_date'), 'date_ymd') !== false);
    check('format with integer validation: refused', strpos(errOf($p, 'bad_fmtval'), 'no validation') !== false);
    check('an ontology search: refused', strpos(errOf($p, 'bad_onto'), 'ontology') !== false);
    check('a notes field: refused by eligibility', strpos(errOf($p, 'bad_type'), 'does not support "notes"') !== false);
    check('a key that is no field: refused (got ' . errOf($p, 'bad_key') . ')', strpos(errOf($p, 'bad_key'), '"ghost"') !== false);
    check('a key that is the counter itself: refused', strpos(errOf($p, 'bad_keyself'), 'the field this counter numbers') !== false);
    check('a checkbox "with": refused', strpos(errOf($p, 'bad_keychk'), 'checkbox') !== false);
    check('a "when" that reads the counter: refused', strpos(errOf($p, 'bad_whenself'), 'reads "bad_whenself"') !== false);
    check('a "when" naming no field: refused (got ' . errOf($p, 'bad_whenref') . ')', errOf($p, 'bad_whenref') !== '');
    foreach (['screen_seq', 'site_seq', 'user_seq', 'person_seq', 'clinic_seq'] as $f) {
        check($f . ': accepted (got ' . errOf($p, $f) . ')', ruleFor($p, $f) !== null && errOf($p, $f) === '');
    }
    check('page: none of the counter keys reaches the page', strpos($p['html'], 'counterWhen') === false
        && strpos($p['html'], 'counterKey') === false && strpos($p['html'], 'counterFormat') === false
        && strpos($p['html'], 'counterScope') === false);

    // ============================================================================
    // The save
    // ============================================================================
    $D2 = [
        'record_id'   => f('screen_form'),
        'eligible'    => f('screen_form', '', '', 'yesno'),
        'nid'         => f('screen_form'),
        'screen_seq'  => f('screen_form', '@UVCOUNTER={"when":"[eligible]=\'1\'"}', 'integer'),
        'v_note'      => f('visit_form'),
    ];
    $B2 = ['record_id' => '', 'eligible' => '', 'nid' => '', 'screen_seq' => '', 'v_note' => ''];
    $r2 = function ($id, array $vals) use ($B2) { return [351 => array_merge($B2, ['record_id' => (string) $id], $vals)]; };

    $ledger = new \CounterTest\CounterFakeDb();
    $m = mod($D2, ['1' => $r2(1, ['eligible' => '1']), '2' => $r2(2, ['eligible' => '0']), '3' => $r2(3, ['eligible' => '1'])], 'nurse', $ledger);
    save($m, '1');
    check('an eligible record gets 1, written as the module', val('1', 'screen_seq') === '1' && count(\REDCap::$saves) === 1);
    save($m, '2');
    check('an ineligible record gets nothing', val('2', 'screen_seq') === '' && count(\REDCap::$saves) === 1);
    save($m, '3');
    check('the next eligible record gets 2', val('3', 'screen_seq') === '2');
    $c = logged($m, 'uvalidate-counter');
    check('each number is logged once, with field, number and outcome', count($c) === 2 && $c[0]['field'] === 'screen_seq'
        && $c[0]['number'] === '1' && $c[0]['outcome'] === 'numbered' && $c[0]['record'] === '1');
    check('and the audit finds nothing wrong with numbered fields', counterFindings($m) === []);
    \REDCap::$saves = [];
    save($m, '1');
    check('a second save keeps the number and writes nothing', val('1', 'screen_seq') === '1' && \REDCap::$saves === []
        && count(logged($m, 'uvalidate-counter')) === 2);
    // A page opened before the number was written saves the field blank.
    \REDCap::$data['1'][351]['screen_seq'] = '';
    save($m, '1');
    check('a field saved blank gets its number back', val('1', 'screen_seq') === '1');
    // The record stops meeting "when": the number stays and comes back.
    \REDCap::$data['1'][351]['eligible'] = '0';
    \REDCap::$data['1'][351]['screen_seq'] = '';
    save($m, '1');
    check('a number given stays when "when" stops holding', val('1', 'screen_seq') === '1');
    // A hand-typed value is never replaced, and it is reported.
    \REDCap::$data['4'] = $r2(4, ['eligible' => '1', 'screen_seq' => '99']);
    save($m, '4');
    $all = counterFindings($m);
    $fs = array_values(array_filter($all, function ($e) { return $e['record'] === '4'; }));
    check('a hand-typed value is not overwritten', val('4', 'screen_seq') === '99');
    check('and the audit reports it as differs', count($fs) === 1 && $fs[0]['field'] === 'screen_seq' && ($fs[0]['reason'] ?? '') === 'differs');
    check('a numbered record that "when" no longer holds is reported as no-longer-counted',
        (bool) array_filter($all, function ($e) { return $e['record'] === '1' && $e['reason'] === 'no-longer-counted'; }));
    check('the ledger gives a field that holds text no number', !isset($ledger->entry['149|screen_seq|4|0|0'])
        || $ledger->entry['149|screen_seq|4|0|0']['seq'] === null);
    check('and logs no number for it', !array_filter(logged($m, 'uvalidate-counter'), function ($e) { return $e['record'] === '4'; }));
    // Saving another form that holds none of the counter's fields counts nothing.
    \REDCap::$data['5'] = $r2(5, ['eligible' => '1']);
    \REDCap::$saves = [];
    save($m, '5', 'visit_form');
    check('a save of a form the counter does not read counts nothing', val('5', 'screen_seq') === '' && \REDCap::$saves === []);
    // A save with no form names no form: every counter of the event runs.
    $m->redcap_save_record(PID, '5', null, 351, null, null, null, 1);
    check('a save with no form runs every counter of the event (got ' . val('5', 'screen_seq') . ')', val('5', 'screen_seq') === '3');

    // The write is refused by REDCap: logged, the ledger keeps the number, the next save writes it.
    $ledger = new \CounterTest\CounterFakeDb();
    $m = mod($D2, ['1' => $r2(1, ['eligible' => '1'])], 'nurse', $ledger);
    \REDCap::$refuseSave = 'locked record';
    save($m, '1');
    $err = logged($m, 'uvalidate-audit-error');
    check('a refused write is logged as an audit error', val('1', 'screen_seq') === '' && count($err) >= 1);
    check('and the audit reports the number the field lacks as unwritten', (bool) array_filter(counterFindings($m), function ($e) { return $e['record'] === '1' && $e['reason'] === 'unwritten'; }));
    \REDCap::$refuseSave = null;
    save($m, '1');
    check('and the next save writes the number the ledger kept', val('1', 'screen_seq') === '1');

    // No hashing key: no number, and it says so. A key that cannot be made
    // (system settings throw) leaves hmacKey() null.
    mod($D2, ['1' => $r2(1, ['eligible' => '1'])]);
    $mm = new class extends \INSPIRE\UniversalValidator\UniversalValidator {
        public function getSystemSetting($k) { if ($k === 'log-hmac-key') throw new \RuntimeException('no settings'); return null; }
    };
    $mm->projectSettings = ['log-values' => 'raw'];
    $mm->projectIdReturn = PID;
    $mm->ledger = new \CounterTest\CounterFakeDb();
    $mm->redcap_save_record(PID, '1', 'screen_form', 351, null, null, null, 1);
    $u = logged($mm, 'uvalidate-unconfigurable');
    check('no hashing key: no number, and a rule problem says why', val('1', 'screen_seq') === ''
        && (bool) array_filter($u, function ($e) { return strpos((string) $e['why'], 'hashing key') !== false; }));

    // Log mode "none": the record is a keyed hash, never its id.
    $m = mod($D2, ['77' => $r2(77, ['eligible' => '1'])], 'nurse', null, 'none');
    save($m, '77');
    $c = logged($m, 'uvalidate-counter');
    check('log mode none: the counter log names no record id, only its keyed hash', count($c) === 1
        && isset($c[0]['record_hmac']) && $c[0]['record'] === $c[0]['record_hmac'] && strpos(json_encode($c), '"77"') === false);
    $m = mod($D2, ['78' => $r2(78, ['eligible' => '1'])], 'nurse', null, 'off');
    save($m, '78');
    check('log mode off: the number is given and nothing is logged', val('78', 'screen_seq') === '1' && logged($m, 'uvalidate-counter') === []);

    // ============================================================================
    // Scope, format, key
    // ============================================================================
    $D3 = [
        'record_id'  => f('screen_form'),
        'eligible'   => f('screen_form', '', '', 'yesno'),
        'nid'        => f('screen_form'),
        'site_seq'   => f('screen_form', '@UVCOUNTER={"when":"[eligible]=\'1\'","scope":"dag","format":"{dag}-{seq:3}"}'),
        'user_seq'   => f('screen_form', '@UVCOUNTER={"scope":"user"}'),
        'person_seq' => f('screen_form', '@UVCOUNTER={"when":"[eligible]=\'1\'","key":["nid"]}'),
        'none_seq'   => f('screen_form', '@UVCOUNTER={"key":["nid"],"repeat":"none"}'),
    ];
    $B3 = ['record_id' => '', 'eligible' => '', 'nid' => '', 'site_seq' => '', 'user_seq' => '', 'person_seq' => '', 'none_seq' => ''];
    $r3 = function ($id, array $vals, $dag = '') use ($B3) {
        return [351 => array_merge($B3, ['record_id' => (string) $id, 'redcap_data_access_group' => $dag], $vals)];
    };
    $m = mod($D3, [
        '1' => $r3(1, ['eligible' => '1', 'nid' => 'A-1'], 'north'),
        '2' => $r3(2, ['eligible' => '1', 'nid' => 'a-1 '], 'south'),
        '3' => $r3(3, ['eligible' => '1', 'nid' => 'B-2'], 'north'),
        '4' => $r3(4, ['eligible' => '1', 'nid' => ''], 'north'),
    ]);
    save($m, '1');
    $GLOBALS['__TEST_USER'] = 'bob';
    save($m, '2');
    $GLOBALS['__TEST_USER'] = 'nurse';
    save($m, '3');
    save($m, '4');
    check('scope dag with format: each group counts on its own (got ' . val('1', 'site_seq') . ', ' . val('2', 'site_seq') . ', ' . val('3', 'site_seq') . ')',
        val('1', 'site_seq') === 'north-001' && val('2', 'site_seq') === 'south-001' && val('3', 'site_seq') === 'north-002');
    check('scope user: each user counts on its own', val('1', 'user_seq') === '1' && val('2', 'user_seq') === '1' && val('3', 'user_seq') === '2');
    check('key: one person counted once, case and spaces aside', val('1', 'person_seq') === '1' && val('2', 'person_seq') === '1'
        && val('3', 'person_seq') === '2');
    check('key: a blank key is not counted yet', val('4', 'person_seq') === '');
    check('repeat none: the second entry of a person stays blank', val('1', 'none_seq') === '1' && val('2', 'none_seq') === '');
    $c = logged($m, 'uvalidate-counter');
    $flat = json_encode($c);
    check('the counter log holds no key value', stripos($flat, 'A-1') === false && stripos($flat, 'B-2') === false);
    check('a repeat is logged as a repeat of the first number',
        (bool) array_filter($c, function ($e) { return $e['field'] === 'person_seq' && $e['outcome'] === 'repeat' && $e['number'] === '1'; }));
    // A survey respondent has no user: one count for all survey saves.
    \REDCap::$data['5'] = $r3(5, ['eligible' => '1', 'nid' => 'C-3'], 'north');
    \REDCap::$data['6'] = $r3(6, ['eligible' => '1', 'nid' => 'D-4'], 'north');
    save($m, '5', 'screen_form', 'hashA');
    $GLOBALS['__TEST_USER'] = 'bob';
    save($m, '6', 'screen_form', 'hashB');
    check('scope user: a survey save has no user, so it gives no number', val('5', 'user_seq') === '' && val('6', 'user_seq') === '');
    $u = logged($m, 'uvalidate-counter');
    check('and the other counters number a complete survey response', val('5', 'person_seq') === '3' && val('6', 'person_seq') === '4');
    // An open survey response (status not Complete) is not numbered yet.
    \REDCap::$data['7'] = $r3(7, ['eligible' => '1', 'nid' => 'E-5', 'screen_form_complete' => '0'], 'north');
    save($m, '7', 'screen_form', 'hashC');
    check('an open survey response waits for Complete', val('7', 'person_seq') === '');
    \REDCap::$data['7'][351]['screen_form_complete'] = '2';
    save($m, '7', 'screen_form', 'hashC');
    check('and is numbered once complete', val('7', 'person_seq') === '5');

    // ============================================================================
    // Red-team regressions (2026-11-25)
    // ============================================================================
    // The field hook and the dictionary hook.
    $D4 = [
        'record_id'  => f('screen_form', '@UVCOUNTER'),
        'eligible'   => f('screen_form', '', '', 'yesno'),
        'nid'        => f('screen_form'),
        'rich_seq'   => f('screen_form', '@RICHTEXT @UVCOUNTER'),
        'inside_seq' => f('screen_form', '@UVREQUIRED={"when":"@UVCOUNTER"}'),
        'a_seq'      => f('screen_form', '@UVCOUNTER={"when":"[b_seq]<>\'\'"}'),
        'b_seq'      => f('screen_form', '@UVCOUNTER={"when":"[a_seq]<>\'\'"}'),
        'c_seq'      => f('screen_form', '@UVCOUNTER'),
        'd_seq'      => f('screen_form', '@UVCOUNTER={"when":"[c_seq]<>\'\'"}'),
        'r_seq'      => f('visit_form', '@UVCOUNTER'),
        'ri_seq'     => f('visit_form', '@UVCOUNTER={"each":"instance"}'),
        'why'        => f('screen_form', '@UVCOUNTER'),
        'j_field'    => f('screen_form', '@UVJUSTIFY={"reason":"[why]"}'),
        'twice_seq'  => f('screen_form', '@UVCOUNTER @UVCOUNTER={"from":5}'),
    ];
    $GLOBALS['__REPEATING'] = [351 => ['visit_form' => '']];
    $p = page(mod($D4, ['1' => [351 => ['record_id' => '1']]]), '1', 'screen_form');
    check('the record ID field is refused (got ' . errOf($p, 'record_id') . ')', strpos(errOf($p, 'record_id'), 'record ID') !== false
        || strpos(errOf($p, 'record_id'), 'record id') !== false);
    check('a field that @RICHTEXT fills is refused', errOf($p, 'rich_seq') !== '');
    check('a cycle of counters is refused on both (got ' . errOf($p, 'a_seq') . ')', strpos(errOf($p, 'a_seq'), 'reads "[b_seq]"') !== false
        && strpos(errOf($p, 'b_seq'), 'reads "[a_seq]"') !== false);
    check('a counter that reads another counter, with no cycle, is kept', errOf($p, 'c_seq') === '' && errOf($p, 'd_seq') === '');
    $pv = page(mod($D4, ['1' => [351 => ['record_id' => '1']]]), '1', 'visit_form');
    check('a counter of each record on a repeating form is refused (got ' . errOf($pv, 'r_seq') . ')', errOf($pv, 'r_seq') !== '');
    check('and kept with "each":"instance"', errOf($pv, 'ri_seq') === '');
    check('a @UVJUSTIFY reason field that a counter numbers is refused (got ' . errOf($p, 'j_field') . ')', strpos(errOf($p, 'j_field'), 'why') !== false);
    check('a field with @UVCOUNTER twice is refused, naming "when" (got ' . errOf($p, 'twice_seq') . ')', strpos(errOf($p, 'twice_seq'), 'once') !== false);
    $GLOBALS['__REPEATING'] = [];

    // An Identifier key on a survey form.
    $D5 = [
        'record_id' => f('screen_form'),
        'nid'       => f('screen_form') + ['identifier' => 'y'],
        'site'      => f('screen_form'),
        'id_seq'    => f('screen_form', '@UVCOUNTER={"key":["nid"]}'),
        'ok_seq'    => f('screen_form', '@UVCOUNTER={"key":["site"]}'),
    ];
    $GLOBALS['__FORMS'] = ['screen_form' => ['survey_id' => 9], 'visit_form' => []];
    $p = page(mod($D5, ['1' => [351 => ['record_id' => '1']]]), '1', 'screen_form');
    check('an Identifier "key" on a survey form is refused (got ' . errOf($p, 'id_seq') . ')', strpos(errOf($p, 'id_seq'), 'Identifier') !== false);
    check('a key that is no Identifier is kept on a survey form', errOf($p, 'ok_seq') === '');
    $GLOBALS['__FORMS'] = [];
    $p = page(mod($D5, ['1' => [351 => ['record_id' => '1']]]), '1', 'screen_form');
    check('an Identifier "key" on a data entry form is kept', errOf($p, 'id_seq') === '');

    // A counter that reads another counter's number numbers after it, in one save.
    $D6 = [
        'record_id' => f('screen_form'),
        'c_seq'     => f('screen_form', '@UVCOUNTER={"when":"[d_seq]<>\'\'"}'),
        'd_seq'     => f('screen_form', '@UVCOUNTER'),
    ];
    $m = mod($D6, ['1' => [351 => ['record_id' => '1', 'c_seq' => '', 'd_seq' => '']]]);
    save($m, '1');
    check('a counter whose "when" reads another counter\'s number is numbered in the same save', val('1', 'd_seq') === '1' && val('1', 'c_seq') === '1');

    // A record deleted since it was numbered: the number stays given, the id is new.
    $ledger = new \CounterTest\CounterFakeDb();
    $m = mod($D2, ['1' => $r2(1, ['eligible' => '1']), '2' => $r2(2, ['eligible' => '1'])], 'nurse', $ledger);
    save($m, '1');
    \REDCap::$data['1'][351]['screen_seq'] = '';
    $GLOBALS['__LOG']->answer = 'yes';
    save($m, '1');
    check('a record made again under a deleted record\'s id gets a new number', val('1', 'screen_seq') === '2');
    check('and the retire is logged', (bool) array_filter(logged($m, 'uvalidate-counter'), function ($e) { return $e['outcome'] === 'retired' && $e['record'] === '1'; }));
    $GLOBALS['__LOG']->answer = 'no';
    save($m, '2');
    check('no later record gets the retired number', val('2', 'screen_seq') === '3');
    \REDCap::$data['2'][351]['screen_seq'] = '';
    $GLOBALS['__LOG']->answer = 'unknown';
    save($m, '2');
    $u = logged($m, 'uvalidate-unconfigurable');
    check('a log that cannot say whether the record was deleted: nothing written, and it says why', val('2', 'screen_seq') === ''
        && (bool) array_filter($u, function ($e) { return strpos((string) $e['why'], 'could not say whether this record was deleted') !== false; }));
    $GLOBALS['__LOG']->answer = 'no';
    $n0 = count($GLOBALS['__LOG']->calls);
    save($m, '2');
    save($m, '2');
    check('the log is read only while the field is blank', val('2', 'screen_seq') === '3' && count($GLOBALS['__LOG']->calls) === $n0 + 1);

    // A save inside a transaction its caller opened numbers nothing.
    $ledger = new \CounterTest\CounterFakeDb();
    $ledger->autocommit = '0';
    $m = mod($D2, ['1' => $r2(1, ['eligible' => '1']), '2' => $r2(2, ['eligible' => '1'])], 'nurse', $ledger);
    save($m, '1');
    save($m, '2');
    $u = array_filter(logged($m, 'uvalidate-unconfigurable'), function ($e) { return strpos((string) $e['why'], 'transaction') !== false; });
    check('a save inside a transaction gives no number, and says so once', val('1', 'screen_seq') === '' && val('2', 'screen_seq') === '' && count($u) === 1
        && !$ledger->entry);
    check('and the audit reports each as not-numbered', count(array_filter(counterFindings($m), function ($e) { return $e['reason'] === 'not-numbered'; })) === 2);
    $ledger->autocommit = '1';
    save($m, '1');
    check('and the next save outside one numbers it', val('1', 'screen_seq') === '1');

    // A Missing Data Code in "key" is no value.
    $D7 = [
        'record_id' => f('screen_form'),
        'nid'       => f('screen_form'),
        'k_seq'     => f('screen_form', '@UVCOUNTER={"key":["nid"]}'),
    ];
    $m = mod($D7, ['1' => [351 => ['record_id' => '1', 'nid' => 'UNK', 'k_seq' => '']], '2' => [351 => ['record_id' => '2', 'nid' => 'UNK', 'k_seq' => '']]]);
    save($m, '1');
    save($m, '2');
    $u = logged($m, 'uvalidate-unconfigurable');
    check('a Missing Data Code in "key" counts nobody', val('1', 'k_seq') === '' && val('2', 'k_seq') === '');
    check('and the audit says why', (bool) array_filter($u, function ($e) { return strpos((string) $e['why'], 'Missing Data Code') !== false; }));

    // A counter whose settings changed after it gave numbers is paused, in the save and the audit.
    $ledger = new \CounterTest\CounterFakeDb();
    $m = mod($D7, ['1' => [351 => ['record_id' => '1', 'nid' => 'A', 'k_seq' => '']], '2' => [351 => ['record_id' => '2', 'nid' => 'B', 'k_seq' => '']]], 'nurse', $ledger);
    save($m, '1');
    $D7b = $D7;
    $D7b['k_seq'] = f('screen_form', '@UVCOUNTER={"key":["nid"],"caseSensitive":true}');
    $m = mod($D7b, \REDCap::$data, 'nurse', $ledger);
    save($m, '2');
    $u = logged($m, 'uvalidate-unconfigurable');
    check('settings changed after numbers were given: no number, and it says why', val('2', 'k_seq') === ''
        && (bool) array_filter($u, function ($e) { return strpos((string) $e['why'], 'changed after it gave numbers') !== false; }));
    check('and the audit reports a rule problem, not a missing number', !array_filter(counterFindings($m), function ($e) { return $e['record'] === '2'; })
        && (bool) array_filter($u, function ($e) { return strpos((string) $e['why'], 'settings changed after it gave numbers') !== false
            && strpos((string) $e['why'], 'field not checked') !== false; }));
    $m = mod($D7, \REDCap::$data, 'nurse', $ledger);
    save($m, '2');
    check('and numbers again once they are put back', val('2', 'k_seq') === '2');

    // What the log keeps under each mode.
    $m = mod($D2, ['1' => $r2(1, ['eligible' => '1'])], 'nurse', null, 'hashed');
    save($m, '1');
    $c = logged($m, 'uvalidate-counter');
    check('log mode hashed: the number is a keyed hash, the record is named', count($c) === 1 && isset($c[0]['value_hmac'])
        && !isset($c[0]['value']) && !isset($c[0]['number']) && $c[0]['record'] === '1');
    $m = mod($D2, ['1' => $r2(1, ['eligible' => '1'])], 'nurse', null, 'none');
    save($m, '1');
    $c = logged($m, 'uvalidate-counter');
    check('log mode none: neither number nor value', count($c) === 1 && !isset($c[0]['value']) && !isset($c[0]['number']) && !isset($c[0]['value_hmac']));

    // The page after the save says which number the module wrote.
    @session_start();
    $_SESSION = [];
    $m = mod($D2, ['1' => $r2(1, ['eligible' => '1'])]);
    save($m, '1');
    ob_start(); $m->redcap_every_page_top(PID); $top = (string) ob_get_clean();
    check('the next page says the record was given its number', session_status() !== PHP_SESSION_ACTIVE
        || (strpos($top, 'The module wrote:') !== false && strpos($top, 'was given the number 1.') !== false && strpos($top, 'to look at again') === false));
    $_SESSION = [];
    $m = mod($D2, ['1' => $r2(1, ['eligible' => '1'])]);
    save($m, '1', 'screen_form', 'hashS');
    check('a survey save keeps no note', !isset($_SESSION) || $_SESSION === []);
    $_SESSION = [];

    // The scan reads a batch of entries in one statement, and the audit takes them from it.
    $ledger = new \CounterTest\CounterFakeDb();
    $m = mod($D2, ['1' => $r2(1, ['eligible' => '1']), '2' => $r2(2, ['eligible' => '1']), '3' => $r2(3, ['eligible' => '0'])], 'nurse', $ledger);
    save($m, '1');
    save($m, '2');
    $rules = callPrivate($m, 'getRules', [PID]);
    $m->queryLog = [];
    callPrivate($m, 'expectCounterEntries', [PID, $rules, ['1', '2', '3']]);
    $batch = array_filter($m->queryLog, function ($q) { return stripos($q, 'FROM uv_counter_entry') !== false; });
    check('the read ahead is one statement for the batch', count($batch) === 1);
    $m->queryLog = [];
    $e1 = callPrivate($m, 'counterEntryOf', [PID, 'screen_seq', '1', ['event' => 0, 'instance' => 0]]);
    $e3 = callPrivate($m, 'counterEntryOf', [PID, 'screen_seq', '3', ['event' => 0, 'instance' => 0]]);
    check('and each entry comes from it, a missing one too', $e1 !== null && (int) $e1['seq'] === 1 && $e3 === null && $m->queryLog === []);

    // The module's own write runs the save hook again: it numbers nothing twice and checks nothing as a person's save.
    $ledger = new \CounterTest\CounterFakeDb();
    $D2r = $D2;
    $D2r['nid'] = f('screen_form', '@UVREQUIRED');
    $m = mod($D2r, ['1' => $r2(1, ['eligible' => '1'])], 'nurse', $ledger);
    $depth = 0;
    \REDCap::$onSave = function ($data) use ($m, &$depth) {
        if (++$depth > 3) return;
        $m->redcap_save_record(PID, '1', 'screen_form', 351, null, null, null, 1);
    };
    save($m, '1');
    \REDCap::$onSave = null;
    check('a save hook run again by the module\'s own write gives no second number', val('1', 'screen_seq') === '1' && count(\REDCap::$saves) === 1
        && count(logged($m, 'uvalidate-counter')) === 1 && $depth === 1);
    $req = array_filter(logged($m, 'invalid-id-saved'), function ($e) { return ($e['field'] ?? '') === 'nid'; });
    check('and the person\'s save is audited once, not again for the module\'s write (got ' . count($req) . ')', count($req) === 1);

    // A claim being numbered right now is no finding.
    $ledger = new \CounterTest\CounterFakeDb();
    $m = mod($D2, ['1' => $r2(1, ['eligible' => '1']), '9' => $r2(9, ['eligible' => '1'])], 'nurse', $ledger);
    save($m, '1');
    $ledger->entry['149|screen_seq|9|0|0'] = ['seq' => null, 'repeat_of' => null, 'status' => \INSPIRE\UniversalValidator\Scan\CounterStore::STATUS_CLAIMING,
        'stratum_key' => '', 'source' => 'save', 'username' => 'bob', 'claim_token' => 'deadbeef', 'claimed_at' => $ledger->now,
        'assigned_at' => 0, 'unit_key' => null, 'label' => null];
    $m->logCalls = [];
    save($m, '9');
    check('a save that finds another request numbering the record reports nothing', val('9', 'screen_seq') === ''
        && !array_filter(counterFindings($m), function ($e) { return $e['record'] === '9'; }));

    // ============================================================================
    // A "when" with arithmetic that cannot be worked out (red team 2026-11-25, integration 1)
    // ============================================================================
    $AD = [
        'record_id' => f('screen_form'),
        'a'         => f('screen_form', '', 'number'),
        'b'         => f('screen_form', '', 'number'),
        'ar_seq'    => f('screen_form', '@UVCOUNTER={"when":"[a] * [b] > 0"}', 'integer'),
    ];
    $ar = function ($id, array $vals) { return [351 => array_merge(['record_id' => (string) $id, 'a' => '', 'b' => '', 'ar_seq' => ''], $vals)]; };
    $amod = function ($data) use ($AD) {
        $m = mod($AD, $data);
        $m->projectSettings['enable-condition-arithmetic'] = true;
        return $m;
    };
    // 1. the rule is live with the setting on, and a product that holds numbers the record
    $m = $amod(['1' => $ar(1, ['a' => '3', 'b' => '4'])]);
    $p = page($m, '1', 'screen_form');
    check('arith counter: the rule is live with the setting on (' . errOf($p, 'ar_seq') . ')', ruleFor($p, 'ar_seq') !== null && errOf($p, 'ar_seq') === '');
    save($m, '1');
    check('arith counter: a "when" with arithmetic that holds numbers the record (got "' . val('1', 'ar_seq') . '")', val('1', 'ar_seq') === '1');
    // the counter's own field read inside arithmetic is refused as it is outside it (integration 4)
    $SD = $AD;
    $SD['ar_seq'] = f('screen_form', '@UVCOUNTER={"when":"[ar_seq] * 2 + [a] > 0"}', 'integer');
    $m = mod($SD, ['1' => $ar(1, ['a' => '3', 'b' => '4'])]);
    $m->projectSettings['enable-condition-arithmetic'] = true;
    $p = page($m, '1', 'screen_form');
    check('arith counter: a "when" that reads the counter inside arithmetic is refused (' . errOf($p, 'ar_seq') . ')',
        strpos(errOf($p, 'ar_seq'), 'the field this counter numbers') !== false);

    // 2. a product past the digit limit: the counter cannot tell whether the person is counted
    $big = str_repeat('7', 2100);
    $m = $amod(['2' => $ar(2, ['a' => $big, 'b' => $big])]);
    save($m, '2');
    $u = array_values(array_filter(logged($m, 'uvalidate-unconfigurable'), function ($e) { return strpos(json_encode($e), 'not worked out') !== false; }));
    check('arith counter: a "when" past the digit limit gives no number', val('2', 'ar_seq') === '');
    check('arith counter: the save says why ("not worked out" as a rule problem), never a silent skip (got ' . json_encode(logged($m, 'uvalidate-unconfigurable')) . ')', count($u) >= 1);
    // settling the entry, even as not counted, would have made the counter in the ledger
    check('arith counter: and the entry is not settled (got ' . json_encode($m->ledger->def) . ')', !$m->ledger->def && !$m->ledger->entry);

    // 3. the audit / scan evaluator (findingsCounter) on the same entry
    $m = $amod(['2' => $ar(2, ['a' => $big, 'b' => $big])]);
    $rules = callPrivate($m, 'getRules', [PID]);
    $rule = null; foreach ($rules as $r) if (in_array('ar_seq', $r['fields'] ?? [], true)) $rule = $r;
    $vals = ['record_id' => '2', 'a' => $big, 'b' => $big, 'ar_seq' => ''];
    $out = callPrivate($m, 'findingsCounter', [$rule, $rule['type'], $vals, [], null, PID, '2', 351, [], ['instance' => 1]]);
    check('arith counter: the audit and the scan report a "when" not worked out as a rule problem (got ' . json_encode($out) . ')',
        count(array_filter($out['unconfigurable'], function ($e) { return strpos((string) $e['why'], 'not worked out') !== false; })) >= 1);
    // control: the same entry with a product that holds is a "not-numbered" finding
    $vals2 = ['record_id' => '2', 'a' => '3', 'b' => '4', 'ar_seq' => ''];
    $out2 = callPrivate($m, 'findingsCounter', [$rule, $rule['type'], $vals2, [], null, PID, '2', 351, [], ['instance' => 1]]);
    check('arith counter: control: a "when" that holds, not numbered, is a finding (got ' . json_encode($out2) . ')', count($out2['invalid']) === 1 && $out2['invalid'][0]['reason'] === 'not-numbered');

    // 4. a numbered entry whose "when" can no longer be worked out: no-longer-counted is not said, and nothing else is
    $ledger = new \CounterTest\CounterFakeDb();
    $m = mod($AD, ['3' => $ar(3, ['a' => '3', 'b' => '4'])], 'nurse', $ledger);
    $m->projectSettings['enable-condition-arithmetic'] = true;
    save($m, '3');
    $n3 = val('3', 'ar_seq');
    \REDCap::$data['3'][351]['a'] = $big; \REDCap::$data['3'][351]['b'] = $big;
    $m->logCalls = [];
    save($m, '3');
    check('arith counter: a numbered entry whose "when" is not worked out is reported, not passed in silence',
        count(array_filter(logged($m, 'uvalidate-unconfigurable'), function ($e) { return strpos(json_encode($e), 'not worked out') !== false; })) >= 1);
    $rule = null; foreach (callPrivate($m, 'getRules', [PID]) as $r) if (in_array('ar_seq', $r['fields'] ?? [], true)) $rule = $r;
    $out = callPrivate($m, 'findingsCounter', [$rule, $rule['type'], ['record_id' => '3', 'a' => $big, 'b' => $big, 'ar_seq' => $n3], [], null, PID, '3', 351, [], ['instance' => 1]]);
    check('arith counter: the audit and the scan report it for a numbered entry too (got ' . json_encode($out) . ')', $n3 !== '' && !$out['invalid']
        && count(array_filter($out['unconfigurable'], function ($e) { return strpos((string) $e['why'], 'not worked out') !== false; })) === 1);

    // ============================================================================
    // A record whose first save REDCap cut off (live wargame 2026-12-03, D3: pid 160 record 106)
    // ============================================================================
    $D3 = [
        'record_id' => f('screen_form'),
        'eligible'  => f('screen_form', '', '', 'yesno'),
        'c_all'     => f('screen_form', '@UVCOUNTER', 'integer'),
        'c_elig'    => f('screen_form', '@UVCOUNTER={"when":"[eligible]=\'1\'"}', 'integer'),
        'c_rng'     => f('screen_form', '@UVCOUNTER @UVRANGE={"hard":[1,3]}', 'integer'),
    ];
    $r3 = function ($id, array $vals) { return [351 => array_merge(['record_id' => (string) $id, 'eligible' => '1', 'c_all' => '', 'c_elig' => '', 'c_rng' => ''], $vals)]; };
    $audits = function ($m) { return logged($m, 'uvalidate-audit-error'); };
    // The cut request took its numbers and died before it wrote them. The log of the record holds no
    // "Create record" row, so REDCap's log says nothing ended it (tests/counter_history_php.php): the next
    // save writes the numbers back and audits the record as any other.
    $ledger = new \CounterTest\CounterFakeDb();
    $m = mod($D3, ['106' => $r3(106, [])], 'nurse', $ledger);
    save($m, '106');
    $taken = [val('106', 'c_all'), val('106', 'c_elig'), val('106', 'c_rng')];
    \REDCap::$data['106'] = $r3(106, ['c_rng' => '9']);
    \REDCap::$saves = [];
    $m->logCalls = [];
    save($m, '106');
    $hard = array_values(array_filter(logged($m, 'invalid-id-saved'), function ($e) { return ($e['field'] ?? '') === 'c_rng' && ($e['type'] ?? '') === 'range'; }));
    check('D3: numbers taken by a cut save come back on the next save (got ' . json_encode([$taken, val('106', 'c_all'), val('106', 'c_elig')]) . ')',
        $taken[0] !== '' && val('106', 'c_all') === $taken[0] && val('106', 'c_elig') === $taken[1]);
    check('D3: ... and the save is audited: a range break is logged (got ' . json_encode($hard) . ')', count($hard) === 1);
    // REDCap returns nothing for the record, not even its record ID, though the hook runs for it. Every read
    // came back empty and read as a record with every field blank: no number, no finding, no entry. One
    // entry now says so, with a fixed reason that shows whatever the debug setting.
    $m = mod($D3, ['107' => $r3(107, [])], 'nurse', $ledger);
    save($m, '107');
    $ghost = \REDCap::$data['107'];
    \REDCap::$data = [];
    \REDCap::$saves = [];
    $m->logCalls = [];
    save($m, '107');
    $e = $audits($m);
    check('D3: a saved record REDCap returns nothing for is said, once, with reason record-unseen (got ' . json_encode($m->logCalls) . ')',
        count($e) === 1 && ($e[0]['reason'] ?? null) === 'record-unseen' && ($e[0]['record'] ?? null) === '107' && ($e[0]['stage'] ?? null) === 'audit');
    check('D3: ... nothing is written, no number logged, no other entry', \REDCap::$saves === [] && !logged($m, 'uvalidate-counter')
        && !logged($m, 'invalid-id-saved') && count($m->logCalls) === 1);
    $m->projectSettings['debug-log'] = true;
    $m->logCalls = [];
    save($m, '107');
    $e = $audits($m);
    check('D3: ... with the debug setting on, the entry says why in words (got ' . json_encode($e) . ')',
        count($e) === 1 && strpos((string) ($e[0]['detail'] ?? ''), 'REDCap returns no data for this record, not even its record ID') !== false
        && strpos((string) $e[0]['detail'], 'no rule was checked and no counter gave a number') !== false);
    $m->projectSettings['debug-log'] = false;
    // a record that is not being saved (a page of a new record) still reads empty as blank: no entry
    $m->logCalls = [];
    $p = page($m, '108', 'screen_form');
    check('D3: a page of a record not made yet reads it as blank and logs nothing', ruleFor($p, 'c_rng') !== null && $audits($m) === []);
    // the module's own write runs the hook again inside the audit: the outer save keeps its own state
    \REDCap::$data = ['109' => $r3(109, [])];
    $m = mod($D3, \REDCap::$data, 'nurse', new \CounterTest\CounterFakeDb());
    save($m, '109');
    check('D3: a save that writes its own numbers is audited whole, with no record-unseen entry',
        val('109', 'c_all') !== '' && $audits($m) === []);
    // the numbers' own read finds no record: said, never dropped
    \REDCap::$data = ['110' => $r3(110, [])];
    $m = mod($D3, \REDCap::$data, 'nurse', new \CounterTest\CounterFakeDb());
    $real = \REDCap::$data;
    $flush = new \ReflectionMethod(get_class($m), 'flushCounterWrites');
    $flush->setAccessible(true);
    $queue = ['c_all' => ['form' => 'screen_form', 'text' => '5']];
    \REDCap::$data = [];
    $args = ['raw', PID, '110', 'screen_form', 351, 1, &$queue];
    $flush->invokeArgs($m, $args);
    $e = $audits($m);
    check('D3: numbers whose record REDCap returns nothing for are not dropped in silence (got ' . json_encode($e) . ')',
        count($e) === 1 && ($e[0]['stage'] ?? null) === 'counter' && \REDCap::$saves === []);
    \REDCap::$data = $real;
    // the record id read finds the record (a first read at one event can come back empty while the
    // record holds data at another): the record is seen, and the empty read stays a blank one
    $unseen = new \ReflectionMethod(get_class($m), 'savedRecordUnseen');
    $unseen->setAccessible(true);
    $saving = new \ReflectionProperty(get_class($m), 'savingRecord');
    $saving->setAccessible(true);
    $saving->setValue($m, PID . "\x1F" . '110');
    check('D3: a record REDCap returns is not taken for one it returns nothing for', $unseen->invoke($m, PID, '110') === false);
    // only the record the save audit is checking is asked about: a record REDCap holds nothing for
    // and no save is writing (a new record's page, another record) is a blank one
    $asked = new \ReflectionProperty(get_class($m), 'savedUnseen');
    $asked->setAccessible(true);
    $asked->setValue($m, null);
    check('D3: a record no save is writing is never taken for one REDCap lost', $unseen->invoke($m, PID, '111') === false);
    $saving->setValue($m, null);
    $asked->setValue($m, null);
    check('D3: ... nor is any record outside a save audit', $unseen->invoke($m, PID, '111') === false);
    $asked->setValue($m, null);
    // a save leaves no record marked as being saved, so a later read of it is not taken for the save's
    save($m, '110');
    check('D3: a save leaves no record marked as being saved', $saving->getValue($m) === null);

    // ============================================================================
    // Edge tests (2026-12-08): what the edge suite found, through the module
    // ============================================================================
    $DE = [
        'record_id'  => f('screen_form'),
        'eligible'   => f('screen_form', '', '', 'yesno'),
        'nid'        => f('screen_form'),
        'site_seq'   => f('screen_form', '@UVCOUNTER={"when":"[eligible]=\'1\'","scope":"dag","format":"{dag}-{seq:3}"}'),
        'person_seq' => f('screen_form', '@UVCOUNTER={"when":"[eligible]=\'1\'","key":["nid"]}'),
    ];
    $re = function ($id, array $vals, $dag = '') {
        return [351 => array_merge(['record_id' => (string) $id, 'eligible' => '', 'nid' => '', 'site_seq' => '', 'person_seq' => '',
            'redcap_data_access_group' => $dag], $vals)];
    };
    // F1: REDCap makes a group's unique name from its name, so renaming the
    // group renames it (pid 160 live, "edge_rename" became "edge_site_moved").
    // The count goes on where it was; the text shows the new name.
    $ledger = new \CounterTest\CounterFakeDb();
    $GLOBALS['__GROUPS'] = [10 => 'north'];
    $m = mod($DE, ['1' => $re(1, ['eligible' => '1', 'nid' => 'G-1'], 'north'), '2' => $re(2, ['eligible' => '1', 'nid' => 'G-2'], 'north')], 'nurse', $ledger);
    save($m, '1');
    save($m, '2');
    check('F1: a group counts 001, 002', val('1', 'site_seq') === 'north-001' && val('2', 'site_seq') === 'north-002');
    $GLOBALS['__GROUPS'] = [10 => 'north_renamed'];
    \REDCap::$data['1'][351]['redcap_data_access_group'] = 'north_renamed';
    \REDCap::$data['2'][351]['redcap_data_access_group'] = 'north_renamed';
    \REDCap::$data['3'] = $re(3, ['eligible' => '1', 'nid' => 'G-3'], 'north_renamed');
    $m = mod($DE, \REDCap::$data, 'nurse', $ledger);
    save($m, '3');
    check('F1: renamed, the group goes on at 003 under its new name (got ' . val('3', 'site_seq') . ')', val('3', 'site_seq') === 'north_renamed-003');
    $m->logCalls = [];
    save($m, '1');
    check('F1: and a record numbered before the rename keeps its text, with no finding',
        val('1', 'site_seq') === 'north-001' && !array_filter(counterFindings($m), function ($e) { return $e['field'] === 'site_seq'; }));
    // A new group takes the old name: it is another group, with a count of its own.
    $GLOBALS['__GROUPS'] = [10 => 'north_renamed', 11 => 'north'];
    \REDCap::$data['4'] = $re(4, ['eligible' => '1', 'nid' => 'G-4'], 'north');
    $m = mod($DE, \REDCap::$data, 'nurse', $ledger);
    save($m, '4');
    check('F1: a new group under the old name counts from 001 (got ' . val('4', 'site_seq') . ')', val('4', 'site_seq') === 'north-001');
    check('F1: its token is "#" and its id, since the old name stands for group 10',
        isset($ledger->group['149|11']) && $ledger->group['149|11'] === '#11' && $ledger->group['149|10'] === 'north');
    unset($GLOBALS['__GROUPS']);
    // With no group id to read (REDCap answers no list), the name stands for the group, as before.
    $ledger = new \CounterTest\CounterFakeDb();
    $m = mod($DE, ['1' => $re(1, ['eligible' => '1', 'nid' => 'G-1'], 'west')], 'nurse', $ledger);
    save($m, '1');
    check('F1: no group list: numbered under the name, no token made', val('1', 'site_seq') === 'west-001' && $ledger->group === []);

    // F2: a "key" corrected after the number was given.
    $ledger = new \CounterTest\CounterFakeDb();
    $m = mod($DE, ['1' => $re(1, ['eligible' => '1', 'nid' => 'A-1']), '2' => $re(2, ['eligible' => '1', 'nid' => 'B-2'])], 'nurse', $ledger);
    save($m, '1');
    save($m, '2');
    \REDCap::$data['1'][351]['nid'] = 'B-2';
    $m->logCalls = [];
    save($m, '1');
    $f = array_values(array_filter(counterFindings($m), function ($e) { return $e['field'] === 'person_seq'; }));
    check('F2: a key corrected to a person who holds another number: the number stays, and the audit says key-changed (got ' . json_encode($f) . ')',
        val('1', 'person_seq') === '1' && count($f) === 1 && $f[0]['reason'] === 'key-changed' && $f[0]['record'] === '1');
    check('F2: and the correction is logged as rekeyed, with the number it holds',
        (bool) array_filter(logged($m, 'uvalidate-counter'), function ($e) { return $e['field'] === 'person_seq' && $e['outcome'] === 'rekeyed' && $e['number'] === '1'; }));
    $m->logCalls = [];
    save($m, '1');
    $f = array_values(array_filter(counterFindings($m), function ($e) { return $e['field'] === 'person_seq'; }));
    check('F2: a later save reads the conflict back from the ledger, with no second rekeyed entry',
        count($f) === 1 && $f[0]['reason'] === 'key-changed' && !array_filter(logged($m, 'uvalidate-counter'), function ($e) { return $e['outcome'] === 'rekeyed'; }));
    \REDCap::$data['5'] = $re(5, ['eligible' => '1', 'nid' => 'A-1']);
    save($m, '5');
    check('F2: the wrong value, saved for someone new, is counted as someone new (got ' . val('5', 'person_seq') . ')', val('5', 'person_seq') === '3');
    // The wrong value was saved twice before the fix: the second record keeps
    // the person, and the audit asks staff to check it (holder-changed).
    $ledger = new \CounterTest\CounterFakeDb();
    $m = mod($DE, ['1' => $re(1, ['eligible' => '1', 'nid' => 'C-1']), '6' => $re(6, ['eligible' => '1', 'nid' => 'C-1'])], 'nurse', $ledger);
    save($m, '1');
    save($m, '6');
    check('F2: the second record of one value repeats the first number', val('6', 'person_seq') === '1');
    \REDCap::$data['1'][351]['nid'] = 'D-9';
    $m->logCalls = [];
    save($m, '1');
    check('F2: the first record\'s key fixed to someone counted nowhere: no finding for it',
        !array_filter(counterFindings($m), function ($e) { return $e['field'] === 'person_seq'; }));
    $m->logCalls = [];
    save($m, '6');
    $f = array_values(array_filter(counterFindings($m), function ($e) { return $e['field'] === 'person_seq'; }));
    check('F2: the record that repeats its number is reported as holder-changed (got ' . json_encode($f) . ')',
        count($f) === 1 && $f[0]['reason'] === 'holder-changed' && $f[0]['record'] === '6');
    \REDCap::$data['7'] = $re(7, ['eligible' => '1', 'nid' => 'C-1']);
    $m->logCalls = [];
    save($m, '7');
    $f = array_values(array_filter(counterFindings($m), function ($e) { return $e['field'] === 'person_seq'; }));
    check('F2: and a third record of the old value repeats that number too, reported on the save that gives it (got ' . json_encode($f) . ')',
        val('7', 'person_seq') === '1' && count($f) === 1 && $f[0]['reason'] === 'holder-changed' && $f[0]['record'] === '7');
    // A repeat whose key is corrected to someone counted nowhere holds another person's number.
    \REDCap::$data['7'][351]['nid'] = 'Z-0';
    $m->logCalls = [];
    save($m, '7');
    $f = array_values(array_filter(counterFindings($m), function ($e) { return $e['field'] === 'person_seq'; }));
    check('F2: a repeat whose key is corrected to someone counted nowhere: key-changed on that save (got ' . json_encode($f) . ')',
        count($f) === 1 && $f[0]['reason'] === 'key-changed');
    $m->logCalls = [];
    save($m, '7');
    $f = array_values(array_filter(counterFindings($m), function ($e) { return $e['field'] === 'person_seq'; }));
    check('F2: and on a later save, read from the ledger, as the save said (got ' . json_encode($f) . ')',
        count($f) === 1 && $f[0]['reason'] === 'key-changed' && val('7', 'person_seq') === '1');
    $rules = callPrivate($m, 'getRules', [PID]);
    callPrivate($m, 'expectCounterEntries', [PID, $rules, ['1', '6', '7']]);
    $memo = (new \ReflectionProperty(get_class($m), 'counterUnitMemo'));
    $memo->setAccessible(true);
    $owners = array_values(array_filter($memo->getValue($m), function ($o) { return $o !== null && $o['record'] === '1'; }));
    check('F2: the scan reads each person ahead with who holds them and whom the holder names now',
        count($owners) === 2 && count(array_unique(array_map(function ($o) { return $o['owner_unit']; }, $owners))) === 1);

    // F3: a "format" with a space beside {dag}, on a record in no group: the text is trimmed, so it matches the field.
    $D8 = [
        'record_id' => f('screen_form'),
        'sp_seq'    => f('screen_form', '@UVCOUNTER={"scope":"dag","format":"{dag} {seq:3}"}'),
    ];
    $ledger = new \CounterTest\CounterFakeDb();
    $m = mod($D8, ['1' => [351 => ['record_id' => '1', 'sp_seq' => '', 'redcap_data_access_group' => '']],
                   '2' => [351 => ['record_id' => '2', 'sp_seq' => '', 'redcap_data_access_group' => 'east']]], 'nurse', $ledger);
    save($m, '1');
    save($m, '2');
    $m->logCalls = [];
    save($m, '1');
    save($m, '2');
    check('F3: a record in no group is given "001", not " 001", and no finding follows (got "' . val('1', 'sp_seq') . '")',
        val('1', 'sp_seq') === '001' && val('2', 'sp_seq') === 'east 001' && counterFindings($m) === []);

    // F7: a deleted record's text typed into another record (a copy): the number stays with the deleted record.
    foreach (['yes' => ['', 'differs'], 'no' => ['1', null]] as $answer => $want) {
        $ledger = new \CounterTest\CounterFakeDb();
        $m = mod($D2, ['1' => $r2(1, ['eligible' => '1'])], 'nurse', $ledger);
        save($m, '1');
        unset(\REDCap::$data['1']);
        \REDCap::$data['2'] = $r2(2, ['eligible' => '1', 'screen_seq' => '1']);
        $GLOBALS['__LOG']->answer = function ($rec) use ($answer) { return $rec === '1' ? $answer : 'no'; };
        $m->logCalls = [];
        save($m, '2');
        $e2 = isset($ledger->entry['149|screen_seq|2|0|0']) ? $ledger->entry['149|screen_seq|2|0|0'] : null;
        $f = array_values(array_filter(counterFindings($m), function ($e) { return $e['record'] === '2'; }));
        check('F7: the log says record 1 was ' . ($answer === 'yes' ? 'deleted' : 'renamed') . ': its number '
            . ($answer === 'yes' ? 'stays with it, and the copy is reported' : 'moves to record 2') . ' (got ' . json_encode([$e2 === null ? null : $e2['seq'], $f]) . ')',
            $answer === 'yes'
                ? ($e2 === null || $e2['seq'] === null) && count($f) === 1 && $f[0]['reason'] === 'differs'
                : $e2 !== null && (int) $e2['seq'] === 1 && $f === []);
    }
    $GLOBALS['__LOG']->answer = 'no';

    echo "counter_module_php: $n checks, $fail failure(s)\n";
    exit($fail ? 1 : 0);
}
