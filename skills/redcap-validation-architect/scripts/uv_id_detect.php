<?php
/**
 * uv_id_detect.php - find which check character (if any) a set of known-good
 * IDs carries, and propose the @UVALIDATE rule for them.
 *
 *   php uv_id_detect.php <id> [<id> ...] [--bad <id>] ...
 *   php uv_id_detect.php -f ids.txt [--bad <id>] ...      (one ID per line, "#" comments; -f - for stdin)
 *
 * SAMPLES MUST COME FROM THE ID GENERATOR OR UNUSED LABEL STOCK, never from
 * enrolled participants' records: an ID typed into a record may hold the very
 * typo the rule is meant to catch, and it is participant data. --bad <id>
 * (repeatable) names IDs known to be wrong (a label with one character
 * changed, say); every combination that accepts one is ruled out.
 *
 * It tries every check-character algorithm the module knows
 * (AnnotationRules::ALGORITHMS: the ISO 7064 family, damm, verhoeff, luhn,
 * gs1_mod10, aba_mod10, mrz_mod10, weighted_mod11) under each "source"
 * (normalized_id, the default; digits_only; sequence_only) with the default
 * "strip" and with "strip":"". Each combination is a real @UVALIDATE rule,
 * parsed and judged by the module's own code, never a re-implementation.
 * Combinations that read the same characters of every sample are one
 * candidate (the simplest settings are shown): the proposed pattern keeps
 * future IDs to the same shape.
 *
 * Output:
 *   FITS        each candidate that accepts every good sample and refuses
 *               every --bad one, simplest first; or NONE FITS with what that
 *               means (no check character, an algorithm the module lacks, or
 *               a wrong sample), and how many more samples to give when
 *               several fit.
 *   SHAPE       lengths and a position-by-position class (a literal only for a letter or separator
 *               where every sample has the same character), the proposed
 *               "pattern" (upper case, explicit classes, the check positions
 *               widened to the algorithm's check alphabet), and the idLengths
 *               a pooled field of these IDs would take.
 *   RULE        a ready @UVALIDATE tag for the best candidate ("blockSave":
 *               "confirm"; ask the person how strict to be), linted by the
 *               module, every sample run through it, and one typo of the
 *               first sample that it refuses.
 * Fewer than 5 good samples print a low-confidence warning.
 * Exit: 0 exactly one candidate fits, 1 none, 3 several, 2 usage error.
 */
namespace INSPIRE\UniversalValidator;

require __DIR__ . '/lib/uvlib.php';
UvSkill::boot();
require_once __DIR__ . '/lib/verdicts.php';

$args = array_slice($argv, 1);
$good = []; $bad = []; $file = null;
for ($i = 0; $i < count($args); $i++) {
    if ($args[$i] === '--bad') $bad[] = $args[++$i] ?? '';
    elseif ($args[$i] === '-f') $file = $args[++$i] ?? null;
    else $good[] = $args[$i];
}
if ($file !== null) {
    $text = $file === '-' ? stream_get_contents(STDIN) : @file_get_contents($file);
    if ($text === false) { fwrite(STDERR, "cannot read $file\n"); exit(2); }
    foreach (preg_split('/\r\n|\n|\r/', $text) as $l) { $l = trim($l); if ($l !== '' && $l[0] !== '#') $good[] = $l; }
}
$good = array_values(array_unique(array_filter(array_map('trim', $good), 'strlen')));
$bad = array_values(array_filter(array_map('trim', $bad), 'strlen'));
if (!$good) { fwrite(STDERR, "usage: php uv_id_detect.php <id> ... | -f ids.txt  [--bad <id>] ...\n"); exit(2); }

