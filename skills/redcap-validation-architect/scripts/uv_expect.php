<?php
/**
 * uv_expect.php - run values through a rule with the module's own verdict
 * code, and optionally check the answer you expect.
 *
 *   php uv_expect.php [--arith] [--refs] [--today YYYY-MM-DD] [--field <name>] '<tag>' '<case>' ['<case>' ...]
 *   php uv_expect.php [--arith] [--refs] [--today YYYY-MM-DD] [--field <name>] -f cases.txt   (or -f - for stdin)
 *
 * Flags go on the command line only. In a file, a line starting with @UV
 * starts a rule; lines holding "=>" are its cases; a line "field: <name>"
 * names the tagged field for the rules after it (as --field does); "#" lines
 * are comments. A case line starting with "--" is a usage error.
 *
 * A case is "<input> [with <field>=<value>, ...] [=> <expected>]". Without
 * "=> <expected>" the verdict is printed and nothing is checked. An expected
 * word with no ":" matches a verdict that starts with it and a ":", so
 * "refused" matches "refused: format" and "valid" matches "valid: ID1, ID2".
 *
 * --field <name> binds the tested value to the field the tag is on: the case
 * input is then also that field's value in every condition the rule reads
 * ("when", "assert", "where"; for @UVDELTA the value before "from"). Give it
 * whenever a condition reads the tagged field itself, as in
 *   --field dm_height '@UVRANGE={..., "when":"[dm_height]<>'0'"}' '0 => not-applicable'
 * Without it a condition sees the field only through "with". A "with" that
 * gives the tagged field another value than the input prints a WARNING (the
 * input is used). @UVASSERT without --field reads only "with": text before
 * "with" prints a WARNING that it is ignored.
 *
 * What a case means, per tag (the result words are the ones printed):
 *   @UVALIDATE  <value>                 valid | valid: ID1, ID2 | refused: <reason>, ...
 *               reasons, single value: format | check-character | too-long
 *               pooled: no-id | check-character | junk | duplicate | count
 *   @UVRANGE    <number> [with ...]     ok | soft-low | soft-high | hard-low | hard-high | not-a-number | blank
 *               growth rules give "ok, z 0.12" and read their inputs from "with" (dates Y-M-D)
 *   @UVDELTA    <value> from <earlier>  ok | up | down | blank | not-a-number | earlier-not-a-number
 *               (either side may be '' for a blank: '' from 60 => blank)
 *   @UVASSERT   with <values>           holds | violated
 *   @UVREQUIRED <value> [with ...]      ok | missing
 *   @UVWINDOW   <date> [with <from-field>=<date>]   ok | window-early | window-late | future | past | inert | unknown
 *               (today comes from --today, or "today=YYYY-MM-DD" in "with").
 *               A blank value is inert. A blank "from" switches the window off:
 *               inert when the rule has no notFuture/notPast, else those are
 *               still checked (ok, future or past).
 *   @UVCONFIRM  <second> with <first-field>=<first>   match | differs | missing | none
 *   @UVEXISTS   with <entry values>     found | filtered   (tests the "where" of an entry)
 *   @UVCHOICES  with <values>           hide: 2, 3 | show: 1 | all shown
 * Any rule with a "when" answers "not-applicable" while its when is false.
 * @UVUNIQUE, @UVCOUNTER, @UVWRITEONCE, @UVJUSTIFY and @UVEXISTS without
 * "where" need saved records: their cases print SKIP (test on a REDCap test
 * project) and are not misses.
 * Use '' for a blank value. Exit: 0 no miss, 1 a miss, 2 usage error.
 */
namespace INSPIRE\UniversalValidator;

require __DIR__ . '/lib/uvlib.php';
UvSkill::boot();

$usage = function ($why) {
    fwrite(STDERR, ($why === '' ? '' : $why . "\n") . "usage: php uv_expect.php [--arith] [--refs] [--today D] [--field name] '<tag>' '<case>' ... | -f file\n");
    exit(2);
};
list($opts, $rest) = UvSkill::flags(array_slice($argv, 1));
$rules = [];   // [[tagText, [case, ...], field], ...]
if ($opts['file'] !== null) {
    $text = $opts['file'] === '-' ? stream_get_contents(STDIN) : @file_get_contents($opts['file']);
    if ($text === false) { fwrite(STDERR, "cannot read {$opts['file']}\n"); exit(2); }
    $cur = null;
    $field = $opts['field'];
    foreach (preg_split('/\r\n|\n|\r/', $text) as $no => $line) {
        $t = trim($line);
        if ($t === '' || $t[0] === '#') continue;
        if (preg_match('/^field:\s*(\S*)$/i', $t, $m)) { if ($cur) { $rules[] = $cur; $cur = null; } $field = $m[1] === '' ? null : $m[1]; continue; }
        if (strncmp($t, '--', 2) === 0) $usage('line ' . ($no + 1) . ': "' . $t . '" looks like a flag. Flags go on the command line, not in the case file.');
        if (strncmp($t, '@UV', 3) === 0) { if ($cur) $rules[] = $cur; $cur = [$t, [], $field]; continue; }
        if ($cur === null) continue;
        if (strpos($t, '=>') !== false || preg_match('/^(\'\'|""|\S+)(\s+(with|from)\s+.*)?$/', $t) && $cur[1]) $cur[1][] = $t;
        elseif (!$cur[1]) $cur[0] .= "\n" . $t;
        else $cur[1][] = $t;
    }
    if ($cur) $rules[] = $cur;
} elseif ($rest) {
    $rules[] = [array_shift($rest), $rest, $opts['field']];
}
if (!$rules) $usage('');

