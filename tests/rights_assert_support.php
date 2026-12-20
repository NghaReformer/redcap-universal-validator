<?php
/**
 * rights_assert_support.php - the stub REDCap the rights_assert_*_php.php files
 * share: people with rights of either code generation, Data Access Groups,
 * events, repeating forms, surveys, and a runner for the browser engine.
 * Test support only.
 */
namespace ExternalModules {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

    class AbstractExternalModule
    {
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        public $PREFIX = 'universal_validator';
        public $logCalls = []; public $subSettings = []; public $projectSettings = [];
        public $systemSettings = []; public $projectIdReturn = null;
        public $queries = [];
        public function getSubSettings($k, $pid = null) { return isset($this->subSettings[$k]) ? $this->subSettings[$k] : []; }
        public function getProjectSetting($k, $pid = null)
        {
            $e = ($pid !== null && $pid !== '') ? $pid : $this->projectIdReturn;
            if (!$e) return null;
            return isset($this->projectSettings[$k]) ? $this->projectSettings[$k] : null;
        }
        public function getSystemSetting($k) { return $k === 'log-hmac-key' ? str_repeat('a', 64) : (isset($this->systemSettings[$k]) ? $this->systemSettings[$k] : null); }
        public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
        public function getProjectId() { return $this->projectIdReturn; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return count($this->logCalls); }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
        public function query($sql, $params = []) { $this->queries[] = [$sql, $params]; return []; }
        public function getUser()
        {
            $u = isset($GLOBALS['RA_USER']) ? $GLOBALS['RA_USER'] : null;
            return $u === null ? null : new TestUser($u);
        }
    }

    class TestUser
    {
        private $n;
        public function __construct($n) { $this->n = $n; }
        public function getUsername() { return $this->n; }
        public function isSuperUser() { return in_array($this->n, \REDCap::$admins, true); }
        public function hasDesignRights($pid = null) { return $this->isSuperUser() || in_array($this->n, \REDCap::$designers, true); }
        public function getRights($pid = null)
        {
            if (\REDCap::$rightsThrows) throw new \RuntimeException('simulated rights failure');
            $r = isset(\REDCap::$rights[$this->n]) ? \REDCap::$rights[$this->n] : null;
            return raw_rights(($r !== null && \REDCap::$rightsByPid) ? [$pid => $r] : $r);
        }
    }
}

namespace {
    class REDCap
    {
        public static $data = []; public static $dictionary = []; public static $rights = [];
        public static $admins = []; public static $designers = [];
        public static $rightsThrows = false; public static $rightsByPid = false;
        public static $repeats = []; public static $eventMappings = null;
        public static $reads = 0; public static $readParams = []; public static $mode = 'ok';
        public static $events = [351 => 'enrol_arm_1'];
        public static $confine = null;  // group name REDCap confines reads to
        public static $recordGroup = null;  // group name of a record whose rows name none (ra_mod: the person's own)
        public static function getRepeatingFormsEvents($pid = null) { return self::$repeats; }
        public static function getInstrumentEventMappings($pid = null) { return self::$eventMappings; }
        public static function isLongitudinal() { return count(self::$events) > 1; }
        public static function getEventNames($unique = false, $append = false, $id = null) { return $id === null ? self::$events : (self::$events[$id] ?? null); }
        public static function getUserRights($u = null) { if (self::$rightsThrows) throw new \RuntimeException('simulated rights failure'); return self::$rights; }
        public static function getGroupNames($unique = false, $g = null) { $a = [7 => 'north', 8 => 'south']; return $g === null ? $a : ($a[$g] ?? ''); }
        public static function getRecordIdField() { return 'record_id'; }
        public static function getDataDictionary($pid, $f = 'array') { return self::$dictionary; }
        public static function getData($p)
        {
            self::$reads++; self::$readParams[] = $p;
            if (self::$mode === 'throw') throw new \RuntimeException('simulated getData failure');
            $data = self::$data;
            if (self::$recordGroup !== null) foreach ($data as &$rec) foreach ($rec as $e => &$row) {
                if ($e !== 'repeat_instances' && is_array($row)) $row += ['redcap_data_access_group' => self::$recordGroup];
            }
            unset($rec, $row);
            if (!empty($p['records'])) {
                $want = array_map('strval', $p['records']);
                $data = array_filter($data, function ($k) use ($want) { return in_array((string) $k, $want, true); }, ARRAY_FILTER_USE_KEY);
            }
            if (self::$confine !== null) {
                $data = array_filter($data, function ($n) {
                    foreach ($n as $k => $r) if ($k !== 'repeat_instances' && isset($r['redcap_data_access_group'])) return $r['redcap_data_access_group'] === self::$confine;
                    return false;
                });
            }
            if (!empty($p['events'])) {
                $ev = array_fill_keys((array) $p['events'], true);
                foreach ($data as &$rec) {
                    foreach ($rec as $e => $row) if ($e !== 'repeat_instances' && !isset($ev[$e])) unset($rec[$e]);
                    if (isset($rec['repeat_instances'])) $rec['repeat_instances'] = array_intersect_key($rec['repeat_instances'], $ev);
                }
                unset($rec);
            }
            if (!empty($p['fields'])) {
                $keep = array_fill_keys($p['fields'], true) + ['redcap_data_access_group' => true];
                foreach ($data as &$rec) foreach ($rec as $e => &$row) {
                    if ($e !== 'repeat_instances') { $row = array_intersect_key($row, $keep); continue; }
                    foreach ($row as &$forms) foreach ($forms as &$insts) foreach ($insts as &$vals) $vals = array_intersect_key($vals, $keep);
                    unset($forms, $insts, $vals);
                }
                unset($rec, $row);
            }
            return $data;
        }
    }
    class Project
    {
        public static $codes = ''; public static $sforms = []; public static $ssurveys = [];
        public $project; public $forms = []; public $surveys = [];
        public function __construct($pid = null) { $this->project = ['missing_data_codes' => self::$codes]; $this->forms = self::$sforms; $this->surveys = self::$ssurveys; }
    }
    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';
    require_once __DIR__ . '/support/raw_rights.php';

