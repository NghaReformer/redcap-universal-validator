<?php
/**
 * uv_lint_dictionary.php - check every Universal Validator tag in a REDCap
 * data dictionary CSV, against that dictionary.
 *
 *   php uv_lint_dictionary.php [--arith] [--refs] [--json] dictionary.csv
 *   php uv_lint_dictionary.php ... dictionary.csv --compare original.csv [--allow-new-fields a,b]
 *
 * For each field whose Field Annotation holds a @UV tag it checks, with the
 * module's own code: the tag parses under the project's settings; the tag
 * suits the field type (and, for @UVWINDOW, @UVRANGE and @UVDELTA, the text
 * validation); every field a condition or setting names exists, is not a
 * file or descriptive field, and checkbox references carry a real code;
 * @UVCHOICES codes exist in the field's own choices.
 *
 * --compare original.csv enforces the editing rule of the skill: the edited
 * dictionary may change only the Field Annotation column of existing fields.
 * A changed column header, a removed or reordered field, a changed cell in
 * any other column, or a new field fails, unless the new field is named in
 * --allow-new-fields (fields the person explicitly agreed to add).
 *
 * With --compare it also lists every Field Annotation it changed, before and
 * after, for the person to approve; checks that REDCap action tags already
 * in an annotation (such as @HIDDEN or @READONLY) are still there; and notes
 * each changed field whose new rule can hold a save, since records already
 * saved may break it (run the Validation scan first).
 *
 * --module-version X.Y.Z (the version on the person's REDCap server) fails
 * when it is not the version this engine was built from.
 *
 * The module runs a few more checks at save time that need the live project
 * (events, roles, other projects, the scan settings); a REDCap test project
 * is still the last word. Exit: 0 clean, 1 problems, 2 usage error.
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

/** Read a dictionary CSV: [header, rows (list of cell arrays), column index map]. */
function readDictionary($path)
{
    $h = @fopen($path, 'r');
    if (!$h) { fwrite(STDERR, "cannot read $path\n"); exit(2); }
    $rows = [];
    while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
        if ($r === [null]) continue;
        $rows[] = $r;
    }
    fclose($h);
    if (!$rows) { fwrite(STDERR, "$path is empty\n"); exit(2); }
    $header = array_shift($rows);
    if (isset($header[0])) $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
    $want = [
        'name' => ['variable / field name', 'field_name'],
        'form' => ['form name', 'form_name'],
        'type' => ['field type', 'field_type'],
        'choices' => ['choices, calculations, or slider labels', 'select_choices_or_calculations'],
        'validation' => ['text validation type or show slider number', 'text_validation_type_or_show_slider_number'],
        'annotation' => ['field annotation', 'field_annotation'],
    ];
    $col = [];
    foreach ($header as $i => $hname) {
        $k = strtolower(trim($hname));
        foreach ($want as $key => $names) if (in_array($k, $names, true)) $col[$key] = $i;
    }
    foreach (['name', 'type', 'annotation'] as $need) {
        if (!isset($col[$need])) { fwrite(STDERR, "$path: no \"$need\" column; is this a REDCap data dictionary?\n"); exit(2); }
    }
    return [$header, $rows, $col];
}

list($header, $rows, $col) = readDictionary($rest[0]);
$cell = function (array $r, $key) use ($col) { return isset($col[$key], $r[$col[$key]]) ? (string) $r[$col[$key]] : ''; };

$types = []; $choices = []; $codesOf = []; $validation = []; $formOf = [];
foreach ($rows as $r) {
    $n = trim($cell($r, 'name'));
    if ($n === '') continue;
    $types[$n] = trim($cell($r, 'type'));
    $validation[$n] = trim($cell($r, 'validation'));
    $formOf[$n] = trim($cell($r, 'form'));
    if (in_array($types[$n], ['checkbox', 'radio', 'dropdown'], true)) $codesOf[$n] = Logic::parseChoiceCodes($cell($r, 'choices'));
    if ($types[$n] === 'yesno') $codesOf[$n] = ['0', '1'];
    if ($types[$n] === 'truefalse') $codesOf[$n] = ['0', '1'];
    if ($types[$n] === 'checkbox') $choices[$n] = $codesOf[$n];
}

$problems = [];   // [field, tag, message]
$tagged = 0; $rulesSeen = 0;
$add = function ($f, $tag, $msg) use (&$problems) { $problems[] = [$f, $tag, $msg]; };
$checkCond = function ($f, $tag, $key, $expr) use ($opts, $types, $choices, $add) {
    $p = Logic::parse($expr, ['qualified' => $opts['refs'], 'arith' => $opts['arith']]);
    if (empty($p['ok'])) { $add($f, $tag, 'the "' . $key . '" condition: ' . ($p['error'] ?? 'does not parse')); return; }
    foreach (Logic::checkRefs($p['ast'], $types, $choices, $key) as $e) $add($f, $tag, $e);
};
$checkName = function ($f, $tag, $label, $name) use ($types, $add) {
    if (!isset($types[$name])) { $add($f, $tag, $label . ' names "' . $name . '", which is not a field in this dictionary.'); return; }
    if ($types[$name] === 'file' || $types[$name] === 'descriptive') $add($f, $tag, $label . ' names "' . $name . '", a ' . $types[$name] . ' field, which holds no comparable value.');
};
$lastRef = function ($s) { return is_string($s) && preg_match('/\[([A-Za-z][A-Za-z0-9_]*)(?:\([^()]*\))?\]$/', trim($s), $m) ? $m[1] : null; };

