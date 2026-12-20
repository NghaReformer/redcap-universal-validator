<?php
/**
 * tests/skill_php.php - the redcap-validation-architect agent skill
 * (skills/redcap-validation-architect) stays true to the module.
 *
 *  1. Every tag written as inline code with a value (`@UVxxx=...`) in the
 *     skill's hand-written files parses with the module's parser (with both
 *     project settings on, since those files mention tags that need them).
 *  2. The worked examples: each *_after.csv lints clean against the
 *     dictionary and differs from *_before.csv only in Field Annotation; each
 *     *_cases.txt meets every expectation.
 *  3. The scripts: uv_lint refuses a broken tag and names the valid keys,
 *     uv_lint_dictionary --compare refuses an added field and a changed label.
 *  4. The evaluation set's reference answers pass the grader (33 of 33), so
 *     every evaluation task is solvable and graded by the module's own code.
 *
 * Run: php tests/skill_php.php      (tools/build_skill.py --check runs in CI too)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
$skill = $root . '/skills/redcap-validation-architect';
$n = 0; $fail = 0;
$check = function ($label, $cond) use (&$n, &$fail) { $n++; if (!$cond) { $fail++; fwrite(STDERR, "FAIL: $label\n"); } };
$run = function ($cmd, &$out = null) { $out = []; exec($cmd . ' 2>&1', $out, $code); return $code; };
$php = escapeshellarg(PHP_BINARY);
$s = function ($p) use ($skill) { return escapeshellarg($skill . '/' . $p); };

// 1. inline tags in the hand-written files
$hand = ['SKILL.md', 'references/choosing-a-tag.md', 'references/worked-examples.md', 'references/dictionary-editing.md',
         'references/enforcement-and-coverage.md'];
$tags = [];
foreach ($hand as $f) {
    $text = file_get_contents("$skill/$f");
    $check("$f exists", $text !== false);
    if (preg_match_all('/`(@UV[A-Z]+=[^`]+)`/', (string) $text, $m)) {
        foreach ($m[1] as $t) if (strpos($t, '...') === false) $tags[] = [$f, $t];
    }
    // a line of several tags in a fenced block
    if (preg_match_all('/```text\n(@UV[^\n]+)\n```/', (string) $text, $m2)) foreach ($m2[1] as $t) $tags[] = [$f, $t];
}
$check('the hand-written files hold tags to check (got ' . count($tags) . ')', count($tags) >= 30);
$tmp = tempnam(sys_get_temp_dir(), 'uvskill');
file_put_contents($tmp, implode("\n\n", array_map(function ($x) { return $x[1]; }, $tags)) . "\n");
$code = $run("$php " . $s('scripts/uv_lint.php') . " --arith --refs -f " . escapeshellarg($tmp), $out);
$check('every inline tag of the hand-written files parses: ' . implode(' / ', array_slice(array_filter($out, function ($l) { return strpos($l, 'REFUSED') === 0 || strpos($l, '  error') === 0; }), 0, 6)), $code === 0);
unlink($tmp);

// SKILL.md frontmatter: the two fields every agent requires, and a size every agent loads
$md = file_get_contents("$skill/SKILL.md");
$check('SKILL.md names the skill as its folder', preg_match('/^---\nname: redcap-validation-architect\ndescription: .{100,1024}\n---\n/s', $md) === 1);
$check('SKILL.md frontmatter has only name and description', preg_match('/^---\n(?:name|description): [^\n]*\n(?:name|description): [^\n]*\n---\n/', $md) === 1);
$check('SKILL.md is under 24,000 bytes (Antigravity preloads at most that)', strlen($md) < 24000);

// 2. worked examples
foreach (glob("$skill/examples/*_before.csv") as $before) {
    $name = basename($before, '_before.csv');
    $after = "$skill/examples/{$name}_after.csv";
    $code = $run("$php " . $s('scripts/uv_lint_dictionary.php') . ' ' . escapeshellarg($after) . ' --compare ' . escapeshellarg($before), $out);
    $check("example $name lints clean and changes only Field Annotation: " . implode(' / ', $out), $code === 0);
    $code = $run("$php " . $s('scripts/uv_expect.php') . ' -f ' . escapeshellarg("$skill/examples/{$name}_cases.txt"), $out);
    $check("example $name: every case meets its expectation: " . implode(' / ', array_filter($out, function ($l) { return strpos($l, 'MISS') !== false || strpos($l, 'ERROR') !== false; })), $code === 0);
    $check("example $name has cases", preg_match('/(\d+) expectation\(s\) checked/', end($out), $mm) === 1 && (int) $mm[1] >= 8);
}

// 3. scripts refuse what they must
$code = $run("$php " . $s('scripts/uv_lint.php') . " '@UVWINDOW={\"after\":\"[enrol]\"}'", $out);
$check('uv_lint refuses an unknown key and lists the valid ones', $code === 1 && strpos(implode("\n", $out), 'valid: from, window') !== false);
$code = $run("$php " . $s('scripts/uv_lint.php') . " '@UVVALIDATE=3736'", $out);
$check('uv_lint names a misspelled tag', $code === 1 && strpos(implode("\n", $out), 'is not a tag of this module') !== false);
$code = $run("$php " . $s('scripts/uv_expect.php') . " '@UVALIDATE=verhoeff' '123451 => valid' '12345 => refused: check-character'", $out);
$check('uv_expect: Verhoeff verdicts', $code === 0);
$code = $run("$php " . $s('scripts/uv_expect.php') . " '@UVDELTA={\"vs\":\"[w0]\",\"maxPct\":10}' \"'' from 60 => blank\" \"70 from '' => blank\" '70 from 60 => up' '62 from 60 => ok'", $out);
$check('uv_expect: a blank side of @UVDELTA is blank, as in the module', $code === 0);
$code = $run("$php " . $s('scripts/uv_make_id.php') . ' 3736 ST1-00359', $out);
$check('uv_make_id mints ST1-003590', $code === 0 && strpos($out[0] ?? '', 'ST1-003590') === 0);
$rows = array_map('str_getcsv', file("$skill/examples/growth_zscores_after.csv", FILE_IGNORE_NEW_LINES));
$rows[2][4] = 'Changed label';
$rows[] = array_merge(['extra', 'visit', '', 'text', 'Extra'], array_fill(0, 13, ''));
$bad = tempnam(sys_get_temp_dir(), 'uvdd');
$h = fopen($bad, 'w'); foreach ($rows as $r) fputcsv($h, $r, ',', '"', ''); fclose($h);
$code = $run("$php " . $s('scripts/uv_lint_dictionary.php') . ' ' . escapeshellarg($bad) . ' --compare ' . $s('examples/growth_zscores_before.csv'), $out);
$all = implode("\n", $out);
$check('--compare refuses a changed label and an added field', $code === 1 && strpos($all, 'Field Label') !== false && strpos($all, 'new field "extra"') !== false);
$code = $run("$php " . $s('scripts/uv_lint_dictionary.php') . ' ' . escapeshellarg($bad) . ' --compare ' . $s('examples/growth_zscores_before.csv') . ' --allow-new-fields extra', $out);
$check('--allow-new-fields admits an agreed field, the label change still fails', $code === 1 && strpos(implode("\n", $out), 'new field') === false);
unlink($bad);

// 4. the evaluation set is solvable and graded by the module's code
$code = $run("$php " . escapeshellarg("$root/tools/skill_evals/grade.php") . ' ' . escapeshellarg("$root/tools/skill_evals/reference_answers"), $out);
$check('reference answers pass every evaluation task: ' . end($out), $code === 0);

echo "skill_php: $n checks, $fail failure(s)\n";
exit($fail ? 1 : 0);
