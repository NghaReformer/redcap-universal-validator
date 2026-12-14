<?php
/* Copy of rights_window_mock.php of the @UVWINDOW session (worktree test-tag-window-5234fd), the folder of the module changed. */
/**
 * A REDCap that honours what it is asked: getData() by record, event and field,
 * events and repeating forms, a person with or without administrator and design
 * rights, rights in each shape REDCap and the framework give them, a log.
 * Used by tests/rights_window_php.php and tests/rights_window_pages_php.php.
 */
namespace ExternalModules {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

    class AbstractExternalModule {
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        public $logCalls = [];
        public $subSettings = [];
        public $projectSettings = [];
        public $systemSettings = [];
        public $projectIdReturn = null;
        public function getSubSettings($k, $pid = null) { return $this->subSettings; }
        public function getProjectSetting($k, $pid = null) { return $this->projectSettings[$k] ?? null; }
        public function getSystemSetting($k) { return $this->systemSettings[$k] ?? null; }
        public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
        public function getProjectId() { return $this->projectIdReturn; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return count($this->logCalls); }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
        public function getUser() {
            if (!empty($GLOBALS['W_USER_THROWS'])) throw new \RuntimeException('no user');
            return isset($GLOBALS['W_USER']) ? $GLOBALS['W_USER'] : null;
        }
    }
    class WUser {
        public $name; public $admin; public $design; public $rights;
        public function __construct($name, $admin, $design, $rights) { $this->name = $name; $this->admin = $admin; $this->design = $design; $this->rights = $rights; }
        public function getUsername() { return $this->name; }
        public function isSuperUser() { return $this->admin; }
        public function hasDesignRights() { return $this->admin || $this->design; }
        public function getRights($pid = null) {
            if ($this->rights === 'throws') throw new \RuntimeException('rights cannot be read');
            return \raw_rights($this->rights);
        }
    }
}

namespace {
    class Project {
        public static $codes = '';
        public static $events = [];      // event id => unique name
        public static $eventForms = [];  // event id => forms
        public static $repeats = [];     // event id => 'WHOLE' or [form => label]
        public static $surveyRows = [];  // form => survey row
        public $project; public $project_id; public $longitudinal; public $eventInfo = []; public $eventsForms;
        public $forms = []; public $surveys = [];
        public function __construct($pid) {
            $this->project_id = $pid;
            $this->project = ['missing_data_codes' => self::$codes];
            $this->longitudinal = count(self::$events) > 1;
            foreach (self::$events as $id => $n) $this->eventInfo[$id] = ['unique_event_name' => $n, 'arm_num' => 1, 'arm_id' => 1, 'name' => $n];
            $this->eventsForms = self::$eventForms;
            foreach (self::$surveyRows as $f => $s) { $this->forms[$f] = ['survey_id' => $s['survey_id']]; $this->surveys[$s['survey_id']] = $s; }
        }
        public function getRepeatingFormsEvents() { return self::$repeats; }
        public function getUniqueEventNames() { return self::$events; }
    }

    class REDCap {
        public static $data = [];
        public static $dictionary = [];
        public static $userRights = [];
        public static $reads = [];
        public static $throws = false;
        public static function getData($p) {
            self::$reads[] = $p;
            if (self::$throws) throw new \RuntimeException('read failed');
            $out = [];
            $want = isset($p['records']) ? array_map('strval', (array) $p['records']) : null;
            $fields = isset($p['fields']) ? array_fill_keys((array) $p['fields'], true) : null;
            $events = isset($p['events']) ? array_fill_keys(array_map('strval', (array) $p['events']), true) : null;
            foreach (self::$data as $rec => $node) {
                if ($want !== null && !in_array((string) $rec, $want, true)) continue;
                $o = [];
                foreach ($node as $ev => $row) {
                    if ($ev === 'repeat_instances') {
                        foreach ($row as $e => $byForm) {
                            if ($events !== null && !isset($events[(string) $e])) continue;
                            foreach ($byForm as $form => $insts) foreach ($insts as $i => $r) {
                                $o['repeat_instances'][$e][$form][$i] = $fields === null ? $r : array_intersect_key($r, $fields);
                            }
                        }
                        continue;
                    }
                    if ($events !== null && !isset($events[(string) $ev])) continue;
                    $o[$ev] = $fields === null ? $row : array_intersect_key($row, $fields + ['redcap_data_access_group' => true]);
                }
                if ($o) $out[$rec] = $o;
            }
            return $out;
        }
        public static function getDataDictionary($pid, $f = 'array') { if (!$pid) throw new \RuntimeException('needs pid'); return self::$dictionary; }
        public static function getUserRights($u = null) { return self::$userRights; }
        public static function getGroupNames($u = false, $g = null) {
            $all = [7 => 'north', 8 => 'south'];
            return $g === null ? $all : ($all[$g] ?? false);
        }
        public static function getRecordIdField() { return array_key_first(self::$dictionary); }
        public static function getEventNames($unique = false, $arm = false, $id = null) { return $id === null ? \Project::$events : (\Project::$events[$id] ?? false); }
        public static function getInstrumentEventMappings($pid = null) {
            $o = [];
            foreach (\Project::$eventForms as $id => $forms) foreach ($forms as $f) $o[] = ['arm_num' => 1, 'unique_event_name' => \Project::$events[$id], 'form' => $f];
            return $o;
        }
        public static function isLongitudinal() { return count(\Project::$events) > 1; }
    }

