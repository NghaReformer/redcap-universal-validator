<?php
/**
 * rights_delta_base.php: the REDCap stand-in shared by the rights_delta_* tests
 * (tag test of 2026-12-12). getData honours records, fields and events, the
 * person in front of the page is set with person(), and the design with shape().
 */
namespace ExternalModules {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    class AbstractExternalModule {
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        public $logCalls = [], $subSettings = [], $projectSettings = [], $systemSettings = [], $projectIdReturn = null;
        public function getSubSettings($k, $pid = null) { return $this->subSettings; }
        public function getProjectSetting($k, $pid = null) { return $this->projectSettings[$k] ?? null; }
        public function getSystemSetting($k) { return $this->systemSettings[$k] ?? null; }
        public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
        public function getProjectId() { return $this->projectIdReturn; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return count($this->logCalls); }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
        public function getUser() { return \Who::$name === null ? null : new TestUser(\Who::$name); }
    }
    class TestUser {
        private $n;
        public function __construct($n) { $this->n = $n; }
        public function getUsername() { return $this->n; }
        public function isSuperUser() { return \Who::$admin; }
        public function hasDesignRights($pid = null) { return \Who::$admin || \Who::$design; }
        public function getRights($pid = null) {
            if (\Who::$throws) throw new \RuntimeException('rights table locked');
            return \Who::$rights;
        }
    }
}
namespace {
    /** The person the request belongs to. */
    final class Who {
        public static $name = null, $admin = false, $design = false, $rights = null, $throws = false;
    }
    class REDCap {
        public static $data = [], $dictionary = [], $mappings = null, $reads = 0, $cells = 0, $calls = [];
        public static function getInstrumentEventMappings($pid = null) { return self::$mappings; }
        public static function getData($p) {
            self::$reads++; self::$calls[] = $p;
            $data = self::$data;
            if (isset($p['records']) && $p['records']) $data = array_intersect_key($data, array_fill_keys(array_map('strval', (array) $p['records']), true));
            $f = isset($p['fields']) && $p['fields'] ? array_fill_keys((array) $p['fields'], true) : null;
            if ($f !== null && !empty($p['exportDataAccessGroups'])) $f['redcap_data_access_group'] = true;
            $ev = isset($p['events']) && $p['events'] ? array_fill_keys(array_map('strval', (array) $p['events']), true) : null;
            $out = [];
            foreach ($data as $rec => $node) {
                foreach ($node as $k => $row) {
                    if ($k === 'repeat_instances') {
                        foreach ($row as $evt => $forms) { if ($ev && !isset($ev[(string) $evt])) continue;
                            foreach ($forms as $form => $insts) foreach ($insts as $i => $r) $out[$rec][$k][$evt][$form][$i] = $f ? array_intersect_key($r, $f) : $r; }
                    } elseif (!$ev || isset($ev[(string) $k])) $out[$rec][$k] = $f ? array_intersect_key($row, $f) : $row;
                }
                if (!isset($out[$rec])) $out[$rec] = [];
            }
            return $out;
        }
        public static function getDataDictionary($pid, $f = 'array') { return self::$dictionary; }
        public static function getUserRights($u = null) {
            if (\Who::$throws) throw new \RuntimeException('rights table locked');
            return \Who::$name !== null && \Who::$rights !== null ? [strtolower(\Who::$name) => \Who::$rights] : [];
        }
        public static $groups = [7 => 'north', 8 => 'south', 9 => 'east'];
        public static function getGroupNames($u = false, $g = null) { return $g === null ? self::$groups : (self::$groups[$g] ?? false); }
        public static function getRecordIdField() { return 'record_id'; }
    }
    class Project {
        public static $codes = '', $isLongitudinal = false, $eventInfoAll = [], $eventsFormsAll = [], $repeats = [];
        public $project, $longitudinal, $eventInfo, $eventsForms;
        public function __construct($pid) {
            $this->project = ['missing_data_codes' => self::$codes]; $this->longitudinal = self::$isLongitudinal;
            $this->eventInfo = self::$eventInfoAll; $this->eventsForms = self::$eventsFormsAll;
        }
        public function getRepeatingFormsEvents() { return self::$repeats; }
        public function getUniqueEventNames() { $o = []; foreach (self::$eventInfoAll as $id => $r) $o[$id] = $r['unique_event_name']; return $o; }
    }
    $ROOT = getenv('UV_ROOT') ?: dirname(__DIR__);
    require_once $ROOT . '/UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';
    require_once __DIR__ . '/support/ArrayScanStore.php';

