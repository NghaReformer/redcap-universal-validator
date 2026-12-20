<?php
/**
 * rights_writeonce_cost_php.php - what 1, 50 and 200 write-once fields on one form cost: database queries,
 * REDCap::getData calls and bytes of page configuration, for a page view, a survey page, a save and a scan.
 * Counts only: they do not depend on how busy the computer is.
 * Run:  php tests/rights_writeonce_cost_php.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/rights_writeonce_sim.php';

$count = function ($what, $size, callable $do) {
    Sim::$sql = []; REDCap::$getDataCalls = 0; $m = Sim::mark();
    $bytes = $do();
    $log = count(array_filter(Sim::$sql, function ($q) { return strpos($q, 'redcap_log_event') !== false; }));
    $roles = count(array_filter(Sim::$sql, function ($q) { return strpos($q, 'redcap_user_r') !== false; }));
    printf("COST,%s,%s,queries %d (log %d; roles %d),getData %d,module log entries %d,bytes %d\n", $what, $size, count(Sim::$sql), $log, $roles, REDCap::$getDataCalls, Sim::mark() - $m, $bytes);
    return [count(Sim::$sql), REDCap::$getDataCalls, $bytes];
};
$config = function ($p) { return strlen(json_encode($p['cfg'])); };
$seen = [];
foreach ([1, 50, 200] as $n) {
    foreach (['no roles' => '@UVWRITEONCE', 'roles' => '@UVWRITEONCE={"roles":["Data manager"],"message":"Ask the data manager of your site."}'] as $l => $ann) {
        $d = ['record_id' => fld('enrol')]; $v = [];
        for ($i = 1; $i <= $n; $i++) { $d['w' . $i] = fld('enrol', $ann); $v['w' . $i] = 'v' . $i; }
        $d['free'] = fld('enrol');
        Sim::reset($d);
        Sim::$roles = [[1, 'Data manager', 'U-DM1']];
        foreach (['nurse' => null, 'dm' => 1] as $u => $r) { Sim::$rightsRows[$u] = [$r, null]; REDCap::$rights[$u] = ['forms' => ['enrol' => '130'], 'group_id' => null, 'design' => '0']; }
        for ($r = 1; $r <= 20; $r++) { Sim::save('nurse', (string) $r, 'enrol', $v); Sim::tick(); }
        $size = "$n fields, $l";
        $seen[$l][$n]['page'] = $count('page view of a saved record', $size, function () use ($config) { return $config(Sim::page('nurse', '1', 'enrol')); });
        $count('page view of a new record', $size, function () use ($config) { return $config(Sim::page('nurse', 'new', 'enrol')); });
        $count('survey page of a saved record', $size, function () use ($config) { return $config(Sim::page(null, '1', 'enrol', ['survey' => true])); });
        $seen[$l][$n]['save'] = $count('save, no locked value changed', $size, function () { Sim::save('nurse', '1', 'enrol', ['free' => 'x']); return 0; });
        Sim::tick();
        $seen[$l][$n]['save all'] = $count('save over every locked value', $size, function () use ($v) { Sim::save('nurse', '2', 'enrol', array_map(function ($x) { return $x . 'Z'; }, $v)); return 0; });
        Sim::tick();
        $count('role member changes every locked value', $size, function () use ($v) { Sim::save('dm', '3', 'enrol', array_map(function ($x) { return $x . 'Y'; }, $v)); return 0; });
        Sim::tick();
        $count('the next save of that record', $size, function () { Sim::save('nurse', '3', 'enrol', ['free' => 'y']); return 0; });
        Sim::tick();
        $count('scan of 20 records', $size, function () { Sim::scan('nurse'); return 0; });
    }
}
foreach ($seen as $l => $by) foreach (['page', 'save', 'save all'] as $k) {
    Matrix::row("$l, $k: 200 fields ask the database no more often than 1 field", 'P5', $k === 'page' ? 'page' : 'save',
        [$by[1][$k][0], $by[1][$k][1]], [$by[200][$k][0], $by[200][$k][1]]);
}
Matrix::done('rights_writeonce_cost_php');
