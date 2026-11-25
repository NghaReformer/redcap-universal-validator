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
 *     the field blank gets it back; a hand-typed value is reported, not
 *     replaced; scope dag and user, "format", "key" repeats; a survey has no
 *     user; no hashing key gives no number and says so;
 *   - the audit: uvalidate-counter with no key or with value, and the
 *     findings differs / unwritten / not-numbered.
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
            return isset($all[$this->n]) ? $all[$this->n] : null;
        }
    }
}

namespace {
    class REDCap {
        public static $data = [];
        public static $dictionary = [];
        public static $rights = [];
        public static $saves = [];
        public static $refuseSave = null;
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
            return ['errors' => [], 'warnings' => [], 'ids' => array_keys($data), 'item_count' => 1];
        }
        public static function getDataDictionary($pid, $f = 'array') {
            if (!$pid) throw new \RuntimeException('needs pid');
            return self::$dictionary;
        }
        public static function getUserRights($pid = null, $user = null) { return self::$rights; }
        public static function getGroupNames($u = false, $g = null) { return ''; }
        public static function getRecordIdField() { return 'record_id'; }
    }
    class Project {
        public $project;
        public $longitudinal = false;
        public $eventInfo = [351 => ['unique_event_name' => 'event_1_arm_1', 'arm_num' => 1]];
        public $eventsForms = [351 => ['screen_form', 'visit_form']];
        public $forms = [];
        public $surveys = [];
        public function __construct($pid) { $this->project = ['missing_data_codes' => "UNK, Unknown"]; }
        public function getRepeatingFormsEvents() { return []; }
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

    function mod($dict, $data, $user = 'nurse', $ledger = null, $logMode = 'raw') {
        global $RIGHTS, $KEY;
        $GLOBALS['__TEST_USER'] = $user;
        $m = new \INSPIRE\UniversalValidator\UniversalValidator();
        $m->projectSettings = ['log-values' => $logMode];
        $m->systemSettings = ['log-hmac-key' => $KEY];
        $m->projectIdReturn = PID;
        $m->ledger = $ledger ?: new \CounterTest\CounterFakeDb();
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
    $fs = counterFindings($m);
    check('a hand-typed value is not overwritten', val('4', 'screen_seq') === '99');
    check('and the audit reports it as differs', count($fs) === 1 && $fs[0]['field'] === 'screen_seq' && ($fs[0]['reason'] ?? '') === 'differs');
    check('the ledger still gave record 4 its number (3)', isset($ledger->entry['149|screen_seq|4|0|0'])
        && (string) $ledger->entry['149|screen_seq|4|0|0']['seq'] === '3');
    // Saving another form that holds none of the counter's fields counts nothing.
    \REDCap::$data['5'] = $r2(5, ['eligible' => '1']);
    \REDCap::$saves = [];
    save($m, '5', 'visit_form');
    check('a save of a form the counter does not read counts nothing', val('5', 'screen_seq') === '' && \REDCap::$saves === []);
    // An import (no form) counts.
    $m->redcap_save_record(PID, '5', null, 351, null, null, null, 1);
    check('a save with no form (an import) counts', val('5', 'screen_seq') === '4');

    // The write is refused by REDCap: logged, the ledger keeps the number, the next save writes it.
    $ledger = new \CounterTest\CounterFakeDb();
    $m = mod($D2, ['1' => $r2(1, ['eligible' => '1'])], 'nurse', $ledger);
    \REDCap::$refuseSave = 'locked record';
    save($m, '1');
    $err = logged($m, 'uvalidate-audit-error');
    check('a refused write is logged as an audit error', val('1', 'screen_seq') === '' && count($err) >= 1);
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
    check('a survey save counts under no user, whoever is signed in', val('5', 'user_seq') === '1' && val('6', 'user_seq') === '2');

    echo "counter_module_php: $n checks, $fail failure(s)\n";
    exit($fail ? 1 : 0);
}
