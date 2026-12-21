<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * rights_delta_driver.php <scenarios.json> <answers.json>: runs the module over
 * the scenarios tests/rights_delta_model.py wrote (page, save audit, scan).
 */
require __DIR__ . '/rights_delta_base.php';
$in = json_decode(file_get_contents($argv[1]), true);
$out = [];
person('nurse', true, true, null);
foreach ($in as $s) {
    $ev = []; foreach ($s['events'] as $e) $ev[$e['id']] = [$e['name'], $e['arm'], $e['forms'], $e['repeats']];
    shape($ev, $s['codes']);
    $d = ['record_id' => fld('en'), 'e0' => fld('en', '', $s['e0val'])];
    $d['b0'] = fld('vf', '', $s['bval']); $d['w'] = fld('vf', $s['tag'], $s['wval'], $s['wtype']);
    $data = [];
    foreach ($s['rows'] as $r) {
        if ($r['form'] === null) $data['7'][$r['event']] = ($data['7'][$r['event']] ?? []) + $r['values'];
        else $data['7']['repeat_instances'][$r['event']][$r['form']][$r['instance']] = ($data['7']['repeat_instances'][$r['event']][$r['form']][$r['instance']] ?? []) + $r['values'];
    }
    $a = ['pages' => [], 'saves' => []];
    foreach ($s['hosts'] as $h) {
        $p = pageOf(module($d, $data), 'form', '7', 'vf', $h['event'], $h['instance']);
        $a['pages'][] = $p['cfg'];
        if (!empty($h['saved'])) {
            $m = module($d, $data);
            $m->redcap_save_record(PID, '7', 'vf', $h['event'], null, null, null, $h['instance']);
            $a['saves'][] = logged($m);
        } else $a['saves'][] = null;
    }
    $res = module($d, $data)->scanProject(PID);
    $a['scan'] = array_values(array_filter($res['violations'], function ($v) { return $v['type'] === 'delta'; }));
    $a['scanProblems'] = $res['unconfigurable'] ?? ($res['problems'] ?? null);
    if (!isset($GLOBALS['keys'])) { $GLOBALS['keys'] = array_keys($res); fwrite(STDERR, 'scan keys: ' . implode(',', $GLOBALS['keys']) . "\n"); }
    $out[] = $a;
}
file_put_contents($argv[2], json_encode($out, JSON_INVALID_UTF8_SUBSTITUTE));
echo count($out), " scenarios\n";
