<?php
/**
 * rights_exists_server.php - the pages rights_exists_browser.py opens.
 *
 * A router for PHP's own server: each request is one request of the person in
 * ?who=, against the rows kept in UV_STATE (a JSON file), through the whole
 * module. The form is laid out as REDCap lays one out: form "form", a message
 * row per field, the save buttons, dataEntrySubmit, the Enter key.
 *
 *   UV_STATE=<file> php -S 127.0.0.1:8123 tests/rights_exists_server.php
 */
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server') {
    // Only PHP's own development server, which the browser test starts; every other server gets 404.
    http_response_code(404);
    exit;
}
require __DIR__ . '/rights_exists_world.php';
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$root = getenv('UV_MODULE') ?: dirname(__DIR__);
if (preg_match('#^/(js/[\w.-]+\.js)$#', $uri, $m)) {
    header('Content-Type: application/javascript');
    readfile($root . '/' . (getenv('UV_FULL_JS') ? str_replace('.min.js', '.js', $m[1]) : $m[1]));
    return;
}
$q = $_GET + ['who' => 'clerk', 'rec' => '1', 'form' => 'result', 'world' => 'study', 'block' => 'hard'];
if ($q['who'] !== '') { session_id('uv' . substr(md5($q['who'] . ($q['sess'] ?? '')), 0, 20)); session_start(); }
$B = $q['block'] === '' ? '' : ',"blockSave":"' . $q['block'] . '"';
W::reset();
W::$admins = ['admin'];
W::$base = '/';
$text = function ($ann = '', $v = '', $form = 'result') { return fld($form, $ann, $v); };
W::$p[149] = project([
    'record_id' => fld('enrol'), 'spec' => fld('enrol'), 'dob' => fld('enrol', '', 'date_ymd'),
    'sex' => fld('enrol', '', '', 'radio', '1, Male | 2, Female'), 'hiv' => fld('private', '', '', 'radio', '1, Positive | 2, Negative'),
    'r_plain' => $text('@UVEXISTS={"in":"[spec]"' . $B . '}'),
    'r_where' => $text('@UVEXISTS={"in":"[spec]","where":"[hiv] = \'1\'"' . $B . '}'),
    'r_ret' => $text('@UVEXISTS={"in":"[spec]","return":{"dob":"[got_dob]","sex":"[got_sex]"}' . $B . '}'),
    'got_dob' => $text('@READONLY', 'date_dmy'),
    'got_sex' => fld('result', '@READONLY', '', 'dropdown', '1, Male | 2, Female'),
    'other' => $text(),
] + ($q['many'] ?? 0 ? (function ($n) use ($text) { $o = []; for ($i = 0; $i < $n; $i++) $o['m_' . $i] = $text('@UVEXISTS={"in":"[spec]"}'); return $o; })((int) $q['many']) : [])
  + ($q['plain'] ?? 0 ? (function ($n) use ($text) { $o = []; for ($i = 0; $i < $n; $i++) $o['p_' . $i] = $text(); return $o; })((int) $q['plain']) : []));