    const PID = 900;
    function fld($form, $ann = '', $validation = '', $type = 'text', $label = '') {
        return ['field_type' => $type, 'form_name' => $form, 'field_annotation' => $ann, 'field_label' => $label,
                'text_validation_type_or_show_slider_number' => $validation];
    }
    /** $events: id => [name, arm, [forms], repeats ('WHOLE' | [forms])], in REDCap's order. */
    function shape(array $events, $codes = '') {
        \Project::$isLongitudinal = count($events) > 1; \Project::$codes = $codes;
        \Project::$eventInfoAll = \Project::$eventsFormsAll = \Project::$repeats = []; \REDCap::$mappings = [];
        foreach ($events as $id => $e) {
            \Project::$eventInfoAll[$id] = ['unique_event_name' => $e[0], 'arm_num' => $e[1]];
            \Project::$eventsFormsAll[$id] = $e[2];
            if (!empty($e[3])) \Project::$repeats[$id] = $e[3] === 'WHOLE' ? 'WHOLE' : array_fill_keys($e[3], '');
            foreach ($e[2] as $f) \REDCap::$mappings[] = ['event_id' => $id, 'form' => $f, 'unique_event_name' => $e[0]];
        }
    }
    function person($name, $admin, $design, $rights, $throws = false) {
        \Who::$name = $name; \Who::$admin = $admin; \Who::$design = $design; \Who::$rights = $rights; \Who::$throws = $throws;
    }
    function module(array $dict, array $data, array $settings = []) {
        $m = new \INSPIRE\UniversalValidator\UniversalValidator();
        $m->projectSettings = $settings + ['log-values' => 'raw', 'enable-event-instance-refs' => true];
        $m->projectIdReturn = PID;
        \REDCap::$dictionary = $dict; \REDCap::$data = $data; \REDCap::$reads = 0; \REDCap::$calls = [];
        return $m;
    }
    /** ['html' => the page source, 'cfg' => its configuration]. */
    function pageOf($m, $ctx, $rec, $form, $evt, $inst = 1) {
        ob_start();
        if ($ctx === 'survey') $m->redcap_survey_page_top(PID, $rec, $form, $evt, null, 'hash', null, $inst);
        else $m->redcap_data_entry_form_top(PID, $rec, $form, $evt, null, $inst);
        $html = ob_get_clean();
        preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm);
        return ['html' => $html, 'cfg' => json_decode($mm[1] ?? 'null', true)];
    }
    function ruleOn($cfg, $f) {
        foreach ($cfg['rules'] ?? [] as $r) if (in_array($f, $r['fields'] ?? [], true)) return $r;
        return null;
    }
    /** delta findings of the log: "event|instance|field" => [finding, ...], and the rule problems. */
    function logged($m) {
        $out = ['found' => [], 'problems' => []];
        foreach ($m->logCalls as $c) {
            if ($c[0] === 'invalid-id-saved' && ($c[1]['type'] ?? '') === 'delta') $out['found'][$c[1]['event_id'] . '|' . $c[1]['instance'] . '|' . $c[1]['field']][] = $c[1];
            elseif ($c[0] === 'uvalidate-unconfigurable' || $c[0] === 'uvalidate-audit-error') $out['problems'][] = $c[1];
        }
        return $out;
    }
}