foreach ($rows as $r) {
    $f = trim($cell($r, 'name'));
    $ann = $cell($r, 'annotation');
    if ($f === '' || stripos($ann, '@UV') === false) continue;
    $tagged++;
    // a tag-like word the module does not know
    if (preg_match_all('/@UV[A-Z_-]*/i', $ann, $mm)) {
        foreach (array_unique($mm[0]) as $w) if (!in_array(strtoupper($w), array_keys(ModeRegistry::tagMap()), true)) {
            $add($f, $w, $w . ' is not a tag of this module.');
        }
    }
    $frags = UvSkill::parse($ann, $opts);
    if ($frags === null) continue;
    foreach ($frags as $frag) {
        $tag = $frag['_tag'] ?? null;
        if (isset($frag['error'])) { $add($f, $tag ?: '@UV', $frag['error']); continue; }
        $rulesSeen++;
        $mode = ModeRegistry::modeOfType($frag['type'] ?? 'single');
        $tag = ModeRegistry::tag($mode);
        $ftype = $types[$f];
        $why = ModeRegistry::ineligibleWhy($mode, $ftype);
        if ($why !== null) $add($f, $tag, $why);
        $elig = ModeRegistry::eligibility($mode);
        if ($why === null && $ftype === 'text' && isset($elig['textValidations'])
                && !preg_match('/' . $elig['textValidations'] . '/', $validation[$f])) {
            $add($f, $tag, $tag . ' needs a number field: this Text field has validation "' . $validation[$f] . '" (use integer or number).');
        }
        if ($tag === '@UVWINDOW' && $ftype === 'text' && !preg_match('/^(date|datetime)/', $validation[$f])) {
            $add($f, $tag, '@UVWINDOW needs a Text field with date or datetime validation (this one has "' . $validation[$f] . '").');
        }
        // conditions
        if (isset($frag['when']) && is_string($frag['when'])) $checkCond($f, $tag, 'when', $frag['when']);
        foreach (ModeRegistry::mode($mode)['refKeys'] as $rk) {
            $k = $rk['key'];
            if (!isset($frag[$k])) continue;
            if ($rk['kind'] === 'cond' && is_string($frag[$k])) $checkCond($f, $tag, $rk['label'] ?? $k, $frag[$k]);
            if ($rk['kind'] === 'fieldList' && is_array($frag[$k])) {
                if (!empty($frag['existsProject']) && $rk['role'] === 'lookup') continue;   // fields of the other project
                foreach ($frag[$k] as $n) if (is_string($n)) $checkName($f, $tag, '"' . $k . '"', $n);
            }
            if ($rk['kind'] === 'operand') {
                $n = $lastRef($frag[$k]);
                if ($n !== null) $checkName($f, $tag, '"' . $k . '"', $n);
            }
        }
        if (isset($frag['existsWhere']) && empty($frag['existsProject'])) $checkCond($f, $tag, 'where', $frag['existsWhere']);
        if (isset($frag['existsIn']) && !isset($frag['existsTargets']) && empty($frag['existsProject']) && $frag['existsIn'] !== 'record') $checkName($f, $tag, '"in"', $frag['existsIn']);
        if (isset($frag['justifyReason'])) {
            $checkName($f, $tag, '"reason"', $frag['justifyReason']);
            if (isset($formOf[$frag['justifyReason']]) && $formOf[$frag['justifyReason']] !== $formOf[$f]) {
                $add($f, $tag, 'the reason field "' . $frag['justifyReason'] . '" is on form "' . $formOf[$frag['justifyReason']] . '", not on this field\'s form "' . $formOf[$f] . '".');
            }
        }
        if (isset($frag['confirmOf'])) foreach ((array) $frag['confirmOf'] as $n) {
            if ($n === $f) $add($f, $tag, '@UVCONFIRM names the field itself; name the field that holds the first entry.');
        }
        foreach (['choicesHide', 'choicesShow'] as $k) if (isset($frag[$k]) && isset($codesOf[$f]) && $codesOf[$f]) {
            foreach ((array) $frag[$k] as $code) if (!in_array((string) $code, array_map('strval', $codesOf[$f]), true)) {
                $add($f, $tag, '"' . ($k === 'choicesHide' ? 'hide' : 'show') . '" names code "' . $code . '", which is not a choice of this field (codes: ' . implode(', ', $codesOf[$f]) . ').');
            }
        }
    }
}

