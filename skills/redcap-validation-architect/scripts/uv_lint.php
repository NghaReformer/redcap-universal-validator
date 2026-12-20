<?php
/**
 * uv_lint.php - check Universal REDCap Validation Toolkit action tags with the
 * module's own parser, before anyone pastes them into REDCap.
 *
 *   php uv_lint.php [--arith] [--refs] [--json] '<tag>' ['<tag>' ...]
 *   php uv_lint.php [--arith] [--refs] [--json] -f tags.txt      (or -f - for stdin)
 *
 * --arith  the project has "Enable arithmetic in conditions" on
 * --refs   the project has event and instance references on
 * In a file, a tag starts on a line beginning with @UV and runs until a blank
 * line, a "#" line or the next tag, exactly as in the module's docs.
 * Several tags on one field go on one line (or one statement) together.
 *
 * --module-version X.Y.Z (the version on the person's REDCap server) fails
 * when it is not the version this engine was built from.
 * A "note" never fails the run; read it: it says, for example, that a rule
 * with no strictness set only shows a message.
 * Exit status: 0 every tag parses, 1 at least one is refused (or the version
 * differs), 2 usage error.
 * This checks syntax, settings, values and the module's own refusals. Field
 * names, field types and choice codes need the data dictionary: use
 * uv_lint_dictionary.php for those.
 */
namespace INSPIRE\UniversalValidator;

require __DIR__ . '/lib/uvlib.php';
UvSkill::boot();

list($opts, $rest) = UvSkill::flags(array_slice($argv, 1));
$items = [];
if ($opts['file'] !== null) {
    $text = $opts['file'] === '-' ? stream_get_contents(STDIN) : @file_get_contents($opts['file']);
    if ($text === false) { fwrite(STDERR, "cannot read {$opts['file']}\n"); exit(2); }
    foreach (UvSkill::statements($text) as $st) $items[] = ['line ' . $st[0], $st[1]];
}
foreach ($rest as $i => $a) $items[] = ['arg ' . ($i + 1), $a];
if (!$items) {
    fwrite(STDERR, "usage: php uv_lint.php [--arith] [--refs] [--json] [--module-version X.Y.Z] '<tag>' ... | -f file\n");
    exit(2);
}

$known = array_keys(ModeRegistry::tagMap());
$bad = 0;
$report = [];
foreach ($items as list($where, $text)) {
    $entry = ['where' => $where, 'text' => $text, 'ok' => true, 'rules' => [], 'errors' => [], 'notes' => []];
    // A tag-like word the module does not know (a typo such as @UVVALIDATE).
    if (preg_match_all('/@UV[A-Z_-]*/i', $text, $mm)) {
        foreach (array_unique($mm[0]) as $w) {
            $up = strtoupper($w);
            if (!in_array($up, $known, true)) {
                $entry['errors'][] = $w . ' is not a tag of this module. The tags are: ' . implode(', ', $known) . '.';
            } elseif ($w !== $up) {
                $entry['notes'][] = $w . ' is read as ' . $up . ' (tags are not case-sensitive), but write it in capitals.';
            }
        }
    }
    $frags = UvSkill::parse($text, $opts);
    if ($frags === null) {
        if (!$entry['errors']) $entry['errors'][] = 'no Universal Validator tag found in this text.';
    } else {
        foreach ($frags as $f) {
            if (isset($f['error'])) { $entry['errors'][] = $f['error']; continue; }
            $entry['rules'][] = $f;
            $sn = UvSkill::strictnessNote($f);
            if ($sn !== null) $entry['notes'][] = $sn;
        }
    }
    if ($entry['errors']) { $entry['ok'] = false; $bad++; }
    $report[] = $entry;
}

$versionProblem = UvSkill::versionProblem($opts['moduleVersion']);

if ($opts['json']) {
    echo json_encode(['engine' => UvSkill::version(), 'engineFrom' => UvSkill::$engineFrom, 'versionProblem' => $versionProblem,
        'settings' => ['arith' => $opts['arith'], 'refs' => $opts['refs']], 'results' => $report],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
} else {
    echo 'engine ' . UvSkill::version() . ' (' . UvSkill::$engineFrom . '); arithmetic ' . ($opts['arith'] ? 'on' : 'off')
        . ', event/instance references ' . ($opts['refs'] ? 'on' : 'off') . "\n";
    if ($versionProblem !== null) echo 'VERSION MISMATCH: ' . $versionProblem . "\n";
    foreach ($report as $r) {
        $head = preg_replace('/\s+/', ' ', $r['text']);
        if (strlen($head) > 110) $head = substr($head, 0, 107) . '...';
        echo "\n" . ($r['ok'] ? 'OK      ' : 'REFUSED ') . $r['where'] . ': ' . $head . "\n";
        foreach ($r['errors'] as $e) echo '  error: ' . $e . "\n";
        foreach ($r['notes'] as $n) echo '  note:  ' . $n . "\n";
        if ($r['ok']) foreach ($r['rules'] as $f) {
            echo '  rule:  ' . json_encode($f, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        }
    }
    echo "\n" . count($report) . ' checked, ' . $bad . " refused\n";
}
exit(($bad || $versionProblem !== null) ? 1 : 0);