require_once __DIR__ . '/lib/verdicts.php';
list($gate, $verdict) = UvVerdicts::make($opts);
$norm = function ($s) { return preg_replace('/\s+/', ' ', trim((string) $s)); };
// "refused" matches "refused: format": an expectation equal to the part before ':'
$meets = function ($want, $got) use ($norm) {
    $got = $norm($got);
    return $want === $got || (strpos($want, ':') === false && strpos($got, $want . ':') === 0);
};

$miss = 0; $checked = 0; $skipped = 0;
// the result words per rule type, as listed in this file's header
$labels = [
    'single' => 'valid | refused: <reason> (format, check-character, too-long)',
    'pooled' => 'valid: ID1, ID2 | refused: <reasons> (no-id, check-character, junk, duplicate, count)',
    'range' => 'ok | soft-low | soft-high | hard-low | hard-high | not-a-number | blank (growth: "ok, z 0.12")',
    'delta' => 'ok | up | down | blank | not-a-number | earlier-not-a-number',
    'constraint' => 'holds | violated', 'required' => 'ok | missing',
    'window' => 'ok | window-early | window-late | future | past | inert | unknown',
    'confirm' => 'match | differs | missing | none', 'exists' => 'found | filtered', 'choices' => 'hide: 2, 3 | show: 1 | all shown',
];
foreach ($rules as list($tag, $cases, $field)) {
    $frags = UvSkill::parse($tag, $opts);
    $errs = UvSkill::errors($frags);
    echo "\n" . preg_replace('/\s+/', ' ', $tag) . ($field !== null ? '   (field ' . $field . ')' : '') . "\n";
    if ($frags === null || $errs) {
        echo '  REFUSED: ' . ($errs ? implode(' | ', $errs) : 'no tag found') . "\n";
        $hint = UvSkill::quoteHint($tag);
        if ($hint !== null) echo '  hint: ' . $hint . "\n";
        $miss++;
        continue;
    }
    if (count($frags) !== 1) { echo "  give one tag per rule here (this text holds " . count($frags) . ")\n"; $miss++; continue; }
    $frag = $frags[0];
    $gap = UvVerdicts::offlineGap($frag);
    $hinted = false;
    foreach ($cases as $c) {
        $cut = strrpos($c, '=>');
        $input = trim($cut === false ? $c : substr($c, 0, $cut));
        $want = $cut === false ? null : $norm(substr($c, $cut + 2));
        if ($gap !== null) { echo '  SKIP    ' . $input . '  : ' . $gap . "\n"; $skipped++; continue; }
        try {
            $got = $verdict($frag, $input, $field, $warn);
        } catch (\Throwable $e) {
            echo '  ERROR   ' . $input . ' : ' . $e->getMessage() . "\n";
            $miss++;
            continue;
        }
        foreach ($warn as $w) echo '  WARNING ' . $input . ' : ' . $w . "\n";
        if ($want === null) { echo '  ' . $input . '  =>  ' . $got . "\n"; continue; }
        $checked++;
        $ok = $meets($want, $got);
        if (!$ok) $miss++;
        echo '  ' . ($ok ? 'PASS' : 'MISS') . '    ' . $input . '  =>  ' . $got . ($ok ? '' : '   (expected ' . $want . ')') . "\n";
        // a miss is often a wrong result word, not a wrong rule: name the words this tag gives
        if (!$ok && !$hinted) {
            $hinted = true;
            $words = $labels[$frag['type'] ?? 'single'] ?? null;
            if ($words !== null) echo '          (this tag answers: ' . $words . '; any rule answers "not-applicable" while its "when" is false)' . "\n";
        }
    }
}
echo "\n" . $checked . ' expectation(s) checked, ' . $miss . ' miss(es), ' . $skipped . " skipped\n";
exit($miss ? 1 : 0);