list(, $verdict) = UvVerdicts::make(['arith' => false, 'refs' => false, 'today' => null]);
$defaultStrip = "-/ _|\\";
$rule = function (array $cfg) { return '@UVALIDATE=' . json_encode($cfg, JSON_UNESCAPED_SLASHES); };
$judge = function ($tag, $id) use ($verdict) {
    $f = UvSkill::parse($tag, []);
    if (!$f || isset($f[0]['error'])) return 'refused: ' . ($f[0]['error'] ?? 'no rule');
    return $verdict($f[0], $id);
};

echo "Samples must come from the ID generator or unused labels, never from enrolled participants' records.\n";
echo count($good) . ' good sample(s), ' . count($bad) . " --bad sample(s)\n";
if (count($good) < 5) echo "WARNING: fewer than 5 good samples: low confidence. Give at least 5, ideally 10.\n";

// 1. every algorithm x source x strip, as a real rule
$cands = [];   // key => [cfg, algo, simplicity]
foreach (AnnotationRules::ALGORITHMS as $algo) {
    if ($algo === 'none') continue;
    foreach (['normalized_id', 'digits_only', 'sequence_only'] as $si => $source) {
        foreach ([$defaultStrip, ''] as $ti => $strip) {
            $cfg = ['algorithm' => $algo];
            if ($source !== 'normalized_id') $cfg['source'] = $source;
            if ($strip !== $defaultStrip) $cfg['strip'] = $strip;
            $tag = $rule($cfg);
            $ok = true;
            foreach ($good as $id) if ($judge($tag, $id) !== 'valid') { $ok = false; break; }
            if ($ok) foreach ($bad as $id) if ($judge($tag, $id) === 'valid') { $ok = false; break; }
            if (!$ok) continue;
            // same algorithm reading the same characters of every sample: one candidate
            $key = $algo;
            foreach ($good as $id) $key .= "\0" . CheckCharacter::applySource(CheckCharacter::normalize($id, $strip), $source);
            if (!isset($cands[$key])) $cands[$key] = [$cfg, $algo, $si + $ti];
        }
    }
}
$cands = array_values($cands);
usort($cands, function ($a, $b) { return $a[2] <=> $b[2]; });

echo "\n";
if (!$cands) {
    echo "NONE FITS: no check-character algorithm of the module accepts every good sample" . ($bad ? ' and refuses every --bad one' : '') . ".\n"
        . "Either these IDs carry no check character (use a format-only rule, \"algorithm\":\"none\", with the pattern below),\n"
        . "or their check character uses an algorithm the module does not support, or a sample is wrong (mistyped,\n"
        . "or not from the generator). Confirm with the team that made the IDs.\n";
} else {
    echo 'FITS (' . count($cands) . "):\n";
    foreach ($cands as $n => $c) echo '  ' . ($n + 1) . '. ' . $rule($c[0]) . "\n";
    if (count($cands) > 1) {
        // a wrong algorithm passes a random good ID with chance 1/|check alphabet|; aim for 1 in 1000
        $more = 0;
        foreach ($cands as $c) $more = max($more, (int) ceil(3 / log10(max(2, strlen(CheckCharacter::checkAlphabet($c[1]))))));
        echo "Several fit: these samples cannot tell them apart. Give about $more more good IDs from the generator, with\n"
            . "different check characters, or --bad IDs made by changing one character of a good one.\n";
    }
}

