<?php
/**
 * Runs the real module (UniversalValidator.php) over a list of cases and prints
 * what each hook gave. argv: cases.json out.json. A case:
 *   dict {field: {form, type, validation, ann, choices, label, identifier}}, data {record: node}, rights (row|null|"throws"),
 *   user (string|null|"throws"), admin, design, settings, system, do: [ {page|survey|save|ajax|scan ...} ],
 *   repeats, mappings, locked, lockedRecords, arms, completed, codes, events, get
 */
namespace ExternalModules {
    if (PHP_SAPI !== 'cli') {
        // A test or a tool, never a page: answer a web request with 404 and stop.
        http_response_code(404);
        exit;
    }
    class AbstractExternalModule {
        public $PREFIX = 'universal_validator';
        public $logCalls = []; public $projectSettings = []; public $systemSettings = []; public $sub = [];
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        public function getSubSettings($k, $pid = null) { return $this->sub; }
        public function getProjectSetting($k, $pid = null) { return $this->projectSettings[$k] ?? null; }
        public function getSystemSetting($k) { return $this->systemSettings[$k] ?? null; }
        public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
        public function getProjectId() { return 149; }
        public function getUrl($p) { return '/mod/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return count($this->logCalls); }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
        public function query($sql, $params = []) {
            \REDCap::$queries++;
            $S = \REDCap::$spec;
            if (strpos($sql, 'FROM redcap_locking_data') !== false) return in_array(implode('|', array_slice($params, 1)), $S['locked'] ?? [], true) ? [[1]] : [];
            if (strpos($sql, 'FROM redcap_locking_records') !== false) {
                if (strpos($sql, 'redcap_events_metadata') !== false) {
                    $arm = ($S['arms'] ?? [])[(string) $params[2]] ?? 1;
                    return in_array($params[1] . '@' . $arm, $S['lockedRecords'] ?? [], true) ? [[1]] : [];
                }
                return [];
            }
            if (strpos($sql, 'FROM redcap_surveys s') !== false && strpos($sql, 'completion_time IS NOT NULL') !== false)
                return in_array(implode('|', array_slice($params, 1)), $S['completed'] ?? [], true) ? [[1]] : [];
            return [];
        }
        public function getUser() {
            $S = \REDCap::$spec;
            $u = $S['user'] ?? null;
            if ($u === 'throws') throw new \Exception('A username was not specified and could not be automatically detected.');
            return $u === null ? null : new TestUser($u);
        }
    }
    class TestUser {
        private $n;
        public function __construct($n) { $this->n = $n; }
        public function getUsername() { return $this->n; }
        public function hasDesignRights() { return !empty(\REDCap::$spec['admin']) || !empty(\REDCap::$spec['design']); }
        public function isSuperUser() { return !empty(\REDCap::$spec['admin']); }
        public function getRights($pid = null) {
            $r = \REDCap::$spec['rights'] ?? null;
            if ($r === 'throws') throw new \Exception('rights cannot be read');
            return getenv('OLDSHAPE') ? $r : \raw_row($r);
        }
    }
}
namespace {
    error_reporting(E_ALL);
    /** The framework's User::getRights() gives REDCap's raw row: levels as text "[visit,130][enrol,128]" (seen on 17.0.6, 2026-12-13). */
    function raw_row($row) {
        if (!is_array($row)) return $row;
        foreach (['forms' => 'data_entry', 'forms_export' => 'data_export_instruments'] as $list => $col) {
            if (!isset($row[$list]) || !is_array($row[$list])) continue;
            $t = ''; foreach ($row[$list] as $f => $l) $t .= '[' . $f . ',' . (is_scalar($l) ? $l : '') . ']';
            unset($row[$list]); $row[$col] = $t;
        }
        foreach ($row as $k => $v) if (is_int($k) && is_array($v)) $row[$k] = raw_row($v);
        return $row;
    }
    class REDCap {
        public static $spec = []; public static $data = []; public static $dictionary = []; public static $saves = []; public static $queries = 0; public static $gets = 0;
        public static function getRepeatingFormsEvents($pid = null) { return self::$spec['repeats'] ?? []; }
        public static function getInstrumentEventMappings($pid = null) { return self::$spec['mappings'] ?? null; }
        public static function getEventNames($unique = false, $assoc = false, $id = null) {
            $e = self::$spec['events'] ?? ['351' => 'event_1_arm_1'];
            return $id === null ? $e : ($e[(string) $id] ?? false);
        }
        public static function isLongitudinal() { return count(self::$spec['events'] ?? [1]) > 1; }
        public static function getGroupNames($u = false, $g = null) { $n = [7 => 'north', 8 => 'south']; return $g === null ? $n : ($n[$g] ?? ''); }
        public static function getRecordIdField() { return 'record_id'; }
        public static function getUserRights($u = null) {
            $r = self::$spec['rights'] ?? null; $n = self::$spec['user'] ?? null; if (isset($r[149]['forms'])) $r = $r[149];
            // REDCap::getUserRights() has the lists, keyed by the name in lower case, the role's rights already applied
            if (!getenv('OLDSHAPE') && is_array($r) && is_string($n) && isset($r['forms'])) return [strtolower($n) => $r];
            if ((self::$spec['rightsStatic'] ?? null) !== null) return self::$spec['rightsStatic'];
            return [];
        }
        public static function getDataDictionary($pid, $f = 'array') { return self::$dictionary; }
        public static function getData($p) {
            self::$gets++;
            $data = self::$data;
            if (isset($p['records'])) $data = array_intersect_key($data, array_fill_keys(array_map('strval', $p['records']), true));
            if (!empty($p['events'])) {
                $keep = array_fill_keys(array_map('strval', $p['events']), true);
                foreach ($data as $r => $node) foreach ($node as $e => $row) {
                    if ($e === 'repeat_instances') { $data[$r][$e] = array_intersect_key($row, $keep); if (!$data[$r][$e]) unset($data[$r][$e]); }
                    elseif (!isset($keep[(string) $e])) unset($data[$r][$e]);
                }
            }
            if (!empty($p['fields'])) {
                // a form nobody opened reads "0" (Incomplete), unless the read asks for a blank
                foreach ($p['fields'] as $f) if (substr((string) $f, -9) === '_complete' && empty($p['returnBlankForGrayFormStatus'])) {
                    foreach ($data as $r => $node) foreach ($node as $e => $row) if ($e !== 'repeat_instances' && !isset($row[$f])) $data[$r][$e][$f] = '0';
                }
                $keep = array_fill_keys($p['fields'], true);
                foreach ($data as $r => $node) foreach ($node as $e => $row) {
                    if ($e === 'repeat_instances') { foreach ($row as $ev => $forms) foreach ($forms as $fm => $insts) foreach ($insts as $i => $v) $data[$r][$e][$ev][$fm][$i] = array_intersect_key($v, $keep); }
                    else $data[$r][$e] = array_intersect_key($row, $keep);
                }
            }
            return $data;
        }
        public static function saveData($pid, $format = 'array', $data = [], $overwrite = 'normal') {
            self::$saves[] = $data;
            $err = self::$spec['saveErrors'] ?? [];
            if ($err) return ['errors' => $err, 'warnings' => [], 'ids' => [], 'item_count' => 0];
            foreach ($data as $rec => $nodes) foreach ($nodes as $evt => $row) {
                if ($evt === 'repeat_instances') { foreach ($row as $e => $forms) foreach ($forms as $fm => $insts) foreach ($insts as $i => $vals) foreach ($vals as $f => $v) self::$data[$rec][$evt][$e][$fm][$i][$f] = $v; }
                else foreach ($row as $f => $v) self::$data[$rec][$evt][$f] = $v;
            }
            return ['errors' => [], 'warnings' => [], 'ids' => array_keys($data), 'item_count' => 1];
        }
    }
    class Project {
        public $project; public $longitudinal; public $eventsForms = null; public $surveys = []; public $forms = [];
        public function __construct($pid) {
            $this->project = ['missing_data_codes' => REDCap::$spec['codes'] ?? ''] + (REDCap::$spec['projectRow'] ?? []);
            $this->longitudinal = count(REDCap::$spec['events'] ?? [1]) > 1;
            $this->eventsForms = REDCap::$spec['eventsForms'] ?? null;
            $this->surveys = REDCap::$spec['surveysMeta'] ?? []; $this->forms = REDCap::$spec['formsMeta'] ?? [];
        }
        public function getUniqueEventNames() { return REDCap::$spec['events'] ?? ['351' => 'event_1_arm_1']; }
        public function getUniqueGroupNames() { return [7 => 'north', 8 => 'south']; }
        public function getRepeatingFormsEvents() { return REDCap::$spec['repeats'] ?? []; }
    }
    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';
    use INSPIRE\UniversalValidator\GrowthReference;

