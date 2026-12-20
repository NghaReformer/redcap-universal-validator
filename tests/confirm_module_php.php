<?php
/**
 * confirm_module_php.php — @UVCONFIRM through the module.
 *
 * confirm_php.php pins whether two entries agree and the grammar; this file
 * pins the REDCap glue around them:
 *   - the field hook: "of" cannot name the field itself,
 *   - the dictionary hook: "of" must exist and be a Text field on the same
 *     form with the same validation; a number validation compares numbers
 *     (confirmMark) and refuses "compare":"digits"; the record ID field is
 *     refused; an Identifier first entry needs its second marked too; a
 *     field REDCap fills, one read-only or hidden on a form or a survey, one
 *     that searches an ontology, one the module numbers or locks is refused,
 *     and so is piping of the first entry into the label, note, section
 *     header or @PLACEHOLDER of the second,
 *   - confirmPairs: a field confirmed by two fields refuses both, a second
 *     entry cannot be the first of another pair, a field another rule
 *     returns a value to is refused, and so is a pair split over two pages
 *     of a survey shown one section per page; two tags on one field with one
 *     "of" branch, with two refuse,
 *   - the post-save audit logs 'invalid-id-saved' with type confirm and the
 *     reason differs or missing, compares as the page does (digits, numbers,
 *     comma decimals, letter case), skips a Missing Data Code first and a
 *     rule whose "when" is false, judges only the saved form, and keeps the
 *     value out of the log by default,
 *   - the scan finds both reasons and the report words them, and the module
 *     never writes either field.
 *
 * Run:  php tests/confirm_module_php.php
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

    use INSPIRE\UniversalValidator\ScanColumns;
    use INSPIRE\UniversalValidator\UniversalValidator;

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
    /** A classic project: one event (351) holding both forms, nothing repeats. */
    function classic() {
        \Project::$isLongitudinal = false;
        \Project::$eventInfoAll = [351 => ['unique_event_name' => 'event_1_arm_1', 'arm_num' => 1]];
        \Project::$eventsFormsAll = [351 => ['enrol_form', 'visit_form']];
        \Project::$repeats = [];
        \REDCap::$mappings = null;
    }
    /** A longitudinal project: enrolment (1), then two visits (2, 3) of visit_form, in one arm. */
    function longitudinal() {
        \Project::$isLongitudinal = true;
        \Project::$eventInfoAll = [1 => ['unique_event_name' => 'enrol_arm_1', 'arm_num' => 1],
            2 => ['unique_event_name' => 'visit1_arm_1', 'arm_num' => 1], 3 => ['unique_event_name' => 'visit2_arm_1', 'arm_num' => 1]];
        \Project::$eventsFormsAll = [1 => ['enrol_form'], 2 => ['visit_form'], 3 => ['visit_form']];
        \Project::$repeats = [];
        \REDCap::$mappings = [['event_id' => 1, 'form' => 'enrol_form'], ['event_id' => 2, 'form' => 'visit_form'],
            ['event_id' => 3, 'form' => 'visit_form']];
    }
    $FULL = ['nurse' => ['forms' => ['enrol_form' => '1', 'visit_form' => '1']]];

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
    function page($m, $rec, $form, $evt = 351, $inst = 1) {
        ob_start();
        $m->redcap_data_entry_form_top(PID, $rec, $form, $evt, null, $inst);
        $html = ob_get_clean();
        preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm);
        return ['html' => $html, 'cfg' => json_decode(isset($mm[1]) ? $mm[1] : 'null', true)];
    }
    /** The page's rules on $f, of $type when given. */
    function rulesOn($p, $f, $type = null) {
        $out = [];
        foreach ((isset($p['cfg']['rules']) ? $p['cfg']['rules'] : []) as $r) {
            if (!in_array($f, isset($r['fields']) ? $r['fields'] : [], true)) continue;
            if ($type !== null && (isset($r['type']) ? $r['type'] : '') !== $type) continue;
            $out[] = $r;
        }
        return $out;
    }
    function logged($m, $msg) {
        return array_values(array_map(function ($c) { return $c[1]; },
            array_filter($m->logCalls, function ($c) use ($msg) { return $c[0] === $msg; })));
    }
    /** The audit's findings on $field as "message:type:reason[:justified_by]". */
    function audit($m, $field) {
        $out = [];
        foreach (['invalid-id-saved', 'uvalidate-justified'] as $msg) {
            foreach (logged($m, $msg) as $e) {
                if ($e['field'] !== $field) continue;
                $out[] = $msg . ':' . $e['type'] . ':' . $e['reason'] . (isset($e['justified_by']) ? ':' . $e['justified_by'] : '');
            }
        }
        sort($out);
        return $out;
    }
    function save($dict, $data, $form, $evt = 351, $inst = 1, $rec = '2') {
        global $FULL;
        $m = mod($dict, $data, $FULL);
        $m->redcap_save_record(PID, $rec, $form, $evt, null, null, null, $inst);
        return $m;
    }
    function confirmOn($p, $f) { $r = rulesOn($p, $f, 'confirm'); return $r ? $r[0] : null; }
    /** The configuration error of the @UVCONFIRM on $field, or ''. */
    function confirmErr($p, $field) {
        foreach (rulesOn($p, $field) as $r) {
            if (isset($r['configError']) && strpos((string) $r['configError'], '@UVCONFIRM') !== false) return (string) $r['configError'];
        }
        return '';
    }

    // ============================================================================
    // A classic project.
    // ============================================================================
    classic();
    \Project::$codes = "UNK, Unknown\nNASK, Not asked";
    $C = function ($of, $extra = '') { return $extra === '' ? '@UVCONFIRM=[' . $of . ']' : '@UVCONFIRM={"of":"[' . $of . ']"' . $extra . '}'; };
    $DICT = [
        'record_id'  => f('enrol_form'),
        'enrol_tel'  => f('enrol_form'),
        'phone'      => f('visit_form', '', 'phone'),
        'phone2'     => f('visit_form', $C('phone'), 'phone'),
        'mob'        => f('visit_form'),
        'mob2'       => f('visit_form', $C('mob', ',"compare":"digits","message":"The two mobile numbers differ."')),
        'dose'       => f('visit_form', '', 'number'),
        'dose2'      => f('visit_form', $C('dose'), 'number'),
        'wt'         => f('visit_form', '', 'number_1dp_comma_decimal'),
        'wt2'        => f('visit_form', $C('wt'), 'number_1dp_comma_decimal'),
        'acc'        => f('visit_form'),
        'acc2'       => f('visit_form', $C('acc', ',"when":"[taken]=\'1\'"')),
        'taken'      => f('visit_form', '', '', 'yesno'),
        'pw'         => f('visit_form', '@PASSWORDMASK'),
        'pw2'        => f('visit_form', $C('pw')),
        'note2'      => f('visit_form', $C('acc'), '', 'notes'),
        'b_self'     => f('visit_form', $C('b_self')),
        'b_none'     => f('visit_form', $C('nope')),
        'b_form'     => f('visit_form', $C('enrol_tel')),
        'b_radio'    => f('visit_form', $C('yn_src')),
        'yn_src'     => f('visit_form', '', '', 'radio', '1, Yes | 0, No'),
        'b_valid'    => f('visit_form', $C('phone')),
        'b_digits'   => f('visit_form', $C('dose', ',"compare":"digits"'), 'number'),
        'b_pk'       => f('enrol_form', $C('record_id')),
        'id_src'     => f('visit_form') + ['identifier' => 'y'],
        'b_ident'    => f('visit_form', $C('id_src')),
        'id_ok'      => f('visit_form', $C('id_src2')) + ['identifier' => 'y'],
        'id_src2'    => f('visit_form') + ['identifier' => 'y'],
        'b_default'  => f('visit_form', $C('src_a') . ' @DEFAULT=\'1\''),
        'src_a'      => f('visit_form'),
        'b_calc'     => f('visit_form', $C('src_calc')),
        'src_calc'   => f('visit_form', '@CALCTEXT(1)'),
        'b_ro'       => f('visit_form', $C('src_ro')),
        'src_ro'     => f('visit_form', '@READONLY'),
        'b_hidden'   => f('visit_form', $C('src_b') . ' @HIDDEN-SURVEY'),
        'src_b'      => f('visit_form'),
        'ok_pdf'     => f('visit_form', $C('src_c') . ' @HIDDEN-PDF'),
        'src_c'      => f('visit_form'),
        'b_onto'     => f('visit_form', $C('src_onto')),
        'src_onto'   => f('visit_form', '', '', 'text', 'BIOPORTAL:ICD10'),
        'b_counter'  => f('visit_form', $C('src_cnt')),
        'src_cnt'    => f('visit_form', '@UVCOUNTER'),
        'b_wo'       => f('visit_form', $C('src_d') . ' @UVWRITEONCE'),
        'src_d'      => f('visit_form'),
        'b_inval'    => f('visit_form', $C('src_e') . ' @PLACEHOLDER="see @READONLY note"'),
        'src_e'      => f('visit_form'),
        'b_label'    => f('visit_form', $C('src_f')) + ['field_label' => 'Phone again (first: [src_f])'],
        'src_f'      => f('visit_form'),
        'b_note'     => f('visit_form', $C('src_g')) + ['field_note' => 'You typed [src_g:value]'],
        'src_g'      => f('visit_form'),
        'b_section'  => f('visit_form', $C('src_h')) + ['section_header' => 'Check [event_1_arm_1][src_h]'],
        'src_h'      => f('visit_form'),
        'b_ph'       => f('visit_form', $C('src_i') . " @PLACEHOLDER='[src_i]'"),
        'src_i'      => f('visit_form'),
        'ok_label'   => f('visit_form', $C('src_j')) + ['field_label' => 'Type [src_j_label] again'],
        'src_j'      => f('visit_form'),
        'src_j_label' => f('visit_form'),
        'two_a'      => f('visit_form', $C('shared')),
        'two_b'      => f('visit_form', $C('shared')),
        'shared'     => f('visit_form'),
        'chain'      => f('visit_form', $C('phone2'), 'phone'),
        'br'         => f('visit_form', $C('acc3', ',"when":"[taken]=\'1\'"') . ' ' . $C('acc3', ',"when":"[taken]<>\'1\'","blockSave":"off"')),
        'acc3'       => f('visit_form'),
        'br_bad'     => f('visit_form', $C('acc3', ',"when":"[taken]=\'1\'"') . ' ' . $C('acc', ',"when":"[taken]<>\'1\'"')),
        // an integer validation compares numbers too (TD-5)
        'ci'         => f('visit_form', '', 'integer'),
        'ci2'        => f('visit_form', $C('ci'), 'integer'),
        // every form of @HIDDEN but -PDF, every form of @READONLY (TD-5, SRV-3)
        'b_hid'      => f('visit_form', $C('src_m') . ' @HIDDEN'),
        'src_m'      => f('visit_form'),
        'b_hidf'     => f('visit_form', $C('src_n')),
        'src_n'      => f('visit_form', '@hidden-form'),
        'b_hida'     => f('visit_form', $C('src_o') . ' @HIDDEN-APP'),
        'src_o'      => f('visit_form'),
        'b_rof'      => f('visit_form', $C('src_p') . ' @READONLY-FORM'),
        'src_p'      => f('visit_form'),
        'b_ros'      => f('visit_form', $C('src_q')),
        'src_q'      => f('visit_form', '@READONLY-SURVEY'),
        // a "when" that reads either entry (WG-7)
        'b_when2'    => f('visit_form', $C('src_r', ',"when":"[b_when2]=\'\'"')),
        'src_r'      => f('visit_form'),
        'b_when1'    => f('visit_form', $C('src_s', ',"when":"[src_s]<>\'\'"')),
        'src_s'      => f('visit_form'),
        // fields REDCap works out from the first entry (SRV-2, WG-7)
        'ec'         => f('visit_form'),
        'ec2'        => f('visit_form', $C('ec')),
        'ec_pre'     => f('visit_form', '@CALCTEXT([ec_calc])'),
        'ec_calc'    => f('visit_form', '', '', 'calc', '[ec]*1'),
        'ec_txt'     => f('visit_form', '@CALCTEXT(concat([ec_calc], " mg"))'),
        'ec_def'     => f('visit_form', "@DEFAULT='[ec]'"),
        'ec_set'     => f('visit_form', '@SETVALUE="[ec:value]"'),
        'ec_date'    => f('visit_form', "@CALCDATE([ec], 1, 'd')", 'date_ymd'),
        'ec_not'     => f('visit_form', "@DEFAULT='1' @UVASSERT=\"[ec_not]<>[ec]\""),
        'ec_other'   => f('visit_form', '@CALCTEXT([acc])'),
        'ec_far'     => f('enrol_form', '@CALCTEXT([ec])'),
        'ec_label'   => f('visit_form', '') + ['field_label' => 'You typed [ec]'],
        'ec3'        => f('visit_form'),
        'ec3_echo'   => f('visit_form', '@CALCTEXT([ec3]) @HIDDEN'),
        'b_echo'     => f('visit_form', $C('ec3')) + ['field_label' => 'Again ([ec3_echo])'],
        // branching logic on either entry (SRV-1)
        'bh'         => f('visit_form'),
        'bh2'        => f('visit_form', $C('bh')) + ['branching_logic' => "[taken] = '1'"],
        'bf'         => f('visit_form') + ['branching_logic' => "[taken] = '1'"],
        'bf2'        => f('visit_form', $C('bf')),
        'bu'         => f('visit_form'),
        'bu2'        => f('visit_form', $C('bu')) + ['branching_logic' => "[acc] < 'B'"],
        'gate'       => f('visit_form', '', '', 'yesno'),
        'bg'         => f('visit_form'),
        'bg2'        => f('visit_form', $C('bg')) + ['branching_logic' => "[gate] = '1'"],
        'gate2'      => f('visit_form', '', '', 'yesno'),
        'bfg'        => f('visit_form') + ['branching_logic' => "[gate2] = '1'"],
        'bfg2'       => f('visit_form', $C('bfg')),
    ];
    $ROW = ['record_id' => '2', 'enrol_tel' => '', 'phone' => '', 'phone2' => '', 'mob' => '', 'mob2' => '', 'dose' => '', 'dose2' => '',
        'wt' => '', 'wt2' => '', 'acc' => '', 'acc2' => '', 'taken' => '', 'pw' => '', 'pw2' => '', 'acc3' => '', 'br' => ''];
    $data = function (array $over = []) use ($ROW) { return ['2' => [351 => array_merge($ROW, $over)]]; };

    // ---- 1) the hooks and confirmPairs, as the page sees them ---------------------------
    $p = page(mod($DICT, $data(), $FULL), '2', 'visit_form');
    foreach (['phone2', 'mob2', 'dose2', 'wt2', 'acc2', 'pw2', 'ok_pdf', 'ok_label', 'id_ok', 'br', 'ci2', 'ec2', 'bh2', 'bf2', 'bu2'] as $ok) {
        $r = confirmOn($p, $ok);
        check($ok . ': a confirm rule with no error (got ' . json_encode($r) . ' / ' . confirmErr($p, $ok) . ')', $r !== null && confirmErr($p, $ok) === '');
    }
    $r = confirmOn($p, 'phone2');
    check('the rule carries its "of" and a hard block, and no number mark on a phone validation (got ' . json_encode($r) . ')',
        $r['confirmOf'] === ['phone'] && $r['blockSave'] === 'hard' && !isset($r['confirmMark']) && !isset($r['confirmCompare']) && !isset($r['confirmPaste']));
    $r = confirmOn($p, 'mob2');
    check('"digits" and the message travel to the page', $r['confirmCompare'] === 'digits' && $r['message'] === 'The two mobile numbers differ.');
    check('a number validation compares as numbers (got ' . json_encode(confirmOn($p, 'dose2')) . ')', confirmOn($p, 'dose2')['confirmMark'] === 'point');
    check('a comma-decimal validation reads the comma (got ' . json_encode(confirmOn($p, 'wt2')) . ')', confirmOn($p, 'wt2')['confirmMark'] === 'comma');
    check('an integer validation compares as numbers (got ' . json_encode(confirmOn($p, 'ci2')) . ')', confirmOn($p, 'ci2')['confirmMark'] === 'point');
    check('the fields worked out from the first entry travel to the page, in dictionary order, chains included (got '
        . json_encode(confirmOn($p, 'ec2')) . ')', confirmOn($p, 'ec2')['confirmEcho'] === ['ec_pre', 'ec_calc', 'ec_txt', 'ec_def', 'ec_set', 'ec_date']);
    check('... and a pair with none carries no list', !isset(confirmOn($p, 'phone2')['confirmEcho']) && !isset(confirmOn($p, 'phone2')['confirmEchoSecond']) && !isset(confirmOn($p, 'phone2')['confirmHint']));
    // ---- the findings of 2026-12-12 ----
    $OWN = $DICT + [
        'eb'        => f('visit_form'),
        'eb2'       => f('visit_form', $C('eb')),
        'eb_calc'   => f('visit_form', '', '', 'calc', '[eb]*2'),
        'eb2_calc'  => f('visit_form', '', '', 'calc', '[eb2]*2'),
        'eb2_text'  => f('visit_form', '@CALCTEXT(concat([eb2_calc], " mg"))'),
        'eb_hint'   => f('visit_form', "@PLACEHOLDER='As typed: [eb]'"),
        'eb_hint2'  => f('visit_form', '@PLACEHOLDER="Twice: [eb_calc]"'),
        'eb_other'  => f('visit_form', "@PLACEHOLDER='As typed: [phone]'"),
        'eb_pick'   => f('visit_form', '', '', 'dropdown', '1, Call [eb] | 2, Another number'),
        'eb_away'   => f('enrol_form', "@PLACEHOLDER='[eb]' @DEFAULT='[eb2]'"),
    ];
    $pp = page(mod($OWN, $data(), $FULL), '2', 'visit_form');
    $r = confirmOn($pp, 'eb2');
    check('CONFIRM-9: what REDCap works out from the second entry travels too, chains included (got ' . json_encode($r) . ')',
        $r['confirmEcho'] === ['eb_calc'] && $r['confirmEchoSecond'] === ['eb2_calc', 'eb2_text']);
    check('CONFIRM-9, CONFIRM-16: ... and the fields whose @PLACEHOLDER or dropdown choices pipe the first, or a field worked out from it (got ' . json_encode($r['confirmHint'] ?? null) . ')',
        ($r['confirmHint'] ?? null) === ['eb_hint', 'eb_hint2', 'eb_pick']);
    $reads = new \ReflectionMethod(UniversalValidator::class, 'confirmReads');
    $reads->setAccessible(true);
    $m = mod($OWN, $data(), $FULL);
    $first = $reads->invoke($m, $OWN, 'visit_form', PID);
    check('CONFIRM-14: the dictionary is read once for a project, not once for each pair', $first['value'] && $reads->invoke($m, [], 'visit_form', PID) === $first);
    check('CONFIRM-14: ... and read again when no project is named', $reads->invoke($m, $OWN, 'visit_form', null) === $first
        && $reads->invoke($m, [], 'visit_form', null) === ['value' => [], 'hint' => []]);
    foreach (['1' => false, '2' => true] as $level => $only) {
        $who = ['ro' => ['forms' => ['enrol_form' => '1', 'visit_form' => (string) $level], 'group_id' => null, 'expiration' => '']];
        $m = mod($DICT, $data(), $who);
        $GLOBALS['__TEST_USER'] = 'ro';
        $cfg = page($m, '2', 'visit_form')['cfg'];
        check('CONFIRM-4: rights level ' . $level . ' on the form: the page is ' . ($only ? '' : 'not ') . 'told it is read only', (($cfg['formReadOnly'] ?? null) === true) === $only);
    }
    check('the "when" travels with its AST', confirmOn($p, 'acc2')['when'] === "[taken]='1'" && isset(confirmOn($p, 'acc2')['whenAst']));
    $br = confirmOn($p, 'br');
    check('two @UVCONFIRM on one field with one "of" become branches (got ' . json_encode($br) . ')',
        isset($br['branches']) && count($br['branches']) === 2 && $br['branches'][1]['blockSave'] === 'off');
    check('two with different "of" are refused (got ' . confirmErr($p, 'br_bad') . json_encode(rulesOn($p, 'br_bad')) . ')',
        (bool) array_filter(rulesOn($p, 'br_bad'), function ($r) { return !empty($r['configError']) && strpos($r['configError'], '"of"') !== false; }));
    $refusals = [
        'note2'     => '@UVCONFIRM does not support "notes" fields',
        'b_self'    => '"of" names this field itself',
        'b_none'    => '"of" names "[nope]", which is not a field of this project.',
        'b_form'    => 'which is on the form "enrol_form", not on "visit_form" with this field',
        'b_radio'   => 'a "radio" field — @UVCONFIRM compares two Text fields',
        'b_valid'   => 'which has the validation "phone", and this field has none',
        'b_digits'  => '"compare":"digits" compares only the digits of a text',
        'b_pk'      => 'the record ID field — the record ID is given before the form opens',
        'b_ident'   => 'which is marked Identifier, and this field is not',
        'b_default' => 'this field has @DEFAULT — REDCap fills it in',
        'b_calc'    => '"of" field "[src_calc]" has @CALCTEXT — REDCap fills it in',
        'b_ro'      => '"of" field "[src_ro]" has @READONLY — the person cannot type there',
        'b_hidden'  => 'this field has @HIDDEN-SURVEY — the person cannot type an entry into a hidden field',
        'b_onto'    => '"of" field "[src_onto]" searches an ontology',
        'b_counter' => '"of" field "[src_cnt]" carries @UVCOUNTER',
        'b_wo'      => 'this field carries @UVWRITEONCE — it is locked after its first save',
        'b_label'   => 'this field\'s label pipes "[src_f]"',
        'b_note'    => 'this field\'s field note pipes "[src_g]"',
        'b_section' => 'this field\'s section header pipes "[src_h]"',
        'b_ph'      => 'this field\'s @PLACEHOLDER pipes "[src_i]"',
        'two_a'     => '"of" names "[shared]", which the field "two_b" confirms too',
        'two_b'     => '"of" names "[shared]", which the field "two_a" confirms too',
        'chain'     => '"of" names "[phone2]", which is itself a second entry (it confirms "[phone]")',
        'b_hid'     => 'this field has @HIDDEN — the person cannot type an entry into a hidden field',
        'b_hidf'    => '"of" field "[src_n]" has @HIDDEN-FORM — the person cannot type',
        'b_hida'    => 'this field has @HIDDEN-APP — the person cannot type',
        'b_rof'     => 'this field has @READONLY-FORM — the person cannot type there',
        'b_ros'     => '"of" field "[src_q]" has @READONLY-SURVEY — the person cannot type there',
        'b_when2'   => '"when" reads [b_when2], the second entry — a condition on either entry',
        'b_when1'   => '"when" reads [src_s], the first entry — a condition on either entry',
        'b_echo'    => 'this field\'s label pipes "[ec3_echo]" (worked out from "[ec3]") — it would show the first entry',
    ];
    foreach ($refusals as $field => $want) {
        $e = $field === 'note2' ? (function () use ($p) { foreach (rulesOn($p, 'note2') as $r) if (!empty($r['configError'])) return $r['configError']; return ''; })() : confirmErr($p, $field);
        check('refused: ' . $field . ' (' . $want . ') got: ' . $e, $e !== '' && strpos($e, $want) !== false);
    }
    check('a refusal says which tag on which field', strpos(confirmErr($p, 'two_a'), '@UVCONFIRM on "two_a": ') === 0);
    check('a field that two fields confirm is no rule field itself', rulesOn($p, 'shared') === []);
    // the record ID field as the second entry (TD-5)
    $pk = page(mod(['record_id' => f('enrol_form', $C('enrol_tel')), 'enrol_tel' => f('enrol_form')], ['2' => [351 => ['record_id' => '2']]], $FULL), '2', 'enrol_form');
    check('refused: the record ID field as the second entry (got ' . confirmErr($pk, 'record_id') . ')',
        strpos(confirmErr($pk, 'record_id'), 'this field is the record ID field — the record ID is given before the form opens') !== false);
    // a "when" with arithmetic, on a project that allows it, is read whole
    $AW = ['record_id' => f('enrol_form'), 'n' => f('visit_form', '', 'integer'),
        'aw' => f('visit_form'), 'aw2' => f('visit_form', $C('aw', ',"when":"[aw]+1>5"')),
        'ok' => f('visit_form'), 'ok2' => f('visit_form', $C('ok', ',"when":"[n]+1>5"'))];
    $ap = page(mod($AW, ['2' => [351 => ['record_id' => '2']]], $FULL, ['enable-condition-arithmetic' => true]), '2', 'visit_form');
    check('refused: a "when" with arithmetic that reads the first entry (got ' . confirmErr($ap, 'aw2') . ')',
        strpos(confirmErr($ap, 'aw2'), '"when" reads [aw], the first entry') !== false);
    check('... a "when" with arithmetic on another field is kept (got ' . confirmErr($ap, 'ok2') . ')',
        confirmErr($ap, 'ok2') === '' && confirmOn($ap, 'ok2') !== null);
    check('a REDCap tag inside another tag\'s quoted value is refused, as REDCap may still read it (got ' . confirmErr($p, 'b_inval') . ')',
        strpos(confirmErr($p, 'b_inval'), 'this field has @READONLY (inside another tag\'s value, where REDCap may still read it)') !== false);

    // a field another rule returns a value to: the returning rule asks for @READONLY there, which is refused
    $GR = ['record_id' => f('enrol_form'), 'sex' => f('visit_form', '', '', 'radio', '1, Male | 2, Female'),
        'dob' => f('visit_form', '', 'date_ymd'), 'vd' => f('visit_form', '', 'date_ymd'),
        'kg' => f('visit_form', '@UVRANGE={"reference":"who-wfa","sex":"[sex]","male":"1","female":"2","age":{"dob":"[dob]","at":"[vd]"},"return":{"z":"[kg_z]"}}', 'number'),
        'kg_z' => f('visit_form', '@READONLY', 'number'), 'kg_z2' => f('visit_form', $C('kg_z'), 'number')];
    $gp = page(mod($GR, ['2' => [351 => ['record_id' => '2']]], $FULL), '2', 'visit_form');
    check('the returning rule itself stands (got ' . json_encode(rulesOn($gp, 'kg', 'range')) . ')',
        ($x = rulesOn($gp, 'kg', 'range')) && empty($x[0]['configError']));
    check('refused: an "of" another rule returns a value to (got ' . confirmErr($gp, 'kg_z2') . ')',
        strpos(confirmErr($gp, 'kg_z2'), '"of" field "[kg_z]" has @READONLY') !== false);

    // a survey shown one section per page: both entries on one page
    $SD = ['record_id' => f('enrol_form'), 'ph' => f('visit_form'), 'ph2' => f('visit_form', $C('ph')) + ['section_header' => 'Again'],
        'm1' => f('visit_form') + ['section_header' => 'Mobile'], 'm2' => f('visit_form', $C('m1'))];
    $sp = function () use ($SD, $FULL) { return page(mod($SD, ['2' => [351 => ['record_id' => '2']]], $FULL), '2', 'visit_form'); };
    \Project::$formsAll = ['visit_form' => ['survey_id' => 7]];
    \Project::$surveysAll = [7 => ['question_by_section' => 1]];
    check('a second entry on another page of a survey shown one section per page is refused (got ' . confirmErr($sp(), 'ph2') . ')',
        confirmErr($sp(), 'ph2') === '@UVCONFIRM on "ph2": "of" names "[ph]", which is on page 1 of the survey "visit_form", not on page 2 with this field'
            . ' — the survey shows one section per page, and both entries are typed on one page; put both fields in one section.');
    check('... a pair in one section is kept', confirmErr($sp(), 'm2') === '' && confirmOn($sp(), 'm2') !== null);
    \Project::$surveysAll = [7 => ['question_by_section' => 0]];
    check('a survey shown on one page keeps the pair', confirmErr($sp(), 'ph2') === '');
    \Project::$formsAll = [];
    \Project::$surveysAll = [];

    // ---- 2) the audit after a save -------------------------------------------------------
    $cases = [
        'both blank'                     => [[], []],
        'equal'                          => [['phone' => '677123456', 'phone2' => '677123456'], []],
        'a second that differs'          => [['phone' => '677123456', 'phone2' => '677123465'], ['invalid-id-saved:confirm:differs']],
        'a first with no second'         => [['phone' => '677123456'], ['invalid-id-saved:confirm:missing']],
        'a second with no first'         => [['phone2' => '677123456'], ['invalid-id-saved:confirm:differs']],
        'a Missing Data Code first'      => [['phone' => 'UNK'], []],
        'a code typed against a value'   => [['phone' => '677123456', 'phone2' => 'UNK'], ['invalid-id-saved:confirm:differs']],
        'a value typed against a code'   => [['phone' => 'UNK', 'phone2' => '677123456'], ['invalid-id-saved:confirm:differs']],
        'the same code twice'            => [['phone' => 'UNK', 'phone2' => ' UNK'], []],
        'two different codes'            => [['phone' => 'UNK', 'phone2' => 'NASK'], ['invalid-id-saved:confirm:differs']],
    ];
    foreach ($cases as $label => $c) {
        $m = save($DICT, $data($c[0]), 'visit_form');
        check('audit, ' . $label . ' (got ' . json_encode(audit($m, 'phone2')) . ')', audit($m, 'phone2') === $c[1]);
    }
    $m = save($DICT, $data(['phone' => '677123456', 'phone2' => '677123465']), 'visit_form');
    $e = logged($m, 'invalid-id-saved');
    $e = array_values(array_filter($e, function ($x) { return $x['field'] === 'phone2'; }));
    check('the finding is logged on the second entry with its value (raw log mode here)', $e && $e[0]['value'] === '677123465' && $e[0]['type'] === 'confirm');
    foreach ([null => 'the default (hashed)', 'hashed' => 'hashed', 'none' => 'none'] as $mode => $what) {
        $m = mod($DICT, $data(['phone' => '677123456', 'phone2' => '677123465']), $FULL, ['log-values' => $mode === '' ? null : $mode]);
        $m->redcap_save_record(PID, '2', 'visit_form', 351, null, null, null, 1);
        check('log mode ' . $what . ': the finding is logged (got ' . json_encode(audit($m, 'phone2')) . ')', audit($m, 'phone2') === ['invalid-id-saved:confirm:differs']);
        check('log mode ' . $what . ': neither entry is in the log in clear',
            strpos(json_encode($m->logCalls), '677123465') === false && strpos(json_encode($m->logCalls), '677123456') === false);
    }
    $m = save($DICT, $data(['mob' => '677 12 34 56', 'mob2' => '677-123-456']), 'visit_form');
    check('"digits": spaces and dashes do not count', audit($m, 'mob2') === []);
    $m = save($DICT, $data(['dose' => '5', 'dose2' => '5.0']), 'visit_form');
    check('a number field: 5 and 5.0 are one number', audit($m, 'dose2') === []);
    $m = save($DICT, $data(['wt' => '5,5', 'wt2' => '5.5']), 'visit_form');
    check('a comma-decimal field: 5,5 and 5.5 are one number', audit($m, 'wt2') === []);
    $m = save($DICT, $data(['acc' => 'A1', 'acc2' => 'B2', 'taken' => '0']), 'visit_form');
    check('while "when" is false nothing is compared', audit($m, 'acc2') === []);
    $m = save($DICT, $data(['acc' => 'A1', 'acc2' => 'B2', 'taken' => '1']), 'visit_form');
    check('while it holds the difference is found', audit($m, 'acc2') === ['invalid-id-saved:confirm:differs']);
    $m = save($DICT, $data(['acc' => 'abc', 'acc2' => 'ABC', 'taken' => '1']), 'visit_form');
    check('letter case is ignored by default', audit($m, 'acc2') === []);
    $m = save($DICT, $data(['acc3' => 'A1', 'br' => 'B2', 'taken' => '0']), 'visit_form');
    check('a branched rule: the branch that applies is judged (got ' . json_encode(audit($m, 'br')) . ')', audit($m, 'br') === ['invalid-id-saved:confirm:differs']);
    $m = save($DICT, $data(['phone' => '677123456', 'phone2' => '677123465']), 'enrol_form');
    check('a save of another form does not judge the pair', audit($m, 'phone2') === []);
    $m = save($DICT, $data(['shared' => 'x', 'two_a' => 'y', 'two_b' => 'y']), 'visit_form');
    check('a refused rule finds nothing', audit($m, 'two_a') === [] && audit($m, 'two_b') === []);
    // REDCap's branching logic on either entry (SRV-1)
    $m = save($DICT, $data(['bh' => '677', 'taken' => '0']), 'visit_form');
    check('a second entry branching logic hides is not judged (got ' . json_encode(audit($m, 'bh2')) . ')', audit($m, 'bh2') === []);
    $m = save($DICT, $data(['bh' => '677', 'taken' => '1']), 'visit_form');
    check('... and is once it is shown (got ' . json_encode(audit($m, 'bh2')) . ')', audit($m, 'bh2') === ['invalid-id-saved:confirm:missing']);
    $m = save($DICT, $data(['bf' => '677', 'bf2' => '766', 'taken' => '0']), 'visit_form');
    check('a pair whose first entry branching logic hides is not judged (got ' . json_encode(audit($m, 'bf2')) . ')', audit($m, 'bf2') === []);
    $m = save($DICT, $data(['bf' => '677', 'bf2' => '766', 'taken' => '1']), 'visit_form');
    check('... and is once it is shown (got ' . json_encode(audit($m, 'bf2')) . ')', audit($m, 'bf2') === ['invalid-id-saved:confirm:differs']);
    $m = save($DICT, $data(['bh' => '677', 'bh2' => '677', 'taken' => '0']), 'visit_form');
    check('a pair that agrees is not judged by its branching at all', audit($m, 'bh2') === []);
    $m = save($DICT, $data(['bg' => '677', 'gate' => '1']), 'visit_form');
    check('the save reads the field the branching logic reads, which no rule reads (got ' . json_encode(audit($m, 'bg2')) . ')', audit($m, 'bg2') === ['invalid-id-saved:confirm:missing']);
    $m = save($DICT, $data(['bfg' => '677', 'bfg2' => '766', 'gate2' => '1']), 'visit_form');
    check('... and the field the branching logic of the first entry reads (got ' . json_encode(audit($m, 'bfg2')) . ')', audit($m, 'bfg2') === ['invalid-id-saved:confirm:differs']);

    // ---- 3) the scan ---------------------------------------------------------------------
    $m = mod($DICT, $data(['phone' => '677123456', 'phone2' => '677123465', 'dose' => '5', 'acc' => 'A', 'taken' => '1', 'acc2' => 'A']), $FULL);
    $res = $m->scanProject(PID);
    $by = [];
    foreach ($res['violations'] as $v) $by[$v['field']] = $v;
    check('scan: the differing pair is found (got ' . json_encode(array_keys($by)) . ')', isset($by['phone2']) && $by['phone2']['reason'] === 'differs');
    check('scan: a first never typed again is found as missing', isset($by['dose2']) && $by['dose2']['reason'] === 'missing');
    check('scan: an equal pair is not', !isset($by['acc2']));
    $dims = $m->scanDimensions(PID, $res['rules'] ?? null);
    $cols = ScanColumns::all($dims);
    $row = ScanColumns::row($by['phone2'], $dims, $cols);
    check('report: the problem is worded (got ' . json_encode($row['problem'] ?? null) . ')',
        strpos((string) ($row['problem'] ?? ''), 'The value typed again differs from the first entry.') !== false);
    $row = ScanColumns::row($by['dose2'], $dims, $cols);
    check('report: a missing second entry is worded (got ' . json_encode($row['problem'] ?? null) . ')',
        strpos((string) ($row['problem'] ?? ''), 'The first entry has not been typed again.') !== false);
    check('scan: a value saved is never changed by the module', \REDCap::$data['2'][351]['phone2'] === '677123465');
    $m = mod($DICT, $data(['bh' => '677', 'bf' => '677', 'bf2' => '766', 'taken' => '0']), $FULL);
    $res = $m->scanProject(PID);
    $by = [];
    foreach ($res['violations'] as $v) $by[$v['field']] = $v;
    check('scan: a pair branching logic hides is not judged (got ' . json_encode(array_keys($by)) . ')', !isset($by['bh2']) && !isset($by['bf2']));
    $m = mod($DICT, $data(['bh' => '677', 'bf' => '677', 'bf2' => '766', 'taken' => '1']), $FULL);
    $res = $m->scanProject(PID);
    $by = [];
    foreach ($res['violations'] as $v) $by[$v['field']] = $v;
    check('scan: ... and is once it is shown', isset($by['bh2']) && $by['bh2']['reason'] === 'missing' && isset($by['bf2']) && $by['bf2']['reason'] === 'differs');

    // the durable scan judges each record the way the legacy one does (TD-12)
    $vals = $data(['phone' => '677123456', 'phone2' => '677123465', 'dose' => '5', 'acc' => 'A', 'taken' => '1', 'acc2' => 'A']);
    $m = mod($DICT, $vals, $FULL);
    $ctx = $m->durableScanContext(PID, ['generation' => null]);
    $dur = $m->durableEvaluateRecord($ctx['plan'], PID, '2', $vals['2'], 1, str_repeat('k', 32), $ctx['plan']['ruleIds']);
    $why = [];
    foreach ($dur['findings'] as $x) if (($x['check_type'] ?? '') === 'confirm') $why[$x['field']] = $x['reason_code'];
    ksort($why);
    check('durable: the differing pair and the missing second entry, nothing else (got ' . json_encode($why) . ')',
        $why === ['dose2' => 'missing', 'phone2' => 'differs']);
    check('durable: neither entry is in a row in clear', strpos(serialize($dur['findings']), '677123465') === false
        && strpos(serialize($dur['findings']), '677123456') === false);

    // ---- 4) the evaluator on its own -----------------------------------------------------
    $m = mod($DICT, $data(), $FULL);
    $judge = function (array $rule, array $values, array $resolution = []) use ($m) {
        $f = new \ReflectionMethod($m, 'findingsConfirm');
        $f->setAccessible(true);
        return $f->invoke($m, array_merge(['type' => 'confirm', 'fields' => ['b'], 'confirmOf' => ['a']], $rule),
            'confirm', $values, [], null, PID, '2', 351, $resolution);
    };
    $r = $judge([], ['a' => 'x', 'b' => 'y'], ['a' => 'unreadable']);
    check('an "of" that could not be read is a rule problem, never a finding (got ' . json_encode($r) . ')',
        $r['invalid'] === [] && count($r['unconfigurable']) === 1
        && strpos($r['unconfigurable'][0]['why'], '"of" references "[a]", but reading its saved value failed') === 0);
    $r = $judge(['caseSensitive' => true], ['a' => 'abc', 'b' => 'ABC']);
    check('with caseSensitive, letter case counts on the server (got ' . json_encode($r) . ')',
        count($r['invalid']) === 1 && $r['invalid'][0]['reason'] === 'differs');
    $r = $judge([], ['a' => 'abc', 'b' => 'ABC']);
    check('... and without it, A to Z are folded', $r['invalid'] === [] && $r['unconfigurable'] === []);
    $r = $judge(['confirmCompare' => 'digits'], ['a' => '677 12', 'b' => '677-12']);
    check('"digits" is used on the server', $r['invalid'] === []);
    $r = $judge(['fields' => ['bu2'], 'confirmOf' => ['bu']], ['bu' => 'x', 'bu2' => '', 'acc' => '']);
    check('a branching logic the module cannot read as REDCap does makes the pair a rule problem (got ' . json_encode($r) . ')',
        $r['invalid'] === [] && count($r['unconfigurable']) === 1
        && strpos($r['unconfigurable'][0]['why'], 'the branching logic of [bu2]') === 0
        && strpos($r['unconfigurable'][0]['why'], 'the two entries are not compared here') !== false);
    $r = $judge(['fields' => ['bu2'], 'confirmOf' => ['bu']], ['bu' => 'x', 'bu2' => 'x', 'acc' => '']);
    check('... but only for a pair that would be a finding', $r['invalid'] === [] && $r['unconfigurable'] === []);
    // Missing Data Codes that could not be read (SRV-5)
    \Project::$unreadable = true;
    $mu = mod($DICT, $data(), $FULL);
    $f = new \ReflectionMethod($mu, 'findingsConfirm');
    $f->setAccessible(true);
    $r = $f->invoke($mu, ['type' => 'confirm', 'fields' => ['b'], 'confirmOf' => ['a']], 'confirm', ['a' => 'UNK', 'b' => ''], [], null, PID, '2', 351, []);
    \Project::$unreadable = false;
    check('codes that could not be read make the pair a rule problem, not a "missing" (got ' . json_encode($r) . ')',
        $r['invalid'] === [] && count($r['unconfigurable']) === 1
        && strpos($r['unconfigurable'][0]['why'], 'the project\'s Missing Data Codes could not be read') === 0);

    // ============================================================================
    // A longitudinal project with a repeating form (TD-12).
    // ============================================================================
    longitudinal();
    \Project::$repeats = [3 => ['visit_form' => '']];
    $LD = ['record_id' => f('enrol_form'), 'tel' => f('visit_form'), 'tel2' => f('visit_form', $C('tel'))];
    $LDATA = ['2' => [
        1 => ['record_id' => '2'],
        2 => ['record_id' => '2', 'tel' => '677', 'tel2' => '766'],
        'repeat_instances' => [3 => ['visit_form' => [1 => ['record_id' => '2', 'tel' => '1', 'tel2' => '1'], 2 => ['record_id' => '2', 'tel' => '5', 'tel2' => '']]]],
    ]];
    $m = mod($LD, $LDATA, $FULL);
    $m->redcap_save_record(PID, '2', 'visit_form', 2, null, null, null, 1);
    check('longitudinal: the audit judges the event saved (got ' . json_encode(audit($m, 'tel2')) . ')', audit($m, 'tel2') === ['invalid-id-saved:confirm:differs']);
    $m = mod($LD, $LDATA, $FULL);
    $m->redcap_save_record(PID, '2', 'visit_form', 3, null, null, null, 2);
    check('repeating: the audit judges the instance saved (got ' . json_encode(audit($m, 'tel2')) . ')', audit($m, 'tel2') === ['invalid-id-saved:confirm:missing']);
    $m = mod($LD, $LDATA, $FULL);
    $m->redcap_save_record(PID, '2', 'visit_form', 3, null, null, null, 1);
    check('repeating: an instance that agrees finds nothing', audit($m, 'tel2') === []);
    $m = mod($LD, $LDATA, $FULL);
    $res = $m->scanProject(PID);
    $got = [];
    foreach ($res['violations'] as $v) if ($v['field'] === 'tel2') $got[] = $v['reason'];
    sort($got);
    check('the scan judges each event and instance on its own (got ' . json_encode($got) . ')', $got === ['differs', 'missing']);
    classic();

    echo "confirm_module_php: $n checks, $fail failure(s)\n";
    exit($fail ? 1 : 0);
}