    use INSPIRE\UniversalValidator\UniversalValidator;

    const RA_PID = 700;
    $GLOBALS['ra_n'] = 0; $GLOBALS['ra_fail'] = 0; $GLOBALS['ra_rows'] = [];

    /** One check, kept as a row of matrix.csv (case, person, surface, expected, actual, result, evidence). */
    function ra_check($case, $person, $surface, $want, $got, $evidence = '')
    {
        $GLOBALS['ra_n']++;
        $t = function ($v) { return is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); };
        $ok = $want === $got;
        if (!$ok) { $GLOBALS['ra_fail']++; fwrite(STDERR, "FAIL [$person/$surface] $case: want " . $t($want) . ', got ' . $t($got) . "\n"); }
        $GLOBALS['ra_rows'][] = [$case, $person, $surface, $t($want), $t($got), $ok ? 'pass' : 'fail', $evidence !== '' ? $evidence : basename($_SERVER['argv'][0])];
        return $ok;
    }
    function ra_done($name)
    {
        if (getenv('RA_MATRIX')) {
            $f = fopen(getenv('RA_MATRIX'), 'a');
            foreach ($GLOBALS['ra_rows'] as $r) fputcsv($f, $r, ',', '"', '');
            fclose($f);
        }
        echo "$name: {$GLOBALS['ra_n']} checks, {$GLOBALS['ra_fail']} failure(s)\n";
        exit($GLOBALS['ra_fail'] ? 1 : 0);
    }
    /** field => [form, annotation, validation, type, choices, extra] */
    function ra_dict(array $spec, $first = 'enrol')
    {
        $d = [];
        foreach (['record_id' => [$first]] + $spec as $f => $s) {
            $d[$f] = ['field_name' => $f, 'field_type' => $s[3] ?? 'text', 'form_name' => $s[0], 'field_annotation' => $s[1] ?? '', 'field_label' => 'Label ' . $f,
                'text_validation_type_or_show_slider_number' => $s[2] ?? '', 'identifier' => '', 'branching_logic' => '',
                'select_choices_or_calculations' => $s[4] ?? '', 'section_header' => ''] ;
            foreach ($s[5] ?? [] as $k => $v) $d[$f][$k] = $v;
        }
        return $d;
    }
    /** A module for one person. $rights: null = no row. */
    function ra_mod(array $dict, array $data, $user, $rights = null, array $settings = [])
    {
        $GLOBALS['RA_USER'] = $user;
        $m = new UniversalValidator();
        $m->projectSettings = $settings + ['log-values' => 'raw'];
        $m->projectIdReturn = RA_PID;
        REDCap::$dictionary = $dict; REDCap::$data = $data;
        REDCap::$rights = $rights === null ? [] : [$user => $rights];
        // A person in a group works on records of that group: REDCap opens no other, and the page of one has no rule.
        REDCap::$recordGroup = empty($rights['group_id']) ? null : REDCap::getGroupNames(true, $rights['group_id']);
        REDCap::$reads = 0; REDCap::$readParams = []; REDCap::$mode = 'ok';
        return $m;
    }
    /** A person's rights row. $forms: form => level. */
    function ra_person(array $forms, $group = null, array $more = [])
    {
        return $more + ['forms' => $forms, 'group_id' => $group, 'expiration' => '', 'role_id' => null,
            'record_create' => '1', 'record_rename' => '0', 'record_delete' => '0', 'data_export_tool' => '1', 'lock_record' => '0', 'design' => '0'];
    }
    function ra_page($m, $form, $rec = '1', $ctx = 'form', $evt = 351, $inst = 1, $group = null)
    {
        ob_start();
        if ($ctx === 'survey') $m->redcap_survey_page_top(RA_PID, $rec, $form, $evt, $group, 'hash', 1, $inst);
        else $m->redcap_data_entry_form_top(RA_PID, $rec, $form, $evt, $group, $inst);
        $html = ob_get_clean();
        preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm);
        return ['html' => $html, 'raw' => $mm[1] ?? '', 'cfg' => json_decode($mm[1] ?? 'null', true)];
    }
    function ra_rule($p, $field, $type = 'constraint')
    {
        foreach (($p['cfg']['rules'] ?? []) as $r) if (in_array($field, $r['fields'] ?? [], true) && ($r['type'] ?? 'single') === $type) return $r;
        return null;
    }
    function ra_logs($m, $type) { return array_values(array_map(function ($c) { return $c[1]; }, array_filter($m->logCalls, function ($c) use ($type) { return $c[0] === $type; }))); }
    /** A save: [invalid entries, unconfigurable entries, every entry]. */
    function ra_save($m, $form, $rec = '1', $evt = 351, $inst = 1, $survey = null, $group = null)
    {
        $m->logCalls = [];
        $m->redcap_save_record(RA_PID, $rec, $form, $evt, $group, $survey, $survey === null ? null : 1, $inst);
        return [ra_logs($m, 'invalid-id-saved'), ra_logs($m, 'uvalidate-unconfigurable'), $m->logCalls];
    }
    function ra_fields(array $entries) { $o = array_map(function ($e) { return (string) ($e['field'] ?? $e['fields'] ?? '?'); }, $entries); sort($o); return $o; }
    /** One browser job for ra_doms(); a page that was sent no configuration checks nothing. An element is [name, value, type, tag, checked, readOnly]. */
    function ra_job(?array $config, array $elements, array $steps = [], $confirm = false, ?array $watch = null)
    {
        $els = [];
        foreach ($elements as $e) {
            $els[] = ['name' => $e[0], 'value' => $e[1], 'type' => $e[2] ?? 'text', 'tag' => $e[3] ?? 'input', 'checked' => $e[4] ?? false, 'readOnly' => $e[5] ?? false];
        }
        return ['config' => $config ?? ['rules' => []], 'elements' => $els, 'steps' => $steps, 'confirm' => $confirm] + ($watch !== null ? ['watch' => $watch] : []);
    }
    /** The browser on many pages, one process: the answers in the order and under the keys of $jobs. */
    function ra_doms(array $jobs)
    {
        $file = tempnam(sys_get_temp_dir(), 'ra');
        file_put_contents($file, json_encode(['jobs' => array_values($jobs)]));
        $out = shell_exec('node ' . escapeshellarg(__DIR__ . '/rights_assert_dom.cjs') . ' ' . escapeshellarg($file) . ' 2>&1');
        unlink($file);
        $j = json_decode(trim((string) $out), true);
        if (!is_array($j) || count($j) !== count($jobs)) { fwrite(STDERR, "dom runner failed: " . substr((string) $out, 0, 2000) . "\n"); exit(2); }
        return array_combine(array_keys($jobs), $j);
    }
    function ra_dom(?array $config, array $elements, array $steps = [], $confirm = false, ?array $watch = null)
    {
        return ra_doms([ra_job($config, $elements, $steps, $confirm, $watch)])[0];
    }
    function ra_text($html) { return $html === null ? null : trim(html_entity_decode(preg_replace('/\s+/', ' ', strip_tags($html)), ENT_QUOTES, 'UTF-8')); }
}
