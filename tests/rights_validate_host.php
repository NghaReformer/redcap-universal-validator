<?php
/**
 * A stand-in REDCap for the @UVALIDATE tests: the framework stub, the REDCap
 * class, and three helpers: uvp_page() what a page hook prints, uvp_save() what
 * the save audit logs, uvp_scan() what a scan of every record finds.
 * The tests (tests/rights_validate_php.php) and the page writer
 * (tests/rights_validate_page.php) load it.
 */
namespace ExternalModules {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    class AbstractExternalModule {
        public $PREFIX = 'universal_validator';
        public $logCalls = [], $subSettings = [], $projectSettings = [], $systemSettings = [], $projectIdReturn = 149;
        public $sql = [], $locked = false, $recordLocked = false, $completed = false, $sqlThrows = false;
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        public function getSubSettings($k, $pid = null) { return (($pid ?: $this->projectIdReturn)) ? $this->subSettings : []; }
        public function getProjectSetting($k, $pid = null) { return (($pid ?: $this->projectIdReturn)) ? ($this->projectSettings[$k] ?? null) : null; }
        public function getSystemSetting($k) { return $this->systemSettings[$k] ?? null; }
        public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
        public function getProjectId() { return $this->projectIdReturn; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return count($this->logCalls); }
        public function initializeJavascriptModuleObject() { return '<script>/* jsmo */</script>'; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
        public function query($sql, $params = []) {
            $this->sql[] = $sql;
            if ($this->sqlThrows) throw new \RuntimeException('the database does not answer');
            if (strpos($sql, 'FROM redcap_locking_data') !== false) return $this->locked ? [[1]] : [];
            if (strpos($sql, 'FROM redcap_locking_records') !== false) return $this->recordLocked ? [[1]] : [];
            if (strpos($sql, 'FROM redcap_surveys s') !== false) return $this->completed ? [[1]] : [];
            if (strpos($sql, 'SELECT ROW_COUNT()') !== false) return [[1]];
            return [];
        }
        public function getUser() { return \REDCap::$who === null ? null : new TestUser(\REDCap::$who); }
    }
    class TestUser {
        private $n;
        public function __construct($n) { $this->n = $n; }
        public function getUsername() { return $this->n; }
        public function isSuperUser() { return in_array($this->n, \REDCap::$administrators, true); }
        public function hasDesignRights() { return $this->isSuperUser() || in_array($this->n, \REDCap::$designers, true); }
        public function getRights($pid = null) {
            if (\REDCap::$rightsThrow) throw new \RuntimeException('rights could not be read');
            return \raw_rights(\REDCap::$rights[$this->n] ?? null);
        }
    }
}
namespace {
    require_once __DIR__ . '/support/raw_rights.php';
    class REDCap {
        public static $bySection = null;   // a form whose survey shows one section per page
        public static $who = null, $administrators = [], $designers = [], $rights = [], $rightsThrow = false, $data = [], $dictionary = [], $missing = '', $calls = [], $identifiers = [], $repeats = [], $events = [351 => 'enrolment_arm_1'];
        private static function dag(array $node) { foreach ($node as $k => $v) if ($k !== 'repeat_instances' && isset($v['redcap_data_access_group'])) return $v['redcap_data_access_group']; return ''; }
        public static function getData($p) {
            self::$calls[] = $p;
            $want = !empty($p['records']) ? array_flip(array_map('strval', $p['records'])) : null;
            $out = [];
            foreach (self::$data as $rec => $node) {
                if ($want !== null && !isset($want[(string) $rec])) continue;
                if (!empty($p['events'])) {
                    $keep = array_flip(array_map('strval', $p['events'])); $n2 = [];
                    foreach ($node as $k => $v) {
                        if ($k === 'repeat_instances') { foreach ($v as $e => $b) if (isset($keep[(string) $e])) $n2[$k][$e] = $b; }
                        elseif (isset($keep[(string) $k])) $n2[$k] = $v;
                    }
                    if (!$n2) continue;
                    $node = $n2;
                }
                $out[$rec] = $node;
            }
            return $out;
        }
        public static function getDataDictionary($pid, $f = 'array') { return self::$dictionary; }
        public static function getRecordIdField() { return 'record_id'; }
        public static function getGroupNames($u = false, $g = null) { $a = [7 => 'north', 8 => 'south']; return $g === null ? $a : ($a[$g] ?? ''); }
        public static function getRepeatingFormsEvents($pid = null) { return self::$repeats; }
        public static function getEventNames($u = false, $a = false, $id = null) { return $id === null ? self::$events : (self::$events[$id] ?? ''); }
        public static function getUserRights($u = null) { if (self::$rightsThrow) throw new \RuntimeException('no'); return self::$who !== null && isset(self::$rights[self::$who]) ? [strtolower(self::$who) => self::$rights[self::$who]] : []; }
        public static function saveData(...$a) { throw new \RuntimeException('@UVALIDATE must write nothing'); }
    }
    class Project {
        public $longitudinal = false, $project, $eventsForms = null, $forms = [], $surveys = [];
        public function __construct($pid) { $this->project = ['missing_data_codes' => \REDCap::$missing]; $this->longitudinal = count(\REDCap::$events) > 1;
            if (\REDCap::$bySection) { $this->forms = [\REDCap::$bySection => ['survey_id' => 9]]; $this->surveys = [9 => ['question_by_section' => 1]]; } }
        public function getUniqueEventNames() { return \REDCap::$events; }
        public function getUniqueGroupNames() { return [7 => 'north', 8 => 'south']; }
        public function getRepeatingFormsEvents() { return \REDCap::$repeats; }
    }
    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';

