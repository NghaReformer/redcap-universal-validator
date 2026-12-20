<?php
/**
 * rights_exists_index.php - the answers of @UVEXISTS in every state of the value index, on a database server.
 *
 * The same questions by four people, first with no index, then after each thing
 * that can happen to it. The answer may become "could not check"; it may never
 * turn from found into not found, name a record the person may not see, or the reverse.
 *
 *   bash reports/tag-tests-2026-12-12/dbtest.sh my80 exists <worktree> tests/rights_exists_index.php
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
if (is_dir('/app/php') && !getenv('UV_MODULE')) {
    $to = sys_get_temp_dir() . '/uvm';
    foreach (['UniversalValidator.php', 'config.json', 'php', 'js', 'pages', 'lang'] as $x) if (file_exists("/app/$x")) { @mkdir($to); shell_exec('cp -r ' . escapeshellarg("/app/$x") . ' ' . escapeshellarg("$to/")); }
    putenv("UV_MODULE=$to");
}
ob_start();
require __DIR__ . '/rights_exists_world.php';
@session_start();
ob_end_flush();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$c = new mysqli(getenv('UV_DB_HOST'), getenv('UV_DB_USER'), getenv('UV_DB_PASS'), getenv('UV_DB_NAME'), (int) getenv('UV_DB_PORT'));
$c->set_charset('utf8mb4');
try { $c->query('SET SESSION sql_log_bin = 0'); } catch (\Throwable $e) { }
$schema = getenv('UV_DB_SCHEMA_PREFIX') . '_index' . getmypid() . '_' . bin2hex(random_bytes(2));
$c->query("CREATE DATABASE `$schema` DEFAULT CHARACTER SET utf8mb4 DEFAULT COLLATE utf8mb4_unicode_ci");
$c->select_db($schema);
register_shutdown_function(function () use ($c, $schema) { $c->query("DROP DATABASE IF EXISTS `$schema`"); echo "dropped $schema\n"; });
echo 'server ' . $c->server_info . "\n";
$engine = preg_replace('/^uvtag-/', '', getenv('UV_DB_HOST'));
$pass = $fail = 0;
function t($case, $person, $want, $got) {
    global $pass, $fail, $engine;
    $ok = $want === $got;
    $ok ? $pass++ : $fail++;
    if (!$ok) echo "FAIL [$person] $case\n     expected $want\n     got      $got\n";
    echo 'ROW,', json_encode([$case . " ($engine)", $person, 'ajax', $want, $got, $ok ? 'pass' : 'fail', 'tests/rights_exists_index.php'], JSON_UNESCAPED_UNICODE), "\n";
}
function say($a) { return ($a['state'] ?? ('error: ' . ($a['error'] ?? '?'))) . (isset($a['why']) ? ': ' . $a['why'] : '') . (isset($a['record']) ? ' record ' . $a['record'] : ''); }

W::reset();
W::$admins = ['admin'];
W::useDb($c);
W::$logRows = true;
W::$index = 'real';
W::$p[149] = project(['record_id' => fld('enrol'), 'spec' => fld('enrol'), 'num' => fld('enrol', '', 'number'), 'hiv' => fld('private', '', '', 'radio', '1, P | 2, N'),
    'r_plain' => fld('result', '@UVEXISTS={"in":"[spec]"}'), 'r_num' => fld('result', '@UVEXISTS={"in":"[num]"}', 'number'),
    'r_where' => fld('result', '@UVEXISTS={"in":"[spec]","where":"[hiv]=\'1\'"}'), 'r_rec' => fld('result', '@UVEXISTS=record')]);
W::addProject(149);
$acute = "Nde\u{0301}";                                  // a letter and a combining accent
$vals = ['1' => 'me', '2' => 'SP-2', '3' => ' sp-3 ', '4' => 'Ndé', '5' => 'straße', '6' => 'A_b%', '7' => "O'Neil\\x", '8' => 'x😀', '9' => str_repeat('L', 400) . '1', '010' => '٣٤'];
foreach ($vals as $r => $v) {
    W::put(149, (string) $r, 351, ['record_id' => (string) $r, 'spec' => $v, 'num' => $r === 2 ? '7.50' : (string) (100 + (int) $r), 'hiv' => (int) $r % 2 ? '1' : '2']);
    W::group(149, (string) $r, (int) $r % 2 ? 7 : 8);
}
$may = function ($forms = [], $g = null) { return ['forms' => $forms + ['enrol' => '1', 'private' => '1', 'result' => '1'], 'group_id' => $g, 'expiration' => '']; };
W::$rights[149] = ['clerk' => $may(), 'north' => $may([], 7), 'no_private' => $may(['private' => '0']), 'no_enrol' => $may(['enrol' => '0'])];
$people = ['admin' => 'P1', 'clerk' => 'P5', 'north' => 'P6', 'no_private' => 'P11', 'no_enrol' => 'P11'];
$bar = 'unknown: you do not have access to every form this lookup reads';
// field, value typed, record it is in (null: nowhere), what it shows
$ask = [['r_plain', 'sp-2', '2'], ['r_plain', 'SP-3', '3'], ['r_plain', 'NDé', '4'], ['r_plain', 'NDÉ', null], ['r_plain', $acute, null], ['r_plain', 'Nde', null], ['r_plain', 'strasse', null], ['r_plain', 'STRASSE', null],
    ['r_plain', 'A_b%', '6'], ['r_plain', 'Axb%', null], ['r_plain', 'A_bz', null], ['r_plain', "O'Neil\\x", '7'], ['r_plain', "O'Neilx", null], ['r_plain', 'x😀', '8'], ['r_plain', 'x😁', null], ['r_plain', 'x', null],
    ['r_plain', str_repeat('l', 400) . '1', '9'], ['r_plain', str_repeat('L', 400) . '2', null], ['r_plain', '٣٤', '010'], ['r_plain', '34', null], ['r_plain', 'ＳＰ-2', null], ["r_plain", "SP-2\u{200b}", null],
    ['r_num', '7.5', '2'], ['r_num', '007.500', '2'], ['r_num', '7.51', null], ['r_num', '0103', '3'],
    ['r_where', 'SP-3', '3'], ['r_where', 'SP-2', null], ['r_rec', '2', '2'], ['r_rec', '10', null], ['r_rec', '010', '010']];
$all = function ($how, $mayFail = false) use ($people, $ask, $bar) {
    foreach ($people as $who => $P) foreach ($ask as list($f, $v, $rec)) {
        W::$user = $who;
        $_SESSION = [];
        $got = say(W::ask($f, [$f => $v], '1', 'result'));
        $own = $rec !== null && (int) $rec % 2 === 1;
        $want = $rec === null ? 'not-found' : 'found record ' . $rec;
        if ($who === 'north' && $rec !== null && !$own) $want = 'found';   // no record of another group is named
        if ($who === 'no_private' && $f === 'r_where') $want = $bar;
        if ($who === 'no_enrol' && $f !== 'r_rec') $want = $bar;
        if ($f === 'r_rec' && $v === $rec) $want = 'found';   // the record is the value typed
        if ($who === 'north' && $f === 'r_where' && $v === 'SP-2') $want = 'unknown: a value saved in another Data Access Group may not be visible from yours';
        if ($mayFail && strpos($got, 'unknown') === 0) $want = $got;
        t("index $how: $f \"" . (mb_strlen($v) > 20 ? mb_substr($v, 0, 6) . '...' . mb_substr($v, -1) : $v) . '"', $P, $want, $got);
    }
};
$cron = function () { for ($i = 0; $i < 4; $i++) $s = W::module()->uvLookupIndexCron(); return $s; };
W::$system['lookup-index-system-off'] = '1';
$all('turned off');
W::$system['lookup-index-system-off'] = '';
$all('not built yet');
echo $cron(), "\n";
$all('built by the cron');
// Changed since the cron ran: the next question must see it.
W::put(149, '2', 351, ['spec' => 'SP-22']);
W::put(149, '4', 351, ['spec' => 'SP-2']);
W::$user = 'clerk';
foreach ([['SP-22', 'found record 2'], ['SP-2', 'found record 4'], ['Ndé', 'not-found']] as list($v, $w)) { $_SESSION = []; t("index behind the data: $v", 'P5', $w, say(W::ask('r_plain', ['r_plain' => $v], '1', 'result'))); }
W::put(149, '2', 351, ['spec' => 'SP-2']);
W::put(149, '4', 351, ['spec' => 'Ndé']);
$all('behind the data by four saves');
// Another request is building the index and holds its lock.
$lock = new mysqli(getenv('UV_DB_HOST'), getenv('UV_DB_USER'), getenv('UV_DB_PASS'), getenv('UV_DB_NAME'), (int) getenv('UV_DB_PORT'));
W::$sql = [];
$_SESSION = [];
W::$user = 'clerk';
W::ask('r_plain', ['r_plain' => 'SP-2'], '1', 'result');
$names = array_values(array_filter(array_map(function ($x) { return $x[1]; }, W::$sql), function ($s) { return stripos($s, 'GET_LOCK') !== false; }));
W::$sql = null;
echo 'locks asked for: ', json_encode($names), "\n";
// Tables gone, one after another: the index has failed.
foreach (['uv_lookup_key', 'uv_lookup_field', 'uv_lookup_sync', 'uv_lookup_def'] as $tab) {
    $c->query("RENAME TABLE $tab TO gone");
    $all("without its table $tab", true);
    $c->query("RENAME TABLE gone TO $tab");
}
// Its rows lost while its state says "built": the 7-day rebuild repairs it (README 2922-2950).
$c->query('DELETE FROM uv_lookup_key');
$c->query('UPDATE uv_lookup_field SET built_at = built_at - 7 * 86400');
echo $cron(), "\n";
$all('rebuilt by the cron after it lost its rows and grew old');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
