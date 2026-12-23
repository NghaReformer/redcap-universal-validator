<?php
/**
 * rights_justify_page.php: an HTML page as REDCap draws a data entry form, with
 * the module's own configuration and js/engine.min.js, for rights_justify_js.cjs.
 *
 *   php tests/rights_justify_page.php <fields> <form|survey> <readonly 0|1> <shared 0|1> <script file> > page.html
 *
 * fields: how many checked fields (@UVRANGE hard 40 to 200 with @UVJUSTIFY); each has
 * its own reason field, or all name one when shared is 1. The script file runs in the page
 * after the engine and writes its answer into <pre id="out">. On stderr: bytes and times.
 */
namespace ExternalModules {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    class AbstractExternalModule {
        public function getSubSettings($k, $pid = null) { return []; }
        public function getProjectSetting($k, $pid = null) { return null; }
        public function getSystemSetting($k) { return null; }
        public function setSystemSetting($k, $v) {}
        public function getProjectId() { return 149; }
        public function getUrl($p) { return 'ENGINE/' . $p; }
        public function log($m, $p = []) { return 1; }
        public function getUser() { return null; }
    }
}
namespace {
    class REDCap {
        public static $dict = [], $data = [];
        public static function getInstrumentEventMappings($pid = null) { return null; }
        public static function getData($p) { return self::$data; }
        public static function getDataDictionary($pid, $f = 'array') { return self::$dict; }
        public static function getUserRights($pid = null, $user = null) { return []; }
        public static function getGroupNames($u = false, $g = null) { return ''; }
        public static function getRecordIdField() { return 'record_id'; }
    }
    require_once __DIR__ . '/../UniversalValidator.php';
    list(, $n, $kind, $ro, $shared, $script) = $argv + [null, 50, 'form', 0, 0, null];
    $d = ['record_id' => ['t' => 'text']];
    $f = function ($ann = '', $type = 'text', $val = '', $choices = '', $label = '') {
        return ['field_type' => $type, 'form_name' => 'visit', 'field_annotation' => $ann, 'branching_logic' => '', 'field_label' => $label,
                'text_validation_type_or_show_slider_number' => $val, 'select_choices_or_calculations' => $choices];
    };
    $D = ['record_id' => $f()];
    $row = ['record_id' => '2'];
    for ($i = 1; $i <= $n; $i++) {
        $why = $shared ? 'why_all' : 'why_' . $i;
        $D['wt_' . $i] = $f('@UVRANGE={"hard":[40,200],"hardBlock":"hard","unit":"kg"} @UVJUSTIFY={"reason":"[' . $why . ']"}', 'text', 'number', '', 'Weight ' . $i);
        if (!isset($D[$why])) { $D[$why] = $f('', 'text', '', '', $shared ? 'Why these weights are right' : 'Why weight ' . $i . ' is right'); $row[$why] = ''; }
        $row['wt_' . $i] = '70';
    }
    if ($shared) { $w = $D['why_all']; unset($D['why_all']); $D['why_all'] = $w; }
    REDCap::$dict = $D; REDCap::$data = ['2' => [351 => $row]];
    $m = new \INSPIRE\UniversalValidator\UniversalValidator();
    $t = microtime(true);
    ob_start();
    if ($kind === 'survey') $m->redcap_survey_page_top(149, '2', 'visit', 351, null, 'H', 1, 1);
    else $m->redcap_data_entry_form_top(149, '2', 'visit', 351, null, 1);
    $top = ob_get_clean();
    $ms = (microtime(true) - $t) * 1000;
    preg_match('#id="inspire-validator-config">(.*?)</script>#s', $top, $mm);
    fwrite(STDERR, json_encode(['ms' => round($ms, 1), 'configBytes' => strlen($mm[1] ?? ''), 'engine' => strpos($top, 'engine.min.js') !== false]) . "\n");
    $engine = 'file:///' . str_replace('\\', '/', realpath(__DIR__ . '/../js')) . '/';
    $top = str_replace('ENGINE/js/', $engine, $top);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>t</title>',
        '<style>body{font:13px sans-serif;margin:0}table{max-width:100%}td{padding:4px}input[type=text]{width:140px}</style></head><body>',
        '<script>window.__t0=performance.now();window.doBranching=function(){};window.alerts=[];window.alert=function(m){alerts.push(m)};window.confirm=function(m){alerts.push("CONFIRM "+m);return false};</script>',
        '<div id="questiontable-top">', $top, '</div><form id="form" name="form" action="about:blank" onsubmit="window.sent=(window.sent||0)+1;return false;"><table id="questiontable">';
    $dis = $ro ? ' disabled' : '';
    foreach ($D as $name => $meta) {
        if ($name === 'record_id') continue;
        echo '<tr id="', $name, '-tr" sq_id="', $name, '"><td class="labelrc"><label id="label-', $name, '" for="i_', $name, '">', htmlspecialchars($meta['field_label']), '</label></td>',
            '<td class="data"><input id="i_', $name, '" aria-labelledby="label-', $name, '" class="x-form-text x-form-field" type="text" name="', $name, '" value="', htmlspecialchars($row[$name] ?? ''), '"', $dis, '></td></tr>';
    }
    echo '</table><button type="submit" id="submit-btn-saverecord" name="submit-btn-saverecord">Save &amp; Exit Form</button></form><pre id="out"></pre>';
    if ($script) echo '<script>', file_get_contents($script), '</script>';
    echo '</body></html>';
}