// --compare: only Field Annotation of existing fields may change
$editProblems = [];
$changes = [];      // [field, before, after]
$holdNotes = [];    // fields whose new rule can hold a save
if ($opts['compare'] !== null) {
    list($h0, $rows0, $col0) = readDictionary($opts['compare']);
    if ($h0 !== $header) $editProblems[] = 'the column headers differ from the original (a column was added, removed, renamed or moved).';
    $byName0 = []; $order0 = [];
    foreach ($rows0 as $r) { $n = trim((string) ($r[$col0['name']] ?? '')); if ($n !== '') { $byName0[$n] = $r; $order0[] = $n; } }
    $order1 = [];
    foreach ($rows as $r) {
        $n = trim($cell($r, 'name'));
        if ($n === '') continue;
        $order1[] = $n;
        $after = $cell($r, 'annotation');
        if (!isset($byName0[$n])) {
            if (!in_array($n, $allowNew, true)) $editProblems[] = 'new field "' . $n . '" is not in the original. Add a field only after the person agrees, then list it in --allow-new-fields.';
            $changes[] = [$n, null, $after];
            continue;
        }
        $before = isset($byName0[$n][$col0['annotation']]) ? (string) $byName0[$n][$col0['annotation']] : '';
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
            $newFrags = UvSkill::parse($after, $opts) ?: [];
            $oldHold = false;
            foreach ((UvSkill::parse($before, $opts) ?: []) as $f) if (!isset($f['error']) && UvSkill::holdsSave($f)) $oldHold = true;
            foreach ($newFrags as $f) if (!isset($f['error']) && UvSkill::holdsSave($f) && !$oldHold) { $holdNotes[] = $n; break; }
        }
        foreach ($r as $i => $v) {
            if ($i === $col['annotation']) continue;
            $old = isset($byName0[$n][$i]) ? (string) $byName0[$n][$i] : '';
            if ((string) $v !== $old) $editProblems[] = 'field "' . $n . '": column "' . ($header[$i] ?? $i) . '" changed (only Field Annotation may change).';
        }
    }
    foreach ($order0 as $n) if (!in_array($n, $order1, true)) $editProblems[] = 'field "' . $n . '" was removed.';
    $kept = array_values(array_filter($order1, function ($n) use ($byName0) { return isset($byName0[$n]); }));
    if ($kept !== array_values(array_filter($order0, function ($n) use ($order1) { return in_array($n, $order1, true); }))) {
        $editProblems[] = 'the fields are in a different order than in the original.';
    }
}

$versionProblem = UvSkill::versionProblem($opts['moduleVersion']);

if ($opts['json']) {
    echo json_encode(['engine' => UvSkill::version(), 'versionProblem' => $versionProblem, 'fieldsTagged' => $tagged, 'rules' => $rulesSeen,
        'changes' => array_map(function ($c) { return ['field' => $c[0], 'before' => $c[1], 'after' => $c[2]]; }, $changes),
        'holdsSaveNow' => $holdNotes,
        'problems' => array_map(function ($p) { return ['field' => $p[0], 'tag' => $p[1], 'message' => $p[2]]; }, $problems),
        'editProblems' => $editProblems], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
} else {
    echo 'engine ' . UvSkill::version() . ' (' . UvSkill::$engineFrom . '); ' . count($types) . ' fields, ' . $tagged . ' tagged, '
        . $rulesSeen . " rules parsed\n";
    foreach ($problems as $p) echo '  ' . $p[0] . '  ' . $p[1] . ': ' . $p[2] . "\n";
    foreach ($editProblems as $e) echo '  EDIT RULE: ' . $e . "\n";
    if ($versionProblem !== null) echo '  VERSION MISMATCH: ' . $versionProblem . "\n";
    if ($opts['compare'] !== null) {
        echo "\nCHANGES for the person to approve (" . count($changes) . " field(s)):\n";
        foreach ($changes as $c) {
            echo '  ' . $c[0] . ($c[1] === null ? '  (NEW FIELD)' : '') . "\n";
            if ($c[1] !== null) echo '    before: ' . ($c[1] === '' ? '(empty)' : preg_replace('/\s+/', ' ', $c[1])) . "\n";
            echo '    after:  ' . ($c[2] === '' ? '(empty)' : preg_replace('/\s+/', ' ', $c[2])) . "\n";
        }
        if ($holdNotes) {
            echo "\nNOW HOLDS A SAVE: " . implode(', ', $holdNotes) . ". If the project already has records, run the module's\n"
                . "Validation scan for these rules before turning them on: when a saved record breaks one, its form is\n"
                . "held the next time someone saves it, until the value is fixed.\n";
        }
    }
    echo (count($problems) + count($editProblems) + ($versionProblem !== null ? 1 : 0)) . " problem(s)\n";
}
exit(($problems || $editProblems || $versionProblem !== null) ? 1 : 0);
