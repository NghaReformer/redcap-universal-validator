<?php
/**
 * The server verdict against an independent implementation of the 14 check
 * methods: a TSV of algorithm, kind, value, 0/1 that rights_validate_algorithms.py
 * writes from the standards.
 *   php tests/rights_validate_algorithms_php.php [file.tsv]   default tests/rights_validate_ids.tsv
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../php/Autoload.php';
foreach (['ModeRegistry', 'CheckCharacter'] as $c) if (!class_exists("INSPIRE\\UniversalValidator\\$c")) require_once __DIR__ . "/../php/$c.php";
use INSPIRE\UniversalValidator\CheckCharacter;
$fh = fopen($argv[1] ?? __DIR__ . '/rights_validate_ids.tsv', 'r');
$n = 0; $bad = []; $cnt = []; $t = microtime(true);
while (($l = fgets($fh)) !== false) {
    list($algo, $kind, $v, $want) = explode("\t", rtrim($l, "\n"));
    $r = CheckCharacter::validateSingleField(['algorithm' => $algo, 'source' => 'normalized_id', 'strip' => "-/ _|\\"], $v);
    $got = $r['ok'] ? '1' : '0';
    $n++;
    @$cnt[$algo][$kind]++;
    if ($got !== $want) { @$bad[$algo][$kind]++; if (count($ex[$algo] ?? []) < 5) $ex[$algo][] = "$v want $want got $got"; }
}
printf("php: %d values, %.1f s\n", $n, microtime(true) - $t);
foreach ($cnt as $a => $k) echo $a, ' ', json_encode($k), ' mismatches ', json_encode($bad[$a] ?? 0), ' ', json_encode($ex[$a] ?? []), "\n";
exit($bad || $n === 0 ? 1 : 0);