    require_once __DIR__ . '/support/raw_rights.php';
    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';
    require_once __DIR__ . '/support/ArrayScanStore.php';

    /** REDCap's log for ValueStamps: rows [id, pk, event_id, ts, data_values]. */
    final class WLog implements \INSPIRE\UniversalValidator\Scan\ScanDb
    {
        public $rows = []; public $reads = 0; public $fails = false;
        public function select($sql, array $params = [])
        {
            if ($this->fails) throw new \RuntimeException('log read failed');
            if (strpos($sql, 'FROM redcap_projects') !== false) return [['redcap_log_event4']];
            if (strpos($sql, 'information_schema') !== false) return [];
            if (strpos($sql, 'redcap_log_event') === false) return [];
            $this->reads++;
            $pks = array_slice($params, 1);
            $before = PHP_INT_MAX;
            if (strpos($sql, 'log_event_id < ?') !== false) $before = (int) array_pop($pks);
            $out = [];
            foreach ($this->rows as $r) if (in_array((string) $r[1], array_map('strval', $pks), true) && $r[0] < $before) $out[] = [(string) $r[0], $r[3], (string) $r[2], $r[4], (string) $r[1]];
            usort($out, function ($a, $b) { return (int) $b[0] - (int) $a[0]; });
            return array_slice($out, 0, 500);
        }
        public function exec($sql, array $params = []) {}
        public function execNoCount($sql, array $params = []) {}
        public function affected() { return 0; }
        public function begin() {} public function commit() {} public function rollback() {}
    }

    function w_set($m, $prop, $value) {
        $rp = new \ReflectionProperty(\INSPIRE\UniversalValidator\UniversalValidator::class, $prop);
        $rp->setAccessible(true);
        $rp->setValue($m, $value);
    }
    function w_call($m, $fn, ...$a) { $r = new \ReflectionMethod($m, $fn); $r->setAccessible(true); return $r->invoke($m, ...$a); }

    /** One dictionary row. */
    function wf($form, $validation = '', $ann = '', $type = 'text', array $more = []) {
        return $more + ['field_type' => $type, 'form_name' => $form, 'field_annotation' => $ann, 'field_label' => '',
                        'text_validation_type_or_show_slider_number' => $validation];
    }

    /** The module as $user, with the clock pinned and $log as REDCap's log. */
    function w_module($user, $clock = null, $log = null, array $settings = []) {
        $GLOBALS['W_USER'] = $user;
        $m = new \INSPIRE\UniversalValidator\UniversalValidator();
        $m->projectSettings = $settings + ['log-values' => 'raw'];
        $m->projectIdReturn = 173;
        if ($clock !== null) w_set($m, 'clockOverride', $clock);
        if ($log !== null) w_set($m, 'valueStampsOverride', \INSPIRE\UniversalValidator\ValueStamps::forProject($log, 173,
            new \DateTimeZone(date_default_timezone_get()), new \DateTimeZone(date_default_timezone_get())));
        return $m;
    }
    function w_page($m, $ctx, $rec, $form, $event, $instance = 1, $group = null) {
        ob_start();
        if ($ctx === 'survey') $m->redcap_survey_page_top(173, $rec, $form, $event, $group, 'hash', null, $instance);
        else $m->redcap_data_entry_form_top(173, $rec, $form, $event, $group, $instance);
        $html = ob_get_clean();
        preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm);
        return ['html' => $html, 'cfg' => json_decode($mm[1] ?? 'null', true), 'json' => $mm[1] ?? ''];
    }
    function w_rule($p, $f) {
        foreach ($p['cfg']['rules'] ?? [] as $r) if (in_array($f, $r['fields'] ?? [], true)) return $r;
        return null;
    }
    function w_findings($m, $type = 'invalid-id-saved') {
        return array_values(array_map(function ($c) { return $c[1]; }, array_filter($m->logCalls, function ($c) use ($type) { return $c[0] === $type; })));
    }
}
