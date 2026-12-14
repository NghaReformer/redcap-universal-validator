<?php
/**
 * rights_required_pagecfg.php - the page configuration the module itself
 * writes, for the browser tests of @UVREQUIRED (tag test 2026-12-12).
 *
 * stdin: {"dict": {field: [form, annotation, branching, type, choices, validation]},
 *         "data": {field: value}, "person": {rights} | "admin" | null, "survey": bool,
 *         "page": "2" | null, "settings": {...}}
 * stdout: {"config": {...}, "bytes": n, "ms": build time, "getData": calls, "queries": n}
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$src = file_get_contents(__DIR__ . '/rights_required_php.php');
$src = substr($src, 0, strpos($src, '    // ---- the people ---')) . <<<'CASES'
    $in = json_decode(stream_get_contents(STDIN), true);
    $dict = ['record_id' => f('enrol')];
    foreach ($in['dict'] as $k => $d) { $dict[$k] = f(...$d); $dict[$k]['section_header'] = $d[6] ?? ''; }
    $person = $in['person'] ?? null;
    if (!empty($in['survey'])) \Project::$bySection = 1;
    $runs = max(1, (int) ($in['runs'] ?? 1));
    $t = [];
    for ($i = 0; $i < $runs; $i++) {
        $m = mod($person === 'admin' ? 'admin' : ($person === null ? null : 'clerk'), is_array($person) ? $person : null,
            ['1' => [351 => ['record_id' => '1'] + ($in['data'] ?? [])]], $dict);
        $m->projectSettings = ($in['settings'] ?? []) + $m->projectSettings;
        if (isset($in['page'])) $_GET['__page__'] = $in['page'];
        $s = hrtime(true);
        $p = page($m, array_key_exists('record', $in) ? $in['record'] : '1', 'visit', !empty($in['survey']));
        $t[] = (hrtime(true) - $s) / 1e6;
    }
    sort($t);
    echo json_encode(['config' => $p['cfg'], 'bytes' => strlen($p['raw']), 'ms' => $t[(int) floor(count($t) / 2)], 'p95' => $t[(int) floor((count($t) - 1) * 0.95)],
        'getData' => \REDCap::$calls, 'queries' => count($m->queries)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit(0);
}
CASES;
$src = str_replace('__DIR__', var_export(__DIR__, true), $src);
$tmp = sys_get_temp_dir() . '/uvrc-' . getmypid() . '.php';
file_put_contents($tmp, $src);
register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
require $tmp;
