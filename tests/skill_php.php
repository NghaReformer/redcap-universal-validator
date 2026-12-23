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

// uv_expect: --field binds the tested value to the tagged field
$rangeWhen = '@UVRANGE={"soft":[110,200],"hard":[80,250],"hardBlock":"confirm","when":"[dm_height]<>\'0\'"}';
$code = $run([$s('scripts/uv_expect.php'), '--field', 'dm_height', $rangeWhen, '0 => not-applicable', '300 => hard-high'], $out);
$check('uv_expect --field: the input is the tagged field\'s value in "when": ' . implode(' / ', $out), $code === 0);
$code = $run([$s('scripts/uv_expect.php'), $rangeWhen, '0 => not-applicable'], $out);
$check('uv_expect without --field: unchanged (the "when" sees the field only through "with")', $code === 1);
$code = $run([$s('scripts/uv_expect.php'), '--field', 'dm_height', $rangeWhen, '150 with dm_height=0 => ok'], $out);
$check('uv_expect --field: a "with" that contradicts the input prints a WARNING', $code === 0 && strpos(implode("\n", $out), 'WARNING') !== false);
$code = $run([$s('scripts/uv_expect.php'), '@UVASSERT={"assert":"[a]>[b]"}', '5 with a=3, b=2 => holds'], $out);
$check('uv_expect: @UVASSERT text before "with" without --field prints a WARNING', $code === 0 && preg_match('/WARNING.*ignored.*--field/', implode("\n", $out)) === 1);
$code = $run([$s('scripts/uv_expect.php'), '--field', 'a', '@UVASSERT={"assert":"[a]>[b]"}', '5 with b=6 => violated', '7 with b=6 => holds'], $out);
$check('uv_expect --field: @UVASSERT reads the input as the field', $code === 0);
$tmp = tempnam(sys_get_temp_dir(), 'uvcases');
file_put_contents($tmp, "field: dm_height\n$rangeWhen\n0 => not-applicable\n80 => soft-low\n");
$code = $run([$s('scripts/uv_expect.php'), '-f', $tmp], $out);
$check('uv_expect -f: a "field:" line binds the rules after it', $code === 0);
// expectations equal to the part before ':' match; the miss hint lists the refusal reasons
$code = $run([$s('scripts/uv_expect.php'), '@UVALIDATE=verhoeff', '12345 => refused', '12345 => refused: check-character'], $out);
$check('uv_expect: "refused" matches any "refused: <reason>"', $code === 0);
$code = $run([$s('scripts/uv_expect.php'), '@UVALIDATE=verhoeff', '12345 => refused: format'], $out);
$check('uv_expect: the hint after a miss names the refusal reasons', $code === 1 && strpos(implode("\n", $out), 'format, check-character, too-long') !== false);
// flags in a case file are a usage error
file_put_contents($tmp, "@UVALIDATE=verhoeff\n--today 2026-01-01\n123451 => valid\n");
$code = $run([$s('scripts/uv_expect.php'), '-f', $tmp], $out);
$check('uv_expect -f: a case line starting with -- is a usage error', $code === 2 && strpos(implode("\n", $out), 'Flags go on the command line') !== false);
unlink($tmp);
// rules with no offline verdict are skipped, not missed
$code = $run([$s('scripts/uv_expect.php'), '@UVUNIQUE={"blockSave":"hard"}', 'ABC => ok', 'DEF => ok'], $out);
$check('uv_expect: @UVUNIQUE cases SKIP, exit 0, the summary counts them', $code === 0 && strpos(implode("\n", $out), 'SKIP') !== false && strpos(end($out), '2 skipped') !== false);
$code = $run([$s('scripts/uv_expect.php'), '@UVWRITEONCE', 'x => ok'], $out);
$check('uv_expect: @UVWRITEONCE is skipped with "test on a REDCap test project"', $code === 0 && strpos(implode("\n", $out), 'test on a REDCap test project') !== false);
// a JSON tag whose quotes the shell removed
$code = $run([$s('scripts/uv_expect.php'), '@UVRANGE={soft:[1,2]}', '1 => ok'], $out);
$check('uv_expect: a tag with its quotes stripped gets the -f hint', $code === 1 && strpos(implode("\n", $out), 'removed the double quotes') !== false);
$code = $run([$s('scripts/uv_lint.php'), '@UVRANGE={soft:[1,2]}'], $out);
$check('uv_lint: a tag with its quotes stripped gets the -f hint', $code === 1 && strpos(implode("\n", $out), 'use -f') !== false);

