<?php
/**
 * confirm_live_twin_php.php - run the REAL module over the @UVCONFIRM live
 * fixture (docs/testbed/uvconfirm_test_fields.csv) on a copy of pid 149's
 * shape, so every server-side "Expect" of
 * docs/testbed/CONFIRM_LIVE_ACCEPTANCE.md is the module's own answer.
 *
 * pid 149 is longitudinal, with repeating forms on other events; the new
 * instrument uv_confirm_test sits on visit_1_arm_1 (380) and is a survey
 * shown one section per page (Setup 5). The project has the Missing Data
 * Code UNK, as Setup 4 asks. The log mode is the default, "hashed".
 * REDCap's data is kept as each save and import of the sheet leaves it.
 *
 * It checks each configuration error word for word, the confirm rules each
 * page carries, every log entry of each save in the sheet's order over one
 * module log that holds each entry once (PRF-9), that no entry holds a typed
 * value in clear, the audit and both scans skipping a pair branching logic
 * hides, the legacy scan's rows and wording, the durable scan's rows, counts
 * and panel lines, and the record ID refusal on the scratch project of
 * section K. The page configs it builds are the input of
 * tests/confirm_live_twin_js.cjs, which replays the sheet's clicks and typing
 * through js/engine.js; they are kept in tests/confirm_live_pages.json, and
 * this suite fails when that file is not what the module builds now.
 *
 * RUN:    php tests/confirm_live_twin_php.php && node tests/confirm_live_twin_js.cjs
 * WRITE:  php tests/confirm_live_twin_php.php --write   (after a change to the pages)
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
        /** The module log of the project: every entry each request wrote, read back by queryLogs(). */
        public static $stored = [];
        public $logCalls = []; public $projectSettings = [];
        public function getSubSettings($k, $pid = null) { return []; }
        public function getProjectSetting($k, $pid = null) { return isset($this->projectSettings[$k]) ? $this->projectSettings[$k] : null; }
        public function getSystemSetting($k) { return $k === 'log-hmac-key' ? str_repeat('a', 64) : null; }
        public function setSystemSetting($k, $v) {}
        public function getProjectId() { return \Project::$pid; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; self::$stored[] = [$m, $p]; return count($this->logCalls); }
        /**
         * The one read the module makes of its log (PRF-9), answered from the
         * entries of earlier requests as the framework's log table would: an
         * entry whose fingerprint the log holds is not written again.
         */
        public function queryLogs($sql, $params) {
            $several = preg_match('/^select log_id, message, fingerprint, finding where message in \(\?, \?\) and (record|record_hmac|instrument) = \?$/', $sql, $mm);
            if (!$several && !preg_match('/^select log_id, fingerprint, finding where message = \? and (record|record_hmac|instrument) = \?$/', $sql, $mm)) {
                throw new \Exception('unexpected log query: ' . $sql);
            }
            $scope = array_pop($params);
            $rows = [];
            foreach (self::$stored as $i => $c) {
                if (in_array($c[0], $params, true) && isset($c[1][$mm[1]], $c[1]['fingerprint']) && (string) $c[1][$mm[1]] === (string) $scope) {
                    $rows[] = ['log_id' => $i + 1, 'fingerprint' => $c[1]['fingerprint'], 'finding' => isset($c[1]['finding']) ? $c[1]['finding'] : null]
                        + ($several ? ['message' => $c[0]] : []);
                }
            }
            return new LogRows($rows);
        }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'EM.T.UV'; }
        public function getUser() { return new TestUser('tester'); }
    }
    class TestUser {
        private $n; public function __construct($n) { $this->n = $n; }
        public function getUsername() { return $this->n; }
        public function hasDesignRights() { return true; }
        public function getRights($pid = null) { return \raw_rights(isset(\REDCap::$rights['tester']) ? \REDCap::$rights['tester'] : null); }
    }
    class LogRows {
        private $r; public function __construct(array $r) { $this->r = $r; }
        public function fetch_assoc() { return array_shift($this->r); }
    }
}

