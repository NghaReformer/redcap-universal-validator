<?php
/**
 * rights_justify_perf.php: what @UVJUSTIFY costs the server on a form with
 * many justified fields: page load, save and scan, with REDCap's log from a mock.
 *
 *   php tests/rights_justify_perf.php [out.csv]
 *
 * Each field has @UVRANGE and @UVJUSTIFY with a reason of its own, every value broken, every
 * reason filled; "with" and "without" differ only in the @UVJUSTIFY tags.
 */
namespace ExternalModules {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    class AbstractExternalModule {
        public $logCalls = [];
        public $systemSettings = [];
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        public function getSubSettings($k, $pid = null) { return []; }
        public function getProjectSetting($k, $pid = null) { return null; }
        public function getSystemSetting($k) { return $this->systemSettings[$k] ?? null; }
        public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
        public function getProjectId() { return 149; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return 1; }
        public function getUser() { return null; }
    }
}
namespace {
    class REDCap {
        public static $dict = [], $data = [], $reads = 0;
        public static function getInstrumentEventMappings($pid = null) { return null; }
        public static function getData($p) { self::$reads++; return self::$data; }
        public static function getDataDictionary($pid, $f = 'array') { return self::$dict; }
        public static function getUserRights($pid = null, $user = null) { return []; }
        public static function getGroupNames($u = false, $g = null) { return ''; }
        public static function getRecordIdField() { return 'record_id'; }
    }
    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';
    require_once __DIR__ . '/writeonce_fake_log.php';
    use INSPIRE\UniversalValidator\UniversalValidator;
    use INSPIRE\UniversalValidator\ValueHistory;
    $csv = isset($argv[1]) ? fopen($argv[1], 'w') : null;
    $med = function (array $a) { sort($a); return [$a[(int) floor(count($a) / 2)], $a[min(count($a) - 1, (int) floor(count($a) * 0.95))]]; };
    foreach ([50, 100, 500, 2000] as $n) {
        foreach (['without', 'with'] as $how) {
            $d = ['record_id' => null]; $row = ['record_id' => '2']; $line = []; $late = [];
            $f = function ($ann = '', $val = '') { return ['field_type' => 'text', 'form_name' => 'visit', 'field_annotation' => $ann, 'branching_logic' => '', 'field_label' => '',
                'text_validation_type_or_show_slider_number' => $val, 'select_choices_or_calculations' => '']; };
            $d['record_id'] = $f();
            for ($i = 1; $i <= $n; $i++) {
                $d["wt_$i"] = $f('@UVRANGE={"hard":[40,200]}' . ($how === 'with' ? ' @UVJUSTIFY={"reason":"[why_' . $i . ']"}' : ''), 'number');
                $d["why_$i"] = $f();
                $row["wt_$i"] = '20'; $row["why_$i"] = 'a reason ' . $i;
                $line[] = "wt_$i = '30',\nwhy_$i = 'a reason $i'";
                if ($i % 2) $late[] = "wt_$i = '20'";
            }
            REDCap::$dict = $d; REDCap::$data = ['2' => [351 => $row]];
            $new = function () use ($line, $late) {
                $m = new UniversalValidator();
                $db = new FakeHistoryLog();
                $db->rows = [[1, 149, '2', 351, '20261001090000', "record_id = '2',\n" . implode(",\n", $line), 'redcap_data', 'INSERT', 'nurse'],
                             [2, 149, '2', 351, '20261002090000', implode(",\n", $late), 'redcap_data', 'UPDATE', 'nurse']];
                $call = function ($name) use ($m) { $r = new \ReflectionMethod(UniversalValidator::class, $name); $r->setAccessible(true); return $r->invoke($m, 149); };
                $z = new \DateTimeZone('UTC');
                $p = new \ReflectionProperty(UniversalValidator::class, 'valueHistoryOverride'); $p->setAccessible(true);
                $p->setValue($m, ValueHistory::forProject($db, 149, $call('valueHistoryFields'), $z, $z, $call('valueHistoryOptions')));
                return $m;
            };
            $t = ['page' => [], 'save' => [], 'scan' => []]; $bytes = 0; $stale = 0;
            for ($k = 0; $k < 7; $k++) {
                $m = $new(); $a = microtime(true); ob_start(); $m->redcap_data_entry_form_top(149, '2', 'visit', 351, null, 1); $h = ob_get_clean(); $t['page'][] = (microtime(true) - $a) * 1000;
                preg_match('#inspire-validator-config">(.*?)</script>#s', $h, $mm); $bytes = strlen($mm[1] ?? ''); $stale = substr_count($h, 'justifyStale');
                $m = $new(); $a = microtime(true); $m->redcap_save_record(149, '2', 'visit', 351, null, null, null, 1); $t['save'][] = (microtime(true) - $a) * 1000;
                $m = $new(); $a = microtime(true); $m->scanProject(149); $t['scan'][] = (microtime(true) - $a) * 1000;
            }
            foreach ($t as $what => $ms) {
                list($a, $b) = $med($ms);
                $label = "server: $what, every value broken, $how @UVJUSTIFY (log from a mock)";
                printf("%-75s %5d  median %8.1f  p95 %8.1f  %s\n", $label, $n, $a, $b, $what === 'page' ? "$bytes bytes, $stale stale" : '');
                if ($csv) fputcsv($csv, [$label, $n, round($a, 1), round($b, 1), '', $what === 'page' ? $bytes : ''], ',', '"', '');
            }
        }
    }
}