    $cases = json_decode(file_get_contents($argv[1]), true);
    $out = [];
    foreach ($cases as $name => $S) {
        GrowthReference::reset();
        REDCap::$spec = $S;
        $dd = [];
        foreach ($S['dict'] as $f => $m) {
            $dd[$f] = ['field_name' => $f, 'form_name' => $m['form'], 'field_type' => $m['type'] ?? 'text', 'field_label' => $m['label'] ?? $f,
                'select_choices_or_calculations' => $m['choices'] ?? '', 'text_validation_type_or_show_slider_number' => $m['validation'] ?? '',
                'field_annotation' => $m['ann'] ?? '', 'identifier' => $m['identifier'] ?? '', 'branching_logic' => $m['branching'] ?? '',
                'section_header' => $m['section'] ?? '', 'text_validation_min' => '', 'text_validation_max' => '', 'required_field' => '', 'matrix_group_name' => ''];
        }
        REDCap::$dictionary = $dd;
        REDCap::$data = $S['data'] ?? [];
        $_GET = $S['get'] ?? [];
        $mk = function () use ($S) {
            $m = new \INSPIRE\UniversalValidator\UniversalValidator();
            $m->projectSettings = ($S['settings'] ?? []) + ['log-values' => 'raw'];
            $m->systemSettings = $S['system'] ?? [];
            return $m;
        };
        $res = [];
        foreach ($S['do'] as $d) {
            $m = $mk(); REDCap::$saves = []; REDCap::$queries = 0; REDCap::$gets = 0;
            $rec = array_key_exists('record', $d) ? $d['record'] : '1';
            $evt = $d['event'] ?? 351; $inst = $d['instance'] ?? 1; $form = $d['form'] ?? 'visit'; $grp = $d['group'] ?? null;
            $t = microtime(true); $r = [];
            ob_start();
            try {
                if ($d['op'] === 'page') $m->redcap_data_entry_form_top(149, $rec, $form, $evt, $grp, $inst);
                elseif ($d['op'] === 'survey') $m->redcap_survey_page_top(149, $rec, $form, $evt, $grp, 'HASH', 1, $inst);
                elseif ($d['op'] === 'save') $m->redcap_save_record(149, $rec, $form, $evt, $grp, $d['hash'] ?? null, null, $inst);
                elseif ($d['op'] === 'ajax') $r['answer'] = $m->redcap_module_ajax($d['action'], $d['payload'], 149, $rec, $form, $evt, $inst, $d['hash'] ?? null, null, null, '', '', $S['user'] ?? null, $grp);
                elseif ($d['op'] === 'scan') $r['scan'] = $m->scanProject(149);
            } catch (\Throwable $e) { $r['threw'] = get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine(); }
            $html = ob_get_clean();
            $r += ['ms' => round((microtime(true) - $t) * 1000, 2), 'html' => $html, 'logs' => $m->logCalls, 'saves' => REDCap::$saves,
                   'queries' => REDCap::$queries, 'gets' => REDCap::$gets];
            if (preg_match('~id="inspire-validator-config">(.*?)</script>~s', $html, $mm)) $r['config'] = json_decode($mm[1], true);
            if (!empty($d['noHtml'])) unset($r['html']);
            $r['data'] = REDCap::$data[$rec] ?? null;
            $res[] = $r;
        }
        $out[$name] = $res;
    }
    file_put_contents($argv[2], json_encode($out, JSON_INVALID_UTF8_SUBSTITUTE));
}