// 2. the shape the samples share
$ups = array_map('strtoupper', $good);
$lens = array_values(array_unique(array_map('strlen', $ups)));
sort($lens);
$best = $cands[0] ?? null;
$nCheck = $best ? CheckCharacter::nCheckChars($best[1]) : 0;
$classOf = function (array $chars) {
    $chars = array_values(array_unique($chars));
    // a literal: escaped as a regex needs it ("-" needs nothing outside a class). A digit is never a
    // literal: a serial number that happens to share a digit in every sample (00359, 01277) is not fixed.
    if (count($chars) === 1 && !ctype_digit($chars[0])) return str_replace('\\-', '-', preg_quote($chars[0]));
    $d = $l = $dash = false; $other = '';
    foreach ($chars as $c) {
        if (ctype_digit($c)) $d = true; elseif (ctype_alpha($c)) $l = true;
        elseif ($c === '-') $dash = true; else $other .= preg_quote($c);
    }
    return '[' . ($d ? '0-9' : '') . ($l ? 'A-Z' : '') . $other . ($dash ? '-' : '') . ']';   // "-" last is literal
};
$alphaClass = function ($alphabet) use ($classOf) { return $classOf(str_split($alphabet)); };
$runs = [];
if (count($lens) === 1) {
    for ($p = 0; $p < $lens[0]; $p++) {
        $cls = ($best && $p >= $lens[0] - $nCheck) ? $alphaClass(CheckCharacter::checkAlphabet($best[1])) : $classOf(array_map(function ($s) use ($p) { return $s[$p]; }, $ups));
        if ($runs && end($runs)[0] === $cls) $runs[count($runs) - 1][1]++; else $runs[] = [$cls, 1];
    }
    $pattern = implode('', array_map(function ($r) { return $r[0] . ($r[1] > 1 ? '{' . $r[1] . '}' : ''); }, $runs));
} else {
    $chars = str_split(implode('', $ups));
    if ($best) $chars = array_merge($chars, str_split(CheckCharacter::checkAlphabet($best[1])));
    $pattern = $classOf($chars) . '{' . $lens[0] . ',' . end($lens) . '}';
}
echo "\nSHAPE: length " . implode(', ', $lens) . "\n";
if ($runs) echo '  by position: ' . implode(' ', array_map(function ($r) { return $r[0] . ($r[1] > 1 ? 'x' . $r[1] : ''); }, $runs)) . "\n";
echo '  pattern: ' . $pattern . "\n";
echo "  Confirm this shape with the person: samples show only what they share. A letter or separator found in\n"
    . "  every sample is kept as written; a digit position is always [0-9] (narrow it, e.g. [1-9] for a site digit,\n"
    . "  only when the person says so).\n";
echo '  idLengths (only for a pooled field holding several of these IDs): [' . implode(',', $lens) . "]\n";

// 3. the rule, linted and run
$cfg = $best ? $best[0] : ['algorithm' => 'none'];
$cfg['pattern'] = $pattern;
$cfg['blockSave'] = 'confirm';
$tag = $rule($cfg);
echo "\nRULE (\"blockSave\":\"confirm\" until the person says how strict to be):\n  " . $tag . "\n";
$errs = UvSkill::errors(UvSkill::parse($tag, []));
echo '  lint: ' . ($errs ? 'REFUSED: ' . implode(' | ', $errs) : 'OK') . "\n";
if (!$errs) {
    $fails = [];
    foreach ($good as $id) if (($v = $judge($tag, $id)) !== 'valid') $fails[] = "$id => $v (should be valid)";
    foreach ($bad as $id) if ($judge($tag, $id) === 'valid') $fails[] = "$id => valid (should be refused)";
    echo '  samples: ' . ($fails ? 'MISMATCH: ' . implode('; ', $fails) : 'every good sample valid' . ($bad ? ', every --bad sample refused' : '')) . "\n";
    // one typo of the first sample that the rule refuses: change one body character, last first
    $s = $good[0];
    for ($k = strlen($s) - 1 - $nCheck; $k >= 0; $k--) {
        $c = $s[$k];
        if (!ctype_alnum($c)) continue;
        $t = substr($s, 0, $k) . (ctype_digit($c) ? (string) ((intval($c) + 1) % 10) : (strtoupper($c) === 'Z' ? 'A' : chr(ord(strtoupper($c)) + 1))) . substr($s, $k + 1);
        $v = $judge($tag, $t);
        if ($v !== 'valid') { echo "  typo test: $t => $v\n"; break; }
    }
}
exit(!$cands ? 1 : (count($cands) > 1 ? 3 : 0));
