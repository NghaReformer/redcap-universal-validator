<?php
/**
 * arith_module_php.php — arithmetic in conditions through the module.
 *
 * arith_php.php pins the arithmetic itself; this file pins the REDCap glue:
 *   - the project setting "enable-condition-arithmetic": off, a rule that uses
 *     arithmetic is refused on its form and in the Configure dialog, with how
 *     to turn it on; turned on in the same save, the rule is saved; turned
 *     off, stored rules are kept; a field that can hold text is refused,
 *   - the page: the rule's tree carries the arithmetic; an off-page field is
 *     baked one at a time for a viewer entitled to it, the sum never; a
 *     viewer without rights to the other form, or a survey respondent, gets
 *     no value of it and the rule is deferred,
 *   - the post-save audit: a sum that does not hold is logged with the rule
 *     text, never a computed value; a blank item, a Missing Data Code (a
 *     numeric one too) gives no answer; a number past the digit limit and a
 *     spent budget are rule problems, never a silent pass, and each save has
 *     its own budget,
 *   - the scan: the same findings and rule problems.
 *
 * Run:  php tests/arith_module_php.php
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
        public static $mappings = null;
        public static function getInstrumentEventMappings($pid = null) { return self::$mappings; }
        /**
         * As REDCap answers: the records asked for, and with "fields" only
         * those fields and the record ID field, in every event and instance,
         * so a field the module forgets to ask for is missing as it would be
         * on the server.
         */
        public static function getData($p) {
            $data = self::$data;
            if (isset($p['records'])) $data = array_intersect_key($data, array_fill_keys(array_map('strval', (array) $p['records']), true));
            if (empty($p['fields'])) return $data;
            $want = array_fill_keys(array_merge([self::getRecordIdField()], array_map('strval', (array) $p['fields'])), true);
            foreach ($data as $rec => $node) {
                foreach ($node as $ev => $row) {
                    if ($ev !== 'repeat_instances') {
                        if (is_array($row)) $data[$rec][$ev] = array_intersect_key($row, $want);
                        continue;
                    }
                    foreach ($row as $e => $forms) foreach ($forms as $form => $instances) foreach ($instances as $i => $values) {
                        $data[$rec]['repeat_instances'][$e][$form][$i] = array_intersect_key($values, $want);
                    }
                }
            }
            return $data;
        }
        public static function getDataDictionary($pid, $f = 'array') {
            if (!$pid) throw new \RuntimeException('needs pid');
            return self::$dictionary;
        }
        public static function getUserRights($pid = null, $user = null) { return self::$rights; }
        public static function getGroupNames($u = false, $g = null) { return $g === null ? [] : ''; }
        public static function getRecordIdField() { return 'record_id'; }
    }
    /** The project's design, as REDCap's \Project offers it: set the statics before each mod(). */
    class Project {
        public static $codes = '';
        public static $isLongitudinal = false;
        public static $eventInfoAll = [];
        public static $eventsFormsAll = [];
        public static $repeats = [];
        public static $unreadable = false;
        /** form => ['survey_id' => id], and survey id => its settings (JUS-5) */
        public static $formsAll = [];
        public static $surveysAll = [];
        public $forms;
        public $surveys;
        public $project;
        public $longitudinal;
        public $eventInfo;
        public $eventsForms;
        public function __construct($pid) {
            if (self::$unreadable) throw new \RuntimeException('project unreadable');
            $this->project = ['missing_data_codes' => self::$codes];
            $this->longitudinal = self::$isLongitudinal;
            $this->eventInfo = self::$eventInfoAll;
            $this->eventsForms = self::$eventsFormsAll;
            $this->forms = self::$formsAll;
            $this->surveys = self::$surveysAll;
        }
        public function getRepeatingFormsEvents() { return self::$repeats; }
        public function getUniqueEventNames() {
            $out = [];
            foreach (self::$eventInfoAll as $id => $row) $out[$id] = $row['unique_event_name'];
            return $out;
        }
    }

    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';
    require_once __DIR__ . '/support/ArrayScanStore.php';
    require_once __DIR__ . '/writeonce_fake_log.php';

    use INSPIRE\UniversalValidator\AnnotationRules;
    use INSPIRE\UniversalValidator\UniversalValidator;

    $n = 0; $fail = 0;
    function check($label, $cond) {
        global $n, $fail; $n++;
        if (!$cond) { $fail++; fwrite(STDERR, "FAIL: $label\n"); }
    }

    const PID = 149;
    const ON = ['enable-condition-arithmetic' => true];
    function f($form, $ann = '', $validation = '', $type = 'text', $choices = '') {
        return ['field_type' => $type, 'form_name' => $form, 'field_annotation' => $ann,
                'text_validation_type_or_show_slider_number' => $validation, 'select_choices_or_calculations' => $choices];
    }
    \Project::$isLongitudinal = false;
    \Project::$eventInfoAll = [351 => ['unique_event_name' => 'event_1_arm_1', 'arm_num' => 1]];
    \Project::$eventsFormsAll = [351 => ['enrol_form', 'visit_form']];
    \Project::$repeats = [];
    \Project::$codes = "UNK, Unknown\n-99, Not asked";
    \REDCap::$mappings = null;
    $FULL = ['nurse' => ['forms' => ['enrol_form' => '1', 'visit_form' => '1']]];
    $VISIT = ['nurse' => ['forms' => ['enrol_form' => '0', 'visit_form' => '1']]];

    function mod($dict, $data, $rights, array $settings = []) {
        $GLOBALS['__TEST_USER'] = 'nurse';
        $m = new UniversalValidator();
        $m->projectSettings = array_merge(['log-values' => 'raw'], $settings);
        $m->projectIdReturn = PID;
        \REDCap::$dictionary = $dict;
        \REDCap::$data = $data;
        \REDCap::$rights = $rights;
        return $m;
    }
    function page($m, $rec, $form, $ctx = 'form') {
        ob_start();
        if ($ctx === 'survey') $m->redcap_survey_page_top(PID, $rec, $form, 351, null, 'hash', null, 1);
        else $m->redcap_data_entry_form_top(PID, $rec, $form, 351, null, 1);
        $html = ob_get_clean();
        preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm);
        return ['html' => $html, 'cfg' => json_decode(isset($mm[1]) ? $mm[1] : 'null', true)];
    }
    function ruleOn($p, $f) {
        foreach ((isset($p['cfg']['rules']) ? $p['cfg']['rules'] : []) as $r) {
            if (in_array($f, isset($r['fields']) ? $r['fields'] : [], true)) return $r;
        }
        return null;
    }
    function logged($m, $msg) {
        return array_values(array_map(function ($c) { return $c[1]; },
            array_filter($m->logCalls, function ($c) use ($msg) { return $c[0] === $msg; })));
    }
    function save($m, $form, $rec = '2') {
        $m->redcap_save_record(PID, $rec, $form, 351, null, null, null, 1);
        return $m;
    }
    function invalidOn($m, $field) {
        return array_values(array_filter(logged($m, 'invalid-id-saved'), function ($e) use ($field) { return $e['field'] === $field; }));
    }

    $big = '1' . str_repeat('0', 2100);
    $DICT = [
        'record_id' => f('enrol_form'),
        'x'         => f('enrol_form', '', 'integer'),
        'y'         => f('enrol_form', '', 'integer'),
        'note'      => f('enrol_form', '', '', 'notes'),
        'vd'        => f('enrol_form', '', 'date_ymd'),
        'rad'       => f('enrol_form', '', '', 'radio', '1, One | x, Other'),
        'rn'        => f('enrol_form', '', '', 'radio', '1, One | 2, Two | -9, Not known'),
        'dd'        => f('enrol_form', '', '', 'dropdown', '0, None | 1.5, Some'),
        'yn'        => f('enrol_form', '', '', 'yesno'),
        'tf'        => f('enrol_form', '', '', 'truefalse'),
        'cb'        => f('enrol_form', '', '', 'checkbox', '1, A | 2, B'),
        'cl'        => f('enrol_form', '', '', 'calc', '[x]+1'),
        'sl'        => f('enrol_form', '', '', 'slider'),
        'txt'       => f('enrol_form'),
        'em'        => f('enrol_form', '', 'email'),
        'a'         => f('visit_form', '', 'integer'),
        'b'         => f('visit_form', '', 'number_comma_decimal'),
        't'         => f('visit_form', '@UVASSERT="[t] = [a] + [b]"', 'number'),
        'u'         => f('visit_form', '@UVASSERT="[u] = [x] + [y]"', 'integer'),
        'g'         => f('visit_form', '@UVREQUIRED={"when":"[a] * 2 > 10"}'),
        'big'       => f('visit_form', '', 'integer'),
        'lim'       => f('visit_form', '@UVASSERT="[lim] < [big] * [big]"', 'integer'),
    ];
    $ROW = ['record_id' => '2', 'x' => '31337', 'y' => '42424', 'note' => '', 'a' => '3', 'b' => '4', 't' => '7', 'u' => '73761',
        'g' => '', 'big' => '5', 'lim' => '1'];
    $data = function (array $over = []) use ($ROW) { return ['2' => [351 => array_merge($ROW, $over)]]; };

    // ---- 1) the project setting -------------------------------------------------------
    $p = page(mod($DICT, $data(), $FULL), '2', 'visit_form');
    $r = ruleOn($p, 't');
    check('setting off: a rule with arithmetic is refused on its form, saying how to allow it',
        $r && isset($r['configError']) && strpos($r['configError'], AnnotationRules::ARITH_OFF) !== false);
    $r = ruleOn($p, 'g');
    check('setting off: a "when" with arithmetic is refused too', $r && isset($r['configError']) && strpos($r['configError'], AnnotationRules::ARITH_OFF) !== false);
    $m = save(mod($DICT, $data(['t' => '8']), $FULL), 'visit_form');
    check('setting off: the save logs no finding for the refused rule', !invalidOn($m, 't'));
    $p = page(mod($DICT, $data(), $FULL, ON), '2', 'visit_form');
    $r = ruleOn($p, 't');
    check('setting on: the rule is live, its test a tree with arithmetic',
        $r && empty($r['configError']) && $r['assertAst'] === ['cmp', '=', ['ref', 't', null], ['arith', '+', [['ref', 'a', null], ['ref', 'b', null]]]]);
    $r = ruleOn($p, 'g');
    check('setting on: the "when" is live too', $r && empty($r['configError']) && isset($r['whenAst'][2]) && $r['whenAst'][2][0] === 'arith');
    $m = mod($DICT, $data(), $FULL);
    $vs = function ($settings) use ($m) {
        return $m->validateSettings(array_merge(['rules' => [1], 'rule-type' => ['constraint'], 'fields-csv' => ['a'], 'assert' => ['[a] <= [x] * 2']], $settings));
    };
    $e = $vs([]);
    check('settings: a rule with arithmetic is refused while the setting is off (' . json_encode($e) . ')',
        is_string($e) && strpos($e, AnnotationRules::ARITH_OFF) !== false);
    check('settings: and saved with the setting turned on in the same save', $vs(['enable-condition-arithmetic' => true]) === null);
    $m = mod($DICT, $data(), $FULL, ON);
    $vs2 = function ($settings) use ($m) {
        return $m->validateSettings(array_merge(['rules' => [1], 'rule-type' => ['constraint'], 'fields-csv' => ['a'], 'assert' => ['[a] <= [x] * 2']], $settings));
    };
    check('settings: turning the setting off keeps the rule for when it is turned on again', $vs2(['enable-condition-arithmetic' => false]) === null);
    $e = $m->validateSettings(['enable-condition-arithmetic' => true, 'rules' => [1], 'rule-type' => ['constraint'], 'fields-csv' => ['a'], 'assert' => ['[a] <= [note] * 2']]);
    check('settings: a Notes field in arithmetic is refused (' . json_encode($e) . ')', is_string($e) && strpos($e, 'Arithmetic needs a field that holds numbers') !== false);
    $e = $m->validateSettings(['enable-condition-arithmetic' => true, 'rules' => [1], 'rule-type' => ['constraint'], 'fields-csv' => ['a'],
        'assert' => ['[a] <= [x] * 2'], 'when' => ['[a] + [b] > 1']]);
    check('settings: a "when" with arithmetic is saved with the setting on', $e === null);

    // the kinds of field arithmetic reads (conditionKindProblem)
    $kind = function ($assert) use ($m) {
        return $m->validateSettings(['enable-condition-arithmetic' => true, 'rules' => [1], 'rule-type' => ['constraint'], 'fields-csv' => ['a'],
            'assert' => [$assert]]);
    };
    foreach (['[a] <= [x] * 2' => 'an integer field', '[a] <= [b] * 2' => 'a number field with a decimal comma', '[a] <= [rn] * 2' => 'a radio field whose codes are numbers',
              '[a] <= [dd] * 2' => 'a dropdown field whose codes are numbers', '[a] <= [yn] + [tf]' => 'yes/no and true/false fields',
              '[a] <= [cb(1)] + [cb(2)]' => 'checkbox options', '[a] <= [cl] - 1' => 'a calc field', '[a] <= [sl] / 2' => 'a slider'] as $assert => $what) {
        $e = $kind($assert);
        check('kinds: arithmetic reads ' . $what . ' (' . json_encode($e) . ')', $e === null);
    }
    foreach (['[a] <= [note] * 2' => ['a Notes field', 'Arithmetic needs a field that holds numbers'],
              '[a] <= [txt] * 2' => ['a Text field with no validation', 'is a Text field with no number validation'],
              '[a] <= [em] * 2' => ['an email field', 'Arithmetic needs a field that holds numbers'],
              '[a] <= [vd] + 1' => ['a date field', '@UVWINDOW'],
              '[a] <= [rad] * 2' => ['a radio field with a code that is no number', 'its choice code "x" is not a number'],
              '[a] <= [cb] * 2' => ['a whole checkbox', ''],
              'abs([txt]) > 1' => ['a Text field inside abs()', 'is a Text field with no number validation'],
              '[a] * 2 = [note]' => ['a Notes field compared with arithmetic', 'Arithmetic needs a field that holds numbers']] as $assert => $why) {
        $e = $kind($assert);
        check('kinds: arithmetic refuses ' . $why[0] . ' (' . json_encode($e) . ')', is_string($e) && ($why[1] === '' || strpos($e, $why[1]) !== false));
    }

    // ---- 2) the page fold: privacy --------------------------------------------------------
    $p = page(mod($DICT, $data(), $FULL, ON), '2', 'visit_form');
    $r = ruleOn($p, 'u');
    check('fold: an entitled viewer gets each off-page field baked as its own number (' . json_encode($r['assertAst'] ?? null) . ')',
        $r && $r['assertAst'] === ['cmp', '=', ['ref', 'u', null], ['arith', '+', [['lit', '31337'], ['lit', '42424']]]]);
    check('fold: the page never holds the sum of the off-page fields', strpos($p['html'], '73761') === false);
    check('fold: the sum is not in the rule sent to the page', strpos(json_encode($r), '73761') === false);
    check('fold: both baked fields are named for the reload warning', $r && isset($r['snapshotFields']) && in_array('x', (array) $r['snapshotFields'], true)
        && in_array('y', (array) $r['snapshotFields'], true));
    // an off-page checkbox option is baked as 1 when ticked and 0 when not (integration 4)
    $CD = $DICT;
    $CD['w'] = f('visit_form', '@UVASSERT="[w] = [cb(2)] + [cb(1)]"', 'integer');
    $r = ruleOn(page(mod($CD, $data(['cb' => ['1' => '0', '2' => '1'], 'w' => '1']), $FULL, ON), '2', 'visit_form'), 'w');
    check('fold: an off-page checkbox option is baked as 1 or 0 (' . json_encode($r['assertAst'] ?? null) . ')',
        $r && $r['assertAst'] === ['cmp', '=', ['ref', 'w', null], ['arith', '+', [['lit', '1'], ['lit', '0']]]]);
    $p = page(mod($DICT, $data(), $VISIT, ON), '2', 'visit_form');
    $r = ruleOn($p, 'u');
    check('fold: a viewer without rights to the other form gets no value of it', strpos($p['html'], '31337') === false && strpos($p['html'], '42424') === false
        && strpos(json_encode($r), '73761') === false);
    check('fold: and the rule is deferred: the page blocks nothing on it', $r && !empty($r['deferred']));
    $GLOBALS['__TEST_USER'] = null;
    $m = mod($DICT, $data(), $FULL, ON);
    $GLOBALS['__TEST_USER'] = null;
    $p = page($m, '2', 'visit_form', 'survey');
    $r = ruleOn($p, 'u');
    check('fold: a survey respondent gets no value of another form', strpos($p['html'], '31337') === false && strpos($p['html'], '42424') === false);

    // ---- 3) the audit on save ----------------------------------------------------------------
    $m = save(mod($DICT, $data(['t' => '8']), $FULL, ON), 'visit_form');
    $v = invalidOn($m, 't');
    check('audit: a sum that does not hold is logged', count($v) === 1 && $v[0]['reason'] === 'assert:[t] = [a] + [b]');
    check('audit: the finding shows no computed value', $v && strpos(json_encode($v[0]), '"7"') === false);
    check('audit: a sum that holds is not logged', !invalidOn(save(mod($DICT, $data(), $FULL, ON), 'visit_form'), 't'));
    check('audit: a decimal comma is read as the field marks it', !invalidOn(save(mod($DICT, $data(['b' => '4,5', 't' => '7.5']), $FULL, ON), 'visit_form'), 't'));
    check('audit: a blank item gives no answer, so the test passes', !invalidOn(save(mod($DICT, $data(['b' => '', 't' => '8']), $FULL, ON), 'visit_form'), 't'));
    check('audit: a Missing Data Code gives no answer', !invalidOn(save(mod($DICT, $data(['b' => 'UNK', 't' => '8']), $FULL, ON), 'visit_form'), 't'));
    check('audit: a numeric Missing Data Code gives no answer', !invalidOn(save(mod($DICT, $data(['b' => '-99', 't' => '8']), $FULL, ON), 'visit_form'), 't'));
    check('audit: off-page fields are read on the server', count(invalidOn(save(mod($DICT, $data(['u' => '1']), $FULL, ON), 'visit_form'), 'u')) === 1
        && !invalidOn(save(mod($DICT, $data(), $FULL, ON), 'visit_form'), 'u'));
    $m = save(mod($DICT, $data(['big' => $big]), $FULL, ON), 'visit_form');
    $u = array_values(array_filter(logged($m, 'uvalidate-unconfigurable'), function ($e) { return strpos($e['fields'], 'lim') !== false; }));
    check('audit: a product past the digit limit is a rule problem, never a silent pass (' . json_encode($u) . ')',
        count($u) === 1 && strpos($u[0]['why'], 'was not worked out') !== false && !invalidOn($m, 'lim'));
    // the budget: eleven long products in one record, each charged before it is worked out
    $BD = ['record_id' => f('enrol_form')];
    $BROW = ['record_id' => '2'];
    $w = str_repeat('7', 2040);
    for ($i = 1; $i <= 11; $i++) {
        $BD['p' . $i] = f('visit_form', '@UVASSERT="[p' . $i . '] < [q' . $i . '] * [q' . $i . ']"', 'integer');
        $BD['q' . $i] = f('visit_form', '', 'integer');
        $BROW['p' . $i] = '1';
        $BROW['q' . $i] = $w;
    }
    $m = save(mod($BD, ['2' => [351 => $BROW]], $FULL, ON), 'visit_form');
    $u = logged($m, 'uvalidate-unconfigurable');
    check('budget: once the record\'s budget is spent the next rule is a rule problem (' . count($u) . ' logged)',
        count($u) === 1 && strpos($u[0]['why'], 'budget') !== false);
    check('budget: no rule is judged without its arithmetic', !logged($m, 'invalid-id-saved'));
    $m = save(mod($BD, ['2' => [351 => $BROW]], $FULL, ON), 'visit_form');
    check('budget: the next save has its own budget', count(logged($m, 'uvalidate-unconfigurable')) === 1);
    // a gate whose arithmetic is not worked out is reported, not read as off
    $GD = $DICT;
    $GD['g2'] = f('visit_form', '@UVREQUIRED={"when":"[big] * [big] > 0"}');
    $m = save(mod($GD, $data(['big' => $big]), $FULL, ON), 'visit_form');
    $u = array_values(array_filter(logged($m, 'uvalidate-unconfigurable'), function ($e) { return strpos($e['fields'], 'g2') !== false; }));
    check('audit: a "when" past the digit limit is a rule problem', count($u) === 1 && strpos($u[0]['why'], '"when" condition was not worked out') !== false);

    // ---- 4) the scan --------------------------------------------------------------------------
    $res = mod($DICT, ['2' => [351 => array_merge($ROW, ['t' => '8', 'big' => $big])]], $FULL, ON)->scanProject(PID);
    $sv = array_values(array_filter($res['violations'], function ($v) { return $v['field'] === 't'; }));
    check('scan: the sum that does not hold is a finding', count($sv) === 1);
    $su = array_values(array_filter($res['unconfigurable'], function ($u) { return in_array('lim', (array) $u['fields'], true) || strpos(json_encode($u), 'lim') !== false; }));
    check('scan: a product past the digit limit is a rule problem (' . json_encode($su) . ')', count($su) >= 1 && strpos(json_encode($su), 'not worked out') !== false);
    $UD = $DICT;
    $UD['uq'] = f('visit_form', '@UVUNIQUE={"when":"[big] * [big] > 0"}');
    $UD['uq2'] = f('visit_form', '@UVUNIQUE={"when":"[a] * 2 > 5"}');
    $UD['uq3'] = f('visit_form', "@UVUNIQUE={\"when\":\"[big] * [big] > 0\"}\n@UVUNIQUE={\"when\":\"[big] * [big] <= 0\"}");
    $res = mod($UD, ['2' => [351 => array_merge($ROW, ['big' => $big, 'uq' => 'U1', 'uq2' => 'V1', 'uq3' => 'W1'])],
                     '3' => [351 => array_merge($ROW, ['record_id' => '3', 'big' => $big, 'uq' => 'U1', 'uq2' => 'V1', 'uq3' => 'W1'])]], $FULL, ON)->scanProject(PID);
    $su = array_values(array_filter($res['unconfigurable'], function ($u) { return in_array('uq', (array) $u['fields'], true); }));
    check('scan: a unique rule whose "when" passes the digit limit is a rule problem (' . json_encode($su) . ')',
        count($su) === 1 && strpos($su[0]['why'], 'the unique rule\'s "when" condition was not worked out') !== false);
    $su = array_values(array_filter($res['unconfigurable'], function ($u) { return in_array('uq3', (array) $u['fields'], true); }));
    check('scan: so is a unique rule whose branch "when" passes it, in words that name the branch (' . json_encode($su) . ')',
        count($su) === 1 && strpos($su[0]['why'], 'a unique-rule branch "when" condition was not worked out') !== false);
    check('scan: and no duplicate is reported from the branches', !array_filter($res['violations'], function ($v) { return $v['field'] === 'uq3'; }));
    check('scan: and no duplicate is reported from it', !array_filter($res['violations'], function ($v) { return $v['field'] === 'uq'; }));
    check('scan: a unique rule whose "when" holds finds the duplicate', count(array_filter($res['violations'], function ($v) { return $v['field'] === 'uq2'; })) >= 1);
    $res = mod($DICT, ['2' => [351 => array_merge($ROW, ['b' => '', 't' => '8'])]], $FULL, ON)->scanProject(PID);
    check('scan: a blank item gives no answer', !array_filter($res['violations'], function ($v) { return $v['field'] === 't'; }));
    $res = mod($DICT, ['2' => [351 => array_merge($ROW, ['t' => '8'])]], $FULL)->scanProject(PID);
    check('scan: with the setting off the rule finds nothing and is reported', !array_filter($res['violations'], function ($v) { return $v['field'] === 't'; })
        && strpos(json_encode($res['unconfigurable']), AnnotationRules::ARITH_OFF) !== false);

    // ---- 5) red team 2026-11-25: frozen comparisons carry no verdict --------------------------
    // RT-S1: for a viewer without rights to the other form, the frozen rule's constant is the same
    // whatever the live field was saved as; a constant worked out from it was a one-bit oracle.
    $DS = ['record_id' => f('enrol_form'), 'x' => f('enrol_form', '', 'integer'), 'y' => f('enrol_form', '', 'integer'),
           'u' => f('visit_form', '@UVASSERT="[u] >= [x] + [y]"', 'integer')];
    $seen = [];
    foreach (['73760', '73761'] as $u) {
        $r = ruleOn(page(mod($DS, ['2' => [351 => ['record_id' => '2', 'x' => '70000', 'y' => '3761', 'u' => $u]]], $VISIT, ON), '2', 'visit_form'), 'u');
        $seen[] = json_encode([$r['assertAst'] ?? null, $r['whenAst'] ?? null, !empty($r['deferred'])]);
    }
    check('RT-S1: the frozen rule sent to the page does not depend on the saved live value (' . implode(' | ', $seen) . ')',
        count(array_unique($seen)) === 1 && strpos($seen[0], 'true]') !== false);
    // RT-S2: a frozen branch selector defers its whole group: the else branch is not enforced on
    // page-load truth, so a value the server accepts can be saved.
    $DB = ['record_id' => f('enrol_form'), 'x' => f('enrol_form', '', 'integer'), 'a' => f('visit_form', '', 'integer'),
           'v' => f('visit_form', '@UVASSERT={"assert":"[v] <= 1000","when":"[a] + [x] > 10","message":"lenient","blockSave":"hard"} '
                                . '@UVASSERT={"assert":"[v] <= 10","message":"strict else","blockSave":"hard"}', 'integer')];
    $r = ruleOn(page(mod($DB, ['2' => [351 => ['record_id' => '2', 'x' => '5', 'a' => '1', 'v' => '']]], $VISIT, ON), '2', 'visit_form'), 'v');
    check('RT-S2: every branch of a group whose selector is frozen is deferred (' . json_encode($r) . ')',
        $r && !empty($r['deferred']) && count(array_filter($r['branches'] ?? [], function ($b) { return empty($b['deferred']); })) === 0);
    $m = save(mod($DB, ['2' => [351 => ['record_id' => '2', 'x' => '5', 'a' => '20', 'v' => '500']]], $VISIT, ON), 'visit_form');
    check('RT-S2: ... and the audit takes the lenient branch for a=20, v=500', !invalidOn($m, 'v'));

    // RT-S3: arithmetic pays from a budget of its own, so long products cannot spend the record's
    // budget for event and instance reads.
    $m = mod($DS, ['2' => [351 => ['record_id' => '2']]], $FULL, ON);
    $rm = new \ReflectionMethod($m, 'evaluationCharge'); $rm->setAccessible(true);
    $charge = $rm->invoke($m, PID);
    $spent = $charge(1000000);
    $tb = new \ReflectionProperty($m, 'temporalBudget'); $tb->setAccessible(true);
    check('RT-S3: arithmetic that spends its budget leaves the event and instance budget whole', $spent === false && !$tb->getValue($m)->exhausted());

    // S6: the page build pays for the arithmetic it settles out of the record's budget, once per
    // comparison for all its folds (two as a gate, three as a test).
    $DP = ['record_id' => f('enrol_form'), 'x' => f('enrol_form', '', 'integer'), 'y' => f('enrol_form', '', 'integer'),
           'w' => f('visit_form', '@UVREQUIRED={"when":"[x] * [y] > 0"}', 'integer')];
    $rowP = ['2' => [351 => ['record_id' => '2', 'x' => '7' . str_repeat('3', 1999), 'y' => '9' . str_repeat('1', 1999), 'w' => '']]];
    $r = ruleOn(page(mod($DP, $rowP, $FULL, ON), '2', 'visit_form'), 'w');
    check('S6: a page settles an off-page product of long numbers it can pay for (' . json_encode($r['whenAst'] ?? null) . ')',
        ($r['whenAst'] ?? null) === ['const', true]);
    $m = mod($DP, $rowP, $FULL, ON);
    $ab = new \ReflectionProperty($m, 'arithBudget'); $ab->setAccessible(true);
    $ab->setValue($m, new \INSPIRE\UniversalValidator\ReferenceBudget(1));
    $r = ruleOn(page($m, '2', 'visit_form'), 'w');
    check('S6: ... and settles it as the digit limit does when the record\'s budget is spent (' . json_encode($r['whenAst'] ?? null) . ')',
        ($r['whenAst'] ?? null) === ['const', false]);


    // ---- a branch "when" past the limit: the rule problem and the live answer say the arithmetic
    // was not worked out (red team 2026-11-25, integration 6 and 7)
    (function () {
    $big = str_repeat('7', 2100);
    $DICT = ['record_id' => f('f1'), 'x' => f('f1', '', 'integer'), 'y' => f('f1', '', 'integer'),
        'sid' => f('f1', "@UVALIDATE={\"algorithm\":\"none\",\"pattern\":\"A[0-9]{3}\",\"when\":\"[x] * [y] > 0\"}\n@UVALIDATE={\"algorithm\":\"none\",\"pattern\":\"B[0-9]{3}\"}")];
    $m = new UniversalValidator();
    $m->projectSettings = ['log-values' => 'raw', 'enable-condition-arithmetic' => true];
    $m->projectIdReturn = PID;
    \REDCap::$dictionary = $DICT; \REDCap::$rights = ['nurse' => ['forms' => ['f1' => '1']]];
    \REDCap::$data = ['2' => [351 => ['record_id' => '2', 'x' => $big, 'y' => $big, 'sid' => 'B123']]];
    $m->redcap_save_record(PID, '2', 'f1', 351, null, null, null, 1);
    $u = array_values(array_map(function ($c) { return $c[1]; }, array_filter($m->logCalls, function ($c) { return $c[0] === 'uvalidate-unconfigurable'; })));
    check('branch: a branch "when" past the digit limit is a rule problem', count($u) === 1);
    check('branch: and the rule problem says the arithmetic was not worked out (not "cannot be evaluated", the words of a syntax error)',
        $u && strpos(json_encode($u[0]), 'not worked out') !== false);
    // the live lookup's branch choice (activeRuleFor), by reflection
    $rules = (new \ReflectionMethod(UniversalValidator::class, 'getRules'));
    $rules->setAccessible(true);
    $rl = $rules->invoke($m, PID);
    $ar = new \ReflectionMethod(UniversalValidator::class, 'activeRuleFor'); $ar->setAccessible(true);
    $pick = $ar->invoke($m, $rl, 'check', 'sid', PID, '2', 351, 'f1', 1, false, []);
    check('live lookup: no branch is chosen from a "when" not worked out', $pick === null);
    })();
    (function () {
    foreach (['number', 'integer'] as $vt) {
        $DICT = ['record_id' => f('f1'), 'x' => f('f1', '', $vt), 'y' => f('f1', '', $vt),
            'sid' => f('f1', "@UVUNIQUE={\"when\":\"[x] * [y] > 0\"}
@UVUNIQUE={\"when\":\"[x] * [y] <= 0\",\"blockSave\":\"hard\"}")];
        $m = new UniversalValidator();
        $m->projectSettings = ['log-values' => 'raw', 'enable-condition-arithmetic' => true];
        $m->projectIdReturn = PID;
        \REDCap::$dictionary = $DICT; \REDCap::$rights = ['nurse' => ['forms' => ['f1' => '1']]];
        \REDCap::$data = ['1' => [351 => ['record_id' => '1', 'sid' => 'S1']]];
        foreach (['short' => ['2', '3'], 'short, other branch' => ['-2', '3'], 'past the limit' => ['9e2100', '9e2100']] as $what => $xy) {
            try {
                $r = $m->redcap_module_ajax('unique-check', ['field' => 'sid', 'values' => ['sid' => 'S1'], 'cond' => ['x' => $xy[0], 'y' => $xy[1]]],
                    PID, '2', 'f1', 351, 1, null, null, null, '', '', 'nurse', null);
            } catch (\Throwable $e) { $r = ['threw' => get_class($e) . ': ' . $e->getMessage()]; }
            if ($what === 'past the limit') {
                check("live unique-check ($vt): a branch \"when\" past the limit says the check was not done (got " . json_encode($r) . ')',
                    ($r['error'] ?? null) === UniversalValidator::LIVE_BRANCH_LIMIT);
            } else {
                check("live unique-check ($vt, $what): a branch \"when\" worked out chooses its branch (got " . json_encode($r) . ')',
                    ($r['used'] ?? null) === true);
            }
        }
    }
    // the same for @UVEXISTS, whose branches are chosen the same way
    $DICT = ['record_id' => f('f1'), 'x' => f('f1', '', 'number'), 'y' => f('f1', '', 'number'), 'specimen_id' => f('f1'),
        'res' => f('f1', "@UVEXISTS={\"in\":\"[specimen_id]\",\"when\":\"[x] * [y] > 0\"}\n@UVEXISTS={\"in\":\"[specimen_id]\",\"when\":\"[x] * [y] <= 0\"}")];
    $m = new UniversalValidator();
    $m->projectSettings = ['log-values' => 'raw', 'enable-condition-arithmetic' => true];
    $m->projectIdReturn = PID;
    \REDCap::$dictionary = $DICT; \REDCap::$rights = ['nurse' => ['forms' => ['f1' => '1']]];
    \REDCap::$data = ['1' => [351 => ['record_id' => '1', 'specimen_id' => 'S1']]];
    $ask = function ($x, $y) use ($m) {
        try {
            return $m->redcap_module_ajax('exists-check', ['field' => 'res', 'values' => ['res' => 'S1'], 'cond' => ['x' => $x, 'y' => $y]],
                PID, '2', 'f1', 351, 1, null, null, null, '', '', 'nurse', null);
        } catch (\Throwable $e) { return ['threw' => get_class($e) . ': ' . $e->getMessage()]; }
    };
    $r = $ask('9e2100', '9e2100');
    check('live exists-check: a branch "when" past the limit says the check was not done (got ' . json_encode($r) . ')',
        ($r['error'] ?? null) === UniversalValidator::LIVE_BRANCH_LIMIT);
    $r = $ask('2', '3');
    check('live exists-check: a branch "when" worked out is answered (got ' . json_encode($r) . ')', !isset($r['error']) && !isset($r['threw']));
    })();

    fwrite(STDOUT, "arith_module_php: $n checks, $fail failure(s)\n");
    exit($fail ? 1 : 0);
}
