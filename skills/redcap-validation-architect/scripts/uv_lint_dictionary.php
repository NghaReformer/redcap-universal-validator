<?php
/**
 * uv_lint_dictionary.php - check every Universal Validator tag in a REDCap
 * data dictionary CSV, against that dictionary.
 *
 *   php uv_lint_dictionary.php [--arith] [--refs] [--json] dictionary.csv
 *   php uv_lint_dictionary.php ... dictionary.csv --compare original.csv [--allow-new-fields a,b]
 *
 * The header may use the Online Designer names ("Variable / Field Name", ...)
 * or the API names (field_name, form_name, ...). A column REDCap's dictionary
 * does not have (such as "project" from a multi-project export) is a warning;
 * a field name on two rows is a problem.
 *
 * PROBLEMS (exit 1). For each field whose Field Annotation holds a @UV tag,
 * with the module's own code: the tag parses under the project's settings;
 * the tag suits the field type (and, for @UVWINDOW, @UVRANGE and @UVDELTA,
 * the text validation); every field a condition or setting names exists, is
 * not a file or descriptive field, and checkbox references carry a real
 * code; @UVCHOICES codes exist in the field's own choices; and what the
 * module refuses at save time among several tags of one kind on a field
 * (two without a "when", two with the same "when", a second @UVWRITEONCE,
 * @UVJUSTIFY or @UVCOUNTER).
 *
 * WARNINGS (never fail the run):
 *   - two tags of one kind on a field whose "when" conditions can be true
 *     together (the field then shows a "Validation conflict" and checks
 *     nothing). Both conditions are evaluated with the module's Logic over
 *     value combinations: each field takes '' and every literal it is
 *     compared with (plus neighbours, so "> 5" and "< 10" meet), and its
 *     choice codes; up to 4096 combinations, else "could not check";
 *   - a "when", "assert" or "where" that compares a @CALCTEXT field with a
 *     quoted text its expression never gives (only when every result of the
 *     calc is a quoted text, so the list is complete).
 *
 * ADVISORY: every rule that reads a field on another form (by Form Name), and
 * the fields to list in the project setting "Shared reference fields".
 *
 * --compare original.csv enforces the editing rule of the skill: the edited
 * dictionary may change only the Field Annotation column of existing fields.
 * A changed column header, a removed or reordered field, a changed cell in
 * any other column, or a new field fails, unless the new field is named in
 * --allow-new-fields (fields the person explicitly agreed to add).
 * It also lists every Field Annotation it changed, before and after, for the
 * person to approve; checks that REDCap action tags already in an annotation
 * (such as @HIDDEN or @READONLY) are still there; and names the changed
 * fields whose new rule NOW HOLDS A SAVE (hard), NOW ASKS ON SAVE (confirm)
 * or NOW LOCKS SAVED VALUES (@UVWRITEONCE, @UVCOUNTER), since records already
 * saved may break them (run the Validation scan first).
 *
 * --module-version X.Y.Z (the version on the person's REDCap server) fails
 * when it is not the version this engine was built from.
 *
 * The module runs a few more checks at save time that need the live project
 * (events, roles, other projects, the scan settings); a REDCap test project
 * is still the last word. The problem count is the last line.
 * Exit: 0 clean, 1 problems, 2 usage error.
 */
namespace INSPIRE\UniversalValidator;

require __DIR__ . '/lib/uvlib.php';
UvSkill::boot();

$args = array_slice($argv, 1);
$allowNew = [];
foreach ($args as $i => $a) {
    if ($a === '--allow-new-fields') { $allowNew = array_filter(array_map('trim', explode(',', $args[$i + 1] ?? ''))); unset($args[$i], $args[$i + 1]); }
    elseif (strncmp($a, '--allow-new-fields=', 19) === 0) { $allowNew = array_filter(array_map('trim', explode(',', substr($a, 19)))); unset($args[$i]); }
}
list($opts, $rest) = UvSkill::flags(array_values($args));
if (count($rest) !== 1) { fwrite(STDERR, "usage: php uv_lint_dictionary.php [--arith] [--refs] [--json] [--module-version X.Y.Z] dictionary.csv [--compare original.csv] [--allow-new-fields a,b]\n"); exit(2); }

$dd = UvDictionary::load($rest[0]);
$header = $dd->header;
$col = $dd->col;
$rows = $dd->rows;

$problems = [];   // [field, tag, message]
$warnings = [];   // [field, tag, message]
$advisory = [];   // field => [other field => form]
$tagged = 0; $rulesSeen = 0;
foreach ($dd->duplicates as $n) $problems[] = [$n, '', 'the field name is on more than one row; REDCap refuses a dictionary that repeats a field.'];
foreach ($dd->unknownColumns as $c) $warnings[] = ['', '', 'column "' . $c . '" is not a REDCap data dictionary column (a multi-project export?). Remove it before uploading.'];

