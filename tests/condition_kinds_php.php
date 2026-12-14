<?php
/**
 * condition_kinds_php.php — what an "assert" or "when" may compare (AST-4 of
 * the 2026-10-21 review).
 *
 * Conditions compare values as REDCap stores them: dates as Y-M-D, times as
 * HH:MM, numbers with a decimal point. A literal written the way a D-M-Y form
 * shows dates compared as text, so [dob]>='01-01-2000' passed every date
 * before 2000 on the page, in the audit and in the scan, and nothing at
 * configuration said so. The @UVEXISTS "where" already had this check; every
 * "assert" and "when" now gets it, in the annotations, in the project
 * settings and in the Configure dialog's save gate:
 *   1) a date, datetime, time or minutes:seconds literal not written the
 *      stored way is refused;
 *   2) a literal with a decimal comma compared with a number field is refused;
 *   3) two fields that hold different kinds (a date and a time, a date and
 *      plain text) are refused; two dates, with a time or without, meet, and
 *      so do two times, since a condition compares them at the part both hold;
 *   4) two number fields with different decimal marks are fine here, because
 *      a condition reads each by its own mark (AST-1), unlike "where";
 *   5) a comparison may name the unit it compares by ("by day"): both sides
 *      must be dates or both times, and both must hold that unit.
 *
 * Run:  php tests/condition_kinds_php.php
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
        public static function getData($p) { return self::$data; }
        public static function getDataDictionary($pid, $f = 'array') { return self::$dictionary; }
        public static function getUserRights($pid = null, $user = null) { return self::$rights; }
        public static function getGroupNames($u = false, $g = null) { return $g === null ? [] : ''; }
        public static function getRecordIdField() { return 'record_id'; }
    }
    class Project {
        public $project = ['missing_data_codes' => ''];
        public $forms = ['visit' => []];
        public $surveys = [];
        public function __construct($pid) {}
    }

    require_once __DIR__ . '/../UniversalValidator.php';

    $n = 0; $fail = 0;
    function check($label, $cond) {
        global $n, $fail; $n++;
        if (!$cond) { $fail++; fwrite(STDERR, "FAIL: $label\n"); }
    }

    function f($ann = '', $validation = '', $type = 'text', $choices = '') {
        return ['field_type' => $type, 'form_name' => 'visit', 'field_annotation' => $ann,
                'text_validation_type_or_show_slider_number' => $validation,
                'select_choices_or_calculations' => $choices, 'section_header' => ''];
    }
    function a($assert, $extra = '') {
        return '@UVASSERT={"assert":"' . str_replace('"', '\\"', $assert) . '"' . $extra . '}';
    }
    // The fields compared, and one tagged field per case: name => [annotation, words the refusal holds or null]
    $BASE = [
        'record_id' => f(),
        'dob'       => f('', 'date_dmy'),
        'enrol'     => f('', 'date_ymd'),
        'seen_at'   => f('', 'datetime_dmy'),
        'seen_s'    => f('', 'datetime_seconds_ymd'),
        'dose_time' => f('', 'time'),
        'dose_s'    => f('', 'time_hh_mm_ss'),
        'lap'       => f('', 'time_mm_ss'),
        'hb'        => f('', 'number_1dp_comma_decimal'),
        'wt'        => f('', 'number'),
        'note'      => f(),
        'sex'       => f('', '', 'radio', '1, Male | 2, Female'),
        'cb'        => f('', '', 'checkbox', '1, A | 2, B'),
    ];
    $CASES = [
        // refused
        'k_dmy'      => [a("[dob]>='01-01-2000'"), '"assert" compares "[dob]", which holds dates, with \'01-01-2000\''],
        'k_dt'       => [a("[seen_at]>='2026-03-01 8:30'"), 'write it as Y-M-D'],
        'k_time'     => [a("[dose_time]<'8h30'"), 'write the time as REDCap stores it'],
        'k_lap'      => [a("[lap]<'2:30'"), 'such as \'02:30\''],
        'k_comma'    => [a("[hb]>='12,5'"), 'write numbers in "assert" with a decimal point, such as \'12.5\''],
        'k_fields'   => [a("[enrol]<=[dose_time]"), 'with "[dose_time]", which holds times to the minute'],
        'k_text'     => [a("[dob]<[note]"), 'so both must be the same kind. If "[note]" holds a date or a time, give it that validation.'],
        'k_number'   => [a("[dob]<[wt]"), 'which holds no date or time — values are compared as REDCap stores them, so both must be the same kind.'],
        'k_when'     => [a("[wt]>0", ',"when":"[dob]<\'31/12/1999\'"'), '"when" compares "[dob]"'],
        'k_nested'   => [a("[sex]='1' and ([wt]>2 or not [enrol]>='2026/01/01')"), '"assert" compares "[enrol]"'],
        'k_required' => ['@UVREQUIRED={"when":"[enrol]>=\'1.1.2026\'"}', '"when" compares "[enrol]"'],
        // AST-8 (review 2026-11-13): a literal no value of the field can be ordered against
        'k_feb31'    => [a("[dob]>='2024-02-31'"), 'with \'2024-02-31\', which is not a date in the calendar'],
        'k_month13'  => [a("[enrol]<'2024-13-01'"), 'which is not a date in the calendar'],
        'k_hour25'   => [a("[seen_at]<'2026-03-01 25:00'"), 'which is not a date in the calendar with a time of the day'],
        'k_num_text' => [a("[wt]>='abc'"), 'with \'abc\', which is not a number written in digits, so >= could never hold'],
        'k_num_exp'  => [a("[hb]<'1e3'"), 'which is not a number written in digits'],
        'k_num_when' => [a("[wt]>0", ',"when":"not([wt]>\'high\')"'), '"when" compares "[wt]", which holds numbers, with \'high\''],
        // accepted
        'k_ok_date'  => [a("[dob]>='2000-01-01'"), null],
        'k_ok_dt'    => [a("[seen_at]>='2026-03-01 08:30'"), null],
        'k_ok_dates' => [a("[dob]<=[enrol]"), null],
        'k_ok_marks' => [a("[hb]<=[wt]"), null],
        'k_ok_point' => [a("[hb]>=12.5"), null],
        'k_ok_text'  => [a("[note]<>'01-01-2000'"), null],
        'k_ok_radio' => [a("[sex]='1'"), null],
        'k_ok_cb'    => [a("[cb(1)]='1'"), null],
        'k_ok_blank' => [a("[dob]<>''"), null],
        'k_ok_time'  => [a("[dose_time]>='08:30'"), null],
        'k_ok_leap'  => [a("[dob]>='2024-02-29'"), null],
        'k_ok_dt_s'  => [a("[seen_at]<='2026-03-01 23:59'"), null],
        'k_ok_num_eq' => [a("[wt]<>'abc' and [wt]>='.5' and [wt]<=' +12.50 '"), null],
        'k_ok_txt_ord' => [a("[note]>='abc'"), null],
        // Two dates, with a time or without, meet at the part both hold, and so do
        // two times; minutes:seconds still meet only their own kind.
        'k_ok_date_min' => [a("[enrol]<=[seen_at]"), null],
        'k_ok_date_sec' => [a("[seen_s]>=[dob]"), null],
        'k_ok_date_when' => [a("[wt]>0", ',"when":"[enrol]=[seen_at]"'), null],
        'k_ok_dt_day'   => [a("[seen_at]<='2026-03-01'"), null],
        'k_ok_min_sec' => [a("[seen_s]>=[seen_at]"), null],
        'k_ok_sec_min' => [a("[seen_at]<=[seen_s]"), null],
        'k_ok_time_s'  => [a("[dose_s]>=[dose_time]"), null],
        'k_ok_when_s'  => [a("[wt]>0", ',"when":"not([seen_s]<[seen_at])"'), null],
        'k_lap_sec'    => [a("[lap]<[dose_s]"), 'which holds minutes and seconds, with "[dose_s]", which holds times to the second'],
        'k_lap_min'    => [a("[dose_time]>[lap]"), 'which holds times to the minute, with "[lap]", which holds minutes and seconds'],
        'k_time_dt'    => [a("[dose_s]<[seen_s]"), 'so both must be the same kind'],
        'k_time_dtm'   => [a("[seen_at]>[dose_time]"), 'so both must be the same kind'],
        // "by" and a unit: both sides are dates or both times, and both hold the unit.
        'u_ok_day'     => [a("[enrol]<=[seen_at] by day"), null],
        'u_ok_month'   => [a("[dob]<[enrol] by month and [seen_s]>=[seen_at] by hour"), null],
        'u_ok_same'    => [a("[seen_at]>=[seen_s] by minute"), null],
        'u_ok_second'  => [a("[seen_s]<='2026-03-01 08:30:00' by second"), null],
        'u_ok_time'    => [a("[dose_s]>=[dose_time] by hour"), null],
        'u_ok_lit'     => [a("[dob]>='2000-01-01' by year"), null],
        'u_ok_when'    => ['@UVREQUIRED={"when":"[enrol]=[seen_at] by day"}', null],
        'u_ok_bare'    => ['@UVASSERT=[enrol]<=[seen_at] by day', null],
        'u_date_hour'  => [a("[enrol]<=[seen_at] by hour"), '"assert" compares "[enrol]" with "[seen_at]" "by hour", but "[enrol]" holds dates, which have no hour. Write by day or by month or by year, or leave "by" out'],
        'u_min_second' => [a("[seen_s]<=[seen_at] by second"), '"[seen_at]" holds dates with a time to the minute, which have no second. Write by minute or by hour or by day'],
        'u_time_day'   => [a("[dose_s]>=[dose_time] by day"), '"[dose_s]" holds times to the second, which have no day. Write by minute or by hour, or'],
        'u_lit_minute' => [a("[seen_at]>='2026-03-01' by minute"), '\'2026-03-01\' holds dates, which have no minute. Write by day'],
        'u_text'       => [a("[note]='x' by day"), '"[note]" "by day", but "[note]" holds no date or time'],
        'u_number'     => [a("[wt]>[hb] by day"), 'but "[wt]" holds no date or time'],
        'u_blank'      => [a("[dob]<>'' by day"), "but '' holds no date or time"],
        'u_lap'        => [a("[lap]>'02:30' by minute"), 'but "[lap]" holds minutes and seconds'],
        'u_box'        => [a("[cb(1)]='1' by day"), 'but "[cb(1)]" holds no date or time'],
        'u_mismatch'   => [a("[dob]<[note] by day"), 'so both must be the same kind'],
        'u_misspelled' => [a("[dob]>='01-01-2000' by day"), 'write it as Y-M-D'],
        'u_week'       => [a("[dob]<[enrol] by week"), 'has "by" without a unit it knows'],
        'u_nested'     => [a("[sex]='1' or not ([enrol]>[seen_at] by minute)"), 'which have no minute'],
        'u_when'       => ['@UVREQUIRED={"when":"[enrol]=[seen_at] by hour"}', '"when" compares "[enrol]" with "[seen_at]" "by hour"'],
    ];
    $DICT = $BASE;
    foreach ($CASES as $fname => $c) $DICT[$fname] = f($c[0]);
    foreach ($DICT as $k => $_) $DICT[$k]['field_name'] = $k;
    $RIGHTS = ['nurse' => ['forms' => ['visit' => '1']]];

    function mod($dict, $sub = []) {
        $GLOBALS['__TEST_USER'] = 'nurse';
        $m = new \INSPIRE\UniversalValidator\UniversalValidator();
        $m->projectSettings = ['log-values' => ''];
        $m->projectIdReturn = 149;
        $m->subSettings = $sub;
        \REDCap::$dictionary = $dict;
        \REDCap::$data = ['1' => [351 => ['record_id' => '1']]];
        \REDCap::$rights = $GLOBALS['RIGHTS'];
        return $m;
    }
    function pageRules($m) {
        ob_start();
        $m->redcap_data_entry_form_top(149, '1', 'visit', 351, null, 1);
        $html = ob_get_clean();
        preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm);
        $cfg = json_decode(isset($mm[1]) ? $mm[1] : 'null', true);
        $out = [];
        foreach ((isset($cfg['rules']) ? $cfg['rules'] : []) as $r) {
            foreach ((isset($r['fields']) ? $r['fields'] : []) as $f) $out[$f] = $r;
        }
        return $out;
    }

    // ---- 1) the annotation channel --------------------------------------------------
    $rules = pageRules(mod($DICT));
    foreach ($CASES as $fname => $c) {
        $err = isset($rules[$fname]['configError']) ? (string) $rules[$fname]['configError'] : '';
        if ($c[1] === null) {
            check("annotation $fname: accepted (got " . json_encode($err) . ')', isset($rules[$fname]) && $err === '');
        } else {
            check("annotation $fname: refused with " . json_encode($c[1]) . ' (got ' . json_encode($err) . ')',
                strpos($err, $c[1]) !== false);
        }
    }
    // A binding holds what its field holds; one that counts holds a number. These need the
    // project setting for event and instance references.
    $BOUND = [
        'u_ok_bind'    => [a("{v}>={c} by day", ',"references":{"v":{"field":"seen_at","type":"datetime"},"c":{"field":"enrol","type":"date"}}'), null],
        'u_bind'       => [a("{v}>={c} by hour", ',"references":{"v":{"field":"seen_at","type":"datetime"},"c":{"field":"enrol","type":"date"}}'), '"{c}" holds dates, which have no hour'],
        'u_count'      => [a("{n}>=2 by day", ',"references":{"n":{"field":"enrol","instance":"all-instances","aggregate":"count"}}'), 'but "{n}" holds no date or time'],
    ];
    $dict = $BASE;
    foreach ($BOUND as $fname => $c) $dict[$fname] = f($c[0]);
    $m = mod($dict);
    $m->projectSettings['enable-event-instance-refs'] = true;
    $bound = pageRules($m);
    foreach ($BOUND as $fname => $c) {
        $err = (string) ($bound[$fname]['configError'] ?? '');
        check("binding $fname: " . json_encode($c[1]) . ' (got ' . json_encode($err) . ')',
            isset($bound[$fname]) && ($c[1] === null ? $err === '' : strpos($err, $c[1]) !== false));
    }
    check('annotation: a number field is not told to take a date validation', strpos((string) ($rules['k_number']['configError'] ?? ''), 'give it that') === false);
    check('annotation: the refusal names the tag', strpos((string) ($rules['k_dmy']['configError'] ?? ''), '@UVASSERT') !== false);

    // ---- 2) the project settings (rules stored by the Configure dialog) -------------
    $row = function ($type, $field, $assert, $when = '') {
        return ['rule-type' => $type, 'fields' => [$field], 'fields-csv' => '', 'when' => $when, 'assert' => $assert,
                'message' => '', 'algorithm' => 'iso7064_mod37_36', 'block-save' => 'off'];
    };
    $sub = [$row('constraint', 'note', "[dob]>='01-01-2000'"), $row('constraint', 'record_id', "[dob]>='2000-01-01'"),
            $row('single', 'wt', '', "[hb]>'12,5'"), $row('required', 'lap', '', "[enrol]<[dose_time]"),
            $row('constraint', 'sex', '[enrol]<=[seen_at] by day')];
    $rules = pageRules(mod($BASE + ['k_none' => f()], $sub));
    check('settings: a constraint over a D-M-Y literal is refused',
        strpos((string) ($rules['note']['configError'] ?? ''), "with '01-01-2000'") !== false);
    check('settings: the same constraint written Y-M-D is accepted', isset($rules['record_id']) && empty($rules['record_id']['configError']));
    check('settings: a check rule\'s "when" with a comma literal is refused',
        strpos((string) ($rules['wt']['configError'] ?? ''), 'write numbers in "when" with a decimal point') !== false);
    check('settings: a constraint over a date and a datetime by day is accepted', isset($rules['sex']) && empty($rules['sex']['configError']));
    check('settings: a required rule\'s "when" over a date and a time is refused',
        strpos((string) ($rules['lap']['configError'] ?? ''), 'so both must be the same kind') !== false);

    // ---- 3) the Configure dialog's save gate ----------------------------------------
    $flat = function ($assert) {
        return ['rules' => [true], 'rule-type' => ['constraint'], 'fields' => [['note']], 'fields-csv' => [''],
                'when' => [''], 'assert' => [$assert], 'message' => [''], 'block-save' => ['off']];
    };
    $m = mod($BASE);
    $msg = $m->validateSettings($flat("[dob]>='01-01-2000'"));
    check('dialog: saving a D-M-Y literal is refused (got ' . json_encode($msg) . ')',
        is_string($msg) && strpos($msg, 'Rule 1') !== false && strpos($msg, 'write it as Y-M-D') !== false);
    check('dialog: the Y-M-D literal saves', $m->validateSettings($flat("[dob]>='2000-01-01'")) === null);
    check('dialog: a datetime to the second against one to the minute saves',
        $m->validateSettings($flat('[seen_s]>=[seen_at]')) === null);
    check('dialog: a date against a datetime to the second saves', $m->validateSettings($flat('[enrol]<=[seen_s]')) === null);
    $msg = $m->validateSettings($flat('[enrol]<=[seen_s] by minute'));
    check('dialog: a unit one side does not hold is refused (got ' . json_encode($msg) . ')',
        is_string($msg) && strpos($msg, 'Rule 1') !== false && strpos($msg, 'which have no minute') !== false);

    // ---- 4) "where" keeps asking for the same decimal mark --------------------------
    $rules = pageRules(mod($BASE + ['spec' => f('@UVEXISTS={"in":"[note]","where":"[hb]=[wt]"}')]));
    check('"where" still refuses two number fields with different decimal marks',
        strpos((string) ($rules['spec']['configError'] ?? ''), 'decimal') !== false);
    $rules = pageRules(mod($BASE + ['spec' => f('@UVEXISTS={"in":"[note]","where":"[seen_s]>=[seen_at]"}'),
                                    'spec2' => f('@UVEXISTS={"in":"[note]","where":"[enrol]<=[seen_s] by day"}'),
                                    'spec3' => f('@UVEXISTS={"in":"[note]","where":"[enrol]<=[dose_s]"}'),
                                    'spec4' => f('@UVEXISTS={"in":"[note]","where":"[enrol]<=[seen_s] by hour"}')]));
    // This harness cannot say which forms repeat, so "where" stops at that later
    // check; the kind check before it must pass.
    check('"where" compares a datetime to the second with one to the minute (got '
        . json_encode($rules['spec']['configError'] ?? null) . ')', isset($rules['spec'])
        && strpos((string) ($rules['spec']['configError'] ?? ''), 'same kind') === false
        && strpos((string) ($rules['spec']['configError'] ?? ''), 'forms repeat') !== false);
    check('"where" compares a date with a datetime, by day', strpos((string) ($rules['spec2']['configError'] ?? ''), 'forms repeat') !== false);
    check('"where" still refuses a date against a time', strpos((string) ($rules['spec3']['configError'] ?? ''), 'so both must be the same kind') !== false);
    check('"where" refuses a unit one side does not hold', strpos((string) ($rules['spec4']['configError'] ?? ''), 'which have no hour') !== false);

    echo "condition_kinds_php: $n checks, $fail failure(s)\n";
    exit($fail ? 1 : 0);
}