// uv_lint_dictionary: API header, extra column, repeated field, branches that overlap, a calc compared
// with a text it never gives, rules that read another form
$dict = tempnam(sys_get_temp_dir(), 'uvdict');
$api = ['field_name', 'form_name', 'section_header', 'field_type', 'field_label', 'select_choices_or_calculations', 'field_note',
        'text_validation_type_or_show_slider_number', 'text_validation_min', 'text_validation_max', 'identifier', 'branching_logic',
        'required_field', 'custom_alignment', 'question_number', 'matrix_group_name', 'matrix_ranking', 'field_annotation', 'project'];
$row = function ($name, $form, $type, $choices, $val, $ann) { return [$name, $form, '', $type, $name, $choices, '', $val, '', '', '', '', '', '', '', '', '', $ann, 'p1']; };
$ddRows = [$api,
    $row('record_id', 'enrol', 'text', '', '', ''),
    $row('arm', 'enrol', 'radio', '1, A | 2, B | 3, C', '', ''),
    $row('consent_date', 'enrol', 'text', '', 'date_ymd', ''),
    $row('status_calc', 'enrol', 'text', '', '', "@CALCTEXT(if([arm]='1', 'Active', 'Closed'))"),
    $row('visit_date', 'visit', 'text', '', 'date_ymd', '@UVWINDOW={"from":"[consent_date]","window":[0,30]}'),
    $row('weight', 'visit', 'text', '', 'number', '@UVRANGE={"soft":[2,5],"when":"[arm]=\'1\' or [arm]=\'2\'"} @UVRANGE={"soft":[3,6],"when":"[arm]=\'2\'"} @UVASSERT={"assert":"[status_calc]=\'Open\'","blockSave":"confirm"}'),
    $row('height', 'visit', 'text', '', 'number', '@UVRANGE={"soft":[1,2],"when":"[weight]>5"} @UVRANGE={"soft":[3,4],"when":"[weight]<10"}'),
    $row('muac', 'visit', 'text', '', 'number', '@UVRANGE={"soft":[1,2],"when":"[weight]>10"} @UVRANGE={"soft":[3,4],"when":"[weight]<=10"} @UVASSERT={"assert":"[status_calc]=\'closed\'","blockSave":"confirm"}'),
    $row('height', 'visit', 'text', '', 'number', ''),
];
$h = fopen($dict, 'w'); foreach ($ddRows as $r) fputcsv($h, $r, ',', '"', ''); fclose($h);
$code = $run([$s('scripts/uv_lint_dictionary.php'), $dict], $out);
$all = implode("\n", $out);
$check('uv_lint_dictionary reads the API header names', strpos($all, '9 fields') !== false || strpos($all, '8 fields') !== false);
$check('uv_lint_dictionary refuses a repeated field name under PROBLEMS', $code === 1 && preg_match('/PROBLEMS:\n(.*\n)*\s+height\s*: the field name is on more than one row/', $all) === 1);
$check('uv_lint_dictionary warns about a column REDCap does not have', strpos($all, 'column "project"') !== false);
$check('uv_lint_dictionary warns when two "when"s can hold together, with the values', strpos($all, "weight: @UVRANGE \"when\" [arm]='1' or [arm]='2' and \"when\" [arm]='2' are both true for arm=2") !== false);
$check('uv_lint_dictionary finds an overlap between numbers ("> 5" and "< 10")', preg_match('/height: @UVRANGE .* are both true for weight=/', $all) === 1);
$check('uv_lint_dictionary keeps quiet about exclusive "when"s', strpos($all, 'muac: @UVRANGE') === false);
$check('uv_lint_dictionary warns about a @CALCTEXT compared with a text it never gives', strpos($all, 'weight  @UVASSERT: the "assert" compares the @CALCTEXT field "status_calc" with \'Open\'') !== false);
$check('uv_lint_dictionary: a calc text that differs only in case is not flagged', strpos($all, "with 'closed'") === false);
$check('uv_lint_dictionary ADVISORY lists rules that read another form', strpos($all, 'visit_date: reads consent_date on enrol') !== false && strpos($all, 'weight: reads status_calc, arm on enrol') !== false);
$check('uv_lint_dictionary names the fields for "Shared reference fields"', preg_match('/Fields for "Shared reference fields": consent_date, status_calc, arm$/m', $all) === 1);
$check('uv_lint_dictionary ends on the problem count', preg_match('/^\d+ problem\(s\)$/', end($out)) === 1);
// uv_lint --dictionary --on: the same checks for tags not yet in a dictionary
$code = $run([$s('scripts/uv_lint.php'), '--dictionary', $dict, '--on', 'weight', '@UVASSERT={"assert":"[nosuch]>1","blockSave":"confirm"}'], $out);
$check('uv_lint --dictionary refuses a condition on a field the dictionary lacks', $code === 1 && strpos(implode("\n", $out), '"[nosuch]", which is not a field') !== false);
$code = $run([$s('scripts/uv_lint.php'), '--dictionary', $dict, '--on', 'arm', '@UVWINDOW={"notFuture":true,"blockSave":"confirm"}'], $out);
$check('uv_lint --dictionary --on checks the field type', $code === 1);
$code = $run([$s('scripts/uv_lint.php'), '--dictionary', $dict, '--on', 'arm', '@UVCHOICES={"hide":["7"],"when":"[weight]>1"}'], $out);
$check('uv_lint --dictionary --on checks @UVCHOICES codes', $code === 1 && strpos(implode("\n", $out), 'code "7"') !== false);
$code = $run([$s('scripts/uv_lint.php'), '--dictionary', $dict, '--on', 'weight', '@UVRANGE={"soft":[2,5],"softBlock":"confirm"}'], $out);
$check('uv_lint --dictionary --on passes a sound tag', $code === 0);
unlink($dict);