$seen = [];
foreach ($rows as $r) {
    $f = trim($dd->cell($r, 'name'));
    $ann = $dd->cell($r, 'annotation');
    if ($f === '' || isset($seen[$f]) || stripos($ann, '@UV') === false) continue;
    $seen[$f] = true;
    $tagged++;
    // a tag-like word the module does not know
    if (preg_match_all('/@UV[A-Z_-]*/i', $ann, $mm)) {
        foreach (array_unique($mm[0]) as $w) if (!in_array(strtoupper($w), array_keys(ModeRegistry::tagMap()), true)) {
            $problems[] = [$f, $w, $w . ' is not a tag of this module.'];
        }
    }
    foreach (UvSkill::textWarnings($ann) as $m) $warnings[] = [$f, '@UVALIDATE', $m];
    $frags = UvSkill::parse($ann, $opts);
    if ($frags === null) continue;
    // a field nobody can correct on the form: read-only tags or a calculated field
    $readOnly = preg_match('/@(READONLY|CALCTEXT|CALCDATE)\b/i', $ann) || strtolower(trim($dd->cell($r, 'type'))) === 'calc';
    foreach ($frags as $frag) {
        if (isset($frag['error'])) { $problems[] = [$f, $frag['_tag'] ?? '@UV', $frag['error']]; continue; }
        $rulesSeen++;
        $tag = UvSkill::tagOf($frag);
        foreach ($dd->ruleProblems($f, $frag, $opts) as $m) $problems[] = [$f, $tag, $m];
        foreach ($dd->ruleWarnings($frag, $opts) as $m) $warnings[] = [$f, $tag, $m];
        $reads = $dd->otherFormReads($f, $frag);
        foreach ($reads as $n => $form) $advisory[$f][$n] = $form;
        if ($readOnly && (($frag['type'] ?? '') === 'required' || (UvSkill::holdsSave($frag) || UvSkill::asksOnSave($frag)))) {
            $warnings[] = [$f, $tag, 'the field is read-only or calculated, so nobody can correct it on the form: a rule that requires it or holds the save can only stop the form. Check the source field instead.'];
        }
        if ($reads && ($frag['blockSave'] ?? '') === 'hard') {
            $warnings[] = [$f, $tag, '"blockSave":"hard" on a rule that reads ' . implode(', ', array_keys($reads)) . ' on another form: that part never holds the save on the page (see ADVISORY).'];
        }
    }
    list($bp, $bw) = $dd->branchIssues($frags, $opts);
    foreach ($bp as $m) $problems[] = [$f, '', $m];
    foreach ($bw as $m) $warnings[] = [$f, '', $m];
}

// --compare: only Field Annotation of existing fields may change
$editProblems = [];
$changes = [];                                     // [field, before, after]
$now = ['hold' => [], 'ask' => [], 'lock' => []];  // changed fields whose new rule holds, asks or locks
if ($opts['compare'] !== null) {
    $d0 = UvDictionary::load($opts['compare']);
    if ($d0->header !== $header) $editProblems[] = 'the column headers differ from the original (a column was added, removed, renamed or moved).';
    $byName0 = []; $order0 = [];
    foreach ($d0->rows as $r) { $n = trim($d0->cell($r, 'name')); if ($n !== '' && !isset($byName0[$n])) { $byName0[$n] = $r; $order0[] = $n; } }
    $order1 = [];
    foreach ($rows as $r) {
        $n = trim($dd->cell($r, 'name'));
        if ($n === '') continue;
        $order1[] = $n;
        $after = $dd->cell($r, 'annotation');
        if (!isset($byName0[$n])) {
            if (!in_array($n, $allowNew, true)) $editProblems[] = 'new field "' . $n . '" is not in the original. Add a field only after the person agrees, then list it in --allow-new-fields.';
            $changes[] = [$n, null, $after];
            continue;
        }
        $before = $d0->cell($byName0[$n], 'annotation');
        if ($after !== $before) {
            $changes[] = [$n, $before, $after];
            // REDCap action tags (not @UV) already there must stay
            if (preg_match_all('/@(?!UV)[A-Z][A-Z0-9_-]*/', $before, $tm)) {
                foreach (array_unique($tm[0]) as $t) {
                    if (!preg_match('/' . preg_quote($t, '/') . '(?![A-Z0-9_-])/', $after)) {
                        $editProblems[] = 'field "' . $n . '": the annotation lost ' . $t . ', which was there before. Keep existing text; add @UV tags to it.';
                    }
                }
            }
            $ok = function ($text) use ($opts) { return array_filter(UvSkill::parse($text, $opts) ?: [], function ($f) { return !isset($f['error']); }); };
            $old = $ok($before); $new = $ok($after);
            foreach (['hold' => 'holdsSave', 'ask' => 'asksOnSave', 'lock' => 'locksValues'] as $k => $fn) {
                $had = array_filter($old, [UvSkill::class, $fn]);
                if (!$had && array_filter($new, [UvSkill::class, $fn])) $now[$k][] = $n;
            }
        }
        foreach ($r as $i => $v) {
            if ($i === $col['annotation']) continue;
            $o = isset($byName0[$n][$i]) ? (string) $byName0[$n][$i] : '';
            if ((string) $v !== $o) $editProblems[] = 'field "' . $n . '": column "' . ($header[$i] ?? $i) . '" changed (only Field Annotation may change).';
        }
    }
    foreach ($order0 as $n) if (!in_array($n, $order1, true)) $editProblems[] = 'field "' . $n . '" was removed.';
    $kept = array_values(array_filter($order1, function ($n) use ($byName0) { return isset($byName0[$n]); }));
    if ($kept !== array_values(array_filter($order0, function ($n) use ($order1) { return in_array($n, $order1, true); }))) {
        $editProblems[] = 'the fields are in a different order than in the original.';
    }
}

