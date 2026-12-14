<?php
/**
 * What the module prints on a page, for
 * tests/rights_validate_fuzz.py: a JSON scenario (or a list of them) on
 * standard input, JSON {html, cfg, save, scan} on standard output.
 *   {"dict": {"sid": {"form": "t_main", "ann": "@UVALIDATE", "type": "text", "validation": "", "choices": ""}},
 *    "data": {"1": {"351": {...}}}, "opts": {user, rights, settings, rules, missing, ...},
 *    "form": "t_main", "record": "1", "survey": false, "instance": 1, "save": false, "scan": false}
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require __DIR__ . '/rights_validate_host.php';
function uvp_run(array $s)
{
    $d = [];
    foreach ($s['dict'] as $k => $f) {
        $d[$k] = uvp_f($f['form'] ?? 't_main', $f['ann'] ?? '', $f['type'] ?? 'text', $f['validation'] ?? '', ['select_choices_or_calculations' => $f['choices'] ?? '', 'field_label' => $f['label'] ?? $k]);
    }
    $new = function () use ($d, $s) { return uvp_mod($d, $s['data'] ?? [], $s['opts'] ?? []); };
    $t = microtime(true);
    $m = $new();
    $p = uvp_page($m, $s['form'] ?? 't_main', $s['record'] ?? '1', !empty($s['survey']), $s['instance'] ?? 1);
    $out = ['html' => empty($s['nohtml']) ? $p['html'] : strlen($p['html']), 'cfg' => $p['cfg'], 'ms' => round((microtime(true) - $t) * 1000, 1), 'reads' => count(\REDCap::$calls), 'queries' => count($m->sql)];
    if (!empty($s['save'])) { $m = $new(); $t = microtime(true); $out['save'] = uvp_save($m, $s['form'] ?? 't_main', $s['record'] ?? '1', $s['instance'] ?? 1, !empty($s['survey'])); $out['saveMs'] = round((microtime(true) - $t) * 1000, 1); $out['saveQueries'] = count($m->sql); $out['saveReads'] = count(\REDCap::$calls); }
    if (!empty($s['scan'])) { $t = microtime(true); $out['scan'] = uvp_scan($new(), $s['dag'] ?? null); $out['scanMs'] = round((microtime(true) - $t) * 1000, 1); }
    return $out;
}
$s = json_decode(stream_get_contents(STDIN), true);
echo json_encode(isset($s['batch']) ? array_map('uvp_run', $s['batch']) : uvp_run($s), JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