// --compare: a new confirm rule asks on save; @UVWRITEONCE locks
$b = array_map('str_getcsv', file("$skill/examples/growth_zscores_before.csv", FILE_IGNORE_NEW_LINES));
$a = $b;
$a[3][17] = '@UVWINDOW={"notFuture":true,"blockSave":"confirm"}';
$a[1][17] = '@UVWRITEONCE';
$fb = tempnam(sys_get_temp_dir(), 'uvb'); $fa = tempnam(sys_get_temp_dir(), 'uva');
foreach ([[$fb, $b], [$fa, $a]] as list($f, $rs)) { $h = fopen($f, 'w'); foreach ($rs as $r) fputcsv($h, $r, ',', '"', ''); fclose($h); }
$code = $run([$s('scripts/uv_lint_dictionary.php'), $fa, '--compare', $fb], $out);
$all = implode("\n", $out);
$check('--compare names the fields that now ask on save', $code === 0 && (bool) preg_match('/NOW ASKS ON SAVE: dob\b/', $all) && strpos($all, 'Validation scan') !== false);
$check('--compare names @UVWRITEONCE under NOW LOCKS SAVED VALUES', (bool) preg_match('/NOW LOCKS SAVED VALUES: record_id\b/', $all));
$check('--compare repeats the problem count as the last line', end($out) === '0 problem(s)');
unlink($fb); unlink($fa);

// uv_id_detect: samples minted with uv_make_id are recognised; a mix that fits nothing exits 1
$mint = function ($algo, array $bodies) use ($run, $s) {
    $run(array_merge([$s('scripts/uv_make_id.php'), $algo], $bodies), $o);
    return array_map(function ($l) { return strtok($l, ' '); }, $o);
};
$ids = $mint('3736', ['ST1-00359', 'ST1-00360', 'ST2-01234', 'ST3-99871', 'ST1-50432', 'ST4-11111']);
$code = $run(array_merge([$s('scripts/uv_id_detect.php')], $ids), $out);
$all = implode("\n", $out);
$check('uv_id_detect finds ISO 7064 mod 37,36 and the ST pattern: ' . $all, $code === 0 && strpos($all, '1. @UVALIDATE={"algorithm":"iso7064_mod37_36"}') !== false
    && strpos($all, 'pattern: ST[0-9]-[0-9]{5}[0-9A-Z]') !== false && strpos($all, 'lint: OK') !== false
    && strpos($all, 'every good sample valid') !== false && preg_match('/typo test: \S+ => refused/', $all) === 1);
$ids = $mint('verhoeff', ['12345', '98765', '55501', '31415', '27182']);
$code = $run(array_merge([$s('scripts/uv_id_detect.php')], $ids, ['--bad', '123450']), $out);
$check('uv_id_detect finds Verhoeff', $code === 0 && strpos(implode("\n", $out), '1. @UVALIDATE={"algorithm":"verhoeff"}') !== false);
$code = $run([$s('scripts/uv_id_detect.php'), '12345', 'ABCDE', '77', 'X-9'], $out);
$all = implode("\n", $out);
$check('uv_id_detect: a mix that fits nothing exits 1, says so, and warns about few samples', $code === 1 && strpos($all, 'NONE FITS') !== false && strpos($all, 'fewer than 5') !== false);
$code = $run([$s('scripts/uv_id_detect.php'), $mint('luhn', ['1234'])[0]], $out);
$check('uv_id_detect: one sample that several algorithms accept exits 3 and asks for more', $code === 3 && strpos(implode("\n", $out), 'more good IDs') !== false);

