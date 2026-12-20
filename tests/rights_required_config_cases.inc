<?php
// Cases of rights_required_config_php.php. Runs inside the stubs of rights_required_php.php.
use INSPIRE\UniversalValidator\Logic;

$designer = ['forms' => ['enrol' => '130', 'visit' => '130', 'secret' => '130'], 'design' => 1, 'group_id' => null, 'expiration' => ''];
$base = [
    'record_id' => f('enrol'),
    'other'     => f('enrol', '', '', 'radio', '1, Yes | 0, No'),
    'a'         => f('visit', '', '', 'radio', '1, Yes | 0, No | 9, NA'),
    'b'         => f('visit'),
    'num'       => f('visit', '', '', 'text', '', 'number'),
    'day'       => f('visit', '', '', 'text', '', 'date_dmy'),
    'cb'        => f('visit', '', '', 'checkbox', '1, X | 2, Y'),
    'calc1'     => f('visit', '', '', 'calc', '[num]*2'),
    'up'        => f('visit', '', '', 'file'),
];
/** [config error or null, rule] for an annotation on field q of form visit. */
$ruleFor = function ($ann, array $settings = []) use ($base, $designer) {
    $m = mod('dora', $designer, ['1' => [351 => ['record_id' => '1', 'visit_complete' => '2']]], $base + ['q' => f('visit', $ann)]);
    $m->projectSettings = $settings + $m->projectSettings;
    $p = page($m);
    $r = ruleOf($p['cfg'], 'q');
    return [$r['configError'] ?? null, $r];
};
// ---- forms that must work: [annotation, values on the page, required?] ------------------------------
$ok = [
    ['@UVREQUIRED', [], true],
    ['@uvrequired', [], true],
    ["@UVREQUIRED\n", [], true],
    ['note before @UVREQUIRED note after', [], true],
    ['@UVREQUIRED={}', [], true],
    ['@UVREQUIRED = {"blockSave":"hard"}', [], true],
    ["@UVREQUIRED=\n{\"blockSave\":\"hard\"}", [], true],
    ["@UVREQUIRED=\"[a]='1'\"", ['a' => '1'], true],
    ["@UVREQUIRED=\"[a]='1'\"", ['a' => '0'], false],
    ["@UVREQUIRED=\"[a]='1'\"", ['a' => ''], false],
    ["@UVREQUIRED='[a]=\"1\"'", ['a' => '1'], true],
    ["@UVREQUIRED=[a]='1'", ['a' => '1'], true],
    ["@UVREQUIRED=[a]='1' and [b]<>''", ['a' => '1', 'b' => ''], false],
    ["@UVREQUIRED=[a]='1' and [b]<>''", ['a' => '1', 'b' => 'x'], true],
    ["@UVREQUIRED=[a]='1' (ask the nurse)", ['a' => '1'], true],
    ["@UVREQUIRED=[a] = 1", ['a' => '1'], true],
    ["@UVREQUIRED=[a] != '1'", ['a' => '0'], true],
    ["@UVREQUIRED=[a] <> '1'", ['a' => ''], true],
    ["@UVREQUIRED=\"[num]>5\"", ['num' => '6'], true],
    ["@UVREQUIRED=\"[num]>5\"", ['num' => '5'], false],
    ["@UVREQUIRED=\"[num]>5\"", ['num' => ''], false],
    ["@UVREQUIRED=\"[num]<5\"", ['num' => ''], false],
    ["@UVREQUIRED=\"[num]>=5\"", ['num' => '5.0'], true],
    ["@UVREQUIRED=\"[num]<=5\"", ['num' => '05'], true],
    ["@UVREQUIRED=\"[num]>=5\"", ['num' => '10'], true],
    ["@UVREQUIRED=\"not([num]>5)\"", ['num' => '3'], true],
    ["@UVREQUIRED=\"not([num]>5)\"", ['num' => ''], false],
    ["@UVREQUIRED=\"[cb(1)]='1'\"", ['cb' => ['1' => '1', '2' => '0']], true],
    ["@UVREQUIRED=\"[cb(1)]='0'\"", ['cb' => ['1' => '0', '2' => '1']], true],
    ["@UVREQUIRED=\"[cb(1)]='1' or [cb(2)]='1'\"", ['cb' => ['1' => '0', '2' => '1']], true],
    ["@UVREQUIRED=\"[day]>='2026-01-01'\"", ['day' => '2026-02-01'], true],
    ["@UVREQUIRED=\"[day]>='2026-01-01'\"", ['day' => '2025-12-31'], false],
    ["@UVREQUIRED=\"[a]='1' AND ([b]='x' OR [b]='y') AND NOT [num]='3'\"", ['a' => '1', 'b' => 'Y', 'num' => '4'], true],
    ["@UVREQUIRED={\"when\":\"[b]='yes'\"}", ['b' => 'YES'], true],
    ["@UVREQUIRED={\"when\":\"[b]='yes'\",\"caseSensitive\":true}", ['b' => 'YES'], false],
    ["@UVREQUIRED={\"when\":\"[a]='1'\",\"message\":\"x\",\"blockSave\":\"off\"}", ['a' => '1'], true],
    ["@UVREQUIRED={\"when\":\"[calc1]>10\"}", ['calc1' => '12'], true],
    ["@UVREQUIRED={\"when\":\"[q]=''\"}", [], true],
];
foreach ($ok as list($ann, $v, $want)) {
    list($err, $r) = $ruleFor($ann);
    $got = $err !== null || $r === null ? 'error: ' . ($err ?? 'no rule') : (!isset($r['whenAst']) ? true
        : Logic::evaluate($r['whenAst'], $v, Logic::BLANK_INERT, !empty($r['caseSensitive']), ['num' => 'dot', 'calc1' => 'dot']));
    is('form: ' . str_replace("\n", '\n', $ann) . ' with ' . json_encode($v), 'P3 designer, no group', 'page', $want, $got, 'tests/rights_required_config_php.php');
}
// ---- forms that must be refused, with words that say what to fix --------------------------------------
// [annotation, words the message must hold]
$bad = [
    ['@UVREQUIRED=', ['nothing after it', 'alone']],
    ['@UVREQUIRED= @CHARLIMIT=5', ['nothing after it']],
    ['@UVREQUIRED=""', ['nothing after it']],
    ["@UVREQUIRED=' '", ['nothing after it']],
    ['@UVREQUIRED={"when":""}', ['when', 'empty']],
    ['@UVREQUIRED=true', ['condition']],
    ['@UVREQUIRED=hard', ['condition']],
    ['@UVREQUIRED="hard"', ['condition']],
    ["@UVREQUIRED={'blockSave':'hard'}", ['double quotes']],
    ['@UVREQUIRED={"blockSave":"hard",}', ['JSON']],
    ['@UVREQUIRED={"blockSave":"hard"', ['JSON']],
    ['@UVREQUIRED=["hard"]', null],
    ['@UVREQUIRED={"blockSave":"HARD"}', ['blockSave', 'off', 'confirm', 'hard']],
    ['@UVREQUIRED={"blockSave":"block"}', ['blockSave', 'off', 'confirm', 'hard']],
    ['@UVREQUIRED={"blockSave":true}', ['blockSave']],
    ['@UVREQUIRED={"blockSave":null}', ['blockSave']],
    ['@UVREQUIRED={"blocksave":"hard"}', ['blocksave']],
    ['@UVREQUIRED={"blockSave":"hard","blockSave":"off"}', ['twice']],
    ['@UVREQUIRED={"when":null}', ['when', 'string']],
    ['@UVREQUIRED={"when":1}', ['when', 'string']],
    ['@UVREQUIRED={"when":["[a]=1"]}', ['when', 'string']],
    ['@UVREQUIRED={"message":5}', ['message', 'string']],
    ['@UVREQUIRED={"message":null}', ['message']],
    ['@UVREQUIRED={"message":["x"]}', ['message']],
    ['@UVREQUIRED={"message":{"fr":""}}', ['fr', 'non-empty']],
    ['@UVREQUIRED={"message":{"fr":"a","FR":"b"}}', ['twice']],
    ['@UVREQUIRED={"caseSensitive":"yes"}', ['caseSensitive', 'true']],
    ['@UVREQUIRED={"pattern":"x"}', ['pattern']],
    ['@UVREQUIRED={"scope":"dag"}', ['scope']],
    ["@UVREQUIRED=\"[nope]='1'\"", ['nope']],
    ["@UVREQUIRED=\"[cb]='1'\"", ['cb']],
    ["@UVREQUIRED=\"[cb(7)]='1'\"", ['7']],
    ["@UVREQUIRED=\"[up]<>''\"", ['up']],
    ["@UVREQUIRED=\"[visit_complete]='2'\"", ['visit_complete']],
    ["@UVREQUIRED=\"[a]='1' && [b]='x'\"", ['and']],
    ["@UVREQUIRED=\"[a]='1' and\"", null],
    ["@UVREQUIRED=\"([a]='1'\"", null],
    ["@UVREQUIRED=\"datediff([day],'today','d')>3\"", ['datediff']],
    ["@UVREQUIRED=\"[record-name]='1'\"", ['smart variables']],
    ["@UVREQUIRED=\"[enrolment_arm_1][a]='1'\"", ['references']],
    ["@UVREQUIRED=\"[num]+1>3\"", ['arithmetic']],
    ["@UVREQUIRED=[a]='1' if [b] = 9", ['quotes']],
    ["@IF([a]='1', @UVREQUIRED, '')", ['@IF']],
    ["@UVREQUIRED=\"[a]='1'\" @UVREQUIRED=\"[a]='1'\"", null],
    ['@UVREQUIRED @UVREQUIRED={"blockSave":"hard"}', null],
    ["@UVREQUIRED={\"when\":\"[a]='1' and [b]='2'\"} @UVREQUIRED={\"when\":\"([b]='2') AND [a]='1'\",\"blockSave\":\"hard\"}", null],
    ['@UVREQUIRED={"when":"' . str_repeat("[a]='1' or ", 60) . "[a]='1'\"}", ['500']],
];
foreach ($bad as list($ann, $words)) {
    list($err, $r) = $ruleFor($ann);
    if ($SHOW) echo str_pad(substr(str_replace("\n", '\n', $ann), 0, 70), 72) . ' | ' . ($err ?? ('NO ERROR: ' . substr(json_encode($r), 0, 160))) . "\n";
    $miss = [];
    foreach ($words ?? [] as $w) if ($err === null || stripos($err, $w) === false) $miss[] = $w;
    // the same tag twice is one rule
    if ($words === null) continue;
    is('refused: ' . substr($ann, 0, 90), 'P3 designer, no group', 'page', [], $err === null ? ['no error at all'] : $miss, (string) $err);
}
// ---- the settings dialog: the same rule typed there ------------------------------------------------------
foreach ($argv as $a) if (strpos($a, '--matrix=') === 0) {
    $fh = fopen(substr($a, 9), 'w');
    foreach ($rows as $row) fputcsv($fh, $row, ',', '"', '');
    fclose($fh);
}
echo "rights_required_config_php: $n checks, $fail failure(s)\n";
exit($fail ? 1 : 0);
