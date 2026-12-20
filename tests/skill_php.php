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
// argv as an array, no shell: cmd.exe keeps single quotes and escapeshellarg() drops
// double quotes on Windows, so a quoted @UV tag would not reach the script intact.
$run = function (array $argv, &$out = null) {
    $proc = proc_open(array_merge([PHP_BINARY], $argv), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    fclose($pipes[0]);
    $text = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $code = proc_close($proc);
    $out = preg_split('/\r?\n/', rtrim((string) $text, "\r\n"));
    if ($out === ['']) $out = [];
    return $code;
};
$s = function ($p) use ($skill) { return $skill . '/' . $p; };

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
$code = $run([$s('scripts/uv_lint.php'), '--arith', '--refs', '-f', $tmp], $out);
$check('every inline tag of the hand-written files parses: ' . implode(' / ', array_slice(array_filter($out, function ($l) { return strpos($l, 'REFUSED') === 0 || strpos($l, '  error') === 0; }), 0, 6)), $code === 0);
unlink($tmp);

// SKILL.md frontmatter: the two fields every agent requires, and a size every agent loads
$md = file_get_contents("$skill/SKILL.md");
$check('SKILL.md names the skill as its folder', preg_match('/^---\nname: redcap-validation-architect\ndescription: .{100,1024}\n---\n/s', $md) === 1);
$check('SKILL.md frontmatter has only name and description', preg_match('/^---\n(?:name|description): [^\n]*\n(?:name|description): [^\n]*\n---\n/', $md) === 1);
$check('SKILL.md is under 24,000 bytes (Antigravity preloads at most that)', strlen($md) < 24000);
// skill-authoring guidance (agentskills.io specification; Claude's skill best practices)
preg_match('/^description: (.*)$/m', $md, $dm);
$desc = $dm[1] ?? '';
$check('description is in the third person ("Designs ..."), never "I" or "you"', preg_match('/^[A-Z][a-z]+s\b/', $desc) === 1 && !preg_match('/\b(I|you|You)\b/', $desc));
$check('description is a plain YAML scalar (no ": " or " #", which break the frontmatter)', strpos($desc, ': ') === false && strpos($desc, ' #') === false);
$check('description says when to use the skill', preg_match('/\bUse (it )?(when|whenever)\b/', $desc) === 1);
$check('name is lowercase, digits and single hyphens, at most 64 characters', preg_match('/^name: ([a-z0-9]+(-[a-z0-9]+)*)$/m', $md, $nm) === 1 && strlen($nm[1]) <= 64);
$body = preg_replace('/^---\n.*?\n---\n/s', '', $md);
$check('SKILL.md body is under 500 lines (got ' . substr_count($body, "\n") . ')', substr_count($body, "\n") < 500);
$refs = [];
$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$skill/references", \FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) if (substr($f->getFilename(), -3) === '.md') $refs[] = str_replace('\\', '/', substr($f->getPathname(), strlen($skill) + 1));
sort($refs);
$noToc = array_filter($refs, function ($r) use ($skill) {
    $t = file_get_contents("$skill/$r");
    return substr_count($t, "\n") > 100 && $r !== 'references/INDEX.md' && strpos($t, "\n## Contents\n") === false;
});
$check('every reference file over 100 lines opens with a Contents list: ' . implode(', ', $noToc), !$noToc);
$unnamed = array_filter($refs, function ($r) use ($md) {
    return strpos($md, $r) === false && !(strpos($r, 'references/tags/') === 0 && strpos($md, 'references/tags/<tag>.md') !== false);
});
$check('SKILL.md names every reference file directly (one level deep): ' . implode(', ', $unnamed), !$unnamed);
$check('SKILL.md uses forward slashes in paths', !preg_match('/[a-z_]+\\\\[a-z_]+\.(md|php|csv)/', $md));

// 2. worked examples
foreach (glob("$skill/examples/*_before.csv") as $before) {
    $name = basename($before, '_before.csv');
    $after = "$skill/examples/{$name}_after.csv";
    $code = $run([$s('scripts/uv_lint_dictionary.php'), $after, '--compare', $before], $out);
    $check("example $name lints clean and changes only Field Annotation: " . implode(' / ', $out), $code === 0);
    $code = $run([$s('scripts/uv_expect.php'), '-f', "$skill/examples/{$name}_cases.txt"], $out);
    $check("example $name: every case meets its expectation: " . implode(' / ', array_filter($out, function ($l) { return strpos($l, 'MISS') !== false || strpos($l, 'ERROR') !== false; })), $code === 0);
    $check("example $name has cases", preg_match('/(\d+) expectation\(s\) checked/', end($out), $mm) === 1 && (int) $mm[1] >= 8);
}

// 3. scripts refuse what they must
$code = $run([$s('scripts/uv_lint.php'), '@UVWINDOW={"after":"[enrol]"}'], $out);
$check('uv_lint refuses an unknown key and lists the valid ones', $code === 1 && strpos(implode("\n", $out), 'valid: from, window') !== false);
$code = $run([$s('scripts/uv_lint.php'), '@UVVALIDATE=3736'], $out);
$check('uv_lint names a misspelled tag', $code === 1 && strpos(implode("\n", $out), 'is not a tag of this module') !== false);
$code = $run([$s('scripts/uv_expect.php'), '@UVALIDATE=verhoeff', '123451 => valid', '12345 => refused: check-character'], $out);
$check('uv_expect: Verhoeff verdicts', $code === 0);
$code = $run([$s('scripts/uv_expect.php'), '@UVDELTA={"vs":"[w0]","maxPct":10}', "'' from 60 => blank", "70 from '' => blank", '70 from 60 => up', '62 from 60 => ok'], $out);
$check('uv_expect: a blank side of @UVDELTA is blank, as in the module', $code === 0);
$code = $run([$s('scripts/uv_expect.php'), '--today', '2026-12-20', '@UVWINDOW={"from":"[a]","window":[0,14]}', "'' with a=2026-01-01 => blank"], $out);
$check('uv_expect: after a miss it names the result words of the tag', $code === 1 && strpos(implode("\n", $out), 'this tag answers: ok | window-early') !== false);
$code = $run([$s('scripts/uv_make_id.php'), '3736', 'ST1-00359'], $out);
$check('uv_make_id mints ST1-003590', $code === 0 && strpos($out[0] ?? '', 'ST1-003590') === 0);
$rows = array_map('str_getcsv', file("$skill/examples/growth_zscores_after.csv", FILE_IGNORE_NEW_LINES));
$rows[2][4] = 'Changed label';
$rows[] = array_merge(['extra', 'visit', '', 'text', 'Extra'], array_fill(0, 13, ''));
$bad = tempnam(sys_get_temp_dir(), 'uvdd');
$h = fopen($bad, 'w'); foreach ($rows as $r) fputcsv($h, $r, ',', '"', ''); fclose($h);
$code = $run([$s('scripts/uv_lint_dictionary.php'), $bad, '--compare', $s('examples/growth_zscores_before.csv')], $out);
$all = implode("\n", $out);
$check('--compare refuses a changed label and an added field', $code === 1 && strpos($all, 'Field Label') !== false && strpos($all, 'new field "extra"') !== false);
$code = $run([$s('scripts/uv_lint_dictionary.php'), $bad, '--compare', $s('examples/growth_zscores_before.csv'), '--allow-new-fields', 'extra'], $out);
$check('--allow-new-fields admits an agreed field, the label change still fails', $code === 1 && strpos(implode("\n", $out), 'new field') === false);
unlink($bad);

// guardrails: an action tag lost from an annotation fails; changes are listed; new save holds are named
$b = array_map('str_getcsv', file("$skill/examples/growth_zscores_before.csv", FILE_IGNORE_NEW_LINES));
$a = array_map('str_getcsv', file("$skill/examples/growth_zscores_after.csv", FILE_IGNORE_NEW_LINES));
$b[2][17] = '@HIDDEN-SURVEY';          // sex had an action tag before ...
$a[2][17] = '@UVREQUIRED={"blockSave":"hard"}';   // ... and the edit dropped it
$fb = tempnam(sys_get_temp_dir(), 'uvb'); $fa = tempnam(sys_get_temp_dir(), 'uva');
foreach ([[$fb, $b], [$fa, $a]] as list($f, $rs)) { $h = fopen($f, 'w'); foreach ($rs as $r) fputcsv($h, $r, ',', '"', ''); fclose($h); }
$code = $run([$s('scripts/uv_lint_dictionary.php'), $fa, '--compare', $fb], $out);
$all = implode("\n", $out);
$check('--compare refuses an edit that drops an action tag already in the annotation', $code === 1 && strpos($all, 'lost @HIDDEN-SURVEY') !== false);
$check('--compare lists each changed annotation before and after', strpos($all, 'CHANGES for the person to approve') !== false && strpos($all, 'before: @HIDDEN-SURVEY') !== false);
$check('--compare names the fields that now hold a save', (bool) preg_match('/NOW HOLDS A SAVE: .*sex/', $all));
unlink($fb); unlink($fa);
$code = $run([$s('scripts/uv_lint.php'), '--module-version', '0.0.1', '@UVALIDATE=verhoeff'], $out);
$check('--module-version fails when the server runs another version', $code === 1 && strpos(implode("\n", $out), 'VERSION MISMATCH') !== false);
$code = $run([$s('scripts/uv_lint.php'), '--module-version', 'v' . trim(file_get_contents("$skill/VERSION")), '@UVALIDATE=verhoeff'], $out);
$check('--module-version passes on the same version', $code === 0);
$code = $run([$s('scripts/uv_lint.php'), '@UVALIDATE=verhoeff', '@UVRANGE={"hard":[1,5]}', '@UVASSERT={"assert":"[a]>[b]","blockSave":"confirm"}'], $out);
$notes = count(array_filter($out, function ($l) { return strpos($l, '  note:') === 0; }));
$check('uv_lint notes each rule with no strictness set, and only those (got ' . $notes . ')', $code === 0 && $notes === 2);
foreach (['Ask how strict', 'Saved data before a new block', 'No upload without express authorisation', 'No real participant data', 'Show the changes, and match the version'] as $g) {
    $check("SKILL.md keeps the guardrail \"$g\"", strpos($md, $g) !== false);
}

// 4. the evaluation set is solvable and graded by the module's code
$code = $run(["$root/tools/skill_evals/grade.php", "$root/tools/skill_evals/reference_answers"], $out);
$check('reference answers pass every evaluation task: ' . end($out), $code === 0);

echo "skill_php: $n checks, $fail failure(s)\n";
exit($fail ? 1 : 0);
