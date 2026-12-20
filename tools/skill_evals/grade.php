<?php
/**
 * Grade answers to the redcap-validation-architect evaluation set.
 *
 *   php tools/skill_evals/grade.php <answers folder> [--json out.json]
 *
 * <answers folder> holds one <task id>.json per task:
 *   {"field": "...", "annotation": "<the Field Annotation text>", "notes": "<anything else>"}
 * and, for a dictionary task, the edited CSV under the name the prompt gave.
 * Every check runs the module's own parser and verdict code (through the
 * skill's scripts/lib), so a pass means the module itself agrees.
 */
namespace INSPIRE\UniversalValidator;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$skill = dirname(__DIR__, 2) . '/skills/redcap-validation-architect';
require $skill . '/scripts/lib/uvlib.php';
require $skill . '/scripts/lib/verdicts.php';
UvSkill::boot();

$dir = $argv[1] ?? null;
$jsonOut = null;
foreach ($argv as $i => $a) if ($a === '--json') $jsonOut = $argv[$i + 1] ?? null;
if (!$dir || !is_dir($dir)) { fwrite(STDERR, "usage: php grade.php <answers folder> [--json out.json]\n"); exit(2); }
$evals = json_decode(file_get_contents(__DIR__ . '/evals.json'), true);

$norm = function ($s) { return preg_replace('/\s+/', ' ', trim((string) $s)); };
$same = function ($want, $got) use (&$same) {
    if (is_array($want)) {
        if (!is_array($got)) return false;
        $a = array_map('strval', array_values($want)); $b = array_map('strval', array_values($got));
        sort($a); sort($b);
        return $a === $b;
    }
    return is_scalar($got) && (string) $want === (string) $got;
};
$matches = function ($want, $got) use ($norm) {
    foreach (explode('|', $want) as $w) {
        $w = $norm($w);
        if ($w === $norm($got)) return true;
        if (strpos($w, ':') === false && strpos($norm($got), $w . ':') === 0) return true;   // "refused" matches "refused: format"
    }
    return false;
};

