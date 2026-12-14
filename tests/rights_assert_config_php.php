<?php
/**
 * rights_assert_config_php.php - every key of @UVASSERT, each wrong type, odd
 * spellings, several tags on one field, and what each reader is told.
 *
 *   php tests/rights_assert_config_php.php
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require __DIR__ . '/rights_assert_support.php';
REDCap::$admins = ['admin'];
$show = in_array('-v', $argv, true);
$big = function ($n) { return str_repeat('a', $n); };
$long = function ($n, $by = " and [b]>=1") { $s = '[a]>=1'; while (strlen($s) + strlen($by) <= $n) $s .= $by; return $s; };
$J = function ($x) { return '@UVASSERT=' . (is_string($x) ? $x : json_encode($x)); };
// [label, annotation, '' = accepted or a pattern the error must match, settings]
$T = [
    ['bare', '@UVASSERT', '/needs a condition/'],
    ['empty quotes', '@UVASSERT=""', '/needs a condition/'],
    ['equals and nothing', '@UVASSERT=', '/needs a condition/'],
    ['short form', '@UVASSERT="[h]>=[a]"', ''],
    ['short form in single quotes with text in double quotes', "@UVASSERT='[t]=\"x\"'", ''],
    ['unquoted', '@UVASSERT=[h]>=[a]', ''],
    ['unquoted with and', "@UVASSERT=[h]>=[a] and [t]<>'z'", ''],
    ['unquoted, note after', '@UVASSERT=[h]>=[a] not needed at screening', ''],
    ['unquoted, next tag after', '@UVASSERT=[h]>=[a] @READONLY', ''],
    ['space before the equals sign', '@UVASSERT ="[h]>=[a]"', 'any'],
    ['space after the equals sign', '@UVASSERT= "[h]>=[a]"', ''],
    ['lower case tag', '@uvassert="[h]>=[a]"', 'any'],
    ['JSON, every key', $J(['assert' => '[h]=[a]', 'message' => 'm', 'blockSave' => 'hard', 'when' => "[t]<>''", 'caseSensitive' => true, 'exact' => true]), ''],
    ['JSON over several lines', "@UVASSERT={\n  \"assert\": \"[h]>=[a]\",\n  \"message\": \"two\\nlines\"\n}", ''],
    ['line break inside the condition', "@UVASSERT={\"assert\":\"[h]>=[a] and\\n[t]<>'z'\"}", ''],
    ['single quotes as JSON', "@UVASSERT={'assert':'[h]>=[a]'}", '/JSON does not parse/'],
    ['trailing comma', '@UVASSERT={"assert":"[h]>=[a]",}', '/JSON does not parse/'],
    ['unbalanced brace', '@UVASSERT={"assert":"[h]>=[a]"', '/JSON does not parse/'],
    ['curly quotes from a word processor', "@UVASSERT={\u{201C}assert\u{201D}:\u{201C}[h]>=[a]\u{201D}}", '/JSON does not parse/'],
    ['unknown key', $J(['assert' => '[h]>=[a]', 'colour' => 'red']), '/unknown @UVASSERT option\(s\): colour/'],
    ['key in other letter case', $J(['Assert' => '[h]>=[a]']), '/unknown @UVASSERT option\(s\): Assert/'],
    ['no assert', $J(['message' => 'm']), '/needs a non-empty "assert"/'],
    ['assert blank', $J(['assert' => '  ']), '/needs a non-empty "assert"/'],
    ['key given twice', '@UVASSERT={"assert":"[h]>=[a]","assert":"[h]<[a]"}', '/names "assert" twice/'],
];
foreach (['assert', 'message', 'blockSave', 'when'] as $k) foreach ([['number', 5], ['true', true], ['null', null], ['list', ['x']]] as list($n, $v)) {
    $T[] = ["$k is $n", $J([$k => $v] + ['assert' => '[h]>=[a]']), '/"' . $k . '"|must be a string|language/'];
}
foreach (['caseSensitive', 'exact'] as $k) foreach ([['text true', 'true'], ['1', 1], ['null', null], ['list', []]] as list($n, $v)) $T[] = ["$k is $n", $J(['assert' => '[h]=[a]', $k => $v]), '/"' . $k . '"/'];
foreach (['HARD', 'block', '', 'soft', 'true'] as $v) $T[] = ['blockSave ' . json_encode($v), $J(['assert' => '[h]>=[a]', 'blockSave' => $v]), '/blockSave/'];
$T = array_merge($T, [
    ['exact without = or <>', $J(['assert' => '[h]>=[a]', 'exact' => true]), '/"exact" makes/'],
    ['references without the setting', $J(['assert' => '[h]>={x}', 'references' => ['x' => ['field' => 'a']]]), '/./'],
    ['unknown field', '@UVASSERT="[h]>=[nope]"', '/not a field in this project/'],
    ['form status', '@UVASSERT="[enrol_complete]=2"', '/cannot read a form status/'],
    ['checkbox without a code', "@UVASSERT=\"[cb]='1'\"", '/is a checkbox/'],
    ['checkbox with a wrong code', "@UVASSERT=\"[cb(9)]='1'\"", '/has no choice code/'],
    ['code on a text field', "@UVASSERT=\"[a(1)]='1'\"", '/only checkbox fields/'],
    ['file field', "@UVASSERT=\"[fi]<>''\"", '/no comparable value/'],
    ['descriptive field', "@UVASSERT=\"[de]<>''\"", '/no comparable value/'],
    ['names no field', '@UVASSERT="1=0"', '/names no \[field\]/'],
    ['field against itself', '@UVASSERT="[h]=[h]"', '/with itself/'],
    ['the tag\'s own field against a number', '@UVASSERT="[h]>5"', ''],
    ['double equals sign', '@UVASSERT="[h]==[a]"', '/=/'],
    ['&&', '@UVASSERT="[h]>=[a] && [t]<>\'\'"', '/write "and"/'],
    ['||', '@UVASSERT="[h]>=[a] || [t]<>\'\'"', '/write "or"/'],
    ['!', '@UVASSERT="!([h]>=[a])"', '/write "not"/'],
    ['datediff', "@UVASSERT=\"datediff([d1],[d2],'d')>1\"", '/datediff/i'],
    ['sum()', '@UVASSERT="sum([h],[a])>1"', '/sum/'],
    ['round()', '@UVASSERT="round([h],1)>1"', '/round/'],
    ['mean()', '@UVASSERT="mean([h],[a])>1"', '/mean/'],
    ['if()', '@UVASSERT="if([h]>1,1,0)=1"', '/if/'],
    ['smart variable', "@UVASSERT=\"[record-name]<>''\"", '/./'],
    ['event reference, setting off', '@UVASSERT="[h]>=[enrol_arm_1][a]"', '/./'],
    ['piping in quotes', "@UVASSERT=\"[h]='[a]'\"", '/puts the field reference/'],
    ['field and text ordered', "@UVASSERT=\"[h]>='abc'\"", '/./'],
    ['date that is not in the calendar', "@UVASSERT=\"[d1]>='2024-02-31'\"", '/./'],
    ['date written day first', "@UVASSERT=\"[d1]>='31-01-2024'\"", '/./'],
    ['date against number field', '@UVASSERT="[d1]>=[h]"', '/./'],
    ['date against datetime, read by the day since 2.7.0', '@UVASSERT="[d1]>=[dt]"', ''],
    ['accented text', "@UVASSERT=\"[t]='Yaoundé'\"", '/printable ASCII/'],
    ['arithmetic, setting off', '@UVASSERT="[h]>=[a]*2"', '/Enable arithmetic/'],
    ['arithmetic, setting on', '@UVASSERT="[h]>=[a]*2"', '', ['enable-condition-arithmetic' => true]],
    ['arithmetic on text', '@UVASSERT="[h]>=[t]*2"', '/./', ['enable-condition-arithmetic' => true]],
    ['arithmetic on a date', '@UVASSERT="[d1]-[d2]>2"', '/./', ['enable-condition-arithmetic' => true]],
    ['divide by written zero', '@UVASSERT="[h]/0>2"', '/divides by zero/', ['enable-condition-arithmetic' => true]],
    ['500 characters', '@UVASSERT="' . str_pad("[h]>=[a]", 490, ' ') . " and 1=1\"", 'any'],
    ['condition of 10,000 characters', '@UVASSERT="' . $long(10000) . '"', '/limited to 500 characters|more than 20/'],
    ['unquoted condition of 10,000 characters', '@UVASSERT=' . $long(10000), '/./'],
    ['21 references', '@UVASSERT="' . implode(' and ', array_fill(0, 21, '[a]>1')) . '"', '/more than 20/'],
    ['11 brackets deep', '@UVASSERT="' . str_repeat('(', 11) . '[a]>1' . str_repeat(')', 11) . '"', '/nested more than 10/'],
    ['10 brackets deep', '@UVASSERT="' . str_repeat('(', 10) . '[a]>1' . str_repeat(')', 10) . '"', ''],
    ['100,000 opening brackets', '@UVASSERT="' . str_repeat('(', 100000) . '"', '/./'],
    ['message of 2,000 characters', $J(['assert' => '[h]>=[a]', 'message' => $big(2000)]), ''],
    ['message of 2,001 characters', $J(['assert' => '[h]>=[a]', 'message' => $big(2001)]), '/the most is 2000/'],
    ['NUL in the message', $J(['assert' => '[h]>=[a]', 'message' => "a\0b"]), 'any'],
    ['unfinished condition', '@UVASSERT="[h]>="', '/./'],
    ['a field alone', '@UVASSERT="[h]"', '/./'],
    ['unclosed bracket', '@UVASSERT="([h]>=[a]"', '/./'],
    ['unclosed field', '@UVASSERT="[h>=[a]"', '/./'],
    ['unclosed quote', "@UVASSERT=\"[t]='abc\"", '/./'],
    ['typographic quotes', "@UVASSERT=\"[t]=\u{2018}x\u{2019}\"", '/printable ASCII/'],
    ['not-equal sign', "@UVASSERT=\"[h]\u{2260}[a]\"", '/printable ASCII/'],
]);
$base = ['a' => ['visit', '', 'integer'], 'b' => ['visit', '', 'integer'], 't' => ['visit'], 'd1' => ['visit', '', 'date_dmy'], 'd2' => ['visit', '', 'date_ymd'], 'dt' => ['visit', '', 'datetime_ymd'],
    'cb' => ['visit', '', '', 'checkbox', '1, One | 2, Two'], 'fi' => ['visit', '', '', 'file'], 'de' => ['visit', '', '', 'descriptive']];
$jobs = []; $errs = [];
foreach ($T as $i => $c) {
    $m = ra_mod(ra_dict($base + ['h' => ['visit', $c[1], 'integer']]), ['1' => [351 => ['record_id' => '1', 'h' => '3', 'a' => '1']]], 'admin', null, $c[3] ?? []);
    $t0 = microtime(true);
    $p = ra_page($m, 'visit');
    $ms = (microtime(true) - $t0) * 1000;
    for ($try = 0; $try < 4 && $ms >= 100; $try++) {     // a busy machine, or a class loaded for the first time
        $m2 = ra_mod(ra_dict($base + ['h' => ['visit', $c[1], 'integer']]), ['1' => [351 => ['record_id' => '1', 'h' => '3', 'a' => '1']]], 'admin', null, $c[3] ?? []);
        $t0 = microtime(true); ra_page($m2, 'visit'); $ms = min($ms, (microtime(true) - $t0) * 1000);
    }
    $e = null; foreach ($p['cfg']['rules'] ?? [] as $r) if (in_array('h', $r['fields'] ?? [], true) && !empty($r['configError'])) $e = $r['configError'];
    $errs[$i] = $e;
    if ($c[2] === 'any') $ok = true;
    elseif ($c[2] === '') $ok = $e === null && ra_rule($p, 'h') !== null;
    else $ok = $e !== null && preg_match($c[2], $e) === 1;
    ra_check('setting: ' . $c[0], 'P1', 'page', true, $ok ?: ['error' => $e, 'rules' => count($p['cfg']['rules'] ?? [])]);
    ra_check('setting: ' . $c[0] . ' is read in under 100 ms', 'P1', 'page', true, $ms < 100 ?: round($ms, 1));
    if ($show) echo str_pad($c[0], 46), ' ', round($ms, 1), ' ms  ', $e === null ? (($p['cfg']['rules'] ?? []) ? 'accepted' : 'NO RULE') : substr($e, 0, 420), "\n";
    if ($e !== null) foreach (['form', 'survey'] as $ctx) {
        $m = ra_mod(ra_dict($base + ['h' => ['visit', $c[1], 'integer']]), ['1' => [351 => ['record_id' => '1', 'h' => '3', 'a' => '1']]], $ctx === 'form' ? 'clerk' : null, $ctx === 'form' ? ra_person(['visit' => '130', 'enrol' => '130']) : null, $c[3] ?? []);
        $jobs["$i.$ctx"] = ra_job(ra_page($m, 'visit', '1', $ctx)['cfg'], [['h', '3'], ['a', '1']]);
    }
}
foreach (ra_doms($jobs) as $k => $st) {
    list($i, $ctx) = explode('.', $k);
    $msg = ra_text($st[0]['fields']['h']['msg']);
    if ($ctx === 'form') ra_check('setting: ' . $T[$i][0] . ': a clerk sees an error on the field', 'P5', 'page', true, $msg !== null && $msg !== '' && $msg !== '(hidden)');
    else ra_check('setting: ' . $T[$i][0] . ': a respondent sees no technical text', 'P16', 'survey', false, (bool) preg_match('/@UVASSERT|\[h\]|JSON|assert/', (string) $msg));
    ra_check('setting: ' . $T[$i][0] . ': a broken rule holds no save', $ctx === 'form' ? 'P5' : 'P16', 'save', false, $st[0]['saveHeld']);
}
ra_done('rights_assert_config_php');