// round-2 evaluation findings
$code = $run([$s('scripts/uv_lint.php'), '@UVALIDATE={"pattern":"[0-9]+","blockSave":"hard"}'], $out);
$check('uv_lint warns that a pattern without "algorithm" also checks Mod 37,36', strpos(implode("\n", $out), 'without "algorithm" also checks') !== false);
$code = $run([$s('scripts/uv_lint.php'), '@UVALIDATE={"algorithm":"none","pattern":"[0-9]+","blockSave":"hard"}'], $out);
$check('uv_lint stays quiet when "algorithm" is given', strpos(implode("\n", $out), 'without "algorithm"') === false);
$code = $run([$s('scripts/uv_expect.php'), '@UVWINDOW={"from":"[s]","window":[0,2]}', '2026-03-02 10:00:00 with s=2026-03-01 09:00:00 => ok'], $out);
$check('uv_expect: a window counted from a date-time with seconds is judged: ' . end($out), $code === 0);
$code = $run([$s('scripts/uv_expect.php'), '@UVALIDATE={"algorithm":"none","pattern":"ST[0-9]-[0-9]{5}"}', 'ST1-00359 => valid', 'ST1-0035 => refused'], $out);
$check('a pattern that spells out a hyphen matches under the default strip: ' . end($out), $code === 0);
$fr = tempnam(sys_get_temp_dir(), 'uvro') . '.csv';
file_put_contents($fr, "field_name,form_name,section_header,field_type,field_label,select_choices_or_calculations,field_note,text_validation_type_or_show_slider_number,text_validation_min,text_validation_max,identifier,branching_logic,required_field,custom_alignment,question_number,matrix_group_name,matrix_ranking,field_annotation\n"
    . "record_id,a,,text,ID,,,,,,,,,,,,,\n"
    . "start,a,,text,Start,,,date_ymd,,,,,,,,,,\n"
    . "copy_id,b,,text,Copy,,,,,,,,y,,,,,\"@READONLY @CALCTEXT([record_id]) @UVREQUIRED={\"\"blockSave\"\":\"\"hard\"\"}\"\n"
    . "end,b,,text,End,,,date_ymd,,,,,,,,,,\"@UVASSERT={\"\"assert\"\":\"\"[end]>=[start]\"\",\"\"blockSave\"\":\"\"hard\"\"}\"\n");
$code = $run([$s('scripts/uv_lint_dictionary.php'), $fr], $out);
$all = implode("\n", $out);
$check('uv_lint_dictionary warns about @UVREQUIRED on a read-only field', (bool) preg_match('/copy_id\s+@UVREQUIRED: the field is read-only/', $all));
$check('uv_lint_dictionary warns about "hard" on a rule that reads another form', (bool) preg_match('/end\s+@UVASSERT: "blockSave":"hard" on a rule that reads start on another form/', $all));
unlink($fr);
$cq = file_get_contents($s('references/clarifying-questions.md'));
$check('clarifying-questions.md holds the ID interview with samples and uv_id_detect', strpos($cq, '## The ID interview') !== false && strpos($cq, 'uv_id_detect.php') !== false && stripos($cq, 'never ask for IDs of enrolled participants') !== false);
$dq = file_get_contents($s('references/data-quality-dimensions.md'));
$miss = [];
foreach (['completeness', 'uniqueness', 'validity', 'accuracy', 'consistency', 'timeliness'] as $d) if (stripos($dq, $d) === false) $miss[] = $d;
foreach (['@UVALIDATE', '@UVRANGE', '@UVDELTA', '@UVASSERT', '@UVREQUIRED', '@UVUNIQUE', '@UVEXISTS', '@UVCHOICES', '@UVWINDOW', '@UVCONFIRM', '@UVCOUNTER', '@UVWRITEONCE', '@UVJUSTIFY'] as $t) if (strpos($dq, $t) === false) $miss[] = $t;
$check('data-quality-dimensions.md names the six dimensions and every tag: ' . implode(', ', $miss), !$miss);
$sk = file_get_contents($s('SKILL.md'));
$check('SKILL.md sends IDs through samples and uv_id_detect', strpos($sk, 'IDs are proved with samples') !== false && strpos($sk, 'uv_id_detect') !== false);

// 4. the evaluation set is solvable and graded by the module's code
$code = $run(["$root/tools/skill_evals/grade.php", "$root/tools/skill_evals/reference_answers"], $out);
$check('reference answers pass every evaluation task: ' . end($out), $code === 0);

echo "skill_php: $n checks, $fail failure(s)\n";
exit($fail ? 1 : 0);
