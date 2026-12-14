<?php
/**
 * rights_choices_mock.php: the framework and REDCap stubs, the made-up project and
 * the helpers that tests/rights_choices_php.php and
 * tests/rights_choices_findings_php.php share. It runs no check of its own.
 */

namespace ExternalModules {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

    class AbstractExternalModule {
        public $PREFIX = 'universal_validator';
        public $logCalls = [];
        public $settings = [];
        public $systemSettings = [];
        public $projectIdReturn = 172;
        public $lastInsertId = 0;
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        public function getSubSettings($k, $pid = null) { return []; }
        public function getProjectSetting($k, $pid = null) { return isset($this->settings[$k]) ? $this->settings[$k] : null; }
        public function getSystemSetting($k) { return isset($this->systemSettings[$k]) ? $this->systemSettings[$k] : null; }
        public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
        public function getProjectId() { return $this->projectIdReturn; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return count($this->logCalls); }
        public function initializeJavascriptModuleObject() { return ''; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
        public function query($sql, $params = []) {
            if (strpos($sql, 'SELECT data_table FROM redcap_projects') !== false) return [['redcap_data']];
            if (strpos($sql, 'FROM redcap_locking_data') !== false) return !empty(\REDCap::$formLocked) ? [[1]] : [];
            if (strpos($sql, 'FROM redcap_locking_records') !== false) return !empty(\REDCap::$recordLocked) ? [[1]] : [];
            if (strpos($sql, 'SELECT LAST_INSERT_ID()') !== false) return [[++$this->lastInsertId]];
            if (strpos($sql, 'SELECT ROW_COUNT()') !== false) return [[1]];
            return [];
        }
        public function getUser() {
            $p = \REDCap::$person;
            if (!empty($p['userThrows'])) throw new \RuntimeException('no user here');
            return empty($p['user']) ? null : new TestUser($p);
        }
    }
    class TestUser {
        private $p;
        public function __construct($p) { $this->p = $p; }
        public function getUsername() { return $this->p['user']; }
        public function isSuperUser() { return !empty($this->p['super']); }
        public function hasDesignRights() { return !empty($this->p['super']) || !empty($this->p['design']); }
        public function getRights($pid = null) {
            if (!empty($this->p['rightsThrow'])) throw new \RuntimeException('rights table locked');
            if (!empty($this->p['super']) && !isset($this->p['forms'])) return null;
            if (array_key_exists('rights', $this->p)) return \raw_rights($this->p['rights']);
            $r = ['username' => $this->p['user'], 'design' => empty($this->p['design']) ? '0' : '1',
                  'group_id' => isset($this->p['dag']) ? $this->p['dag'] : '', 'role_id' => isset($this->p['role']) ? $this->p['role'] : null,
                  'data_export_tool' => isset($this->p['export']) ? $this->p['export'] : '1',
                  'record_create' => isset($this->p['create']) ? $this->p['create'] : '1',
                  'expiration' => isset($this->p['expiration']) ? $this->p['expiration'] : ''];
            if (array_key_exists('forms', $this->p)) $r['forms'] = $this->p['forms'];
            return \raw_rights(!empty($this->p['keyedByPid']) ? [$pid => $r] : $r);
        }
    }
}

namespace {
    require_once __DIR__ . '/support/raw_rights.php';
    ini_set('session.use_cookies', '0');
    ini_set('session.cache_limiter', '');
    ini_set('session.save_path', sys_get_temp_dir());

