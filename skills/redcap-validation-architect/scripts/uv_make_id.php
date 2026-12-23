<?php
/**
 * uv_make_id.php - mint test IDs with a check character, with the module's
 * own algorithms, so a rule can be tested with known-good values.
 *
 *   php uv_make_id.php <algorithm> <body> [<body> ...] [--source normalized_id|digits_only|sequence_only] [--strip "-/ _|\"]
 *
 * <algorithm> takes the same names and shorthands as @UVALIDATE (3736, 9710,
 * 112, verhoeff, damm, luhn, gs1, ...). Each body is printed with its check
 * character appended, then one typo of it (the last body character changed),
 * which the rule must refuse. Test IDs only: never use them as real IDs.
 */
namespace INSPIRE\UniversalValidator;

require __DIR__ . '/lib/uvlib.php';
UvSkill::boot();

$args = array_slice($argv, 1);
$source = 'normalized_id';
$strip = "-/ _|\\";
$pos = [];
for ($i = 0; $i < count($args); $i++) {
    if ($args[$i] === '--source') $source = $args[++$i] ?? $source;
    elseif ($args[$i] === '--strip') $strip = $args[++$i] ?? $strip;
    else $pos[] = $args[$i];
}
if (count($pos) < 2) { fwrite(STDERR, "usage: php uv_make_id.php <algorithm> <body> ... [--source S] [--strip S]\n"); exit(2); }
$algo = AnnotationRules::canonicalAlgorithm(array_shift($pos));
if (!is_string($algo) || !CheckCharacter::knownAlgorithm($algo) || $algo === 'none') {
    fwrite(STDERR, "unknown check-character algorithm\n"); exit(2);
}
foreach ($pos as $body) {
    try {
        $id = CheckCharacter::appendCheck($algo, $source, $strip, $body);
    } catch (\Throwable $e) { echo $body . "  error: " . $e->getMessage() . "\n"; continue; }
    // a typo: change the last character of the body, keep the check
    $k = strlen($body) - 1;
    while ($k >= 0 && strpos($strip, $body[$k]) !== false) $k--;
    $typo = $id;
    if ($k >= 0) {
        $c = $body[$k];
        $r = ctype_digit($c) ? (string) ((intval($c) + 1) % 10) : ($c === 'Z' ? 'A' : (ctype_alpha($c) ? chr(ord(strtoupper($c)) + 1) : '0'));
        $typo = substr($body, 0, $k) . $r . substr($id, $k + 1);
    }
    $ok = CheckCharacter::validateId($algo, $source, $strip, $typo);
    echo $id . "    (typo to test: " . $typo . (!$ok ? '' : ' - this typo still verifies; pick another') . ")\n";
}