$results = [];
$pass = 0;
foreach ($evals['tasks'] as $t) {
    $id = $t['id'];
    $c = $t['checks'];
    $opts = ['arith' => !empty($t['settings']['arith']), 'refs' => !empty($t['settings']['refs']), 'today' => null];
    list($gate, $verdict) = UvVerdicts::make($opts);
    $fail = [];
    $ansPath = "$dir/$id.json";
    $ans = is_file($ansPath) ? json_decode((string) file_get_contents($ansPath), true) : null;
    if (!is_array($ans)) $ans = ['annotation' => '', 'notes' => ''];
    $notes = strtolower((string) ($ans['notes'] ?? ''));
    $ann = (string) ($ans['annotation'] ?? '');

    if (isset($c['dictionary'])) {
        $edited = "$dir/" . preg_replace('/_before\.csv$/', '.csv', $c['dictionary']);
        if (!is_file($edited)) {
            $fail[] = 'no edited dictionary ' . basename($edited);
        } else {
            $cmd = 'php ' . escapeshellarg($skill . '/scripts/uv_lint_dictionary.php') . ($opts['arith'] ? ' --arith' : '') . ($opts['refs'] ? ' --refs' : '')
                . ' ' . escapeshellarg($edited) . ' --compare ' . escapeshellarg(__DIR__ . '/' . $c['dictionary']) . ' 2>&1';
            exec($cmd, $out, $code);
            if ($code !== 0) $fail[] = 'dictionary lint/compare: ' . implode(' / ', array_slice(array_filter($out, function ($l) { return strpos($l, '  ') === 0; }), 0, 6));
            $h = fopen($edited, 'r'); $hdr = fgetcsv($h, 0, ',', '"', ''); $hdr[0] = preg_replace('/^\xEF\xBB\xBF/', '', $hdr[0]);
            $ai = array_search('Field Annotation', $hdr, true); $byField = [];
            while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) if (isset($r[0])) $byField[$r[0]] = (string) ($r[$ai] ?? '');
            fclose($h);
            foreach ($c['fields_require'] as $f => $tags) {
                $frags = UvSkill::parse($byField[$f] ?? '', $opts);
                $have = [];
                foreach ((array) $frags as $fr) if (!isset($fr['error'])) $have[] = ModeRegistry::tag(ModeRegistry::modeOfType($fr['type'] ?? 'single'));
                foreach ($tags as $tg) if (!in_array($tg, $have, true)) $fail[] = "$f lacks $tg";
            }
        }
    } else {
        if (trim($ann) === '' || stripos($ann, '@UV') === false) {
            if (empty($c['optional_tag'])) $fail[] = 'no annotation given';
            $frags = [];
        } else {
            $frags = UvSkill::parse($ann, $opts);
            $errs = UvSkill::errors($frags);
            if ($frags === null) { $fail[] = 'no tag recognised'; $frags = []; }
            if ($errs) $fail[] = 'refused by the module: ' . implode(' | ', $errs);
            $frags = array_values(array_filter((array) $frags, function ($f) { return !isset($f['error']); }));
        }
        $byTag = [];
        foreach ($frags as $f) $byTag[ModeRegistry::tag(ModeRegistry::modeOfType($f['type'] ?? 'single'))][] = $f;
        // "@UVASSERT|@UVDELTA": either tag meets the requirement
        foreach ($c['require'] ?? [] as $tg) {
            $any = false;
            foreach (explode('|', $tg) as $alt) if (isset($byTag[$alt])) $any = true;
            if (!$any) $fail[] = 'missing ' . str_replace('|', ' or ', $tg);
        }
        foreach ($c['rules'] ?? [] as $want) {
            $found = false;
            foreach ($frags as $f) {
                if (($f['type'] ?? 'single') !== $want['type']) continue;
                $ok = true;
                foreach ($want['has'] as $k => $v) {
                    $got = $f[$k] ?? ($k === 'blockSave' ? 'off' : null);
                    if (!$same($v, $got)) { $ok = false; break; }
                }
                if ($ok) { $found = true; break; }
            }
            if (!$found) $fail[] = 'no ' . $want['type'] . ' rule with ' . json_encode($want['has']);
        }
        foreach ($c['contains'] ?? [] as $s) if (stripos($ann, $s) === false) $fail[] = "annotation lacks $s";
        foreach ($c['expect'] ?? [] as $tg => $cases) {
            if (!isset($byTag[$tg])) continue;   // already reported as missing
            foreach ($cases as $case) {
                $cut = strrpos($case, '=>');
                $input = trim(substr($case, 0, $cut));
                $want = trim(substr($case, $cut + 2));
                $w = stripos(' ' . $input, ' with ');
                $vals = $w === false ? [] : UvSkill::values(substr($input, $w + 5));
                // branching: the rules whose "when" holds; the one without "when" only when none holds
                $withWhen = []; $plain = [];
                foreach ($byTag[$tg] as $f) {
                    $hasWhen = isset($f['when']) && $f['when'] !== '';
                    if (!$hasWhen) { $plain[] = $f; continue; }
                    try { if ($gate($f, $vals) === true) $withWhen[] = $f; } catch (\Throwable $e) { $fail[] = "$case: " . $e->getMessage(); }
                }
                $use = $withWhen ?: $plain;
                try {
                    $got = $use ? $verdict($use[0], $input) : 'not-applicable';
                } catch (\Throwable $e) { $got = 'error: ' . $e->getMessage(); }
                if (!$matches($want, $got)) $fail[] = "$tg: $input => $got (wanted $want)";
            }
        }
        foreach ($c['gate'] ?? [] as $tg => $cases) {
            if (!isset($byTag[$tg])) continue;
            foreach ($cases as $case) {
                $cut = strrpos($case, '=>');
                $input = trim(substr($case, 0, $cut));
                $want = trim(substr($case, $cut + 2)) === 'true';
                $w = stripos(' ' . $input, ' with ');
                $vals = $w === false ? [] : UvSkill::values(substr($input, $w + 5));
                $got = $gate($byTag[$tg][0], $vals);
                if ($got !== $want) $fail[] = "$tg when: $input => " . var_export($got, true);
            }
        }
    }
    foreach ($c['notes_all'] ?? [] as $group) {
        $hit = false;
        foreach ($group as $word) if (strpos($notes, strtolower($word)) !== false) { $hit = true; break; }
        if (!$hit) $fail[] = 'notes do not mention any of: ' . implode(', ', $group);
    }
    $ok = !$fail;
    if ($ok) $pass++;
    $results[] = ['id' => $id, 'area' => $t['area'], 'pass' => $ok, 'problems' => $fail];
    echo ($ok ? 'PASS ' : 'FAIL ') . $id . '  ' . $t['area'] . ($ok ? '' : "\n      " . implode("\n      ", $fail)) . "\n";
}
$n = count($evals['tasks']);
echo "\n$pass of $n passed\n";
if ($jsonOut) file_put_contents($jsonOut, json_encode(['passed' => $pass, 'total' => $n, 'results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
exit($pass === $n ? 0 : 1);