    class REDCap {
        public static $person = [];
        public static $data = [];
        public static $dictionary = [];
        public static $formLocked = false;
        public static $recordLocked = false;
        public static $repeats = [];
        public static $dataThrows = false;
        public static $confineTo = null;      // REDCap confines a read by a person in a group
        public static $calls = 0;
        public static function getData($p) {
            self::$calls++;
            if (self::$dataThrows) throw new \RuntimeException('Lock wait timeout SECRET123');
            $out = [];
            foreach (self::$data as $rec => $node) {
                if (!empty($p['records']) && !in_array((string) $rec, array_map('strval', $p['records']), true)) continue;
                if (self::$confineTo !== null) {
                    $g = '';
                    foreach ($node as $k => $row) if ($k !== 'repeat_instances' && isset($row['redcap_data_access_group'])) $g = $row['redcap_data_access_group'];
                    if ($g !== self::$confineTo) continue;
                }
                $want = !empty($p['fields']) ? array_flip($p['fields']) : null;
                $keep = [];
                foreach ($node as $k => $row) {
                    if ($k === 'repeat_instances') {
                        foreach ($row as $ev => $b) if (empty($p['events']) || in_array((string) $ev, array_map('strval', $p['events']), true)) $keep[$k][$ev] = $b;
                        continue;
                    }
                    if (!empty($p['events']) && !in_array((string) $k, array_map('strval', $p['events']), true)) continue;
                    $keep[$k] = $want === null ? $row : array_intersect_key($row, $want + ['redcap_data_access_group' => 1]);
                }
                if ($keep) $out[$rec] = $keep;
            }
            return $out;
        }
        public static function getDataDictionary($pid, $f = 'array') { return self::$dictionary; }
        public static function getRepeatingFormsEvents($pid = null) { return self::$repeats; }
        public static function getInstrumentEventMappings($pid = null) { return \Project::mappings(); }
        public static function getEventNames($u = false, $a = false, $id = null) { return \Project::$events; }
        public static function getGroupNames($u = false, $g = null) { $n = [7 => 'north', 8 => 'south']; return $g === null ? $n : (isset($n[$g]) ? $n[$g] : ''); }
        public static function getRecordIdField() { return 'record_id'; }
        public static function getUserRights($u = null) { return []; }
        public static function saveData(...$a) { return ['errors' => []]; }
    }
    class Project {
        public static $events = [41 => 'event_1_arm_1'];
        public static $eventFormsMap = null;
        public static $bySection = false;
        public static $missing = '';
        public static $status = '0';
        public $project_id;
        public $longitudinal = false;
        public $project;
        public $eventsForms;
        public $eventInfo = [];
        public $forms = [];
        public $surveys = [];
        public function __construct($pid) {
            $this->project_id = $pid;
            $this->project = ['missing_data_codes' => self::$missing, 'status' => self::$status];
            $this->longitudinal = count(self::$events) > 1;
            $fs = array_values(array_unique(array_column(REDCap::$dictionary, 'form_name')));
            foreach (self::$events as $id => $n) {
                $this->eventsForms[$id] = isset(self::$eventFormsMap[$id]) ? self::$eventFormsMap[$id] : $fs;
                $this->eventInfo[$id] = ['arm_num' => 1, 'unique_event_name' => $n, 'name' => $n];
            }
            foreach ($fs as $i => $f) { $this->forms[$f] = ['survey_id' => $i + 1]; $this->surveys[$i + 1] = ['question_by_section' => self::$bySection && $f === 't_main' ? 1 : 0, 'survey_enabled' => 1]; }
        }
        public static function mappings() {
            $out = [];
            $p = new self(172);
            foreach ($p->eventsForms as $id => $fs) foreach ($fs as $f) $out[] = ['event_id' => $id, 'unique_event_name' => self::$events[$id], 'form' => $f, 'arm_num' => 1];
            return $out;
        }
        public function getUniqueEventNames($id = null) { return self::$events; }
        public function getUniqueGroupNames() { return [7 => 'north', 8 => 'south']; }
        public function getRepeatingFormsEvents() { return REDCap::$repeats; }
        public function isRepeatingEvent($id) { return isset(REDCap::$repeats[$id]) && REDCap::$repeats[$id] === 'WHOLE'; }
    }

    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';