    /** One dictionary row. */
    function uvp_f($form, $ann = '', $type = 'text', $validation = '', array $more = []) {
        return $more + ['field_name' => '', 'field_type' => $type, 'form_name' => $form, 'field_annotation' => $ann, 'field_label' => '',
            'text_validation_type_or_show_slider_number' => $validation, 'identifier' => '', 'select_choices_or_calculations' => '', 'branching_logic' => ''];
    }
    /** A module on a project: $dict field => row, $data record => event => values, $o user/rights/settings. */
    function uvp_mod(array $dict, array $data = [], array $o = []) {
        foreach ($dict as $k => $_) $dict[$k]['field_name'] = $k;
        \REDCap::$dictionary = $dict;
        \REDCap::$data = $data;
        \REDCap::$who = array_key_exists('user', $o) ? $o['user'] : 'admin';
        \REDCap::$administrators = $o['admins'] ?? ['admin'];
        \REDCap::$designers = $o['designers'] ?? [];
        \REDCap::$rights = isset($o['rights']) ? [\REDCap::$who => $o['rights']] : [];
        \REDCap::$rightsThrow = !empty($o['rightsThrow']);
        \REDCap::$missing = $o['missing'] ?? '';
        \REDCap::$repeats = $o['repeats'] ?? [];
        \REDCap::$events = $o['events'] ?? [351 => 'enrolment_arm_1'];
        \REDCap::$calls = [];
        \REDCap::$bySection = $o['bySection'] ?? null;
        unset($_GET['editresp']);
        $m = new \INSPIRE\UniversalValidator\UniversalValidator();
        $m->projectSettings = ($o['settings'] ?? []) + ['log-values' => 'raw'];
        $m->systemSettings = $o['system'] ?? [];
        $m->subSettings = $o['rules'] ?? [];
        $m->locked = !empty($o['locked']);
        $m->recordLocked = !empty($o['recordLocked']);
        $m->completed = !empty($o['completed']);
        return $m;
    }
    /** What the page hook prints, and the configuration in it. */
    function uvp_page($m, $form, $record = '1', $survey = false, $instance = 1, $group = null, $event = 351) {
        ob_start();
        if ($survey) $m->redcap_survey_page_top(149, $record, $form, $event, $group, 'HASH', 5, $instance);
        else $m->redcap_data_entry_form_top(149, $record, $form, $event, $group, $instance);
        $html = ob_get_clean();
        $cfg = preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm) ? json_decode($mm[1], true) : null;
        return ['html' => $html, 'cfg' => $cfg];
    }
    /** The rule of $field in a page configuration. */
    function uvp_rule($cfg, $field) {
        foreach (($cfg['rules'] ?? []) as $r) if (in_array($field, $r['fields'] ?? [], true)) return $r;
        return null;
    }
    /** What a save of $form logs: "message field reason". */
    function uvp_save($m, $form, $record = '1', $instance = 1, $survey = false, $event = 351) {
        $m->logCalls = [];
        $m->redcap_save_record(149, $record, $form, $event, null, $survey ? 'HASH' : null, $survey ? 5 : null, $instance);
        $out = [];
        foreach ($m->logCalls as list($msg, $p)) $out[] = trim($msg . ' ' . ($p['field'] ?? ($p['fields'] ?? '')) . ': ' . ($p['reason'] ?? ($p['why'] ?? '')));
        return $out;
    }
    /** What a scan of every record finds: "record field reason". */
    function uvp_scan($m, $dag = null) {
        $r = $m->scanProject(149, $dag);
        $out = [];
        foreach ($r['violations'] as $v) $out[] = $v['record'] . ' ' . $v['field'] . ': ' . $v['reason'];
        return ['status' => $r['status'], 'found' => $out, 'unconfigurable' => array_map(function ($u) { return implode(',', (array) $u['fields']) . ': ' . $u['why']; }, $r['unconfigurable']), 'incomplete' => $r['incomplete']];
    }
}