namespace {
    require_once __DIR__ . '/support/raw_rights.php';
    class REDCap {
        public static $data = []; public static $dictionary = []; public static $rights = []; public static $mappings = null;
        public static function getInstrumentEventMappings($pid = null) { return self::$mappings; }
        public static function getData($p) {
            $d = self::$data;
            if (isset($p['records'])) {
                // REDCap matches record names without regard to letter case
                $want = array_map('strtolower', array_map('strval', (array) $p['records']));
                $d = array_filter($d, function ($k) use ($want) { return in_array(strtolower((string) $k), $want, true); }, ARRAY_FILTER_USE_KEY);
            }
            return $d;
        }
        public static function getDataDictionary($pid, $f = 'array') { return self::$dictionary; }
        public static function getUserRights($pid = null, $user = null) { return self::$rights; }
        public static function getGroupNames($u = false, $g = null) { return $g === null ? [] : ''; }
        public static function getRecordIdField() { return 'record_id'; }
    }
    /**
     * pid 149, arm 1: event ids as on chpr-redcap.org; uv_confirm_test at
     * visit_1_arm_1. Project::$scratch switches to the classic scratch
     * project of section K, whose first form is uv_confirm_test.
     */
    class Project {
        public static $pid = 149;
        public static $scratch = false;
        public $project = ['missing_data_codes' => "UNK, Unknown"];
        public $longitudinal = true;
        public $eventInfo = [
            351 => ['unique_event_name' => 'event_1_arm_1', 'arm_num' => 1],
            379 => ['unique_event_name' => 'baseline_arm_1', 'arm_num' => 1],
            380 => ['unique_event_name' => 'visit_1_arm_1', 'arm_num' => 1],
            381 => ['unique_event_name' => 'visit_2_arm_1', 'arm_num' => 1],
            382 => ['unique_event_name' => 'unscheduled_arm_1', 'arm_num' => 1],
            383 => ['unique_event_name' => 'followup_arm_1', 'arm_num' => 1],
        ];
        public $eventsForms = [
            351 => ['xe_enrol'],
            379 => ['xe_visit', 'xr_specimen'],
            380 => ['xe_visit', 'xr_specimen', 'xr_result', 'uv_confirm_test'],
            381 => ['xe_visit', 'xr_result'],
            382 => ['xe_unsched'],
            383 => ['xe_visit', 'xe_close'],
        ];
        /** The instrument is a survey that shows one section per page (Setup 5): surveyPageNumbers reads these. */
        public $forms = ['uv_confirm_test' => ['survey_id' => 78]];
        public $surveys = [78 => ['question_by_section' => 1]];
        public function __construct($pid) {
            if (self::$scratch) {
                $this->forms = [];
                $this->surveys = [];
                $this->project = ['missing_data_codes' => ''];
                $this->longitudinal = false;
                $this->eventInfo = [900 => ['unique_event_name' => 'event_1_arm_1', 'arm_num' => 1]];
                $this->eventsForms = [900 => ['uv_confirm_test']];
            }
        }
        public function getRepeatingFormsEvents() {
            if (self::$scratch) return [];
            return [379 => ['xr_specimen' => ''], 380 => ['xr_specimen' => '', 'xr_result' => ''], 381 => ['xr_result' => ''], 382 => 'WHOLE'];
        }
        public function getUniqueEventNames() { return array_map(function ($r) { return $r['unique_event_name']; }, $this->eventInfo); }
    }

    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';
    require_once __DIR__ . '/support/ArrayScanStore.php';

    use INSPIRE\UniversalValidator\ScanColumns;
    use INSPIRE\UniversalValidator\ScanPageView;
    use INSPIRE\UniversalValidator\Scan\RollupBuilder;
    use INSPIRE\UniversalValidator\Scan\ScanPromotion;
    use INSPIRE\UniversalValidator\Scan\ScanOutcome;

    $fail = 0; $n = 0;
    function check($label, $ok, $got = null) {
        global $fail, $n; $n++;
        if (!$ok) { $fail++; fwrite(STDERR, "FAIL: $label" . ($got !== null ? ' (got ' . json_encode($got, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ')' : '') . "\n"); }
    }

    // ---- the dictionary: the fixture plus the pid-149 field it names ----------------------------
    $BASE = ['record_id' => ['form_name' => 'xe_enrol', 'field_type' => 'text']];
    $FIX = []; $LABELS = []; $TYPES = []; $SECTIONS = [];
    $fh = fopen(__DIR__ . '/../docs/testbed/uvconfirm_test_fields.csv', 'r');
    $head = fgetcsv($fh, 0, ',', '"', '');
    $read = 0; $section = '';
    while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        $r = array_combine($head, $r);
        $read++;
        $f = $r['Variable / Field Name'];
        $FIX[$f] = ['form_name' => $r['Form Name'], 'field_type' => $r['Field Type'], 'field_label' => $r['Field Label'],
            'field_note' => $r['Field Note'], 'field_annotation' => $r['Field Annotation'],
            'select_choices_or_calculations' => $r['Choices, Calculations, OR Slider Labels'],
            'text_validation_type_or_show_slider_number' => $r['Text Validation Type OR Show Slider Number'],
            'branching_logic' => $r['Branching Logic (Show field only if...)'],
            // each section header starts a survey page
            'section_header' => $r['Section Header']];
        $LABELS[$f] = $r['Field Label'];
        if ($r['Section Header'] !== '') $section = $r['Section Header'];
        $SECTIONS[$f] = $section;
        $TYPES[$f] = ['type' => $r['Field Type'], 'validation' => $r['Text Validation Type OR Show Slider Number'],
            'choices' => $r['Choices, Calculations, OR Slider Labels'], 'branching' => $r['Branching Logic (Show field only if...)'],
            'note' => $r['Field Note'], 'annotation' => $r['Field Annotation']];
    }
    fclose($fh);
    check('setup: the fixture holds 49 rows', $read === 49, $read);
    check('setup: the fixture adds one instrument only', array_values(array_unique(array_map(function ($m) { return $m['form_name']; }, $FIX))) === ['uv_confirm_test']);
    check('setup: every field of the fixture starts uc_', !array_filter(array_keys($FIX), function ($f) { return strpos($f, 'uc_') !== 0; }));
    check('setup: the fixture has seven sections, so the survey has seven pages', count(array_unique($SECTIONS)) === 7, array_values(array_unique($SECTIONS)));
    $pad = function (array $d) {
        foreach ($d as &$m) $m += ['field_annotation' => '', 'select_choices_or_calculations' => '', 'text_validation_type_or_show_slider_number' => '',
            'branching_logic' => '', 'field_label' => '', 'field_note' => '', 'section_header' => ''];
        unset($m);
        return $d;
    };
    $DICT = $pad($BASE + $FIX);
    $FORM = 'uv_confirm_test';