    const PID = 172;
    const SECRET = 'ZZCHOICES99';
    $n = 0; $fail = 0; $rows = []; $pagesOut = [];
    function check($case, $person, $surface, $expected, $actual, $ok, $evidence = 'tests/rights_choices_php.php') {
        global $n, $fail, $rows;
        $n++;
        $rows[] = [$case, $person, $surface, $expected, is_string($actual) ? $actual : json_encode($actual), $ok ? 'pass' : 'fail', $evidence];
        if (!$ok) { $fail++; fwrite(STDERR, "FAIL: $case [$person, $surface] expected $expected, got " . (is_string($actual) ? $actual : json_encode($actual)) . "\n"); }
    }
    function fld($form, $type = 'text', $enum = '', $ann = '', $more = []) {
        return $more + ['field_type' => $type, 'form_name' => $form, 'field_annotation' => $ann, 'select_choices_or_calculations' => $enum,
            'field_label' => '', 'section_header' => '', 'text_validation_type_or_show_slider_number' => '', 'identifier' => '', 'branching_logic' => '', 'matrix_group_name' => ''];
    }
    function named(array $dd) { foreach ($dd as $k => $_) { $dd[$k]['field_name'] = $k; if ($dd[$k]['field_label'] === '') $dd[$k]['field_label'] = 'Label of ' . $k; } return $dd; }
    $REG = '101, Centre | 102, Littoral | 201, Lagos | 202, Kano';
    function dict() {
        global $REG;
        return named([
            'record_id' => fld('t_main'),
            'country' => fld('t_main', 'radio', '1, Cameroon | 2, Nigeria'),
            'region' => fld('t_main', 'dropdown', $REG, '@UVCHOICES={"when":"[country]=\'1\'","show":["101","102"],"blockSave":"hard"} @UVCHOICES={"when":"[country]=\'2\'","show":["201","202"],"blockSave":"hard"}'),
            // the parent is on a form some persons may not open, compared with a fixed value
            'ward' => fld('t_main', 'radio', '1, A | 2, B | 3, C', '@UVCHOICES={"when":"[s_status]=\'1\'","show":["1"],"blockSave":"hard"} @UVCHOICES={"when":"[s_status]=\'2\'","show":["2"],"blockSave":"hard"}'),
            // the parent is on that form, compared with a field of this form
            'bed' => fld('t_main', 'dropdown', '1, A | 2, B | 3, C', '@UVCHOICES={"when":"[s_code]=[code_here]","show":["1"],"blockSave":"hard"}'),
            'code_here' => fld('t_main'),
            'reach' => fld('t_main', 'checkbox', '1, Radio | 2, Phone | 9, Van', '@UVCHOICES={"when":"[country]=\'1\'","hide":["9"],"message":"No van in Cameroon."}'),
            'o_note' => fld('t_other', 'dropdown', '1, A | 2, B', '@UVCHOICES={"when":"[country]=\'1\'","show":["1"]}'),
            's_status' => fld('t_secret', 'radio', '1, Positive | 2, Negative'),
            's_code' => fld('t_secret'),
            't_bad' => fld('t_secret', 'dropdown', '1, A | 2, B', '@UVCHOICES={"show":["77"]}'),
        ]);
    }
    function rec($over = []) {
        return [41 => $over + ['record_id' => '1', 'country' => '1', 'region' => '201', 'ward' => '2', 'bed' => '3', 'code_here' => SECRET,
            'reach' => ['1' => '1', '2' => '0', '9' => '1'], 's_status' => '1', 's_code' => SECRET, 'o_note' => '2', 't_bad' => '', 'redcap_data_access_group' => 'north']];
    }
    function module(array $person, $data = null, $settings = []) {
        REDCap::$person = $person;
        REDCap::$dictionary = dict();
        REDCap::$data = $data === null ? ['1' => rec()] : $data;
        REDCap::$confineTo = isset($person['dag']) ? REDCap::getGroupNames(true, $person['dag']) : null;
        REDCap::$repeats = []; REDCap::$formLocked = false; REDCap::$recordLocked = false; REDCap::$dataThrows = false;
        Project::$events = [41 => 'event_1_arm_1']; Project::$eventFormsMap = null; Project::$bySection = false; Project::$missing = '';
        unset($_GET['__page__']);
        $m = new \INSPIRE\UniversalValidator\UniversalValidator();
        $m->settings = $settings + ['log-values' => 'raw'];
        return $m;
    }
    function html($m, $survey = false, $record = '1', $form = 't_main', $event = 41, $inst = 1) {
        ob_start();
        if ($survey) $m->redcap_survey_page_top(PID, $record, $form, $event, null, 'HASH', 5, $inst);
        else $m->redcap_data_entry_form_top(PID, $record, $form, $event, null, $inst);
        return ob_get_clean();
    }
    function config($html) {
        if (!preg_match('~<script[^>]*id="inspire-validator-config"[^>]*>(.*?)</script>~s', $html, $x)) return null;
        return json_decode($x[1], true);
    }
    function ruleOf($cfg, $field) {
        foreach (isset($cfg['rules']) ? $cfg['rules'] : [] as $r) if (in_array($field, isset($r['fields']) ? $r['fields'] : [], true) && ($r['type'] === 'choices' || !empty($r['configError']))) return $r;
        return null;
    }
    function logs($m, $kind) { return array_values(array_filter($m->logCalls, function ($c) use ($kind) { return $c[0] === $kind; })); }
}