$may = function ($f = [], $g = null, $more = []) { return $more + ['forms' => $f + ['enrol' => '1', 'private' => '1', 'result' => '1', 'lab' => '1'], 'group_id' => $g, 'expiration' => '']; };
$n = function ($f) { return $f + ['enrol' => '130', 'private' => '130', 'result' => '130', 'lab' => '130']; };
W::$rights[149] = [
    'designer' => $may([], null, ['design' => 1]), 'designer_dag' => $may([], 7, ['design' => 1]), 'clerk' => $may(), 'clerk_dag' => $may([], 7),
    'role' => $may([], null, ['role_id' => 5]), 'role_dag' => $may([], 7, ['role_id' => 5]), 'switched' => $may([], 8),
    'no_enrol' => $may(['enrol' => '0']), 'read_enrol' => $may(['enrol' => '2']), 'no_private' => $may(['private' => '0']),
    'read_result' => $may(['result' => '2']), 'survey_edit' => $may(['result' => '3']),
    'new_full' => $may($n([])), 'new_read' => $may($n(['enrol' => '129'])), 'new_none' => $may($n(['enrol' => '128'])), 'new_readform' => $may($n(['result' => '129'])),
    'no_export' => $may([], null, ['data_export_tool' => '0']), "o'neil@example.org" => $may([], 7),
];
W::$user = $q['who'] === '' ? null : $q['who'];
$state = getenv('UV_STATE');
$saved = is_file($state) ? json_decode(file_get_contents($state), true) : null;
if ($saved) W::$rows = $saved;
elseif (!is_file($state)) {
    foreach ([['1', 'S-1', '1991-01-01', '1', '1', 7], ['2', 'S-2', '1992-02-02', '2', '1', 8], ['3', 'S-3', '1993-03-03', '1', '2', 7], ['4', 'S-4', '1994-04-04', '2', '2', null]] as $r) {
        W::put(149, $r[0], 351, ['record_id' => $r[0], 'spec' => $r[1], 'dob' => $r[2], 'sex' => $r[3], 'hiv' => $r[4]]);
        W::group(149, $r[0], $r[5]);
    }
}
$keep = function () use ($state) { file_put_contents($state, json_encode(W::$rows, JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE)); };
foreach (W::$rows as $p => $rs) foreach ($rs as $r => $list) W::$rows[$p][$r] = array_map(function ($x) { return [(int) $x[0], $x[1], $x[2], $x[3] === null ? null : (int) $x[3]]; }, array_values($list));
// Only a state just made is written. Written on every request, a late question of the page before brought its record back after fresh().
if (!$saved) $keep();
if (!empty($q['locked'])) W::$locked = ['149|' . $q['rec'] . '|351|result|1'];
if ($uri === '/put') {   // somebody else saves a value
    foreach ($_POST as $f => $v) W::put(149, $q['rec'], 351, [$f => $v]);
    $keep();
    echo 'ok';
    return;
}
if ($uri === '/ajax') {
    $in = json_decode(file_get_contents('php://input'), true);
    $t = microtime(true);
    $a = W::module()->redcap_module_ajax($in['action'], $in['payload'], 149, $q['rec'], $q['form'], 351, 1, ($q['survey'] ?? '') ?: null, null, null, '', '', W::$user, W::groupOfRecord(149, $q['rec']));
    header('Content-Type: application/json');
    header('X-Ms: ' . round((microtime(true) - $t) * 1000, 1));
    echo json_encode($a);
    return;
}
$notice = '';
if ($uri === '/save') {
    $vals = [];
    foreach ($_POST as $f => $v) if (isset(W::$p[149]['dict'][$f])) {
        if (preg_match('/^date_(dmy|mdy)/', W::$p[149]['dict'][$f]['text_validation_type_or_show_slider_number'], $k) && preg_match('/^(\d\d)-(\d\d)-(\d{4})$/', $v, $d)) {
            $v = $k[1] === 'dmy' ? "$d[3]-$d[2]-$d[1]" : "$d[3]-$d[1]-$d[2]";
        }
        $vals[$f] = $v;
    }
    W::save($q['rec'], $q['form'], $vals);
    $keep();
}
W::$jsmo = '<script>window.ExternalModules = {UVX: {UniversalValidator: {ajax: function(action, payload){
  window.__asked = (window.__asked || 0) + 1;
  return fetch("/ajax" + location.search, {method: "POST", body: JSON.stringify({action: action, payload: payload})}).then(function(r){ return r.json(); });
}}}};</script>';
header('Content-Type: text/html; charset=utf-8');
$top = W::page($q['rec'], $q['form'], 351, 1, ($q['survey'] ?? '') ?: null);
$e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Form</title>',
    '<style>body{font-family:"Open Sans",Helvetica,Arial,sans-serif;font-size:13px}table{width:100%;max-width:800px}td{padding:6px;border-bottom:1px solid #ddd;vertical-align:top}.labelrc{width:45%}input.x-form-text{width:90%;max-width:250px}</style></head><body>',
    '<script>var datetime=1; function dataEntrySubmit(ob){ var n = typeof ob === "string" ? ob : ob.name; document.forms["form"].elements["submit-action"].value = n; document.forms["form"].submit(); }</script>',
    '<h1 id="saved">', $uri === '/save' ? 'SAVED' : 'FORM', '</h1><script>performance.mark("uv0")</script>', $top, '<script>performance.mark("uv1")</script>',
    '<form name="form" id="form" method="post" action="/save', $e('?' . ($_SERVER['QUERY_STRING'] ?? '')), '"><input type="hidden" name="submit-action" value=""><table>';
foreach (W::$p[149]['dict'] as $f => $meta) {
    if ($meta['form_name'] !== $q['form']) continue;
    $v = W::val(149, $q['rec'], 351, $f);
    $val = $meta['text_validation_type_or_show_slider_number'];
    if ($v !== '' && preg_match('/^date_(dmy|mdy)/', $val, $k)) { $d = explode('-', $v); $v = $k[1] === 'dmy' ? "$d[2]-$d[1]-$d[0]" : "$d[1]-$d[2]-$d[0]"; }
    echo '<tr id="', $f, '-tr" sq_id="', $f, '"><td class="labelrc"><label id="label-', $f, '" for="i-', $f, '">', $e($meta['field_label']), '</label></td><td class="data">';
    $ro = strpos($meta['field_annotation'], '@READONLY') !== false ? ' readonly' : '';
    if ($meta['field_type'] === 'dropdown') {
        echo '<select name="', $f, '" id="i-', $f, '"', $ro ? ' disabled' : '', '><option value=""></option>';
        foreach (explode('|', $meta['select_choices_or_calculations']) as $c) { $c = array_map('trim', explode(',', $c, 2)); echo '<option value="', $e($c[0]), '"', $v === $c[0] ? ' selected' : '', '>', $e($c[1]), '</option>'; }
        echo '</select>';
    } else {
        echo '<input class="x-form-text x-form-field" autocomplete="off" type="text" aria-labelledby="label-', $f, '" name="', $f, '" id="i-', $f, '" value="', $e($v), '"', $ro, $val ? ' fv="' . $val . '"' : '', '>';
    }
    echo '</td></tr>';
}
echo '</table><button type="button" id="submit-btn-saverecord" name="submit-btn-saverecord" onclick="dataEntrySubmit(this);return false;">Save &amp; Exit Form</button> ',
    '<button type="button" id="submit-btn-savecontinue" name="submit-btn-savecontinue" onclick="dataEntrySubmit(this);return false;">Save &amp; Stay</button></form>',
    '<script>document.getElementById("form").addEventListener("keydown", function(ev){ if(ev.key === "Enter" && ev.target.tagName === "INPUT"){ ev.preventDefault(); dataEntrySubmit(document.getElementById("submit-btn-saverecord")); } });</script></body></html>';