    /** The module as one request sees it, over the data $data. The log mode is the default (hashed). */
    function mod(array $data, $dict = null) {
        global $DICT;
        $m = new \INSPIRE\UniversalValidator\UniversalValidator();
        \REDCap::$dictionary = $dict === null ? $DICT : $dict;
        \REDCap::$data = $data;
        $forms = \Project::$scratch ? ['uv_confirm_test'] : ['xe_enrol', 'xe_visit', 'xr_specimen', 'xr_result', 'xe_unsched', 'xe_close', 'uv_confirm_test'];
        \REDCap::$rights = ['tester' => ['forms' => array_fill_keys($forms, '1')]];
        $map = [];
        foreach ((new \Project(\Project::$pid))->eventsForms as $e => $fs) foreach ($fs as $f) $map[] = ['event_id' => $e, 'form' => $f];
        \REDCap::$mappings = $map;
        return $m;
    }
    function configOf($html) {
        preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm);
        return json_decode(isset($mm[1]) ? $mm[1] : 'null', true);
    }
    function page($m, $record, $event = 380) {
        ob_start();
        $m->redcap_data_entry_form_top(\Project::$pid, $record, 'uv_confirm_test', $event, null, 1);
        $html = ob_get_clean();
        return ['html' => $html, 'cfg' => configOf($html)];
    }
    function rulesOn($p, $f, $type = null) {
        $out = [];
        foreach (isset($p['cfg']['rules']) ? $p['cfg']['rules'] : [] as $r) {
            if (!in_array($f, isset($r['fields']) ? $r['fields'] : [], true)) continue;
            if ($type !== null && (isset($r['type']) ? $r['type'] : '') !== $type) continue;
            $out[] = $r;
        }
        return $out;
    }
    function errOf($p, $f) {
        foreach (rulesOn($p, $f) as $r) if (!empty($r['configError'])) return (string) $r['configError'];
        return '';
    }
    /** The finding entries one save wrote for this instrument's fields, as "message field type:reason", sorted. */
    function entries($m) {
        $out = [];
        foreach ($m->logCalls as $c) {
            if (!in_array($c[0], ['invalid-id-saved', 'uvalidate-justified'], true)) continue;
            if (strpos((string) (isset($c[1]['field']) ? $c[1]['field'] : ''), 'uc_') !== 0) continue;
            $out[] = $c[0] . ' ' . $c[1]['field'] . ' ' . $c[1]['type'] . ':' . $c[1]['reason'];
        }
        sort($out);
        return $out;
    }
    /** The rule problems a save logged (uvalidate-unconfigurable), as the fields each names. */
    function problems($m) {
        $out = [];
        foreach ($m->logCalls as $c) if ($c[0] === 'uvalidate-unconfigurable') $out[] = (string) $c[1]['fields'];
        sort($out);
        return $out;
    }
    /** The one entry of $m on $field, without the parts that are keyed hashes. */
    function entryOf($m, $field) {
        foreach ($m->logCalls as $c) if ($c[0] === 'invalid-id-saved' && ($c[1]['field'] ?? '') === $field) return $c[1];
        return [];
    }

    $D = [];
    foreach (['XE-1', 'XE-2', 'XE-3', 'XE-4'] as $rec) $D[$rec] = [351 => ['record_id' => $rec], 380 => []];
    $pages = ['values' => []];
    /**
     * The form for $rec as the sheet opens it at $step. The config goes to
     * the JS replay once per $cfgKey (a later step that opens the same page
     * must get the same config), the values the page opens with per step.
     */
    $open = function ($step, $cfgKey, $rec = 'XE-1') use (&$pages, &$D, $FIX) {
        $p = page(mod($D), $rec);
        if (!isset($pages[$cfgKey])) $pages[$cfgKey] = $p['cfg'];
        else check("$step: the page is the one the JS replay boots as \"$cfgKey\"", $p['cfg'] === $pages[$cfgKey]);
        $vals = [];
        foreach ($D[$rec][380] as $f => $v) if (isset($FIX[$f]) && (string) $v !== '') $vals[$f] = (string) $v;
        ksort($vals);
        $pages['values'][$step] = (object) $vals;
        return $p;
    };
    /** A save of the form: the values change, the hook runs. */
    $save = function ($rec, array $changes) use (&$D) {
        foreach ($changes as $f => $v) $D[$rec][380][$f] = $v;
        $D[$rec][380]['uv_confirm_test_complete'] = '0';
        $m = mod($D);
        $m->redcap_save_record(149, $rec, 'uv_confirm_test', 380, null, null, null, 1);
        return $m;
    };
    /** The Data Import Tool: the values change; no module hook runs. */
    $import = function ($rec, array $changes) use (&$D) {
        foreach ($changes as $f => $v) $D[$rec][380][$f] = $v;
    };
    $step = function ($label, $m, array $new = []) {
        sort($new);
        check("$label: every finding entry of the save", entries($m) === $new, entries($m));
        check("$label: no rule problem logged (B1 logged them all)", problems($m) === [], problems($m));
    };
    $O = function ($f, $reason) { return "invalid-id-saved $f confirm:$reason"; };

    // ---- Section A: install, and the configuration errors -----------------------------------------
    $p = $open('A1', 'form');
    $ERR = [
        'uc_bad_self' => '@UVCONFIRM on "uc_bad_self": "of" names this field itself — put @UVCONFIRM on a second field where the value is typed again, e.g. @UVCONFIRM=[uc_bad_self] on "uc_bad_self_confirm".',
        'uc_bad_form' => '@UVCONFIRM on "uc_bad_form": "of" names "[record_id]", which is on the form "xe_enrol", not on "uv_confirm_test" with this field — the two entries are typed on one form.',
        'uc_bad_type' => '@UVCONFIRM on "uc_bad_type": "of" names "[uc_src_radio]", a "radio" field — @UVCONFIRM compares two Text fields.',
        'uc_bad_notes' => '@UVCONFIRM on "uc_bad_notes": @UVCONFIRM does not support "notes" fields — it compares a value typed twice into two Text fields.',
        'uc_bad_valid' => '@UVCONFIRM on "uc_bad_valid": "of" names "[uc_src_int]", which has the validation "integer", and this field has none — give both the same validation, so the two entries are typed and compared alike.',
        'uc_bad_hid' => '@UVCONFIRM on "uc_bad_hid": "of" field "[uc_src_hid]" has @HIDDEN — the person cannot type an entry into a hidden field.',
        'uc_bad_app' => '@UVCONFIRM on "uc_bad_app": this field has @HIDDEN-APP — the person cannot type an entry into a hidden field.',
        'uc_bad_ro' => '@UVCONFIRM on "uc_bad_ro": this field has @READONLY — the person cannot type there.',
        'uc_bad_lbl' => '@UVCONFIRM on "uc_bad_lbl": this field\'s label pipes "[uc_src]" — it would show the first entry beside the box where it is typed again; take the piping out.',
        'uc_bad_note' => '@UVCONFIRM on "uc_bad_note": this field\'s field note pipes "[uc_src]" — it would show the first entry beside the box where it is typed again; take the piping out.',
        'uc_bad_ph' => '@UVCONFIRM on "uc_bad_ph": this field\'s @PLACEHOLDER pipes "[uc_src]" — it would show the first entry in the box where it is typed again; take the piping out.',
        'uc_bad_echo' => '@UVCONFIRM on "uc_bad_echo": this field\'s label pipes "[uc_src_calc]" (worked out from "[uc_src]") — it would show the first entry beside the box where it is typed again; take the piping out.',
        'uc_bad_when1' => '@UVCONFIRM on "uc_bad_when1": "when" reads [uc_src], the first entry — a condition on either entry turns the comparison on or off by the values being compared; base it on another field.',
        'uc_bad_when2' => '@UVCONFIRM on "uc_bad_when2": "when" reads [uc_bad_when2], the second entry — a condition on either entry turns the comparison on or off by the values being compared; base it on another field.',
        'uc_two_a' => '@UVCONFIRM on "uc_two_a": "of" names "[uc_shared]", which the field "uc_two_b" confirms too — keep one @UVCONFIRM for each first entry.',
        'uc_two_b' => '@UVCONFIRM on "uc_two_b": "of" names "[uc_shared]", which the field "uc_two_a" confirms too — keep one @UVCONFIRM for each first entry.',
        // its first entry is in the section before, which the survey of Setup 5 shows on another page
        'uc_split2' => '@UVCONFIRM on "uc_split2": "of" names "[uc_split]", which is on page 6 of the survey "uv_confirm_test", not on page 7 with this field'
            . ' — the survey shows one section per page, and both entries are typed on one page; put both fields in one section.',
    ];
    foreach ($ERR as $f => $text) check("A1: $f refused word for word", errOf($p, $f) === $text, errOf($p, $f));
    $others = [];
    foreach (array_keys($FIX) as $f) if (!isset($ERR[$f]) && errOf($p, $f) !== '') $others[$f] = errOf($p, $f);
    check('A1: no other field of the form shows an error', $others === [], $others);
    check('A1: uc_src, which nine refused tags name, is no rule field and has no error: a refused tag confirms nothing', rulesOn($p, 'uc_src') === []);
    $pages['errors'] = [];
    foreach (array_keys($ERR) as $f) $pages['errors'][$f] = errOf($p, $f);
    // A2: the pairs that stand, with what each carries to the page
    $PAIRS = ['uc_phone2' => 'uc_phone', 'uc_dose2' => 'uc_dose', 'uc_momo2' => 'uc_momo', 'uc_ref2' => 'uc_ref', 'uc_lab2' => 'uc_lab',
        'uc_alt2' => 'uc_alt', 'uc_pin2' => 'uc_pin', 'uc_clin2' => 'uc_clin', 'uc_kin2' => 'uc_kin'];
    $live = [];
    foreach ($p['cfg']['rules'] as $r) if (($r['type'] ?? '') === 'confirm' && empty($r['configError'])) $live[$r['fields'][0]] = $r;
    ksort($live);
    $want = $PAIRS; ksort($want);
    check('A2: nine pairs stand, each a confirm rule on its second entry naming its first', array_map(function ($r) { return $r['confirmOf'][0]; }, $live) === $want,
        array_map(function ($r) { return $r['confirmOf']; }, $live));
    $keys = [];
    foreach ($live as $f => $r) {
        $k = $r;
        unset($k['type'], $k['fields'], $k['confirmOf'], $k['whenAst']);
        $keys[$f] = $k;
    }
    $DOSE_EN = 'The two doses differ. Check the prescription and type the second dose again.';
    $DOSE_FR = 'Les deux doses diffèrent. Vérifiez l\'ordonnance et saisissez à nouveau la deuxième dose.';
    check('A2: what each pair carries: the phone its three echo fields, the dose its number mark and messages, the mobile money digits and its condition, the referral code paste, the lab "Save anyway?", the second phone no block', $keys === [
        'uc_alt2' => ['blockSave' => 'off'],
        'uc_clin2' => ['blockSave' => 'hard'],
        'uc_dose2' => ['i18n' => ['message' => ['en' => $DOSE_EN, 'fr' => $DOSE_FR]], 'message' => $DOSE_EN, 'blockSave' => 'hard', 'confirmMark' => 'comma'],
        'uc_kin2' => ['blockSave' => 'hard'],
        'uc_lab2' => ['blockSave' => 'confirm'],
        'uc_momo2' => ['confirmCompare' => 'digits', 'when' => "[uc_momo_yn]='1'", 'blockSave' => 'hard'],
        'uc_phone2' => ['blockSave' => 'hard', 'confirmEcho' => ['uc_echo_calc', 'uc_echo_text', 'uc_echo_def']],
        'uc_pin2' => ['blockSave' => 'hard'],
        'uc_ref2' => ['confirmPaste' => 'allow', 'blockSave' => 'hard'],
    ], $keys);
    check('A2: the page knows the Missing Data Code UNK', ($p['cfg']['missingCodes'] ?? null) === ['UNK'], $p['cfg']['missingCodes'] ?? null);
    check('A2: the page reads the dose with a comma as its decimal mark', ($p['cfg']['numberMarks']['uc_dose'] ?? null) === 'comma'
        && ($p['cfg']['numberMarks']['uc_dose2'] ?? null) === 'comma', $p['cfg']['numberMarks'] ?? null);

    // ---- Section B: the phone pair, on XE-1 ------------------------------------------------------------
    $m = $save('XE-1', []);
    check('B1: the first save of the form logs no finding', entries($m) === [], entries($m));
    $refused = array_keys($ERR);
    sort($refused);
    check('B1: it logs one rule problem for each refused tag of A1 (17), and no other', problems($m) === $refused, problems($m));
    $why = [];
    foreach ($m->logCalls as $c) if ($c[0] === 'uvalidate-unconfigurable') $why[$c[1]['fields']] = [$c[1]['why'], $c[1]['instrument'], $c[1]['event_id'], $c[1]['instance'], isset($c[1]['record'])];
    $whyOk = true;
    foreach ($ERR as $f => $text) if (($why[$f] ?? null) !== ['configuration error: ' . $text, 'uv_confirm_test', '380', '1', false]) $whyOk = false;
    check('B1: each rule problem says "configuration error: " and the error of A1, for uv_confirm_test at event 380, instance 1, and names no record', $whyOk, $why);
    $problemsLogged = function () {
        return count(array_filter(\ExternalModules\AbstractExternalModule::$stored, function ($c) { return $c[0] === 'uvalidate-unconfigurable'; }));
    };
    $B1Problems = $problemsLogged();
    $open('B2', 'form');
    $m = $save('XE-1', ['uc_phone' => '677123456', 'uc_phone2' => '677123456', 'uc_echo_calc' => '677123456', 'uc_echo_text' => '+237 677123456']);
    $step('B10', $m);
    $open('B11', 'form');
    $m = $save('XE-1', []);
    $step('B11', $m);

    // ---- Section C: the second entry typed first, on XE-3 -------------------------------------------------
    $open('C1', 'form', 'XE-3');
    $m = $save('XE-3', ['uc_phone' => '677123456', 'uc_phone2' => '677123456', 'uc_echo_calc' => '677123456', 'uc_echo_text' => '+237 677123456']);
    $step('C5', $m);

    // ---- Section D: numbers, digits and a message in two languages, on XE-1 ------------------------------
    $open('D1', 'form');
    $m = $save('XE-1', ['uc_dose' => '12,5', 'uc_dose2' => '12,50']);
    $step('D3', $m);
    $open('D4', 'form');
    // D4: "when" is false (No): the pair is not compared, by the page or by the audit
    $m = $save('XE-1', ['uc_momo_yn' => '0', 'uc_momo' => '677 12 34 56']);
    $step('D4', $m);
    $open('D5', 'form');
    $m = $save('XE-1', ['uc_momo_yn' => '1', 'uc_momo2' => '677-123-456']);
    $step('D9', $m);
    // the audit compares as the page does
    $dig = function ($a, $b) use ($DICT, &$D) {
        $copy = $D;
        $copy['XE-1'][380]['uc_momo'] = $a; $copy['XE-1'][380]['uc_momo2'] = $b;
        $keep = \ExternalModules\AbstractExternalModule::$stored;
        $m = mod($copy);
        $m->redcap_save_record(149, 'XE-1', 'uv_confirm_test', 380, null, null, null, 1);
        \ExternalModules\AbstractExternalModule::$stored = $keep;
        return entries($m);
    };
    check('D7: the audit too keeps a fullwidth digit as typed: "６７７ 12 34 56" against "677-123-456" differs', $dig('６７７ 12 34 56', '677-123-456') === [$O('uc_momo2', 'differs')]);
    check('D8: ... and an Arabic-Indic one: "٦٧٧١٢٣٤٥٦" against "677-123-456" differs', $dig('٦٧٧١٢٣٤٥٦', '677-123-456') === [$O('uc_momo2', 'differs')]);
    check('D9: ... and spaces and dashes do not count', $dig('677 12 34 56', '677-123-456') === []);
    $dose = function ($a, $b) use (&$D) {
        $copy = $D;
        $copy['XE-1'][380]['uc_dose'] = $a; $copy['XE-1'][380]['uc_dose2'] = $b;
        $keep = \ExternalModules\AbstractExternalModule::$stored;
        $m = mod($copy);
        $m->redcap_save_record(149, 'XE-1', 'uv_confirm_test', 380, null, null, null, 1);
        \ExternalModules\AbstractExternalModule::$stored = $keep;
        return entries($m);
    };
    check('D1: the audit compares the doses as numbers: 12,5 against 125 differs', $dose('12,5', '125') === [$O('uc_dose2', 'differs')]);
    check('D3: ... and 12,5 against 12,50 is one dose', $dose('12,5', '12,50') === []);

    // ---- Section E: paste allowed, "Save anyway?", and a pair that never blocks, on XE-1 ----------------
    $open('E1', 'form');
    $m = $save('XE-1', ['uc_ref' => 'RF-2291', 'uc_ref2' => 'RF-2291']);
    $step('E2', $m);
    $open('E3', 'form');
    $m = $save('XE-1', ['uc_lab' => 'LS-0451', 'uc_lab2' => 'LS-0415']);
    $step('E4', $m, [$O('uc_lab2', 'differs')]);
    $e = entryOf($m, 'uc_lab2');
    $fp = $e['fingerprint'] ?? null; $fk = $e['finding'] ?? null; $vh = $e['value_hmac'] ?? null;
    unset($e['fingerprint'], $e['finding'], $e['value_hmac']);
    check('E4: the uc_lab2 entry in full: no value in clear, the record, event and instance', $e === [
        'field' => 'uc_lab2', 'type' => 'confirm', 'algorithm' => 'confirm', 'reason' => 'differs', 'instrument' => 'uv_confirm_test',
        'event_id' => '380', 'instance' => '1', 'record' => 'XE-1'], $e);
    check('E4: ... a value_hmac of 64 hex digits, the keyed hash of the second entry LS-0415 (the twin\'s key)', is_string($vh) && preg_match('/^[0-9a-f]{64}$/D', $vh) === 1
        && $vh === hash_hmac('sha256', 'LS-0415', str_repeat('a', 64) . '|149'), $vh);
    check('E4: ... a fingerprint and a finding key of the same form, each apart from the others', is_string($fp) && is_string($fk)
        && preg_match('/^[0-9a-f]{64}$/D', $fp) === 1 && preg_match('/^[0-9a-f]{64}$/D', $fk) === 1 && count(array_unique([$fp, $fk, $vh])) === 3);
    $open('E4b', 'form');
    $m = $save('XE-1', ['uc_lab2' => 'LS-0451']);
    $step('E4b', $m);
    $open('E5', 'form');
    $m = $save('XE-1', ['uc_alt' => '699000111']);
    $step('E5', $m, [$O('uc_alt2', 'missing')]);
    $e = entryOf($m, 'uc_alt2');
    check('E5: the uc_alt2 entry holds no value and no value_hmac: the second entry is blank', !isset($e['value']) && !isset($e['value_hmac'])
        && ($e['record'] ?? '') === 'XE-1' && ($e['event_id'] ?? '') === '380', $e);
    $open('E6', 'form');
    $m = $save('XE-1', ['uc_alt2' => '699000112']);
    $step('E6', $m, [$O('uc_alt2', 'differs')]);
    $e = entryOf($m, 'uc_alt2');
    check('E6: the uc_alt2 entry carries the keyed hash of 699000112, and no value', !isset($e['value'])
        && ($e['value_hmac'] ?? '') === hash_hmac('sha256', '699000112', str_repeat('a', 64) . '|149'), $e);

    // ---- Section F: a masked first entry, on XE-1 -------------------------------------------------------
    $open('F1', 'form');
    $m = $save('XE-1', ['uc_pin' => '4821', 'uc_pin2' => '4821']);
    $step('F2', $m);

    // ---- Section G: Missing Data Codes, on XE-2 ---------------------------------------------------------
    $open('G1', 'form', 'XE-2');
    $m = $save('XE-2', ['uc_phone' => 'UNK']);
    $step('G1', $m);
    $open('G2', 'form', 'XE-2');
    $m = $save('XE-2', ['uc_phone2' => 'UNK']);
    $step('G3', $m);
    $open('G4', 'form', 'XE-2');
    $m = $save('XE-2', ['uc_phone' => '677123456', 'uc_phone2' => '677123456', 'uc_echo_calc' => '677123456', 'uc_echo_text' => '+237 677123456']);
    $step('G5', $m);
    $codes = function ($a, $b) use (&$D) {
        $copy = $D;
        $copy['XE-2'][380]['uc_phone'] = $a; $copy['XE-2'][380]['uc_phone2'] = $b;
        $keep = \ExternalModules\AbstractExternalModule::$stored;
        $m = mod($copy);
        $m->redcap_save_record(149, 'XE-2', 'uv_confirm_test', 380, null, null, null, 1);
        \ExternalModules\AbstractExternalModule::$stored = $keep;
        return entries($m);
    };
    check('G2: the audit agrees: a value typed against a code first differs', $codes('UNK', '677123456') === [$O('uc_phone2', 'differs')]);
    check('G4: ... and so does a code against a value', $codes('677123456', 'UNK') === [$O('uc_phone2', 'differs')]);
    check('G1: ... a code first with no second is nothing to confirm', $codes('UNK', '') === []);
    check('G3: ... nor the same code twice', $codes('UNK', 'UNK') === []);

    // ---- Section H: branching logic, on XE-4 ------------------------------------------------------------
    /** "record field type:reason" for each finding of the legacy scan on this instrument, with the result. */
    $legacy = function (array $data, &$res = null, &$m = null) {
        $m = mod($data);
        $res = $m->scanProject(\Project::$pid);
        $out = [];
        foreach ($res['violations'] as $v) {
            if (strpos((string) $v['field'], 'uc_') !== 0) continue;
            $out[] = $v['record'] . ' ' . $v['field'] . ' ' . $v['type'] . ':' . $v['reason'];
        }
        sort($out);
        return $out;
    };
    /** The durable scan of every record: its rows, the tally, the rule problems and the panel lines. */
    $durable = function (array $data) {
        $m = mod($data);
        $ctx = $m->durableScanContext(\Project::$pid, ['generation' => null]);
        $rows = [];
        $axes = new \ReflectionMethod(RollupBuilder::class, 'axes');
        $axes->setAccessible(true);
        $agg = [];
        $id = 0;
        foreach ($data as $rec => $node) {
            $dur = $m->durableEvaluateRecord($ctx['plan'], \Project::$pid, (string) $rec, $node, 1, str_repeat('k', 32), $ctx['plan']['ruleIds']);
            foreach ($dur['findings'] as $x) {
                $rows[] = $rec . ' ' . $x['field'] . ' ' . $x['check_type'] . ':' . $x['reason_code'];
                foreach ($axes->invoke(null, [++$id, $x['host_form'], $x['reason_code'], $x['dag_key'], $x['check_type'], $x['justified']]) as $kind => $axis) {
                    $k = $kind . "\0" . $axis;
                    if (!isset($agg[$k])) $agg[$k] = ['kind' => $kind, 'axis1' => (string) $axis, 'cnt' => 0];
                    $agg[$k]['cnt']++;
                }
            }
        }
        sort($rows);
        $marks = ScanPromotion::marksFor($ctx['problems']);
        foreach ($marks as $mk) $agg[] = ['kind' => $mk['kind'], 'axis1' => $mk['axis1'], 'cnt' => 1];
        $t = ScanPromotion::tally(array_values($agg));
        $outcome = ScanOutcome::derive(['fenced' => true, 'manifestDone' => true, 'violations' => $t['violations'], 'ruleProblems' => $t['ruleProblems'], 'gaps' => 0]);
        $status = ['terminal' => $outcome['terminal'], 'clean' => $outcome['clean'] ? 1 : 0, 'ruleProblems' => $t['ruleProblems'],
            'findings' => $t['violations'], 'justified' => $t['justified']];
        return ['rows' => $rows, 'tally' => $t, 'outcome' => $outcome, 'found' => ScanPageView::foundText($status),
            'verdict' => ScanPageView::verdictText($status), 'coverage' => ScanPageView::coverageSentence($outcome['coverage'], $outcome['detail'])];
    };
    $PANEL = [];
    $import('XE-4', ['uc_show' => '0', 'uc_clin' => '690000001', 'uc_clin2' => '690000002', 'uc_kin' => '670000001', 'uc_kin2' => '670000002']);
    $open('H2', 'form', 'XE-4');
    $m = $save('XE-4', []);
    $step('H2', $m);
    $l = $legacy($D);
    check('H3: the legacy scan finds nothing on the hidden pairs; the one finding is XE-1\'s second phone', $l === ['XE-1 uc_alt2 confirm:differs'], $l);
    $du = $durable($D);
    check('H3: the durable rows: the same one', $du['rows'] === ['XE-1 uc_alt2 confirm:differs'], $du['rows']);
    $PANEL['H3'] = $du['found'];
    check('H3: the panel line, with nothing else in the project', $du['found'] === '1 finding so far', $du['found']);
    $import('XE-4', ['uc_show' => '1']);
    $open('H4', 'form', 'XE-4');
    $l = $legacy($D);
    check('H4: shown, both pairs are found: the second entry hidden before, and the first entry hidden before', $l === ['XE-1 uc_alt2 confirm:differs',
        'XE-4 uc_clin2 confirm:differs', 'XE-4 uc_kin2 confirm:differs'], $l);
    $du = $durable($D);
    check('H4: the durable rows: the same three', $du['rows'] === ['XE-1 uc_alt2 confirm:differs', 'XE-4 uc_clin2 confirm:differs', 'XE-4 uc_kin2 confirm:differs'], $du['rows']);
    check('H4: the panel line', $du['found'] === '3 findings so far', $du['found']);
    // H5: "No" on the form. REDCap may erase the values of the rows it hides (the tester clicks OK), or keep them.
    $kept = $D;
    $kept['XE-4'][380]['uc_show'] = '0';
    $keep = \ExternalModules\AbstractExternalModule::$stored;
    $mk = mod($kept);
    $mk->redcap_save_record(149, 'XE-4', 'uv_confirm_test', 380, null, null, null, 1);
    \ExternalModules\AbstractExternalModule::$stored = $keep;
    $step('H5 (values kept)', $mk);
    check('H5 (values kept): the scan finds nothing on XE-4', $legacy($kept) === ['XE-1 uc_alt2 confirm:differs']);
    $m = $save('XE-4', ['uc_show' => '0', 'uc_clin2' => '', 'uc_kin' => '']);
    $step('H5 (values erased)', $m);
    check('H5 (values erased): the scan finds nothing on XE-4', $legacy($D) === ['XE-1 uc_alt2 confirm:differs']);
    // the audit of a save with a shown pair that differs (H4's values, saved by a form that does not hold: an "off" twin of the rule cannot be built here, so the audit is asked directly)
    $shown = $D;
    $shown['XE-4'][380] = array_merge($shown['XE-4'][380], ['uc_show' => '1', 'uc_clin2' => '690000002', 'uc_kin' => '670000001']);
    $keep = \ExternalModules\AbstractExternalModule::$stored;
    $ms = mod($shown);
    $ms->redcap_save_record(149, 'XE-4', 'uv_confirm_test', 380, null, null, null, 1);
    \ExternalModules\AbstractExternalModule::$stored = $keep;
    check('H4: a save of the shown pairs (by the API, say) would log both as differs', entries($ms) === [$O('uc_clin2', 'differs'), $O('uc_kin2', 'differs')], entries($ms));

    // ---- Section J: the Data Import Tool with two columns that differ, on XE-3 --------------------------
    $import('XE-3', ['uc_phone' => '677000111', 'uc_phone2' => '677000112', 'uc_echo_calc' => '677000111', 'uc_echo_text' => '+237 677000111',
        'uc_momo_yn' => '1', 'uc_momo' => '677 000 111']);
    $l = $legacy($D, $res, $lm);
    check('J2: the scan finds the import: XE-3\'s phone differs, its mobile money number is not confirmed', $l === ['XE-1 uc_alt2 confirm:differs',
        'XE-3 uc_momo2 confirm:missing', 'XE-3 uc_phone2 confirm:differs'], $l);
    $dims = $lm->scanDimensions(149, $res['rules'] ?? null);
    $cols = ScanColumns::all($dims);
    $rowOf = function ($rec, $f) use ($res, $dims, $cols) {
        foreach ($res['violations'] as $v) if ($v['record'] === $rec && $v['field'] === $f) return ScanColumns::row($v, $dims, $cols);
        return [];
    };
    $pick = function ($r) { return [$r['issue'] ?? null, $r['check'] ?? null, $r['reason'] ?? null, $r['problem'] ?? null]; };
    $pages['report'] = [];
    foreach (['XE-1 uc_alt2', 'XE-3 uc_phone2', 'XE-3 uc_momo2'] as $k) { list($rec, $f) = explode(' ', $k); $pages['report'][$k] = $pick($rowOf($rec, $f)); }
    check('J2: the report words a difference', $pick($rowOf('XE-3', 'uc_phone2')) === ['Entries differ', 'confirm', 'differs', 'The value typed again differs from the first entry.'],
        $pick($rowOf('XE-3', 'uc_phone2')));
    check('J2: ... and a first entry never typed again', $pick($rowOf('XE-3', 'uc_momo2')) === ['Not confirmed', 'confirm', 'missing', 'The first entry has not been typed again.'],
        $pick($rowOf('XE-3', 'uc_momo2')));
    check('J2: ... and XE-1\'s second phone as XE-3\'s phone', $pick($rowOf('XE-1', 'uc_alt2')) === $pick($rowOf('XE-3', 'uc_phone2')));
    $du = $durable($D);
    check('J2: the durable rows', $du['rows'] === ['XE-1 uc_alt2 confirm:differs', 'XE-3 uc_momo2 confirm:missing', 'XE-3 uc_phone2 confirm:differs'], $du['rows']);
    check('J2: the durable tally: 3 findings, and the 17 refused tags of A1 as rule problems',
        $du['tally']['violations'] === 3 && $du['tally']['justified'] === 0 && $du['tally']['ruleProblems'] === 17, $du['tally']);
    check('J2: the panel lines', $du['found'] === '3 findings so far'
        && $du['verdict'] === '17 rules could not be evaluated, so this result does not certify the project.', [$du['found'], $du['verdict']]);
    $open('J3', 'form', 'XE-3');
    check('B1 to J3: no save after B1 logged a rule problem, on any record', $problemsLogged() === $B1Problems, $problemsLogged() - $B1Problems);

    // ---- every entry of the run: no typed value in clear --------------------------------------------------
    $all = json_encode(\ExternalModules\AbstractExternalModule::$stored, JSON_UNESCAPED_UNICODE);
    $clear = [];
    foreach (['677123456', '677123465', '699000111', '699000112', 'LS-0451', 'LS-0415', 'RF-2291', '677 12 34 56', '677-123-456', '12,50', '690000002', '670000001'] as $v) {
        if (strpos($all, $v) !== false) $clear[] = $v;
    }
    check('B1 to J3: no log entry holds a typed value in clear (log mode "hashed")', $clear === [], $clear);
    $kinds = array_values(array_unique(array_map(function ($c) { return $c[0]; }, \ExternalModules\AbstractExternalModule::$stored)));
    sort($kinds);
    check('B1 to J3: the run logged two kinds of entry only', $kinds === ['invalid-id-saved', 'uvalidate-unconfigurable'], $kinds);
    $found = [];
    foreach (\ExternalModules\AbstractExternalModule::$stored as $c) if ($c[0] === 'invalid-id-saved') $found[] = $c[1]['record'] . ' ' . $c[1]['field'] . ' ' . $c[1]['reason'];
    check('B1 to J3: the module log holds three findings in all', $found === ['XE-1 uc_lab2 differs', 'XE-1 uc_alt2 missing', 'XE-1 uc_alt2 differs'], $found);

    // ---- Section K: the record ID field, on a scratch project ---------------------------------------------
    $keep = [$DICT, $D];
    \Project::$scratch = true; \Project::$pid = 901;
    $SD = $pad(['record_id' => ['form_name' => 'uv_confirm_test', 'field_type' => 'text', 'field_label' => 'Record ID'], 'uc_bad_form' => $FIX['uc_bad_form']]);
    $DICT = $SD;
    $sp = page(mod(['1' => [900 => ['record_id' => '1']]]), '1', 900);
    $pages['scratch'] = $sp['cfg'];
    check('K1: on the scratch project the record ID field is refused word for word', errOf($sp, 'uc_bad_form') === '@UVCONFIRM on "uc_bad_form": "of" names "[record_id]", the record ID field'
        . ' — the record ID is given before the form opens and cannot be typed again there.', errOf($sp, 'uc_bad_form'));
    $pages['scratchError'] = errOf($sp, 'uc_bad_form');
    list($DICT, $D) = $keep;
    \Project::$scratch = false; \Project::$pid = 149;

    // The labels, field types and sections the engine replay builds its page from.
    $pages['labels'] = $LABELS;
    $pages['types'] = $TYPES;
    $pages['sections'] = $SECTIONS;
    $json = json_encode($pages, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    $file = __DIR__ . '/confirm_live_pages.json';
    if (in_array('--write', isset($argv) ? $argv : [], true)) {
        file_put_contents($file, $json);
        echo "wrote $file\n";
    } else {
        check('tests/confirm_live_pages.json is what the module builds now (run with --write after a change)',
            is_file($file) && str_replace("\r\n", "\n", (string) file_get_contents($file)) === $json);
    }
    echo "confirm_live_twin_php: $n checks, $fail failure(s)\n";
    exit($fail ? 1 : 0);
}
