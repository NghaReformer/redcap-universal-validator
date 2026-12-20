<?php
/**
 * uv_expect.php - run values through a rule with the module's own verdict
 * code, and optionally check the answer you expect.
 *
 *   php uv_expect.php [--arith] [--refs] [--today YYYY-MM-DD] '<tag>' '<case>' ['<case>' ...]
 *   php uv_expect.php [--arith] [--refs] [--today YYYY-MM-DD] -f cases.txt
 *
 * A case is "<input> [with <field>=<value>, ...] [=> <expected>]". Without
 * "=> <expected>" the verdict is printed and nothing is checked. In a file,
 * a line starting with @UV starts a rule; lines holding "=>" are its cases.
 *
 * What a case means, per tag (the result words are the ones printed):
 *   @UVALIDATE  <value>                 valid | valid: ID1, ID2 | refused: <reason>, ...
 *   @UVRANGE    <number> [with ...]     ok | soft-low | soft-high | hard-low | hard-high | not-a-number | blank
 *               growth rules give "ok, z 0.12" and read their inputs from "with" (dates Y-M-D)
 *   @UVDELTA    <value> from <earlier>  ok | up | down | blank | not-a-number | earlier-not-a-number
 *               (either side may be '' for a blank: '' from 60 => blank)
 *   @UVASSERT   with <values>           holds | violated
 *   @UVREQUIRED <value> [with ...]      ok | missing
 *   @UVWINDOW   <date> [with <from-field>=<date>]   ok | window-early | window-late | future | past | inert | unknown
 *               (today comes from --today, or "today=YYYY-MM-DD" in "with")
 *   @UVCONFIRM  <second> with <first-field>=<first>   match | differs | missing | none
 *   @UVEXISTS   with <entry values>     found | filtered   (tests the "where" of an entry)
 *   @UVCHOICES  with <values>           hide: 2, 3 | show: 1 | all shown
 * Any rule with a "when" answers "not-applicable" while its when is false.
 * Use '' for a blank value. Exit: 0 all expectations met, 1 a miss, 2 usage error.
 */
namespace INSPIRE\UniversalValidator;

require __DIR__ . '/lib/uvlib.php';
UvSkill::boot();

list($opts, $rest) = UvSkill::flags(array_slice($argv, 1));
$rules = [];   // [[tagText, [case, ...]], ...]
if ($opts['file'] !== null) {
    $text = $opts['file'] === '-' ? stream_get_contents(STDIN) : @file_get_contents($opts['file']);
    if ($text === false) { fwrite(STDERR, "cannot read {$opts['file']}\n"); exit(2); }
    $cur = null;
    foreach (preg_split('/\r\n|\n|\r/', $text) as $line) {
        $t = trim($line);
        if ($t === '' || $t[0] === '#') continue;
        if (strncmp($t, '@UV', 3) === 0) { if ($cur) $rules[] = $cur; $cur = [$t, []]; continue; }
        if ($cur === null) continue;
        if (strpos($t, '=>') !== false || preg_match('/^(\'\'|""|\S+)(\s+(with|from)\s+.*)?$/', $t) && $cur[1]) $cur[1][] = $t;
        elseif (!$cur[1]) $cur[0] .= "\n" . $t;
        else $cur[1][] = $t;
    }
    if ($cur) $rules[] = $cur;
} elseif ($rest) {
    $rules[] = [array_shift($rest), $rest];
}
if (!$rules) {
    fwrite(STDERR, "usage: php uv_expect.php [--arith] [--refs] [--today D] '<tag>' '<case>' ... | -f file\n");
    exit(2);
}

require_once __DIR__ . '/lib/verdicts.php';
list($gate, $verdict) = UvVerdicts::make($opts);
$norm = function ($s) { return preg_replace('/\s+/', ' ', trim((string) $s)); };

$miss = 0; $checked = 0;
// the result words per rule type, as listed in this file's header
$labels = [
    'single' => 'valid | refused: <reason>', 'pooled' => 'valid: ID1, ID2 | refused: <reason>', 'alternates' => 'valid | refused: <reason>',
    'range' => 'ok | soft-low | soft-high | hard-low | hard-high | not-a-number | blank (growth: "ok, z 0.12")',
    'delta' => 'ok | up | down | blank | not-a-number | earlier-not-a-number',
    'constraint' => 'holds | violated', 'required' => 'ok | missing',
    'window' => 'ok | window-early | window-late | future | past | inert | unknown',
    'confirm' => 'match | differs | missing | none', 'exists' => 'found | filtered', 'choices' => 'hide: 2, 3 | show: 1 | all shown',
];
foreach ($rules as list($tag, $cases)) {
    $frags = UvSkill::parse($tag, $opts);
    $errs = UvSkill::errors($frags);
    echo "\n" . preg_replace('/\s+/', ' ', $tag) . "\n";
    if ($frags === null || $errs) {
        echo '  REFUSED: ' . ($errs ? implode(' | ', $errs) : 'no tag found') . "\n";
        $miss++;
        continue;
    }
    if (count($frags) !== 1) { echo "  give one tag per rule here (this text holds " . count($frags) . ")\n"; $miss++; continue; }
    $frag = $frags[0];
    $hinted = false;
    foreach ($cases as $c) {
        $cut = strrpos($c, '=>');
        $input = $cut === false ? $c : substr($c, 0, $cut);
        $want = $cut === false ? null : $norm(substr($c, $cut + 2));
        try {
            $got = $verdict($frag, trim($input));
        } catch (\Throwable $e) {
            echo '  ERROR   ' . trim($input) . ' : ' . $e->getMessage() . "\n";
            $miss++;
            continue;
        }
        if ($want === null) { echo '  ' . trim($input) . '  =>  ' . $got . "\n"; continue; }
        $checked++;
        $ok = $norm($got) === $want;
        if (!$ok) $miss++;
        echo '  ' . ($ok ? 'PASS' : 'MISS') . '    ' . trim($input) . '  =>  ' . $got . ($ok ? '' : '   (expected ' . $want . ')') . "\n";
        // a miss is often a wrong result word, not a wrong rule: name the words this tag gives
        if (!$ok && !$hinted) {
            $hinted = true;
            $words = $labels[$frag['type'] ?? 'single'] ?? null;
            if ($words !== null) echo '          (this tag answers: ' . $words . '; any rule answers "not-applicable" while its "when" is false)' . "\n";
        }
    }
}
echo "\n" . $checked . ' expectation(s) checked, ' . $miss . " miss(es)\n";
exit($miss ? 1 : 0);