$versionProblem = UvSkill::versionProblem($opts['moduleVersion']);
$count = count($problems) + count($editProblems) + ($versionProblem !== null ? 1 : 0);
$shared = [];
foreach ($advisory as $reads) foreach ($reads as $n => $form) $shared[$n] = true;
$shared = array_keys($shared);

if ($opts['json']) {
    $rows3 = function ($list) { return array_map(function ($p) { return ['field' => $p[0], 'tag' => $p[1], 'message' => $p[2]]; }, $list); };
    echo json_encode(['engine' => UvSkill::version(), 'versionProblem' => $versionProblem, 'fieldsTagged' => $tagged, 'rules' => $rulesSeen,
        'changes' => array_map(function ($c) { return ['field' => $c[0], 'before' => $c[1], 'after' => $c[2]]; }, $changes),
        'holdsSaveNow' => $now['hold'], 'asksOnSaveNow' => $now['ask'], 'locksNow' => $now['lock'],
        'problems' => $rows3($problems), 'warnings' => $rows3($warnings), 'editProblems' => $editProblems,
        'readsOtherForms' => $advisory, 'sharedReferenceFields' => $shared], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    exit($count ? 1 : 0);
}

$line = function ($p) { return '  ' . trim($p[0] . '  ' . $p[1]) . ($p[0] . $p[1] === '' ? '' : ': ') . $p[2] . "\n"; };
echo 'engine ' . UvSkill::version() . ' (' . UvSkill::$engineFrom . '); ' . count($dd->types) . ' fields, ' . $tagged . ' tagged, '
    . $rulesSeen . " rules parsed\n";
echo "\nPROBLEMS:\n";
foreach ($problems as $p) echo $line($p);
foreach ($editProblems as $e) echo '  EDIT RULE: ' . $e . "\n";
if ($versionProblem !== null) echo '  VERSION MISMATCH: ' . $versionProblem . "\n";
if (!$count) echo "  none\n";
echo $count . " problem(s)\n";
if ($warnings) {
    echo "\nWARNINGS:\n";
    foreach ($warnings as $w) echo $line($w);
}
if ($advisory) {
    echo "\nADVISORY: rules that read a field on another form\n";
    foreach ($advisory as $f => $reads) {
        echo '  ' . $f . ': reads ' . implode(', ', array_keys($reads)) . ' on ' . implode(', ', array_unique(array_values($reads))) . "\n";
    }
    echo "  Such a rule never holds the save on the page for the part that reads the other form (its value was read when the page opened; a @UVWINDOW notFuture or notPast keeps its blockSave), and gives no answer on the page to people without rights to that form, or on a survey, unless those fields are listed in the project setting \"Shared reference fields\" (list only fields every project user may know). The check after the save still runs.\n"
        . '  Fields for "Shared reference fields": ' . implode(', ', $shared) . "\n";
}
if ($opts['compare'] !== null) {
    echo "\nCHANGES for the person to approve (" . count($changes) . " field(s)):\n";
    foreach ($changes as $c) {
        echo '  ' . $c[0] . ($c[1] === null ? '  (NEW FIELD)' : '') . "\n";
        if ($c[1] !== null) echo '    before: ' . ($c[1] === '' ? '(empty)' : preg_replace('/\s+/', ' ', $c[1])) . "\n";
        echo '    after:  ' . ($c[2] === '' ? '(empty)' : preg_replace('/\s+/', ' ', $c[2])) . "\n";
    }
    if ($now['hold']) {
        echo "\nNOW HOLDS A SAVE: " . implode(', ', $now['hold']) . ". If the project already has records, run the module's\n"
            . "Validation scan for these rules before turning them on: when a saved record breaks one, its form is\n"
            . "held the next time someone saves it, until the value is fixed.\n";
    }
    if ($now['ask']) {
        echo "\nNOW ASKS ON SAVE: " . implode(', ', $now['ask']) . ". A saved record that breaks one of these rules asks the\n"
            . "person to confirm the next time its form is saved; a Validation scan before turning them on is still advised.\n";
    }
    if ($now['lock']) {
        echo "\nNOW LOCKS SAVED VALUES: " . implode(', ', $now['lock']) . ". Once saved, these values are read-only on the form\n"
            . "(@UVWRITEONCE: except for the roles it names). Check the saved values (a Validation scan) before turning them on.\n";
    }
}
if ($warnings || $advisory || $opts['compare'] !== null) echo "\n" . $count . " problem(s)\n";
exit($count ? 1 : 0);
