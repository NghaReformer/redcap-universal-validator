<?php
/**
 * Two gaps in code all tags share, asked for @UVUNIQUE. No database needed.
 * Run: php tests/rights_unique_shared_php.php
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require __DIR__ . '/rights_unique_mock.php';
date_default_timezone_set('UTC');
$rows = []; $fail = 0; $n = 0;
function check($name, $want, $got, $person, $surface) {
    global $rows, $fail, $n; $n++;
    $ok = $want === $got; if (!$ok) $fail++;
    $f = function ($x) { return is_string($x) ? $x : json_encode($x, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); };
    $rows[] = ['shared: ' . $name, $person, $surface, $f($want), $f($got), $ok ? 'pass' : 'fail', 'tests/rights_unique_shared_php.php'];
    echo $ok ? 'ok   ' : 'FAIL ', $name, "\n"; if (!$ok) echo "       want ", $f($want), "\n       got  ", $f($got), "\n";
}
$tag = function (array $o) { return '@UVUNIQUE=' . json_encode($o, JSON_UNESCAPED_SLASHES); };
$who = function ($lab = '130') { return new ExternalModules\WUser('clerk', false, false, ['forms' => ['enrol' => '130', 'visit' => '130', 'lab' => $lab, 'ae' => '130']]); };
Project::$events = [351 => 'event_1_arm_1'];
Project::$eventForms = [351 => ['enrol', 'visit', 'lab', 'ae']];

/* A: the tagged field and the field its "when" reads sit on one repeating form; another form is saved. */
Project::$repeats = [351 => ['ae' => '']];
REDCap::$data = ['1' => [351 => ['record_id' => '1', 'site' => 'A'], 'repeat_instances' => [351 => ['ae' => [1 => ['ae_kind' => '1', 'ae_no' => 'X1']]]]]];
$save = function ($form) use ($who) {
    $m = w_module($who());
    $m->redcap_save_record(173, '1', $form, 351, null, null, null, 1);
    return array_map(function ($x) { return $x['fields'] . ': ' . $x['why']; }, w_findings($m, 'uvalidate-unconfigurable'));
};
foreach (['alone' => ['when' => "[ae_kind]='1'"], 'and "with" a field of the saved form' => ['when' => "[ae_kind]='1'", 'with' => ['site']]] as $k => $o) {
    REDCap::$dictionary = ['record_id' => wf('enrol'), 'site' => wf('enrol'), 'ae_kind' => wf('ae'), 'ae_no' => wf('ae', '', $tag($o))];
    check("\"when\" of the same repeating form, $k: saving that form says nothing", [], $save('ae'), 'P5', 'audit');
    check("\"when\" of the same repeating form, $k: saving the form enrol says nothing", [], $save('enrol'), 'P5', 'audit');
}
Project::$repeats = [];

/* B: a condition on a form the person may not open. */
REDCap::$data = ['1' => [351 => ['record_id' => '1', 'hiv' => '1', 'no' => '']]];
REDCap::$dictionary = ['record_id' => wf('enrol'), 'hiv' => wf('lab'), 'no' => wf('visit', '', $tag(['when' => "[hiv]='1'"]))];
foreach (['130' => 'may open it', '0' => 'may not open it'] as $level => $k) {
    $r = w_rule(w_page(w_module($who((string) $level)), 'form', '1', 'visit', 351), 'no');
    $tells = isset($r['when']) && strpos($r['when'], 'hiv') !== false && ($r['whenAst'] ?? null) === ['const', true];
    check("the page source tells that [hiv] is 1 to a person who $k", (string) $level === '130', $tells, (string) $level === '130' ? 'P5' : 'P11c', 'page');
}
@mkdir(__DIR__ . '/out_unique');
$h = fopen(__DIR__ . '/out_unique/matrix_shared.csv', 'w');
fputcsv($h, ['case', 'person', 'surface', 'expected', 'actual', 'result', 'evidence'], ',', '"', '');
foreach ($rows as $r) fputcsv($h, $r, ',', '"', '');
echo "rights_unique_shared_php: $n checks, $fail failure(s)\n";
exit($fail ? 1 : 0);
