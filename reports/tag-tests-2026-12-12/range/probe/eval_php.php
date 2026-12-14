<?php
// Evaluates oracle points with the module's own PHP. argv: points.json out.json
if (PHP_SAPI !== 'cli') exit;
ini_set('memory_limit', '3G');
require __DIR__ . '/../../../../php/Autoload.php';
require_once __DIR__ . '/../../../../php/GrowthReference.php';
require_once __DIR__ . '/../../../../php/GrowthOutputs.php';
use INSPIRE\UniversalValidator\GrowthReference as G;
$pts = json_decode(file_get_contents($argv[1]), true);
$out = [];
foreach ($pts as $p) {
    list($ref, $sex, $kind, $ax, $y, $lo, $hi, $dec, $extra) = $p;
    $e = G::entry($ref); $t = G::table($e);
    $a = G::axisValue($e, [$kind => $ax]);
    if ($a['state'] !== 'ok') { $out[] = [$a['state'], $a['why']]; continue; }
    $m = G::measure($y, false, null);
    if ($m['state'] !== 'ok') { $out[] = [$m['state']]; continue; }
    $z = G::zScore($e, $t, $sex, $a['x'], $m['y']);
    $r = ['ok', $z['z'], G::percentile($e, $t, $sex, $a['x'], $m['y'], 1), G::percentile($e, $t, $sex, $a['x'], $m['y'], 3)];
    if ($extra) {
        $o = G::outputs($e, $t, $sex, $a['x'], $m['y'], ['lo' => $lo, 'hi' => $hi], $dec);
        $r[] = $o['lower']; $r[] = $o['upper']; $r[] = $o['range'];
        foreach ([['valueAtZ', '-2'], ['valueAtZ', '3.5'], ['valueAtPercentile', '97'], ['valueAtPercentile', '0.1']] as $q) {
            $r[] = G::output($e, $t, $sex, $a['x'], $m['y'], $q[0], $q[1], 2);
        }
    }
    $out[] = $r;
}
file_put_contents($argv[2], json_encode($out));
echo count($out), "\n";
